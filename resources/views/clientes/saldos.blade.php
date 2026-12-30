@extends('layouts.app')

@section('title', 'Saldos Clientes')
@section('breadcrumb', 'Clientes / Saldos Clientes')

@section('content')

{{-- Page Header --}}
<div class="page-header shadow-premium" style="margin-bottom: 20px; padding: 18px 24px; background: var(--grad-surface); border-radius: var(--radius-xl); border: 1px solid var(--glass-border); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;">
    <div class="page-header-content" style="display:flex; gap:16px; align-items:center;">
        <div class="page-header-icon shadow-premium" style="background: rgba(16,185,129,0.15); border: 1px solid rgba(16,185,129,0.3); color: #34d399;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        </div>
        <div>
            <h1 class="page-title" style="margin:0;">Saldos Clientes</h1>
            <p class="page-subtitle" style="margin:4px 0 0; color:var(--text-secondary);">
                Saldo por sucursal activa y acumulado total · PowerSales consolidado (BranchId {{ config('services.powersales.cliente_branch_id', 99) }})
                @if($ultimaSync)
                    · Última sync: <strong style="color:#34d399;">{{ \Carbon\Carbon::parse($ultimaSync)->format('d/m/Y H:i') }}</strong>
                @endif
            </p>
        </div>
    </div>
    <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
        <button type="button" id="saldos-sync-btn" onclick="startSaldosSync()" class="btn btn--primary btn--sm shadow-premium" style="background:linear-gradient(135deg, #10b981, #059669); border:none; cursor:pointer; padding:9px 16px; display:inline-flex; align-items:center; gap:6px;">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21.5 2v6h-6M2.5 22v-6h6M2 11.5a10 10 0 0 1 18.8-4.3M22 12.5a10 10 0 0 1-18.8 4.2"/></svg>
            Sincronizar Saldos
        </button>
        <a href="{{ route('clientes.saldos.export', ['q' => $search, 'con_saldo' => $conSaldo ? 1 : 0]) }}" class="btn btn--ghost btn--sm" style="border:1px solid var(--border); padding:9px 16px; display:inline-flex; align-items:center; gap:6px;">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
            Exportar CSV
        </a>
    </div>
</div>

{{-- Barra de progreso de sincronización --}}
<div id="saldos-sync-banner" style="display:none; margin-bottom:16px; padding:14px 18px; border-radius:12px; background:rgba(16,185,129,0.08); border:1px solid rgba(16,185,129,0.3); color:#e2e8f0;">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
        <span id="saldos-sync-msg" style="font-weight:700; color:#34d399;">Sincronizando saldos...</span>
        <span id="saldos-sync-pct" style="font-size:12px; font-weight:800; color:#94a3b8;">0%</span>
    </div>
    <div style="height:6px; border-radius:4px; background:rgba(255,255,255,0.08); overflow:hidden;">
        <div id="saldos-sync-bar" style="height:100%; width:0%; background:linear-gradient(90deg, #10b981, #34d399); transition:width 0.35s ease;"></div>
    </div>
</div>

{{-- Tarjetas Resumen por Sucursal + Total Acumulado --}}
<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap:12px; margin-bottom:18px;">
    <div class="glass-card shadow-premium" style="padding:14px 18px; border:1px solid rgba(16,185,129,0.35); background:linear-gradient(135deg, rgba(16,185,129,0.12), rgba(15,23,42,0.85));">
        <div style="font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:0.6px; color:#34d399;">Saldo Total Acumulado</div>
        <div style="font-size:22px; font-weight:900; color:white; margin-top:4px; font-variant-numeric:tabular-nums;">
            ${{ number_format($totalGlobal, 2) }}
        </div>
        <div style="font-size:11px; color:var(--text-muted); margin-top:4px;">
            {{ $branches->count() }} sucursal(es) activa(s)
        </div>
    </div>

    @foreach($branches as $b)
        @php
            $tInfo = $totalesSucursal[$b->code] ?? ['name' => strtoupper($b->name), 'total' => 0, 'clientes' => 0, 'ultima_sync' => null];
            $cursor = $cursores[$b->code] ?? null;
        @endphp
        <div class="glass-card shadow-premium" style="padding:14px 18px; border:1px solid var(--border);">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:6px;">
                <span style="font-size:10.5px; font-weight:800; text-transform:uppercase; letter-spacing:0.6px; color:var(--sky, #38bdf8);">{{ $tInfo['name'] }}</span>
                @if($cursor)
                    <span title="Watcher cambios · último ID #{{ $cursor->ultimo_cambio_id }}" style="font-size:9.5px; padding:1px 6px; border-radius:999px; background:rgba(56,189,248,0.12); color:#38bdf8; border:1px solid rgba(56,189,248,0.3); font-weight:700;">Trigger activo</span>
                @endif
            </div>
            <div style="font-size:18px; font-weight:800; color:white; margin-top:4px; font-variant-numeric:tabular-nums;">
                ${{ number_format($tInfo['total'], 2) }}
            </div>
            <div style="font-size:11px; color:var(--text-muted); margin-top:4px;">
                {{ number_format($tInfo['clientes']) }} clientes encontrados
            </div>
        </div>
    @endforeach
