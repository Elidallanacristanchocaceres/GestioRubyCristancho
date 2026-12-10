<?php

namespace App\Services;

use App\Models\Adelanto;
use App\Models\CierreSemanal;
use App\Models\Configuracion;
use App\Models\Consumo;
use App\Models\Estilista;
use App\Models\Gasto;
use App\Models\VentaDetalle;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cierre semanal del negocio.
 *
 * Regla del salón (la del cuaderno, ver resumen()):
 *   Base de cada servicio = cobrado − costo de producto.
 *   Profesional = su % de la base (50 % por defecto); salón = el resto.
 *   Neto del salón = parte del salón + utilidad de productos − gastos del salón.
 *   Pago al profesional = su parte − adelantos.
 *   Diezmo = 10 % de la parte de quien "aplica diezmo" (la dueña), informativo.
 *
 * Campos guardados: base_diezmo es la parte de quien aplica diezmo y neto es
 * el resultado del salón. Los cierres anteriores a 2026-12-09 usaban otra
 * fórmula (diezmo sobre la utilidad total) y no tienen liquidaciones.
 *
 * La semana va de lunes a domingo. El porcentaje del diezmo se puede cambiar
 * con la configuración "diezmo_porcentaje"; si no existe, se usa 10 %.
 */
class CierreSemanalService
{
    public const PORCENTAJE_DIEZMO_DEFECTO = '10';

    /**
     * Una semana cerrada no se puede modificar (ventas, gastos, adelantos)
     * hasta reabrirla, para que la foto del cierre no quede desactualizada.
     */
    public function assertSemanaAbierta(string $fecha, string $campo = 'fecha'): void
    {
        $dia = Carbon::parse($fecha)->toDateString();
        $cerrada = CierreSemanal::where('estado', CierreSemanal::ESTADO_CERRADO)
            ->whereDate('fecha_inicio', '<=', $dia)
            ->whereDate('fecha_fin', '>=', $dia)
            ->exists();

        if ($cerrada) {
            throw ValidationException::withMessages([
                $campo => "La semana del {$dia} ya está cerrada. Reábrela en Cierre semanal antes de modificarla.",
            ]);
        }
    }

    /**
     * Semana (lunes a domingo) que contiene la fecha indicada.
     *
     * @return array{inicio:string, fin:string, label:string, es_actual:bool, anterior:string, siguiente:string}
     */
    public function semana(?string $fecha = null): array
    {
        $base = $fecha ? Carbon::parse($fecha) : Carbon::today();
        $inicio = $base->copy()->startOfWeek();
        $fin = $inicio->copy()->addDays(6);
        $actual = Carbon::today()->startOfWeek();

        return [
            'inicio' => $inicio->toDateString(),
            'fin' => $fin->toDateString(),
            'label' => $inicio->translatedFormat('d M').' – '.$fin->translatedFormat('d M Y'),
            'es_actual' => $inicio->toDateString() === $actual->toDateString(),
            'anterior' => $inicio->copy()->subWeek()->toDateString(),
            'siguiente' => $inicio->copy()->addWeek()->toDateString(),
        ];
    }

    private function hayConsumosEntre(string $desde, string $hasta): bool
    {
        return Consumo::where('estado', Consumo::ESTADO_ACTIVO)
            ->whereBetween('fecha', [$desde, $hasta])
            ->exists();
    }

    private function ventasServiciosEntre(string $desde, string $hasta): string
    {
        return Money::normal(VentaDetalle::where('tipo', 'servicio')
            ->whereHas('venta', fn ($q) => $q
                ->whereBetween('fecha', [$desde, $hasta])
                ->whereNotIn('estado', ['anulada']))
            ->sum('subtotal'));
    }

