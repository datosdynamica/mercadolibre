<?php
// ============================================================
// dashboard.php v4.1 — Panel de control completo
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ml_auth.php';
require_once __DIR__ . '/dynamica_api.php';
require_once __DIR__ . '/cfes_log.php';

$emisiones  = leerEmisionesCFE();
$stats      = estadisticasCFEs();
$vendedores = listarVendedoresAutorizados();
$aliases    = listarAliases();

$vendedores_enriq = [];
foreach ($vendedores as $v) {
    $sid = $v['user_id'];
    $emp = leerEmpresaConfig($sid);
    $ps = ($emp && isset($emp['dynamica']['plugin_settings'])) ? $emp['dynamica']['plugin_settings'] : [];
    $v['empresa']     = isset($ps['emisor_razon_social']) ? trim($ps['emisor_razon_social']) : 'Sin configurar';
    $v['emp_codigo']  = isset($ps['emp_codigo'])          ? $ps['emp_codigo']                : '?';
    $v['environment'] = isset($ps['environment'])         ? $ps['environment']               : '?';
    $v['rut']         = isset($ps['emisor_rut'])          ? $ps['emisor_rut']                : '';
    // CAE options y selección
    $v['cae_options']   = ($emp) ? listarOpcionesCAE($emp)    : [];
    $v['cae_seleccion'] = ($emp && isset($emp['cae_seleccion'])) ? $emp['cae_seleccion'] : [];
    $vendedores_enriq[] = $v;
}

$datos_ini = [
    'emisiones'  => $emisiones,
    'stats'      => $stats,
    'vendedores' => $vendedores_enriq,
    'aliases'    => $aliases,
    'updated'    => date('Y-m-d H:i:s'),
];
$v = MIDDLEWARE_VERSION;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard - Plugin ML Dynamica</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>[x-cloak]{display:none!important}@keyframes ps{0%,100%{opacity:1}50%{opacity:.5}}.pulse-dot{animation:ps 2s ease-in-out infinite}</style>
</head>
<body class="bg-slate-50 min-h-screen">

