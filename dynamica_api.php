<?php
// ============================================================
// dynamica_api.php — Integración con API de Dynamica
// ============================================================
// Obtiene datos de empresa (emisor, InvoiCy, CAE) desde el
// endpoint de Dynamica usando el Bearer token del cliente.
// Cachea los datos en empresas/{seller_id}.json
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Consulta la API de Dynamica y retorna los datos de la empresa.
 *
 * @param string $bearer_token Token Bearer de Dynamica
 * @return array Datos parseados de la empresa
 */
function consultarDynamicaAPI($bearer_token)
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => DYNAMICA_API_URL,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $bearer_token,
            'Accept: application/json',
        ],
    ]);

    $response   = curl_exec($ch);
    $http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error) {
        throw new RuntimeException("Error conectando con Dynamica: {$curl_error}");
    }

    if ($http_code !== 200) {
        throw new RuntimeException("Dynamica respondió HTTP {$http_code}: " . substr($response, 0, 300));
    }

    $data = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Respuesta no-JSON de Dynamica: ' . json_last_error_msg());
    }

    return $data;
}

/**
 * Guarda los datos de empresa para un vendedor.
 */
function guardarEmpresaConfig($seller_id, $bearer_token, $dynamica_data)
{
    $dir = EMPRESAS_DIR;
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0700, true)) {
            throw new RuntimeException("No se pudo crear directorio: {$dir}");
        }
    }

    $seller_id = preg_replace('/[^0-9]/', '', (string)$seller_id);
    $ps = isset($dynamica_data['plugin_settings']) ? $dynamica_data['plugin_settings'] : [];
    $cae = isset($dynamica_data['cae_options']) ? $dynamica_data['cae_options'] : [];

    // Inicializar contadores desde los rangos CAE
    $contadores = [];
    foreach ($cae as $opcion) {
        $tipo  = isset($opcion['tipo'])           ? $opcion['tipo']           : '';
        $serie = isset($opcion['serie'])           ? $opcion['serie']           : 'A';
        $desde = isset($opcion['numero_inicial'])  ? (int)$opcion['numero_inicial'] : 0;

        if (!empty($tipo) && !empty($serie)) {
            if (!isset($contadores[$serie])) {
                $contadores[$serie] = [];
            }
            // Solo inicializar si no existe ya un contador
            if (!isset($contadores[$serie][$tipo])) {
                $contadores[$serie][$tipo] = $desde;
            }
        }
    }

    // Verificar si ya existe un archivo previo (para no perder contadores)
    $archivo = $dir . '/' . $seller_id . '.json';
    $prev = [];
    if (file_exists($archivo)) {
        $prev_raw = file_get_contents($archivo);
        $prev = json_decode($prev_raw, true);
        if (is_array($prev) && isset($prev['cfe_contador'])) {
            // Preservar contadores existentes (no resetear)
            foreach ($prev['cfe_contador'] as $serie => $tipos) {
                foreach ($tipos as $tipo => $valor) {
                    if (isset($contadores[$serie][$tipo]) && $valor > $contadores[$serie][$tipo]) {
                        $contadores[$serie][$tipo] = $valor;
                    }
                }
            }
        }
    }

    $config = [
        'seller_id'      => $seller_id,
        'bearer_token'   => $bearer_token,
        'dynamica'       => $dynamica_data,
        'cached_at'      => date('Y-m-d H:i:s'),
        'cfe_contador'   => $contadores,
    ];

    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    file_put_contents($archivo, $json, LOCK_EX);
    @chmod($archivo, 0600);

    return $config;
}

/**
 * Lee la configuración de empresa para un vendedor.
 *
 * @param string $seller_id
 * @return array|null  Null si no existe
 */
function leerEmpresaConfig($seller_id)
{
    $seller_id = preg_replace('/[^0-9]/', '', (string)$seller_id);
    $archivo = EMPRESAS_DIR . '/' . $seller_id . '.json';

    if (!file_exists($archivo)) {
        return null;
    }

    $data = json_decode(file_get_contents($archivo), true);
    return is_array($data) ? $data : null;
}