</div>

{{-- Main Card con Buscador y Tabla --}}
<div class="glass-card shadow-premium" style="display:flex; flex-direction:column; overflow:hidden; border:1px solid var(--border);">
    <form method="GET" action="{{ route('clientes.saldos') }}" id="saldos-form" style="margin:0;">
        <input type="hidden" name="per_page" id="saldos_per_page_input" value="{{ $per_page }}">
        <input type="hidden" name="sort" value="{{ $sort }}">
        <input type="hidden" name="dir" value="{{ $dir }}">

        <div style="padding:16px 20px; background:rgba(255,255,255,0.02); border-bottom:1px solid var(--border); display:flex; flex-direction:column; gap:14px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div>
                    <h2 class="card-title" style="margin:0; font-size:16px; font-weight:800; color:white;">Desglose de Saldos por Sucursal</h2>
                    <p class="card-subtitle" style="margin:4px 0 0; font-size:12px; color:var(--text-secondary);">
                        Basado en el catálogo maestro de Lista de Clientes · <code>—</code> indica que el cliente no existe en esa sucursal
                    </p>
                </div>
                <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                    <label style="display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:700; color:#e2e8f0; cursor:pointer; background:rgba(16,185,129,0.08); border:1px solid rgba(16,185,129,0.25); padding:5px 12px; border-radius:20px;">
                        <input type="checkbox" name="con_saldo" value="1" {{ $conSaldo ? 'checked' : '' }} onchange="document.getElementById('saldos-form').submit();" style="accent-color:#10b981; cursor:pointer;">
                        Solo con saldo &gt; $0
                    </label>
                    <div style="background:rgba(255,255,255,0.03); padding:4px 12px; border-radius:20px; border:1px solid var(--border); display:flex; align-items:center; gap:8px;">
                        <label style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Mostrar:</label>
                        <select onchange="document.getElementById('saldos_per_page_input').value=this.value; document.getElementById('saldos-form').submit();"
                                style="background:transparent; border:none; color:var(--violet-light); font-size:11px; font-weight:800; cursor:pointer; outline:none;">
                            @foreach([50,100,250,500] as $pp)
                                <option value="{{ $pp }}" @if($per_page == $pp) selected @endif style="background:#131722; color:white;">{{ $pp }}</option>
                            @endforeach
                        </select>
                    </div>
                    <span class="badge badge--slate" style="font-size:11px; font-weight:700; padding:6px 12px; border-radius:20px;">{{ number_format($clientes->total()) }} clientes</span>
                </div>
            </div>

            <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                <div class="search-input-wrap" style="flex:1; min-width:240px; display:flex; align-items:center; background:rgba(0,0,0,0.25); border-radius:8px; border:1px solid var(--border); overflow:hidden;">
                    <span style="padding:0 12px; color:var(--text-muted); display:flex; align-items:center;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                    </span>
                    <input type="text" name="q" value="{{ $search }}" placeholder="Buscar por IDGlobal, RFC o Razón Social…" autocomplete="off" style="width:100%; border:none; background:transparent; padding:9px 12px 9px 0; color:white; outline:none; font-size:12.5px; font-weight:600;">
                </div>
                <div style="display:flex; gap:8px;">
                    <button type="submit" class="btn btn--primary btn--sm shadow-premium" style="background:var(--grad-premium); border:none; padding:8px 18px; font-size:12px;">Buscar</button>
                    @if($search || $conSaldo)
                        <a href="{{ route('clientes.saldos') }}" class="btn btn--ghost btn--sm" style="border:1px solid var(--border); padding:8px 16px; font-size:12px;">Limpiar</a>
                    @endif
                </div>
            </div>
        </div>
    </form>

    @php
        $sortUrl = function (string $col) use ($sort, $dir, $search, $conSaldo, $per_page) {
            $nextDir = ($sort === $col && $dir === 'asc') ? 'desc' : 'asc';
            return route('clientes.saldos', array_filter([
                'q'         => $search ?: null,
                'con_saldo' => $conSaldo ? 1 : null,
                'per_page'  => $per_page,
                'sort'      => $col,
                'dir'       => $nextDir,
            ], fn ($v) => $v !== null));
        };
        $sortIcon = fn (string $col) => $sort === $col ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
    @endphp

    <div class="custom-scroll" style="overflow:auto; max-height:calc(100vh - 340px); width:100%; position:relative; background:#0b0f1a;">
        <table class="data-table" style="border-collapse:separate; border-spacing:0; width:100%;">
            <thead>
                <tr>
                    <th style="min-width:95px; position:sticky; top:0; left:0; z-index:35; background:#1a1f2e; text-align:center;">
                        <a href="{{ $sortUrl('id_global') }}" style="color:inherit; text-decoration:none;">IDGlobal{{ $sortIcon('id_global') }}</a>
                    </th>
                    <th style="min-width:145px; position:sticky; top:0; left:95px; z-index:34; background:#1a1f2e; border-right:1px solid rgba(255,255,255,0.08);">
                        <a href="{{ $sortUrl('rfc') }}" style="color:inherit; text-decoration:none;">RFC{{ $sortIcon('rfc') }}</a>
                    </th>
                    <th style="min-width:260px; position:sticky; top:0; z-index:30; background:#1a1f2e;">
                        <a href="{{ $sortUrl('razon_social') }}" style="color:inherit; text-decoration:none;">Razón Social{{ $sortIcon('razon_social') }}</a>
                    </th>
                    @foreach($branches as $b)
                        <th style="min-width:130px; position:sticky; top:0; z-index:30; background:#1a1f2e; text-align:right; color:#38bdf8;">
                            {{ strtoupper($b->name) }}
                        </th>
                    @endforeach
                    <th style="min-width:145px; position:sticky; top:0; right:0; z-index:34; background:#132524; text-align:right; color:#34d399; border-left:1px solid rgba(16,185,129,0.25);">
                        <a href="{{ $sortUrl('saldo_total') }}" style="color:#34d399; text-decoration:none;">Saldo Total{{ $sortIcon('saldo_total') }}</a>
                    </th>
                </tr>
            </thead>
            <tbody>
                @forelse($clientes as $cli)
                    <tr style="border-bottom:1px solid rgba(255,255,255,0.05);">
                        <td style="position:sticky; left:0; z-index:15; background:#0f1422; text-align:center; font-family:monospace; font-weight:700; color:#a5b4fc;">
                            {{ (int) $cli->id_global }}
                        </td>
                        <td style="position:sticky; left:95px; z-index:14; background:#0f1422; font-family:monospace; font-weight:700; color:#fbbf24; border-right:1px solid rgba(255,255,255,0.08); white-space:nowrap;">
                            {{ $cli->rfc }}
                        </td>
                        <td style="color:#e2e8f0; font-weight:600; max-width:340px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="{{ $cli->razon_social }}">
                            {{ $cli->razon_social }}
                        </td>
                        @foreach($branches as $b)
                            @php($cell = $cli->saldos_por_sucursal[$b->code] ?? ['existe' => false, 'saldo' => 0])
                            <td style="text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; {{ $cell['existe'] ? ($cell['saldo'] > 0 ? 'color:#f8fafc; font-weight:700;' : 'color:#94a3b8;') : 'color:#475569;' }}">
                                @if($cell['existe'])
                                    ${{ number_format($cell['saldo'], 2) }}
                                @else
                                    —
                                @endif
                            </td>
                        @endforeach
                        <td style="position:sticky; right:0; z-index:14; background:#0d1f1d; text-align:right; font-variant-numeric:tabular-nums; font-weight:800; white-space:nowrap; border-left:1px solid rgba(16,185,129,0.2); color:{{ $cli->saldo_total > 0 ? '#34d399' : '#94a3b8' }};">
                            ${{ number_format($cli->saldo_total, 2) }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ 4 + $branches->count() }}" style="padding:36px; text-align:center; color:var(--text-muted);">
                            No se encontraron clientes con los filtros actuales.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($clientes->hasPages())
        <div style="padding:14px 20px; border-top:1px solid var(--border); background:rgba(255,255,255,0.02); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
            <span style="font-size:12px; color:var(--text-muted);">
                Mostrando {{ $clientes->firstItem() }}–{{ $clientes->lastItem() }} de {{ number_format($clientes->total()) }}
            </span>
            <div style="display:flex; justify-content:flex-end;">
                {{ $clientes->links('pagination::bootstrap-4') }}
            </div>
        </div>
    @endif
