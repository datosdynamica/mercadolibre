<?php
// ============================================================
// ml_auth.php v3.1 — Multi-tenant + sistema de alias
// ============================================================
// Cada vendedor tiene su propio archivo de tokens en ml_tokens/{seller_id}.json
//
// Sistema de alias: si un seller_id no tiene token directo,
// se puede crear un archivo "alias" que redirige a otro vendedor:
//   {"redirect_to": "3296800410"}
//
// Esto resuelve el caso de marketplace_users de ML que tienen IDs
// diferentes al global_user que autorizó la app.
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';

// ============================================================
// TOKENS Y AUTENTICACIÓN
// ============================================================

function obtenerTokenFresco($seller_id)
{
    $token_data = leerTokenVendedor($seller_id);
    $real_seller_id = isset($token_data['user_id']) ? $token_data['user_id'] : $seller_id;
    $refresh_token = $token_data['refresh_token'];

    if (empty($refresh_token)) {
        throw new RuntimeException(
            "No hay refresh_token para vendedor {$seller_id}. Debe autorizar la app (OAuth)."
        );
    }

    $post_fields = [
        'grant_type'    => 'refresh_token',
        'client_id'     => ML_CLIENT_ID,
        'client_secret' => ML_CLIENT_SECRET,
        'refresh_token' => $refresh_token,
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => ML_TOKEN_URL,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($post_fields),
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
        throw new RuntimeException("cURL error al renovar token: {$curl_error}");
    }

    $data = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Respuesta no-JSON: ' . substr($response, 0, 300));
    }

    if ($http_code !== 200 || isset($data['error'])) {
        $error_msg = isset($data['error'])
            ? $data['error'] . ': ' . (isset($data['message']) ? $data['message'] : 'sin detalle')
            : "HTTP {$http_code}";

        if (isset($data['error']) && $data['error'] === 'invalid_grant') {
            throw new RuntimeException(
                "Refresh token inválido para vendedor {$real_seller_id}. Debe re-autorizar."
            );
        }
        throw new RuntimeException("Error renovando token vendedor {$real_seller_id}: {$error_msg}");
    }

    $new_access  = isset($data['access_token'])  ? $data['access_token']  : '';
    $new_refresh = isset($data['refresh_token']) ? $data['refresh_token'] : '';

    if (empty($new_access) || empty($new_refresh)) {
        throw new RuntimeException('ML respondió 200 pero sin tokens.');
    }

    // Guardar siempre bajo el seller_id REAL (no el alias)
    guardarTokenVendedor($real_seller_id, [
        'refresh_token' => $new_refresh,
        'user_id'       => $real_seller_id,
        'updated_at'    => date('Y-m-d H:i:s'),
        'scope'         => isset($data['scope']) ? $data['scope'] : '',
    ]);

    logAuth("Token renovado vendedor={$real_seller_id}, expires_in={$data['expires_in']}s");

    return $new_access;
}

function mlApiGetConToken($endpoint, $access_token)
{
    $url = ML_API_BASE . $endpoint;

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            "Authorization: Bearer {$access_token}",
            'Accept: application/json',
        ],
    ]);

    $response   = curl_exec($ch);
    $http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error) {
        throw new RuntimeException("cURL error ({$endpoint}): {$curl_error}");
    }
    if ($http_code !== 200) {
        throw new RuntimeException("ML HTTP {$http_code} en {$endpoint}: " . substr($response, 0, 500));
    }

    $data = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('JSON inválido en ' . $endpoint);
    }

    return $data;
}

function mlApiGetAutenticado($endpoint, $seller_id = '')
{
    if (empty($seller_id)) {
        $vendedores = listarVendedoresAutorizados();
        if (!empty($vendedores)) {
            $seller_id = $vendedores[0]['user_id'];
        } else {
            throw new RuntimeException('No hay vendedores autorizados.');
        }
    }
    $access_token = obtenerTokenFresco($seller_id);
    return mlApiGetConToken($endpoint, $access_token);
}