<div x-data="dashboard()" x-init="init()" x-cloak class="max-w-8xl mx-auto px-4 sm:px-6 lg:px-8 py-8">

    <!-- HEADER -->
    <header class="flex items-center justify-between mb-8 flex-wrap gap-4">
        <div class="flex items-center gap-3">
            <div class="bg-yellow-400 text-slate-900 font-bold px-3 py-1.5 rounded-md text-sm">ML &rarr; DFE</div>
            <div>
                <h1 class="text-xl font-semibold text-slate-900">Dashboard</h1>
                <p class="text-xs text-slate-500">Plugin ML-Dynamica v<?= $v ?></p>
            </div>
        </div>
        <div class="flex items-center gap-3">
            <span class="text-xs text-slate-500" x-text="'Actualizado: ' + data.updated"></span>
            <label class="flex items-center gap-2 text-xs text-slate-600 cursor-pointer">
                <input type="checkbox" x-model="autoRefresh" @change="toggleAutoRefresh" class="rounded border-slate-300 text-blue-600">
                Auto 10s
            </label>
            <button @click="refresh()" class="px-3 py-1.5 bg-white border border-slate-200 text-slate-700 rounded-md text-sm hover:bg-slate-50">Refrescar</button>
        </div>
    </header>

    <!-- STATS -->
    <div class="grid grid-cols-2 md:grid-cols-5 gap-4 mb-8">
        <div class="bg-white border border-slate-200 rounded-xl p-5">
            <div class="text-xs text-slate-500 uppercase tracking-wide font-semibold">Total CFEs</div>
            <div class="text-3xl font-semibold text-slate-900 mt-2" x-text="data.stats.total"></div>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-5">
            <div class="text-xs text-emerald-600 uppercase tracking-wide font-semibold">Exitosos</div>
            <div class="text-3xl font-semibold text-emerald-600 mt-2" x-text="data.stats.ok"></div>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-5">
            <div class="text-xs text-rose-600 uppercase tracking-wide font-semibold">Con error</div>
            <div class="text-3xl font-semibold text-rose-600 mt-2" x-text="data.stats.error"></div>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-5">
            <div class="text-xs text-amber-600 uppercase tracking-wide font-semibold">Pendientes</div>
            <div class="text-3xl font-semibold text-amber-600 mt-2" x-text="data.stats.pendiente || 0"></div>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-5">
            <div class="text-xs text-slate-500 uppercase tracking-wide font-semibold">Hoy / Semana</div>
            <div class="text-3xl font-semibold text-slate-900 mt-2">
                <span x-text="data.stats.hoy"></span><span class="text-base text-slate-400">/</span><span class="text-xl text-slate-500" x-text="data.stats.semana"></span>
            </div>
        </div>
    </div>

    <!-- EMPRESA + CAE CONFIG + FILTROS -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">

        <!-- Empresa y CAE -->
        <div class="bg-white border border-slate-200 rounded-xl p-5 lg:col-span-1">
            <h2 class="text-sm font-semibold text-slate-700 uppercase tracking-wide mb-3">Empresas vinculadas</h2>

            <template x-for="emp in data.vendedores" :key="emp.user_id">
                <div class="mb-4 bg-slate-50 rounded-lg p-4">
                    <div class="flex items-center justify-between mb-3">
                        <div>
                            <div class="text-sm font-semibold text-slate-900" x-text="emp.empresa"></div>
                            <div class="text-xs text-slate-500" x-text="'RUT: ' + (emp.rut || '—') + ' | InvoiCy ' + emp.emp_codigo"></div>
                        </div>
                        <span class="text-xs px-2 py-0.5 rounded-full font-medium"
                              :class="emp.environment === 'production' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'"
                              x-text="emp.environment"></span>
                    </div>

                    <!-- CAE Selección -->
                    <div class="space-y-2 mt-3 border-t border-slate-200 pt-3">
                        <div class="text-xs font-semibold text-slate-600 uppercase">Configuracion CAE</div>

                        <div>
                            <label class="text-xs text-slate-500">e-Ticket (101)</label>
                            <select class="w-full mt-1 px-2 py-1.5 border border-slate-300 rounded text-xs bg-white"
                                    x-model="caeForm[emp.user_id + '_101']"
                                    @change="marcarCaeModificado(emp.user_id)">
                                <option value="">— Seleccionar CAE —</option>
                                <template x-for="opt in (emp.cae_options['101'] || [])" :key="opt.id">
                                    <option :value="opt.id" x-text="opt.label" :selected="opt.id == (emp.cae_seleccion['101'] || '')"></option>
                                </template>
                            </select>
                        </div>

                        <div>
                            <label class="text-xs text-slate-500">e-Factura (111)</label>
                            <select class="w-full mt-1 px-2 py-1.5 border border-slate-300 rounded text-xs bg-white"
                                    x-model="caeForm[emp.user_id + '_111']"
                                    @change="marcarCaeModificado(emp.user_id)">
                                <option value="">— Seleccionar CAE —</option>
                                <template x-for="opt in (emp.cae_options['111'] || [])" :key="opt.id">
                                    <option :value="opt.id" x-text="opt.label" :selected="opt.id == (emp.cae_seleccion['111'] || '')"></option>
                                </template>
                            </select>
                        </div>

                        <button x-show="caeModificado[emp.user_id]"
                                @click="guardarCAE(emp.user_id)"
                                class="w-full mt-2 px-3 py-1.5 bg-blue-600 text-white rounded text-xs font-semibold hover:bg-blue-700 transition">
                            Guardar configuracion CAE
                        </button>
                        <div x-show="caeMensaje[emp.user_id]"
                             class="text-xs mt-1 px-2 py-1 rounded"
                             :class="caeMensaje[emp.user_id]?.ok ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700'"
                             x-text="caeMensaje[emp.user_id]?.msg"></div>
                    </div>
                </div>
            </template>

            <a href="ml_vincular.php" class="block text-center px-3 py-2 bg-blue-600 text-white rounded-lg text-sm hover:bg-blue-700 transition font-medium mt-2">
                Vincular nueva cuenta
            </a>
        </div>

        <!-- Filtros -->
        <div class="bg-white border border-slate-200 rounded-xl p-5 lg:col-span-2">
            <h2 class="text-sm font-semibold text-slate-700 uppercase tracking-wide mb-3">Filtros del Historial de emisiones</h2>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-3">
                <input type="text" x-model="filtros.busqueda" placeholder="Buscar orden, receptor, doc..."
                       class="px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">

                <select x-model="filtros.empresa" class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-blue-500 outline-none">
                    <option value="">Todas las empresas</option>
                    <template x-for="emp in data.vendedores" :key="emp.user_id">
                        <option :value="emp.user_id" x-text="emp.empresa"></option>
                    </template>
                </select>

                <select x-model="filtros.estado" class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-blue-500 outline-none">
                    <option value="">Todos los estados</option>
                    <option value="ok">Exitosos</option>
                    <option value="error">Con error</option>
                    <option value="pendiente">Pendientes</option>
                </select>

                <select x-model="filtros.tipo" class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-blue-500 outline-none">
                    <option value="">Todos los tipos</option>
                    <option value="101">e-Ticket (101)</option>
                    <option value="111">e-Factura (111)</option>
                </select>
            </div>
            <div class="mt-3 text-xs text-slate-500">
                Mostrando <span class="font-semibold text-slate-700" x-text="emisionesFiltradas.length"></span>
                de <span class="font-semibold text-slate-700" x-text="data.emisiones.length"></span>
            </div>
            
    <!-- TABLA EMISIONES -->
    <div class="bg-white border border-slate-200 rounded-xl overflow-hidden">
        
        <div x-show="emisionesFiltradas.length === 0" class="px-5 py-12 text-center text-slate-400">
            <p class="text-sm">No hay emisiones que coincidan con los filtros.</p>
        </div>

        <div class="overflow-x-auto" x-show="emisionesFiltradas.length > 0">
            <table class="w-full text-sm">
                <thead class="bg-slate-50">
                    <tr class="text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">
                        <th class="px-4 py-3">Fecha</th>
                        <th class="px-4 py-3">Empresa</th>
                        <th class="px-4 py-3">CFE</th>
                        <th class="px-4 py-3">Orden ML</th>
                        <th class="px-4 py-3">Receptor</th>
                        <th class="px-4 py-3 text-right">Total</th>
                        <th class="px-4 py-3">Estado</th>
                        <th class="px-4 py-3 text-center">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <template x-for="(em, idx) in emisionesFiltradas" :key="idx">
                        <tr class="hover:bg-slate-50 transition">
                            <td class="px-4 py-3 text-xs text-slate-600 whitespace-nowrap" x-text="formatTime(em.timestamp)"></td>
                            <td class="px-4 py-3 text-xs text-slate-700 font-medium" x-text="empresaNombre(em.seller_id)"></td>
                            <td class="px-4 py-3">
                                <template x-if="em.tipo_cfe > 0">
                                    <div class="flex items-center gap-2">
                                        <span class="text-xs font-semibold px-2 py-0.5 rounded"
                                              :class="em.tipo_cfe == 111 ? 'bg-purple-100 text-purple-700' : 'bg-blue-100 text-blue-700'"
                                              x-text="em.tipo_cfe == 111 ? 'e-Factura' : 'e-Ticket'"></span>
                                        <span class="text-sm font-mono text-slate-700" x-text="em.serie + '-' + em.numero"></span>
                                    </div>
                                </template>
                                <template x-if="!em.tipo_cfe || em.tipo_cfe == 0">
                                    <span class="text-xs text-slate-400">—</span>
                                </template>
                            </td>
                            <td class="px-4 py-3">
                                <span class="text-xs font-mono text-slate-600" x-text="em.order_id"></span>
                            </td>
                            <td class="px-4 py-3">
                                <div class="text-sm text-slate-700" x-text="em.receptor || '—'"></div>
                                <div class="text-xs text-slate-400" x-text="em.receptor_doc || ''"></div>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <span class="text-sm font-medium text-slate-900" x-text="em.total > 0 ? (em.currency + ' ' + Number(em.total).toLocaleString('es-UY', {minimumFractionDigits:2})) : '—'"></span>
                            </td>
                            <td class="px-4 py-3">
                                <span x-show="em.estado === 'ok'" class="text-xs font-semibold px-2 py-1 rounded" :class="statusColor(em.cfe_status)" x-text="em.cfe_status_label"></span>
                                <span x-show="em.estado === 'error'" class="text-xs font-semibold px-2 py-1 rounded bg-rose-100 text-rose-700" :title="em.error">Error</span>
                                <span x-show="em.estado === 'pendiente'" class="text-xs font-semibold px-2 py-1 rounded bg-amber-100 text-amber-700">Pendiente</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <div class="flex items-center justify-center gap-1.5">
                                    <a x-show="em.rep_impresa_url" :href="em.rep_impresa_url" target="_blank"
                                       class="px-2 py-1 bg-blue-600 text-white text-xs font-medium rounded hover:bg-blue-700">Ver factura</a>
                                    <button x-show="em.estado === 'error' || em.estado === 'pendiente'"
                                            @click="reintentar(em)"
                                            :disabled="reintentando[em.order_id]"
                                            class="px-2 py-1 bg-amber-500 text-white text-xs font-medium rounded hover:bg-amber-600 disabled:opacity-50">
                                        <span x-show="!reintentando[em.order_id]">Reintentar</span>
                                        <span x-show="reintentando[em.order_id]">...</span>
                                    </button>
                                    <button @click="verDetalle(em)" class="px-2 py-1 bg-white border border-slate-300 text-slate-700 text-xs rounded hover:bg-slate-50">Detalle</button>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>
        </div>
    </div>

    <!-- MODAL DETALLE -->
    <div x-show="modal.open" x-transition.opacity @click.self="modal.open = false"
         class="fixed inset-0 bg-slate-900/60 flex items-center justify-center p-4 z-50" style="display:none;">
        <div class="bg-white rounded-2xl max-w-2xl w-full max-h-[90vh] overflow-y-auto">
            <div class="sticky top-0 bg-white border-b px-6 py-4 flex items-center justify-between">
                <h3 class="text-lg font-semibold">Detalle de emision</h3>
                <button @click="modal.open = false" class="text-slate-400 hover:text-slate-600 text-2xl">&times;</button>
            </div>
            <div class="p-6 space-y-4" x-show="modal.data">
                <div class="grid grid-cols-2 gap-4">
                    <div><div class="text-xs text-slate-500 uppercase">Tipo CFE</div><div class="font-medium" x-text="modal.data?.tipo_cfe > 0 ? (modal.data?.tipo_cfe == 111 ? 'e-Factura (111)' : 'e-Ticket (101)') : 'No emitido'"></div></div>
                    <div><div class="text-xs text-slate-500 uppercase">Serie / Numero</div><div class="font-mono" x-text="modal.data?.serie ? modal.data?.serie + '-' + modal.data?.numero : '—'"></div></div>
                    <div><div class="text-xs text-slate-500 uppercase">Estado</div><div x-text="modal.data?.estado === 'ok' ? modal.data?.cfe_status_label : modal.data?.estado"></div></div>
                    <div><div class="text-xs text-slate-500 uppercase">Origen</div><div x-text="modal.data?.origen"></div></div>
                </div>
                <div class="border-t pt-4"><div class="text-xs text-slate-500 uppercase mb-1">Empresa</div><div class="text-sm" x-text="empresaNombre(modal.data?.seller_id)"></div></div>
                <div class="border-t pt-4"><div class="text-xs text-slate-500 uppercase mb-1">Orden ML</div><div class="font-mono text-sm" x-text="modal.data?.order_id"></div></div>
                <div class="border-t pt-4"><div class="text-xs text-slate-500 uppercase mb-1">Receptor</div><div x-text="modal.data?.receptor || '—'"></div><div class="text-xs text-slate-500" x-text="modal.data?.receptor_doc || ''"></div></div>
                <div class="border-t pt-4 grid grid-cols-3 gap-3 text-sm">
                    <div><div class="text-xs text-slate-400">Neto</div><div class="font-mono" x-text="(modal.data?.currency||'') + ' ' + Number(modal.data?.neto||0).toFixed(2)"></div></div>
                    <div><div class="text-xs text-slate-400">IVA</div><div class="font-mono" x-text="(modal.data?.currency||'') + ' ' + Number(modal.data?.iva||0).toFixed(2)"></div></div>
                    <div><div class="text-xs text-slate-400">Total</div><div class="font-mono font-semibold" x-text="(modal.data?.currency||'') + ' ' + Number(modal.data?.total||0).toFixed(2)"></div></div>
                </div>
                <div x-show="modal.data?.error" class="border-t pt-4"><div class="text-xs text-rose-600 uppercase mb-1">Error</div><div class="text-sm bg-rose-50 text-rose-700 p-2 rounded" x-text="modal.data?.error"></div></div>
                <div class="flex gap-2 pt-4">
                    <a x-show="modal.data?.rep_impresa_url" :href="modal.data?.rep_impresa_url" target="_blank" class="flex-1 text-center px-4 py-2 bg-blue-600 text-white rounded-lg font-medium text-sm">Ver factura</a>
                    <button x-show="modal.data?.estado === 'error' || modal.data?.estado === 'pendiente'" @click="reintentar(modal.data); modal.open=false"
                            class="px-4 py-2 bg-amber-500 text-white rounded-lg font-medium text-sm">Reintentar emision</button>
                    <button @click="modal.open = false" class="px-4 py-2 bg-white border text-slate-700 rounded-lg font-medium text-sm">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <!-- MENSAJE GLOBAL -->
    <div x-show="globalMsg.show" x-transition class="fixed bottom-6 right-6 max-w-sm px-4 py-3 rounded-xl shadow-lg text-sm font-medium z-50"
         :class="globalMsg.ok ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white'" x-text="globalMsg.text" style="display:none;"></div>

    <footer class="text-center text-xs text-slate-400 mt-8">
        Plugin ML-Dynamica v<?= $v ?> &middot;
        <a href="ml_vincular.php" class="text-blue-500 hover:underline">Vincular</a> &middot;
        <a href="emitir_factura.php" class="text-blue-500 hover:underline">Emision manual</a>
    </footer>
