<?php
// ============================================================
// cfe_emision.php — Lógica central de emisión de CFE
// ============================================================
// Función reutilizable: emitirCFEDesdeOrden($orden)
//
// Consumida por:
//   - webhook.php (automático, sin interfaz)
//   - emitir_factura.php (manual, con interfaz HTML)
//
// PHP 7.2 compatible
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/dynamica_api.php';
require_once __DIR__ . '/migrateInvoicyServices.php';

// ============================================================
// FUNCIÓN PRINCIPAL
// ============================================================

/**
 * Emite un CFE (e-Ticket 101 o e-Factura 111) a partir de una orden de ML.
 *
 * @param array       $orden         Datos de la orden (de ML API /orders/{id})
 * @param string      $order_id      ID de la orden como STRING (16 dígitos)
 * @param array|null  $billing_info  Datos fiscales del comprador
 * @param string      $seller_id     ID del vendedor ML (para cargar config de empresa)
 * @return array Resultado
 */
function emitirCFEDesdeOrden(array $orden, $order_id, $billing_info = null, $seller_id = '')
{
    // Cargar configuración de empresa desde Dynamica
    $empresa = null;
    $emisor  = [];
    $creds   = [];
    $serie   = 'A';
    $env     = 'sandbox';

    if (!empty($seller_id)) {
        $empresa = obtenerEmpresaConfig($seller_id);
    }

    if ($empresa !== null) {
        $emisor = datosEmisor($empresa);
        $creds  = credencialesInvoicy($empresa);
        $env    = isset($creds['environment']) ? $creds['environment'] : 'sandbox';
        $rango  = rangoCAE($empresa, 101); // Default, se recalcula abajo
        $serie  = $rango['serie'];
    } else {
        // Fallback a constantes si no hay config de empresa (modo legacy)
        $emisor = [
            'razon_social' => 'SIN CONFIGURAR', 'nombre_comercial' => '',
            'rut' => '', 'domicilio' => '', 'ciudad' => '',
            'departamento' => '', 'email' => '',
        ];
        $creds = ['emp_codigo' => '', 'emp_clave' => '', 'environment' => 'sandbox', 'soap_method' => 'Execute'];
    }

    $resultado = [
        'ok'               => false,
        'tipo_cfe'         => 101,
        'cfe_serie'        => $serie,
        'cfe_numero'       => 0,
        'cfe_status'       => null,
        'cfe_msg_cod'      => '',
        'cfe_msg_dsc'      => '',
        'enc_msg_cod'      => '',
        'enc_msg_dsc'      => '',
        'error'            => '',
        'error_soap'       => '',
        'xml_raw'          => '',
        'rcp_nombre'       => '',
        'rcp_doc'          => '',
        'total_pagar'      => 0.0,
        'currency'         => 'UYU',
        'items_procesados' => [],
        'data_invoicy'     => [],
        'neto_total'       => 0.0,
        'iva_total'        => 0.0,
        'tot_total'        => 0.0,
        'costo_envio'      => 0.0,
        'advertencia_id'   => false,
        'estado_orden'     => '',
        'rep_impresa'      => '',
    ];

    // ============================================================
    // 1. EXTRAER DATOS DE LA ORDEN Y COMPRADOR
    // ============================================================

    $resultado['estado_orden'] = isset($orden['status']) ? $orden['status'] : 'unknown';

    // -- Datos básicos del comprador (de /orders) --
    $buyer = isset($orden['buyer']) ? $orden['buyer'] : [];

    $nombre = trim(
        (isset($buyer['first_name']) ? $buyer['first_name'] : '') . ' ' .
        (isset($buyer['last_name'])  ? $buyer['last_name']  : '')
    );
    if (empty($nombre)) {
        $nombre = 'CONSUMIDOR FINAL';
    }
    $email = isset($buyer['email']) ? $buyer['email'] : '';

    // -- Datos fiscales del comprador (de /orders/{id}/billing_info) --
    // Este endpoint separado tiene CI, RUT, dirección fiscal, etc.
    $doc_tipo_ml   = '';
    $doc_numero_ml = '';

    if (!empty($billing_info)) {
        // Formato v1 (MLU, MPE, MLV): billing_info.doc_type / doc_number
        if (isset($billing_info['billing_info']['doc_type'])) {
            $doc_tipo_ml   = $billing_info['billing_info']['doc_type'];
            $doc_numero_ml = isset($billing_info['billing_info']['doc_number'])
                ? $billing_info['billing_info']['doc_number'] : '';
        }
        // Formato v1 alternativo: buscar en additional_info
        if (empty($doc_tipo_ml) && isset($billing_info['billing_info']['additional_info'])) {
            foreach ($billing_info['billing_info']['additional_info'] as $info) {
                $tipo = isset($info['type']) ? $info['type'] : '';
                $val  = isset($info['value']) ? $info['value'] : '';
                if ($tipo === 'DOC_TYPE') {
                    $doc_tipo_ml = $val;
                }
                if ($tipo === 'DOC_NUMBER') {
                    $doc_numero_ml = $val;
                }
                if ($tipo === 'FIRST_NAME' && empty($nombre)) {
                    $nombre = $val;
                }
                if ($tipo === 'LAST_NAME') {
                    $nombre = trim($nombre . ' ' . $val);
                }
                if ($tipo === 'BUSINESS_NAME' && !empty($val)) {
                    $nombre = $val;
                }
            }
        }
        // Formato v2 (MLA, MLB, etc.): buyer.billing_info.identification
        if (empty($doc_tipo_ml) && isset($billing_info['buyer']['billing_info']['identification'])) {
            $ident = $billing_info['buyer']['billing_info']['identification'];
            $doc_tipo_ml   = isset($ident['type'])   ? $ident['type']   : '';
            $doc_numero_ml = isset($ident['number']) ? $ident['number'] : '';
            // Nombre de v2
            $bi = $billing_info['buyer']['billing_info'];
            if (isset($bi['name']) && !empty($bi['name'])) {
                $nombre = $bi['name'];
                if (isset($bi['last_name']) && !empty($bi['last_name'])) {
                    $nombre .= ' ' . $bi['last_name'];
                }
            }
        }
    }

    // Fallback: datos del buyer en la orden (menos confiable)
    if (empty($doc_tipo_ml)) {
        $ord_billing = isset($buyer['billing_info']) ? $buyer['billing_info'] : [];
        $ord_ident   = isset($buyer['identification']) ? $buyer['identification'] : [];
        $doc_tipo_ml   = isset($ord_billing['doc_type'])   ? $ord_billing['doc_type']   : (isset($ord_ident['type'])   ? $ord_ident['type']   : '');
        $doc_numero_ml = isset($ord_billing['doc_number']) ? $ord_billing['doc_number'] : (isset($ord_ident['number']) ? $ord_ident['number'] : '');
    }

    $doc_numero_ml = preg_replace('/[^0-9\-]/', '', (string)$doc_numero_ml);

    // Montos
    $currency        = isset($orden['currency_id'])  ? $orden['currency_id']  : 'UYU';
    $subtotal_prods  = (float)(isset($orden['total_amount']) ? $orden['total_amount'] : 0);
    $total_pagado_ml = (float)(isset($orden['paid_amount'])  ? $orden['paid_amount']  : 0);
    $costo_envio     = round($total_pagado_ml - $subtotal_prods, 2);

    if (!empty($orden['shipping']['cost'])) {
        $costo_envio = (float)$orden['shipping']['cost'];
    }
    if ($costo_envio < 0) {
        $costo_envio = 0.0;
    }

    $total_a_facturar = $subtotal_prods + $costo_envio;

    $resultado['currency']     = $currency;
    $resultado['costo_envio']  = $costo_envio;
    $resultado['total_pagar']  = round($total_pagado_ml, 2);

    // Items
    $order_items = isset($orden['order_items']) ? $orden['order_items'] : [];
    if (empty($order_items)) {
        $resultado['error'] = "La orden #{$order_id} no contiene productos.";
        return $resultado;
    }

    // ============================================================
    // 2. DETERMINAR TIPO DE CFE (101 o 111)
    // ============================================================

    $rcp_tipo_doc  = '';
    $rcp_cod_pais  = '';
    $rcp_doc       = '';
    $rcp_nombre    = strtoupper($nombre);
    $tipo_cfe      = 101;

    if (!empty($doc_numero_ml)) {
        $doc_solo_digitos = preg_replace('/[^0-9]/', '', $doc_numero_ml);
        $cantidad_digitos = strlen($doc_solo_digitos);
        $codigo_tipo_doc  = _mapearTipoDocML($doc_tipo_ml);

        if ($codigo_tipo_doc === '2' || $cantidad_digitos >= 11) {
            $tipo_cfe     = 111;
            $rcp_tipo_doc = '2';
            $rcp_cod_pais = 'UY';
            $rcp_doc      = $doc_numero_ml;
        } else {
            $tipo_cfe     = 101;
            $rcp_tipo_doc = $codigo_tipo_doc;
            $rcp_cod_pais = ($codigo_tipo_doc === '3') ? 'UY' : '';
            $rcp_doc      = $doc_numero_ml;
        }
    } else {
        $tipo_cfe   = 101;
        $rcp_nombre = 'CONSUMIDOR FINAL ***';
    }

    $advertencia_id = ($tipo_cfe === 101 && empty($rcp_doc) && $total_a_facturar >= CFE_101_UMBRAL_ID);

    $resultado['tipo_cfe']       = $tipo_cfe;
    $resultado['rcp_nombre']     = $rcp_nombre;
    $resultado['rcp_doc']        = $rcp_doc;
    $resultado['advertencia_id'] = $advertencia_id;

    // ============================================================
    // 3. CALCULAR IVA (CFEMntBruto=1: precios incluyen IVA)
    // ============================================================

    $neto_total = round($total_a_facturar / (1 + IVA_TASA_BASICA), 2);
    $iva_total  = round($neto_total * IVA_TASA_BASICA, 2);
    $tot_total  = round($neto_total + $iva_total, 2);
    $tot_pagar  = round($total_pagado_ml, 2);
    $diferencia_redondeo = round($tot_pagar - $tot_total, 2);

    $resultado['neto_total'] = $neto_total;
    $resultado['iva_total']  = $iva_total;
    $resultado['tot_total']  = $tot_total;

    // Items individuales
    $items_procesados = [];
    foreach ($order_items as $item_ml) {
        $titulo     = mb_substr(isset($item_ml['item']['title']) ? $item_ml['item']['title'] : 'Producto', 0, 80);
        $item_id    = isset($item_ml['item']['id']) ? $item_ml['item']['id'] : 'SIN-ID';
        $cantidad   = (float)(isset($item_ml['quantity'])   ? $item_ml['quantity']   : 1);
        $precio_u   = (float)(isset($item_ml['unit_price']) ? $item_ml['unit_price'] : 0);
        $bruto_item = round($precio_u * $cantidad, 2);
        $neto_item  = round($bruto_item / (1 + IVA_TASA_BASICA), 2);
        $iva_item   = round($neto_item  * IVA_TASA_BASICA, 2);
        $monto_item = round($neto_item + $iva_item, 2);

        $items_procesados[] = [
            'titulo'    => $titulo,
            'item_id'   => $item_id,
            'cantidad'  => $cantidad,
            'precio_u'  => $precio_u,
            'neto'      => $neto_item,
            'iva'       => $iva_item,
            'monto'     => $monto_item,
        ];
    }
    $resultado['items_procesados'] = $items_procesados;

    // ============================================================
    // 4. VALIDAR CAE
    // ============================================================

    if ($empresa !== null) {
        $val_cae = validarCAE($empresa, $tipo_cfe);
        if (!$val_cae['ok']) {
            $resultado['error'] = $val_cae['error'];
            return $resultado;
        }
        // Usar datos del CAE validado
        $cae_activo = isset($val_cae['cae']) ? $val_cae['cae'] : null;
        if ($cae_activo) {
            $serie = isset($cae_activo['serie']) ? $cae_activo['serie'] : 'A';
            $resultado['cfe_serie'] = $serie;
        }
    }

    // ============================================================
    // 5. NUMERACIÓN CORRELATIVA
    // ============================================================

    $numero_cfe = 0;
    if (!empty($seller_id) && $empresa !== null) {
        $numero_cfe = proximoNumeroCFE($seller_id, $tipo_cfe, $serie);
    } else {
        $numero_cfe = _siguienteNumeroCFE($tipo_cfe);
    }
    $fecha_emis = date('Y-m-d H:i:s');
    $fecha_venc = date('Y-m-d');

    $resultado['cfe_numero'] = $numero_cfe;

    // ============================================================
    // 5. CONSTRUIR $data[] PARA InvoiCy
    // ============================================================

    $data = [];

    // IdDoc
    $data[1]  = (string)$tipo_cfe;
    $data[2]  = $serie;
    $data[3]  = $numero_cfe;
    $data[4]  = 'Mostrador';
    $data[5]  = 'S';
    $data[6]  = '1';
    $data[7]  = $fecha_emis;
    $data[8]  = '';
    $data[9]  = '';
    $data[10] = '1';
    $data[11] = '1';
    $data[12] = $fecha_venc;
    $data[13] = '1';
    $data[14] = CFE_ADENDA_ML . ' Orden ML #' . $order_id;
    $data[15] = '';
    $data[16] = '';
    $data[17] = '';
    $data[18] = '';
    $data[19] = '';
    $data[20] = '';
    $data[21] = '';
    $data[22] = ($tipo_cfe === 111) ? '1' : '2'; // 1=e-Factura, 2=e-Ticket
    $data[23] = '-';
    $data[24] = '-';
    $data[25] = '';
    $data[26] = '0';
    $data[27] = '0';
    $data[28] = '';
    $data[29] = '1';
    $data[30] = '1';
    $data[31] = '3';
    $data[32] = '';
    $data[123]= '0';

    // Emisor (datos dinámicos de la API de Dynamica)
    $data[33] = $emisor['razon_social'];
    $data[34] = $emisor['nombre_comercial'];
    $data[35] = ''; // Giro
    $data[36] = ''; // Teléfono
    $data[37] = '';
    $data[38] = $emisor['email'];
    $data[39] = ''; // Sucursal
    $data[40] = $emisor['domicilio'];
    $data[41] = $emisor['ciudad'];
    $data[42] = $emisor['departamento'];
    $data[43] = '';

    // Receptor
    $data[44] = $rcp_tipo_doc;
    $data[45] = '';
    $data[46] = $rcp_cod_pais;
    $data[47] = $rcp_doc;
    $data[48] = $rcp_nombre;
    $data[49] = '';
    $data[50] = '';
    $data[51] = '';
    $data[52] = '';
    $data[53] = $email;
    $data[54] = '';
    $data[55] = '';
    $data[56] = '';
    $data[57] = '1';

    // Mandante
    $data[58] = '';
    $data[59] = '';
    $data[60] = '';
    $data[61] = '';
    $data[62] = '';
    $data[63] = '';

    // Totales
    $data[64] = $currency;
    $data[65] = '1.00';
    $data[66] = '0.00';
    $data[67] = '0.00';
    $data[68] = '';
    $data[69] = '0.00';
    $data[70] = '0.00';
    $data[71] = number_format($neto_total, 2, '.', '');
    $data[72] = '';
    $data[73] = '';
    $data[74] = '';
    $data[75] = '0.00';
    $data[76] = number_format($iva_total, 2, '.', '');
    $data[77] = '';
    $data[78] = number_format($tot_total, 2, '.', '');
    $data[79] = '';
    $data[80] = '';
    $data[84] = '0.00';
    $data[85] = number_format($tot_pagar, 2, '.', '');

    // CodBarras (vacío para ML)
    for ($i = 86; $i <= 99; $i++) {
        $data[$i] = '';
    }

    // DscRcgGlobal
    if ($costo_envio > 0) {
        $data[104] = '1';
        $data[105] = 'R';
        $data[106] = '1';
        $data[107] = 'ENVIO';
        $data[108] = 'COSTO DE ENVIO MERCADO LIBRE';
        $data[109] = number_format($costo_envio, 2, '.', '');
        $data[110] = '3';
    } elseif ($diferencia_redondeo > 0.005) {
        $data[104] = '1';
        $data[105] = 'R';
        $data[106] = '1';
        $data[107] = 'REDONDEO';
        $data[108] = 'REDONDEO';
        $data[109] = number_format($diferencia_redondeo, 2, '.', '');
        $data[110] = '3';
    } else {
        $data[109] = 0;
    }

    // MediosPago
    $data[111] = 0;

    $resultado['data_invoicy'] = $data;

    // ============================================================
    // 6. CONSTRUIR $items[] PARA InvoiCy
    // ============================================================

    $items_invoicy = [];
    foreach ($items_procesados as $ip) {
        $fila = [];
        $fila[2]  = '3';
        $fila[3]  = '';
        $fila[4]  = $ip['titulo'];
        $fila[5]  = '';
        $fila[6]  = number_format($ip['cantidad'], 2, '.', '');
        $fila[7]  = 'UNID';
        $fila[8]  = number_format($ip['precio_u'], 2, '.', '');
        $fila[9]  = '0.00';
        $fila[10] = '0';
        $fila[23] = number_format($ip['monto'], 2, '.', '');
        $fila[24] = $ip['item_id'];
        $fila[27] = '';
        $fila[28] = '';
        $items_invoicy[] = $fila;
    }

    // ============================================================
    // 7. LLAMAR AL WEB SERVICE SOAP
    // ============================================================

    $wsdl    = invoicy_wsdl_url($env);
    $service = new Services();

    $emp_clave  = isset($creds['emp_clave'])  ? $creds['emp_clave']  : '';
    $emp_codigo = isset($creds['emp_codigo']) ? $creds['emp_codigo'] : '';
    $soap_method = isset($creds['soap_method']) ? $creds['soap_method'] : 'Execute';

    $arr_envio = $service->envio($emp_clave, $data, $items_invoicy, $emp_codigo, INVOICY_EMPPK);

    try {
        $respuesta_soap = $service->soapConnect($wsdl, $arr_envio, $soap_method, 3, 5);
    } catch (Exception $e) {
        $resultado['error_soap'] = $e->getMessage();
        $resultado['error'] = 'Error SOAP: ' . $e->getMessage();
        return $resultado;
    }

    // ============================================================
    // 8. PARSEAR RESPUESTA XML
    // ============================================================

    $xml_raw = '';
    if (isset($respuesta_soap->ExecuteResult)) {
        $xml_raw = $respuesta_soap->ExecuteResult;
    } elseif (isset($respuesta_soap->Xmlretorno)) {
        $xml_raw = $respuesta_soap->Xmlretorno;
    } elseif (is_string($respuesta_soap)) {
        $xml_raw = $respuesta_soap;
    } else {
        $xml_raw = print_r($respuesta_soap, true);
    }

    $resultado['xml_raw'] = $xml_raw;

    if (is_string($xml_raw) && strpos($xml_raw, '<') !== false) {
        $xml_obj = @simplexml_load_string($xml_raw);
        if ($xml_obj !== false) {
            $resultado['enc_msg_cod'] = isset($xml_obj->Encabezado->MsgCod) ? (string)$xml_obj->Encabezado->MsgCod : '';
            $resultado['enc_msg_dsc'] = isset($xml_obj->Encabezado->MsgDsc) ? (string)$xml_obj->Encabezado->MsgDsc : '';

            $cfe_node = isset($xml_obj->ListaCFE->CFE) ? $xml_obj->ListaCFE->CFE : null;
            if ($cfe_node) {
                $resultado['cfe_status']  = isset($cfe_node->CFEStatus) ? (string)$cfe_node->CFEStatus : '';
                $resultado['cfe_msg_cod'] = isset($cfe_node->CFEMsgCod) ? (string)$cfe_node->CFEMsgCod : '';
                $resultado['cfe_msg_dsc'] = isset($cfe_node->CFEMsgDsc) ? (string)$cfe_node->CFEMsgDsc : '';
                // Link de representación impresa (PDF del CFE)
                if (isset($cfe_node->CFERepImpressa)) {
                    $resultado['rep_impresa'] = (string)$cfe_node->CFERepImpressa;
                } elseif (isset($cfe_node->CFERepImpresa)) {
                    $resultado['rep_impresa'] = (string)$cfe_node->CFERepImpresa;
                }
            }

            $resultado['ok'] = in_array($resultado['cfe_status'], ['1', '2', '4', '5']);
        }
    }

    // Si el encabezado tiene error (ej: clave inválida), reportarlo
    if (!$resultado['ok'] && !empty($resultado['enc_msg_dsc'])) {
        $resultado['error'] = "InvoiCy error {$resultado['enc_msg_cod']}: {$resultado['enc_msg_dsc']}";
    }

    return $resultado;
}

