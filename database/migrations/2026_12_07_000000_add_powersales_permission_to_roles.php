<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permiso nuevo modules.powersales (menú PowerSales: Auditoría, Mapeo de Campos, Mapeo Geográfico).
 * Se activa solo en el rol Administrador; los demás roles lo reciben apagado.
 * Solo agrega la llave: no toca los permisos que cada rol ya tiene.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('roles')->get(['id', 'slug', 'permissions']) as $role) {
            $perms = json_decode((string) $role->permissions, true) ?: [];
            $perms['modules'] ??= [];
            if (array_key_exists('powersales', $perms['modules'])) {
                continue;
            }
            $perms['modules']['powersales'] = $role->slug === 'administrador';
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($perms)]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('roles')->get(['id', 'permissions']) as $role) {
            $perms = json_decode((string) $role->permissions, true) ?: [];
            if (!isset($perms['modules']) || !array_key_exists('powersales', $perms['modules'])) {
                continue;
            }
            unset($perms['modules']['powersales']);
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($perms)]);
        }
    }
};
