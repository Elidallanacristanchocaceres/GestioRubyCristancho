<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La caja diaria se retiró de la aplicación (2026-12-09): se quitan sus
 * permisos para que no aparezcan en la pantalla de permisos. Las tablas de
 * caja y sus datos históricos se conservan.
 */
return new class extends Migration
{
    private const CLAVES = ['caja.ver', 'caja.operar'];

    public function up(): void
    {
        if (! Schema::hasTable('permisos')) {
            return;
        }

        $ids = DB::table('permisos')->whereIn('clave', self::CLAVES)->pluck('id');
        if (Schema::hasTable('permiso_roles')) {
            DB::table('permiso_roles')->whereIn('permiso_id', $ids)->delete();
        }
        DB::table('permisos')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permisos')) {
            return;
        }

        DB::table('permisos')->insertOrIgnore([
            ['clave' => 'caja.ver', 'nombre' => 'Ver caja', 'grupo' => 'Caja', 'created_at' => now(), 'updated_at' => now()],
            ['clave' => 'caja.operar', 'nombre' => 'Abrir, mover y cerrar caja', 'grupo' => 'Caja', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }
};
