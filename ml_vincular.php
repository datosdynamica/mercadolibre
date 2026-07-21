<?php
// ============================================================
// ml_vincular.php v4.0 — Vinculación ML + Dynamica
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ml_auth.php';
require_once __DIR__ . '/dynamica_api.php';

$error = '';
$empresa_preview = null;

// Si llega POST con bearer_token → validar contra Dynamica y redirigir a OAuth
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['bearer_token'])) {
    $bearer = trim($_POST['bearer_token']);

    // 1. Validar el Bearer consultando Dynamica
    try {
        $dynamica_data = consultarDynamicaAPI($bearer);
        $ps = isset($dynamica_data['plugin_settings']) ? $dynamica_data['plugin_settings'] : [];
        $empresa_nombre = isset($ps['emisor_razon_social']) ? $ps['emisor_razon_social'] : 'Desconocida';

        // 2. Guardar Bearer en archivo temporal con un ID único
        $state_id = bin2hex(random_bytes(16));
        $pending_dir = EMPRESAS_DIR . '/pending';
        if (!is_dir($pending_dir)) {
            mkdir($pending_dir, 0700, true);
        }
        file_put_contents(
            $pending_dir . '/' . $state_id . '.json',
            json_encode(['bearer_token' => $bearer, 'created_at' => date('Y-m-d H:i:s')]),
            LOCK_EX
        );

        // 3. Redirigir a OAuth de ML con state
        $auth_url = 'https://auth.mercadolibre.com.uy/authorization'
            . '?response_type=code'
            . '&client_id=' . ML_CLIENT_ID
            . '&redirect_uri=' . urlencode(ML_REDIRECT_URI)
            . '&state=' . $state_id;

        header('Location: ' . $auth_url);
        exit;

    } catch (RuntimeException $e) {
        $error = 'Bearer token inválido o error de conexión: ' . $e->getMessage();
    }
}

