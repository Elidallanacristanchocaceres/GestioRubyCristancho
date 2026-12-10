<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Adelanto;
use App\Services\AuditoriaService;
use App\Services\CierreSemanalService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Adelantos ("prestado") a los profesionales. No son gasto del salón: se
 * descuentan de lo que se le paga al profesional en el cierre semanal.
 */
class AdelantoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'desde' => ['required', 'date'],
            'hasta' => ['required', 'date'],
            'estilista_id' => ['nullable', 'integer'],
        ]);

        $adelantos = Adelanto::with(['estilista', 'metodoPago'])
            ->whereBetween('fecha', [$datos['desde'], $datos['hasta']])
            ->when($datos['estilista_id'] ?? null, fn ($q, $id) => $q->where('estilista_id', $id))
            ->orderByDesc('fecha')->orderByDesc('id')
            ->get();

        $total = $adelantos->reduce(fn (string $s, Adelanto $a) => Money::add($s, (string) $a->monto), Money::cero());

        return response()->json([
            'data' => $adelantos->map(fn (Adelanto $a) => $this->serializar($a))->values(),
            'total' => $total,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'estilista_id' => ['required', 'exists:estilistas,id'],
            'fecha' => ['required', 'date'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'metodo_pago_id' => ['nullable', 'exists:metodo_pagos,id'],
            'notas' => ['nullable', 'string', 'max:255'],
        ], [], ['estilista_id' => 'profesional', 'monto' => 'valor']);

        app(CierreSemanalService::class)->assertSemanaAbierta($datos['fecha']);

        $adelanto = Adelanto::create([
            'estilista_id' => $datos['estilista_id'],
            'fecha' => $datos['fecha'],
            'monto' => Money::normal($datos['monto']),
            'metodo_pago_id' => $datos['metodo_pago_id'] ?? null,
            'notas' => $datos['notas'] ?? null,
            'created_by' => Auth::id(),
        ]);

        AuditoriaService::registrar('crear', 'adelantos', Adelanto::class, $adelanto->id, [], [
            'estilista_id' => $adelanto->estilista_id,
            'monto' => (string) $adelanto->monto,
        ]);

        return response()->json(['data' => $this->serializar($adelanto->load(['estilista', 'metodoPago']))], 201);
    }

    public function destroy(Adelanto $adelanto): JsonResponse
    {
        app(CierreSemanalService::class)->assertSemanaAbierta($adelanto->fecha->toDateString());

        AuditoriaService::registrar('eliminar', 'adelantos', Adelanto::class, $adelanto->id, [
            'estilista_id' => $adelanto->estilista_id,
            'monto' => (string) $adelanto->monto,
        ], []);

        $adelanto->delete();

        return response()->json(['message' => 'Adelanto eliminado.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializar(Adelanto $a): array
    {
        return [
            'id' => $a->id,
            'estilista_id' => $a->estilista_id,
            'estilista_nombre' => $a->estilista?->nombre,
            'fecha' => $a->fecha?->toDateString(),
            'monto' => (string) $a->monto,
            'metodo_nombre' => $a->metodoPago?->nombre,
            'notas' => $a->notas,
        ];
    }
}
