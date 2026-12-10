<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Las tablas base se crearon con columnas *_id indexadas pero sin clave
 * foránea, así que la base no impedía referencias rotas. Se añaden las
 * claves de las tablas que la aplicación usa hoy.
 *
 * - RESTRICT por defecto: la aplicación desactiva o borra de forma lógica
 *   (soft delete); la base solo frena un borrado definitivo que dejaría
 *   historial sin su servicio, producto, profesional, etc.
 * - CASCADE solo en hijos puros (franjas de agenda, líneas de factura).
 *
 * Es incremental y no toca datos: si una columna tiene referencias rotas,
 * esa clave se omite y se deja aviso en el log para revisarla a mano.
 */
return new class extends Migration
{
    /** tabla => [columna => [tabla_padre, regla]] */
    private const CLAVES = [
        'adelantos' => ['estilista_id' => ['estilistas', 'restrict'], 'metodo_pago_id' => ['metodo_pagos', 'restrict']],
        'agenda_estilistas' => ['estilista_id' => ['estilistas', 'cascade']],
        'citas' => [
            'cliente_id' => ['clientes', 'restrict'],
            'estilista_id' => ['estilistas', 'restrict'],
            'servicio_id' => ['servicios', 'restrict'],
            'venta_id' => ['ventas', 'restrict'],
        ],
        'compras' => ['proveedor_id' => ['proveedores', 'restrict'], 'gasto_id' => ['gastos', 'restrict']],
        'compra_detalles' => ['compra_id' => ['compras', 'cascade'], 'producto_id' => ['productos', 'restrict']],
        'consumos' => ['metodo_pago_id' => ['metodo_pagos', 'restrict']],
        'consumos_servicio' => ['cita_id' => ['citas', 'restrict'], 'venta_id' => ['ventas', 'restrict']],
        'gastos' => [
            'categoria_gasto_id' => ['categoria_gastos', 'restrict'],
            'metodo_pago_id' => ['metodo_pagos', 'restrict'],
            'proveedor_id' => ['proveedores', 'restrict'],
            'compra_id' => ['compras', 'restrict'],
        ],
        'inventario_lotes' => ['compra_id' => ['compras', 'restrict']],
        'inventario_movimientos' => ['producto_id' => ['productos', 'restrict'], 'lote_id' => ['inventario_lotes', 'restrict']],
        'productos' => ['categoria_producto_id' => ['categoria_productos', 'restrict'], 'proveedor_id' => ['proveedores', 'restrict']],
        'servicios' => ['categoria_servicio_id' => ['categoria_servicios', 'restrict']],
        'ventas' => ['cliente_id' => ['clientes', 'restrict'], 'cita_id' => ['citas', 'restrict'], 'estilista_id' => ['estilistas', 'restrict']],
        'venta_detalles' => ['servicio_id' => ['servicios', 'restrict'], 'producto_id' => ['productos', 'restrict']],
    ];

    public function up(): void
    {
        foreach (self::CLAVES as $tabla => $columnas) {
            foreach ($columnas as $columna => [$padre, $regla]) {
                if (! $this->aplica($tabla, $columna, $padre) || $this->existe($tabla, $columna)) {
                    continue;
                }

                $rotas = DB::table($tabla)
                    ->whereNotNull($columna)
                    ->whereNotIn($columna, DB::table($padre)->select('id'))
                    ->count();

                if ($rotas > 0) {
                    Log::warning("FK omitida {$tabla}.{$columna}: {$rotas} filas apuntan a {$padre} inexistentes.");

                    continue;
                }

                Schema::table($tabla, function (Blueprint $table) use ($columna, $padre, $regla) {
                    $fk = $table->foreign($columna)->references('id')->on($padre);
                    $regla === 'cascade' ? $fk->cascadeOnDelete() : $fk->restrictOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::CLAVES as $tabla => $columnas) {
            foreach (array_keys($columnas) as $columna) {
                if (Schema::hasTable($tabla) && $this->existe($tabla, $columna)) {
                    Schema::table($tabla, fn (Blueprint $table) => $table->dropForeign([$columna]));
                }
            }
        }
    }

    private function aplica(string $tabla, string $columna, string $padre): bool
    {
        return Schema::hasTable($tabla) && Schema::hasTable($padre) && Schema::hasColumn($tabla, $columna);
    }

    private function existe(string $tabla, string $columna): bool
    {
        return collect(Schema::getForeignKeys($tabla))
            ->contains(fn (array $fk) => $fk['columns'] === [$columna]);
    }
};
