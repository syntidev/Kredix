<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puerta del widget: exige WIDGET_KPI_PUBLICO=true y ?t= igual a WIDGET_KPI_TOKEN. Cualquier fallo es el mismo 404,
 * y corre ANTES del throttle (prioridad en bootstrap/app.php) para que un 429 no delate que la ruta existe.
 * Falla cerrado: sin token configurado nadie pasa.
 */
class WidgetKpiActivo
{
    public function handle(Request $request, Closure $next): Response
    {
        $esperado = (string) config('services.widget_kpi.token');
        $recibido = $request->query('t');

        abort_unless(
            config('services.widget_kpi.publico') && $esperado !== '' && is_string($recibido) && hash_equals($esperado, $recibido),
            404
        );

        return $next($request);
    }
}
