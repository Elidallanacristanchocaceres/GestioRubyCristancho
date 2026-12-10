<?php

namespace App\Services;

use App\Models\CategoriaGasto;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Ingresos, egresos y utilidad del salón por semana o por mes.
 *
 * Ingresos = servicios cobrados + ventas de productos.
 * Egresos  = costo de productos (usados en servicios y vendidos)
 *          + gastos fijos (incluye el pago semanal a los profesionales)
 *          + gastos variables.
 * Utilidad = ingresos − egresos.
 *
 * El pago a los profesionales es su parte de cada servicio (ver
 * CierreSemanalService); no se registra como gasto a mano para no contarlo
 * dos veces. Por eso la utilidad coincide con el neto del cierre semanal.
 * Solo entran gastos pagados del salón; los de la casa no.
 */
class BalanceService
{
    public const PERIODO_SEMANA = 'semana';

    public const PERIODO_MES = 'mes';

    public function __construct(private readonly CierreSemanalService $cierres) {}

    /**
     * @return array<string, mixed>
     */
    public function calcular(string $periodo, ?string $fecha = null): array
    {
        $rango = $this->rango($periodo, $fecha);
        $r = $this->cierres->resumen($rango['desde'], $rango['hasta']);

        $ingresos = Money::add($r['ingresos_servicios'], $r['ingresos_productos']);

        $pagoProfesionales = [
            'nombre' => 'Pago profesionales (semanal)',
            'monto' => $r['parte_profesionales'],
            'automatico' => true,
            'detalle' => collect($r['liquidaciones'])
                ->filter(fn (array $l) => $l['estilista_id'] !== null && Money::mayorQue($l['parte_profesional'], '0'))
                ->map(fn (array $l) => ['nombre' => $l['nombre'], 'monto' => $l['parte_profesional']])
                ->values()->all(),
        ];

        [$fijos, $variables] = $this->gastosPorCategoria($rango['desde'], $rango['hasta']);
        array_unshift($fijos, $pagoProfesionales);

        $costoProductos = Money::add($r['costo_productos_consumidos'], $r['costo_productos_vendidos']);
        $totalFijos = $this->sumar($fijos);
        $totalVariables = $this->sumar($variables);
        $egresos = Money::add(Money::add($costoProductos, $totalFijos), $totalVariables);
        $utilidad = Money::sub($ingresos, $egresos);

        return $rango + [
            'ingresos' => [
                'servicios' => $r['ingresos_servicios'],
                'productos' => $r['ingresos_productos'],
                'total' => $ingresos,
            ],
            'egresos' => [
                'costo_productos' => [
                    'usados_en_servicios' => $r['costo_productos_consumidos'],
                    'vendidos' => $r['costo_productos_vendidos'],
                    'total' => $costoProductos,
                ],
                'fijos' => ['total' => $totalFijos, 'items' => $fijos],
                'variables' => ['total' => $totalVariables, 'items' => $variables],
                'total' => $egresos,
            ],
            'utilidad' => $utilidad,
            'margen' => Money::mayorQue($ingresos, '0') ? Money::div(Money::mul($utilidad, '100'), $ingresos, Money::ESCALA_DINERO) : Money::cero(),
            'diezmo' => $r['diezmo'],
            'porcentaje_diezmo' => $r['porcentaje_diezmo'],
            'desglose' => $this->desglose($periodo, $r['dias']),
        ];
    }

