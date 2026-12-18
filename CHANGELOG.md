# Historial de cambios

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