function obtenerDatosOrdenCompletos($order_id, $seller_id = '')
{
    if (empty($seller_id)) {
        $vendedores = listarVendedoresAutorizados();
        if (!empty($vendedores)) {
            $seller_id = $vendedores[0]['user_id'];
        } else {
            throw new RuntimeException('No hay vendedores autorizados.');
        }
    }
    $access_token = obtenerTokenFresco($seller_id);

    $orden = mlApiGetConToken('/orders/' . $order_id, $access_token);

    $billing_info = null;
    try {
        $billing_info = mlApiGetConToken('/orders/' . $order_id . '/billing_info', $access_token);
        logAuth("billing_info OK orden {$order_id}");
    } catch (RuntimeException $e) {
        logAuth("billing_info NO disponible orden {$order_id}: " . $e->getMessage());
    }

    return [
        'orden'        => $orden,
        'billing_info' => $billing_info,
    ];
}

function guardarTokensIniciales($user_id, $access_token, $refresh_token, $scope)
{
    $seller_id = (string)$user_id;
    guardarTokenVendedor($seller_id, [
        'refresh_token' => $refresh_token,
        'user_id'       => $seller_id,
        'updated_at'    => date('Y-m-d H:i:s'),
        'scope'         => $scope,
        'initial_auth'  => date('Y-m-d H:i:s'),
    ]);
    logAuth("OAuth completado user_id={$user_id}");
}

// ============================================================
// SISTEMA DE ALIAS — Resolver seller_id mismatch
// ============================================================

/**
 * Resuelve el seller_id real para un seller_id dado.
 * Si es un alias, retorna el seller_id real al que apunta.
 * Si no existe, intenta crear alias automaticamente.
 *
 * @param string $seller_id  El seller_id que llegó (puede ser alias)
 * @return string|null El seller_id real, o null si no se pudo resolver
 */
function resolverSellerId($seller_id)
{
    $seller_id = preg_replace('/[^0-9]/', '', (string)$seller_id);
    $archivo = ML_TOKENS_DIR . '/' . $seller_id . '.json';

    // Caso 1: el archivo existe → leer si es alias o real
    if (file_exists($archivo)) {
        $data = json_decode(file_get_contents($archivo), true);
        if (isset($data['redirect_to'])) {
            return resolverSellerId($data['redirect_to']);
        }
        return $seller_id;
    }

    // Caso 2: no existe → fallback automático de alias
    $tokens = listarVendedoresAutorizados();
    if (count($tokens) === 1) {
        // Solo hay un token → asumir que es la misma cuenta y crear alias
        $real_id = $tokens[0]['user_id'];
        crearAliasToken($seller_id, $real_id);
        logAuth("Alias auto-creado: {$seller_id} -> {$real_id}");
        return $real_id;
    }

    if (count($tokens) === 0) {
        logAuth("No hay tokens disponibles para resolver seller {$seller_id}");
        return null;
    }

    // Múltiples tokens disponibles → no podemos asumir cuál es
    logAuth("Múltiples tokens disponibles, no se puede resolver alias para {$seller_id}");
    return null;
}

/**
 * Crea un archivo de alias que redirige a otro vendedor.
 */
function crearAliasToken($alias_id, $real_id)
{
    $alias_id = preg_replace('/[^0-9]/', '', (string)$alias_id);
    $real_id  = preg_replace('/[^0-9]/', '', (string)$real_id);

    if ($alias_id === $real_id) {
        return;
    }

    $dir = ML_TOKENS_DIR;
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }

    $archivo = $dir . '/' . $alias_id . '.json';
    $data = [
        'redirect_to' => $real_id,
        'created_at'  => date('Y-m-d H:i:s'),
        'note'        => "Alias automático: {$alias_id} usa el token de {$real_id}",
    ];

    file_put_contents($archivo, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($archivo, 0600);
}

