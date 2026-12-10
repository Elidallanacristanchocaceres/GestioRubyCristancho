<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deja las categorías de gasto del salón como las pidió la clienta:
 *   Fijos: Servicios (luz, agua), Arriendo (vivienda), Nómina.
 *   Variables: Publicidad, Gastos del salón, Pelo (extensiones),
 *   Mantenimiento del aire, Otros.
 * El pago semanal de Ruby y Johana es gasto fijo, pero lo calcula el cierre.
 * Las categorías que sobran se desactivan (no se borran) para no perder
 * gastos que las usen. Las categorías de la casa no se tocan.
 */
return new class extends Migration
{
    private const RENOMBRAR = [
        'Servicios públicos' => 'Servicios (luz, agua)',
        'Arriendo' => 'Arriendo (vivienda)',
        'Pelo' => 'Pelo (extensiones)',
    ];

    private const DESACTIVAR = ['Comisiones', 'Productos', 'Mantenimiento', 'Transporte', 'Alimentación', 'Diezmo'];

    private const CATEGORIAS = [
        'Servicios (luz, agua)' => 'fijo',
        'Arriendo (vivienda)' => 'fijo',
        'Nómina' => 'fijo',
        'Publicidad' => 'variable',
        'Gastos del salón' => 'variable',
        'Pelo (extensiones)' => 'variable',
        'Mantenimiento del aire' => 'variable',
        'Otros' => 'variable',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('categoria_gastos') || ! Schema::hasColumn('categoria_gastos', 'tipo')) {
            return;
        }

        foreach (self::RENOMBRAR as $viejo => $nuevo) {
            if (! DB::table('categoria_gastos')->where('nombre', $nuevo)->exists()) {
                DB::table('categoria_gastos')->where('nombre', $viejo)->update(['nombre' => $nuevo, 'updated_at' => now()]);
            }
        }

        foreach (self::CATEGORIAS as $nombre => $tipo) {
            $existe = DB::table('categoria_gastos')->where('nombre', $nombre)->exists();
            $valores = ['ambito' => 'salon', 'tipo' => $tipo, 'activo' => true, 'updated_at' => now()];
            $existe
                ? DB::table('categoria_gastos')->where('nombre', $nombre)->update($valores)
                : DB::table('categoria_gastos')->insert($valores + ['nombre' => $nombre, 'created_at' => now()]);
        }

        DB::table('categoria_gastos')
            ->whereIn('nombre', self::DESACTIVAR)
            ->where('ambito', 'salon')
            ->update(['activo' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('categoria_gastos')) {
            return;
        }

        DB::table('categoria_gastos')->whereIn('nombre', self::DESACTIVAR)->update(['activo' => true]);
        foreach (self::RENOMBRAR as $viejo => $nuevo) {
            if (! DB::table('categoria_gastos')->where('nombre', $viejo)->exists()) {
                DB::table('categoria_gastos')->where('nombre', $nuevo)->update(['nombre' => $viejo]);
            }
        }
    }
};