/**
 * Obtiene la configuración de empresa, reconsultando la API si el cache
 * tiene más de 24 horas.
 */
function obtenerEmpresaConfig($seller_id, $force_refresh = false)
{
    $config = leerEmpresaConfig($seller_id);

    if ($config === null) {
        throw new RuntimeException("No hay empresa configurada para vendedor {$seller_id}");
    }

    // Refrescar si tiene más de 24h o si se fuerza
    $cached_at = isset($config['cached_at']) ? strtotime($config['cached_at']) : 0;
    $age_hours = (time() - $cached_at) / 3600;

    if ($force_refresh || $age_hours > 24) {
        $bearer = isset($config['bearer_token']) ? $config['bearer_token'] : '';
        if (!empty($bearer)) {
            try {
                $fresh = consultarDynamicaAPI($bearer);
                $config = guardarEmpresaConfig($seller_id, $bearer, $fresh);
            } catch (RuntimeException $e) {
                // Si falla el refresh, usar cache existente
                logDynamica("Refresh fallido para {$seller_id}: " . $e->getMessage());
            }
        }
    }

    return $config;
}

/**
 * Extrae los datos del emisor en formato listo para el XML del CFE.
 */
function datosEmisor($empresa_config)
{
    $ps = isset($empresa_config['dynamica']['plugin_settings'])
        ? $empresa_config['dynamica']['plugin_settings'] : [];

    return [
        'razon_social'     => isset($ps['emisor_razon_social'])      ? trim($ps['emisor_razon_social'])      : 'SIN CONFIGURAR',
        'nombre_comercial' => isset($ps['emisor_nombre_comercial'])  ? trim($ps['emisor_nombre_comercial'])  : '',
        'rut'              => isset($ps['emisor_rut'])               ? trim($ps['emisor_rut'])               : '',
        'domicilio'        => isset($ps['emisor_direccion'])         ? trim($ps['emisor_direccion'])         : '',
        'ciudad'           => isset($ps['emisor_ciudad'])            ? trim($ps['emisor_ciudad'])            : '',
        'departamento'     => isset($ps['emisor_departamento'])      ? trim($ps['emisor_departamento'])      : '',
        'email'            => isset($ps['emisor_email'])             ? trim($ps['emisor_email'])             : '',
    ];
}

/**
 * Extrae las credenciales de InvoiCy de la config de empresa.
 */
function credencialesInvoicy($empresa_config)
{
    $ps = isset($empresa_config['dynamica']['plugin_settings'])
        ? $empresa_config['dynamica']['plugin_settings'] : [];

    return [
        'emp_codigo'    => isset($ps['emp_codigo'])   ? $ps['emp_codigo']   : '',
        'emp_clave'     => isset($ps['emp_clave'])    ? $ps['emp_clave']    : '',
        'environment'   => isset($ps['environment'])  ? $ps['environment']  : 'sandbox',
        'soap_method'   => isset($ps['soap_method'])  ? $ps['soap_method']  : 'Execute',
    ];
}

/**
 * Obtiene los rangos CAE para un tipo de CFE.
 */
function rangoCAE($empresa_config, $tipo_cfe)
{
    $cae_options = isset($empresa_config['dynamica']['cae_options'])
        ? $empresa_config['dynamica']['cae_options'] : [];

    $tipo_str = (string)$tipo_cfe;
    foreach ($cae_options as $opcion) {
        if (isset($opcion['tipo']) && (string)$opcion['tipo'] === $tipo_str) {
            return [
                'serie'          => isset($opcion['serie'])          ? $opcion['serie']          : 'A',
                'numero_inicial' => isset($opcion['numero_inicial']) ? (int)$opcion['numero_inicial'] : 0,
                'numero_final'   => isset($opcion['numero_final'])   ? (int)$opcion['numero_final']   : 99999,
                'fecha_vto'      => isset($opcion['fecha_vto'])      ? $opcion['fecha_vto']      : '',
                'cae_xml'        => isset($opcion['cae_xml'])        ? $opcion['cae_xml']        : '',
                'constancia'     => isset($opcion['constancia'])     ? $opcion['constancia']     : '',
            ];
        }
    }

    // Default si no hay CAE definido
    return [
        'serie' => 'A', 'numero_inicial' => 0, 'numero_final' => 99999,
        'fecha_vto' => '', 'cae_xml' => '', 'constancia' => '',
    ];
}

