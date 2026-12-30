<?php

namespace App\Services;

use App\Http\Controllers\Concerns\ClienteSucursalHelpers;
use App\Models\ClienteMaestro;
use App\Models\ClienteSaldoSucursal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Consolida los saldos de clientes desde todas las sucursales activas,
 * persiste el desglose por sucursal en `clientes_saldos_sucursal`,
 * actualiza `clientes_maestro.saldo_actual` con la suma total
 * y envía el cliente a PowerSales con BranchId = 99.
 */
class ClienteSaldosService
{
    use ClienteSucursalHelpers;

    public const RFC_SQL_SUCURSAL = "REPLACE(REPLACE(UPPER(RFC), ' ', ''), '-', '')";
    public const RFC_SQL_MAESTRO  = "REPLACE(REPLACE(UPPER(rfc), ' ', ''), '-', '')";

    public function __construct(
        protected BranchConnectionManager $connectionManager,
        protected PowerSalesService $powerSales
    ) {}

    public static function normalizarRfc(string $rfc): string
    {
        return str_replace([' ', '-'], '', mb_strtoupper(trim($rfc)));
    }

    /**
     * Lee el Saldo_Actual de un cliente en todas las sucursales activas.
     * Empata por IdGlobal > 0 y, como respaldo, por RFC normalizado.
     *
     * @return array{
     *   por_sucursal: array<string, array{existe: bool, saldo: float, error: ?string}>,
     *   total: float,
     *   errores: array<string, string>
     * }
     */
    public function leerSaldosCliente(ClienteMaestro $cliente, ?Collection $branches = null): array
    {
        $branches ??= $this->connectionManager->getActiveBranches();
        $rfcNorm = self::normalizarRfc((string) $cliente->rfc);
        $idGlobal = (int) ($cliente->id_global ?? 0);

        $porSucursal = [];
        $errores = [];
        $total = 0.0;

        foreach ($branches as $branch) {
            $code = (string) $branch->code;
            try {
                $conn = $this->connectionManager->connect($code);
                $row = null;
                if ($idGlobal > 0) {
                    $row = $conn->table('clientes')
                        ->where('IdGlobal', $idGlobal)
                        ->first(['Saldo_Actual']);
                }
                if (!$row && $rfcNorm !== '') {
                    $row = $conn->table('clientes')
                        ->whereRaw(self::RFC_SQL_SUCURSAL . ' = ?', [$rfcNorm])
                        ->first(['Saldo_Actual']);
                }

                if ($row) {
                    $saldo = round((float) ($row->Saldo_Actual ?? 0), 2);
                    $porSucursal[$code] = ['existe' => true, 'saldo' => $saldo, 'error' => null];
                    $total += $saldo;
                } else {
                    $porSucursal[$code] = ['existe' => false, 'saldo' => 0.0, 'error' => null];
                }
            } catch (Throwable $e) {
                $msg = $this->cleanUtf8($e->getMessage());
                $errores[$code] = $msg;
                // Si la sucursal no responde, conservar el último saldo conocido en BD local para no perderlo en la suma
                $prev = ClienteSaldoSucursal::where('rfc', $rfcNorm)
                    ->where('branch_code', $code)
                    ->first();
                $saldoPrev = $prev ? round((float) $prev->saldo, 2) : 0.0;
                $existePrev = $prev ? (bool) $prev->existe_en_sucursal : false;
                $porSucursal[$code] = ['existe' => $existePrev, 'saldo' => $saldoPrev, 'error' => $msg];
                $total += $saldoPrev;
            }
        }

        return [
            'por_sucursal' => $porSucursal,
            'total'        => round($total, 2),
            'errores'      => $errores,
        ];
    }

    /**
     * Persiste el desglose por sucursal en `clientes_saldos_sucursal`
     * y actualiza `clientes_maestro.saldo_actual` con la suma total.
     */
    public function guardarSaldosCliente(ClienteMaestro $cliente, array $porSucursal, float $total): void
    {
        $rfcNorm = self::normalizarRfc((string) $cliente->rfc);
        $idGlobal = (int) ($cliente->id_global ?? 0);
        $now = now();

        $rows = [];
        foreach ($porSucursal as $code => $info) {
            // No sobrescribir si esa sucursal tuvo error de conexión
            if (!empty($info['error'])) {
                continue;
            }
            $rows[] = [
                'rfc'                => $rfcNorm,
                'id_global'          => $idGlobal,
                'branch_code'        => (string) $code,
                'saldo'              => round((float) ($info['saldo'] ?? 0), 2),
                'existe_en_sucursal' => !empty($info['existe']) ? 1 : 0,
                'synced_at'          => $now,
                'created_at'         => $now,
                'updated_at'         => $now,
            ];
        }

        if (!empty($rows)) {
            ClienteSaldoSucursal::upsert(
                $rows,
                ['rfc', 'branch_code'],
                ['id_global', 'saldo', 'existe_en_sucursal', 'synced_at', 'updated_at']
            );
        }

        $cliente->saldo_actual = round($total, 2);
        $cliente->save();
    }

