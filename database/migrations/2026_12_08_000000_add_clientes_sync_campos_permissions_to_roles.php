<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permisos nuevos de la Lista de Clientes:
 *   actions.clientes_sync   → botón verde "Homologar Clientes" (sincronización masiva)
 *   actions.clientes_campos → botón "Configurar Campos" (campos del formulario y de sucursal)
 * Se activan solo en el rol Administrador; los demás roles los reciben apagados.
 * Solo agrega las llaves: no toca los permisos que cada rol ya tiene.
 */
return new class extends Migration
{
    private const PERMISOS = ['clientes_sync', 'clientes_campos'];

    public function up(): void
    {
        foreach (DB::table('roles')->get(['id', 'slug', 'permissions']) as $role) {
            $perms = json_decode((string) $role->permissions, true) ?: [];
            $perms['actions'] ??= [];
            $cambio = false;
            foreach (self::PERMISOS as $permiso) {
                if (array_key_exists($permiso, $perms['actions'])) {
                    continue;
                }
                $perms['actions'][$permiso] = $role->slug === 'administrador';
                $cambio = true;
            }
            if ($cambio) {
                DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($perms)]);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('roles')->get(['id', 'permissions']) as $role) {
            $perms = json_decode((string) $role->permissions, true) ?: [];
            if (!isset($perms['actions'])) {
                continue;
            }
            $cambio = false;
            foreach (self::PERMISOS as $permiso) {
                if (array_key_exists($permiso, $perms['actions'])) {
                    unset($perms['actions'][$permiso]);
                    $cambio = true;
                }
            }
            if ($cambio) {
                DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($perms)]);
            }
        }
    }
};
