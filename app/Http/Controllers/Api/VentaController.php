<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Estilista;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\Servicio;
use App\Models\Venta;
use App\Services\VentaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VentaController extends Controller
{
    public function __construct(private readonly VentaService $ventas) {}

    public function opciones(): JsonResponse
    {
        return response()->json([
            'clientes' => Cliente::where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'estilistas' => Estilista::where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'servicios' => Servicio::where('activo', true)->with('productos.producto')->orderBy('nombre')->get()->map(fn ($s) => [
                'id' => $s->id, 'nombre' => $s->nombre, 'precio' => (string) $s->precio,
                'productos' => $s->productos->map(fn ($p) => [
                    'id' => $p->producto_id, 'nombre' => $p->producto?->nombre,
                    'cantidad' => (string) $p->cantidad_sugerida,
                    'unidad' => $p->producto?->unidadAbrev(), 'stock' => (string) $p->producto?->stock,
                ])->values(),
            ]),
            'productos' => Producto::where('activo', true)
                ->orderBy('nombre')->get()
                ->map(fn (Producto $p) => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'precio_venta' => $p->precio_venta !== null ? (string) $p->precio_venta : null,
                    'stock' => (string) $p->stock,
                    'unidad_control' => $p->unidad_control,
                    'presentacion' => $p->presentacionLabel(),
                    'contenido_envase' => $p->contenido_envase !== null ? (string) $p->contenido_envase : null,
                    'unidad_abrev' => $p->unidadAbrev(),
                ])->values(),
            'metodos' => MetodoPago::orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    public function show(Venta $venta): JsonResponse
    {
        $venta->load(['cliente', 'cita', 'estilista', 'detalles.servicio', 'detalles.producto', 'pagos.metodoPago', 'consumos.producto']);

        return response()->json([
            'data' => $this->detalle($venta),
            'metodos' => MetodoPago::orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    public function registrarPago(Request $request, Venta $venta): JsonResponse
    {
        $datos = $request->validate([
            'pagos' => ['required', 'array', 'min:1'],
            'pagos.*.metodo_pago_id' => ['required', 'exists:metodo_pagos,id'],
            'pagos.*.monto' => ['required', 'numeric', 'min:0.01'],
            'pagos.*.referencia' => ['nullable', 'string', 'max:120'],
        ]);

        $venta = $this->ventas->registrarPagos($venta, $datos['pagos']);
        $venta->load(['cliente', 'estilista', 'detalles', 'pagos.metodoPago', 'consumos.producto']);

        return response()->json(['data' => $this->detalle($venta)]);
    }

    public function anular(Request $request, Venta $venta): JsonResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:300']]);
        $venta = $this->ventas->anular($venta, $datos['motivo']);
        $venta->load(['cliente', 'estilista', 'detalles', 'pagos.metodoPago', 'consumos.producto']);

        return response()->json(['data' => $this->detalle($venta)]);
    }

    private function detalle(Venta $venta): array
    {
        return [
            'id' => $venta->id, 'numero' => $venta->numero,
            'fecha_hora' => $venta->fecha_hora?->toIso8601String(),
            'estado' => $venta->estado, 'tipo' => $venta->tipo,
            'subtotal' => (string) $venta->subtotal, 'descuento' => (string) $venta->descuento,
            'total' => (string) $venta->total, 'total_pagado' => (string) $venta->total_pagado,
            'saldo_pendiente' => (string) $venta->saldo_pendiente, 'notas' => $venta->notas,
            'cliente_nombre' => $venta->cliente?->nombre, 'estilista_nombre' => $venta->estilista?->nombre,
            'detalles' => $venta->detalles->map(fn ($d) => [
                'descripcion' => $d->descripcion, 'tipo' => $d->tipo,
                'cantidad' => (string) $d->cantidad, 'precio_unitario' => (string) $d->precio_unitario,
                'descuento' => (string) $d->descuento, 'subtotal' => (string) $d->subtotal,
            ])->values(),
            'pagos' => $venta->pagos->map(fn ($p) => [
                'metodo_nombre' => $p->metodoPago?->nombre,
                'fecha_hora' => $p->fecha_hora?->toIso8601String(), 'monto' => (string) $p->monto,
            ])->values(),
            'consumos' => $venta->consumos->map(fn ($c) => [
                'producto_nombre' => $c->producto?->nombre, 'cantidad' => (string) $c->cantidad,
                'costo_total' => (string) $c->costo_total, 'estado' => $c->estado,
            ])->values(),
        ];
    }
}