    /**
     * Recalcula el saldo acumulado de un cliente en todas las sucursales activas,
     * opcionalmente guarda en BD y envía el POST consolidado a PowerSales (BranchId = 99).
     */
    public function recalcularCliente(
        ClienteMaestro $cliente,
        bool $enviarPowerSales = true,
        bool $dryRun = false,
        ?Collection $branches = null
    ): array {
        $lectura = $this->leerSaldosCliente($cliente, $branches);

        if (!$dryRun) {
            $this->guardarSaldosCliente($cliente, $lectura['por_sucursal'], $lectura['total']);
        }

        $psResult = null;
        if ($enviarPowerSales) {
            $data = $this->toBranchFormat($cliente->toArray());
            $data['Saldo_Actual'] = $lectura['total'];
            $branchIdConsolidado = (int) config('services.powersales.cliente_branch_id', 99);
            $psResult = $this->powerSales->syncCliente($data, $branchIdConsolidado, $dryRun);
        }

        return [
            'id_global'    => (int) $cliente->id_global,
            'rfc'          => $cliente->rfc,
            'razon_social' => $cliente->razon_social,
            'por_sucursal' => $lectura['por_sucursal'],
            'total'        => $lectura['total'],
            'errores'      => $lectura['errores'],
            'powersales'   => $psResult,
        ];
    }