</div>

<script>
function dashboard() {
    return {
        data: <?= json_encode($datos_ini, JSON_UNESCAPED_UNICODE) ?>,
        loading: false,
        autoRefresh: false,
        refreshInterval: null,
        filtros: { busqueda: '', estado: '', tipo: '', empresa: '' },
        modal: { open: false, data: null },
        caeForm: {},
        caeModificado: {},
        caeMensaje: {},
        reintentando: {},
        globalMsg: { show: false, ok: true, text: '' },

        init() {
            // Inicializar caeForm con selecciones actuales
            this.data.vendedores.forEach(emp => {
                this.caeForm[emp.user_id + '_101'] = (emp.cae_seleccion && emp.cae_seleccion['101']) || '';
                this.caeForm[emp.user_id + '_111'] = (emp.cae_seleccion && emp.cae_seleccion['111']) || '';
            });
            setTimeout(() => this.refresh(true), 500);
        },

        get emisionesFiltradas() {
            return this.data.emisiones.filter(em => {
                if (this.filtros.estado && em.estado !== this.filtros.estado) return false;
                if (this.filtros.tipo && String(em.tipo_cfe) !== this.filtros.tipo) return false;
                if (this.filtros.empresa && em.seller_id !== this.filtros.empresa) return false;
                if (this.filtros.busqueda) {
                    const q = this.filtros.busqueda.toLowerCase();
                    return (em.order_id || '').toLowerCase().includes(q)
                        || (em.receptor || '').toLowerCase().includes(q)
                        || (em.receptor_doc || '').toLowerCase().includes(q)
                        || String(em.numero || '').includes(q);
                }
                return true;
            });
        },

        empresaNombre(seller_id) {
            if (!seller_id) return '—';
            const emp = this.data.vendedores.find(v => v.user_id === seller_id);
            return emp ? emp.empresa : 'Seller #' + seller_id;
        },

        async refresh(silent) {
            if (!silent) this.loading = true;
            try {
                const res = await fetch('dashboard_data.php?t=' + Date.now());
                const json = await res.json();
                if (json && json.emisiones) this.data = json;
            } catch (e) { console.error(e); }
            finally { this.loading = false; }
        },

        toggleAutoRefresh() {
            if (this.autoRefresh) this.refreshInterval = setInterval(() => this.refresh(true), 10000);
            else clearInterval(this.refreshInterval);
        },

        marcarCaeModificado(uid) { this.caeModificado[uid] = true; },

        async guardarCAE(uid) {
            const fd = new FormData();
            fd.append('action', 'guardar_cae');
            fd.append('seller_id', uid);
            fd.append('cae_101', this.caeForm[uid + '_101'] || '');
            fd.append('cae_111', this.caeForm[uid + '_111'] || '');

            try {
                const res = await fetch('dashboard_api.php', { method: 'POST', body: fd });
                const json = await res.json();
                this.caeMensaje[uid] = { ok: json.ok, msg: json.ok ? 'Guardado' : json.error };
                if (json.ok) { this.caeModificado[uid] = false; this.showGlobal(true, 'CAE configurado correctamente'); }
                else { this.showGlobal(false, json.error); }
            } catch (e) { this.caeMensaje[uid] = { ok: false, msg: 'Error de conexion' }; }
            setTimeout(() => { this.caeMensaje[uid] = null; }, 4000);
        },

        async reintentar(em) {
            this.reintentando[em.order_id] = true;
            const fd = new FormData();
            fd.append('action', 'reintentar');
            fd.append('order_id', em.order_id);
            fd.append('seller_id', em.seller_id);

            try {
                const res = await fetch('dashboard_api.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.ok) { this.showGlobal(true, json.message); await this.refresh(true); }
                else { this.showGlobal(false, json.error); }
            } catch (e) { this.showGlobal(false, 'Error de conexion'); }
            this.reintentando[em.order_id] = false;
        },

        showGlobal(ok, text) {
            this.globalMsg = { show: true, ok, text };
            setTimeout(() => { this.globalMsg.show = false; }, 4000);
        },

        verDetalle(em) { this.modal.data = em; this.modal.open = true; },

        formatTime(ts) {
            if (!ts) return '';
            const [d, t] = ts.split(' ');
            if (!t) return ts;
            const today = new Date().toISOString().slice(0,10);
            return (d === today ? 'Hoy ' : d.slice(5) + ' ') + t.slice(0,5);
        },

        statusColor(s) {
            return {'1':'bg-amber-100 text-amber-700','2':'bg-blue-100 text-blue-700','3':'bg-rose-100 text-rose-700','4':'bg-amber-100 text-amber-700','5':'bg-emerald-100 text-emerald-700'}[s] || 'bg-slate-100 text-slate-600';
        },
    };
}
</script>
</body>
</html>