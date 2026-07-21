<?php
// ============================================================
// dashboard_api.php — Acciones del dashboard (POST)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ml_auth.php';
require_once __DIR__ . '/dynamica_api.php';
require_once __DIR__ . '/cfes_log.php';
require_once __DIR__ . '/cfe_emision.php';

header('Content-Type: application/json; charset=utf-8');

$action = isset($_POST['action']) ? $_POST['action'] : (isset($_GET['action']) ? $_GET['action'] : '');

// ============================================================
// ACCIÓN: Guardar selección de CAE
// ============================================================
if ($action === 'guardar_cae') {
    $seller_id = isset($_POST['seller_id']) ? preg_replace('/[^0-9]/', '', $_POST['seller_id']) : '';
    $cae_101   = isset($_POST['cae_101'])   ? trim($_POST['cae_101']) : '';
    $cae_111   = isset($_POST['cae_111'])   ? trim($_POST['cae_111']) : '';

    if (empty($seller_id)) {
        echo json_encode(['ok' => false, 'error' => 'seller_id requerido']);
        exit;
    }

    try {
        $seleccion = [];
        if (!empty($cae_101)) { $seleccion['101'] = $cae_101; }
        if (!empty($cae_111)) { $seleccion['111'] = $cae_111; }

        guardarSeleccionCAE($seller_id, $seleccion);
        echo json_encode(['ok' => true, 'message' => 'CAE configurado correctamente']);
    } catch (RuntimeException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ============================================================
// ACCIÓN: Reintentar emisión
// ============================================================
if ($action === 'reintentar') {
    $order_id  = isset($_POST['order_id'])  ? preg_replace('/[^0-9]/', '', $_POST['order_id'])  : '';
    $seller_id = isset($_POST['seller_id']) ? preg_replace('/[^0-9]/', '', $_POST['seller_id']) : '';

    if (empty($order_id)) {
        echo json_encode(['ok' => false, 'error' => 'order_id requerido']);
        exit;
    }

    // Resolver seller_id
    if (empty($seller_id)) {
        $vendedores = listarVendedoresAutorizados();
        if (!empty($vendedores)) {
            $seller_id = $vendedores[0]['user_id'];
        } else {
            echo json_encode(['ok' => false, 'error' => 'No hay vendedores autorizados']);
            exit;
        }
    }

    $real_seller = resolverSellerId($seller_id);
    if ($real_seller === null) {
        echo json_encode(['ok' => false, 'error' => 'Vendedor no autorizado']);
        exit;
    }

    // Consultar orden
    try {
        $datos = obtenerDatosOrdenCompletos($order_id, $real_seller);
        $orden = $datos['orden'];
        $billing_info = $datos['billing_info'];

        $status = isset($orden['status']) ? $orden['status'] : 'unknown';
        if ($status !== 'paid') {
            echo json_encode(['ok' => false, 'error' => "Orden en estado '{$status}'. Solo se facturan ordenes pagadas."]);
            exit;
        }
    } catch (RuntimeException $e) {
        echo json_encode(['ok' => false, 'error' => 'Error consultando orden: ' . $e->getMessage()]);
        exit;
    }

    // Emitir
    try {
        $resultado = emitirCFEDesdeOrden($orden, $order_id, $billing_info, $real_seller);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'error' => 'Error emitiendo: ' . $e->getMessage()]);
        exit;
    }

    // Registrar
    $resultado['order_id']  = $order_id;
    $resultado['seller_id'] = $seller_id;
    $resultado['origen']    = 'reintento';
    registrarEmisionCFE($resultado);

    if ($resultado['ok']) {
        echo json_encode([
            'ok'      => true,
            'message' => "CFE {$resultado['tipo_cfe']}/{$resultado['cfe_serie']}-{$resultado['cfe_numero']} emitido exitosamente.",
            'cfe'     => $resultado['tipo_cfe'] . '/' . $resultado['cfe_serie'] . '-' . $resultado['cfe_numero'],
        ]);
    } else {
        echo json_encode(['ok' => false, 'error' => $resultado['error']]);
    }
    exit;
}

// ============================================================
// ACCIÓN: Refrescar datos de empresa desde Dynamica
// ============================================================
if ($action === 'refrescar_empresa') {
    $seller_id = isset($_POST['seller_id']) ? preg_replace('/[^0-9]/', '', $_POST['seller_id']) : '';

    if (empty($seller_id)) {
        echo json_encode(['ok' => false, 'error' => 'seller_id requerido']);
        exit;
    }

    try {
        $config = obtenerEmpresaConfig($seller_id, true);
        $ps = isset($config['dynamica']['plugin_settings']) ? $config['dynamica']['plugin_settings'] : [];
        echo json_encode([
            'ok'      => true,
            'message' => 'Datos actualizados',
            'empresa' => isset($ps['emisor_razon_social']) ? trim($ps['emisor_razon_social']) : '',
        ]);
    } catch (RuntimeException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Accion no reconocida: ' . $action]);
