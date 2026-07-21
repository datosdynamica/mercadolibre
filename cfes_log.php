<?php
// ============================================================
// cfes_log.php — Registro estructurado de CFEs emitidos
// ============================================================
// Almacena cada emisión en cfes_emitidos.json para que el dashboard
// pueda mostrar el historial con todos los datos (incluido link de
// representación impresa).
// ============================================================

declare(strict_types=1);

if (!defined('CFES_LOG_FILE')) {
    define('CFES_LOG_FILE', __DIR__ . '/cfes_emitidos.json');
}

/**
 * Registra una emisión de CFE en el archivo JSON.
 *
 * @param array $datos Datos completos de la emisión
 */
function registrarEmisionCFE(array $datos)
{
    $entrada = [
        'timestamp'         => date('Y-m-d H:i:s'),
        'order_id'          => isset($datos['order_id'])     ? (string)$datos['order_id']     : '',
        'seller_id'         => isset($datos['seller_id'])    ? (string)$datos['seller_id']    : '',
        'origen'            => isset($datos['origen'])       ? $datos['origen']               : 'webhook', // webhook | manual
        'tipo_cfe'          => isset($datos['tipo_cfe'])     ? (int)$datos['tipo_cfe']        : 0,
        'serie'             => isset($datos['cfe_serie'])    ? $datos['cfe_serie']            : '',
        'numero'            => isset($datos['cfe_numero'])   ? (int)$datos['cfe_numero']      : 0,
        'cfe_status'        => isset($datos['cfe_status'])   ? $datos['cfe_status']           : '',
        'cfe_status_label'  => statusLabel(isset($datos['cfe_status']) ? $datos['cfe_status'] : ''),
        'estado'            => !empty($datos['ok']) ? 'ok' : (isset($datos['estado']) && $datos['estado'] === 'pendiente' ? 'pendiente' : 'error'),
        'currency'          => isset($datos['currency'])     ? $datos['currency']             : 'UYU',
        'total'             => isset($datos['total_pagar']) ? (float)$datos['total_pagar']    : 0,
        'neto'              => isset($datos['neto_total'])  ? (float)$datos['neto_total']     : 0,
        'iva'               => isset($datos['iva_total'])   ? (float)$datos['iva_total']      : 0,
        'receptor'          => isset($datos['rcp_nombre'])  ? $datos['rcp_nombre']            : '',
        'receptor_doc'      => isset($datos['rcp_doc'])     ? $datos['rcp_doc']               : '',
        'rep_impresa_url'   => isset($datos['rep_impresa']) ? $datos['rep_impresa']           : '',
        'cfe_msg_dsc'       => isset($datos['cfe_msg_dsc']) ? $datos['cfe_msg_dsc']           : '',
        'enc_msg_dsc'       => isset($datos['enc_msg_dsc']) ? $datos['enc_msg_dsc']           : '',
        'error'             => isset($datos['error'])       ? $datos['error']                 : '',
    ];

    // Leer archivo existente (con bloqueo)
    $fp = fopen(CFES_LOG_FILE, 'c+');
    if (!$fp) {
        return false;
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }

    // Leer contenido actual
    $contenido = stream_get_contents($fp);
    $emisiones = json_decode($contenido, true);
    if (!is_array($emisiones)) {
        $emisiones = [];
    }

    // Agregar nueva entrada al inicio (más reciente primero)
    array_unshift($emisiones, $entrada);

    // Limitar a 500 entradas para no crecer infinitamente
    if (count($emisiones) > 500) {
        $emisiones = array_slice($emisiones, 0, 500);
    }

    // Reescribir
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($emisiones, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    return true;
}

/**
 * Lee todas las emisiones registradas.
 */
function leerEmisionesCFE()
{
    if (!file_exists(CFES_LOG_FILE)) {
        return [];
    }

    $contenido = file_get_contents(CFES_LOG_FILE);
    $data = json_decode($contenido, true);

    return is_array($data) ? $data : [];
}

/**
 * Mapea CFEStatus a etiqueta legible.
 */
function statusLabel($status)
{
    $labels = [
        '1' => 'Importado',
        '2' => 'Firmado',
        '3' => 'Rechazado',
        '4' => 'Enviado a DGI',
        '5' => 'Autorizado',
        '6' => 'Anulado',
    ];
    return isset($labels[$status]) ? $labels[$status] : 'Desconocido';
}

/**
 * Calcula estadísticas para el dashboard.
 */
function estadisticasCFEs()
{
    $emisiones = leerEmisionesCFE();
    $total     = count($emisiones);
    $ok        = 0;
    $error     = 0;
    $pendiente = 0;
    $hoy       = 0;
    $semana    = 0;
    $monto_total_uyu = 0;
    $por_tipo = ['101' => 0, '111' => 0];

    $hoy_str = date('Y-m-d');
    $hace_7 = strtotime('-7 days');

    foreach ($emisiones as $e) {
        if ($e['estado'] === 'ok') {
            $ok++;
            if (isset($e['currency']) && $e['currency'] === 'UYU') {
                $monto_total_uyu += $e['total'];
            }
        } elseif ($e['estado'] === 'pendiente') {
            $pendiente++;
        } else {
            $error++;
        }

        if (strpos($e['timestamp'], $hoy_str) === 0) {
            $hoy++;
        }
        if (strtotime($e['timestamp']) >= $hace_7) {
            $semana++;
        }

        $tipo_key = (string)$e['tipo_cfe'];
        if (isset($por_tipo[$tipo_key])) {
            $por_tipo[$tipo_key]++;
        }
    }

    return [
        'total'           => $total,
        'ok'              => $ok,
        'error'           => $error,
        'pendiente'       => $pendiente,
        'hoy'             => $hoy,
        'semana'          => $semana,
        'monto_total_uyu' => $monto_total_uyu,
        'por_tipo'        => $por_tipo,
    ];
}