/**
 * Obtiene el próximo número de CFE para una empresa y tipo.
 * Incrementa el contador atómicamente.
 */
function proximoNumeroCFE($seller_id, $tipo_cfe, $serie = 'A')
{
    $seller_id = preg_replace('/[^0-9]/', '', (string)$seller_id);
    $archivo = EMPRESAS_DIR . '/' . $seller_id . '.json';

    if (!file_exists($archivo)) {
        throw new RuntimeException("Config de empresa no encontrada para {$seller_id}");
    }

    $fp = fopen($archivo, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) {
        throw new RuntimeException("No se pudo bloquear config de empresa {$seller_id}");
    }

    $contenido = stream_get_contents($fp);
    $config = json_decode($contenido, true);

    if (!is_array($config)) {
        flock($fp, LOCK_UN);
        fclose($fp);
        throw new RuntimeException("Config corrupta para empresa {$seller_id}");
    }

    $tipo_str = (string)$tipo_cfe;

    if (!isset($config['cfe_contador'][$serie])) {
        $config['cfe_contador'][$serie] = [];
    }

    if (!isset($config['cfe_contador'][$serie][$tipo_str])) {
        // Buscar número inicial del CAE
        $rango = rangoCAE($config, $tipo_cfe);
        $config['cfe_contador'][$serie][$tipo_str] = $rango['numero_inicial'];
    }

    $config['cfe_contador'][$serie][$tipo_str]++;
    $numero = $config['cfe_contador'][$serie][$tipo_str];

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    return $numero;
}

function logDynamica($msg)
{
    $linea = '[' . date('Y-m-d H:i:s') . '] [DYNAMICA] ' . $msg . PHP_EOL;
    $log_file = defined('WEBHOOK_ERROR_FILE') ? WEBHOOK_ERROR_FILE : __DIR__ . '/webhook_errors.txt';
    file_put_contents($log_file, $linea, FILE_APPEND | LOCK_EX);
}

// ============================================================
// CAE — Selección y validación
// ============================================================

/**
 * Lista las opciones de CAE agrupadas por tipo de CFE.
 * Retorna: ['101' => [opcion1, opcion2], '111' => [opcion1, ...]]
 */
function listarOpcionesCAE($empresa_config)
{
    $cae_options = isset($empresa_config['dynamica']['cae_options'])
        ? $empresa_config['dynamica']['cae_options'] : [];

    $por_tipo = [];
    foreach ($cae_options as $opcion) {
        $tipo = isset($opcion['tipo']) ? (string)$opcion['tipo'] : '';
        if (!empty($tipo)) {
            if (!isset($por_tipo[$tipo])) {
                $por_tipo[$tipo] = [];
            }
            $por_tipo[$tipo][] = $opcion;
        }
    }

    return $por_tipo;
}

/**
 * Guarda la selección de CAE para un vendedor.
 * $seleccion = ['101' => 'id_del_cae', '111' => 'id_del_cae']
 */
