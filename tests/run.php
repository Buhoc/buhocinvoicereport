<?php
/**
 * Prueba de Buhoc Invoice Report contra una tienda real (solo lee).
 *
 * Uso: php -d memory_limit=1G tests/run.php <raíz de PrestaShop> <carpeta de salida> [desde] [hasta]
 *
 * Calcula el informe del periodo, comprueba que los totales cuadran entre informes y deja en la
 * carpeta de salida el Excel, el PDF y los CSV para abrirlos. No va en el ZIP del módulo.
 */
if (PHP_SAPI !== 'cli' || $argc < 3) {
    fwrite(STDERR, "Uso: php tests/run.php <raíz PS> <salida> [desde] [hasta]\n");
    exit(1);
}
$root = rtrim($argv[1], '/');
$out = rtrim($argv[2], '/');
$from = isset($argv[3]) ? $argv[3] : '2000-01-01';
$to = isset($argv[4]) ? $argv[4] : date('Y-m-d');
define('_PS_ADMIN_DIR_', $root . '/admin');
require $root . '/config/config.inc.php';

$context = Context::getContext();
$context->employee = new Employee(1);
$context->language = new Language((int) Language::getIdByIso('es') ?: (int) Configuration::get('PS_LANG_DEFAULT'));
$context->shop = new Shop((int) Configuration::get('PS_SHOP_DEFAULT'));
$context->currency = Currency::getDefaultCurrency();

$module = Module::getInstanceByName('buhocinvoicereport');
if (!$module) {
    fwrite(STDERR, "El módulo no está instalado.\n");
    exit(1);
}
$fails = 0;
$ok = function ($cond, $label) use (&$fails) {
    echo ($cond ? '  OK   ' : '  FALLO ') . $label . "\n";
    if (!$cond) {
        ++$fails;
    }
};
$near = function ($a, $b) {
    return abs($a - $b) < 0.015;
};

$t0 = microtime(true);
$data = $module->report($from, $to, [], 'invoice', true);
$invoices = $data->invoices();
$slips = $data->slips();
printf("Periodo %s – %s: %d facturas, %d abonos (%.2f s)\n", $from, $to, count($invoices), count($slips), microtime(true) - $t0);

// 1. Cada factura: total con IVA = base + IVA, y el desglose suma lo mismo (salvo redondeo).
$bad = 0;
foreach ($invoices as $row) {
    $base = array_sum(array_column($row['taxes'], 'base'));
    $tax = array_sum(array_column($row['taxes'], 'tax'));
    if (!$near($row['total_excl'] + $row['total_tax'], $row['total_incl']) || abs($base + $tax - $row['total_incl']) > 0.05) {
        ++$bad;
        printf("    %s: base %.2f + IVA %.2f / desglose %.2f + %.2f / total %.2f\n", $row['number_formatted'], $row['total_excl'], $row['total_tax'], $base, $tax, $row['total_incl']);
    }
}
$ok($bad === 0, 'Desglose de IVA de cada factura = total de la factura');

// 2. El total de la factura es el de order_invoice.
$sql = 0.0;
foreach ($invoices as $row) {
    $sql += (float) Db::getInstance()->getValue('SELECT total_paid_tax_incl FROM ' . _DB_PREFIX_ . 'order_invoice WHERE id_order_invoice = ' . (int) $row['id_order_invoice']);
}
$ok($near($sql, array_sum(array_column($invoices, 'total_incl'))), sprintf('Suma de facturas igual a order_invoice (%.2f)', $sql));

// 3. Abonos en negativo y su desglose suma su total.
$bad = 0;
foreach ($slips as $row) {
    $sum = array_sum(array_column($row['taxes'], 'base')) + array_sum(array_column($row['taxes'], 'tax'));
    if ($row['total_incl'] > 0 || !$near($sum, $row['total_incl'])) {
        ++$bad;
        printf("    %s: desglose %.2f / total %.2f\n", $row['number_formatted'], $sum, $row['total_incl']);
    }
}
$ok($bad === 0, 'Abonos en negativo con desglose = total');

// 4. Resumen de IVA = facturas + abonos.
$vat = $data->vatSummary();
$ok($near($vat['total']['net_total'], array_sum(array_column($invoices, 'total_incl')) + array_sum(array_column($slips, 'total_incl'))), sprintf('Resumen de IVA: total neto %.2f', $vat['total']['net_total']));
foreach ($vat['rates'] as $rate) {
    printf("    %s %%: facturas %.2f + %.2f · abonos %.2f + %.2f · neto %.2f + %.2f\n", $rate['rate'], $rate['invoices_base'], $rate['invoices_tax'], $rate['slips_base'], $rate['slips_tax'], $rate['net_base'], $rate['net_tax']);
}

