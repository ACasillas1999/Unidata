<?php

namespace App\Console\Commands;

use App\Models\ClienteMaestro;
use App\Models\ClienteSaldoCursor;
use App\Services\BranchConnectionManager;
use App\Services\ClienteSaldosService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Detecta cambios de Saldo_Actual en la tabla `cambios` de cada sucursal activa
 * (sin modificar la tabla `cambios` ni interferir con Proteo), recalcula la suma
 * acumulada en todas las sucursales y envía un único POST /customers con BranchId = 99.
 */
class WatchClientesSaldos extends Command
{
    protected $signature = 'unidata:watch-clientes-saldos
        {--once : Ejecuta un solo ciclo y termina}
        {--dry-run : Simula lectura, suma y payload sin escribir en BD ni enviar POST a PowerSales}
        {--init-cursors : Inicializa el cursor ultimo_cambio_id al MAX(id) actual de cada sucursal sin procesar histórico}
        {--branch= : Procesa únicamente esta sucursal (código)}
        {--id= : Procesa un ID específico de la tabla cambios (útil para pruebas)}
        {--interval=5 : Segundos de espera entre ciclos en modo continuo}';

    protected $description = 'Monitorea la tabla cambios (Saldo_Actual) de sucursales por puntero de ID y envía el saldo acumulado a PowerSales (BranchId 99).';

    private function logger()
    {
        return Log::build([
            'driver' => 'single',
            'path'   => storage_path('logs/saldos_clientes_watcher.log'),
        ]);
    }

    public function handle(BranchConnectionManager $manager, ClienteSaldosService $saldosService): int
    {
        set_time_limit(0);

        $once        = (bool) $this->option('once');
        $dryRun      = (bool) $this->option('dry-run') || (bool) config('services.saldos_watcher.dry_run', false);
        $initCursors = (bool) $this->option('init-cursors');
        $onlyBranch  = trim((string) ($this->option('branch') ?? ''));
        $onlyId      = $this->option('id') !== null ? (int) $this->option('id') : null;
        $interval    = max(2, (int) $this->option('interval'));

        if ($dryRun) {
            $this->warn('=== MODO SIMULACIÓN (--dry-run): no se moverán cursores ni se enviarán POST reales a PowerSales ===');
        }

        if ($initCursors) {
            return $this->inicializarCursores($manager, $onlyBranch, $dryRun);
        }

        do {
            $this->ejecutarCiclo($manager, $saldosService, $onlyBranch, $onlyId, $dryRun);

            if ($once || $onlyId !== null) {
                break;
            }

            sleep($interval);
        } while (true);

        return self::SUCCESS;
    }

