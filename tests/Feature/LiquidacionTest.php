<?php

namespace Tests\Feature;

use App\Models\CategoriaGasto;
use App\Models\CategoriaProducto;
use App\Models\Consumo;
use App\Models\Estilista;
use App\Models\Gasto;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fase 2: venta de servicio con costo manual, adelantos, % del profesional,
 * uso de producto (venta/consumo) y gastos fijos/variables.
 */
class LiquidacionTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Liquidación',
            'cedula' => '2222222222',
            'email' => 'liquidacion-'.uniqid().'@test.local',
            'password' => 'secreto123',
            'role' => User::ROLE_ADMIN,
        ]);

        Sanctum::actingAs($this->admin);
    }

    private function profesional(string $porcentaje = '50'): Estilista
    {
        return Estilista::create([
            'nombre' => 'Profesional '.uniqid(),
            'fecha_contratacion' => '2026-01-01',
            'porcentaje' => $porcentaje,
            'activo' => true,
        ]);
    }

    public function test_guarda_venta_de_servicio_sin_productos_con_costo_manual(): void
    {
        $p = $this->profesional();
        $metodo = MetodoPago::firstOrCreate(['nombre' => 'Datáfono'], ['es_efectivo' => false, 'activo' => true]);

        $r = $this->postJson('/api/consumos/guardar-venta', [
            'fecha' => '2026-11-09',
            'descripcion' => 'Color',
            'precio_cobrado' => 950000,
            'estilista_id' => $p->id,
            'metodo_pago_id' => $metodo->id,
            'costo_manual' => 150000,
        ])->assertOk();

        $r->assertJsonPath('data.costo_efectivo', '150000.00')
            ->assertJsonPath('data.utilidad_profesional', '400000.00')
            ->assertJsonPath('data.utilidad_salon', '400000.00')
            ->assertJsonPath('data.metodo_nombre', 'Datáfono');

        // Repetir con el mismo token actualiza, no duplica.
        $token = $r->json('token');
        $this->postJson('/api/consumos/guardar-venta', [
            'token' => $token,
            'fecha' => '2026-11-09',
            'descripcion' => 'Color + corte',
            'precio_cobrado' => 1000000,
            'estilista_id' => $p->id,
            'costo_manual' => 150000,
        ])->assertOk()->assertJsonPath('data.utilidad_profesional', '425000.00');

        $this->assertSame(1, Consumo::where('token', $token)->count());
    }

    public function test_registra_y_lista_adelantos(): void
    {
        $p = $this->profesional();

        $id = $this->postJson('/api/adelantos', [
            'estilista_id' => $p->id,
            'fecha' => '2026-11-10',
            'monto' => 50000,
            'notas' => 'Prestado',
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/adelantos?desde=2026-11-09&hasta=2026-11-15&estilista_id='.$p->id)
            ->assertOk()
            ->assertJsonPath('total', '50000.00')
            ->assertJsonCount(1, 'data');

        $this->deleteJson('/api/adelantos/'.$id)->assertOk();

        $this->getJson('/api/adelantos?desde=2026-11-09&hasta=2026-11-15&estilista_id='.$p->id)
            ->assertJsonPath('total', '0.00');
    }

    public function test_profesional_guarda_porcentaje_y_diezmo(): void
    {
        $this->postJson('/api/estilistas', [
            'nombre' => 'Ruby '.uniqid(),
            'fecha_contratacion' => '2026-01-01',
            'porcentaje' => 50,
            'aplica_diezmo' => true,
        ])->assertCreated()
            ->assertJsonPath('data.porcentaje', '50.00')
            ->assertJsonPath('data.aplica_diezmo', true);

        // Sin porcentaje queda el 50 % por defecto.
        $this->postJson('/api/estilistas', [
            'nombre' => 'Johana '.uniqid(),
            'fecha_contratacion' => '2026-01-01',
        ])->assertCreated()->assertJsonPath('data.porcentaje', '50.00');
    }

    public function test_filtra_productos_por_uso(): void
    {
        $categoria = CategoriaProducto::firstOrCreate(['nombre' => 'Pruebas uso']);
        $marca = uniqid('uso-');
        foreach ([Producto::USO_VENTA, Producto::USO_CONSUMO, Producto::USO_AMBOS] as $uso) {
            Producto::create([
                'categoria_producto_id' => $categoria->id,
                'nombre' => "Producto {$uso}",
                'marca' => $marca,
                'unidad_control' => Producto::UNIDAD_UNIDAD,
                'tipo_uso' => $uso,
                'stock' => '0',
                'stock_minimo' => '0',
                'activo' => true,
            ]);
        }

        $venta = collect($this->getJson("/api/productos?q={$marca}&uso=venta")->assertOk()->json('data'))->pluck('tipo_uso')->sort()->values()->all();
        $consumo = collect($this->getJson("/api/productos?q={$marca}&uso=consumo")->assertOk()->json('data'))->pluck('tipo_uso')->sort()->values()->all();

        $this->assertSame(['ambos', 'venta'], $venta);
        $this->assertSame(['ambos', 'consumo'], $consumo);
    }

    public function test_gastos_separa_fijos_y_variables_del_periodo(): void
    {
        $fija = CategoriaGasto::create(['nombre' => 'Fija '.uniqid(), 'ambito' => 'salon', 'tipo' => CategoriaGasto::TIPO_FIJO, 'activo' => true]);
        $variable = CategoriaGasto::create(['nombre' => 'Variable '.uniqid(), 'ambito' => 'salon', 'tipo' => CategoriaGasto::TIPO_VARIABLE, 'activo' => true]);

        foreach ([[$fija, '800000'], [$variable, '120000']] as [$cat, $monto]) {
            Gasto::create([
                'monto' => $monto, 'categoria_gasto_id' => $cat->id, 'ambito' => 'salon', 'estado' => 'pagado',
                'descripcion' => 'Prueba', 'fecha' => '2031-01-06', 'created_by' => $this->admin->id,
            ]);
        }

        $this->getJson('/api/gastos?desde=2031-01-05&hasta=2031-01-11')
            ->assertOk()
            ->assertJsonPath('total_periodo', '920000.00')
            ->assertJsonPath('total_fijos', '800000.00')
            ->assertJsonPath('total_variables', '120000.00');
    }
}
