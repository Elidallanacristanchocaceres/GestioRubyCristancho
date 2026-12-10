<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Crear, editar o eliminar profesionales (incluido el % que reciben de cada
 * servicio) solo exigía sesión iniciada. Se crea el permiso
 * `profesionales.operar`: el administrador siempre lo tiene y para los demás
 * roles queda apagado hasta que el administrador lo active en Usuarios →
 * Permisos por rol. No toca datos de negocio.
 */
return new class extends Migration
{
    private const CLAVE = 'profesionales.operar';

    public function up(): void
    {
        if (! Schema::hasTable('permisos')) {
            return;
        }

        DB::table('permisos')->insertOrIgnore([
            'clave' => self::CLAVE,
            'nombre' => 'Crear y editar profesionales y su porcentaje',
            'grupo' => 'Profesionales',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (! Schema::hasTable('permiso_roles')) {
            return;
        }

        $id = DB::table('permisos')->where('clave', self::CLAVE)->value('id');
        foreach (['empleado', 'invitado'] as $role) {
            DB::table('permiso_roles')->insertOrIgnore([
                'permiso_id' => $id,
                'role' => $role,
                'permitido' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permisos')) {
            return;
        }

        $id = DB::table('permisos')->where('clave', self::CLAVE)->value('id');
        if ($id && Schema::hasTable('permiso_roles')) {
            DB::table('permiso_roles')->where('permiso_id', $id)->delete();
        }
        DB::table('permisos')->where('clave', self::CLAVE)->delete();
    }
};