// Si llega GET con preview_bearer → mostrar preview de la empresa
if (!empty($_GET['preview_bearer'])) {
    $bearer = trim($_GET['preview_bearer']);
    try {
        $dynamica_data = consultarDynamicaAPI($bearer);
        $empresa_preview = $dynamica_data;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

// Vendedores ya autorizados
$vendedores = listarVendedoresAutorizados();
$empresas_info = [];
foreach ($vendedores as $v) {
    $sid = $v['user_id'];
    $emp = leerEmpresaConfig($sid);
    $empresas_info[] = [
        'seller_id'  => $sid,
        'updated_at' => $v['updated_at'],
        'empresa'    => ($emp && isset($emp['dynamica']['plugin_settings']['emisor_razon_social']))
            ? trim($emp['dynamica']['plugin_settings']['emisor_razon_social']) : 'Sin configurar',
        'emp_codigo' => ($emp && isset($emp['dynamica']['plugin_settings']['emp_codigo']))
            ? $emp['dynamica']['plugin_settings']['emp_codigo'] : '?',
        'environment' => ($emp && isset($emp['dynamica']['plugin_settings']['environment']))
            ? $emp['dynamica']['plugin_settings']['environment'] : '?',
    ];
}

$version = MIDDLEWARE_VERSION;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Vincular cuenta - Plugin ML Dynamica</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
</head>
<body class="bg-slate-50 min-h-screen">
<div class="max-w-2xl mx-auto px-4 py-10" x-data="{step: 1, bearer: '', loading: false}">

    <!-- HEADER -->
    <header class="text-center mb-8">
        <div class="inline-flex items-center gap-2 mb-2">
            <span class="bg-yellow-400 text-slate-900 font-bold px-3 py-1 rounded-md text-sm">ML &rarr; DFE</span>
        </div>
        <h1 class="text-xl font-semibold text-slate-900">Vincular cuenta de Mercado Libre</h1>
        <p class="text-sm text-slate-500 mt-1">Plugin ML-Dynamica v<?= $version ?></p>
    </header>

    <?php if ($error): ?>
    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl mb-6 text-sm">
        <?= htmlspecialchars($error) ?>
    </div>
    <?php endif; ?>

    <!-- PASO 1: BEARER TOKEN -->
    <div class="bg-white border border-slate-200 rounded-xl p-6 mb-6">
        <div class="flex items-center gap-3 mb-4">
            <span class="w-8 h-8 bg-blue-600 text-white rounded-full flex items-center justify-center text-sm font-bold">1</span>
            <h2 class="text-lg font-semibold text-slate-800">Token de Dynamica</h2>
        </div>
        <p class="text-sm text-slate-600 mb-4">
            Ingresa el Bearer token de tu empresa en Dynamica. Este token permite al plugin obtener
            los datos fiscales, credenciales de InvoiCy y rangos CAE de tu empresa.
        </p>

        <form method="POST" action="" x-ref="form">
            <div class="mb-4">
                <label class="block text-sm font-medium text-slate-700 mb-1">Bearer token</label>
                <input type="text" name="bearer_token" x-model="bearer" required
                       placeholder="Ej: ZDNlYjlhOTIzM2U1Mjk0ODc0MGQ3ZWI4..."
                       class="w-full px-3 py-2.5 border border-slate-300 rounded-lg text-sm font-mono
                              focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
            </div>

            <?php if ($empresa_preview): ?>
            <?php $ps = $empresa_preview['plugin_settings']; ?>
            <div class="bg-emerald-50 border border-emerald-200 rounded-lg p-4 mb-4">
                <p class="text-sm font-semibold text-emerald-800 mb-2">Empresa encontrada:</p>
                <div class="grid grid-cols-2 gap-2 text-sm">
                    <div><span class="text-slate-500">Razon social:</span> <span class="font-medium"><?= htmlspecialchars($ps['emisor_razon_social']) ?></span></div>
                    <div><span class="text-slate-500">RUT:</span> <span class="font-mono"><?= htmlspecialchars($ps['emisor_rut']) ?></span></div>
                    <div><span class="text-slate-500">Codigo InvoiCy:</span> <span class="font-mono"><?= htmlspecialchars($ps['emp_codigo']) ?></span></div>
                    <div><span class="text-slate-500">Ambiente:</span> <span class="font-medium"><?= htmlspecialchars($ps['environment']) ?></span></div>
                </div>
            </div>
            <?php endif; ?>

            <button type="submit"
                    class="w-full px-4 py-3 bg-blue-600 text-white rounded-lg font-semibold
                           hover:bg-blue-700 transition flex items-center justify-center gap-2">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/>
                </svg>
                Validar y vincular Mercado Libre
            </button>
        </form>
    </div>

    <!-- PASO 2 (info) -->
    <div class="bg-white border border-slate-200 rounded-xl p-6 mb-6">
        <div class="flex items-center gap-3 mb-4">
            <span class="w-8 h-8 bg-slate-300 text-white rounded-full flex items-center justify-center text-sm font-bold">2</span>
            <h2 class="text-lg font-semibold text-slate-800">Autorizar en Mercado Libre</h2>
        </div>
        <p class="text-sm text-slate-500">
            Despues de validar el Bearer token, seras redirigido a Mercado Libre para iniciar sesion
            con la cuenta del vendedor y aprobar los permisos. El plugin guarda la conexion de forma
            segura (no se almacenan contrasenas).
        </p>
    </div>

    <!-- CUENTAS VINCULADAS -->
    <?php if (!empty($empresas_info)): ?>
    <div class="bg-white border border-slate-200 rounded-xl p-6">
        <h2 class="text-sm font-semibold text-slate-700 uppercase tracking-wide mb-4">
            Cuentas vinculadas (<?= count($empresas_info) ?>)
        </h2>
        <div class="space-y-3">
            <?php foreach ($empresas_info as $ei): ?>
            <div class="flex items-center justify-between bg-slate-50 px-4 py-3 rounded-lg">
                <div>
                    <div class="text-sm font-semibold text-slate-900"><?= htmlspecialchars($ei['empresa']) ?></div>
                    <div class="text-xs text-slate-500">
                        Seller #<?= htmlspecialchars($ei['seller_id']) ?> &middot;
                        InvoiCy <?= htmlspecialchars($ei['emp_codigo']) ?> &middot;
                        <?= htmlspecialchars($ei['environment']) ?>
                    </div>
                </div>
                <span class="text-xs px-2 py-1 bg-emerald-100 text-emerald-700 rounded-full font-medium">Activo</span>
            </div>
            <?php endforeach; ?>
        </div>
        <a href="dashboard.php" class="mt-4 block text-center text-sm text-blue-600 hover:underline">
            Ir al dashboard &rarr;
        </a>
    </div>
    <?php endif; ?>

    <footer class="text-center text-xs text-slate-400 mt-6">
        Plugin ML-Dynamica v<?= $version ?>
    </footer>
</div>
</body>
</html>
