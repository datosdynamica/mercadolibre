<?php
// ============================================================
// ml_callback.php v4.0 — OAuth Callback + empresa Dynamica
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ml_auth.php';
require_once __DIR__ . '/dynamica_api.php';

// ============================================================
// PASO 1: VALIDAR PARÁMETROS
// ============================================================

if (empty($_GET['code'])) {
    mostrarResultado(false, 'Parámetro "code" ausente.');
}

$auth_code = trim($_GET['code']);
$state_id  = isset($_GET['state']) ? trim($_GET['state']) : '';

// ============================================================
// PASO 2: RECUPERAR BEARER TOKEN DEL ARCHIVO TEMPORAL
// ============================================================

$bearer_token = '';
if (!empty($state_id)) {
    $pending_file = EMPRESAS_DIR . '/pending/' . preg_replace('/[^a-f0-9]/', '', $state_id) . '.json';
    if (file_exists($pending_file)) {
        $pending_data = json_decode(file_get_contents($pending_file), true);
        $bearer_token = isset($pending_data['bearer_token']) ? $pending_data['bearer_token'] : '';
        @unlink($pending_file); // Limpiar archivo temporal
    }
}

// ============================================================
// PASO 3: INTERCAMBIAR CODE POR TOKENS DE ML
// ============================================================

$post_fields = http_build_query([
    'grant_type'    => 'authorization_code',
    'client_id'     => ML_CLIENT_ID,
    'client_secret' => ML_CLIENT_SECRET,
    'code'          => $auth_code,
    'redirect_uri'  => ML_REDIRECT_URI,
]);

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => ML_TOKEN_URL,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $post_fields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
    ],
]);

$response   = curl_exec($ch);
$http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

if ($curl_error) {
    mostrarResultado(false, 'Error de conexión con ML: ' . $curl_error);
}
if ($http_code !== 200) {
    mostrarResultado(false, "ML respondió HTTP {$http_code}: " . htmlspecialchars(substr($response, 0, 300)));
}

$token_data = json_decode($response, true);
if (empty($token_data['access_token']) || empty($token_data['refresh_token']) || empty($token_data['user_id'])) {
    mostrarResultado(false, 'ML no devolvió los campos requeridos.');
}

$user_id       = (string)$token_data['user_id'];
$access_token  = $token_data['access_token'];
$refresh_token = $token_data['refresh_token'];
$scope         = isset($token_data['scope']) ? $token_data['scope'] : '';

// ============================================================
// PASO 4: GUARDAR TOKENS DE ML
// ============================================================

guardarTokensIniciales($user_id, $access_token, $refresh_token, $scope);

// ============================================================
// PASO 5: OBTENER DATOS DE EMPRESA DE DYNAMICA
// ============================================================

$empresa_nombre = '';
$emp_codigo     = '';

if (!empty($bearer_token)) {
    try {
        $dynamica_data = consultarDynamicaAPI($bearer_token);
        guardarEmpresaConfig($user_id, $bearer_token, $dynamica_data);

        $ps = isset($dynamica_data['plugin_settings']) ? $dynamica_data['plugin_settings'] : [];
        $empresa_nombre = isset($ps['emisor_razon_social']) ? trim($ps['emisor_razon_social']) : '';
        $emp_codigo     = isset($ps['emp_codigo'])          ? $ps['emp_codigo']          : '';

        logAuth("Empresa configurada para {$user_id}: {$empresa_nombre} (InvoiCy {$emp_codigo})");
    } catch (RuntimeException $e) {
        logAuth("Error obteniendo datos Dynamica para {$user_id}: " . $e->getMessage());
    }
}

// ============================================================
// PASO 6: OBTENER NICKNAME DE ML
// ============================================================

$seller_nickname = '';
try {
    $user_data = mlApiGetConToken('/users/' . $user_id, $access_token);
    $seller_nickname = isset($user_data['nickname']) ? $user_data['nickname'] : '';
} catch (Exception $e) {
    // No crítico
}

// ============================================================
// PASO 7: MOSTRAR RESULTADO
// ============================================================

mostrarResultado(true, '', $user_id, $seller_nickname, $empresa_nombre, $emp_codigo);

// ============================================================
function mostrarResultado($ok, $error = '', $user_id = '', $nickname = '', $empresa = '', $emp_codigo = '')
{
    $version = defined('MIDDLEWARE_VERSION') ? MIDDLEWARE_VERSION : '4.0';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $ok ? 'Cuenta vinculada' : 'Error' ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 min-h-screen flex items-center justify-center p-4">
<div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-8 max-w-md w-full text-center">
<?php if ($ok): ?>
    <div class="w-16 h-16 bg-emerald-100 rounded-full flex items-center justify-center mx-auto mb-4">
        <svg class="w-8 h-8 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
        </svg>
    </div>
    <h1 class="text-xl font-semibold text-slate-900 mb-2">Cuenta vinculada</h1>
    <div class="bg-slate-50 rounded-xl p-4 text-left space-y-2 mb-4">
        <div class="flex justify-between text-sm">
            <span class="text-slate-500">Vendedor ML</span>
            <span class="font-mono font-medium">#<?= htmlspecialchars($user_id) ?></span>
        </div>
        <?php if ($nickname): ?>
        <div class="flex justify-between text-sm">
            <span class="text-slate-500">Nickname</span>
            <span class="font-medium"><?= htmlspecialchars($nickname) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($empresa): ?>
        <div class="flex justify-between text-sm">
            <span class="text-slate-500">Empresa</span>
            <span class="font-medium"><?= htmlspecialchars($empresa) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($emp_codigo): ?>
        <div class="flex justify-between text-sm">
            <span class="text-slate-500">InvoiCy</span>
            <span class="font-mono">#<?= htmlspecialchars($emp_codigo) ?></span>
        </div>
        <?php endif; ?>
        <div class="flex justify-between text-sm">
            <span class="text-slate-500">Estado</span>
            <span class="text-emerald-600 font-semibold">Activo</span>
        </div>
    </div>
    <p class="text-sm text-slate-500 mb-4">Las ventas de esta cuenta generan CFE automaticamente.</p>
    <a href="dashboard.php" class="inline-block px-6 py-2.5 bg-blue-600 text-white rounded-lg font-medium hover:bg-blue-700 transition">
        Ir al dashboard
    </a>
<?php else: ?>
    <div class="w-16 h-16 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-4">
        <svg class="w-8 h-8 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
        </svg>
    </div>
    <h1 class="text-xl font-semibold text-red-700 mb-2">Error de vinculacion</h1>
    <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700 mb-4">
        <?= htmlspecialchars($error) ?>
    </div>
    <a href="ml_vincular.php" class="inline-block px-6 py-2.5 bg-blue-600 text-white rounded-lg font-medium hover:bg-blue-700 transition">
        Reintentar
    </a>
<?php endif; ?>
    <p class="text-xs text-slate-400 mt-4">Plugin ML-Dynamica v<?= $version ?></p>
</div>
</body>
</html>
<?php
    exit;
}