function guardarSeleccionCAE($seller_id, array $seleccion)
{
    $seller_id = preg_replace('/[^0-9]/', '', (string)$seller_id);
    $archivo = EMPRESAS_DIR . '/' . $seller_id . '.json';

    if (!file_exists($archivo)) {
        throw new RuntimeException("Config no encontrada para vendedor {$seller_id}");
    }

    $fp = fopen($archivo, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) {
        throw new RuntimeException("No se pudo bloquear config de {$seller_id}");
    }

    $config = json_decode(stream_get_contents($fp), true);
    if (!is_array($config)) {
        flock($fp, LOCK_UN);
        fclose($fp);
        throw new RuntimeException("Config corrupta para {$seller_id}");
    }

    $config['cae_seleccion'] = $seleccion;
    $config['cae_seleccion_at'] = date('Y-m-d H:i:s');

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    logDynamica("CAE seleccionado para vendedor {$seller_id}: " . json_encode($seleccion));

    return true;
}

/**
 * Obtiene el CAE seleccionado para un tipo de CFE.
 * Retorna la opción completa del CAE o null si no hay selección.
 */
function obtenerCAESeleccionado($empresa_config, $tipo_cfe)
{
    $tipo_str = (string)$tipo_cfe;
    $seleccion = isset($empresa_config['cae_seleccion']) ? $empresa_config['cae_seleccion'] : [];
    $cae_id = isset($seleccion[$tipo_str]) ? $seleccion[$tipo_str] : '';

    if (empty($cae_id)) {
        return null;
    }

    $cae_options = isset($empresa_config['dynamica']['cae_options'])
        ? $empresa_config['dynamica']['cae_options'] : [];

    foreach ($cae_options as $opcion) {
        if (isset($opcion['id']) && (string)$opcion['id'] === (string)$cae_id) {
            return $opcion;
        }
    }

    return null;
}

/**
 * Valida que un CAE esté listo para usar.
 * Retorna: ['ok' => bool, 'error' => string]
 */
function validarCAE($empresa_config, $tipo_cfe)
{
    $tipo_str = (string)$tipo_cfe;
    $tipo_label = ($tipo_cfe == 111) ? 'e-Factura (111)' : 'e-Ticket (101)';

    // 1. Verificar que hay un CAE seleccionado
    $cae = obtenerCAESeleccionado($empresa_config, $tipo_cfe);
    if ($cae === null) {
        // Fallback: si hay un solo CAE de ese tipo, usarlo automáticamente
        $opciones = listarOpcionesCAE($empresa_config);
        $opciones_tipo = isset($opciones[$tipo_str]) ? $opciones[$tipo_str] : [];

        if (count($opciones_tipo) === 0) {
            return ['ok' => false, 'error' => "No hay CAE disponible para {$tipo_label}. Contacte al administrador."];
        }
        if (count($opciones_tipo) === 1) {
            $cae = $opciones_tipo[0];
        } else {
            return ['ok' => false, 'error' => "Hay multiples CAE para {$tipo_label} pero ninguno esta seleccionado. Configure el CAE en el dashboard."];
        }
    }

    // 2. Verificar fecha de vencimiento
    $fecha_vto = isset($cae['fecha_vto']) ? $cae['fecha_vto'] : '';
    if (!empty($fecha_vto)) {
        $vto_ts = strtotime($fecha_vto);
        if ($vto_ts !== false && $vto_ts < time()) {
            return [
                'ok' => false,
                'error' => "CAE {$tipo_label} vencido el {$fecha_vto}. Renueve el CAE antes de emitir.",
            ];
        }
    }

    // 3. Verificar rango de numeración
    $numero_final = isset($cae['numero_final']) ? (int)$cae['numero_final'] : 99999;
    $serie = isset($cae['serie']) ? $cae['serie'] : 'A';

    $contadores = isset($empresa_config['cfe_contador'][$serie])
        ? $empresa_config['cfe_contador'][$serie] : [];
    $proximo = isset($contadores[$tipo_str]) ? (int)$contadores[$tipo_str] + 1 : 1;

    if ($proximo > $numero_final) {
        return [
            'ok' => false,
            'error' => "CAE {$tipo_label} agotado. Rango: hasta {$numero_final}, proximo seria {$proximo}. Solicite nuevo CAE.",
        ];
    }

    return ['ok' => true, 'error' => '', 'cae' => $cae, 'proximo_numero' => $proximo];
}