    /**
     * @return array{periodo:string, desde:string, hasta:string, label:string, anterior:string, siguiente:string, es_actual:bool}
     */
    public function rango(string $periodo, ?string $fecha = null): array
    {
        $base = $fecha ? Carbon::parse($fecha) : Carbon::today();

        if ($periodo === self::PERIODO_MES) {
            $inicio = $base->copy()->startOfMonth();
            $fin = $base->copy()->endOfMonth()->startOfDay();

            return [
                'periodo' => self::PERIODO_MES,
                'desde' => $inicio->toDateString(),
                'hasta' => $fin->toDateString(),
                'label' => ucfirst($inicio->translatedFormat('F Y')),
                'anterior' => $inicio->copy()->subMonth()->toDateString(),
                'siguiente' => $inicio->copy()->addMonth()->toDateString(),
                'es_actual' => $inicio->isSameMonth(Carbon::today()),
            ];
        }

        $s = $this->cierres->semana($base->toDateString());

        return [
            'periodo' => self::PERIODO_SEMANA,
            'desde' => $s['inicio'],
            'hasta' => $s['fin'],
            'label' => $s['label'],
            'anterior' => $s['anterior'],
            'siguiente' => $s['siguiente'],
            'es_actual' => $s['es_actual'],
        ];
    }

    /**
     * Gastos pagados del salón agrupados por categoría, separados en fijos y
     * variables. Los gastos sin categoría cuentan como variables.
     *
     * @return array{0: list<array{nombre:string, monto:string}>, 1: list<array{nombre:string, monto:string}>}
     */
    private function gastosPorCategoria(string $desde, string $hasta): array
    {
        $filas = $this->cierres->gastosSalon()
            ->whereBetween('fecha', [$desde, $hasta])
            ->selectRaw('categoria_gasto_id, SUM(monto) AS total')
            ->groupBy('categoria_gasto_id')
            ->get();

        $categorias = CategoriaGasto::whereIn('id', $filas->pluck('categoria_gasto_id')->filter())->get()->keyBy('id');

        $fijos = [];
        $variables = [];
        foreach ($filas as $f) {
            $cat = $categorias->get($f->categoria_gasto_id);
            $item = ['nombre' => $cat?->nombre ?? 'Sin categoría', 'monto' => Money::normal($f->total)];
            if (($cat?->tipo ?? CategoriaGasto::TIPO_VARIABLE) === CategoriaGasto::TIPO_FIJO) {
                $fijos[] = $item;
            } else {
                $variables[] = $item;
            }
        }

        $orden = fn (array $a, array $b) => Money::mayorQue($a['monto'], $b['monto']) ? -1 : (Money::menorQue($a['monto'], $b['monto']) ? 1 : 0);
        usort($fijos, $orden);
        usort($variables, $orden);

        return [$fijos, $variables];
    }

    /**
     * Semana: una fila por día. Mes: una fila por semana (recortada al mes).
     *
     * @param  list<array<string, string>>  $dias
     * @return list<array{label:string, desde:string, hasta:string, ingresos:string, egresos:string, utilidad:string}>
     */
    private function desglose(string $periodo, array $dias): array
    {
        $grupos = [];
        foreach ($dias as $d) {
            $clave = $periodo === self::PERIODO_MES
                ? Carbon::parse($d['fecha'])->startOfWeek()->toDateString()
                : $d['fecha'];
            $ingresos = Money::add($d['ingresos_servicios'], $d['ingresos_productos']);

            if (! isset($grupos[$clave])) {
                $grupos[$clave] = ['desde' => $d['fecha'], 'hasta' => $d['fecha'], 'label' => $d['label'], 'ingresos' => Money::cero(), 'utilidad' => Money::cero()];
            }
            $grupos[$clave]['hasta'] = $d['fecha'];
            $grupos[$clave]['ingresos'] = Money::add($grupos[$clave]['ingresos'], $ingresos);
            $grupos[$clave]['utilidad'] = Money::add($grupos[$clave]['utilidad'], $d['neto']);
        }

        return array_values(array_map(function (array $g) use ($periodo) {
            if ($periodo === self::PERIODO_MES) {
                $g['label'] = Carbon::parse($g['desde'])->translatedFormat('d M').' – '.Carbon::parse($g['hasta'])->translatedFormat('d M');
            }
            $g['egresos'] = Money::sub($g['ingresos'], $g['utilidad']);

            return $g;
        }, $grupos));
    }

    /**
     * @param  list<array{monto:string}>  $items
     */
    private function sumar(array $items): string
    {
        return array_reduce($items, fn (string $s, array $i) => Money::add($s, $i['monto']), Money::cero());
    }
}
