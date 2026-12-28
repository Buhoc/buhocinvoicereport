# Buhoc Informe de facturas para la gestoría · Módulo gratuito para PrestaShop

Exporta en un clic **todas las facturas y abonos de un periodo** de tu tienda
PrestaShop, con su **desglose de IVA**, en **Excel, PDF o CSV**, listos para
la gestoría. Antes de enviarlos, el módulo **comprueba que la numeración y los
totales cuadran** con los pedidos y te avisa de lo que la gestoría va a
preguntar. Con una clave de **Claude** (o de ChatGPT, como segunda opción), la
IA te explica cada aviso, cómo corregirlo y te redacta el correo para la gestoría.

Es **de solo lectura**: no cambia facturas, pedidos ni clientes. Funciona en
**multitienda** y en PrestaShop 1.7.8, 8 y 9.

Módulo gratuito y de código abierto (licencia MIT) de [Buhoc](https://www.buhoc.com).

📄 **Guía en PDF dentro del módulo** (español e inglés): `docs/readme_es.pdf` y `docs/readme_en.pdf`, enlazadas desde el pie del panel.

📖 **Ficha y guía:** [www.buhoc.com/exportar-facturas-prestashop-gestoria/](https://www.buhoc.com/exportar-facturas-prestashop-gestoria/)

## Demostración en vídeo

[![Exportar facturas de PrestaShop a Excel, PDF y CSV](https://www.buhoc.com/wp-content/uploads/2026/12/miniatura-facturas.jpg)](https://www.buhoc.com/videos-prestashop/exportar-facturas-gestoria/)

[Ver cómo preparar el informe para la gestoría en 1 min 24 s](https://www.buhoc.com/videos-prestashop/exportar-facturas-gestoria/)

## Qué hace

### El informe

En **Pedidos → Informe para la gestoría** eliges el periodo (este mes, mes
pasado, trimestres, años o fechas a mano), si cuenta la fecha de la factura o
la del pedido y, en multitienda, qué tiendas.

| Pestaña | Qué muestra |
|---|---|
| Resumen | Facturas y abonos, base, cuota y total netos, **IVA por tipo** (facturas menos abonos) y el primer y último número de cada serie. |
| Facturas | Fecha, número, pedido, cliente, NIF, país, tipos de IVA, base, cuota y total. El desglose se calcula igual que la factura PDF de PrestaShop. |
| Abonos | Número, factura que rectifica, concepto e importes **en negativo**. |
| Por país | Ventas netas por zona: nacional, Canarias, Ceuta y Melilla, UE a empresas, UE a consumidores (OSS) y fuera de la UE. |
| Líneas | Una fila por producto de cada factura. |
| Comprobaciones | 17 comprobaciones con semáforo y enlace a cada pedido. |
| IA y Claude | Explicación con IA, ajustes y estado del servidor MCP. |
| Descargas | Quién descargó qué periodo. |

### Las comprobaciones

| Nivel | Qué busca |
|---|---|
| Error | Saltos en la numeración, números repetidos, facturas con fecha anterior al número previo. |
| Aviso | Pedidos pagados o facturables sin factura, facturas que no coinciden con su pedido, desglose de IVA que no suma, pagos que no coinciden, abonos mayores que el pedido o sin factura, facturas anteriores a su pedido, empresas sin NIF, NIF con formato incorrecto, IVA que no encaja con el país del cliente. |
| Nota | Redondeos de céntimos, facturas de más de 400 € sin NIF, facturas a 0, facturas en otra moneda. |

Un número que existe en otra tienda o fuera del periodo no cuenta como salto.
Los NIF, NIE y CIF españoles se validan con su letra de control; los NIF-IVA
de la UE, con el formato de su país.

### Los archivos

- **Excel** (.xlsx): una hoja por informe, con números y fechas de verdad,
  cabecera fija, filtros y totales. El detalle de líneas es opcional.
- **PDF**: portada con los totales, el IVA y la numeración, y después países,
  facturas, abonos y comprobaciones.
- **CSV**: el informe que elijas, con punto y coma, coma decimal y BOM, para
  que Excel lo abra bien en español.

Se generan al pedirlos y no se guardan en el servidor.

### Explicación con IA

Con una clave de API de Claude (o la de otro módulo de Buhoc, que se usa sola),
el botón **Explicar este periodo** devuelve un resumen, cada aviso con su
explicación y cómo corregirlo, y el correo para la gestoría. Las cifras salen
siempre de la base de datos. Por defecto la IA **no recibe nombres,
direcciones ni NIF**. Presupuesto mensual y tarjeta de gasto.

**Claude es el proveedor principal y el recomendado**: trabajamos con él. Si tu
tienda ya paga OpenAI, en los ajustes de IA puedes elegir **ChatGPT como
segunda opción**, con su clave (o la de otro módulo de Buhoc) y su modelo.
OpenAI no guarda las peticiones (`store: false`). ChatGPT funciona también con
PHP inferior a 8.1, porque se llama con cURL y no necesita SDK.

### Seguridad de la clave

La clave de API se guarda **cifrada** y el panel solo enseña su principio y su
final. Si cambia, el módulo avisa por correo a la tienda y a sus SuperAdmin. El
cifrado protege una copia robada de la base de datos, no un servidor en el que
alguien ya puede leer los archivos: pon también un tope de gasto y una lista de
IP permitidas en tu cuenta de Claude u OpenAI.

### Herramientas para Claude (MCP)

Con el **servidor MCP oficial de PrestaShop** (PrestaShop 8.2 o superior),
Claude puede consultar las facturas desde Claude Desktop o claude.ai. MCP es
un estándar abierto: también funcionan con ChatGPT y otros asistentes
compatibles, si el servidor MCP de la tienda está publicado por HTTPS.

| Herramienta | Qué responde |
|---|---|
| `buhocinvoicereport-invoice_summary` | Totales, IVA por tipo, numeración y países de un periodo. |
| `buhocinvoicereport-invoice_checks` | Las comprobaciones del periodo con sus facturas. |
| `buhocinvoicereport-find_invoices` | Facturas por número, pedido, cliente, país o importe. |
| `buhocinvoicereport-credit_slips` | Abonos del periodo y la factura que rectifican. |

Prompts: `buhocinvoicereport-accountant_report` (informe del último trimestre
para la gestoría) y `buhocinvoicereport-explain_checks` (avisos del mes en curso
explicados).

## Lo que no hace

- **No sustituye a VeriFactu** ni a ningún programa fiscal, y no presenta
  declaraciones. El resumen de IVA ayuda a preparar el modelo 303, pero no es
  el modelo.
- No cambia facturas ni pedidos.
- No consulta VIES: solo comprueba el formato de los NIF-IVA.

## Requisitos

- PrestaShop 1.7.8 o superior (probado en 1.7.8.11 con PHP 7.4 y en 9.2.2 con PHP 8.5) y PHP 7.2 o superior.
- IA con Claude: PHP 8.1 o superior y una clave de API de Claude.
- IA con ChatGPT (segunda opción): la extensión cURL de PHP y una clave de API de OpenAI.
- MCP: PrestaShop 8.2 o superior, PHP 8.1 y el módulo **PrestaShop MCP Server**.

## Instalación

1. Descarga `buhocinvoicereport-x.y.z.zip` de
   [Releases](https://github.com/Buhoc/buhocinvoicereport/releases). No uses
   «Download ZIP» de GitHub: le falta la estructura del módulo.
2. **Módulos → Gestor de módulos → Subir un módulo**.
3. Abre **Pedidos → Informe para la gestoría**.

Para otros empleados, da permiso de ver en **Parámetros avanzados → Equipo →
Permisos** (editar, para los ajustes de IA).

## Aviso de instalación

Al instalar o actualizar, el módulo envía a buhoc.com el dominio de la tienda,
su nombre y las versiones del módulo, PrestaShop y PHP, para saber cuántas
tiendas lo usan. Espera 3 segundos como mucho y nunca hace fallar la
instalación. No envía facturas, pedidos ni clientes.

## Desarrollo

- `tests/run.php`: prueba contra una tienda real (solo lee) y deja los
  archivos en una carpeta: `php tests/run.php <raíz de PrestaShop> <salida>`.
- `tools/i18n.py`: genera `translations/es.php` desde los textos del código y
  `tools/es.json`.
- `vendor/sdk/` con el SDK de Anthropic para PHP (`autoloader-suffix`
  `BuhocInvoiceReport`). No va en `vendor/`: PrestaShop carga el
  `vendor/autoload.php` de cada módulo en todas las páginas, y el SDK necesita PHP 8.1.
- `classes/BuhocInvoiceReportOpenAi.php`: llamada a ChatGPT (API Responses de
  OpenAI) con cURL, con el mismo esquema JSON que Claude.

## Novedades

Ver [CHANGELOG.md](CHANGELOG.md).

## Licencia

MIT. Ver [LICENSE](LICENSE).
