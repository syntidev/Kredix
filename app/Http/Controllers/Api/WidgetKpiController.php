<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\CarteraWhatsappController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\Controller;
use App\Models\MovimientoCuenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Widget de pantalla principal (Android/iOS): cifras del dia y del mes, solo lectura.
 *
 * Decision de Carlos (2026-12-18): endpoint SIN login porque un widget no puede autenticarse.
 * Por eso: apagado por defecto (WIDGET_KPI_PUBLICO=false => 404), sin ids ni nombres de clientes,
 * limite de peticiones, y SIN totales de cartera (el "dinero en calle" no se expone: es lo que
 * no debe verse en una pantalla con gente alrededor). Las formulas replican HomeController
 * (cobrado hoy, por entregar) y KpiController (mes).
 */
class WidgetKpiController extends Controller
{
    // mismo piso que KpiController::PISO_FECHA_KPI
    private const PISO_FECHA_KPI = '2025-01-01';

    // "a cobrar": misma cola que /cartera/whatsapp-lote?tipo=recordatorio&dias=30 (el enlace del widget)
    private const DIAS_ATRASO = 30;

    private const TIPO_AVISO = 'recordatorio';

    public function __invoke(): JsonResponse
    {
        if (! config('services.widget_kpi.publico')) {
            abort(404);
        }

        $ahora = now();

        // acumulador del dia: mismo criterio que "Cobrado hoy" de /home (sin lo cobrado en ActivoPOS)
        $abonosHoy = MovimientoCuenta::where('tipo', 'abono')->cobradoEnKredix()
            ->whereDate('fecha', $ahora->toDateString());
        $cobradoHoy = (float) (clone $abonosHoy)->sum('monto');
        $cantidadAbonosHoy = (clone $abonosHoy)->count();

        // a cobrar: clientes con saldo, 30+ dias sin abonar, con telefono y sin aviso este mes. Solo el conteo, nunca nombres
        $cola = new CarteraWhatsappController();
        $atrasados = $cola->conAtraso(collect((new ClienteController())->clientesConMetricasCartera()), self::DIAS_ATRASO)
            ->filter(fn (array $c) => preg_replace('/\D/', '', (string) $c['telefono']) !== '');
        $avisados = $cola->enviadosDelMes(self::TIPO_AVISO, $atrasados->pluck('id')->all());
        $aCobrar = $atrasados->reject(fn (array $c) => isset($avisados[$c['id']]))->count();

        // por entregar: mismo criterio que /home (cargo vivo, pendiente_entrega, cliente vivo)
        $porEntregar = MovimientoCuenta::where('tipo', 'cargo')
            ->where('pendiente_entrega', true)
            ->whereHas('cliente');
        $cantidadPorEntregar = (clone $porEntregar)->count();
        $masVieja = (clone $porEntregar)->whereNotNull('fecha')->min('fecha');
        $diasMasVieja = $masVieja ? (int) $ahora->copy()->startOfDay()->diffInDays(Carbon::parse($masVieja), true) : null;

        // mes en curso: como KpiController (sin contado; cobrado sin lo de ActivoPOS)
        $desde = $ahora->copy()->startOfMonth()->max(Carbon::parse(self::PISO_FECHA_KPI));
        $hasta = $ahora->copy()->endOfMonth();
        $delMes = MovimientoCuenta::where('es_contado', false)
            ->whereNotNull('fecha')
            ->whereBetween('fecha', [$desde, $hasta]);
        $otorgadoMes = (float) (clone $delMes)->where('tipo', 'cargo')->sum('monto');
        $cobradoMes = (float) (clone $delMes)->where('tipo', 'abono')
            ->where(fn ($q) => $q->whereNull('origen')->orWhere('origen', '!=', MovimientoCuenta::ORIGEN_ACTIVOPOS))
            ->sum('monto');

        return response()->json([
            'mes' => $ahora->format('Y-m'),
            'a_cobrar' => $aCobrar,
            'cobrado_hoy' => round($cobradoHoy, 2),
            'abonos_hoy' => $cantidadAbonosHoy,
            'por_entregar' => $cantidadPorEntregar,
            'por_entregar_dias' => $diasMasVieja,
            'otorgado_mes' => round($otorgadoMes, 2),
            'cobrado_mes' => round($cobradoMes, 2),
            'generado' => $ahora->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }
}
