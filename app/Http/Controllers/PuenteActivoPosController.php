<?php

namespace App\Http\Controllers;

use App\Models\Configuracion;
use App\Models\IntegracionEvento;
use App\Models\MovimientoCuenta;
use App\Models\Producto;
use App\Services\VentasService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/**
 * Pantallas de Kredix para el puente ActivoPOS:
 *  - Pendientes de ActivoPOS (admin): devoluciones/anulaciones recibidas. Kredix NO mueve dinero solo: el admin las
 *    aplica en la ficha con las herramientas que ya existen (ajuste/devolucion -- nunca abono -- y eliminar la linea,
 *    que libera el serial) y luego las marca aplicadas, o las descarta con motivo.
 *  - Ventas solo en Kredix (admin): compras registradas directo en Kredix desde el arranque del puente; el stock de
 *    ActivoPOS no las conoce y hay que ajustarlo alla.
 *  - Pendientes de serial (todos): lineas que llevan serial y aun no tienen uno por unidad (incluye las de ActivoPOS).
 */
class PuenteActivoPosController extends Controller
{
    public const CLAVE_DESDE = 'activopos_puente_desde';

    // fecha desde la que se usan los seriales por unidad (migracion 2026_11_02_110000): antes no se pedian
    private const INICIO_SERIALES = '2026-11-02';

    public function pendientes(Request $request)
    {
        abort_unless($request->user()->es_admin, 403);

        $eventos = IntegracionEvento::whereIn('tipo', IntegracionEvento::TIPOS_EVENTO)
            ->with('aplicadoPor:id,name')
            ->orderByRaw("CASE WHEN estado = 'pendiente' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        // compras enlazadas, en una sola consulta: ancla por referencia_externa y sus lineas por compra_id
        $anclas = MovimientoCuenta::withTrashed()->where('origen', MovimientoCuenta::ORIGEN_ACTIVOPOS)
            ->whereIn('referencia_externa', $eventos->pluck('referencia_externa')->unique())
            ->get(['id', 'compra_id', 'cliente_id', 'referencia_externa', 'ticket_externo', 'fecha'])->keyBy('referencia_externa');
        $lineas = MovimientoCuenta::withTrashed()->with(['cliente:id,nombre', 'seriales:id,movimiento_cuenta_id,serial'])
            ->whereIn('compra_id', $anclas->pluck('compra_id'))->get()->groupBy('compra_id');

        return Inertia::render('ActivoPos/Pendientes', [
            'eventos' => $eventos->map(function (IntegracionEvento $e) use ($anclas, $lineas) {
                $ancla = $anclas->get($e->referencia_externa);
                $compra = $ancla ? $lineas->get($ancla->compra_id, collect()) : collect();
                $cargos = $compra->where('tipo', 'cargo')->keyBy(fn ($m) => (string) $m->linea_externa);

                return [
                    'id' => $e->id,
                    'evento_id' => $e->evento_id,
                    'tipo' => $e->tipo,
                    'estado' => $e->estado,
                    'recibido' => $e->created_at?->toIso8601String(),
                    'motivo' => $e->payload['motivo'] ?? null,
                    'cajero' => $e->payload['cajero'] ?? null,
                    'motivo_cierre' => $e->motivo_cierre,
                    'cerrado_por' => $e->aplicadoPor?->name,
                    'cerrado_en' => $e->aplicado_en?->toIso8601String(),
                    'ticket' => $ancla?->ticket_externo,
                    'cliente_id' => $ancla?->cliente_id,
                    'cliente' => $compra->first()?->cliente?->nombre,
                    'fecha_venta' => $ancla?->fecha?->toDateString(),
                    'lineas' => collect($e->payload['lineas'] ?? [])->map(function (array $l) use ($cargos) {
                        $cargo = $cargos->get((string) ($l['linea_ap'] ?? ''));

                        return [
                            'linea_ap' => $l['linea_ap'] ?? null,
                            'cantidad' => (float) ($l['cantidad'] ?? 0),
                            'movimiento_id' => $cargo?->id,
                            'descripcion' => $cargo?->descripcion,
                            'monto_linea' => $cargo ? (float) $cargo->monto : null,
                            'anulada' => $cargo?->trashed() ?? false,
                            'seriales' => $cargo ? $cargo->seriales->pluck('serial')->values() : [],
                        ];
                    })->values(),
                ];
            })->values(),
        ]);
    }

    public function marcarAplicado(Request $request, IntegracionEvento $evento)
    {
        abort_unless($request->user()->es_admin, 403);
        abort_unless(in_array($evento->tipo, IntegracionEvento::TIPOS_EVENTO, true) && $evento->estado === 'pendiente', 422, 'Este evento ya no esta pendiente');

        $validated = $request->validate(['nota' => ['nullable', 'string', 'max:500']]);

        $this->cerrar($request, $evento, 'aplicado', $validated['nota'] ?? null);

        return redirect()->back();
    }

    public function descartar(Request $request, IntegracionEvento $evento)
    {
        abort_unless($request->user()->es_admin, 403);
        abort_unless(in_array($evento->tipo, IntegracionEvento::TIPOS_EVENTO, true) && $evento->estado === 'pendiente', 422, 'Este evento ya no esta pendiente');

        $validated = $request->validate(['motivo' => ['required', 'string', 'max:500']], ['motivo.required' => 'Indica por que se descarta.']);

        $this->cerrar($request, $evento, 'descartado', $validated['motivo']);

        return redirect()->back();
    }

    private function cerrar(Request $request, IntegracionEvento $evento, string $estado, ?string $motivo): void
    {
        $evento->update(['estado' => $estado, 'motivo_cierre' => $motivo, 'aplicado_por' => $request->user()->id, 'aplicado_en' => now()]);

        activity()->causedBy($request->user())->performedOn($evento)
            ->withProperties(['evento_id' => $evento->evento_id, 'estado' => $estado, 'motivo' => $motivo])
            ->log('evento_activopos_'.$estado);
    }

    // compras registradas directo en Kredix (origen=kredix) desde el arranque del puente, por rango (admin)
    public function ventasSoloKredix(Request $request, VentasService $ventas)
    {
        abort_unless($request->user()->es_admin, 403);

        $validated = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ]);

