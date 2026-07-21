<?php
// ============================================================
// config.php v4.0 — Multi-tenant con API Dynamica
// ============================================================

date_default_timezone_set('America/Montevideo');

// ============================================================
// MERCADO LIBRE — Credenciales de la App (Dynamica)
// ============================================================

define('ML_CLIENT_ID',     getenv('ML_CLIENT_ID') ?: 'CHANGE_ME');
define('ML_CLIENT_SECRET', getenv('ML_CLIENT_SECRET') ?: 'CHANGE_ME');
define('ML_REDIRECT_URI',  'https://www.datosdynamica.net/plugin/mercadolibre/ml_callback.php');
define('ML_TOKEN_URL',     'https://api.mercadolibre.com/oauth/token');
define('ML_API_BASE',      'https://api.mercadolibre.com');

// ============================================================
// DYNAMICA API — Endpoint para datos de empresa
// ============================================================

define('DYNAMICA_API_URL',  'https://www.datosdynamica.net/woocommerce');

// ============================================================
// INVOICY — URLs (el resto viene de la API de Dynamica)
// ============================================================

define('INVOICY_WSDL_TEST', 'https://appuypruebas.migrate.info/InvoiCy/aws_emissionfactura.aspx?WSDL');
define('INVOICY_WSDL_PROD', 'https://appuy.migrate.info/InvoiCy/aws_emissionfactura.aspx?WSDL');
define('INVOICY_EMPPK',     getenv('INVOICY_EMPPK') ?: 'CHANGE_ME');

function invoicy_wsdl_url($env = 'sandbox')
{
    return ($env === 'production') ? INVOICY_WSDL_PROD : INVOICY_WSDL_TEST;
}

// ============================================================
// DIRECTORIOS
// ============================================================

define('ML_TOKENS_DIR',  __DIR__ . '/ml_tokens');
define('EMPRESAS_DIR',   __DIR__ . '/empresas');

// ============================================================
// CFE — Constantes globales (no dependen de la empresa)
// ============================================================

define('IVA_TASA_BASICA',   0.22);
define('IVA_TASA_MINIMA',   0.10);
define('CFE_101_UMBRAL_ID', 10000);
define('CFE_ADENDA_ML',     'Venta realizada a través de Mercado Libre.');

// ============================================================
// MIDDLEWARE
// ============================================================

define('MIDDLEWARE_VERSION',  '4.0.0');
define('VENTAS_LOG_FILE',     __DIR__ . '/ventas_log.txt');
define('WEBHOOK_ERROR_FILE',  __DIR__ . '/webhook_errors.txt');
