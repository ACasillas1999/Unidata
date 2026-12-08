<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permiso nuevo actions.inventario_editar (Artículos → Inventario: Editar Mín/Máx, Carga Masiva y Plantilla CSV).
 * Antes cualquier rol podía modificar; para no quitarle nada a quien no se pidió, se activa en todos los roles
 * menos en los auxiliares (slug o nombre que empieza con "auxiliar"), que quedan en solo consulta.
 * Solo agrega la llave: no toca los permisos que cada rol ya tiene.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('roles')->get(['id', 'name', 'slug', 'permissions']) as $role) {
            $perms = json_decode((string) $role->permissions, true) ?: [];
            $perms['actions'] ??= [];
            if (array_key_exists('inventario_editar', $perms['actions'])) {
                continue;
            }
            $esAuxiliar = str_starts_with(strtolower(trim((string) $role->slug)), 'auxiliar')
                || str_starts_with(mb_strtolower(trim((string) $role->name)), 'auxiliar');
            $perms['actions']['inventario_editar'] = !$esAuxiliar;
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($perms)]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('roles')->get(['id', 'permissions']) as $role) {
            $perms = json_decode((string) $role->permissions, true) ?: [];
            if (!isset($perms['actions']) || !array_key_exists('inventario_editar', $perms['actions'])) {
                continue;
            }
            unset($perms['actions']['inventario_editar']);
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($perms)]);
        }
    }
};
