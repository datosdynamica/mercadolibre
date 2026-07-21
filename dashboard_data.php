<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ml_auth.php';
require_once __DIR__ . '/dynamica_api.php';
require_once __DIR__ . '/cfes_log.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

$vendedores = listarVendedoresAutorizados();
$vendedores_enriq = [];
foreach ($vendedores as $v) {
    $sid = $v['user_id'];
    $emp = leerEmpresaConfig($sid);
    $ps = ($emp && isset($emp['dynamica']['plugin_settings'])) ? $emp['dynamica']['plugin_settings'] : [];
    $v['empresa']       = isset($ps['emisor_razon_social']) ? trim($ps['emisor_razon_social']) : 'Sin configurar';
    $v['emp_codigo']    = isset($ps['emp_codigo'])          ? $ps['emp_codigo']                : '?';
    $v['environment']   = isset($ps['environment'])         ? $ps['environment']               : '?';
    $v['rut']           = isset($ps['emisor_rut'])          ? $ps['emisor_rut']                : '';
    $v['cae_options']   = ($emp) ? listarOpcionesCAE($emp)   : [];
    $v['cae_seleccion'] = ($emp && isset($emp['cae_seleccion'])) ? $emp['cae_seleccion'] : [];
    $vendedores_enriq[] = $v;
}

echo json_encode([
    'emisiones'  => leerEmisionesCFE(),
    'stats'      => estadisticasCFEs(),
    'vendedores' => $vendedores_enriq,
    'aliases'    => listarAliases(),
    'updated'    => date('Y-m-d H:i:s'),
], JSON_UNESCAPED_UNICODE);
