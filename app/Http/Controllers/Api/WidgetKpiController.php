<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\CarteraWhatsappController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\Controller;
use App\Models\MovimientoCuenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Widget de pantalla principal (Android/iOS): solo conteos, sin montos ni nombres.
 *
 * Decision de Carlos (2026-12-18): endpoint SIN login ni token, porque el widget no puede guardar una clave.
 * Por eso expone unicamente cuantos clientes hay por cobrar y cuantas entregas pendientes; nunca dinero, ids ni
 * nombres. Apagado por defecto (middleware WidgetKpiActivo, 404) y con limite de peticiones.
 * "Por entregar" replica HomeController.
 */
class WidgetKpiController extends Controller
{
    // "a cobrar": misma cola que /cartera/whatsapp-lote?tipo=recordatorio&dias=30 (el enlace del widget)
    private const DIAS_ATRASO = 30;

    private const TIPO_AVISO = 'recordatorio';

    private const SEGUNDOS_CACHE = 60;

    public function __invoke(): JsonResponse
    {
        // cada calculo recorre toda la cartera: se guarda un minuto (un aviso nuevo tarda hasta 60 s en verse)
        $cifras = Cache::remember('widget_kpi:'.now()->toDateString(), self::SEGUNDOS_CACHE, fn () => $this->cifras());

        return response()->json($cifras)->header('Cache-Control', 'no-store');
    }

    private function cifras(): array
    {
        // a cobrar: clientes con saldo, 30+ dias sin abonar, con telefono y sin aviso este mes. Solo el conteo, nunca nombres
        $cola = new CarteraWhatsappController();
        $atrasados = $cola->conAtraso(collect((new ClienteController())->clientesConMetricasCartera()), self::DIAS_ATRASO)
            ->filter(fn (array $c) => preg_replace('/\D/', '', (string) $c['telefono']) !== '');
        $avisados = $cola->enviadosDelMes(self::TIPO_AVISO, $atrasados->pluck('id')->all());
        $aCobrar = $atrasados->reject(fn (array $c) => isset($avisados[$c['id']]))->count();

        // por entregar: mismo criterio que /home (cargo vivo, pendiente_entrega, cliente vivo)
        $porEntregar = MovimientoCuenta::where('tipo', 'cargo')
            ->where('pendiente_entrega', true)
            ->whereHas('cliente')
            ->count();

        return [
            'mes' => now()->format('Y-m'),
            'a_cobrar' => $aCobrar,
            'por_entregar' => $porEntregar,
            'generado' => now()->toIso8601String(),
        ];
    }
}
