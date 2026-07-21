# Plugin Mercado Libre - Dynamica

Proyecto publicado por Leonardo Navarro.

## Que es este proyecto

Este repositorio contiene el plugin operativo que conecta Mercado Libre con Dynamica para automatizar la recepcion de ventas, consultar la configuracion fiscal del emisor y disparar la emision del CFE segun la informacion de cada empresa vinculada.

La fuente se tomo desde el servidor de produccion, dejando solamente el codigo del plugin activo. No se incluyeron tokens, carpetas de runtime, logs, cache, archivos historicos ni datos sensibles.

## Ruta productiva usada como base

- Servidor: `www.datosdynamica.net`
- Ruta del plugin: `/var/www/plugin/mercadolibre`

## Alcance funcional

- Vinculacion OAuth de cuentas de Mercado Libre.
- Renovacion y uso de tokens de acceso.
- Recepcion de webhooks de ordenes pagadas.
- Consulta de datos de empresa contra la API de Dynamica.
- Preparacion y envio de emision electronica hacia InvoiCy / Migrate.
- Vista de dashboard y consultas auxiliares del plugin.

## Archivos principales

- `ml_vincular.php`: inicia la vinculacion del vendedor con Dynamica y Mercado Libre.
- `ml_callback.php`: recibe el callback OAuth y guarda la configuracion inicial.
- `ml_auth.php`: maneja autenticacion, renovacion y lectura de tokens.
- `webhook.php`: procesa los webhooks de ventas pagadas.
- `cfe_emision.php`: arma la estructura de emision del documento.
- `cfes_log.php`: registra el resultado de las emisiones.
- `dynamica_api.php`: consulta datos de empresa y parametros fiscales desde Dynamica.
- `migrateInvoicyServices.php`: encapsula el consumo SOAP hacia InvoiCy.
- `dashboard.php`, `dashboard_api.php`, `dashboard_data.php`: panel operativo del plugin.
- `emitir_factura.php`: apoyo para emisiones manuales o controladas del flujo.
- `config.php`: configuracion central del plugin.

## Que no se subio

Para dejar el repositorio limpio y seguro, se excluyeron:

- carpetas de tokens y datos por empresa
- locks de ejecucion
- logs y archivos JSON generados en runtime
- scripts de prueba, instalacion o migracion interna
- credenciales reales de Mercado Libre e InvoiCy

## Configuracion esperada

Antes de usar este codigo en otro ambiente, hay que completar en `config.php` los valores sensibles mediante variables de entorno o reemplazo controlado:

- `ML_CLIENT_ID`
- `ML_CLIENT_SECRET`
- `INVOICY_EMPPK`

Tambien hay que revisar:

- URL de callback
- URL base de la API de Dynamica
- endpoints de InvoiCy segun ambiente

## Nota tecnica

El codigo mantiene compatibilidad con el estilo legado del proyecto productivo. Por eso se conservo la estructura original del plugin y no se reordeno artificialmente.

## Autor

Realizado por Leonardo Navarro.