// 5. Por país suma lo mismo que el resumen.
$countries = $data->byCountry();
$ok($near(array_sum(array_column($countries, 'total')), $vat['total']['net_total']), 'Por país suma el total neto');
foreach ($countries as $row) {
    printf("    %s %s: %d facturas, %d abonos, %.2f\n", $row['zone'], $row['country_iso'], $row['invoices'], $row['slips'], $row['total']);
}

// 6. Numeración formateada igual que la factura de PrestaShop.
$first = $invoices ? $invoices[0] : null;
if ($first) {
    $invoice = new OrderInvoice($first['id_order_invoice']);
    $ok($invoice->getInvoiceNumberFormatted($context->language->id, $first['id_shop']) === $first['number_formatted'], 'Número formateado: ' . $first['number_formatted'] . ' · serie ' . $first['series']);
}

// 7. Comprobaciones.
$t0 = microtime(true);
$checks = $data->checks();
printf("Comprobaciones (%.2f s):\n", microtime(true) - $t0);
foreach ($checks as $check) {
    printf("    [%s] %s: %d\n", $check['count'] ? $check['level'] : 'ok', $check['title'], $check['count']);
    foreach (array_slice($check['items'], 0, 3) as $item) {
        printf("        %s · %s\n", $item['label'], $item['text']);
    }
}
$ok(count($checks) === 17, 'Se ejecutan las 17 comprobaciones');

// 8. Funciones puras.
$ok(BuhocInvoiceReportData::series('#IN000123', 123) === ['#IN#', 123], 'Serie de #IN000123');
$ok(BuhocInvoiceReportData::series('FA2026/000007', 7) === ['FA2026/#', 7], 'Serie con el año delante');
$ok(BuhocInvoiceReportData::series('FA000007/2026', 7) === ['FA#/2026', 7], 'Serie con el año detrás');
$ok(BuhocInvoiceReportChecks::ranges([3, 4, 5, 9, 11, 12]) === [[3, 5], [9, 9], [11, 12]], 'Rangos de números');
$ok(BuhocInvoiceReportNif::isValid('12345678Z', 'ES') === true && BuhocInvoiceReportNif::isValid('12345678A', 'ES') === false, 'NIF');
$ok(BuhocInvoiceReportNif::isValid('X1234567L', 'ES') === true, 'NIE');
$ok(BuhocInvoiceReportNif::isValid('SIN-NIF', 'ES') === null, 'Un texto sin cifras no es un NIF');
$ok(BuhocInvoiceReportNif::isValid('B12345674', 'ES') === true && BuhocInvoiceReportNif::isValid('ESB12345674', 'ES') === true && BuhocInvoiceReportNif::isValid('B12345675', 'ES') === false, 'CIF');
$ok(BuhocInvoiceReportNif::isValid('FR12345678901', 'FR') === true && BuhocInvoiceReportNif::isValid('DE12345', 'DE') === false, 'NIF intracomunitario');

// 9. Sin datos personales.
$anon = $module->report($from, $to, [], 'invoice', false);
$leak = 0;
foreach ($anon->invoices() as $row) {
    if ($row['nif'] !== '' || $row['address'] !== '' || strpos($row['customer'], '#') !== 0) {
        ++$leak;
    }
}
$ok($leak === 0, 'Sin datos personales no salen nombres ni NIF');
$ai = new BuhocInvoiceReportAi($module);
$payload = json_encode($ai->payload($anon, new BuhocInvoiceReportExport($module, $anon)), JSON_UNESCAPED_UNICODE);
$names = 0;
foreach ($invoices as $row) {
    if ($row['customer'] !== '' && strpos($payload, $row['customer']) !== false) {
        ++$names;
    }
}
$ok($names === 0, 'Lo que recibe Claude no lleva nombres de clientes');

// 10. Archivos.
$export = new BuhocInvoiceReportExport($module, $data);
@mkdir($out, 0777, true);
$t0 = microtime(true);
file_put_contents($out . '/' . $export->fileName() . '.xlsx', $export->xlsx(true));
printf("Excel en %.2f s\n", microtime(true) - $t0);
$t0 = microtime(true);
file_put_contents($out . '/' . $export->fileName() . '.pdf', $export->pdf());
printf("PDF en %.2f s\n", microtime(true) - $t0);
foreach (BuhocInvoiceReportExport::REPORTS as $report) {
    $table = $export->table($report);
    file_put_contents($out . '/' . $export->fileName($table['file']) . '.csv', $export->csv($report));
}
$zip = new ZipArchive();
$ok($zip->open($out . '/' . $export->fileName() . '.xlsx') === true && $zip->numFiles === 5 + count(BuhocInvoiceReportExport::REPORTS), 'El Excel se abre como ZIP con una hoja por informe');
$ok(strpos(file_get_contents($out . '/' . $export->fileName() . '.pdf'), '%PDF') === 0, 'PDF generado');

echo $fails ? "\n$fails FALLOS\n" : "\nTodo correcto\n";
exit($fails ? 1 : 0);
