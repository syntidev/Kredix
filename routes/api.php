<?php

use App\Http\Controllers\Api\ActivoPosController;
use App\Http\Controllers\Api\WidgetKpiController;
use Illuminate\Support\Facades\Route;

// Puente ActivoPOS (contrato v1, 2026-12-18). Unica API de Kredix. Prefijo final: /api/activopos/v1.
// Firma HMAC obligatoria (FirmaActivoPos); limite 120/min; sin sesion ni CSRF (grupo 'api').
Route::prefix('activopos/v1')
    ->middleware(['throttle:activopos', 'firma_activopos'])
    ->group(function () {
        Route::get('/clientes/buscar', [ActivoPosController::class, 'buscarClientes']);
        Route::get('/clientes/{id}', [ActivoPosController::class, 'cliente'])->whereNumber('id');
        Route::post('/clientes', [ActivoPosController::class, 'crearCliente']);
        Route::get('/reglas-credito', [ActivoPosController::class, 'reglasCredito']);
        Route::post('/ventas', [ActivoPosController::class, 'venta']);
        Route::post('/ventas/{referencia}/eventos', [ActivoPosController::class, 'evento'])->where('referencia', '[A-Za-z0-9:_\-.]{1,120}');
    });

// Widget (Android/iOS): cifras del dia y del mes, solo lectura, sin login pero con token (?t=). Apagado por defecto (WIDGET_KPI_PUBLICO + WIDGET_KPI_TOKEN). Prefijo final: /api/widget/kpi
Route::get('widget/kpi', WidgetKpiController::class)->middleware(['widget_kpi_activo', 'throttle:widgetkpi']);
