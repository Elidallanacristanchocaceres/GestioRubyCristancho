<?php

namespace Tests\Feature;

use App\Models\Adelanto;
use App\Models\CategoriaGasto;
use App\Models\Consumo;
use App\Models\Estilista;
use App\Models\Gasto;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\CierreSemanalService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ingresos / egresos / utilidad: el pago de los profesionales es gasto fijo
 * del salón y la utilidad coincide con el neto del cierre semanal.
 */
class BalanceTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Balance',
            'cedula' => '3333333333',
            'email' => 'balance-'.uniqid().'@test.local',
            'password' => 'secreto123',
            'role' => User::ROLE_ADMIN,
        ]);
        Sanctum::actingAs($this->admin);

        // Fechas lejanas para no mezclar con otros datos de la base de pruebas.
        $ruby = $this->profesional('Ruby', true);
        $johana = $this->profesional('Johana');

        $this->servicio('2031-03-03', $ruby, '1000000', '200000');   // base 800.000 → 400.000 / 400.000
        $this->servicio('2031-03-12', $johana, '600000', '100000');  // base 500.000 → 250.000 / 250.000

        Adelanto::create(['estilista_id' => $johana->id, 'fecha' => '2031-03-11', 'monto' => '50000']);

        $fija = CategoriaGasto::create(['nombre' => 'Arriendo prueba '.uniqid(), 'ambito' => 'salon', 'tipo' => 'fijo', 'activo' => true]);
        $variable = CategoriaGasto::create(['nombre' => 'Publicidad prueba '.uniqid(), 'ambito' => 'salon', 'tipo' => 'variable', 'activo' => true]);

        $this->gasto($fija, '300000', '2031-03-04', Gasto::AMBITO_SALON);
        $this->gasto($variable, '80000', '2031-03-13', Gasto::AMBITO_SALON);
        $this->gasto($variable, '999000', '2031-03-13', Gasto::AMBITO_CASA);   // no entra
    }

    private function profesional(string $nombre, bool $diezmo = false): Estilista
    {
        return Estilista::create([
            'nombre' => $nombre.' '.uniqid(),
            'fecha_contratacion' => '2026-01-01',
            'porcentaje' => '50',
            'aplica_diezmo' => $diezmo,
            'activo' => true,
        ]);
    }

    private function servicio(string $fecha, Estilista $p, string $cobrado, string $costo): void
    {
        Consumo::create([
            'token' => (string) uniqid('bal-', true),
            'fecha' => $fecha,
            'estilista_id' => $p->id,
            'precio_cobrado' => $cobrado,
            'costo_total' => '0',
            'costo_manual' => $costo,
            'estado' => Consumo::ESTADO_ACTIVO,
            'created_by' => $this->admin->id,
        ]);
    }

    private function gasto(CategoriaGasto $c, string $monto, string $fecha, string $ambito): void
    {
        Gasto::create([
            'monto' => $monto, 'categoria_gasto_id' => $c->id, 'ambito' => $ambito, 'estado' => 'pagado',
            'descripcion' => 'Prueba', 'fecha' => $fecha, 'created_by' => $this->admin->id,
        ]);
    }

    public function test_balance_mensual_cuenta_el_pago_de_profesionales_como_gasto_fijo(): void
    {
        $b = app(BalanceService::class)->calcular('mes', '2031-03-15');

        $this->assertSame('2031-03-01', $b['desde']);
        $this->assertSame('2031-03-31', $b['hasta']);
        $this->assertSame('1600000.00', $b['ingresos']['total']);
        $this->assertSame('300000.00', $b['egresos']['costo_productos']['total']);

        // Fijos: pago profesionales 650.000 (incluye el adelanto) + arriendo 300.000.
        $this->assertSame('950000.00', $b['egresos']['fijos']['total']);
        $this->assertSame('650000.00', $b['egresos']['fijos']['items'][0]['monto']);
        $this->assertTrue($b['egresos']['fijos']['items'][0]['automatico']);
        $this->assertCount(2, $b['egresos']['fijos']['items'][0]['detalle']);

        $this->assertSame('80000.00', $b['egresos']['variables']['total']);   // casa excluida
        $this->assertSame('1330000.00', $b['egresos']['total']);
        $this->assertSame('270000.00', $b['utilidad']);

        // Misma cifra que el neto del cierre: parte salón 650.000 − gastos 380.000.
        $cierre = app(CierreSemanalService::class)->resumen('2031-03-01', '2031-03-31');
        $this->assertSame($cierre['neto'], $b['utilidad']);

        // Desglose por semanas, recortadas al mes, que suman la utilidad.
        $this->assertSame('2031-03-01', $b['desglose'][0]['desde']);
        $this->assertSame('2031-03-02', $b['desglose'][0]['hasta']);
        $suma = array_reduce($b['desglose'], fn ($s, $f) => bcadd($s, $f['utilidad'], 2), '0');
        $this->assertSame('270000.00', $suma);
    }

    public function test_balance_semanal_por_api(): void
    {
        $this->getJson('/api/reportes/balance?periodo=semana&fecha=2031-03-05')
            ->assertOk()
            ->assertJsonPath('desde', '2031-03-03')
            ->assertJsonPath('hasta', '2031-03-09')
            ->assertJsonPath('ingresos.total', '1000000.00')
            ->assertJsonPath('egresos.fijos.total', '700000.00')     // 400.000 Ruby + 300.000 arriendo
            ->assertJsonPath('utilidad', '100000.00')                 // 1.000.000 − 200.000 − 700.000
            ->assertJsonCount(7, 'desglose');

        $this->getJson('/api/reportes/balance?periodo=anio')->assertStatus(422);
    }
}