    private function inicializarCursores(BranchConnectionManager $manager, string $onlyBranch, bool $dryRun): int
    {
        $branches = $manager->getActiveBranches();
        foreach ($branches as $branch) {
            if ($onlyBranch !== '' && strcasecmp($branch->code, $onlyBranch) !== 0) {
                continue;
            }
            try {
                $conn = $manager->connect($branch->code);
                if (!$conn->getSchemaBuilder()->hasTable('cambios')) {
                    $this->line("[{$branch->code}] No tiene tabla `cambios` (omitida).");
                    continue;
                }
                $maxId = (int) ($conn->table('cambios')->max('id') ?? 0);
                if (!$dryRun) {
                    ClienteSaldoCursor::updateOrCreate(
                        ['branch_code' => $branch->code],
                        ['ultimo_cambio_id' => $maxId, 'ultimo_check_at' => now(), 'ultimo_error' => null]
                    );
                }
                $this->info("[{$branch->code}] Cursor inicializado en ultimo_cambio_id = {$maxId}" . ($dryRun ? ' (dry-run)' : ''));
            } catch (Throwable $e) {
                $this->error("[{$branch->code}] Error: " . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    private function ejecutarCiclo(
        BranchConnectionManager $manager,
        ClienteSaldosService $saldosService,
        string $onlyBranch,
        ?int $onlyId,
        bool $dryRun
    ): void {
        $allBranches = $manager->getActiveBranches();
        if ($allBranches->isEmpty()) {
            $this->warn('No hay sucursales activas.');
            return;
        }

        foreach ($allBranches as $branch) {
            $code = (string) $branch->code;
            if ($onlyBranch !== '' && strcasecmp($code, $onlyBranch) !== 0) {
                continue;
            }

            try {
                $conn = $manager->connect($code);
                if (!$conn->getSchemaBuilder()->hasTable('cambios')) {
                    continue;
                }

                $cursor = ClienteSaldoCursor::where('branch_code', $code)->first();

                if ($onlyId !== null) {
                    $rows = $conn->table('cambios')
                        ->where('id', $onlyId)
                        ->get(['id', 'tabla', 'clave_registro', 'campos_modificados', 'fecha_cambio']);
                } elseif (!$cursor) {
                    // Primera vez que se observa esta sucursal: no reprocesar todo el histórico
                    $maxId = (int) ($conn->table('cambios')->max('id') ?? 0);
                    if ($dryRun) {
                        $this->line("[{$code}] Sin cursor aún (MAX id={$maxId}). En --dry-run se muestran los últimos 3 cambios de Saldo_Actual:");
                        $rows = $conn->table('cambios')
                            ->whereRaw("LOWER(tabla) = 'clientes'")
                            ->whereRaw("FIND_IN_SET('Saldo_Actual', REPLACE(campos_modificados, ' ', '')) > 0")
                            ->orderByDesc('id')
                            ->limit(3)
                            ->get(['id', 'tabla', 'clave_registro', 'campos_modificados', 'fecha_cambio'])
                            ->reverse()
                            ->values();
                    } else {
                        ClienteSaldoCursor::create([
                            'branch_code'      => $code,
                            'ultimo_cambio_id' => $maxId,
                            'ultimo_check_at'  => now(),
                            'ultimo_error'     => null,
                        ]);
                        $this->info("[{$code}] Cursor creado en MAX(id) = {$maxId}. Esperando nuevos cambios...");
                        continue;
                    }
                } else {
                    $rows = $conn->table('cambios')
                        ->where('id', '>', (int) $cursor->ultimo_cambio_id)
                        ->whereRaw("LOWER(tabla) = 'clientes'")
                        ->whereRaw("FIND_IN_SET('Saldo_Actual', REPLACE(campos_modificados, ' ', '')) > 0")
                        ->orderBy('id')
                        ->limit(50)
                        ->get(['id', 'tabla', 'clave_registro', 'campos_modificados', 'fecha_cambio']);

                    if ($rows->isEmpty()) {
                        // Avanzar el puntero también si hubo cambios de otras tablas para mantener la consulta ligera
                        $maxIdActual = (int) ($conn->table('cambios')->max('id') ?? $cursor->ultimo_cambio_id);
                        if (!$dryRun) {
                            $cursor->update([
                                'ultimo_cambio_id' => max((int) $cursor->ultimo_cambio_id, $maxIdActual),
                                'ultimo_check_at'  => now(),
                                'ultimo_error'     => null,
                            ]);
                        }
                        continue;
                    }
                }

                if ($rows->isEmpty()) {
                    continue;
                }

                // Agrupar por clave_registro para no enviar múltiples POST al mismo cliente en el mismo lote
                $maxIdProcesado = $cursor ? (int) $cursor->ultimo_cambio_id : 0;
                $porClave = [];
                foreach ($rows as $r) {
                    $rid = (int) $r->id;
                    if ($rid > $maxIdProcesado) {
                        $maxIdProcesado = $rid;
                    }
                    $clave = trim((string) $r->clave_registro);
                    if ($clave !== '') {
                        $porClave[$clave] = $r;
                    }
                }

                foreach ($porClave as $claveCliente => $cambioRow) {
                    $this->procesarCambioCliente($conn, $code, $claveCliente, $cambioRow, $saldosService, $allBranches, $dryRun);
                }

                if (!$dryRun && $onlyId === null) {
                    ClienteSaldoCursor::updateOrCreate(
                        ['branch_code' => $code],
                        [
                            'ultimo_cambio_id' => $maxIdProcesado,
                            'ultimo_check_at'  => now(),
                            'ultimo_error'     => null,
                        ]
                    );
                }
            } catch (Throwable $e) {
                $err = $e->getMessage();
                $this->error("[{$code}] Error consultando cambios: {$err}");
                $this->logger()->error("[{$code}] Error en watcher: {$err}");
                if (!$dryRun) {
                    ClienteSaldoCursor::updateOrCreate(
                        ['branch_code' => $code],
                        ['ultimo_check_at' => now(), 'ultimo_error' => mb_substr($err, 0, 1000)]
                    );
                }
            }
        }
    }

    private function procesarCambioCliente(
        $connSucursal,
        string $branchCode,
        string $claveCliente,
        object $cambioRow,
        ClienteSaldosService $saldosService,
        $allBranches,
        bool $dryRun
    ): void {
        $cliRow = $connSucursal->table('clientes')
            ->where('Cliente', $claveCliente)
            ->first(['Cliente', 'IdGlobal', 'RFC', 'Razon_Social', 'Saldo_Actual']);

        if (!$cliRow) {
            $this->warn("[{$branchCode}] cambio #{$cambioRow->id}: Cliente #{$claveCliente} no encontrado en tabla clientes.");
            return;
        }

        $idGlobal = (int) ($cliRow->IdGlobal ?? 0);
        $rfcNorm = ClienteSaldosService::normalizarRfc((string) ($cliRow->RFC ?? ''));

        $maestro = null;
        if ($idGlobal > 0) {
            $maestro = ClienteMaestro::where('id_global', $idGlobal)->first();
        }
        if (!$maestro && $rfcNorm !== '') {
            $maestro = ClienteMaestro::whereRaw(ClienteSaldosService::RFC_SQL_MAESTRO . ' = ?', [$rfcNorm])->first();
        }

        if (!$maestro) {
            $this->warn("[{$branchCode}] cambio #{$cambioRow->id}: Cliente #{$claveCliente} (IdGlobal={$idGlobal}, RFC={$rfcNorm}) no existe en clientes_maestro; se omite.");
            $this->logger()->warning("Cambio #{$cambioRow->id} ({$branchCode}) omitido: no está en clientes_maestro", [
                'cliente'   => $claveCliente,
                'id_global' => $idGlobal,
                'rfc'       => $rfcNorm,
            ]);
            return;
        }

        $res = $saldosService->recalcularCliente($maestro, true, $dryRun, $allBranches);

        $desglose = [];
        foreach ($res['por_sucursal'] as $bCode => $info) {
            $desglose[] = $bCode . '=' . ($info['existe'] ? number_format($info['saldo'], 2, '.', '') : 'N/E');
        }
        $psOk = (bool) ($res['powersales']['success'] ?? false);
        $psBranch = $res['powersales']['branch_id'] ?? '?';
        $psBalance = $res['powersales']['payload']['AccountBalance'] ?? $res['total'];

        $line = sprintf(
            '[%s] cambio #%d | IdGlobal=%d RFC=%s | %s | TOTAL=%s | PS BranchId=%s AccountBalance=%s (%s)',
            $branchCode,
            $cambioRow->id,
            $res['id_global'],
            $res['rfc'],
            implode(', ', $desglose),
            number_format($res['total'], 2, '.', ''),
            $psBranch,
            $psBalance,
            $dryRun ? 'DRY-RUN' : ($psOk ? 'POST OK' : 'POST ERROR: ' . ($res['powersales']['message'] ?? ''))
        );

        $this->info($line);
        $this->logger()->info($line, [
            'cambio_id'  => $cambioRow->id,
            'branch'     => $branchCode,
            'dry_run'    => $dryRun,
            'total'      => $res['total'],
            'powersales' => [
                'success'   => $psOk,
                'branch_id' => $psBranch,
                'message'   => $res['powersales']['message'] ?? '',
            ],
        ]);
    }
}
