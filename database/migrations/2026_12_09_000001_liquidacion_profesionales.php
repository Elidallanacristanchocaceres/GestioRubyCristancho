<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 de la simplificación (docs/propuesta-simplificacion.md).
 *
 * - Profesionales: porcentaje que recibe de cada servicio (50 % por defecto) y
 *   si sobre su liquidación se calcula el diezmo (la dueña).
 * - Venta de servicio (consumos): medio de pago y costo de producto digitado a mano.
 * - Adelantos ("prestado") a los profesionales, que se descuentan de su liquidación.
 * - Productos: uso para venta, consumo o ambos (se había eliminado en 2026-11-15).
 * - Categorías de gasto: tipo fijo o variable, y las categorías que pidió el cliente.
 *
 * Todo con guardas para poder correrla sobre la base real sin perder información.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estilistas', function (Blueprint $table) {
            if (! Schema::hasColumn('estilistas', 'porcentaje')) {
                $table->decimal('porcentaje', 5, 2)->default(50)->after('salario_base');
            }
            if (! Schema::hasColumn('estilistas', 'aplica_diezmo')) {
                $table->boolean('aplica_diezmo')->default(false)->after('porcentaje');
            }
        });

        Schema::table('consumos', function (Blueprint $table) {
            if (! Schema::hasColumn('consumos', 'metodo_pago_id')) {
                $table->unsignedBigInteger('metodo_pago_id')->nullable()->after('precio_cobrado')->index();
            }
            if (! Schema::hasColumn('consumos', 'costo_manual')) {
                $table->decimal('costo_manual', 14, 2)->nullable()->after('costo_total');
            }
        });

        if (! Schema::hasTable('adelantos')) {
            Schema::create('adelantos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('estilista_id')->index();
                $table->date('fecha')->index();
                $table->decimal('monto', 14, 2);
                $table->unsignedBigInteger('metodo_pago_id')->nullable();
                $table->string('notas', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasColumn('productos', 'tipo_uso')) {
            Schema::table('productos', function (Blueprint $table) {
                $table->string('tipo_uso', 20)->default('consumo')->after('unidad_control')->index();
            });

            // Lo que ya tiene precio de venta puede venderse y también usarse en servicios.
            DB::table('productos')->where('precio_venta', '>', 0)->update(['tipo_uso' => 'ambos']);
        }

        if (! Schema::hasColumn('categoria_gastos', 'tipo')) {
            Schema::table('categoria_gastos', function (Blueprint $table) {
                $table->string('tipo', 20)->default('variable')->after('ambito');
            });

            DB::table('categoria_gastos')
                ->whereIn('nombre', ['Arriendo', 'Servicios públicos', 'Nómina', 'Arriendo casa', 'Servicios casa'])
                ->update(['tipo' => 'fijo']);
        }

        $ahora = now();
        foreach ([
            ['nombre' => 'Publicidad', 'tipo' => 'variable'],
            ['nombre' => 'Mantenimiento del aire', 'tipo' => 'variable'],
            ['nombre' => 'Gastos del salón', 'tipo' => 'variable'],
            ['nombre' => 'Pelo', 'tipo' => 'variable'],
            ['nombre' => 'Diezmo', 'tipo' => 'variable'],
        ] as $categoria) {
            if (! DB::table('categoria_gastos')->where('nombre', $categoria['nombre'])->exists()) {
                DB::table('categoria_gastos')->insert($categoria + [
                    'ambito' => 'salon',
                    'activo' => true,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }
        }

        if (! DB::table('metodo_pagos')->where('nombre', 'Datáfono')->exists()) {
            DB::table('metodo_pagos')->insert([
                'nombre' => 'Datáfono',
                'es_efectivo' => false,
                'descripcion' => 'Pago con tarjeta en el datáfono',
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('adelantos');

        foreach ([
            'estilistas' => ['porcentaje', 'aplica_diezmo'],
            'consumos' => ['metodo_pago_id', 'costo_manual'],
            'categoria_gastos' => ['tipo'],
        ] as $tabla => $columnas) {
            $existentes = array_values(array_filter($columnas, fn ($c) => Schema::hasColumn($tabla, $c)));
            if ($existentes) {
                Schema::table($tabla, fn (Blueprint $table) => $table->dropColumn($existentes));
            }
        }
        // tipo_uso de productos se deja: la migración 2026_11_15_000004 ya sabe quitarla.
    }
};