    /**
     * Totales, detalle diario y liquidación por profesional del período.
     * No guarda nada.
     *
     * Regla del cuaderno del salón:
     *   Por cada servicio: base = cobrado − costo de producto.
     *   El profesional recibe su porcentaje de la base (50 % por defecto) y el
     *   salón el resto. Los servicios sin profesional quedan 100 % para el salón.
     *   Salón = su parte de los servicios + utilidad de productos vendidos − gastos del salón.
     *   A cada profesional se le paga su parte menos sus adelantos.
     *   Diezmo = 10 % de la parte de quien tenga "aplica diezmo" (la dueña).
     *   Es informativo: no se resta del salón ni del pago.
     *
     * @return array<string, mixed>
     */
    public function resumen(string $desde, string $hasta): array
    {
        $inicio = Carbon::parse($desde)->startOfDay();
        $fin = Carbon::parse($hasta)->startOfDay();

        if ($inicio->gt($fin)) {
            [$inicio, $fin] = [$fin, $inicio];
        }

        $desdeFecha = $inicio->toDateString();
        $hastaFecha = $fin->toDateString();

        // Fuente de los servicios: si hay registros diarios, mandan ellos;
        // si no hay ninguno, se usan las ventas de servicios. Nunca se suman
        // las dos fuentes para no duplicar la misma atención.
        $hayConsumos = $this->hayConsumosEntre($desdeFecha, $hastaFecha);
        $serviciosVentas = $this->ventasServiciosEntre($desdeFecha, $hastaFecha);
        $usarVentas = ! $hayConsumos && Money::mayorQue($serviciosVentas, '0');

        $porcentajeDiezmo = $this->porcentajeDiezmo();
        $profesionales = Estilista::withTrashed()->get()->keyBy('id');

        // Filas (fecha, profesional) con cobrado, costo y cantidad de servicios.
        $filas = $usarVentas
            ? $this->filasDesdeVentas($desdeFecha, $hastaFecha)
            : $this->filasDesdeConsumos($desdeFecha, $hastaFecha);

        $dias = [];
        for ($dia = $inicio->copy(); $dia->lte($fin); $dia->addDay()) {
            $dias[$dia->toDateString()] = [
                'fecha' => $dia->toDateString(),
                'label' => $dia->translatedFormat('D d/m'),
                'ingresos_servicios' => Money::cero(),
                'costo_productos_consumidos' => Money::cero(),
                'parte_profesionales' => Money::cero(),
                'parte_salon' => Money::cero(),
                'ingresos_productos' => Money::cero(),
                'costo_productos_vendidos' => Money::cero(),
                'gastos' => Money::cero(),
                'neto' => Money::cero(),
            ];
        }

        $liquidaciones = [];

        foreach ($filas as $fila) {
            $fecha = $fila['fecha'];
            if (! isset($dias[$fecha])) {
                continue;
            }

            $profesional = $fila['estilista_id'] ? $profesionales->get($fila['estilista_id']) : null;
            $porcentaje = $profesional
                ? Money::normal($profesional->porcentaje ?? Estilista::PORCENTAJE_DEFECTO)
                : Money::cero();

            $base = Money::sub($fila['cobrado'], $fila['costo']);
            $parteProfesional = Money::div(Money::mul($base, $porcentaje), '100', Money::ESCALA_DINERO);
            $parteSalon = Money::sub($base, $parteProfesional);

            $d = &$dias[$fecha];
            $d['ingresos_servicios'] = Money::add($d['ingresos_servicios'], $fila['cobrado']);
            $d['costo_productos_consumidos'] = Money::add($d['costo_productos_consumidos'], $fila['costo']);
            $d['parte_profesionales'] = Money::add($d['parte_profesionales'], $parteProfesional);
            $d['parte_salon'] = Money::add($d['parte_salon'], $parteSalon);
            unset($d);

            $clave = $profesional ? (string) $profesional->id : 'sin';
            $liquidaciones[$clave] ??= [
                'estilista_id' => $profesional?->id,
                'nombre' => $profesional?->nombre ?? 'Sin profesional',
                'porcentaje' => $porcentaje,
                'aplica_diezmo' => (bool) ($profesional?->aplica_diezmo ?? false),
                'servicios' => 0,
                'cobrado' => Money::cero(),
                'costo_producto' => Money::cero(),
                'base' => Money::cero(),
                'parte_profesional' => Money::cero(),
                'parte_salon' => Money::cero(),
            ];

            $l = &$liquidaciones[$clave];
            $l['servicios'] += $fila['servicios'];
            $l['cobrado'] = Money::add($l['cobrado'], $fila['cobrado']);
            $l['costo_producto'] = Money::add($l['costo_producto'], $fila['costo']);
            $l['base'] = Money::add($l['base'], $base);
            $l['parte_profesional'] = Money::add($l['parte_profesional'], $parteProfesional);
            $l['parte_salon'] = Money::add($l['parte_salon'], $parteSalon);
            unset($l);
        }

        // Adelantos de la semana: también aparece quien tuvo adelanto sin servicios.
        $adelantos = Adelanto::whereBetween('fecha', [$desdeFecha, $hastaFecha])
            ->selectRaw('estilista_id, SUM(monto) AS total')
            ->groupBy('estilista_id')
            ->pluck('total', 'estilista_id');

        foreach ($adelantos as $estilistaId => $total) {
            $clave = (string) $estilistaId;
            if (! isset($liquidaciones[$clave])) {
                $profesional = $profesionales->get($estilistaId);
                $liquidaciones[$clave] = [
                    'estilista_id' => (int) $estilistaId,
                    'nombre' => $profesional?->nombre ?? 'Profesional #'.$estilistaId,
                    'porcentaje' => Money::normal($profesional?->porcentaje ?? Estilista::PORCENTAJE_DEFECTO),
                    'aplica_diezmo' => (bool) ($profesional?->aplica_diezmo ?? false),
                    'servicios' => 0,
                    'cobrado' => Money::cero(),
                    'costo_producto' => Money::cero(),
                    'base' => Money::cero(),
                    'parte_profesional' => Money::cero(),
                    'parte_salon' => Money::cero(),
                ];
            }
        }

        $baseDiezmo = Money::cero();
        foreach ($liquidaciones as $clave => &$l) {
            $l['adelantos'] = Money::normal($adelantos[$l['estilista_id']] ?? '0');
            $l['a_pagar'] = Money::sub($l['parte_profesional'], $l['adelantos']);
            $l['diezmo'] = $l['aplica_diezmo'] && Money::mayorQue($l['parte_profesional'], '0')
                ? Money::div(Money::mul($l['parte_profesional'], $porcentajeDiezmo), '100', Money::ESCALA_DINERO)
                : Money::cero();
            if ($l['aplica_diezmo']) {
                $baseDiezmo = Money::add($baseDiezmo, $l['parte_profesional']);
            }
        }
        unset($l);

        // Primero los profesionales por nombre; "Sin profesional" al final.
        uasort($liquidaciones, fn ($a, $b) => [$a['estilista_id'] === null, $a['nombre']] <=> [$b['estilista_id'] === null, $b['nombre']]);

        foreach (array_keys($dias) as $fecha) {
            $ventasDia = VentaDetalle::where('tipo', 'producto')
                ->whereHas('venta', fn ($q) => $q->whereDate('fecha', $fecha)->whereNotIn('estado', ['anulada']))
                ->selectRaw('COALESCE(SUM(subtotal), 0) AS ingresos, COALESCE(SUM(costo_total), 0) AS costo')
                ->first();

            $d = &$dias[$fecha];
            $d['ingresos_productos'] = Money::normal($ventasDia->ingresos ?? 0);
            $d['costo_productos_vendidos'] = Money::normal($ventasDia->costo ?? 0);
            $d['gastos'] = Money::normal($this->gastosSalon()->whereDate('fecha', $fecha)->sum('monto'));
            $d['neto'] = Money::sub(
                Money::add($d['parte_salon'], Money::sub($d['ingresos_productos'], $d['costo_productos_vendidos'])),
                $d['gastos']
            );
            unset($d);
        }

        $totales = [];
        foreach (['ingresos_servicios', 'costo_productos_consumidos', 'parte_profesionales', 'parte_salon', 'ingresos_productos', 'costo_productos_vendidos', 'gastos', 'neto'] as $campo) {
            $totales[$campo] = array_reduce($dias, fn (string $s, array $d) => Money::add($s, $d[$campo]), Money::cero());
        }

        $totalAdelantos = array_reduce($liquidaciones, fn (string $s, array $l) => Money::add($s, $l['adelantos']), Money::cero());
        $diezmo = array_reduce($liquidaciones, fn (string $s, array $l) => Money::add($s, $l['diezmo']), Money::cero());

        return [
            'desde' => $desdeFecha,
            'hasta' => $hastaFecha,
            'porcentaje_diezmo' => $porcentajeDiezmo,
            'ingresos_servicios' => $totales['ingresos_servicios'],
            'costo_productos_consumidos' => $totales['costo_productos_consumidos'],
            'base_servicios' => Money::sub($totales['ingresos_servicios'], $totales['costo_productos_consumidos']),
            'parte_profesionales' => $totales['parte_profesionales'],
            'parte_salon' => $totales['parte_salon'],
            'ingresos_productos' => $totales['ingresos_productos'],
            'costo_productos_vendidos' => $totales['costo_productos_vendidos'],
            'utilidad_productos' => Money::sub($totales['ingresos_productos'], $totales['costo_productos_vendidos']),
            'gastos' => $totales['gastos'],
            'adelantos' => $totalAdelantos,
            'base_diezmo' => $baseDiezmo,
            'diezmo' => $diezmo,
            'neto' => $totales['neto'],
            'fuente_servicios' => $usarVentas ? 'ventas' : 'registro_diario',
            'servicios_otra_fuente' => $usarVentas ? Money::cero() : $serviciosVentas,
            'liquidaciones' => array_values($liquidaciones),
            'dias' => array_values($dias),
        ];
    }

