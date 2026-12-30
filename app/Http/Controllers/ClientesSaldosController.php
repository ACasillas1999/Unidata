<?php

namespace App\Http\Controllers;

use App\Console\Commands\SyncClientesSaldos;
use App\Models\ClienteMaestro;
use App\Models\ClienteSaldoCursor;
use App\Models\ClienteSaldoSucursal;
use App\Services\BranchConnectionManager;
use App\Services\ClienteSaldosService;
use App\Support\BackgroundProcess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientesSaldosController extends Controller
{
    public function __construct(
        protected BranchConnectionManager $connectionManager
    ) {}

    public function index(Request $request): View
    {
        $search    = trim((string) $request->string('q'));
        $conSaldo  = $request->boolean('con_saldo');
        $perPage   = (int) $request->input('per_page', 50);
        if (!in_array($perPage, [50, 100, 250, 500], true)) {
            $perPage = 50;
        }

        $sort = strtolower((string) $request->input('sort', 'saldo_total'));
        $dir  = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $branches    = $this->connectionManager->getActiveBranches();
        $branchCodes = $branches->pluck('code')->all();

        $query = ClienteMaestro::query()
            ->select(['id', 'id_global', 'rfc', 'razon_social', 'saldo_actual', 'status']);

        if ($search !== '') {
            $rfcNorm = ClienteSaldosService::normalizarRfc($search);
            $query->where(function ($q) use ($search, $rfcNorm) {
                $q->where('razon_social', 'LIKE', "%{$search}%")
                    ->orWhere('rfc', 'LIKE', "%{$search}%");
                if ($rfcNorm !== '') {
                    $q->orWhereRaw(ClienteSaldosService::RFC_SQL_MAESTRO . ' LIKE ?', ["%{$rfcNorm}%"]);
                }
                if (ctype_digit($search)) {
                    $q->orWhere('id_global', (int) $search);
                }
            });
        }

        if ($conSaldo) {
            $query->where('saldo_actual', '>', 0);
        }

        $sortMap = [
            'id_global'    => 'id_global',
            'rfc'          => 'rfc',
            'razon_social' => 'razon_social',
            'saldo_total'  => 'saldo_actual',
        ];
        $orderCol = $sortMap[$sort] ?? 'saldo_actual';

        $clientes = $query
            ->orderBy($orderCol, $dir)
            ->orderBy('id_global', 'asc')
            ->paginate($perPage)
            ->withQueryString();

        // Cargar saldos por sucursal para la página actual en una sola consulta
        $rfcsPagina = $clientes->getCollection()
            ->map(fn ($c) => ClienteSaldosService::normalizarRfc((string) $c->rfc))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $saldosMap = []; // rfcNorm => [branch_code => ['saldo' => float, 'existe' => bool]]
        if (!empty($rfcsPagina) && !empty($branchCodes)) {
            $saldosRows = ClienteSaldoSucursal::query()
                ->whereIn('rfc', $rfcsPagina)
                ->whereIn('branch_code', $branchCodes)
                ->get(['rfc', 'branch_code', 'saldo', 'existe_en_sucursal']);

            foreach ($saldosRows as $sr) {
                $saldosMap[$sr->rfc][$sr->branch_code] = [
                    'saldo'  => (float) $sr->saldo,
                    'existe' => (bool) $sr->existe_en_sucursal,
                ];
            }
        }

        // Enriquecer cada cliente de la página con el desglose por sucursal y suma total
        $clientes->getCollection()->transform(function ($c) use ($branches, $saldosMap) {
            $rfcNorm = ClienteSaldosService::normalizarRfc((string) $c->rfc);
            $desglose = [];
            $suma = 0.0;
            $tieneRegistroSaldo = isset($saldosMap[$rfcNorm]);

            foreach ($branches as $b) {
                $code = (string) $b->code;
                if (isset($saldosMap[$rfcNorm][$code])) {
                    $info = $saldosMap[$rfcNorm][$code];
                    $desglose[$code] = $info;
                    $suma += $info['saldo'];
                } else {
                    $desglose[$code] = ['saldo' => 0.0, 'existe' => false];
                }
            }

            $c->saldos_por_sucursal = $desglose;
            $c->saldo_total = $tieneRegistroSaldo
                ? round($suma, 2)
                : round((float) ($c->saldo_actual ?? 0), 2);

            return $c;
        });

        // Totales globales por sucursal (para tarjetas resumen)
        $totalesSucursal = [];
        $totalGlobal = 0.0;
        if (!empty($branchCodes)) {
            $agg = DB::table('clientes_saldos_sucursal')
                ->select(
                    'branch_code',
                    DB::raw('ROUND(SUM(saldo), 2) as total_saldo'),
                    DB::raw('SUM(CASE WHEN existe_en_sucursal = 1 THEN 1 ELSE 0 END) as clientes_en_sucursal'),
                    DB::raw('MAX(synced_at) as ultima_sync')
                )
                ->whereIn('branch_code', $branchCodes)
                ->groupBy('branch_code')
                ->get()
                ->keyBy('branch_code');

            foreach ($branches as $b) {
                $row = $agg[$b->code] ?? null;
                $monto = $row ? (float) $row->total_saldo : 0.0;
                $totalesSucursal[$b->code] = [
                    'name'        => strtoupper((string) $b->name),
                    'total'       => $monto,
                    'clientes'    => $row ? (int) $row->clientes_en_sucursal : 0,
                    'ultima_sync' => $row?->ultima_sync,
                ];
                $totalGlobal += $monto;
            }
        }

        $ultimaSync = DB::table('clientes_saldos_sucursal')->max('synced_at');
        $cursores   = ClienteSaldoCursor::all()->keyBy('branch_code');

        return view('clientes.saldos', [
            'clientes'        => $clientes,
            'branches'        => $branches,
            'totalesSucursal' => $totalesSucursal,
            'totalGlobal'     => round($totalGlobal, 2),
            'ultimaSync'      => $ultimaSync,
            'cursores'        => $cursores,
            'search'          => $search,
            'conSaldo'        => $conSaldo,
            'per_page'        => $perPage,
            'sort'            => $sort,
            'dir'             => $dir,
        ]);
    }

    /**
     * Lanza la sincronización masiva de saldos en segundo plano.
     */
    public function sync(): JsonResponse
    {
        $statusFile = SyncClientesSaldos::statusFile();
        if (file_exists($statusFile)) {
            $current = json_decode((string) @file_get_contents($statusFile), true);
            if (is_array($current)
                && ($current['status'] ?? '') === 'running'
                && (time() - (int) ($current['updated_at'] ?? 0)) < 600) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ya hay una sincronización de saldos en curso. Espera a que termine.',
                ], 409);
            }
        }

        file_put_contents($statusFile, json_encode([
            'status'     => 'running',
            'message'    => 'Iniciando sincronización de saldos...',
            'step'       => 0,
            'total'      => 1,
            'updated_at' => time(),
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);

        BackgroundProcess::artisan(
            'unidata:sync-clientes-saldos',
            storage_path('logs/sync_clientes_saldos_bg.log')
        );

        return response()->json([
            'success' => true,
            'message' => 'Sincronización de saldos iniciada en segundo plano.',
        ]);
    }

    /**
     * Devuelve el avance de la sincronización en segundo plano.
     */
    public function syncStatus(): JsonResponse
    {
        $statusFile = SyncClientesSaldos::statusFile();
        if (!file_exists($statusFile)) {
            return response()->json(['status' => 'idle']);
        }

        $data = json_decode((string) @file_get_contents($statusFile), true);
        if (!is_array($data)) {
            return response()->json(['status' => 'idle']);
        }

        if (($data['status'] ?? '') === 'running' && (time() - (int) ($data['updated_at'] ?? 0)) >= 600) {
            $data['status']  = 'error';
            $data['message'] = 'El proceso de sincronización dejó de responder. Intenta nuevamente.';
        }

        return response()->json($data);
    }

    /**
     * Exporta los saldos por sucursal y el total acumulado en CSV (UTF-8 con BOM).
     */
    public function export(Request $request): StreamedResponse
    {
        $search   = trim((string) $request->string('q'));
        $conSaldo = $request->boolean('con_saldo');

        $branches    = $this->connectionManager->getActiveBranches();
        $branchCodes = $branches->pluck('code')->all();

        $query = ClienteMaestro::query()
            ->select(['id', 'id_global', 'rfc', 'razon_social', 'saldo_actual'])
            ->orderByDesc('saldo_actual')
            ->orderBy('id_global');

        if ($search !== '') {
            $rfcNorm = ClienteSaldosService::normalizarRfc($search);
            $query->where(function ($q) use ($search, $rfcNorm) {
                $q->where('razon_social', 'LIKE', "%{$search}%")
                    ->orWhere('rfc', 'LIKE', "%{$search}%");
                if ($rfcNorm !== '') {
                    $q->orWhereRaw(ClienteSaldosService::RFC_SQL_MAESTRO . ' LIKE ?', ["%{$rfcNorm}%"]);
                }
                if (ctype_digit($search)) {
                    $q->orWhere('id_global', (int) $search);
                }
            });
        }

        if ($conSaldo) {
            $query->where('saldo_actual', '>', 0);
        }

        $filename = 'saldos_clientes_' . now()->format('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query, $branches, $branchCodes) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            $headers = ['IDGlobal', 'RFC', 'Razón Social'];
            foreach ($branches as $b) {
                $headers[] = strtoupper((string) $b->name);
            }
            $headers[] = 'Saldo Total';
            fputcsv($out, $headers);

            $query->chunk(500, function ($rows) use ($out, $branches, $branchCodes) {
                $rfcs = $rows->map(fn ($r) => ClienteSaldosService::normalizarRfc((string) $r->rfc))
                    ->filter()->unique()->values()->all();

                $map = [];
                if (!empty($rfcs) && !empty($branchCodes)) {
                    $saldos = ClienteSaldoSucursal::query()
                        ->whereIn('rfc', $rfcs)
                        ->whereIn('branch_code', $branchCodes)
                        ->get(['rfc', 'branch_code', 'saldo', 'existe_en_sucursal']);
                    foreach ($saldos as $s) {
                        $map[$s->rfc][$s->branch_code] = [
                            'saldo'  => (float) $s->saldo,
                            'existe' => (bool) $s->existe_en_sucursal,
                        ];
                    }
                }

                foreach ($rows as $r) {
                    $rfcNorm = ClienteSaldosService::normalizarRfc((string) $r->rfc);
                    $line = [(int) $r->id_global, $r->rfc, $r->razon_social];
                    $total = 0.0;
                    $tiene = isset($map[$rfcNorm]);

                    foreach ($branches as $b) {
                        $info = $map[$rfcNorm][$b->code] ?? null;
                        if ($info && $info['existe']) {
                            $line[] = number_format($info['saldo'], 2, '.', '');
                            $total += $info['saldo'];
                        } else {
                            $line[] = '';
                        }
                    }

                    $line[] = number_format($tiene ? $total : (float) ($r->saldo_actual ?? 0), 2, '.', '');
                    fputcsv($out, $line);
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
