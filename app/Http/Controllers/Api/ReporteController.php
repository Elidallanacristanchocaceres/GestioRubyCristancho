<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BalanceService;
use App\Services\ReporteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reportes que usa el salón: Ingresos y egresos (balance) e inventario
 * valorizado. El cierre semanal tiene su propio controlador.
 */
class ReporteController extends Controller
{
    public function __construct(private readonly ReporteService $reportes) {}

    /**
     * Ingresos, egresos y utilidad del salón por semana o por mes.
     * Query: periodo=semana|mes (semana por defecto), fecha=cualquier día del período.
     */
    public function balance(Request $request, BalanceService $balance): JsonResponse
    {
        $datos = $request->validate([
            'periodo' => ['nullable', Rule::in([BalanceService::PERIODO_SEMANA, BalanceService::PERIODO_MES])],
            'fecha' => ['nullable', 'date'],
        ]);

        return response()->json($balance->calcular($datos['periodo'] ?? BalanceService::PERIODO_SEMANA, $datos['fecha'] ?? null));
    }

    public function inventario(): JsonResponse
    {
        $inventario = $this->reportes->inventarioValorizado();

        $items = $inventario['items']->map(fn ($item) => [
            'producto_id' => $item['producto']->id,
            'producto_nombre' => $item['producto']->nombre,
            'categoria_nombre' => $item['producto']->categoria?->nombre,
            'stock' => (string) $item['stock'],
            'unidad_abrev' => $item['producto']->unidadAbrev(),
            'costo_unitario' => (string) $item['costo_unitario'],
            'valor' => (string) $item['valor'],
        ])->values();

        return response()->json([
            'items' => $items,
            'total' => (string) $inventario['total'],
        ]);
    }
}
