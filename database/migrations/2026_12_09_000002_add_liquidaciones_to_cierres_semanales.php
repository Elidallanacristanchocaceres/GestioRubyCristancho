<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El cierre semanal guarda también la liquidación de cada profesional
 * (su parte, adelantos, diezmo y lo que se le paga) y los totales del salón.
 * Los cierres anteriores quedan con estas columnas en null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cierres_semanales', function (Blueprint $table) {
            if (! Schema::hasColumn('cierres_semanales', 'liquidaciones')) {
                $table->json('liquidaciones')->nullable()->after('detalle');
            }
            if (! Schema::hasColumn('cierres_semanales', 'totales_salon')) {
                $table->json('totales_salon')->nullable()->after('liquidaciones');
            }
        });
    }

    public function down(): void
    {
        $columnas = array_values(array_filter(
            ['liquidaciones', 'totales_salon'],
            fn ($c) => Schema::hasColumn('cierres_semanales', $c)
        ));

        if ($columnas) {
            Schema::table('cierres_semanales', fn (Blueprint $table) => $table->dropColumn($columnas));
        }
    }
};
