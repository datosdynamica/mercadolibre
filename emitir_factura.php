<?php
// ============================================================
// emitir_factura.php v2.1 — Interfaz web de emisión de CFE
// ============================================================
// Herramienta de diagnóstico y emisión manual.
// La lógica core está en cfe_emision.php (compartida con webhook.php).
// USO: emitir_factura.php?order_id=2000015790662286
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ml_auth.php';
require_once __DIR__ . '/dynamica_api.php';
require_once __DIR__ . '/cfes_log.php';
require_once __DIR__ . '/cfe_emision.php';

// ============================================================
// HELPERS
// ============================================================

function abortarConError($code, $titulo, $detalle)
{
    http_response_code($code);
    echo "<!DOCTYPE html><html lang='es'><head><meta charset='UTF-8'><title>Error {$code}</title>
          <style>body{font-family:Arial,sans-serif;max-width:680px;margin:60px auto;padding:20px;}
          .box{border:2px solid #cc0000;border-radius:10px;padding:24px;background:#fff8f8;}
          h2{color:#cc0000;margin-bottom:10px;}pre{background:#f5f5f5;padding:12px;border-radius:6px;
          font-size:0.85em;overflow-x:auto;white-space:pre-wrap;}</style></head><body>
          <div class='box'><h2>" . htmlspecialchars($titulo) . "</h2>
          <pre>" . htmlspecialchars($detalle) . "</pre></div></body></html>";
    exit;
}

// ============================================================
// PASO 0: VALIDAR ORDER_ID (STRING)
// ============================================================

$order_id = '';
if (!empty($_GET['order_id'])) {
    $order_id = preg_replace('/[^0-9]/', '', $_GET['order_id']);
}
if (empty($order_id) && defined('ML_ORDER_ID_TEST')) {
    $order_id = ML_ORDER_ID_TEST;
}
if (empty($order_id)) {
    abortarConError(400, 'Order ID requerido', 'Usa ?order_id=XXXXXXXXXX en la URL.');
}

// Seller ID opcional (para multi-tenant). Si no viene, usa el test.
$seller_id = '';
if (!empty($_GET['seller_id'])) {
    $seller_id = preg_replace('/[^0-9]/', '', $_GET['seller_id']);
}
if (empty($seller_id)) {
    // Usar el primer vendedor autorizado
    $vendedores = listarVendedoresAutorizados();
    if (!empty($vendedores)) {
        $seller_id = $vendedores[0]['user_id'];
    } else {
        abortarConError(400, 'Sin vendedores', 'No hay vendedores autorizados. Ve a ml_vincular.php');
    }
}

// ============================================================
// PASO 1: CONSULTAR ORDEN + BILLING_INFO A ML
// ============================================================

try {
    $datos = obtenerDatosOrdenCompletos($order_id, $seller_id);
    $orden = $datos['orden'];
    $billing_info = $datos['billing_info'];
} catch (RuntimeException $e) {
    $msg = $e->getMessage();
    if (strpos($msg, '404') !== false) {
        abortarConError(404, 'Orden no encontrada', "La orden #{$order_id} no existe en ML.");
    }
    if (strpos($msg, 'invalid_grant') !== false || strpos($msg, 'Refresh token') !== false) {
        abortarConError(401, 'Token expirado', 'El vendedor debe re-autorizar la app. ' . $msg);
    }
    abortarConError(503, 'Error al consultar ML', $msg);
}

// ============================================================
// PASO 2: EMITIR CFE (usa cfe_emision.php)
// ============================================================

try {
    $r = emitirCFEDesdeOrden($orden, $order_id, $billing_info, $seller_id);
} catch (RuntimeException $e) {
    abortarConError(500, 'Error interno al emitir CFE', $e->getMessage());
}

// Registrar emisión en cfes_emitidos.json
$r['order_id']  = $order_id;
$r['seller_id'] = $seller_id;
$r['origen']    = 'manual';
registrarEmisionCFE($r);

// Loguear
$log_file = VENTAS_LOG_FILE;
$log_estado = $r['ok'] ? 'OK' : 'ERROR';
$log_msg = "EMISION {$log_estado} | CFE {$r['tipo_cfe']}/{$r['cfe_serie']}-{$r['cfe_numero']} | Orden ML #{$order_id} | {$r['rcp_nombre']} | {$r['currency']} {$r['total_pagar']} | Status: {$r['cfe_status']}";
$log_linea = '[' . date('Y-m-d H:i:s') . '] ' . $log_msg . PHP_EOL;
file_put_contents($log_file, $log_linea, FILE_APPEND | LOCK_EX);

// ============================================================
// PASO 3: EXTRAER DATOS PARA LA VISTA
// ============================================================

$tipo_cfe         = $r['tipo_cfe'];
$cfe_serie        = $r['cfe_serie'];
$cfe_numero       = $r['cfe_numero'];
$cfe_status       = $r['cfe_status'];
$cfe_msg_cod      = $r['cfe_msg_cod'];
$cfe_msg_dsc      = $r['cfe_msg_dsc'];
$enc_msg_cod      = $r['enc_msg_cod'];
$enc_msg_dsc      = $r['enc_msg_dsc'];
$error_soap       = $r['error_soap'];
$xml_raw          = $r['xml_raw'];
$rcp_nombre       = $r['rcp_nombre'];
$rcp_doc          = $r['rcp_doc'];
$email            = isset($orden['buyer']['email']) ? $orden['buyer']['email'] : '';
$estado_orden     = $r['estado_orden'];
$currency         = $r['currency'];
$neto_total       = $r['neto_total'];
$iva_total        = $r['iva_total'];
$tot_total        = $r['tot_total'];
$tot_pagar        = $r['total_pagar'];
$costo_envio      = $r['costo_envio'];
$items_procesados = $r['items_procesados'];
$advertencia_id   = $r['advertencia_id'];
$emision_ok       = $r['ok'];

// Tipo doc receptor
$data_invoicy = $r['data_invoicy'];
$rcp_tipo_doc = isset($data_invoicy[44]) ? $data_invoicy[44] : '';

// Status labels
$status_labels = [
    '1' => ['Importado', '#c47a00', '#fff7e0'],
    '2' => ['Firmado',   '#0066cc', '#e8f0ff'],
    '3' => ['Rechazado', '#cc0000', '#ffeaea'],
    '4' => ['Enviado a DGI', '#c47a00', '#fff0e0'],
    '5' => ['Autorizado',    '#00a650', '#e8f8ef'],
    '6' => ['Anulado',       '#666',    '#f0f0f0'],
];
$status_info = isset($status_labels[$cfe_status]) ? $status_labels[$cfe_status] : ['Desconocido (' . $cfe_status . ')', '#666', '#f5f5f5'];

// ============================================================
// RENDERIZAR HTML
// ============================================================
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CFE <?= $tipo_cfe ?>/<?= htmlspecialchars($cfe_serie) ?>-<?= $cfe_numero ?> — Orden #<?= htmlspecialchars($order_id) ?></title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f0f2f5; color: #333; padding: 28px 18px; }
        .wrap { max-width: 860px; margin: 0 auto; }
        header { display: flex; align-items: center; gap: 12px; margin-bottom: 22px; flex-wrap: wrap; }
        header .logo { background: #ffe600; font-weight: 800; padding: 6px 14px; border-radius: 6px; }
        header h1 { font-size: 1.2em; color: #444; }
        header .env-badge { margin-left: auto; background: #f90; color: #fff; font-size: 0.78em;
                            font-weight: 700; padding: 3px 10px; border-radius: 12px; }
        .card { background: #fff; border-radius: 12px; padding: 22px 26px; margin-bottom: 18px;
                box-shadow: 0 2px 8px rgba(0,0,0,.07); }
        .card h2 { font-size: 0.82em; text-transform: uppercase; letter-spacing: .8px;
                   color: #888; margin-bottom: 14px; padding-bottom: 8px; border-bottom: 1px solid #eee; }
        .result-badge { display: flex; align-items: center; gap: 16px; padding: 16px 20px;
                        border-radius: 10px; margin-bottom: 18px; font-size: 1.25em; font-weight: 700; border: 2px solid; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .grid-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; }
        .field { background: #f8f9fa; border-radius: 8px; padding: 10px 14px; }
        .field .lbl { font-size: .73em; color: #999; text-transform: uppercase; letter-spacing: .4px; }
        .field .val { font-size: .97em; font-weight: 600; color: #222; margin-top: 3px; word-break: break-word; }
        table { width: 100%; border-collapse: collapse; font-size: .89em; }
        thead th { background: #f0f2f5; text-align: left; padding: 9px 12px;
                   font-size: .78em; text-transform: uppercase; color: #888; }
        tbody td { padding: 9px 12px; border-bottom: 1px solid #f0f0f0; }
        td.num { text-align: right; font-family: monospace; }
        .fin-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f0f0f0; font-size: .93em; }
        .fin-row:last-child { border-bottom: none; }
        .fin-row.total .lbl-f { font-weight: 700; }
        .fin-row.total .val-f { color: #009ee3; font-size: 1.1em; font-weight: 700; font-family: monospace; }
        .lbl-f { color: #666; }
        .val-f { font-family: monospace; font-weight: 600; }
        .xml-block { background: #0d1117; color: #79c0ff; border-radius: 10px; padding: 16px 18px;
                     font-family: 'Consolas', monospace; font-size: .82em; line-height: 1.6; white-space: pre; overflow-x: auto; }
        .alerta { background: #fff3cd; border: 1px solid #ffc107; border-radius: 8px;
                  padding: 12px 16px; font-size: .88em; color: #856404; margin-bottom: 16px; }
        .error-box { background: #ffeaea; border: 1px solid #f5c6c6; border-radius: 8px;
                     padding: 14px 16px; color: #cc0000; font-size: .9em; }
        code { background: #f0f0f0; padding: 2px 6px; border-radius: 4px; font-size: .9em; }
        a.btn-link { display: inline-block; margin-top: 14px; padding: 8px 20px; background: #009ee3;
                     color: #fff; border-radius: 8px; text-decoration: none; font-size: .9em; font-weight: 600; }
        a.btn-link:hover { opacity: .85; }
        footer { text-align: center; font-size: .77em; color: #bbb; margin-top: 10px; }
    </style>
</head>
<body>
<div class="wrap">

<header>
    <div class="logo">ML &rarr; DFE</div>
    <h1>Emision CFE <?= $tipo_cfe === 111 ? 'e-Factura' : 'e-Ticket' ?> &mdash; Orden #<?= htmlspecialchars($order_id) ?></h1>
    <span class="env-badge"><?= strtoupper(INVOICY_ENV) ?></span>
</header>

<?php if ($advertencia_id): ?>
<div class="alerta">
    <strong>Aviso:</strong> Monto supera <?= number_format(CFE_101_UMBRAL_ID, 0, ',', '.') ?> <?= $currency ?>.
    Sin documento del comprador. Se emite como e-Ticket CONSUMIDOR FINAL.
</div>
<?php endif; ?>

<div class="card">
    <h2>Resultado InvoiCy</h2>
<?php if ($error_soap): ?>
    <div class="error-box"><strong>Error SOAP</strong><br><?= htmlspecialchars($error_soap) ?></div>
<?php elseif (!empty($enc_msg_dsc) && !$emision_ok): ?>
    <div class="error-box"><strong>Error InvoiCy (<?= htmlspecialchars($enc_msg_cod) ?>)</strong><br><?= htmlspecialchars($enc_msg_dsc) ?></div>
<?php elseif ($cfe_status !== null): ?>
    <div class="result-badge" style="border-color:<?= $status_info[1] ?>;background:<?= $status_info[2] ?>;color:<?= $status_info[1] ?>;">
        <?= htmlspecialchars($status_info[0]) ?>
        <span style="font-size:.65em;font-weight:400;color:#555;margin-left:8px;">CFE <?= htmlspecialchars($tipo_cfe . '/' . $cfe_serie . '-' . $cfe_numero) ?></span>
    </div>
    <?php if ($cfe_msg_dsc): ?>
    <div class="alerta" style="margin-top:0">Mensaje: <strong><?= htmlspecialchars($cfe_msg_dsc) ?></strong> <?= $cfe_msg_cod ? '(Cod: ' . htmlspecialchars($cfe_msg_cod) . ')' : '' ?></div>
    <?php endif; ?>
    <div class="grid-3" style="margin-top:14px;">
        <div class="field"><div class="lbl">Tipo CFE</div><div class="val"><?= $tipo_cfe === 111 ? '111 - e-Factura' : '101 - e-Ticket' ?></div></div>
        <div class="field"><div class="lbl">Serie / Nro</div><div class="val"><?= htmlspecialchars($cfe_serie) ?>-<?= $cfe_numero ?></div></div>
        <div class="field"><div class="lbl">Estado</div><div class="val"><?= htmlspecialchars($status_info[0]) ?></div></div>
    </div>
<?php else: ?>
    <div class="alerta">Respuesta sin datos de estado. Revisa el XML abajo.</div>
<?php endif; ?>
</div>

<div class="card">
    <h2>Orden Mercado Libre</h2>
    <div class="grid-3">
        <div class="field"><div class="lbl">Order ID</div><div class="val"><?= htmlspecialchars($order_id) ?></div></div>
        <div class="field"><div class="lbl">Estado ML</div><div class="val"><?= htmlspecialchars($estado_orden) ?></div></div>
        <div class="field"><div class="lbl">Moneda</div><div class="val"><?= htmlspecialchars($currency) ?></div></div>
    </div>
</div>

<div class="card">
    <h2>Receptor del comprobante</h2>
    <div class="grid-2">
        <div class="field"><div class="lbl">Nombre</div><div class="val"><?= htmlspecialchars($rcp_nombre) ?></div></div>
        <div class="field"><div class="lbl">Email</div><div class="val"><?= htmlspecialchars($email ? $email : '---') ?></div></div>
        <div class="field"><div class="lbl">Tipo Doc</div><div class="val"><?php
            $tipos_map = ['2' => 'RUT', '3' => 'C.I.', '4' => 'Otros', '5' => 'Pasaporte', '6' => 'DNI'];
            echo $rcp_tipo_doc ? htmlspecialchars(isset($tipos_map[$rcp_tipo_doc]) ? $tipos_map[$rcp_tipo_doc] : $rcp_tipo_doc) : '--- (Sin doc)';
        ?></div></div>
        <div class="field"><div class="lbl">Nro Doc</div><div class="val"><?= htmlspecialchars($rcp_doc ? $rcp_doc : '--- (CONSUMIDOR FINAL)') ?></div></div>
    </div>
</div>

<div class="card">
    <h2>Detalle de productos</h2>
    <table>
        <thead><tr><th>Codigo</th><th>Descripcion</th><th style="text-align:right">Cant.</th><th style="text-align:right">P.Unit</th><th style="text-align:right">Neto</th><th style="text-align:right">IVA</th><th style="text-align:right">Subtotal</th></tr></thead>
        <tbody>
        <?php foreach ($items_procesados as $ip): ?>
        <tr>
            <td><code style="font-size:.8em"><?= htmlspecialchars($ip['item_id']) ?></code></td>
            <td><?= htmlspecialchars($ip['titulo']) ?></td>
            <td class="num"><?= number_format($ip['cantidad'], 0) ?></td>
            <td class="num"><?= number_format($ip['precio_u'], 2, ',', '.') ?></td>
            <td class="num"><?= number_format($ip['neto'], 2, ',', '.') ?></td>
            <td class="num"><?= number_format($ip['iva'], 2, ',', '.') ?></td>
            <td class="num"><strong><?= number_format($ip['monto'], 2, ',', '.') ?></strong></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h2>Desglose financiero DGI</h2>
    <div class="fin-row"><span class="lbl-f">Neto gravado (22%)</span><span class="val-f"><?= $currency ?> <?= number_format($neto_total, 2, ',', '.') ?></span></div>
    <div class="fin-row"><span class="lbl-f">IVA 22%</span><span class="val-f"><?= $currency ?> <?= number_format($iva_total, 2, ',', '.') ?></span></div>
    <?php if ($costo_envio > 0): ?>
    <div class="fin-row"><span class="lbl-f">Costo envio</span><span class="val-f"><?= $currency ?> <?= number_format($costo_envio, 2, ',', '.') ?></span></div>
    <?php endif; ?>
    <div class="fin-row" style="border-top:2px solid #eee;margin-top:6px;padding-top:10px;">
        <span class="lbl-f">TotMntTotal</span><span class="val-f"><?= $currency ?> <?= number_format($tot_total, 2, ',', '.') ?></span></div>
    <div class="fin-row total"><span class="lbl-f">TotMntPagar</span><span class="val-f"><?= $currency ?> <?= number_format($tot_pagar, 2, ',', '.') ?></span></div>
</div>

<?php if ($xml_raw): ?>
<div class="card">
    <h2>Respuesta Raw InvoiCy</h2>
    <div class="xml-block"><?= htmlspecialchars(is_string($xml_raw) ? $xml_raw : print_r($xml_raw, true)) ?></div>
</div>
<?php endif; ?>

<a href="token_manager.php" class="btn-link" style="background:#555;">Token Manager</a>
<footer style="margin-top:22px;">Middleware ML-Dynamica v<?= MIDDLEWARE_VERSION ?> &middot; <?= date('d/m/Y H:i:s') ?></footer>
</div>
</body>
</html>
