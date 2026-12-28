<?php
/**
 * Prueba de las claves de API y de los mensajes de error, sin conexión y con claves inventadas.
 *
 * Uso: php tests/keys.php <raíz de PrestaShop>
 *
 * Guarda y borra claves de mentira en la configuración del módulo y al terminar deja la que había.
 * No envía correos: los recoge BuhocInvoiceReportKeys::$mailer.
 */
if (PHP_SAPI !== 'cli' || $argc < 2) {
    fwrite(STDERR, "Uso: php tests/keys.php <raíz PS>\n");
    exit(1);
}
$root = rtrim($argv[1], '/');
define('_PS_ADMIN_DIR_', $root . '/admin');
require $root . '/config/config.inc.php';

$context = Context::getContext();
$context->employee = new Employee(1);
$context->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
$context->shop = new Shop((int) Configuration::get('PS_SHOP_DEFAULT'));
$module = Module::getInstanceByName('buhocinvoicereport');
if (!$module) {
    fwrite(STDERR, "El módulo no está instalado.\n");
    exit(1);
}
$fails = 0;
$ok = function ($cond, $label) use (&$fails) {
    echo ($cond ? '  OK    ' : '  FALLO ') . $label . "\n";
    if (!$cond) {
        ++$fails;
    }
};

$names = ['BUHOCINVREP_AI_KEY', 'BUHOCINVREP_AI_OPENAI_KEY', 'BUHOCINVREP_AI_PROVIDER', BuhocInvoiceReportKeys::SEALED];
$backup = [];
foreach ($names as $name) {
    $backup[$name] = Configuration::getGlobalValue($name);
}
register_shutdown_function(function () use ($backup) {
    foreach ($backup as $name => $value) {
        $value === false ? Configuration::deleteByName($name) : Configuration::updateGlobalValue($name, $value);
    }
});
$mails = [];
BuhocInvoiceReportKeys::$mailer = function ($email, $subject, $vars) use (&$mails) {
    $mails[] = [$email, $subject, $vars];

    return true;
};
$db = function ($name) {
    return (string) Db::getInstance()->getValue('SELECT `value` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` = "' . pSQL($name) . '" AND `id_shop` IS NULL AND `id_shop_group` IS NULL', false);
};
$claude = 'sk-ant-FICTICIA-' . str_repeat('a', 30) . 'Wxyz';
$other = 'sk-ant-FICTICIA-' . str_repeat('b', 30) . 'Qrst';
$openai = 'sk-proj-FICTICIA' . str_repeat('c', 30);
$keys = new BuhocInvoiceReportKeys($module);
$ai = new BuhocInvoiceReportAi($module);

// 1. Cifrado.
$sealed = BuhocInvoiceReportKeyring::seal($claude, 'anthropic');
$ok(BuhocInvoiceReportKeyring::isEncrypted($sealed) && BuhocInvoiceReportKeyring::open($sealed, 'anthropic') === $claude, 'La clave se cifra y se descifra');
$ok(BuhocInvoiceReportKeyring::seal($claude, 'anthropic') !== $sealed, 'Cada cifrado es distinto');
$ok(BuhocInvoiceReportKeyring::open($sealed, 'openai') === '', 'Una clave de un proveedor no vale para el otro');
$ok(BuhocInvoiceReportKeyring::open(substr($sealed, 0, -6) . 'AAAA==', 'anthropic') === '', 'Un valor alterado no se descifra');
$ok(!BuhocInvoiceReportKeyring::looksValid('anthropic', $sealed) && !BuhocInvoiceReportKeyring::looksValid('openai', $sealed), 'Un módulo antiguo no toma la clave cifrada por una clave');

// 2. Actualización: las claves que ya había se cifran sin avisar.
Configuration::updateGlobalValue('BUHOCINVREP_AI_KEY', $claude);
Configuration::updateGlobalValue('BUHOCINVREP_AI_OPENAI_KEY', $openai);
Configuration::updateGlobalValue(BuhocInvoiceReportKeys::SEALED, '0');
$keys->sealAll();
$ok(BuhocInvoiceReportKeyring::isEncrypted($db('BUHOCINVREP_AI_KEY')) && BuhocInvoiceReportKeyring::isEncrypted($db('BUHOCINVREP_AI_OPENAI_KEY')), 'La actualización cifra las dos claves en la base de datos');
$ok($keys->own('anthropic')['key'] === $claude && $keys->own('openai')['key'] === $openai && !$mails, 'Siguen siendo las mismas y no se avisa');

// 3. Cambios desde el panel.
$ok($keys->save('anthropic', $claude, $context->employee) === 'unchanged' && !$mails, 'Guardar la misma clave no avisa');
$ok($keys->save('anthropic', $other, $context->employee) === 'saved' && count($mails) >= 1, 'Cambiar la clave avisa (' . count($mails) . ' correos)');
$last = end($mails);
$ok($last[2]['{bir_ending}'] === '…Qrst' && strpos(json_encode($mails), 'FICTICIA') === false, 'El correo lleva solo los 4 últimos caracteres');
$ok(strpos($last[2]['{bir_who}'], $context->employee->email) !== false, 'El correo dice quién la ha cambiado');
$ok(strpos($db('BUHOCINVREP_AI_KEY'), 'sk-ant') === false && $ai->key('anthropic')['key'] === $other, 'La clave nueva se guarda cifrada y se puede usar');
$mails = [];
$ok($keys->save('anthropic', '', $context->employee) === 'saved' && $db('BUHOCINVREP_AI_KEY') === '' && $mails, 'Borrar la clave avisa');
$mails = [];
$ok($keys->save('anthropic', '', $context->employee) === 'unchanged' && !$mails, 'Borrar cuando no hay clave no avisa');