function vendedorAutorizado($seller_id)
{
    $resuelto = resolverSellerId($seller_id);
    return $resuelto !== null;
}

function listarVendedoresAutorizados()
{
    $dir = ML_TOKENS_DIR;
    if (!is_dir($dir)) {
        return [];
    }

    $vendedores = [];
    $archivos = glob($dir . '/*.json');
    if ($archivos === false) {
        return [];
    }

    foreach ($archivos as $archivo) {
        $contenido = file_get_contents($archivo);
        $data = json_decode($contenido, true);
        // Solo incluir vendedores reales (no aliases)
        if (is_array($data) && isset($data['user_id']) && !isset($data['redirect_to'])) {
            $vendedores[] = $data;
        }
    }

    return $vendedores;
}

function listarAliases()
{
    $dir = ML_TOKENS_DIR;
    if (!is_dir($dir)) {
        return [];
    }

    $aliases = [];
    $archivos = glob($dir . '/*.json');
    if ($archivos === false) {
        return [];
    }

    foreach ($archivos as $archivo) {
        $data = json_decode(file_get_contents($archivo), true);
        if (is_array($data) && isset($data['redirect_to'])) {
            $alias_id = basename($archivo, '.json');
            $aliases[] = [
                'alias_id'    => $alias_id,
                'redirect_to' => $data['redirect_to'],
                'created_at'  => isset($data['created_at']) ? $data['created_at'] : '',
            ];
        }
    }

    return $aliases;
}

// ============================================================
// ALMACENAMIENTO INTERNO
// ============================================================

function leerTokenVendedor($seller_id)
{
    $seller_id = preg_replace('/[^0-9]/', '', (string)$seller_id);
    $archivo = ML_TOKENS_DIR . '/' . $seller_id . '.json';

    if (!file_exists($archivo)) {
        // Intentar resolver como alias
        $resuelto = resolverSellerId($seller_id);
        if ($resuelto === null) {
            throw new RuntimeException("Token no encontrado para vendedor {$seller_id}");
        }
        if ($resuelto !== $seller_id) {
            // Es alias, leer el real
            return leerTokenVendedor($resuelto);
        }
    }

    $fp = fopen($archivo, 'r');
    if (!$fp) {
        throw new RuntimeException("No se pudo leer token de {$seller_id}");
    }

    flock($fp, LOCK_SH);
    $contenido = fread($fp, 8192);
    flock($fp, LOCK_UN);
    fclose($fp);

    $data = json_decode($contenido, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException("JSON corrupto en {$seller_id}");
    }

    // Si es un alias, seguir el redirect
    if (isset($data['redirect_to'])) {
        return leerTokenVendedor($data['redirect_to']);
    }

    return $data;
}

function guardarTokenVendedor($seller_id, array $data)
{
    $seller_id = preg_replace('/[^0-9]/', '', (string)$seller_id);
    $dir = ML_TOKENS_DIR;

    if (!is_dir($dir)) {
        if (!mkdir($dir, 0700, true)) {
            throw new RuntimeException("No se pudo crear directorio: {$dir}");
        }
    }

    $archivo = $dir . '/' . $seller_id . '.json';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $fp = fopen($archivo, 'c');
    if (!$fp) {
        throw new RuntimeException("No se pudo abrir token de {$seller_id}");
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        throw new RuntimeException("No se pudo bloquear token de {$seller_id}");
    }

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $json);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    @chmod($archivo, 0600);
}

function logAuth($msg)
{
    $linea = '[' . date('Y-m-d H:i:s') . '] [AUTH] ' . $msg . PHP_EOL;
    $log_file = defined('WEBHOOK_ERROR_FILE') ? WEBHOOK_ERROR_FILE : __DIR__ . '/webhook_errors.txt';
    file_put_contents($log_file, $linea, FILE_APPEND | LOCK_EX);
}
