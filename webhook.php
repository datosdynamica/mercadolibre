<?php
// ============================================================
// webhook.php v4.1 — Solo procesa ventas PAGADAS
// ============================================================

declare(strict_types=1);

ignore_user_abort(true);
ob_start();
http_response_code(200);
echo ' ';
$size = ob_get_length();
header('Content-Length: ' . $size);
header('Connection: close');
header('Content-Type: text/plain');
ob_end_flush();
flush();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ml_auth.php';
require_once __DIR__ . '/dynamica_api.php';
require_once __DIR__ . '/cfes_log.php';
require_once __DIR__ . '/cfe_emision.php';

function writeVentasLog($m) { file_put_contents(VENTAS_LOG_FILE, '['.date('Y-m-d H:i:s').'] '.$m.PHP_EOL, FILE_APPEND|LOCK_EX); }
function writeErrorLog($m) { file_put_contents(WEBHOOK_ERROR_FILE, '['.date('Y-m-d H:i:s').'] ERROR: '.$m.PHP_EOL, FILE_APPEND|LOCK_EX); }

// PASO 1: Leer payload
$raw = file_get_contents('php://input');
if (empty($raw)) { exit; }

$payload = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE) { exit; }

$topic     = isset($payload['topic'])    ? $payload['topic']    : '';
$resource  = isset($payload['resource']) ? $payload['resource'] : '';
$seller_id = isset($payload['user_id'])  ? (string)$payload['user_id'] : '';

if ($topic !== 'orders_v2' || empty($resource) || empty($seller_id)) { exit; }

$order_id = preg_replace('/[^0-9]/', '', $resource);
if (empty($order_id)) { exit; }

writeErrorLog("Webhook: order={$order_id}, seller={$seller_id}");

// PASO 2: Resolver seller_id
$real_seller_id = resolverSellerId($seller_id);
if ($real_seller_id === null) {
    writeErrorLog("Vendedor {$seller_id} no autorizado.");
    exit;
}

// PASO 3: Verificar config de empresa
$empresa = leerEmpresaConfig($real_seller_id);
if ($empresa === null) {
    writeErrorLog("Sin config empresa para {$real_seller_id}.");
    exit;
}

$ps = isset($empresa['dynamica']['plugin_settings']) ? $empresa['dynamica']['plugin_settings'] : [];
$empresa_nombre = isset($ps['emisor_razon_social']) ? trim($ps['emisor_razon_social']) : '';

// PASO 4: Consultar orden + billing_info
// PASO 4: LOCK ATÓMICO — prevenir procesamiento duplicado por webhooks simultáneos
$lock_dir = __DIR__ . '/locks';
if (!is_dir($lock_dir)) { @mkdir($lock_dir, 0700, true); }
$lock_file = $lock_dir . '/order_' . $order_id . '.lock';

$lock_fp = @fopen($lock_file, 'x'); // 'x' falla si el archivo YA existe
if ($lock_fp === false) {
    // Otro proceso ya está manejando esta orden
    writeErrorLog("Orden {$order_id} ya en proceso (lock). Ignorando webhook duplicado.");
    exit;
}
fwrite($lock_fp, date('Y-m-d H:i:s'));
fclose($lock_fp);

// Consultar orden + billing_info
try {
    $datos = obtenerDatosOrdenCompletos($order_id, $real_seller_id);
    $order = $datos['orden'];
    $billing_info = $datos['billing_info'];
} catch (RuntimeException $e) {
    writeErrorLog("Error orden {$order_id}: " . $e->getMessage());
    @unlink($lock_file);
    exit;
}

// PASO 5: SOLO ventas PAGADAS — ignorar todo lo demás silenciosamente
$status = isset($order['status']) ? $order['status'] : 'unknown';
if ($status !== 'paid') {
    writeErrorLog("Orden {$order_id} estado '{$status}' — ignorada.");
    exit;
}

// PASO 6: Verificar duplicados
$previas = leerEmisionesCFE();
foreach ($previas as $em) {
    if ($em['order_id'] === $order_id && $em['estado'] === 'ok') {
        writeErrorLog("Orden {$order_id} ya procesada.");
        exit;
    }
}

// PASO 7: Emitir CFE
writeVentasLog("Procesando orden {$order_id} | {$empresa_nombre}");

try {
    $resultado = emitirCFEDesdeOrden($order, $order_id, $billing_info, $real_seller_id);
} catch (Exception $e) {
    writeErrorLog("Excepcion CFE orden {$order_id}: " . $e->getMessage());
    registrarEmisionCFE([
        'order_id' => $order_id, 'seller_id' => $seller_id,
        'origen' => 'webhook', 'ok' => false, 'error' => $e->getMessage(),
        'rcp_nombre' => isset($order['buyer']['first_name']) ? trim($order['buyer']['first_name'] . ' ' . (isset($order['buyer']['last_name']) ? $order['buyer']['last_name'] : '')) : '',
        'total_pagar' => isset($order['total_amount']) ? (float)$order['total_amount'] : 0,
        'currency' => isset($order['currency_id']) ? $order['currency_id'] : 'UYU',
    ]);
    writeVentasLog("EMISION ERROR | Orden #{$order_id} | {$empresa_nombre} | " . $e->getMessage());
    exit;
}

// PASO 8: Registrar resultado
$resultado['order_id']  = $order_id;
$resultado['seller_id'] = $seller_id;
$resultado['origen']    = 'webhook';
registrarEmisionCFE($resultado);

// PASO 9: Loguear
$t = $resultado['tipo_cfe']; $s = $resultado['cfe_serie']; $n = $resultado['cfe_numero'];
$c = $resultado['currency']; $p = $resultado['total_pagar']; $r = $resultado['rcp_nombre'];

if ($resultado['ok']) {
    writeVentasLog("EMISION OK | CFE {$t}/{$s}-{$n} | Orden #{$order_id} | {$empresa_nombre} | {$r} | {$c} {$p}");
} else {
    writeVentasLog("EMISION ERROR | Orden #{$order_id} | {$empresa_nombre} | {$resultado['error']}");
}

exit;