</div>

@endsection

@push('scripts')
<script>
(function () {
    const SYNC_URL   = '{{ route("clientes.saldos.sync") }}';
    const STATUS_URL = '{{ route("clientes.saldos.sync.status") }}';
    const CSRF       = '{{ csrf_token() }}';

    const btn    = document.getElementById('saldos-sync-btn');
    const banner = document.getElementById('saldos-sync-banner');
    const msgEl  = document.getElementById('saldos-sync-msg');
    const pctEl  = document.getElementById('saldos-sync-pct');
    const barEl  = document.getElementById('saldos-sync-bar');

    let pollTimer = null;

    function setRunningUI(data) {
        banner.style.display = 'block';
        if (btn) btn.disabled = true;
        const step  = Number(data.step || 0);
        const total = Math.max(1, Number(data.total || 1));
        const pct   = Math.min(100, Math.round((step / total) * 100));
        msgEl.textContent = data.message || 'Sincronizando saldos...';
        pctEl.textContent = pct + '%';
        barEl.style.width = pct + '%';
    }

    function pollStatus() {
        fetch(STATUS_URL, { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
            .then(r => r.json())
            .then(data => {
                if (data.status === 'running') {
                    setRunningUI(data);
                    pollTimer = setTimeout(pollStatus, 2000);
                } else if (data.status === 'done') {
                    setRunningUI({ step: 1, total: 1, message: data.message || 'Sincronización completada.' });
                    setTimeout(() => window.location.reload(), 900);
                } else if (data.status === 'error') {
                    if (btn) btn.disabled = false;
                    msgEl.style.color = '#f43f5e';
                    msgEl.textContent = data.message || 'Error en la sincronización.';
                    barEl.style.background = '#f43f5e';
                } else {
                    if (btn) btn.disabled = false;
                    banner.style.display = 'none';
                }
            })
            .catch(() => {
                pollTimer = setTimeout(pollStatus, 3500);
            });
    }

    window.startSaldosSync = function () {
        if (btn) btn.disabled = true;
        banner.style.display = 'block';
        msgEl.style.color = '#34d399';
        barEl.style.background = 'linear-gradient(90deg, #10b981, #34d399)';
        msgEl.textContent = 'Iniciando sincronización de saldos...';
        pctEl.textContent = '0%';
        barEl.style.width = '5%';

        fetch(SYNC_URL, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' }
        })
        .then(r => r.json().then(d => ({ ok: r.ok, d })))
        .then(({ ok, d }) => {
            if (!ok) {
                if (btn) btn.disabled = false;
                if (window.Swal) {
                    Swal.fire({ icon: 'warning', title: 'Atención', text: d.message || 'No se pudo iniciar.', background: '#0f172a', color: '#f8fafc' });
                } else {
                    alert(d.message || 'No se pudo iniciar.');
                }
                return;
            }
            clearTimeout(pollTimer);
            pollTimer = setTimeout(pollStatus, 1000);
        })
        .catch(() => {
            if (btn) btn.disabled = false;
            msgEl.style.color = '#f43f5e';
            msgEl.textContent = 'Error de comunicación al iniciar la sincronización.';
        });
    };

    // Verificar al cargar si hay una sincronización corriendo
    fetch(STATUS_URL, { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
        .then(r => r.json())
        .then(data => {
            if (data.status === 'running') {
                setRunningUI(data);
                pollTimer = setTimeout(pollStatus, 2000);
            }
        })
        .catch(() => {});
})();
</script>
@endpush