    /**
     * Gastos que entran al cierre: pagados y del salón (los de la casa no).
     */
    public function gastosSalon(): Builder
    {
        return Gasto::where('estado', 'pagado')
            ->where(fn ($q) => $q->where('ambito', Gasto::AMBITO_SALON)->orWhereNull('ambito'));
    }

    /**
     * @return array<int, array{fecha:string, estilista_id:int|null, servicios:int, cobrado:string, costo:string}>
     */
    private function filasDesdeConsumos(string $desde, string $hasta): array
    {
        return Consumo::where('estado', Consumo::ESTADO_ACTIVO)
            ->whereBetween('fecha', [$desde, $hasta])
            ->selectRaw('fecha, estilista_id, COUNT(*) AS servicios, COALESCE(SUM(precio_cobrado), 0) AS cobrado, COALESCE(SUM('.Consumo::SQL_COSTO_EFECTIVO.'), 0) AS costo')
            ->groupBy('fecha', 'estilista_id')
            ->toBase()
            ->get()
            ->map(fn ($f) => [
                'fecha' => substr((string) $f->fecha, 0, 10),
                'estilista_id' => $f->estilista_id !== null ? (int) $f->estilista_id : null,
                'servicios' => (int) $f->servicios,
                'cobrado' => Money::normal($f->cobrado),
                'costo' => Money::normal($f->costo),
            ])
            ->all();
    }