        $arranque = Configuracion::valorDe(self::CLAVE_DESDE);
        [$desdeMes, $hastaHoy] = $ventas->resolverRango('mes');
        $desde = Carbon::parse($validated['desde'] ?? $desdeMes->toDateString())->startOfDay();
        $hasta = Carbon::parse($validated['hasta'] ?? $hastaHoy->toDateString())->startOfDay();
        $desdeEfectivo = $arranque && Carbon::parse($arranque)->gt($desde) ? Carbon::parse($arranque)->startOfDay() : $desde;

        // solo lineas del formulario de venta (llevan compra_id): los cargos de mora y de Taller no son mercancia
        $lineas = $arranque === null ? collect() : MovimientoCuenta::where('tipo', 'cargo')
            ->where('origen', MovimientoCuenta::ORIGEN_KREDIX)
            ->whereNotNull('compra_id')
            ->whereDate('fecha', '>=', $desdeEfectivo->toDateString())
            ->whereDate('fecha', '<=', $hasta->toDateString())
            ->with(['cliente:id,nombre', 'registradoPor:id,name', 'seriales:id,movimiento_cuenta_id,serial'])
            ->orderBy('fecha')->orderBy('id')
            ->get();

        return Inertia::render('ActivoPos/VentasSoloKredix', [
            'arranque' => $arranque,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'lineas' => $lineas->map(fn (MovimientoCuenta $m) => [
                'id' => $m->id,
                'fecha' => $m->fecha?->toDateString(),
                'cliente_id' => $m->cliente_id,
                'cliente' => $m->cliente?->nombre,
                'articulo' => $m->descripcion,
                'cantidad' => (float) $m->cantidad,
                'monto' => (float) $m->monto,
                'contado' => (bool) $m->es_contado,
                'seriales' => $m->seriales->pluck('serial')->values(),
                'registrado_por' => $m->registradoPor?->name,
            ])->values(),
            // resumen por articulo: lo que hay que descontar del inventario de ActivoPOS
            'porArticulo' => $this->porArticulo($lineas),
        ]);
    }

    /** @return list<array{articulo: string, cantidad: float, lineas: int}> */
    private function porArticulo(Collection $lineas): array
    {
        return $lineas->groupBy(fn (MovimientoCuenta $m) => Producto::normalizarNombre((string) $m->descripcion))
            ->map(fn (Collection $g, string $articulo) => ['articulo' => $articulo, 'cantidad' => round((float) $g->sum('cantidad'), 2), 'lineas' => $g->count()])
            ->sortByDesc('cantidad')->values()->all();
    }

    // lineas que llevan serial (el articulo esta marcado "lleva serial") y tienen menos seriales que unidades
    public function pendientesSerial()
    {
        return Inertia::render('Seriales/Pendientes', ['lineas' => self::lineasSinSerial()]);
    }

    /** @return list<array<string, mixed>> */
    public static function lineasSinSerial(): array
    {
        $conSerial = Producto::where('lleva_serial', true)->pluck('nombre')->flip();
        if ($conSerial->isEmpty()) {
            return [];
        }

        return MovimientoCuenta::where('tipo', 'cargo')
            ->where('created_at', '>=', self::INICIO_SERIALES)
            ->whereHas('cliente')
            ->with('cliente:id,nombre')
            ->withCount('seriales')
            ->orderBy('fecha')->orderBy('id')
            ->get()
            ->filter(fn (MovimientoCuenta $m) => $conSerial->has(Producto::normalizarNombre((string) $m->descripcion))
                && $m->seriales_count < (int) floor((float) $m->cantidad))
            ->map(fn (MovimientoCuenta $m) => [
                'id' => $m->id,
                'fecha' => $m->fecha?->toDateString(),
                'cliente_id' => $m->cliente_id,
                'cliente' => $m->cliente->nombre,
                'articulo' => $m->descripcion,
                'unidades' => (int) floor((float) $m->cantidad),
                'faltan' => (int) floor((float) $m->cantidad) - $m->seriales_count,
                'origen' => $m->origen,
                'ticket' => $m->ticket_externo,
            ])->values()->all();
    }
}
