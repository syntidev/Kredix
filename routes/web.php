<?php

use App\Http\Controllers\CalidadDatosController;
use App\Http\Controllers\CarteleraController;
use App\Http\Controllers\CarteraWhatsappController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\ConciliacionController;
use App\Http\Controllers\ConfiguracionController;
use App\Http\Controllers\EtiquetasController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\KpiController;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\MovimientoCuentaController;
use App\Http\Controllers\PlanFinanciamientoController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProspectoController;
use App\Http\Controllers\PuenteActivoPosController;
use App\Http\Controllers\TallerController;
use App\Http\Controllers\TasaBcvController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\VentasController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route(auth()->check() ? 'home' : 'login');
});

Route::get('/dashboard', function () {
    return redirect()->route('home');
})->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/home', [HomeController::class, 'index'])->name('home');
    Route::get('/productos', [ProductoController::class, 'search'])->name('productos.search');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/clientes', [ClienteController::class, 'index'])->name('clientes.index');
    Route::get('/clientes/buscar', [ClienteController::class, 'buscar'])->name('clientes.buscar');
    Route::post('/clientes', [ClienteController::class, 'store'])->name('clientes.store');
    Route::post('/clientes/rapido', [ClienteController::class, 'storeRapido'])->name('clientes.store-rapido');
    Route::get('/etiquetas', [EtiquetasController::class, 'index'])->name('etiquetas.index');
    Route::get('/etiquetas/clientes', [EtiquetasController::class, 'clientes'])->name('etiquetas.clientes');
    Route::get('/etiquetas/cliente/{cliente}', [EtiquetasController::class, 'cliente'])->name('etiquetas.cliente');
    Route::put('/etiquetas/cliente/{cliente}', [EtiquetasController::class, 'guardarEnFicha'])->name('etiquetas.cliente.guardar');
    Route::put('/etiquetas/plantillas', [EtiquetasController::class, 'guardarPlantillas'])->name('etiquetas.plantillas');
    Route::post('/etiquetas/impresa', [EtiquetasController::class, 'registrarImpresion'])->name('etiquetas.impresa');
    Route::get('/cartera', [ClienteController::class, 'cartera'])->name('cartera');
    Route::get('/cartera/whatsapp-lote', [CarteraWhatsappController::class, 'index'])->name('cartera.whatsapp-lote');
    Route::get('/cartera/whatsapp-lote/mensajes', [CarteraWhatsappController::class, 'mensajes'])->name('cartera.whatsapp-lote.mensajes');
    Route::post('/cartera/whatsapp-lote/{cliente}/deshacer', [CarteraWhatsappController::class, 'deshacer'])->name('cartera.whatsapp-lote.deshacer');
    Route::get('/cartelera', [CarteleraController::class, 'index'])->name('cartelera');
    Route::get('/conciliacion', [ConciliacionController::class, 'index'])->middleware('acceso_conciliacion')->name('conciliacion.index');
    Route::get('/configuracion', [ConfiguracionController::class, 'index'])->name('configuracion.index');
    Route::put('/configuracion/whatsapp', [ConfiguracionController::class, 'updateWhatsapp'])->name('configuracion.whatsapp');
    Route::put('/configuracion/whatsapp-cobranza', [ConfiguracionController::class, 'updateWhatsappCobranza'])->name('configuracion.whatsapp-cobranza');
    Route::put('/configuracion/whatsapp-taller', [ConfiguracionController::class, 'updateWhatsappTaller'])->name('configuracion.whatsapp-taller');
    Route::put('/configuracion/taller', [ConfiguracionController::class, 'updateTaller'])->name('configuracion.taller');
    Route::put('/configuracion/estado-cuenta', [ConfiguracionController::class, 'updateEstadoCuenta'])->name('configuracion.estado-cuenta');
    Route::post('/configuracion/pdf/banner/{coleccion}', [ConfiguracionController::class, 'subirBannerPdf'])->name('configuracion.pdf.banner.store');
    Route::delete('/configuracion/pdf/banner/{coleccion}', [ConfiguracionController::class, 'quitarBannerPdf'])->name('configuracion.pdf.banner.destroy');
    Route::put('/configuracion/pdf/mostrar-banners-taller', [ConfiguracionController::class, 'updateMostrarBannersTaller'])->name('configuracion.pdf.mostrar-banners-taller');
    Route::put('/configuracion/empresa', [ConfiguracionController::class, 'updateEmpresa'])->name('configuracion.empresa');
    // Puente ActivoPOS: fecha de arranque (solo admin, gate 403 en el controlador)
    Route::put('/configuracion/activopos', [ConfiguracionController::class, 'updatePuenteActivoPos'])->name('configuracion.activopos');
    // Puente ActivoPOS: bandeja y reporte solo admin (403 en PuenteActivoPosController); pendientes de serial para todos
    Route::get('/activopos/pendientes', [PuenteActivoPosController::class, 'pendientes'])->name('activopos.pendientes');
    Route::post('/activopos/pendientes/{evento}/aplicado', [PuenteActivoPosController::class, 'marcarAplicado'])->name('activopos.pendientes.aplicado');
    Route::post('/activopos/pendientes/{evento}/descartar', [PuenteActivoPosController::class, 'descartar'])->name('activopos.pendientes.descartar');
    Route::get('/activopos/ventas-solo-kredix', [PuenteActivoPosController::class, 'ventasSoloKredix'])->name('activopos.ventas-solo-kredix');
    Route::get('/seriales/pendientes', [PuenteActivoPosController::class, 'pendientesSerial'])->name('seriales.pendientes');
    // Calidad de datos de clientes: solo admin, gate 403 en CalidadDatosController (no redirect)
    Route::get('/configuracion/calidad-datos', [CalidadDatosController::class, 'index'])->name('configuracion.calidad-datos');
    Route::get('/configuracion/calidad-datos/fusionar', [CalidadDatosController::class, 'confirmar'])->name('configuracion.calidad-datos.confirmar');
    Route::post('/configuracion/calidad-datos/fusionar', [CalidadDatosController::class, 'fusionar'])->name('configuracion.calidad-datos.fusionar');
    Route::put('/clientes/{cliente}', [ClienteController::class, 'update'])->name('clientes.update');
    Route::delete('/clientes/{cliente}', [ClienteController::class, 'destroy'])->name('clientes.destroy');

    Route::get('/clientes/{cliente}', [ClienteController::class, 'show'])->name('clientes.show');
    Route::get('/clientes/{cliente}/buscar-en-eventos', [ClienteController::class, 'buscarEnEventos'])->name('clientes.buscar-en-eventos');
    Route::post('/clientes/{cliente}/fusionar-prospecto', [ClienteController::class, 'fusionarProspecto'])->name('clientes.fusionar-prospecto');
    Route::post('/clientes/{cliente}/descartar-prospecto', [ClienteController::class, 'descartarProspecto'])->name('clientes.descartar-prospecto');

    Route::get('/prospectos', [ProspectoController::class, 'index'])->name('prospectos.index');
    Route::post('/prospectos/{prospecto}/promover', [ProspectoController::class, 'promover'])->name('prospectos.promover');
    // {nombreSlug} es puramente cosmetico -- Cliente $cliente (route model binding
    // por id) sigue siendo la unica fuente real para resolver el cliente; iOS/WebKit
    // ignora el filename= del Content-Disposition al guardar desde el visor nativo
    // y usa el ultimo segmento de la URL, de ahi que el nombre tenga que vivir aqui
    Route::get('/clientes/{cliente}/estado-cuenta-{nombreSlug}.pdf', [ClienteController::class, 'estadoCuenta'])->name('clientes.estado-cuenta');
    Route::post('/clientes/{cliente}/whatsapp-cobranza', [ClienteController::class, 'registrarWhatsappCobranza'])->name('clientes.whatsapp-cobranza');
    Route::patch('/clientes/{cliente}/mensaje-pdf', [ClienteController::class, 'actualizarMensajePdf'])->name('clientes.mensaje-pdf');
    Route::patch('/clientes/{cliente}/responsable', [ClienteController::class, 'actualizarResponsable'])->name('clientes.responsable');
    Route::get('/taller', [TallerController::class, 'index'])->name('taller.index');
    Route::get('/taller/nuevo', [TallerController::class, 'create'])->name('taller.create');
    Route::get('/taller/bicis', [TallerController::class, 'bicis'])->name('taller.bicis');
    Route::post('/taller', [TallerController::class, 'store'])->name('taller.store');
    Route::get('/taller/{ticket}', [TallerController::class, 'show'])->name('taller.show');
    Route::put('/taller/{ticket}', [TallerController::class, 'update'])->name('taller.update');
    Route::delete('/taller/{ticket}', [TallerController::class, 'destroy'])->name('taller.destroy');
    Route::patch('/taller/{ticket}/trabajo-terminado', [TallerController::class, 'trabajoTerminado'])->name('taller.trabajo-terminado');
    Route::patch('/taller/{ticket}/marcar-atendido', [TallerController::class, 'marcarAtendido'])->name('taller.marcar-atendido');
    // Revision tecnica: 404 con el interruptor taller.revision_tecnica_activa apagado
    Route::middleware('taller.revision')->group(function () {
        Route::get('/taller/{ticket}/revision', [TallerController::class, 'revision'])->name('taller.revision');
        Route::patch('/taller/{ticket}/revision', [TallerController::class, 'guardarRevision'])->name('taller.revision.update');
        Route::post('/taller/{ticket}/sugerencias/{clave}/descartar', [TallerController::class, 'descartarSugerencia'])->name('taller.sugerencias.descartar');
        Route::post('/taller/{ticket}/texto-cliente/generar', [TallerController::class, 'generarTextoCliente'])->name('taller.texto-cliente.generar');
        Route::post('/taller/{ticket}/informe/reintentar', [TallerController::class, 'reintentarInforme'])->name('taller.informe.reintentar');
    });
    Route::patch('/taller/{ticket}/trabajo-realizado', [TallerController::class, 'guardarTrabajoRealizado'])->name('taller.trabajo-realizado');
    Route::post('/taller/{ticket}/fotos/{coleccion}', [TallerController::class, 'subirFotos'])->name('taller.fotos.store');
    Route::delete('/taller/{ticket}/fotos/{coleccion}/{media}', [TallerController::class, 'eliminarFoto'])->name('taller.fotos.destroy');
    Route::post('/taller/{ticket}/fotos/{coleccion}/{media}/reemplazar', [TallerController::class, 'reemplazarFoto'])->name('taller.fotos.reemplazar');
    Route::post('/taller/{ticket}/repuestos', [TallerController::class, 'agregarRepuesto'])->name('taller.repuestos.store');
    Route::delete('/taller/{ticket}/repuestos/{repuesto}', [TallerController::class, 'eliminarRepuesto'])->name('taller.repuestos.destroy');
    Route::get('/taller/bitacora/imprimir', [TallerController::class, 'bitacoraImprimir'])->name('taller.bitacora-imprimir');
    Route::get('/taller/{ticket}/atencion-{nombreSlug}.pdf', [TallerController::class, 'pdfAtencion'])->name('taller.pdf-atencion');

    Route::post('/movimientos/leer-comprobante', [MovimientoCuentaController::class, 'leerComprobante'])->middleware('throttle:leer-comprobante')->name('movimientos.leer-comprobante');
    Route::post('/seriales/leer', [MovimientoCuentaController::class, 'leerSeriales'])->middleware('throttle:leer-comprobante')->name('seriales.leer');
    Route::post('/clientes/{cliente}/documentos', [DocumentoController::class, 'store'])->name('documentos.store');
    Route::delete('/documentos/{documento}', [DocumentoController::class, 'destroy'])->name('documentos.destroy');
    Route::post('/movimientos/verificar-duplicado-abono', [MovimientoCuentaController::class, 'verificarAbonoDuplicado'])->name('movimientos.verificar-duplicado-abono');
    Route::post('/movimientos', [MovimientoCuentaController::class, 'store'])->name('movimientos.store');
    Route::put('/movimientos/{movimiento}', [MovimientoCuentaController::class, 'update'])->name('movimientos.update');
    Route::post('/movimientos/{movimiento}/seriales', [MovimientoCuentaController::class, 'agregarSeriales'])->name('movimientos.seriales.store');
    Route::put('/seriales/{serial}', [MovimientoCuentaController::class, 'corregirSerial'])->name('seriales.corregir');
    Route::patch('/movimientos/{movimiento}/entregar', [MovimientoCuentaController::class, 'entregar'])->name('movimientos.entregar');
    Route::patch('/movimientos/{movimiento}/validacion', [MovimientoCuentaController::class, 'validar'])->name('movimientos.validar');
    Route::delete('/movimientos/{movimiento}', [MovimientoCuentaController::class, 'destroy'])->name('movimientos.destroy');
    Route::post('/planes-financiamiento/{plan}/aplicar-mora', [PlanFinanciamientoController::class, 'aplicarMora'])->name('planes-financiamiento.aplicar-mora');
    Route::patch('/planes-financiamiento/{plan}/mora', [PlanFinanciamientoController::class, 'actualizarMora'])->name('planes-financiamiento.actualizar-mora');

    // fuera de es_admin: la pestana Taller es para cualquier usuario autenticado; General
    // lo filtra KpiController en el servidor (solo admin)
    Route::get('/kpi', [KpiController::class, 'index'])->name('kpi');

    Route::middleware('es_admin')->group(function () {
        Route::get('/ventas', [VentasController::class, 'index'])->name('ventas.index');
        Route::get('/ventas/lineas', [VentasController::class, 'lineas'])->name('ventas.lineas');
        Route::get('/cartera/exportar', [ClienteController::class, 'carteraExportar'])->name('cartera.exportar');
        Route::post('/cartera/asignar-responsable', [ClienteController::class, 'asignarResponsableLote'])->name('cartera.asignar-responsable');
        // Herramienta de triage retirada el 2026-10-01 tras decision de negocio
        // sobre cartera en revision -- controlador (ClienteController::
        // cuentasEnRevision/actualizarEstadoRevision) queda sin ruta activa
        Route::get('/usuarios', [UsuarioController::class, 'index'])->name('usuarios.index');
        Route::post('/usuarios', [UsuarioController::class, 'store'])->name('usuarios.store');
        Route::patch('/usuarios/{usuario}/toggle-activo', [UsuarioController::class, 'toggleActivo'])->name('usuarios.toggle-activo');
        Route::patch('/usuarios/{usuario}/toggle-acceso-conciliacion', [UsuarioController::class, 'toggleAccesoConciliacion'])->name('usuarios.toggle-acceso-conciliacion');
        Route::patch('/usuarios/{usuario}/toggle-rol-taller', [UsuarioController::class, 'toggleRolTaller'])->name('usuarios.toggle-rol-taller');
        Route::patch('/usuarios/{usuario}/reset-password', [UsuarioController::class, 'resetPassword'])->name('usuarios.reset-password');
        Route::patch('/tasa-bcv', [TasaBcvController::class, 'update'])->name('tasa-bcv.update');
    });
});

require __DIR__.'/auth.php';