    /**
     * Respaldo cuando no hay registro diario: servicios vendidos en Ventas y
     * el producto que se gastó en ellos, agrupados por día y profesional.
     *
     * @return array<int, array{fecha:string, estilista_id:int|null, servicios:int, cobrado:string, costo:string}>
     */
    private function filasDesdeVentas(string $desde, string $hasta): array
    {
        $cobros = DB::table('venta_detalles')
            ->join('ventas', 'ventas.id', '=', 'venta_detalles.venta_id')
            ->where('venta_detalles.tipo', 'servicio')
            ->whereNotIn('ventas.estado', ['anulada'])
            ->whereNull('ventas.deleted_at')
            ->whereBetween('ventas.fecha', [$desde, $hasta])
            ->selectRaw('ventas.fecha AS fecha, ventas.estilista_id AS estilista_id, COUNT(DISTINCT ventas.id) AS servicios, COALESCE(SUM(venta_detalles.subtotal), 0) AS cobrado')
            ->groupBy('ventas.fecha', 'ventas.estilista_id')
            ->get();

        $costos = DB::table('consumos_servicio')
            ->join('ventas', 'ventas.id', '=', 'consumos_servicio.venta_id')
            ->where('consumos_servicio.estado', 'activo')
            ->whereNotIn('ventas.estado', ['anulada'])
            ->whereNull('ventas.deleted_at')
            ->whereBetween('ventas.fecha', [$desde, $hasta])
            ->selectRaw('ventas.fecha AS fecha, ventas.estilista_id AS estilista_id, COALESCE(SUM(consumos_servicio.costo_total), 0) AS costo')
            ->groupBy('ventas.fecha', 'ventas.estilista_id')
            ->get()
            ->keyBy(fn ($f) => substr((string) $f->fecha, 0, 10).'|'.($f->estilista_id ?? ''));

        return $cobros->map(function ($f) use ($costos) {
            $fecha = substr((string) $f->fecha, 0, 10);
            $costo = $costos->get($fecha.'|'.($f->estilista_id ?? ''))?->costo ?? 0;

            return [
                'fecha' => $fecha,
                'estilista_id' => $f->estilista_id !== null ? (int) $f->estilista_id : null,
                'servicios' => (int) $f->servicios,
                'cobrado' => Money::normal($f->cobrado),
                'costo' => Money::normal($costo),
            ];
        })->all();
    }

