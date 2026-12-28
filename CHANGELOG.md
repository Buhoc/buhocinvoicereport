# Historial de cambios

## 1.1.3

- La clave de API se guarda cifrada en la base de datos (AES-256-GCM); la que ya tenías se cifra al actualizar y sigue siendo la misma. Protege si alguien se lleva una copia de la base de datos, no si controla los archivos del servidor. Si la tienda se migra sin conservar su clave de cifrado (`cookie_key`), hay que volver a poner la clave.
- Aviso por correo a la tienda y a sus SuperAdmin activos cuando se añade, sustituye o borra la clave en el panel, y cuando el módulo encuentra una clave sin cifrar puesta fuera del panel. El correo solo lleva los 4 últimos caracteres.
- Mensajes distintos cuando Claude u OpenAI rechazan la petición por venir de una IP no permitida o por haber llegado al tope de gasto. Antes parecía que la clave era incorrecta o que el servicio estaba ocupado.

## 1.1.2

- La explicación con IA pide ahora el permiso de editar en la pestaña del informe. Antes bastaba con el de ver, y cada explicación gasta de la clave de la tienda. Ver y exportar el informe sigue igual.

## 1.1.1

- Si falta la clave de Claude, el aviso recuerda que se puede elegir ChatGPT en los mismos ajustes.
- El apartado de las herramientas MCP pasa a «Pregunta por tus facturas desde Claude (o ChatGPT)»: además de Claude Desktop y claude.ai, funcionan con ChatGPT y otros asistentes compatibles con MCP si el servidor MCP de la tienda está publicado por HTTPS.
- Solo cambian textos; ajustes y tablas no cambian.

## 1.1.0

- ChatGPT (OpenAI) como segunda opción para la explicación con IA. Claude sigue siendo el proveedor por defecto y el recomendado; quien ya paga OpenAI puede elegir ChatGPT en los ajustes de IA, con su clave y su modelo (GPT-6.2 Sol, GPT-6.2 Astra o GPT-6.1 Terra).
- La clave de OpenAI de otro módulo de Buhoc se usa sola, igual que la de Claude. Las dos claves no se confunden: una clave de Claude no se acepta como de OpenAI ni al revés.
- ChatGPT funciona también con PHP inferior a 8.1 (se llama con cURL, sin SDK). OpenAI no guarda las peticiones.
- El presupuesto mensual y la tarjeta de gasto cuentan los dos proveedores.
- Al actualizar, las tiendas siguen con Claude y conservan su clave, su modelo y su presupuesto.

## 1.0.2

- Al actualizar, avisa a Buhoc del dominio de la tienda, su nombre y las versiones del módulo, PrestaShop y PHP, como al instalar y como los demás módulos de Buhoc. La 1.0.1 no lo hacía. No envía facturas, pedidos ni clientes.

## 1.0.1

- Con PHP inferior a 8.1 (PrestaShop 1.7.8, y 8.0 u 8.1 con PHP 7.4 u 8.0), toda la tienda respondía con un error HTTP 500 aunque las páginas se veían bien. PrestaShop carga el `vendor/autoload.php` de cada módulo activo y el del SDK de Claude exigía PHP 8.1. El SDK pasa a `vendor/sdk/` y solo se carga al usar la IA; en PrestaShop 9 deja de cargarse en cada página. La actualización borra los archivos antiguos.
- Las facturas con productos sin IVA (exportaciones, ventas exentas) salían con el desglose incompleto: PrestaShop no guarda esas líneas en el desglose de impuestos. Ahora la parte sin IVA va al 0 %.
- Si un pedido guarda el IVA del transporte a 0 pero lo cobra, el tipo se calcula con los importes y no aparece en el 0 %.
- Probado en PrestaShop 1.7.8.11 con PHP 7.4 y en 9.2.2 con PHP 8.5.

## 1.0.0

Primera versión pública de Buhoc Informe de facturas para la gestoría.

- Informe de todas las facturas y abonos de un periodo, por fecha de factura o de pedido, con botones para este mes, el mes pasado, los dos últimos trimestres y los dos últimos años. Multitienda.
- Desglose de IVA de cada factura calculado igual que la factura PDF de PrestaShop; abonos en negativo y repartidos por tipo de IVA.
- Resumen de IVA por tipo (facturas menos abonos), ventas por zona y país (nacional, Canarias, Ceuta y Melilla, UE a empresas, UE a consumidores OSS y fuera de la UE) y detalle de líneas.
- 17 comprobaciones con semáforo: saltos y duplicados en la numeración, fechas fuera de orden, pedidos sin factura, facturas que no coinciden con el pedido o con sus pagos, desglose que no suma, abonos sin factura o mayores que el pedido, empresas sin NIF, NIF con letra de control incorrecta, IVA que no encaja con el país y más.
- Descarga en Excel (una hoja por informe, con números, fechas y filtros), PDF y CSV con punto y coma y coma decimal. Registro de quién descarga qué periodo.
- Explicación con Claude de los avisos del periodo, con los pasos para corregirlos y el correo para la gestoría. Sin nombres ni NIF de clientes salvo que se active. Clave compartida con los demás módulos de Buhoc, presupuesto mensual y tarjeta de gasto.
- Cuatro herramientas de solo lectura y dos prompts para PrestaShop MCP Server (PrestaShop 8.2 o superior).
- Guía de instalación y uso en PDF, en español e inglés, enlazada desde el pie.
- Al instalar, avisa a Buhoc del dominio de la tienda, su nombre y las versiones del módulo, PrestaShop y PHP. No envía facturas, pedidos ni clientes.
