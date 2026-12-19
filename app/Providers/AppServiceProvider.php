<?php

namespace App\Providers;

use App\Models\TicketTaller;
use App\Observers\TicketTallerObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        TicketTaller::observe(TicketTallerObserver::class);

        // API del puente ActivoPOS: 120 solicitudes por minuto por negocio + IP (contrato v1)
        RateLimiter::for('activopos', fn (Request $request) => Limit::perMinute(120)
            ->by('activopos:'.$request->header('X-AP-Business').'|'.$request->ip())
            ->response(fn () => response()->json(['error' => 'demasiadas_solicitudes', 'mensaje' => 'Demasiadas solicitudes a Kredix. Espera un minuto.'], 429)));

        // Lectura IA del comprobante de abono: 20 por minuto por usuario (cada una es una llamada de vision a NVIDIA)
        RateLimiter::for('leer-comprobante', fn (Request $request) => Limit::perMinute(20)
            ->by('leer-comprobante:'.($request->user()?->id ?? $request->ip()))
            ->response(fn () => response()->json(['disponible' => false, 'motivo' => 'Demasiadas lecturas seguidas. Espera un minuto o completa los datos a mano.'], 429)));

        // Widget KPI (sin login): 20 solicitudes por minuto por IP
        RateLimiter::for('widgetkpi', fn (Request $request) => Limit::perMinute(20)
            ->by('widgetkpi:'.$request->ip())
            ->response(fn () => response()->json(['error' => 'demasiadas_solicitudes'], 429)));
    }
}