// ============================================================
// FUNCIONES INTERNAS (prefijo _ por convención)
// ============================================================

function _mapearTipoDocML($tipo_ml)
{
    $mapa = [
        'RUC'  => '2',
        'RUT'  => '2',
        'CI'   => '3',
        'DNI'  => '6',
        'PASS' => '5',
    ];
    $tipo_up = strtoupper(trim($tipo_ml));
    return isset($mapa[$tipo_up]) ? $mapa[$tipo_up] : '4';
}

function _siguienteNumeroCFE($tipo)
{
    $archivo = CFE_CONTADOR_FILE;

    if (!file_exists($archivo)) {
        file_put_contents($archivo, json_encode(['101' => 0, '111' => 0]), LOCK_EX);
    }

    $fp = fopen($archivo, 'r+');
    if (!$fp) {
        throw new RuntimeException("No se pudo abrir el contador CFE: {$archivo}");
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        throw new RuntimeException("No se pudo bloquear el archivo contador CFE.");
    }

    $contenido = fread($fp, 4096);
    $contadores = json_decode($contenido, true);
    if (!is_array($contadores)) {
        $contadores = ['101' => 0, '111' => 0];
    }

    $clave = (string)$tipo;
    $nuevo_numero = (isset($contadores[$clave]) ? $contadores[$clave] : 0) + 1;
    $contadores[$clave] = $nuevo_numero;

    rewind($fp);
    fwrite($fp, json_encode($contadores));
    ftruncate($fp, ftell($fp));
    flock($fp, LOCK_UN);
    fclose($fp);

    return $nuevo_numero;
}