    /**
     * Sincronización masiva de saldos para todos los clientes de `clientes_maestro`
     * contra todas las sucursales activas (1 recorrido por sucursal, en chunks).
     *
     * @param callable|null $onProgress fn(int $step, int $totalSteps, string $message): void
     */
    public function sincronizarTodos(?callable $onProgress = null): array
    {
        $branches = $this->connectionManager->getActiveBranches();
        $totalBranches = $branches->count();
        $totalSteps = $totalBranches + 1; // N sucursales + 1 paso final de consolidación

        if ($totalBranches === 0) {
            return [
                'clientes'       => 0,
                'sucursales_ok'  => [],
                'errores'        => [],
                'message'        => 'No hay sucursales activas configuradas.',
            ];
        }

        $onProgress && $onProgress(0, $totalSteps, 'Cargando catálogo maestro de clientes...');

        // Mapas O(1) de clientes del maestro
        $maestroByRfc = [];      // rfcNorm => ['id' => pk, 'rfc_norm' => str, 'id_global' => int]
        $maestroByIdGlobal = []; // id_global => rfcNorm

        ClienteMaestro::query()
            ->select(['id', 'id_global', 'rfc'])
            ->orderBy('id')
            ->chunk(2000, function ($rows) use (&$maestroByRfc, &$maestroByIdGlobal) {
                foreach ($rows as $r) {
                    $rfcNorm = self::normalizarRfc((string) $r->rfc);
                    if ($rfcNorm === '') {
                        continue;
                    }
                    $idG = (int) ($r->id_global ?? 0);
                    $maestroByRfc[$rfcNorm] = [
                        'id'        => (int) $r->id,
                        'rfc_norm'  => $rfcNorm,
                        'id_global' => $idG,
                    ];
                    if ($idG > 0 && !isset($maestroByIdGlobal[$idG])) {
                        $maestroByIdGlobal[$idG] = $rfcNorm;
                    }
                }
            });

        $totalClientes = count($maestroByRfc);
        if ($totalClientes === 0) {
            return [
                'clientes'      => 0,
                'sucursales_ok' => [],
                'errores'       => [],
                'message'       => 'No hay clientes en el Catálogo Maestro.',
            ];
        }

        $sucursalesOk = [];
        $errores = [];
        $step = 0;

        foreach ($branches as $branch) {
            $step++;
            $code = (string) $branch->code;
            $name = strtoupper((string) $branch->name);
            $onProgress && $onProgress($step, $totalSteps, "Leyendo saldos de {$name} ({$step}/{$totalBranches})...");

            try {
                $conn = $this->connectionManager->connect($code);

                // Acumular saldos encontrados en esta sucursal por rfcNorm
                // Si el RFC aparece más de una vez en una sucursal, se suman sus saldos
                $encontrados = []; // rfcNorm => float

                $conn->table('clientes')
                    ->select(['Cliente', 'IdGlobal', 'RFC', 'Saldo_Actual'])
                    ->orderBy('Cliente')
                    ->chunk(2000, function ($rows) use (&$encontrados, &$maestroByRfc, &$maestroByIdGlobal) {
                        foreach ($rows as $row) {
                            $idG = (int) ($row->IdGlobal ?? 0);
                            $rfcNorm = null;

                            if ($idG > 0 && isset($maestroByIdGlobal[$idG])) {
                                $rfcNorm = $maestroByIdGlobal[$idG];
                            } else {
                                $cand = self::normalizarRfc((string) ($row->RFC ?? ''));
                                if ($cand !== '' && isset($maestroByRfc[$cand])) {
                                    $rfcNorm = $cand;
                                }
                            }

                            if ($rfcNorm === null) {
                                continue;
                            }

                            $saldo = (float) ($row->Saldo_Actual ?? 0);
                            $encontrados[$rfcNorm] = ($encontrados[$rfcNorm] ?? 0.0) + $saldo;
                        }
                    });

                // Persistir en lotes en clientes_saldos_sucursal para TODOS los clientes del maestro
                $now = now();
                $batch = [];
                foreach ($maestroByRfc as $rfcNorm => $meta) {
                    $existe = array_key_exists($rfcNorm, $encontrados);
                    $batch[] = [
                        'rfc'                => $rfcNorm,
                        'id_global'          => $meta['id_global'],
                        'branch_code'        => $code,
                        'saldo'              => $existe ? round($encontrados[$rfcNorm], 2) : 0.00,
                        'existe_en_sucursal' => $existe ? 1 : 0,
                        'synced_at'          => $now,
                        'created_at'         => $now,
                        'updated_at'         => $now,
                    ];

                    if (count($batch) >= 1000) {
                        ClienteSaldoSucursal::upsert(
                            $batch,
                            ['rfc', 'branch_code'],
                            ['id_global', 'saldo', 'existe_en_sucursal', 'synced_at', 'updated_at']
                        );
                        $batch = [];
                    }
                }
                if (!empty($batch)) {
                    ClienteSaldoSucursal::upsert(
                        $batch,
                        ['rfc', 'branch_code'],
                        ['id_global', 'saldo', 'existe_en_sucursal', 'synced_at', 'updated_at']
                    );
                }

                $sucursalesOk[] = $name;
            } catch (Throwable $e) {
                $errores[$name] = $this->cleanUtf8($e->getMessage());
            }
        }

        // Paso final: actualizar `clientes_maestro.saldo_actual` con la suma de todas las sucursales activas
        $onProgress && $onProgress($totalSteps, $totalSteps, 'Consolidando saldos totales en Catálogo Maestro...');

        $activeCodes = $branches->pluck('code')->all();
        $totalesPorRfc = DB::table('clientes_saldos_sucursal')
            ->select('rfc', DB::raw('ROUND(SUM(saldo), 2) as total_saldo'))
            ->whereIn('branch_code', $activeCodes)
            ->groupBy('rfc')
            ->pluck('total_saldo', 'rfc')
            ->all();

        $updates = [];
        foreach ($maestroByRfc as $rfcNorm => $meta) {
            $updates[$meta['id']] = round((float) ($totalesPorRfc[$rfcNorm] ?? 0), 2);
        }

        foreach (array_chunk($updates, 500, true) as $chunk) {
            $cases = [];
            $ids = [];
            foreach ($chunk as $id => $val) {
                $idInt = (int) $id;
                $valFmt = number_format((float) $val, 2, '.', '');
                $cases[] = "WHEN {$idInt} THEN {$valFmt}";
                $ids[] = $idInt;
            }
            $caseSql = implode(' ', $cases);
            $idList = implode(',', $ids);
            DB::connection('db_master')->statement(
                "UPDATE clientes_maestro SET saldo_actual = CASE id {$caseSql} END, updated_at = NOW() WHERE id IN ({$idList})"
            );
        }

        $msg = "Sincronización completada: {$totalClientes} clientes actualizados en "
            . count($sucursalesOk) . "/{$totalBranches} sucursal(es)"
            . ($sucursalesOk ? ' (' . implode(', ', $sucursalesOk) . ')' : '')
            . ($errores ? '. Sin conexión: ' . implode(', ', array_keys($errores)) : '') . '.';

        return [
            'clientes'      => $totalClientes,
            'sucursales_ok' => $sucursalesOk,
            'errores'       => $errores,
            'message'       => $msg,
        ];
    }

    private function cleanUtf8(string $s): string
    {
        if (mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        $c = @mb_convert_encoding($s, 'UTF-8', 'Windows-1252, ISO-8859-1, ASCII');
        return ($c !== false && mb_check_encoding($c, 'UTF-8')) ? $c : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
}