// 4. Clave escrita directamente en la base de datos.
Configuration::updateGlobalValue('BUHOCINVREP_AI_KEY', $claude);
$ok($keys->own('anthropic')['key'] === $claude && $mails && strpos($db('BUHOCINVREP_AI_KEY'), 'sk-ant') === false, 'Una clave puesta fuera del panel avisa y se cifra');
$count = count($mails);
$keys->own('anthropic');
$ok(count($mails) === $count, 'Solo avisa una vez');

// 5. Clave que no se puede leer (tienda migrada con otra cookie_key).
Configuration::updateGlobalValue('BUHOCINVREP_AI_KEY', BuhocInvoiceReportKeyring::ENCRYPTED . base64_encode(str_repeat('x', 80)));
$ok($ai->key('anthropic') === ['key' => '', 'source' => '', 'unreadable' => true], 'Una clave ilegible se dice y no se cambia por la de otro módulo');
$ok($keys->save('anthropic', $claude, $context->employee) === 'saved' && $ai->key('anthropic')['key'] === $claude, 'Se arregla volviendo a poner la clave');

// 6. Errores de OpenAI.
$codes = [];
foreach ([[401, 'ip_not_authorized'], [401, 'invalid_api_key'], [429, 'project_spend_limit_exceeded'], [429, 'api_key_spend_limit_exceeded'], [429, 'organization_spend_limit_exceeded'], [429, 'credit_balance_exhausted'], [429, 'rate_limit_exceeded']] as $case) {
    $calls = 0;
    BuhocInvoiceReportOpenAi::$transport = function () use ($case, &$calls) {
        ++$calls;

        return [$case[0], ['error' => ['code' => $case[1]]]];
    };
    try {
        BuhocInvoiceReportOpenAi::json('sk-test', 'gpt-6.2-sol', 's', 't', []);
        $codes[] = 'sin error';
    } catch (RuntimeException $e) {
        $codes[] = $e->getMessage() . '/' . $calls;
    }
}
BuhocInvoiceReportOpenAi::$transport = null;
$ok($codes === ['ip/1', 'auth/1', 'limit/1', 'limit/1', 'limit/1', 'credit/1', 'busy/3'], 'OpenAI: ' . implode(', ', $codes));

// 7. Errores de Claude, con las respuestas que da su API.
if (PHP_VERSION_ID >= 80100) {
    require_once _PS_MODULE_DIR_ . 'buhocinvoicereport/vendor/sdk/autoload.php';
    $requests = Http\Discovery\Psr17FactoryDiscovery::findRequestFactory();
    $responses = Http\Discovery\Psr17FactoryDiscovery::findResponseFactory();
    $streams = Http\Discovery\Psr17FactoryDiscovery::findStreamFactory();
    $error = function ($status, $type, $message, $cause = null) use ($requests, $responses, $streams) {
        $body = ['type' => 'error', 'error' => ['type' => $type, 'message' => $message] + ($cause ? ['details' => ['error_code' => $cause]] : [])];
        $response = $responses->createResponse($status)->withHeader('Content-Type', 'application/json')->withBody($streams->createStream(json_encode($body)));

        return Buhoc\Module\InvoiceReport\Ai\Claude::errorCode(Anthropic\Core\Exceptions\APIStatusException::from($requests->createRequest('POST', 'https://api.anthropic.com/v1/messages'), $response));
    };
    $codes = [
        $error(403, 'permission_error', 'Not allowed', 'ip_not_in_allowed_range'),
        $error(403, 'permission_error', 'Not allowed'),
        $error(401, 'authentication_error', 'invalid x-api-key'),
        $error(400, 'invalid_request_error', 'You have reached your specified workspace API usage limits. You will regain access later.'),
        $error(429, 'rate_limit_error', 'You have reached your API usage limits', 'enforced_spend_limit_reached'),
        $error(429, 'rate_limit_error', 'This request would exceed the rate limit of your organization'),
        $error(402, 'billing_error', 'Payment required'),
        $error(400, 'invalid_request_error', 'max_tokens: too large'),
    ];
    $ok($codes === ['ip', 'permission', 'auth', 'limit', 'limit', 'busy', 'credit', ''], 'Claude: ' . implode(', ', $codes));
}
$message = new ReflectionMethod($ai, 'errorMessage');
$message->setAccessible(true);
foreach (['anthropic', 'openai'] as $provider) {
    foreach (['ip', 'limit'] as $code) {
        $text = $message->invoke($ai, $code, $provider);
        $ok(strpos($text, $code . ')') === false && strlen($text) > 60, $text);
    }
}

echo $fails ? "\n$fails FALLOS\n" : "\nTodo correcto\n";
exit($fails ? 1 : 0);
