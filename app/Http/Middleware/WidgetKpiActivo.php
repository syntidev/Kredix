<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puerta del widget: con WIDGET_KPI_PUBLICO apagado responde 404, y corre ANTES del throttle (prioridad en
 * bootstrap/app.php) para que un 429 no delate que la ruta existe.
 */
class WidgetKpiActivo
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('services.widget_kpi.publico'), 404);

        return $next($request);
    }
}