    /**
     * Guarda el cierre de la semana. No permite duplicados.
     */
    public function cerrar(array $datos): CierreSemanal
    {
        $semana = $this->semana($datos['semana'] ?? null);

        $existente = CierreSemanal::where('fecha_inicio', $semana['inicio'])
            ->where('fecha_fin', $semana['fin'])
            ->first();

        if ($existente) {
            throw ValidationException::withMessages([
                'semana' => 'Esta semana ya tiene un cierre guardado. Reábrelo si necesitas corregirlo.',
            ]);
        }

        $resumen = $this->resumen($semana['inicio'], $semana['fin']);

        return DB::transaction(function () use ($resumen, $datos) {
            $cierre = CierreSemanal::create([
                'fecha_inicio' => $resumen['desde'],
                'fecha_fin' => $resumen['hasta'],
                'ingresos_servicios' => $resumen['ingresos_servicios'],
                'ingresos_productos' => $resumen['ingresos_productos'],
                'costo_productos_consumidos' => $resumen['costo_productos_consumidos'],
                'costo_productos_vendidos' => $resumen['costo_productos_vendidos'],
                'gastos' => $resumen['gastos'],
                'base_diezmo' => $resumen['base_diezmo'],
                'porcentaje_diezmo' => $resumen['porcentaje_diezmo'],
                'diezmo' => $resumen['diezmo'],
                'neto' => $resumen['neto'],
                'detalle' => $resumen['dias'],
                'liquidaciones' => $resumen['liquidaciones'],
                'totales_salon' => [
                    'base_servicios' => $resumen['base_servicios'],
                    'parte_profesionales' => $resumen['parte_profesionales'],
                    'parte_salon' => $resumen['parte_salon'],
                    'utilidad_productos' => $resumen['utilidad_productos'],
                    'adelantos' => $resumen['adelantos'],
                ],
                'notas' => $datos['notas'] ?? null,
                'estado' => CierreSemanal::ESTADO_CERRADO,
                'created_by' => Auth::id(),
            ]);

            AuditoriaService::registrar('crear', 'cierres', CierreSemanal::class, $cierre->id, [], [
                'fecha_inicio' => $cierre->fecha_inicio->toDateString(),
                'fecha_fin' => $cierre->fecha_fin->toDateString(),
                'base_diezmo' => (string) $cierre->base_diezmo,
                'diezmo' => (string) $cierre->diezmo,
                'neto' => (string) $cierre->neto,
            ]);

            return $cierre;
        });
    }

    /**
     * Reabre una semana eliminando la foto guardada (queda registro en auditoría).
     */
    public function eliminar(CierreSemanal $cierre): void
    {
        DB::transaction(function () use ($cierre) {
            AuditoriaService::registrar('eliminar', 'cierres', CierreSemanal::class, $cierre->id, $cierre->toArray(), []);
            $cierre->delete();
        });
    }

    /**
     * Últimas semanas con su estado de cierre.
     *
     * @return array<int, array{inicio:string, fin:string, label:string, es_actual:bool, cerrado:bool, cierre_id:int|null}>
     */
    public function semanas(int $limite = 12): array
    {
        $actual = Carbon::today()->startOfWeek();
        $desde = $actual->copy()->subWeeks($limite - 1)->toDateString();

        $cierres = CierreSemanal::where('fecha_inicio', '>=', $desde)
            ->get()
            ->keyBy(fn (CierreSemanal $c) => $c->fecha_inicio->toDateString());

        $semanas = [];

        for ($i = 0; $i < $limite; $i++) {
            $inicio = $actual->copy()->subWeeks($i);
            $fin = $inicio->copy()->addDays(6);
            $cierre = $cierres->get($inicio->toDateString());

            $semanas[] = [
                'inicio' => $inicio->toDateString(),
                'fin' => $fin->toDateString(),
                'label' => $inicio->translatedFormat('d M').' – '.$fin->translatedFormat('d M Y'),
                'es_actual' => $i === 0,
                'cerrado' => $cierre !== null,
                'cierre_id' => $cierre?->id,
            ];
        }

        return $semanas;
    }

    public function porcentajeDiezmo(): string
    {
        $valor = Money::normal((string) Configuracion::valor('diezmo_porcentaje', self::PORCENTAJE_DIEZMO_DEFECTO), 2);

        if (Money::menorQue($valor, '0', 2) || Money::mayorQue($valor, '100', 2)) {
            return Money::normal(self::PORCENTAJE_DIEZMO_DEFECTO, 2);
        }

        return $valor;
    }
}
