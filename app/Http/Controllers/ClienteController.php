<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuscaTokenizado;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\ConfiguracionPdf;
use App\Models\Cuota;
use App\Models\MovimientoCuenta;
use App\Models\PlanCuota;
use App\Models\PlanFinanciamiento;
use App\Models\Prospecto200k;
use App\Models\ProspectoDescarte;
use App\Models\ReglaPlazo;
use App\Models\User;
use App\Services\CobranzaWhatsapp;
use App\Services\TasaBcvService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Activitylog\Models\Activity;

class ClienteController extends Controller
{
    use BuscaTokenizado;

    private const MESES_ES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
        5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
        9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    private const MIN_CARACTERES_BUSQUEDA = 2;

    private const MAX_RESULTADOS_BUSQUEDA = 8;

    // usado por el buscador en vivo del Home (accion rapida) -- mismo filtro
    // nombre/cedula/telefono que index(), version liviana en JSON sin
    // paginacion ni el resto de props de la pagina Clientes/Index
    public function buscar(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < self::MIN_CARACTERES_BUSQUEDA) {
            return response()->json([]);
        }

        return response()->json(
            Cliente::query()
                // busqueda unica (nombre/cedula/telefono en cualquier formato) + serial, propio de este buscador
                ->buscar($q, fn ($query) => $query->orWhereHas('seriales', fn ($s) => $s->where('serial', 'like', '%'.\App\Services\SerialesVenta::normalizar($q).'%')))
                ->orderBy('nombre')
                ->limit(self::MAX_RESULTADOS_BUSQUEDA)
                ->get(['id', 'nombre', 'telefono'])
        );
    }

    public function index(Request $request)
    {
        $q = $request->query('q');
        $filtro = $request->query('filtro', 'todos');
        $atendidoPor = $request->query('atendido_por'); // null (todos) | id de usuario | 'sin_asignar'

        // saldo por cliente calculado en SQL (subquery), no se cargan los 427
        // clientes con todos sus movimientos a PHP solo para filtrar/paginar
        $saldos = MovimientoCuenta::subconsultaSaldos();

        $clientes = Cliente::query()
            ->leftJoinSub($saldos, 'saldos', 'saldos.cliente_id', '=', 'clientes.id')
            ->select('clientes.*', DB::raw('COALESCE(saldos.saldo, 0) as saldo_pendiente'))
            // busqueda unica (Cliente::scopeBuscar) + email y serial, propios de este listado
            ->when($q, fn ($query) => $query->buscar($q, function ($query) use ($q) {
                $query->orWhere('clientes.email', 'like', "%{$q}%")
                    // por serial (garantia), sin distinguir mayusculas: se guardan en MAYUSCULAS; liberados no cuentan
                    ->orWhereHas('seriales', fn ($s) => $s->where('serial', 'like', '%'.\App\Services\SerialesVenta::normalizar((string) $q).'%'));
            }))
            // con/sin saldo: definicion unica (Cliente::scopeConSaldo)
            ->when($filtro === 'con_saldo', fn ($query) => $query->whereIn('clientes.id', MovimientoCuenta::subconsultaSaldos(true)->select('cliente_id')))
            ->when($filtro === 'sin_saldo', fn ($query) => $query->whereNotIn('clientes.id', MovimientoCuenta::subconsultaSaldos(true)->select('cliente_id')))
            ->when($filtro === 'con_advertencia', fn ($query) => $query->where('clientes.notas', 'like', '%IMPORTADO CON ADVERTENCIA%'))
            ->when($atendidoPor === 'sin_asignar', fn ($query) => $query->whereNull('clientes.usuario_responsable_id'))
            ->when(is_numeric($atendidoPor), fn ($query) => $query->where('clientes.usuario_responsable_id', $atendidoPor))
            ->orderBy('clientes.nombre', 'asc')
            ->paginate(25)
            ->withQueryString();

        // cobertura: cuantos clientes con saldo activo no tienen responsable --
        // conteo independiente de los filtros actuales, siempre visible como chip
        $sinAsignarConSaldo = Cliente::conSaldo()->whereNull('clientes.usuario_responsable_id')->count();

        $productosMatch = $q
            ? MovimientoCuenta::where('tipo', 'cargo')
                ->where(fn ($query) => $this->whereNombreTokenizado($query, 'descripcion', $this->tokensDeBusqueda($q)))
                ->with('cliente:id,nombre')
                ->orderByDesc('fecha')
                ->get()
                ->map(fn (MovimientoCuenta $m) => [
                    'id' => $m->id,
                    'cliente_id' => $m->cliente_id,
                    'cliente_nombre' => $m->cliente?->nombre,
                    'descripcion' => $m->descripcion,
                    'fecha' => $m->fecha?->toDateString(),
                    'monto' => $m->monto,
                ])
            : [];

        return Inertia::render('Clientes/Index', [
            'clientes' => $clientes,
            'productosMatch' => $productosMatch,
            'q' => $q,
            'filtro' => $filtro,
            'atendidoPor' => $atendidoPor,
            'usuarios' => User::where('es_oculto', false)->orderBy('name')->get(['id', 'name']),
            'puenteActivoPos' => filled(\App\Models\Configuracion::valorDe(PuenteActivoPosController::CLAVE_DESDE)),
            'sinAsignarConSaldo' => $sinAsignarConSaldo,
        ]);
    }

    public function show(Request $request, Cliente $cliente, TasaBcvService $tasaBcvService)
    {
        $movimientosRaw = MovimientoCuenta::where('cliente_id', $cliente->id)
            ->with(['registradoPor:id,name', 'planCuotas', 'planFinanciamiento', 'seriales:id,movimiento_cuenta_id,serial'])
            ->orderByRaw('fecha IS NULL, fecha')
            ->orderBy('id')
            ->get();

        $edicionesPorMovimiento = Activity::where('subject_type', MovimientoCuenta::class)
            ->whereIn('subject_id', $movimientosRaw->pluck('id'))
            ->latest()
            ->get()
            ->groupBy('subject_id');

        $movimientos = $movimientosRaw->map(function (MovimientoCuenta $m) use ($edicionesPorMovimiento) {
            $ultimaEdicion = $edicionesPorMovimiento->get($m->id)?->first();

            return [
                'id' => $m->id,
                'fecha' => $m->fecha?->toDateString(),
                'tipo' => $m->tipo,
                'tipo_contacto' => $m->tipo_contacto,
                'fecha_prometida' => $m->fecha_prometida?->toDateString(),
                'descripcion' => $m->descripcion,
                'cantidad' => $m->cantidad,
                'precio_unitario' => $m->precio_unitario,
                'pendiente_entrega' => (bool) $m->pendiente_entrega,
                'es_contado' => (bool) $m->es_contado,
                // puente ActivoPOS: insignia "Desde ActivoPOS · Ticket T-000123"
                'origen' => $m->origen,
                'ticket_externo' => $m->ticket_externo,
                'seriales' => $m->seriales->map(fn ($s) => ['id' => $s->id, 'serial' => $s->serial])->values(),
                'modalidad_precio' => $m->modalidad_precio,
                'plazo_meses' => $m->plazo_meses,
                'frecuencia_pago' => $m->frecuencia_pago,
                'monto' => $m->monto,
                'moneda' => $m->moneda,
                'tasa_cambio' => $m->tasa_cambio,
                'metodo_pago' => $m->metodo_pago,
                'referencia' => $m->referencia,
                'comentario' => $m->comentario,
                'registrado_por' => $m->registradoPor?->name,
                'estado_validacion' => $m->estado_validacion,
                'comprobante_url' => $m->getFirstMediaUrl('comprobantes') ?: null,
                'comprobante_es_pdf' => $m->getFirstMedia('comprobantes')?->mime_type === 'application/pdf',
                'comprobante_thumb_url' => $m->getFirstMediaUrl('comprobantes', 'thumb') ?: null,
                'producto_url' => $m->getFirstMediaUrl('producto') ?: null,
                'producto_thumb_url' => $m->getFirstMediaUrl('producto', 'thumb') ?: null,
                'editado' => $ultimaEdicion !== null,
                'motivo_edicion' => $ultimaEdicion?->getExtraProperty('motivo'),
            ];
        });

        $saldoPendiente = MovimientoCuenta::saldoPendiente($cliente->id);
        $ultimoAbonoInfo = MovimientoCuenta::ultimoAbonoInfo($movimientosRaw);
        $diasSinAbonar = $ultimoAbonoInfo['dias'];

        $ultimaTasaBcv = $tasaBcvService->getLastUpdate();

        // mismo orden que el listado principal (ClienteController::index(),
        // orderBy('clientes.nombre') plano) -- la collation de la columna ya
        // es case-insensitive, no hace falta LOWER()
        $siguienteCliente = Cliente::where('nombre', '>', $cliente->nombre)
            ->orderBy('nombre')
            ->first(['id', 'nombre']);

        return Inertia::render('Clientes/Show', [
            'cliente' => $cliente,
            'siguienteClienteId' => $siguienteCliente?->id,
            'usuarios' => User::where('es_oculto', false)->orderBy('name')->get(['id', 'name']),
            'puenteActivoPos' => filled(\App\Models\Configuracion::valorDe(PuenteActivoPosController::CLAVE_DESDE)),
            'movimientos' => $movimientos,
            // expediente: documentos subidos + comprobantes de abonos (mismo dato de la ficha, un cliente a la vez)
            'documentos' => app(\App\Services\Expediente::class)->listar($cliente->id, $movimientosRaw, $request->user()),
            'tiposDocumento' => \App\Models\Documento::TIPOS,
            // botones de lectura IA (comprobante PDF/imagen, seriales): sin interruptor o sin key no aparecen
            'lectorIa' => (bool) config('ia.ocr_comprobantes') && filled(config('ia.api_key')),
            'saldoPendiente' => $saldoPendiente,
            'ultimoAbonoFecha' => $ultimoAbonoInfo['fecha']?->toDateString(),
            'diasSinAbonar' => $diasSinAbonar,
            'totalCobrado' => MovimientoCuenta::totalCobrado($cliente->id),
            'totalOtorgado' => (float) MovimientoCuenta::where('cliente_id', $cliente->id)->where('tipo', 'cargo')->sum('monto'),
            'reglas' => ReglaPlazo::orderBy('monto_min')->get(),
            'compromisosCuotas' => $this->compromisosCuotas($movimientosRaw),
            'planesFinanciamiento' => $this->planesFinanciamiento($cliente),
            'whatsappCobranza' => CobranzaWhatsapp::paraCliente($cliente),
            'tasaBcvCargo' => $ultimaTasaBcv ? [
                'rate' => $ultimaTasaBcv['rate'],
                'source' => $ultimaTasaBcv['source'],
                'fetchedAt' => $ultimaTasaBcv['fetched_at'],
                'stale' => $tasaBcvService->isStale(),
            ] : null,
        ]);
    }

    public function estadoCuenta(Request $request, Cliente $cliente)
    {
        $movimientosRaw = MovimientoCuenta::where('cliente_id', $cliente->id)
            ->with('planCuotas')
            ->orderByRaw('fecha IS NULL, fecha')
            ->orderBy('id')
            ->get();

        $saldo = 0;
        $movimientos = $movimientosRaw->map(function (MovimientoCuenta $m) use (&$saldo) {
            if ($m->tipo !== 'gestion') {
                $saldo += $m->tipo === 'cargo' ? (float) $m->monto : -(float) $m->monto;
            }

            return [
                'fecha' => $m->fecha?->toDateString(),
                'tipo' => $m->tipo,
                'descripcion' => $m->descripcion,
                'cantidad' => $m->cantidad,
                'monto' => $m->tipo === 'gestion' ? null : (float) $m->monto,
                'saldo_acumulado' => $saldo,
            ];
        })
            // el PDF es un documento que se comparte con el cliente -- gestion
            // (llamadas, contactos) es un registro interno de cobranza sin valor
            // monetario y nunca debe llegar ahi. La vista interna de Movimientos
            // en Ficha de Cliente (metodo show(), separado) sigue mostrandolo sin
            // cambios. saldo_acumulado ya se calculo arriba sin contar gestion
            // (nunca sumo/resto), este filtro es solo sobre la lista final
            ->reject(fn (array $m) => $m['tipo'] === 'gestion')
            ->values();

        // inyecta una fila separadora antes del primer movimiento de cada mes --
        // movimientos ya viene ordenado por fecha ascendente, asi que un simple
        // "cambio de mes visto" alcanza sin resortear nada. Filas sin fecha nunca
        // disparan un separador nuevo (quedan bajo el ultimo grupo visto)
        $mesVisto = null;
        $movimientosConSeparadores = collect();
        foreach ($movimientos as $m) {
            $mesKey = $m['fecha'] ? substr($m['fecha'], 0, 7) : null;

            if ($mesKey !== null && $mesKey !== $mesVisto) {
                $mesVisto = $mesKey;
                [$anio, $mesNum] = explode('-', $mesKey);
                $movimientosConSeparadores->push([
                    'es_separador' => true,
                    'etiqueta' => mb_strtoupper(self::MESES_ES[(int) $mesNum].' '.$anio),
                ]);
            }

            $movimientosConSeparadores->push([...$m, 'es_separador' => false]);
        }
        $movimientos = $movimientosConSeparadores;

        $logoHost = Configuracion::logoHost();
        $logoMedia = $logoHost->getFirstMedia('logo_empresa');
        $logoBase64 = $logoMedia && file_exists($logoMedia->getPath())
            ? 'data:'.$logoMedia->mime_type.';base64,'.base64_encode(file_get_contents($logoMedia->getPath()))
            : null;

        $pdf = Pdf::loadView('pdf.estado-cuenta', [
            'cliente' => $cliente,
            'movimientos' => $movimientos,
            'saldoPendiente' => MovimientoCuenta::saldoPendiente($cliente->id),
            'planesFinanciamiento' => $this->planesFinanciamiento($cliente),
            'compromisosCuotas' => $this->compromisosCuotas($movimientosRaw),
            'bannerSuperiorBase64' => ConfiguracionPdf::bannerBase64('banner_superior'),
            'bannerInferiorBase64' => ConfiguracionPdf::bannerBase64('banner_inferior'),
            'mensajeGlobal' => Configuracion::valorDe('pdf_mensaje_global'),
            'mensajeCliente' => $cliente->mensaje_pdf,
            'empresa' => [
                'razon_social' => Configuracion::valorDe('empresa_razon_social'),
                'rif' => Configuracion::valorDe('empresa_rif'),
                'direccion' => Configuracion::valorDe('empresa_direccion'),
                'telefono' => Configuracion::valorDe('empresa_telefono'),
                'email' => Configuracion::valorDe('empresa_email'),
                'logo_base64' => $logoBase64,
            ],
            'fechaEmision' => now()->format('d/m/Y H:i'),
        ]);

        $nombreArchivo = 'estado-cuenta-'.Str::slug($cliente->nombre).'.pdf';

        // folio puramente visual del documento -- nunca se persiste, no es un
        // identificador de negocio, solo ayuda a referenciar "cual PDF" en un
        // reclamo o soporte ("el estado de cuenta KRX-262-... que me enviaron")
        $folio = 'KRX-'.$cliente->id.'-'.now()->format('YmdHis');
        $fechaGeneracion = now()->format('d/m/Y H:i');

        // "Pagina X de Y" NO es CSS en DomPDF (no soporta counter(page) como
        // Prince/WeasyPrint) -- requiere la API de canvas de Dompdf, y esa API
        // solo conoce el total de paginas DESPUES de renderizar. render() debe
        // llamarse aqui manualmente antes de page_text(); stream()/download()
        // respetan el flag interno $rendered de la libreria y no vuelven a
        // renderizar, asi que esto no duplica nada
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('helvetica', 'normal');
        $colorGris = [0.45, 0.45, 0.45];
        $yFooter = $canvas->get_height() - 40;
        $canvas->page_text(36, $yFooter, "{$folio} · Generado el {$fechaGeneracion} por Kredix", $font, 8, $colorGris);
        $canvas->page_text($canvas->get_width() - 130, $yFooter, 'Pagina {PAGE_NUM} de {PAGE_COUNT}', $font, 8, $colorGris);

        // stream() (Content-Disposition: inline) es el default -- attachment hace
        // que iOS Safari descargue el archivo en silencio sin abrir su visor nativo
        // de PDF, que es el que trae el boton de compartir en la barra superior.
        // ?descargar=1 (boton "Descargar") pide explicitamente attachment para que
        // el archivo quede en el dispositivo en vez de solo visualizarse.
        // la ruta termina en .pdf -- navegadores y el edge cache de Cloudflare
        // tratan eso como "archivo estatico" por defecto y lo cachean, pero cada
        // respuesta es generada al vuelo y es especifica de ESTE cliente. Sin
        // esto, un cliente puede terminar viendo el documento cacheado de otro
        // (bug real: folio/saldo de un cliente distinto en la pantalla de otro)
        $response = $request->boolean('descargar')
            ? $pdf->download($nombreArchivo)
            : $pdf->stream($nombreArchivo);

        return $response->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function actualizarMensajePdf(Request $request, Cliente $cliente)
    {
        $validated = $request->validate([
            'mensaje_pdf' => ['nullable', 'string', 'max:2000'],
        ]);

        $cliente->update(['mensaje_pdf' => $validated['mensaje_pdf'] ?? null]);

        return redirect()->route('clientes.show', $cliente->id);
    }

    public function actualizarResponsable(Request $request, Cliente $cliente)
    {
        $validated = $request->validate([
            'usuario_responsable_id' => ['nullable', 'exists:users,id'],
        ]);

        $cliente->update(['usuario_responsable_id' => $validated['usuario_responsable_id'] ?? null]);

        return redirect()->route('clientes.show', $cliente->id);
    }

    /**
     * Cartera > seleccionar varios > asignar responsable. Solo admin: el gate va aqui (403) ademas del middleware
     * es_admin de la ruta. Una entrada de ActivityLog por ficha que cambia (antes, despues, cuantas en el lote).
     */
    public function asignarResponsableLote(Request $request)
    {
        abort_unless((bool) $request->user()?->es_admin, 403, 'Solo un administrador puede asignar responsables en lote.');

        $validated = $request->validate([
            'cliente_ids' => ['required', 'array', 'min:1', 'max:500'],
            'cliente_ids.*' => ['integer', 'distinct', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'usuario_responsable_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('es_oculto', 0)->where('activo', 1)],
        ], [
            'cliente_ids.required' => 'Selecciona al menos un cliente.',
            'usuario_responsable_id.exists' => 'Ese usuario no existe o no esta activo.',
        ]);

        $nuevo = isset($validated['usuario_responsable_id']) ? (int) $validated['usuario_responsable_id'] : null;
        $clientes = Cliente::whereIn('id', $validated['cliente_ids'])->get();

        DB::transaction(function () use ($clientes, $nuevo, $request) {
            foreach ($clientes as $cliente) {
                $antes = $cliente->usuario_responsable_id !== null ? (int) $cliente->usuario_responsable_id : null;
                if ($antes === $nuevo) {
                    continue;
                }
                $cliente->update(['usuario_responsable_id' => $nuevo]);
                activity()->causedBy($request->user())->performedOn($cliente)
                    ->withProperties(['antes' => $antes, 'despues' => $nuevo, 'en_lote' => $clientes->count()])
                    ->log('responsable_asignado_en_lote');
            }
        });

        return redirect()->back();
    }

    // Compromisos de cuotas: RECONSTRUCCION VISUAL via FIFO, no un registro
    // contable. Ningun abono queda vinculado a una cuota especifica en la BD --
    // esto solo toma el total abonado desde la fecha del cargo y lo va aplicando
    // en orden a las cuotas sugeridas, para mostrar un avance aproximado.
    private function compromisosCuotas($movimientosRaw)
    {
        return $movimientosRaw
            ->where('tipo', 'cargo')
            // sin fecha propia el cargo no puede participar del FIFO por fecha --
            // se excluye del reparto visual de cuotas, no rompe ni se adivina.
            // Un cargo con plan de financiamiento REAL (planes_financiamiento) ya
            // tiene su propia seccion con datos reales -- se excluye de esta
            // reconstruccion visual para no duplicar/confundir
            ->filter(fn (MovimientoCuenta $m) => $m->fecha !== null && $m->planCuotas->isNotEmpty() && $m->planFinanciamiento === null)
            ->map(function (MovimientoCuenta $cargo) use ($movimientosRaw) {
                $totalAbonadoDesde = $movimientosRaw
                    ->where('tipo', 'abono')
                    ->where('es_contado', false)
                    ->filter(fn (MovimientoCuenta $m) => $m->fecha !== null && $m->fecha->gte($cargo->fecha))
                    ->sum(fn (MovimientoCuenta $m) => (float) $m->monto);

                $restante = $totalAbonadoDesde;

                $cuotas = $cargo->planCuotas->map(function (PlanCuota $cuota) use (&$restante) {
                    $monto = (float) $cuota->monto_sugerido;

                    if ($restante >= $monto) {
                        $estado = 'cubierta';
                        $montoAplicado = $monto;
                        $restante -= $monto;
                    } elseif ($restante > 0) {
                        $estado = 'parcial';
                        $montoAplicado = $restante;
                        $restante = 0;
                    } else {
                        $estado = 'pendiente';
                        $montoAplicado = 0;
                    }

                    return [
                        'numero_cuota' => $cuota->numero_cuota,
                        'monto_sugerido' => $monto,
                        'fecha_esperada' => $cuota->fecha_esperada->toDateString(),
                        'estado' => $estado,
                        'monto_aplicado' => $montoAplicado,
                    ];
                })->values();

                return [
                    'cargo_id' => $cargo->id,
                    'descripcion' => $cargo->descripcion,
                    'fecha' => $cargo->fecha->toDateString(),
                    'monto_total' => (float) $cargo->monto,
                    'cuotas' => $cuotas,
                ];
            })
            ->values();
    }

    // Cuotas REALES: monto_abonado es un valor persistido (lo fija
    // PlanFinanciamiento::recalcularCascada, nunca calculado al vuelo aqui) -- a
    // diferencia de compromisosCuotas() esto es un registro contable de verdad:
    // los abonos se ligan al plan (movimientos_cuenta.plan_financiamiento_id) y
    // la cascada los reparte sobre las cuotas
    // "Abrir WhatsApp" en la ficha: deja la huella en ActivityLog (tipo y usuario, NUNCA el texto) y, si se pide,
    // anota la gestion "WhatsApp: <tipo>" con el mismo formato de gestion de MovimientoCuentaController::store
    public function registrarWhatsappCobranza(Request $request, Cliente $cliente)
    {
        $validated = $request->validate([
            'tipo' => ['required', 'in:'.implode(',', CobranzaWhatsapp::tipos())],
            'anotar_gestion' => ['nullable', 'boolean'],
        ]);

        activity()->causedBy($request->user())->performedOn($cliente)
            ->withProperties(['tipo' => $validated['tipo']])->log('whatsapp_cobranza');

        if ($request->boolean('anotar_gestion')) {
            $texto = 'WhatsApp: '.$validated['tipo'];
            MovimientoCuenta::create([
                'cliente_id' => $cliente->id, 'fecha' => now()->toDateString(), 'tipo' => 'gestion', 'tipo_contacto' => 'whatsapp',
                'descripcion' => $texto, 'comentario' => $texto, 'monto' => 0, 'moneda' => 'usd', 'registrado_por' => $request->user()->id,
            ]);
        }

        return response()->noContent();
    }

    private function planesFinanciamiento(Cliente $cliente)
    {
        return PlanFinanciamiento::whereHas('cargo', fn ($q) => $q->where('cliente_id', $cliente->id))
            ->with(['cargo', 'cuotas'])
            ->get()
            ->map(fn (PlanFinanciamiento $plan) => [
                'id' => $plan->id,
                'cargo_id' => $plan->movimiento_cuenta_id,
                'descripcion' => $plan->cargo->descripcion,
                // total del carrito con compra_id; sin el, el monto del cargo
                // (igual que antes). Alimenta la ficha y el PDF de estado de cuenta
                'monto_total' => $plan->montoTotalCompra(),
                'fecha' => $plan->cargo->fecha?->toDateString(),
                'monto_inicial' => (float) $plan->monto_inicial,
                'porcentaje_mora' => (float) $plan->porcentaje_mora,
                'aplicado_mora' => $plan->aplicado_mora,
                'tiene_cuota_vencida' => $plan->cuotas->contains(fn (Cuota $c) => $c->estado() === 'vencida'),
                'cuotas' => $plan->cuotas->map(fn (Cuota $c) => [
                    'id' => $c->id,
                    'numero' => $c->numero,
                    'monto_pactado' => (float) $c->monto_pactado,
                    'fecha_vencimiento' => $c->fecha_vencimiento->toDateString(),
                    'monto_abonado' => (float) $c->monto_abonado,
                    'estado' => $c->estado(),
                ])->values(),
            ])
            ->values();
    }

    /**
     * Saldo real (SUM cargo-abono, nunca campo fijo), actividad y totales
     * otorgado/cobrado por cliente -- fuente unica reusada por cartera()
     * (listado paginado) y carteraExportar() (Excel), ningun calculo
     * duplicado entre ambos.
     */
    public function clientesConMetricasCartera()
    {
        $movimientos = MovimientoCuenta::orderBy('fecha')->get()->groupBy('cliente_id');

        return Cliente::with('usuarioResponsable:id,name,es_oculto')->get()->map(function (Cliente $c) use ($movimientos) {
            // la venta de contado (cargo + abono, neto 0) no entra a otorgado/cobrado ni al ultimo abono de la cartera
            $movs = $movimientos->get($c->id, collect())->where('es_contado', false);
            $totalOtorgado = (float) $movs->where('tipo', 'cargo')->sum('monto');
            $totalCobrado = (float) $movs->where('tipo', 'abono')->sum('monto');
            $saldo = $movs->sum(fn (MovimientoCuenta $m) => $m->tipo === 'cargo' ? (float) $m->monto : -(float) $m->monto);
            // un pago de contado no cuenta como "ultimo abono": no reinicia los dias sin abonar de la cartera
            $ultimoAbono = $movs->where('tipo', 'abono')->where('es_contado', false)->whereNotNull('fecha')->last();
            // referencia de atraso cuando nunca abono: una venta nueva no es un cliente atrasado
            $primerCargo = $movs->where('tipo', 'cargo')->whereNotNull('fecha')->first();

            return [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'cedula' => $c->cedula,
                'telefono' => $c->telefono,
                'saldoPendiente' => $saldo,
                'ultimoAbonoFecha' => $ultimoAbono?->fecha->toDateString(),
                'primerCargoFecha' => $primerCargo?->fecha->toDateString(),
                'diasDesdeUltimoAbono' => $ultimoAbono ? now()->startOfDay()->diffInDays($ultimoAbono->fecha, true) : null,
                'totalOtorgado' => $totalOtorgado,
                'totalCobrado' => $totalCobrado,
                'pctCobrado' => $totalOtorgado > 0 ? round(($totalCobrado / $totalOtorgado) * 100, 1) : null,
                // mismo criterio que Cartelera ("Atendido por"): un usuario oculto no se muestra
                'responsableId' => $c->usuario_responsable_id,
                'responsable' => ($c->usuarioResponsable && ! $c->usuarioResponsable->es_oculto) ? $c->usuarioResponsable->name : null,
            ];
        })
            // orden de severidad: sin abono nunca (null) primero, luego mas dias sin abonar
            ->sortByDesc(fn ($c) => $c['diasDesdeUltimoAbono'] ?? INF)
            ->values();
    }

    public function cartera(Request $request)
    {
        $q = $request->query('q');
        $filtroDias = $request->query('filtro_dias'); // reciente | sin_reciente | fria | nunca
        $montoMin = $request->query('monto_min');
        $montoMax = $request->query('monto_max');
        $responsable = $request->query('responsable') === 'sin_asignar' ? 'sin_asignar' : null;

        $clientes = $this->clientesConMetricasCartera();

        // el monto agregado ("Cartera activa") es sensible, mismo dato que ya
        // restringimos en KPI -- solo admin lo ve; no-admin ve un conteo operativo
        // (clientes con al menos un evento activo en Cartelera) en su lugar
        $esAdmin = (bool) auth()->user()?->es_admin;

        // busqueda y filtros de dias operan sobre la tabla paginada -- los
        // agregados (Cartera activa, Clientes con saldo) siempre reflejan el
        // universo completo, mismo patron que sinAsignarConSaldo en Clientes/Index
        $clientesFiltrados = $clientes
            // busqueda unica: mismo criterio que Cliente::scopeBuscar, sobre la coleccion ya calculada
            ->when($q, fn ($coll) => $coll->filter(fn ($c) => Cliente::coincideBusqueda($c, $q)))
            ->when($filtroDias === 'reciente', fn ($coll) => $coll->filter(fn ($c) => $c['diasDesdeUltimoAbono'] !== null && $c['diasDesdeUltimoAbono'] <= 30))
            ->when($filtroDias === 'sin_reciente', fn ($coll) => $coll->filter(fn ($c) => $c['diasDesdeUltimoAbono'] !== null && $c['diasDesdeUltimoAbono'] > 30 && $c['diasDesdeUltimoAbono'] <= 90))
            ->when($filtroDias === 'fria', fn ($coll) => $coll->filter(fn ($c) => $c['diasDesdeUltimoAbono'] !== null && $c['diasDesdeUltimoAbono'] > 90))
            ->when($filtroDias === 'nunca', fn ($coll) => $coll->filter(fn ($c) => $c['diasDesdeUltimoAbono'] === null))
            ->when(is_numeric($montoMin), fn ($coll) => $coll->filter(fn ($c) => $c['saldoPendiente'] >= (float) $montoMin))
            ->when(is_numeric($montoMax), fn ($coll) => $coll->filter(fn ($c) => $c['saldoPendiente'] <= (float) $montoMax))
            ->when($responsable === 'sin_asignar', fn ($coll) => $coll->filter(fn ($c) => $c['responsableId'] === null))
            ->values();

        $page = (int) $request->query('page', 1);
        $porPagina = 25;
        $paginador = new LengthAwarePaginator(
            $clientesFiltrados->forPage($page, $porPagina)->values(),
            $clientesFiltrados->count(),
            $porPagina,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return Inertia::render('Cartera/Index', [
            'clientes' => $paginador->toArray(),
            'esAdmin' => $esAdmin,
            'q' => $q,
            'filtroDias' => $filtroDias,
            'montoMin' => $montoMin,
            'montoMax' => $montoMax,
            'responsable' => $responsable,
            // asignar responsable en lote: solo admin (la ruta tambien va bajo el middleware es_admin)
            'usuarios' => $esAdmin ? User::where('es_oculto', false)->where('activo', true)->orderBy('name')->get(['id', 'name']) : [],
            'totalCarteraActiva' => $esAdmin ? (float) $clientes->sum('saldoPendiente') : null,
            // definicion unica (Cliente::scopeConSaldo), la misma cifra que Home
            'clientesConSaldo' => Cliente::conSaldo()->count(),
            'clientesRequierenSeguimiento' => $esAdmin
                ? null
                : (new CarteleraController())->calcularEventos()->pluck('cliente_id')->unique()->count(),
        ]);
    }

    // texto libre (nombre, telefono) escrito sin sanitizar en una celda es
    // CSV/Excel formula injection: si empieza con =, +, -, @, tab o CR,
    // Excel/Sheets lo interpreta como formula al abrir. telefono en este
    // sistema SIEMPRE empieza con '+' (formato +58..., ver regex de
    // validacion en store()), asi que esto aplica a el 100% de las veces,
    // no es un caso raro
    private function celdaTextoSeguro($valor): string
    {
        $texto = (string) $valor;

        return preg_match('/^[=+\-@\t\r]/', $texto) ? "'".$texto : $texto;
    }

    /**
     * Clientes que comparten telefono (telefono no vacio, HAVING COUNT > 1),
     * con numero de movimientos y actividad post-import -- misma logica SQL
     * validada manualmente hoy para los casos reales conocidos. Solo lectura,
     * no fusiona ni modifica nada.
     */
    private function clientesConTelefonoDuplicado()
    {
        $telefonosDuplicados = Cliente::query()
            ->whereNotNull('telefono')
            ->where('telefono', '!=', '')
            ->groupBy('telefono')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('telefono');

        $movimientos = MovimientoCuenta::orderBy('created_at')->get()->groupBy('cliente_id');

        return Cliente::whereIn('telefono', $telefonosDuplicados)
            ->orderBy('telefono')
            ->get()
            ->map(function (Cliente $c) use ($movimientos) {
                $movs = $movimientos->get($c->id, collect());
                $primero = $movs->first()?->created_at;
                $ultimo = $movs->last()?->created_at;

                return [
                    'telefono' => $c->telefono,
                    'nombre' => $c->nombre,
                    'fechaCreacion' => $c->created_at,
                    'numMovimientos' => $movs->count(),
                    'primerMovimiento' => $primero,
                    'ultimoMovimiento' => $ultimo,
                    // SI = actividad real despues de la carga inicial, NO = todos
                    // los movimientos caen en el mismo instante (volcado crudo
                    // sin tocar) -- mismo criterio usado manualmente hoy
                    'actividadPostImport' => ($primero && $ultimo && ! $ultimo->equalTo($primero)) ? 'SI' : 'NO',
                ];
            });
    }

    /**
     * Herramienta de triage retirada el 2026-10-01 tras decision de negocio
     * sobre cartera en revision -- sin ruta activa (ver routes/web.php),
     * metodo y vista (CuentasEnRevision/Index.vue) quedan sin borrar.
     */
    // los 4 valores validos de estado_revision, ver migracion
    // 2026_10_01_120000_add_estado_revision_to_clientes
    private const ESTADOS_REVISION = ['pendiente', 'verificado', 'posible_fusion', 'recomendado_descartar'];

    public function cuentasEnRevision(Request $request)
    {
        $filtroEstado = $request->query('estado_revision');

        $todos = MovimientoCuenta::orderBy('fecha')->get();
        $porCliente = $todos->groupBy('cliente_id');
        $saldoDe = fn ($movs) => (float) $movs->sum(fn (MovimientoCuenta $m) => match ($m->tipo) {
            'cargo' => (float) $m->monto,
            'abono', 'ajuste_devolucion' => -(float) $m->monto,
            default => 0,
        });

        $cuentas = Cliente::onlyTrashed()->with('revisadoPor:id,name')->get()
            ->map(fn (Cliente $c) => [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'saldo' => round($saldoDe($porCliente->get($c->id, collect())), 2),
                'deletedAt' => $c->deleted_at->toDateString(),
                // "duplicado activo" = existe un cliente NO borrado con el mismo
                // telefono (Cliente::where sin withTrashed respeta el scope
                // default, solo mira activos)
                'coincideDuplicado' => (bool) ($c->telefono && Cliente::where('telefono', $c->telefono)->exists()),
                'estadoRevision' => $c->estado_revision,
                'revisadoPor' => $c->revisadoPor?->name,
                'revisadoEn' => $c->revisado_en?->format('Y-m-d H:i'),
            ])
            ->when($filtroEstado, fn ($coll) => $coll->filter(fn (array $c) => $c['estadoRevision'] === $filtroEstado))
            ->sortByDesc('saldo')
            ->values();

        return Inertia::render('CuentasEnRevision/Index', [
            'cuentas' => $cuentas,
            'totalSaldo' => $cuentas->sum('saldo'),
            'filtroEstado' => $filtroEstado,
            'estadosRevision' => self::ESTADOS_REVISION,
        ]);
    }

    // TEMPORAL -- ver cuentasEnRevision() arriba. Update minimo: SOLO
    // estado_revision + revisado_por + revisado_en -- nunca restore(),
    // forceDelete() ni movimientos_cuenta nuevos. Ejecutar algo real sobre
    // la cuenta (reactivar, fusionar, eliminar definitivo) se hace en una
    // tarea aparte, con aprobacion explicita
    public function actualizarEstadoRevision(Request $request, int $id)
    {
        $validated = $request->validate([
            'estado_revision' => ['required', 'in:'.implode(',', self::ESTADOS_REVISION)],
        ]);

        $cliente = Cliente::onlyTrashed()->findOrFail($id);

        $cliente->update([
            'estado_revision' => $validated['estado_revision'],
            'revisado_por' => $request->user()->id,
            'revisado_en' => now(),
        ]);

        return redirect()->route('cuentas-en-revision');
    }

    // Herramienta de triage retirada el 2026-10-01 tras decision de negocio
    // sobre cartera en revision -- metodo sin caller activo, ver show()
    private function registroRetiradoMismoTelefono(Cliente $cliente): ?array
    {
        if (! $cliente->telefono) {
            return null;
        }

        $retirado = Cliente::onlyTrashed()->where('telefono', $cliente->telefono)->first();

        if (! $retirado) {
            return null;
        }

        $saldoDe = fn ($movs) => (float) $movs->sum(fn (MovimientoCuenta $m) => match ($m->tipo) {
            'cargo' => (float) $m->monto,
            'abono', 'ajuste_devolucion' => -(float) $m->monto,
            default => 0,
        });

        return [
            'saldo' => round($saldoDe(MovimientoCuenta::where('cliente_id', $retirado->id)->get()), 2),
            'deletedAt' => $retirado->deleted_at->toDateString(),
            'estadoRevision' => $retirado->estado_revision,
        ];
    }

    // guard real a nivel de ruta ya aplicado (middleware es_admin, ver
    // routes/web.php) -- este metodo no vuelve a chequear es_admin porque
    // si la ruta no estuviera protegida, el bug seria el middleware faltante,
    // no una validacion redundante aqui
    public function carteraExportar(Request $request)
    {
        $montoMin = $request->query('monto_min');
        $montoMax = $request->query('monto_max');

        $clientes = $this->clientesConMetricasCartera()
            ->when(is_numeric($montoMin), fn ($coll) => $coll->filter(fn ($c) => $c['saldoPendiente'] >= (float) $montoMin))
            ->when(is_numeric($montoMax), fn ($coll) => $coll->filter(fn ($c) => $c['saldoPendiente'] <= (float) $montoMax))
            ->values();

        $spreadsheet = new Spreadsheet();

        // ---- Hoja 1: Cartera ----
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Cartera');
        // setCellValue() celda por celda, no fromArray() con nullValue=null --
        // fromArray trata cualquier valor "==" a nullValue como vacio, y en PHP
        // 0.0 == null es true (igualdad floja), asi que un totalCobrado real de
        // $0 se perdia como celda vacia en vez de escribirse como 0
        foreach (['A' => 'Cliente', 'B' => 'Telefono', 'C' => 'Saldo pendiente', 'D' => 'Ultimo abono', 'E' => 'Dias sin abonar', 'F' => 'Total otorgado', 'G' => 'Total cobrado', 'H' => '% cobrado'] as $col => $titulo) {
            $sheet->setCellValue($col.'1', $titulo);
        }

        $fila = 2;
        foreach ($clientes as $c) {
            // saldo $0.00 -- ya corregido en sprint anterior para no mostrar un
            // numero de dias falso; aqui el export refleja lo mismo con texto
            // explicito en vez de un entero sin sentido
            $diasCelda = $c['saldoPendiente'] <= 0
                ? 'Sin saldo pendiente'
                : ($c['diasDesdeUltimoAbono'] !== null ? (int) $c['diasDesdeUltimoAbono'] : 'Nunca abono');

            $sheet->setCellValueExplicit('A'.$fila, $this->celdaTextoSeguro($c['nombre']), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.$fila, $this->celdaTextoSeguro($c['telefono'] ?? ''), DataType::TYPE_STRING);
            // round() antes de escribir -- el valor subyacente de la celda debe
            // quedar en 2 decimales exactos, no solo el formato visual de Excel
            // (floats de PHP arrastran imprecision binaria, ej. 5449.98999999999978)
            $sheet->setCellValue('C'.$fila, round($c['saldoPendiente'], 2));
            $sheet->setCellValue('D'.$fila, $c['ultimoAbonoFecha'] ?? 'Nunca');
            $sheet->setCellValue('E'.$fila, $diasCelda);
            $sheet->setCellValue('F'.$fila, round($c['totalOtorgado'], 2));
            $sheet->setCellValue('G'.$fila, round($c['totalCobrado'], 2));
            $sheet->setCellValue('H'.$fila, $c['pctCobrado'] !== null ? $c['pctCobrado'].'%' : '-');
            $fila++;
        }

        foreach (range('A', 'H') as $columna) {
            $sheet->getColumnDimension($columna)->setAutoSize(true);
        }

        // ---- Hoja 2: Posibles duplicados ----
        $duplicados = $this->clientesConTelefonoDuplicado();
        $sheetDuplicados = $spreadsheet->createSheet();
        $sheetDuplicados->setTitle('Posibles duplicados');
        foreach (['A' => 'Telefono', 'B' => 'Cliente', 'C' => 'Fecha creacion', 'D' => 'Num. movimientos', 'E' => 'Primer movimiento', 'F' => 'Ultimo movimiento', 'G' => 'Actividad post-import'] as $col => $titulo) {
            $sheetDuplicados->setCellValue($col.'1', $titulo);
        }

        $filaDup = 2;
        foreach ($duplicados as $d) {
            $sheetDuplicados->setCellValueExplicit('A'.$filaDup, $this->celdaTextoSeguro($d['telefono']), DataType::TYPE_STRING);
            $sheetDuplicados->setCellValueExplicit('B'.$filaDup, $this->celdaTextoSeguro($d['nombre']), DataType::TYPE_STRING);
            $sheetDuplicados->setCellValue('C'.$filaDup, $d['fechaCreacion']->format('Y-m-d H:i:s'));
            $sheetDuplicados->setCellValue('D'.$filaDup, $d['numMovimientos']);
            $sheetDuplicados->setCellValue('E'.$filaDup, $d['primerMovimiento']?->format('Y-m-d H:i:s') ?? '-');
            $sheetDuplicados->setCellValue('F'.$filaDup, $d['ultimoMovimiento']?->format('Y-m-d H:i:s') ?? '-');
            $sheetDuplicados->setCellValue('G'.$filaDup, $d['actividadPostImport']);
            $filaDup++;
        }

        foreach (range('A', 'G') as $columna) {
            $sheetDuplicados->getColumnDimension($columna)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        $writer = new Xlsx($spreadsheet);
        $nombreArchivo = 'cartera-'.now()->format('Ymd-His').'.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $nombreArchivo, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }

    public function store(Request $request)
    {
        self::normalizarCedulaDelRequest($request);
        self::normalizarTelefonosDelRequest($request);
        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:20', 'regex:/^\+[1-9]\d{6,14}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'cedula' => ['nullable', 'string', 'max:20', self::validarFormatoCedula()],
            'direccion' => ['nullable', 'string'],
            'notas' => ['nullable', 'string'],
            'contacto_alterno_nombre' => ['nullable', 'string', 'max:255'],
            'contacto_alterno_telefono' => ['nullable', 'string', 'max:20', 'regex:/^\+[1-9]\d{6,14}$/'],
        ], [
            'nombre.required' => 'nombre requerido',
            'telefono.regex' => 'telefono invalido, selecciona el pais y completa el numero',
            'email.email' => 'email invalido',
            'nombre.max' => 'nombre demasiado largo',
            'telefono.max' => 'telefono demasiado largo',
            'email.max' => 'email demasiado largo',
            'cedula.max' => 'cedula demasiado larga',
            'contacto_alterno_nombre.max' => 'nombre de contacto alterno demasiado largo',
            'contacto_alterno_telefono.regex' => 'telefono de contacto alterno invalido, selecciona el pais y completa el numero',
            'contacto_alterno_telefono.max' => 'telefono de contacto alterno demasiado largo',
        ]);

        $validated['nombre'] = mb_strtoupper($validated['nombre'], 'UTF-8');

        $cliente = Cliente::create($validated);

        return redirect()->route('clientes.show', $cliente->id);
    }

    // version liviana de store() para crear un cliente sin salir de un flujo
    // que no es la ficha de cliente (ej. "Crear cliente nuevo" dentro del
    // buscador de Nuevo ticket en Taller) -- responde JSON en vez de redirigir
    public function storeRapido(Request $request)
    {
        self::normalizarTelefonosDelRequest($request);
        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:20', 'regex:/^\+[1-9]\d{6,14}$/'],
        ], [
            'nombre.required' => 'nombre requerido',
            'telefono.regex' => 'telefono invalido, selecciona el pais y completa el numero',
        ]);

        $validated['nombre'] = mb_strtoupper($validated['nombre'], 'UTF-8');

        $cliente = Cliente::create($validated);

        return response()->json(['id' => $cliente->id, 'nombre' => $cliente->nombre, 'telefono' => $cliente->telefono]);
    }

    public function update(Request $request, Cliente $cliente)
    {
        self::normalizarCedulaDelRequest($request);
        self::normalizarTelefonosDelRequest($request);
        $validated = $request->validate(self::reglasEdicion(), self::mensajesEdicion());

        $validated['nombre'] = mb_strtoupper($validated['nombre'], 'UTF-8');

        $cliente->update($validated);

        // vuelve a donde se disparo la edicion (listado o ficha individual),
        // nunca fuerza salir de la ficha al guardar
        return redirect()->back();
    }

    // Reglas y mensajes de la edicion de un cliente: fuente unica, tambien las usa Etiquetas al guardar en la ficha
    public static function reglasEdicion(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:20', 'regex:/^\+[1-9]\d{6,14}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'cedula' => ['nullable', 'string', 'max:20', self::validarFormatoCedula()],
            'direccion' => ['nullable', 'string'],
            'notas' => ['nullable', 'string'],
            'contacto_alterno_nombre' => ['nullable', 'string', 'max:255'],
            'contacto_alterno_telefono' => ['nullable', 'string', 'max:20', 'regex:/^\+[1-9]\d{6,14}$/'],
        ];
    }

    public static function mensajesEdicion(): array
    {
        return [
            'nombre.required' => 'nombre requerido',
            'telefono.regex' => 'telefono invalido, selecciona el pais y completa el numero',
            'email.email' => 'email invalido',
            'nombre.max' => 'nombre demasiado largo',
            'telefono.max' => 'telefono demasiado largo',
            'email.max' => 'email demasiado largo',
            'cedula.max' => 'cedula demasiado larga',
            'contacto_alterno_nombre.max' => 'nombre de contacto alterno demasiado largo',
            'contacto_alterno_telefono.regex' => 'telefono de contacto alterno invalido, selecciona el pais y completa el numero',
            'contacto_alterno_telefono.max' => 'telefono de contacto alterno demasiado largo',
        ];
    }

    // Lo que se escribe con puntos, guiones o V-/E-/J- se guarda en la forma canonica (Cliente::normalizarCedula).
    // Si no se puede leer, el valor queda tal cual y la validacion muestra su mensaje.
    public static function normalizarCedulaDelRequest(Request $request): void
    {
        if ($request->filled('cedula')) {
            $canonica = Cliente::normalizarCedula($request->input('cedula'));
            if ($canonica !== null) {
                $request->merge(['cedula' => $canonica]);
            }
        }
    }

    // Telefono y telefono del contacto alterno se guardan en E.164 (Cliente::normalizarTelefono): "0414-123.45.67"
    // queda "+584141234567". Si no se puede leer, el valor queda tal cual y la validacion muestra su mensaje.
    public static function normalizarTelefonosDelRequest(Request $request): void
    {
        foreach (['telefono', 'contacto_alterno_telefono'] as $campo) {
            if ($request->filled($campo)) {
                $canonico = Cliente::normalizarTelefono($request->input($campo));
                if ($canonico !== null) {
                    $request->merge([$campo => $canonico]);
                }
            }
        }
    }

    public static function validarFormatoCedula(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            // juridico (J), gobierno (G), pasaporte (P) o comunal (C): letra + digitos
            if (preg_match('/^[JGPC]\d{5,10}$/', $value)) {
                return;
            }

            if (str_contains($value, '.') || str_contains($value, ' ')) {
                $fail('La cedula no debe contener puntos ni espacios.');

                return;
            }

            if (! ctype_digit($value)) {
                $fail('La cedula solo debe contener numeros, o J/G/P/C seguido de numeros si es un RIF.');

                return;
            }

            if ($value[0] === '0') {
                $fail('La cedula no debe empezar con cero.');
            }
        };
    }

    public function buscarEnEventos(Cliente $cliente)
    {
        $match = Prospecto200k::buscarMatchParaCliente($cliente);
        $prospecto = $match['prospecto'] ?? null;

        return response()->json([
            'prospecto' => $prospecto ? [
                'id' => $prospecto->id,
                'nombre' => $prospecto->nombre,
                'ci' => $prospecto->ci,
                'telefono' => $prospecto->telefono,
                'correo' => $prospecto->correo,
                'lote' => $prospecto->lote,
                // seguro (misma cedula) | posible (sugerencia: verificar antes de fusionar), con el motivo
                'nivel' => $match['nivel'],
                'motivo' => $match['motivo'],
            ] : null,
        ]);
    }

    public function fusionarProspecto(Request $request, Cliente $cliente)
    {
        $validated = $request->validate([
            'prospecto_id' => ['required', 'exists:prospectos_200k,id'],
            'campos' => ['required', 'array'],
            'campos.*' => ['in:nombre,ci,telefono,correo'],
        ]);

        $prospecto = Prospecto200k::where('id', $validated['prospecto_id'])->where('estado', 'pendiente')->firstOrFail();

        // mapa campo del prospecto -> columna del cliente, solo los que el
        // usuario marco explicitamente "usar valor de Eventos"
        $mapaColumnas = ['nombre' => 'nombre', 'ci' => 'cedula', 'telefono' => 'telefono', 'correo' => 'email'];
        $updates = [];
        foreach ($validated['campos'] as $campo) {
            $updates[$mapaColumnas[$campo]] = $prospecto->{$campo};
        }

        // transaccion: si el update del cliente falla, el prospecto no debe
        // quedar marcado fusionado (ver bug 2026-09-17 -- cliente 4 quedo con
        // cedula vacia pese a prospecto marcado fusionado)
        DB::transaction(function () use ($cliente, $updates, $prospecto) {
            if ($updates !== []) {
                $cliente->update($updates);
            }

            $prospecto->update(['estado' => 'fusionado', 'cliente_id' => $cliente->id]);
        });

        return redirect()->back();
    }

    public function descartarProspecto(Request $request, Cliente $cliente)
    {
        $validated = $request->validate([
            'prospecto_id' => ['required', 'exists:prospectos_200k,id'],
        ]);

        ProspectoDescarte::firstOrCreate([
            'cliente_id' => $cliente->id,
            'prospecto_id' => $validated['prospecto_id'],
        ]);

        return redirect()->back();
    }

    public function destroy(Cliente $cliente)
    {
        $cliente->delete();

        return redirect()->route('clientes.index');
    }
}
