<?php

namespace App\Console\Commands;

use App\Services\ClienteSaldosService;
use Illuminate\Console\Command;
use Throwable;

class SyncClientesSaldos extends Command
{
    protected $signature   = 'unidata:sync-clientes-saldos';
    protected $description = 'Sincroniza el Saldo_Actual de todos los clientes del maestro desde todas las sucursales activas y consolida el total.';

    public static function statusFile(): string
    {
        return storage_path('app/sync_clientes_saldos_status.json');
    }

    private function writeStatus(string $status, string $message, int $step = 0, int $total = 0, array $extra = []): void
    {
        $payload = array_merge([
            'status'     => $status, // running | done | error
            'message'    => $message,
            'step'       => $step,
            'total'      => $total,
            'updated_at' => time(),
        ], $extra);

        file_put_contents(
            self::statusFile(),
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            LOCK_EX
        );
    }

    public function handle(ClienteSaldosService $saldosService): int
    {
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $this->writeStatus('running', 'Iniciando sincronización de saldos de clientes...', 0, 1);

        try {
            $res = $saldosService->sincronizarTodos(function (int $step, int $total, string $msg) {
                $this->writeStatus('running', $msg, $step, $total);
                $this->line("[{$step}/{$total}] {$msg}");
            });

            $this->writeStatus('done', $res['message'], 1, 1, [
                'clientes'      => $res['clientes'],
                'sucursales_ok' => $res['sucursales_ok'],
                'errores'       => $res['errores'],
                'finished_at'   => time(),
            ]);

            $this->info($res['message']);
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->writeStatus('error', 'Error al sincronizar saldos: ' . $e->getMessage(), 0, 1, [
                'finished_at' => time(),
            ]);
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
