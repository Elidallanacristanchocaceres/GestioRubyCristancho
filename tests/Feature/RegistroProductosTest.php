<?php

namespace Tests\Feature;

use App\Models\CategoriaGasto;
use App\Models\CategoriaProducto;
use App\Models\ConsumoServicio;
use App\Models\Gasto;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\User;
use App\Models\VentaDetalle;
use App\Services\CierreSemanalService;
use App\Services\ConsumoService;
use App\Services\InventarioService;
use App\Services\RegistroDiarioService;
use App\Support\Money;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Costo por gramo, venta de productos, gastos por ámbito y bloqueo de una
 * semana cerrada. (Antes vivían en CierreDiarioTest; el cierre diario se
 * retiró y el bloqueo ahora lo da el cierre semanal.)
 */
class RegistroProductosTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Registro',
            'cedula' => '9999999999',
            'email' => 'registro-'.uniqid().'@test.local',
            'password' => 'secreto123',
            'role' => User::ROLE_ADMIN,
        ]);

        Sanctum::actingAs($this->admin);
    }

    private function producto(string $costo): Producto
    {
        $categoria = CategoriaProducto::create(['nombre' => 'Categoría '.uniqid(), 'grupo' => 'tintes']);

        return Producto::create([
            'categoria_producto_id' => $categoria->id,
            'nombre' => 'Producto '.uniqid(),
            'unidad_control' => Producto::UNIDAD_GRAMO,
            'presentacion' => 'Pote 400 g',
            'contenido_envase' => '400',
            'costo_envase' => '180000',
            'costo_unitario' => $costo,
            'precio_venta' => '30000',
            'stock' => '0',
            'stock_minimo' => '0',
            'activo' => true,
        ]);
    }

    private function conStock(Producto $producto, string $cantidad, string $costoPorUnidad): void
    {
        app(InventarioService::class)->registrarEntrada($producto, $cantidad, Money::mul($costoPorUnidad, $cantidad), [
            'tipo' => InventarioService::TIPO_ENTRADA,
            'costo_unitario' => $costoPorUnidad,
            'motivo' => 'Carga de prueba',
        ]);
    }

    private function ventaProducto(string $fecha, Producto $producto, string $cantidad, string $precio): void
    {
        $this->postJson('/api/productos-vendidos', [
            'fecha' => $fecha,
            'pagar' => false,
            'detalles' => [['producto_id' => $producto->id, 'cantidad' => $cantidad, 'precio_unitario' => $precio]],
        ])->assertCreated();
    }

    private function gasto(string $fecha, string $ambito, string $monto)
    {
        $categoria = CategoriaGasto::create(['nombre' => 'Categoría '.$ambito.' '.uniqid(), 'ambito' => $ambito, 'activo' => true]);

        return $this->postJson('/api/gastos', [
            'fecha' => $fecha,
            'monto' => $monto,
            'ambito' => $ambito,
            'categoria_gasto_id' => $categoria->id,
            'descripcion' => 'Gasto de prueba '.$ambito,
            'estado' => 'pagado',
        ]);
    }

    public function test_el_costo_por_gramo_se_calcula_y_se_puede_corregir(): void
    {
        $categoria = CategoriaProducto::create(['nombre' => 'Catálogo '.uniqid(), 'grupo' => 'tintes']);
        $producto = Producto::create([
            'categoria_producto_id' => $categoria->id,
            'nombre' => 'Tinte de prueba',
            'unidad_control' => Producto::UNIDAD_GRAMO,
            'presentacion' => 'Pote 400 g',
            'contenido_envase' => '400',
            'costo_envase' => '22000',
            'stock' => '0',
            'stock_minimo' => '0',
            'activo' => true,
        ]);

        $producto->recalcularCostoUnitario();
        $producto->save();

        // 22.000 / 400 = 55 por gramo.
        $this->assertSame('55.000000', RegistroDiarioService::costoPorGramo($producto->fresh()));

        $producto->update(['costo_unitario' => '75.500000']);
        $this->assertSame('75.500000', RegistroDiarioService::costoPorGramo($producto->fresh()));
    }

    public function test_la_venta_de_producto_guarda_presentacion_y_mueve_inventario_una_vez(): void
    {
        $producto = $this->producto('1000');
        $this->conStock($producto, '10', '1000');

        $this->ventaProducto('2031-05-05', $producto, '3', '30000');

        $this->assertSame('7.000', $producto->fresh()->stock);
        $this->assertSame(0, ConsumoServicio::where('producto_id', $producto->id)->count());
        $this->assertSame(1, InventarioMovimiento::where('producto_id', $producto->id)
            ->where('tipo', InventarioService::TIPO_VENTA)->count());

        $detalle = VentaDetalle::where('producto_id', $producto->id)->first();
        $this->assertSame('Pote 400 g', $detalle->presentacion);
        $this->assertSame('400.000', $detalle->contenido_envase);
        $this->assertSame('3000.00', (string) $detalle->costo_total);
    }

    public function test_valida_cantidades_y_montos_antes_de_guardar(): void
    {
        $producto = $this->producto('1000');
        $this->conStock($producto, '10', '1000');

        $this->postJson('/api/productos-vendidos', [
            'fecha' => '2031-05-06',
            'detalles' => [['producto_id' => $producto->id, 'cantidad' => '0', 'precio_unitario' => '30000']],
        ])->assertStatus(422)->assertJsonValidationErrors('detalles.0.cantidad');

        $this->gasto('2031-05-06', Gasto::AMBITO_SALON, '0')->assertStatus(422)->assertJsonValidationErrors('monto');

        $this->assertSame('10.000', $producto->fresh()->stock);
    }

    public function test_los_gastos_se_filtran_por_ambito(): void
    {
        $this->gasto('2031-05-07', Gasto::AMBITO_SALON, '20000')->assertCreated();
        $this->gasto('2031-05-07', Gasto::AMBITO_CASA, '15000')->assertCreated();

        $this->getJson('/api/gastos?ambito=casa&desde=2031-05-07&hasta=2031-05-07')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('total_periodo', '15000.00');
    }

    public function test_una_semana_cerrada_no_se_puede_modificar_hasta_reabrirla(): void
    {
        $producto = $this->producto('1000');
        $this->conStock($producto, '100', '1000');
        $consumo = app(ConsumoService::class)->registrar([
            'fecha' => '2031-05-13',
            'detalles' => [['producto_id' => $producto->id, 'cantidad' => '10']],
        ]);

        $cierre = app(CierreSemanalService::class)->cerrar(['semana' => '2031-05-12']);

        $this->gasto('2031-05-14', Gasto::AMBITO_SALON, '5000')
            ->assertStatus(422)->assertJsonValidationErrors('fecha');
        $this->deleteJson('/api/consumos/'.$consumo->id)
            ->assertStatus(422)->assertJsonValidationErrors('fecha');

        // Otra semana sí se puede tocar.
        $this->gasto('2031-05-19', Gasto::AMBITO_SALON, '5000')->assertCreated();

        app(CierreSemanalService::class)->eliminar($cierre);

        $this->deleteJson('/api/consumos/'.$consumo->id)->assertOk();
        $this->gasto('2031-05-14', Gasto::AMBITO_SALON, '5000')->assertCreated();
    }
}
