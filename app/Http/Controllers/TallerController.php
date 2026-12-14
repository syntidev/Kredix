<?php

namespace App\Http\Controllers;

use App\Models\Configuracion;
use App\Models\ConfiguracionPdf;
use App\Models\MovimientoCuenta;
use App\Models\TicketRepuesto;
use App\Models\TicketTaller;
use App\Models\User;
use App\Jobs\RedactarInforme;
use App\Services\ImagenUploadService;
use App\Services\Taller\FechaCompromiso;
use App\Services\Taller\Funciones;
use App\Services\Taller\InformeRevision;
use App\Services\Taller\AjustesTaller;
use App\Services\Taller\BicisTaller;
use App\Services\Taller\PlantillasWhatsapp;
use App\Services\Taller\PresupuestoWhatsapp;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class TallerController extends Controller
{
    public function __construct(private ImagenUploadService $imagenUploadService, private InformeRevision $informeRevision)
    {
    }

    private function fotosUrls(TicketTaller $ticket, string $coleccion): array
    {
        return $ticket->getMedia($coleccion)->map(fn ($media) => [
            'id' => $media->id,
            'url' => $media->getUrl(),
            'thumb_url' => $media->getUrl('thumb'),
        ])->all();
    }

    // $saldos: clienteId => saldo de la cuenta (MovimientoCuenta::saldosPendientes), calculado en lote por quien llama
    private function ticketResumen(TicketTaller $ticket, array $saldos = []): array
    {
        return [
            'id' => $ticket->id,
            'fecha' => $ticket->created_at->format('Y-m-d'),
            'tipo' => $ticket->tipo,
            'cliente' => $ticket->cliente?->nombre,
            'bici_marca_modelo' => $ticket->bici_marca_modelo,
            'categoria_bici' => $ticket->categoria_bici,
            'talla_rin' => $ticket->talla_rin,
            'es_electrica' => $ticket->es_electrica,
            'tipo_servicio' => $ticket->tipo_servicio,
            'mecanico' => $ticket->mecanico?->name,
            'registrado_por' => $ticket->registradoPor?->name,
            'estado' => $ticket->estado,
            'incluye_armado' => $ticket->incluye_armado,
            // etiqueta y grupo se calculan al mostrar (nunca se guardan)
            'compromiso' => FechaCompromiso::datos($ticket->fecha_compromiso, $ticket->estado),
            // null en trabajo de la tienda: para esos tickets no viaja ninguna cifra
            'total' => $ticket->totalVisible(),
            'etiqueta_total' => $ticket->etiquetaTotal(),
            'cobro' => $this->cobroDe($ticket, $saldos),
            'trabajado_en' => $ticket->estado === 'en_proceso' ? $ticket->trabajado_en?->format('Y-m-d') : null,
            // mismas clases que el detalle del KPI (ComisionesTaller)
            'de_la_tienda' => $ticket->comisionable === false,
            'cortesia' => $ticket->comisionable !== false && ! $ticket->esTrabajoTienda() && $ticket->monto_servicio !== null && (float) $ticket->monto_servicio + (float) $ticket->monto_armado === 0.0,
        ];
    }

    // Estado de cobro de un ticket atendido: pagado en el taller, o A CUENTA con el saldo de la CUENTA del cliente
    // (mismo calculo de la ficha): por_cobrar mientras debe algo, cobrado cuando llega a 0. null si no aplica.
    private function cobroDe(TicketTaller $ticket, array $saldos): ?array
    {
        if ($ticket->estado !== 'atendido' || $ticket->esTrabajoTienda()) {
            return null;
        }
        if ($ticket->pagado_en_taller) {
            return ['estado' => 'pagado', 'saldo' => 0.0];
        }
        if ($ticket->movimiento_cuenta_id === null || $ticket->cliente_id === null) {
            return null;
        }
        $saldo = round($saldos[$ticket->cliente_id] ?? 0.0, 2);

        return ['estado' => $saldo > 0 ? 'por_cobrar' : 'cobrado', 'saldo' => $saldo];
    }

    // selector de mecanico: solo rol_taller, mas el mecanico actual del ticket
    // aunque no lo sea (tickets viejos) para que no se pierda al editar
    private function mecanicosOpciones(?int $mecanicoActualId = null)
    {
        return User::where(fn ($q) => $q->where('rol_taller', true)->where('es_oculto', false))
            ->when($mecanicoActualId, fn ($q) => $q->orWhere('id', $mecanicoActualId))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    // fuente unica de etiquetas para las pantallas (A4): las .vue no las repiten
    private function etiquetas(): array
    {
        return ['paquetes' => config('taller.paquetes_etiqueta'), 'categorias' => config('taller.categorias')];
    }

    public function index(Request $request)
    {
        $estado = $request->query('estado');
        $rango = $request->query('rango');
        $tipoServicio = $request->query('tipo_servicio');
        $porCobrar = $request->boolean('por_cobrar');

        // rango libre por fecha de ingreso (created_at, igual que los chips); un chip de periodo lo anula
        $validador = Validator::make($request->query(), [
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('desde'), 'after_or_equal:desde')],
        ], [
            'date_format' => 'Fecha no válida.',
            'hasta.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.',
        ]);
        $errorFechas = $validador->fails() ? $validador->errors()->first() : null;
        [$desde, $hasta] = $errorFechas || in_array($rango, ['hoy', 'esta_semana', 'este_mes'], true)
            ? [null, null]
            : [$request->query('desde'), $request->query('hasta')];

        $tickets = TicketTaller::query()
            ->with(['cliente:id,nombre', 'mecanico:id,name', 'registradoPor:id,name', 'repuestos'])
            ->when(in_array($estado, ['en_proceso', 'atendido'], true), fn ($query) => $query->where('estado', $estado))
            ->when($rango === 'hoy', fn ($query) => $query->whereDate('created_at', today()))
            ->when($rango === 'esta_semana', fn ($query) => $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]))
            ->when($rango === 'este_mes', fn ($query) => $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]))
            // whereDate: ambos bordes inclusivos (hasta las 23:59:59), en la zona de la app
            ->when($desde, fn ($query) => $query->whereDate('created_at', '>=', $desde))
            ->when($hasta, fn ($query) => $query->whereDate('created_at', '<=', $hasta))
            // atendidos A CUENTA cuyo cliente aun debe algo: un solo subselect con la misma formula del saldo
            ->when($porCobrar, fn ($query) => $query->where('estado', 'atendido')->where('pagado_en_taller', false)->whereNotNull('movimiento_cuenta_id')
                ->whereIn('cliente_id', fn ($sub) => $sub->select('cliente_id')->from('movimientos_cuenta')->whereNull('deleted_at')
                    ->groupBy('cliente_id')->havingRaw("SUM(CASE tipo WHEN 'cargo' THEN monto WHEN 'abono' THEN -monto WHEN 'ajuste_devolucion' THEN -monto ELSE 0 END) > 0")))
            ->when($tipoServicio === 'vip', fn ($query) => $query->where('tipo_servicio', 'vip'))
            ->when($tipoServicio === 'normal', fn ($query) => $query->where(fn ($q) => $q->whereNull('tipo_servicio')->orWhere('tipo_servicio', '!=', 'vip')))
            // en proceso arriba por fecha de compromiso (sin fecha al final); los atendidos
            // conservan su orden, con desempate por id -- tickets reales comparten el mismo
            // created_at exacto (al segundo), sin este desempate el orden entre ellos queda
            // indefinido y "Siguiente" en show() no puede navegarlos de forma consistente
            ->tap(fn ($query) => FechaCompromiso::ordenarListado($query))
            ->paginate(20)
            ->withQueryString();

        $saldos = MovimientoCuenta::saldosPendientes($tickets->getCollection()
            ->filter(fn ($t) => $t->estado === 'atendido' && ! $t->pagado_en_taller && $t->movimiento_cuenta_id !== null && $t->cliente_id !== null)
            ->pluck('cliente_id')->unique()->values()->all());
        $tickets->getCollection()->transform(fn ($ticket) => $this->ticketResumen($ticket, $saldos));

        // la lista "Mis tickets" del tecnico existe para llegar a la Revision: apagada, no hay lista aparte
        $misTickets = $request->user()->rol_taller && Funciones::revisionTecnica()
            ? TicketTaller::with(['cliente:id,nombre', 'mecanico:id,name', 'registradoPor:id,name', 'repuestos'])
                ->where('mecanico_id', $request->user()->id)
                ->where('estado', 'en_proceso')
                ->tap(fn ($query) => FechaCompromiso::ordenarEnProceso($query))
                ->get()
                ->map(fn ($ticket) => $this->ticketResumen($ticket))
            : null;

        return Inertia::render('Taller/Index', [
            'etiquetas' => $this->etiquetas(),
            'misTickets' => $misTickets,
            'tickets' => $tickets,
            'estado' => $estado,
            'rango' => $rango,
            // se devuelven tal como llegaron para que el formulario muestre lo que hay que corregir
            'desde' => is_string($request->query('desde')) && ! in_array($rango, ['hoy', 'esta_semana', 'este_mes'], true) ? $request->query('desde') : null,
            'hasta' => is_string($request->query('hasta')) && ! in_array($rango, ['hoy', 'esta_semana', 'este_mes'], true) ? $request->query('hasta') : null,
            'errorFechas' => $errorFechas,
            'tipoServicio' => $tipoServicio,
            'porCobrar' => $porCobrar,
            'contadoresCompromiso' => FechaCompromiso::contadores(),
            'gruposCompromiso' => FechaCompromiso::GRUPOS,
        ]);
    }

    // vista Blade standalone (no Inertia) para imprimir en papel y dejar en
    // el taller -- espejo de respaldo para el mecanico que no usa el sistema
    // digital, siempre en_proceso (tickets abiertos), sin paginar
    public function bitacoraImprimir(Request $request)
    {
        $rango = $request->query('rango');

        $tickets = TicketTaller::query()
            ->with(['cliente:id,nombre', 'mecanico:id,name', 'repuestos'])
            ->where('estado', 'en_proceso')
            ->when($rango === 'hoy', fn ($query) => $query->whereDate('created_at', today()))
            ->when($rango === 'esta_semana', fn ($query) => $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]))
            ->when($rango === 'este_mes', fn ($query) => $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]))
            ->tap(fn ($query) => FechaCompromiso::ordenarEnProceso($query))
            ->get();

        return view('taller.bitacora-imprimir', [
            'tickets' => $tickets,
            'grupos' => FechaCompromiso::GRUPOS,
            'fechaImpresion' => now()->format('d/m/Y H:i'),
        ]);
    }

    // PDF de atencion del ticket, mismo layout/patron que
    // ClienteController::estadoCuenta() (encabezado, folio en el footer via
    // canvas, headers no-cache -- misma razon: la ruta termina en .pdf y
    // Cloudflare/el navegador la tratarian como archivo estatico cacheable
    // si no fuera por estos headers, pero cada respuesta es especifica de
    // ESTE ticket)
    public function pdfAtencion(Request $request, TicketTaller $ticket)
    {
        $ticket->load(['cliente:id,nombre,telefono', 'mecanico:id,name', 'registradoPor:id,name', 'revisadoPor:id,name', 'repuestos']);

        // 'print' (1200px, sin recorte) en vez de 'thumb' (200x200 recortado a
        // cuadrado) -- 'thumb' se ve pixelado al estirarse en el reporte.
        // Fallback al original si 'print' aun no existe (fotos subidas antes
        // de agregar esta conversion, mientras no se regeneren). El layout
        // (ancho % por foto, orientacion) se calcula aqui en PHP -- la vista
        // solo pinta el % ya resuelto, no decide nada (sin flexbox/grid,
        // DomPDF no lo soporta)
        $construirFotos = function (string $coleccion) use ($ticket) {
            $medias = $ticket->getMedia($coleccion);
            $total = $medias->count();

            return $medias->map(function (Media $media) use ($total) {
                $ruta = $media->hasGeneratedConversion('print') && file_exists($media->getPath('print'))
                    ? $media->getPath('print')
                    : $media->getPath();

                if (! file_exists($ruta)) {
                    return null;
                }

                $dimensiones = getimagesize($ruta);
                $esVertical = $dimensiones && $dimensiones[1] > $dimensiones[0];

                // 1 foto: el ancho va en la IMG (centrada dentro de una celda
                // de 100%) -- vertical ocupa menos ancho relativo porque ya
                // gana alto; horizontal aprovecha mas ancho.
                // 2/3 fotos: el ancho va en la TD (columnas reales lado a
                // lado), la IMG llena el 100% de su celda. % exprimido al
                // maximo contra el gap real (ver $gapPadding mas abajo) --
                // antes 31.5%/48% dejaban margen de sobra sin ganancia
                // perceptible de tamano (bug real, confirmado por Carlos con
                // el ticket #7: 31.5% calculado es casi igual al 33% fijo de
                // antes del fix)
                [$tdAnchoPct, $imgAnchoPct] = match (true) {
                    $total <= 1 => [100, $esVertical ? 60 : 85],
                    $total === 2 => [49.5, 100],
                    default => [32.7, 100],
                };

                return [
                    'src' => 'data:'.$media->mime_type.';base64,'.base64_encode(file_get_contents($ruta)),
                    'tdAnchoPct' => $tdAnchoPct,
                    'imgAnchoPct' => $imgAnchoPct,
                ];
            })->filter()->values();
        };

        $fotosEntrada = $construirFotos('entrada');
        $fotosSalida = $construirFotos('salida');
        // columnas por seccion: 1 foto -> 1 col, 2 -> 2, 3+ -> 3 (maximo 3 por
        // fila, el resto envuelve a filas adicionales del mismo ancho)
        $columnasEntrada = min($fotosEntrada->count(), 3);
        $columnasSalida = min($fotosSalida->count(), 3);
        // alto maximo por seccion -- subido respecto al primer intento (el
        // techo anterior era conservador y no dejaba ganar alto real, solo
        // ancho). Probado contra el caso extremo visto en produccion
        // (retrato 1200x2598) + el ticket #7 real (3 entrada + 1 salida) sin
        // volver a romper la paginacion de 2 paginas
        $alturaMaxima = fn (int $total) => match (true) {
            $total <= 1 => 460,
            $total === 2 => 380,
            default => 340,
        };
        $alturaEntrada = $alturaMaxima($fotosEntrada->count());
        $alturaSalida = $alturaMaxima($fotosSalida->count());
        // gap entre columnas reducido al minimo visualmente aceptable (antes
        // 12px/10px) -- 4px real entre columnas en los dos casos (2px de
        // padding por lado), libera ancho real para las fotos en vez de
        // quedar como margen muerto
        $gapPadding = fn (int $total) => match (true) {
            $total === 2 => 2,
            $total >= 3 => 2,
            default => 0,
        };
        $padEntrada = $gapPadding($fotosEntrada->count());
        $padSalida = $gapPadding($fotosSalida->count());

        $logoHost = Configuracion::logoHost();
        $logoMedia = $logoHost->getFirstMedia('logo_empresa');
        $logoBase64 = $logoMedia && file_exists($logoMedia->getPath())
            ? 'data:'.$logoMedia->mime_type.';base64,'.base64_encode(file_get_contents($logoMedia->getPath()))
            : null;

        $mostrarBanners = (bool) ConfiguracionPdf::instancia()->mostrar_banners_en_taller;

        // vista previa: el PDF real con el texto en borrador, marcado BORRADOR
        $vistaPrevia = $request->boolean('vista_previa');

        $pdf = Pdf::loadView('pdf.taller-atencion', [
            'ticket' => $ticket,
            // compuerta: solo texto aprobado y al dia con la revision (salvo vista previa)
            // la vista previa muestra lo que hay en el cuadro, aunque aun no se haya guardado
            'textoCliente' => $vistaPrevia
                ? Str::limit((string) ($request->input('texto') ?: $ticket->trabajo_realizado), 2000, '')
                : $ticket->textoClienteImprimible(),
            'vistaPrevia' => $vistaPrevia,
            'paquetesEtiqueta' => config('taller.paquetes_etiqueta'),
            'categorias' => config('taller.categorias'),
            // revision apagada: el PDF sale sin "Revision tecnica", "Recomendaciones" ni "Revisado por"
            'revision' => Funciones::revisionTecnica() && InformeRevision::tieneContenido($ticket->revision_tecnica) ? InformeRevision::resumen($ticket->revision_tecnica) : null,
            'fotosEntrada' => $fotosEntrada,
            'fotosSalida' => $fotosSalida,
            'columnasEntrada' => $columnasEntrada,
            'columnasSalida' => $columnasSalida,
            'alturaEntrada' => $alturaEntrada,
            'alturaSalida' => $alturaSalida,
            'padEntrada' => $padEntrada,
            'padSalida' => $padSalida,
            // mismos banners en el flujo del documento que el estado de cuenta:
            // el superior abre la pagina 1, el inferior cierra la ultima
            'bannerSuperiorBase64' => $mostrarBanners ? ConfiguracionPdf::bannerBase64('banner_superior') : null,
            'bannerInferiorBase64' => $mostrarBanners ? ConfiguracionPdf::bannerBase64('banner_inferior') : null,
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

        $nombreArchivo = 'ticket-'.$ticket->id.'-'.Str::slug($ticket->bici_marca_modelo).'.pdf';

        // folio puramente visual, nunca se persiste -- mismo criterio que
        // estado-cuenta (no es identificador de negocio)
        $folio = 'KRX-TALLER-'.$ticket->id.'-'.now()->format('YmdHis');
        $fechaGeneracion = now()->format('d/m/Y H:i');

        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('helvetica', 'normal');
        $colorGris = [0.45, 0.45, 0.45];
        $yFooter = $canvas->get_height() - 40;
        $canvas->page_text(36, $yFooter, "{$folio} · Generado el {$fechaGeneracion} por Kredix", $font, 8, $colorGris);
        $canvas->page_text($canvas->get_width() - 130, $yFooter, 'Pagina {PAGE_NUM} de {PAGE_COUNT}', $font, 8, $colorGris);
        if ($vistaPrevia) {
            $fontNegrita = $pdf->getDomPDF()->getFontMetrics()->getFont('helvetica', 'bold');
            $canvas->page_text(36, 16, 'BORRADOR — vista previa, no enviar al cliente', $fontNegrita, 11, [0.8, 0, 0]);
        }

        $response = $request->boolean('descargar')
            ? $pdf->download($nombreArchivo)
            : $pdf->stream($nombreArchivo);

        return $response->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function create()
    {
        return Inertia::render('Taller/Nuevo', [
            'etiquetas' => $this->etiquetas(),
            'funciones' => Funciones::paraPantalla(),
            'maxFotos' => config('taller.max_fotos'),
            'mecanicos' => $this->mecanicosOpciones(),
            'tecnicoDefectoId' => AjustesTaller::tecnicoDefectoId(),
            'compromisoConfig' => FechaCompromiso::configuracion(),
            'presetsServicio' => AjustesTaller::presetsServicio(),
        ]);
    }

    // Autocompletado de bici (solo lectura, JSON): ?q= (min 2 caracteres) -> sugerencias del historial;
    // ?cliente_id= -> bicis distintas de los tickets anteriores de ese cliente
    public function bicis(Request $request)
    {
        $datos = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'cliente_id' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'sugerencias' => BicisTaller::sugerencias($datos['q'] ?? ''),
            'cliente' => isset($datos['cliente_id']) ? BicisTaller::delCliente((int) $datos['cliente_id']) : [],
        ]);
    }

    // Reglas comunes de alta y edicion. Un ticket es "trabajo de la tienda" si se
    // marca ese check: entonces no lleva cliente, tipo de servicio, monto ni armado.
    // Con cliente es siempre servicio_cliente; la UI decide por presencia de cliente,
    // no por el campo tipo
    private function datosTicket(Request $request, array $reglasExtra = [], array $mensajesExtra = []): array
    {
        $esTienda = $request->boolean('trabajo_tienda');
        $esVip = ! $esTienda && $request->input('tipo_servicio') === 'vip';

        $validated = $request->validate([
            'trabajo_tienda' => ['nullable', 'boolean'],
            'cliente_id' => [Rule::requiredIf(! $esTienda), 'nullable', 'exists:clientes,id'],
            'motivo_ingreso' => ['required', 'string', 'max:1000'],
            'bici_marca_modelo' => ['required', 'string', 'max:255'],
            'categoria_bici' => ['required', 'in:ruta,mtb,otro'],
            'talla_rin' => ['nullable', 'string', 'max:255'],
            'es_electrica' => ['nullable', 'boolean'],
            'tipo_servicio' => [Rule::requiredIf(! $esTienda), 'nullable', 'in:basico,full,vip,otro,armado'],
            'domicilio_direccion' => [Rule::requiredIf($esVip), 'nullable', 'string', 'max:1000'],
            'monto_servicio' => [Rule::requiredIf(! $esTienda), 'nullable', 'numeric', 'min:0'],
            'incluye_armado' => ['nullable', 'boolean'],
            'comisionable' => ['nullable', 'boolean'],
            'monto_armado' => ['nullable', 'numeric', 'min:0'],
            'mecanico_id' => ['required', 'exists:users,id'],
            // un dia cerrado solo avisa en pantalla, no se bloquea
            'fecha_compromiso' => ['nullable', 'date_format:Y-m-d'],
            'diagnostico' => ['nullable', 'array'],
            'diagnostico.*.item' => ['required_with:diagnostico', 'string', 'max:255'],
            'diagnostico.*.estado' => ['required_with:diagnostico', 'in:bien,atencion'],
            'diagnostico.*.nota' => ['nullable', 'string', 'max:1000'],
            ...$reglasExtra,
        ], [
            'cliente_id.required' => 'indica el cliente o marca "Trabajo de la tienda"',
            'motivo_ingreso.required' => $esTienda ? 'trabajo a realizar requerido' : 'motivo de ingreso requerido',
            'categoria_bici.required' => 'categoria de bici requerida',
            'domicilio_direccion.required' => 'direccion del domicilio requerida para servicio VIP',
            ...$mensajesExtra,
        ]);

        // "Incluye armado" no aplica al trabajo de la tienda ni al tipo de servicio Armado
        $conArmado = ! $esTienda && $validated['tipo_servicio'] !== 'armado' && $request->boolean('incluye_armado');

        return [
            'tipo' => $esTienda ? 'armado_interno' : 'servicio_cliente',
            'cliente_id' => $esTienda ? null : $validated['cliente_id'],
            'motivo_ingreso' => $validated['motivo_ingreso'],
            'bici_marca_modelo' => $validated['bici_marca_modelo'],
            'categoria_bici' => $validated['categoria_bici'],
            'talla_rin' => $validated['talla_rin'] ?? '',
            'es_electrica' => $validated['es_electrica'] ?? false,
            'tipo_servicio' => $esTienda ? null : $validated['tipo_servicio'],
            'domicilio_direccion' => $esVip ? $validated['domicilio_direccion'] : null,
            'monto_servicio' => $esTienda ? null : $validated['monto_servicio'],
            'incluye_armado' => $conArmado,
            'monto_armado' => $conArmado ? ($validated['monto_armado'] ?? null) : null,
            'mecanico_id' => $validated['mecanico_id'],
            // el trabajo de la tienda nunca comisiona; con cliente solo cambia si la clave viene
            ...($esTienda ? ['comisionable' => false] : ($request->has('comisionable') ? ['comisionable' => $request->boolean('comisionable')] : [])),
            'diagnostico' => $validated['diagnostico'] ?? null,
            // solo si la clave viene: editar sin ella no toca la fecha
            ...($request->has('fecha_compromiso') ? ['fecha_compromiso' => $validated['fecha_compromiso'] ?? null] : []),
        ];
    }

    public function store(Request $request)
    {
        // trabajo de la tienda apagado: crear exige cliente (editar tickets existentes sin cliente no pasa por aqui)
        $sinTienda = ! Funciones::trabajoTienda();
        if ($sinTienda) {
            $request->merge(['trabajo_tienda' => false]);
        }

        $esVip = ! $request->boolean('trabajo_tienda') && $request->input('tipo_servicio') === 'vip';

        // VIP se agenda por telefono antes de que el mecanico vea la bici
        // -- exigir foto en ese momento hace imposible registrar la cita.
        // Para el resto de tipos se mantiene obligatoria al crear.
        $datos = $this->datosTicket($request, [
            'fotos_entrada' => [Rule::requiredIf(! $esVip), 'array', 'max:'.config('taller.max_fotos')],
            'fotos_entrada.*' => ['image', 'max:5120'],
        ], [
            'fotos_entrada.required' => 'al menos 1 foto de entrada requerida',
            ...($sinTienda ? ['cliente_id.required' => 'indica el cliente: crear trabajos de la tienda (sin cliente) está desactivado'] : []),
        ]);

        $ticket = TicketTaller::create([
            ...$datos,
            // al crear: la que eligieron o, si no hay, mañana saltando los dias cerrados
            'fecha_compromiso' => $datos['fecha_compromiso'] ?? FechaCompromiso::porDefecto()->toDateString(),
            'diagnostico' => $datos['diagnostico'] ?? [],
            'registrado_por' => $request->user()->id,
        ]);

        foreach ($request->file('fotos_entrada', []) as $foto) {
            $rutaComprimida = $this->imagenUploadService->comprimir($foto);
            $ticket->addMedia($rutaComprimida)->usingFileName($foto->getClientOriginalName())->toMediaCollection('entrada');
        }

        return redirect()->route('taller.show', $ticket->id);
    }

    // Mensajes rapidos de WhatsApp, en cualquier estado del ticket: solo con un
    // cliente que tenga telefono (null = la pantalla no puede enviar; el trabajo de
    // la tienda no lleva ninguno). La cifra va unicamente en "unidad_lista" ({monto}
    // = total en USD, mismo formato que el resto de Taller): acumulado mientras
    // sigue en proceso; "ya pagado" solo si pagado_en_taller (se fija al cerrar,
    // nunca se afirma un pago antes); sin la frase del total si en proceso hay
    // repuestos sin precio, porque el acumulado seria enganoso
    private function mensajesWhatsapp(TicketTaller $ticket): ?array
    {
        if ($ticket->esTrabajoTienda() || blank($ticket->cliente?->telefono)) {
            return null;
        }

        // texto guardado en Configuracion o, si no hay, el original de config/taller.php
        $listo = PlantillasWhatsapp::texto($ticket->pagado_en_taller ? 'listo_pagado' : 'listo_por_cobrar');
        // en proceso con repuestos sin precio el total no puede afirmarse: sale la linea
        // completa que lleva {monto} (tambien en un texto personalizado)
        if (! $ticket->pagado_en_taller && $ticket->repuestosSinPrecio() !== []) {
            $listo = PlantillasWhatsapp::sinLineasConMonto($listo);
        }

        $reemplazos = [
            // los nombres de cliente se guardan en mayusculas
            '{nombre}' => mb_convert_case($ticket->cliente->nombre, MB_CASE_TITLE, 'UTF-8'),
            '{bici}' => $ticket->bici_marca_modelo,
            '{monto}' => '$'.number_format($ticket->totalTicket(), 2),
            '{fecha_entrega}' => FechaCompromiso::textoEntrega($ticket->fecha_compromiso),
        ];

        $mensajes = array_map(fn (string $plantilla) => strtr($plantilla, $reemplazos), [
            'unidad_lista' => $listo,
            'repuesto' => PlantillasWhatsapp::texto('repuesto'),
            'danos' => PlantillasWhatsapp::texto('danos'),
            'libre' => PlantillasWhatsapp::texto('libre'),
        ]);

        // presupuesto de repuestos: solo si el ticket tiene repuestos (con la lista, los totales y el
        // recorte por largo del enlace; ver PresupuestoWhatsapp)
        $presupuesto = PresupuestoWhatsapp::mensaje($ticket, PlantillasWhatsapp::texto('presupuesto'), [
            '{nombre}' => $reemplazos['{nombre}'],
            '{bici}' => $reemplazos['{bici}'],
            '{fecha_entrega}' => $reemplazos['{fecha_entrega}'],
        ]);

        return $presupuesto === null ? $mensajes : [...$mensajes, 'presupuesto' => $presupuesto];
    }

    public function show(TicketTaller $ticket)
    {
        $ticket->load(['cliente:id,nombre,telefono', 'mecanico:id,name', 'registradoPor:id,name', 'revisadoPor:id,name', 'textoClienteAprobadoPor:id,name', 'repuestos']);

        // "Siguiente" = el que sigue en el listado (Taller/Index SIN filtros): mismo orden que index(),
        // FechaCompromiso::ordenarListado (en proceso por fecha de compromiso, luego los atendidos).
        // Se toman los ids en ese orden y se avanza una posicion; el orden no se re-implementa aqui
        $ids = FechaCompromiso::ordenarListado(TicketTaller::query())->pluck('id');
        $posicion = $ids->search($ticket->id);
        $siguienteTicketId = $posicion === false ? null : $ids->get($posicion + 1);

        return Inertia::render('Taller/Show', [
            'siguienteTicketId' => $siguienteTicketId,
            'mensajesWhatsapp' => $this->mensajesWhatsapp($ticket),
            'compromisoConfig' => FechaCompromiso::configuracion(),
            'presetsServicio' => AjustesTaller::presetsServicio(),
            // tope de la fecha del trabajo al cerrar (hoy en la zona de la app)
            'hoy' => now()->toDateString(),
            'ticket' => [
                ...$ticket->only([
                    'id', 'tipo', 'motivo_ingreso', 'bici_marca_modelo', 'categoria_bici', 'talla_rin', 'es_electrica',
                    'tipo_servicio', 'domicilio_direccion', 'monto_servicio', 'incluye_armado', 'monto_armado', 'comisionable', 'diagnostico', 'estado', 'mecanico_id', 'trabajo_realizado',
                    'pagado_en_taller', 'movimiento_cuenta_id',
                ]),
                'fecha_compromiso' => $ticket->fecha_compromiso?->toDateString(),
                'compromiso' => FechaCompromiso::datos($ticket->fecha_compromiso, $ticket->estado),
                'cliente' => $ticket->cliente,
                'mecanico' => $ticket->mecanico,
                'registrado_por' => $ticket->registradoPor,
                'created_at' => $ticket->created_at->format('Y-m-d'),
                // trabajo de la tienda: los repuestos viajan sin cifras
                'repuestos' => $ticket->esTrabajoTienda()
                    ? $ticket->repuestos->map(fn ($r) => $r->only(['id', 'producto', 'cantidad']))->values()
                    : $ticket->repuestos,
                'total' => $ticket->totalVisible(),
                'etiqueta_total' => $ticket->etiquetaTotal(),
                'cobro' => $this->cobroDe($ticket, $ticket->cliente_id ? MovimientoCuenta::saldosPendientes([$ticket->cliente_id]) : []),
                'trabajado_en' => $ticket->trabajado_en?->format('Y-m-d'),
                'repuestos_sin_precio' => $ticket->repuestosSinPrecio(),
                'fotos_entrada' => $this->fotosUrls($ticket, 'entrada'),
                'fotos_salida' => $this->fotosUrls($ticket, 'salida'),
                'revision' => Funciones::revisionTecnica() && InformeRevision::tieneContenido($ticket->revision_tecnica) ? [
                    ...InformeRevision::resumen($ticket->revision_tecnica),
                    'revisado_por' => $ticket->revisadoPor?->name,
                    'revisado_en' => $ticket->revisado_en?->format('d/m/Y H:i'),
                    'texto' => $this->informeRevision->generarTexto($ticket),
                ] : null,
                'texto_cliente' => [
                    'estado' => match (true) {
                        blank($ticket->trabajo_realizado) => null,
                        $ticket->textoClienteDesactualizado() => 'desactualizado',
                        $ticket->textoClienteAprobado() => 'aprobado',
                        default => 'borrador',
                    },
                    // sin origen registrado = texto anterior a la compuerta, escrito a mano
                    'origen' => $ticket->texto_cliente_origen ?? (filled($ticket->trabajo_realizado) ? 'manual' : null),
                    'aprobado_por' => $ticket->textoClienteAprobadoPor?->name,
                    'aprobado_en' => $ticket->texto_cliente_aprobado_en?->format('d/m/Y H:i'),
                    // IA apagada: nada de IA en pantalla
                    'ia' => Funciones::revisionTecnica() && config('ia.activa') && InformeRevision::tieneContenido($ticket->revision_tecnica) ? [
                        'estado' => $ticket->informe_ia_estado,
                        'texto' => in_array($ticket->informe_ia_estado, ['listo', 'requiere_revision'], true) ? $ticket->informe_ia : null,
                    ] : null,
                ],
            ],
            'etiquetas' => $this->etiquetas(),
            'funciones' => Funciones::paraPantalla(),
            'maxFotos' => config('taller.max_fotos'),
            'mecanicos' => $this->mecanicosOpciones($ticket->mecanico_id),
            // mismo valor ya usado como razon_social en el PDF de estado de
            // cuenta -- una sola fuente de verdad para el nombre del negocio,
            // editable desde Configuracion sin tocar codigo
            'empresaNombre' => \App\Models\Configuracion::valorDe('empresa_razon_social', 'Kredix'),
            // SVG (no requiere Imagick, sirve para el ticket impreso 58mm) --
            // apunta a la ruta real taller.show, nunca una URL adivinada.
            // data-URI en vez de v-html: la declaracion XML del SVG crudo
            // puede romper al inyectarse como innerHTML, un img normal lo evita
            'ticketQrDataUri' => 'data:image/svg+xml;base64,'.base64_encode(
                \SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(300)->generate(route('taller.show', $ticket->id))
            ),
        ]);
    }

    public function update(Request $request, TicketTaller $ticket)
    {
        $datos = $this->datosTicket($request);

        // un ticket ya cargado a la cuenta de un cliente no puede quedarse sin cliente
        abort_if($datos['cliente_id'] === null && $ticket->movimiento_cuenta_id !== null, 422, 'Este ticket ya esta en la cuenta de un cliente: no se le puede quitar el cliente.');

        $diagnostico = $datos['diagnostico'];
        unset($datos['diagnostico']);

        $ticket->update([
            // reasignar cliente_id conserva fotos/diagnostico/repuestos/historial --
            // son todas relaciones/columnas distintas de este update, nada mas se toca.
            // Asignar cliente a un trabajo de la tienda lo convierte en servicio
            ...$datos,
            // solo si la clave viene -- Show.vue ya no envia el checklist y
            // un ?? [] aqui borraria el diagnostico de los tickets viejos
            ...($request->has('diagnostico') ? ['diagnostico' => $diagnostico ?? []] : []),
        ]);

        return redirect()->route('taller.show', $ticket->id);
    }

    public function destroy(Request $request, TicketTaller $ticket)
    {
        $validated = $request->validate([
            'motivo' => ['required', 'string', 'max:1000'],
        ], [
            'motivo.required' => 'motivo requerido',
        ]);

        // soft-delete real, mismo patron que MovimientoCuenta::destroy() -- el
        // registro sigue en la BD para auditoria (visible via withTrashed()),
        // jamas forceDelete
        $ticket->update([
            'motivo_eliminacion' => $validated['motivo'],
            'eliminado_por' => $request->user()->id,
        ]);
        $ticket->delete();

        return redirect()->route('taller.index');
    }

    public function guardarTrabajoRealizado(Request $request, TicketTaller $ticket)
    {
        $validated = $request->validate([
            'trabajo_realizado' => ['required', 'string', 'max:2000'],
        ], [
            'trabajo_realizado.required' => 'Escribe el texto para el cliente.',
        ]);
        $texto = trim($validated['trabajo_realizado']);

        // una persona lo vio y lo guardo: queda aprobado, con su nombre y hora.
        // Si lo cambio, el texto ya es suyo (manual); si no, conserva su origen
        $ticket->update([
            'trabajo_realizado' => $texto,
            'texto_cliente_estado' => 'aprobado',
            'texto_cliente_origen' => $texto === trim((string) $ticket->trabajo_realizado) ? ($ticket->texto_cliente_origen ?? 'manual') : 'manual',
            'texto_cliente_aprobado_por' => $request->user()->id,
            'texto_cliente_aprobado_en' => now(),
            'texto_cliente_hash' => RedactarInforme::hash($ticket->revision_tecnica),
        ]);

        return redirect()->route('taller.show', $ticket->id);
    }

    // texto generado por maquina: entra como borrador, no se imprime hasta que
    // alguien lo apruebe o lo edite y lo guarde
    public function generarTextoCliente(Request $request, TicketTaller $ticket)
    {
        $fuente = $request->validate(['fuente' => ['required', Rule::in(['automatico', 'ia'])]])['fuente'];

        if ($fuente === 'ia') {
            abort_unless(config('ia.activa') && in_array($ticket->informe_ia_estado, ['listo', 'requiere_revision'], true), 422, 'No hay un texto de la IA para usar.');
            $texto = $ticket->informe_ia;
        } else {
            abort_unless(InformeRevision::tieneContenido($ticket->revision_tecnica), 422, 'El ticket no tiene revisión técnica.');
            $texto = $this->informeRevision->generarTexto($ticket);
        }

        $ticket->update(self::borradorDe($texto, $fuente));

        return redirect()->route('taller.show', $ticket->id);
    }

    private static function borradorDe(?string $texto, string $origen): array
    {
        return [
            'trabajo_realizado' => $texto,
            'texto_cliente_estado' => $texto === null ? null : 'borrador',
            'texto_cliente_origen' => $texto === null ? null : $origen,
            'texto_cliente_aprobado_por' => null,
            'texto_cliente_aprobado_en' => null,
            'texto_cliente_hash' => null,
        ];
    }

    public function subirFotos(Request $request, TicketTaller $ticket, string $coleccion)
    {
        abort_unless(in_array($coleccion, ['entrada', 'salida'], true), 404);

        $request->validate([
            'fotos' => ['required', 'array'],
            'fotos.*' => ['required', 'image', 'max:5120'],
        ]);
        // tope por coleccion; tickets viejos con mas fotos las conservan, pero no suman
        $max = config('taller.max_fotos');
        if ($ticket->getMedia($coleccion)->count() + count($request->file('fotos', [])) > $max) {
            throw ValidationException::withMessages(['fotos' => "Máximo {$max} fotos de {$coleccion}. Borra o reemplaza una para subir otra."]);
        }

        foreach ($request->file('fotos', []) as $foto) {
            $rutaComprimida = $this->imagenUploadService->comprimir($foto);
            $ticket->addMedia($rutaComprimida)->usingFileName($foto->getClientOriginalName())->toMediaCollection($coleccion);
        }

        return redirect()->route('taller.show', $ticket->id);
    }

    private function fotoDelTicket(TicketTaller $ticket, string $coleccion, Media $media): Media
    {
        abort_unless(
            $media->model_type === $ticket->getMorphClass() && (int) $media->model_id === $ticket->id && $media->collection_name === $coleccion,
            404,
        );

        return $media;
    }

    public function eliminarFoto(Request $request, TicketTaller $ticket, string $coleccion, Media $media)
    {
        $media = $this->fotoDelTicket($ticket, $coleccion, $media);
        $archivo = $media->file_name;
        $media->delete();

        activity('taller')->performedOn($ticket)->causedBy($request->user())
            ->withProperties(['coleccion' => $coleccion, 'media_id' => $media->id, 'archivo' => $archivo])
            ->log('foto eliminada');

        return redirect()->route('taller.show', $ticket->id);
    }

    public function reemplazarFoto(Request $request, TicketTaller $ticket, string $coleccion, Media $media)
    {
        $media = $this->fotoDelTicket($ticket, $coleccion, $media);
        $request->validate(['foto' => ['required', 'image', 'max:5120']]);

        $foto = $request->file('foto');
        $nueva = $ticket->addMedia($this->imagenUploadService->comprimir($foto))
            ->usingFileName($foto->getClientOriginalName())->toMediaCollection($coleccion);
        $archivo = $media->file_name;
        $media->delete();

        activity('taller')->performedOn($ticket)->causedBy($request->user())
            ->withProperties(['coleccion' => $coleccion, 'media_id' => $media->id, 'archivo' => $archivo, 'reemplazada_por' => $nueva->id])
            ->log('foto reemplazada');

        return redirect()->route('taller.show', $ticket->id);
    }

    public function agregarRepuesto(Request $request, TicketTaller $ticket)
    {
        $validated = $request->validate([
            'producto' => ['required', 'string', 'max:255'],
            'cantidad' => ['required', 'integer', 'min:1'],
            // en un trabajo de la tienda el repuesto se registra sin cifras
            'precio' => [Rule::requiredIf(! $ticket->esTrabajoTienda()), 'nullable', 'numeric', 'min:0'],
        ]);

        $ticket->repuestos()->create([...$validated, 'precio' => $ticket->esTrabajoTienda() ? 0 : $validated['precio']]);

        return redirect()->route('taller.show', $ticket->id);
    }

    public function eliminarRepuesto(TicketTaller $ticket, TicketRepuesto $repuesto)
    {
        abort_unless($repuesto->ticket_id === $ticket->id, 404);

        $repuesto->delete();

        return redirect()->route('taller.show', $ticket->id);
    }

    public function revision(TicketTaller $ticket)
    {
        $ticket->load(['cliente:id,nombre', 'mecanico:id,name']);
        $catalogo = config('taller');

        return Inertia::render('Taller/Revision', [
            'ticket' => [
                ...$ticket->only(['id', 'tipo', 'bici_marca_modelo', 'categoria_bici', 'talla_rin', 'es_electrica', 'tipo_servicio', 'estado']),
                'cliente' => $ticket->cliente?->nombre,
                'mecanico' => $ticket->mecanico?->name,
                'revision_tecnica' => $ticket->revision_tecnica,
                'fotos_salida' => count($ticket->getMedia('salida')),
            ],
            'sugerencias' => $this->sugerenciasPendientes($ticket),
            'etiquetas' => $this->etiquetas(),
            'maxFotos' => config('taller.max_fotos'),
            'catalogo' => [
                'acciones_excluidas' => $catalogo['acciones_excluidas'],
                'grupos' => collect($catalogo['grupos'])
                    ->reject(fn ($g) => ($g['solo_electrica'] ?? false) && ! $ticket->es_electrica)
                    ->all(),
                'acciones' => $catalogo['acciones'],
                'motivos' => $catalogo['motivos'],
                'tareas' => collect($catalogo['paquetes'][$ticket->tipo_servicio] ?? [])
                    ->mapWithKeys(fn ($clave) => [$clave => $catalogo['tareas'][$clave]])
                    ->all(),
            ],
        ]);
    }

    // autoguardado de Revision.vue (axios, JSON) -- reemplaza el JSON completo
    public function guardarRevision(Request $request, TicketTaller $ticket)
    {
        if ($ticket->estado === 'atendido') {
            return response()->json(['message' => 'El ticket ya esta atendido, la revision no se puede modificar.'], 422);
        }

        // solo tareas del paquete del ticket y componentes de grupos que aplican
        // (ebike solo si es_electrica) -- mismo filtro que revision()
        $tareasPermitidas = config("taller.paquetes.{$ticket->tipo_servicio}", []);
        $componentesPermitidos = collect(config('taller.grupos'))
            ->reject(fn ($g) => ($g['solo_electrica'] ?? false) && ! $ticket->es_electrica)
            ->flatMap(fn ($g) => array_keys($g['componentes']))
            ->all();

        $validated = $request->validate([
            'tareas' => ['present', 'array:'.implode(',', $tareasPermitidas)],
            'tareas.*' => ['boolean'],
            'componentes' => ['present', 'array:'.implode(',', $componentesPermitidos)],
            'componentes.*.acciones' => ['present', 'array'],
            'componentes.*.acciones.*' => [Rule::in(array_keys(config('taller.acciones')))],
            'componentes.*.motivos' => ['nullable', 'array'],
            'componentes.*.motivos.*' => [Rule::in(array_keys(config('taller.motivos')))],
            'componentes.*.nota' => ['nullable', 'string', 'max:500'],
            'componentes.*.origen' => ['nullable', Rule::in(['manual', 'ia'])],
        ]);

        foreach ($validated['componentes'] as $clave => $c) {
            if (array_intersect($c['acciones'] ?? [], config("taller.acciones_excluidas.$clave", []))) {
                throw ValidationException::withMessages(["componentes.$clave.acciones" => 'Esa acción no aplica a este componente.']);
            }
        }

        $ticket->revision_tecnica = [
            'version' => 1,
            'tareas' => array_map('boolval', $validated['tareas']),
            // sin acciones = no revisado = no aparece en el JSON
            'componentes' => collect($validated['componentes'])
                ->filter(fn ($c) => ! empty($c['acciones']))
                ->map(fn ($c) => [
                    'acciones' => array_values(array_unique($c['acciones'])),
                    'motivos' => in_array('recomendar', $c['acciones'], true) ? array_values(array_unique($c['motivos'] ?? [])) : [],
                    'nota' => in_array('recomendar', $c['acciones'], true) ? trim($c['nota'] ?? '') : '',
                    // 'ia' solo cuando el tecnico confirmo una sugerencia con un toque
                    'origen' => $c['origen'] ?? 'manual',
                ])
                ->all(),
        ];
        // el credito es del mecanico del ticket si el ya toco la revision,
        // aunque otro guarde despues; si no, de quien guarda
        if ((int) $ticket->revisado_por !== (int) $ticket->mecanico_id) {
            $ticket->revisado_por = $request->user()->id;
        }
        $ticket->revisado_en = now();

        // el texto automatico es solo un borrador: se mantiene al dia con la
        // revision mientras nadie lo apruebe; un texto aprobado nunca se pisa
        if (blank($ticket->trabajo_realizado) || ($ticket->texto_cliente_estado === 'borrador' && $ticket->texto_cliente_origen === 'automatico')) {
            $ticket->fill(self::borradorDe(
                InformeRevision::tieneContenido($ticket->revision_tecnica) ? $this->informeRevision->generarTexto($ticket) : null,
                'automatico',
            ));
        }

        $ticket->save();

        return response()->json(['ok' => true]);
    }

    // null = IA apagada o sin nada que mostrar. Fuera las ya aplicadas (estan
    // en la revision) y las descartadas; nunca se marca nada sin un toque
    private function sugerenciasPendientes(TicketTaller $ticket): ?array
    {
        if (! config('ia.activa') || $ticket->estado === 'atendido') {
            return null;
        }
        $s = $ticket->sugerencias_ia;
        if ($s === null) {
            return filled($ticket->motivo_ingreso) ? ['analizando' => true, 'componentes' => []] : null;
        }
        $fuera = [...array_keys($ticket->revision_tecnica['componentes'] ?? []), ...($s['descartadas'] ?? [])];

        $componentes = collect(array_diff_key($s['componentes'] ?? [], array_flip($fuera)))
            ->map(fn ($c, $clave) => [...$c, 'acciones' => array_values(array_diff($c['acciones'] ?? [], config("taller.acciones_excluidas.$clave", [])))])
            ->filter(fn ($c) => $c['acciones'])
            ->all();

        return ['analizando' => false, 'componentes' => $componentes];
    }

    public function descartarSugerencia(TicketTaller $ticket, string $clave)
    {
        abort_unless(config('ia.activa'), 422, 'La IA está desactivada.');
        $s = $ticket->sugerencias_ia ?? [];
        abort_unless(isset($s['componentes'][$clave]), 422, 'Sugerencia inexistente.');

        $s['descartadas'] = array_values(array_unique([...($s['descartadas'] ?? []), $clave]));
        $ticket->updateQuietly(['sugerencias_ia' => $s]);

        return response()->json(['ok' => true]);
    }

    // error -> reintentar; desactualizado -> regenerar (deja de estar aprobado)
    public function reintentarInforme(TicketTaller $ticket)
    {
        abort_unless(config('ia.activa'), 422, 'La IA está desactivada.');
        abort_unless(InformeRevision::tieneContenido($ticket->revision_tecnica), 422, 'El ticket no tiene revisión técnica.');

        $ticket->update(['informe_ia_estado' => 'pendiente', 'informe_ia_desactualizado' => false]);
        RedactarInforme::dispatch($ticket);

        return redirect()->route('taller.show', $ticket->id);
    }

    // "Trabajo terminado" sin cerrar: el ticket sigue En proceso (sin cargo, sin cambio de montos) pero cuenta
    // para la comision del tecnico en la fecha del trabajo. Sin fecha_trabajo = desmarcar. Hoy = hora actual;
    // otro dia = ese dia a las 18:00. Cada cambio deja evento con valores anterior/nuevo y usuario.
    public function trabajoTerminado(Request $request, TicketTaller $ticket)
    {
        abort_unless($ticket->estado === 'en_proceso', 422, 'El ticket ya está atendido.');

        $fecha = $request->validate([
            'fecha_trabajo' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.$ticket->created_at->toDateString()],
        ], [
            'fecha_trabajo.before_or_equal' => 'La fecha del trabajo no puede ser futura.',
            'fecha_trabajo.after_or_equal' => 'La fecha del trabajo no puede ser anterior a la creación del ticket.',
        ])['fecha_trabajo'] ?? null;

        $anterior = $ticket->trabajado_en?->toDateTimeString();
        $nuevo = $fecha === null ? null : ($fecha === now()->toDateString() ? now()->toDateTimeString() : $fecha.' 18:00:00');
        if ($anterior === $nuevo) {
            return back();
        }

        $ticket->forceFill(['trabajado_en' => $nuevo])->save();
        activity('taller')->performedOn($ticket)->causedBy($request->user())
            ->withProperties(['anterior' => $anterior, 'nuevo' => $nuevo])
            ->log($nuevo === null ? 'trabajo_terminado_desmarcado' : 'trabajo_terminado_marcado');

        return redirect()->route('taller.show', $ticket->id);
    }

    public function marcarAtendido(Request $request, TicketTaller $ticket)
    {
        $seCobra = $ticket->seCobra();

        $tieneRevision = InformeRevision::tieneContenido($ticket->revision_tecnica);

        if (blank($ticket->trabajo_realizado) && ! $tieneRevision) {
            return back()->withErrors(['trabajo_realizado' => 'Debes hacer la revision tecnica o escribir el trabajo realizado antes de marcar el ticket como atendido.']);
        }

        // La foto de entrada es el camino normal, pero ya no bloquea el cierre: sin foto hace falta confirmarlo
        // (la pantalla pregunta "Cerrar sin foto de entrada") y queda el evento cierre_sin_foto en el registro.
        $sinFoto = $ticket->getMedia('entrada')->isEmpty();
        if ($sinFoto && ! $request->boolean('confirmar_sin_foto')) {
            return back()->withErrors(['fotos_entrada' => 'Cerrar sin foto de entrada requiere confirmarlo.']);
        }

        // la foto de salida es opcional (autorizado por Carlos 2026-11-01)

        // un armado sin cliente o sin monto no cobra nada, no aplica -- la
        // decision explicita solo se exige si el ticket se cobra
        $validated = $request->validate([
            'pagado_en_taller' => [Rule::requiredIf($seCobra), 'boolean'],
        ], [
            'pagado_en_taller.required' => 'indica si el ticket se pago en el momento',
        ]);

        // fecha real del trabajo (solo fecha): no futura ni anterior a la creacion del ticket
        // con "trabajo terminado" ya marcado la fecha de conteo es esa: el cierre no la pide ni la mueve
        $fechaTrabajo = $ticket->trabajado_en ? null : $request->validate([
            'fecha_trabajo' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.$ticket->created_at->toDateString()],
        ], [
            'fecha_trabajo.before_or_equal' => 'La fecha del trabajo no puede ser futura.',
            'fecha_trabajo.after_or_equal' => 'La fecha del trabajo no puede ser anterior a la creación del ticket.',
        ])['fecha_trabajo'] ?? null;

        // texto en borrador o desactualizado (o el borrador que este cierre armaria)
        // NO sale en el PDF: cerrar asi exige decirlo explicito. "aprobar" lo
        // aprueba con quien cierra; "sin_texto" cierra tal cual
        $textoPendiente = blank($ticket->trabajo_realizado)
            || $ticket->texto_cliente_estado === 'borrador'
            || $ticket->textoClienteDesactualizado();
        $confirmacion = $request->validate([
            'texto_cliente' => ['nullable', Rule::in(['aprobar', 'sin_texto'])],
        ])['texto_cliente'] ?? null;
        if ($textoPendiente && ! $confirmacion) {
            throw ValidationException::withMessages([
                'texto_cliente' => 'El cliente recibirá el informe SIN el texto de trabajo realizado.',
            ]);
        }

        DB::transaction(function () use ($ticket, $seCobra, $validated, $textoPendiente, $confirmacion, $fechaTrabajo, $sinFoto) {
            $pagadoEnTaller = $seCobra ? (bool) $validated['pagado_en_taller'] : false;

            // si ya tiene movimiento_cuenta_id, el cargo ya se genero antes --
            // no duplicar si el ticket se vuelve a guardar/reabrir
            if ($seCobra && ! $pagadoEnTaller && ! $ticket->movimiento_cuenta_id) {
                $monto = $ticket->totalTicket();

                // cantidad/precio_unitario/modalidad_precio -- un cargo creado
                // manualmente desde el formulario de Clientes SIEMPRE los llena
                // (viene de un producto real); este cargo automatico los dejaba
                // en null. Clientes/Show.vue muestra el monto de un cargo via
                // m.precio_unitario (no m.monto) en la fila del listado -- con
                // null ahi, se veia $0.00 aunque el monto real fuera correcto
                // (bug real, confirmado con ticket #24, 2026-10-02)
                $movimiento = MovimientoCuenta::create([
                    'cliente_id' => $ticket->cliente_id,
                    'fecha' => now(),
                    'tipo' => 'cargo',
                    'descripcion' => "Servicio de taller — {$ticket->bici_marca_modelo}",
                    'cantidad' => 1,
                    'precio_unitario' => $monto,
                    'modalidad_precio' => 'divisa',
                    'monto' => $monto,
                    'moneda' => 'usd',
                    'tasa_cambio' => null,
                    'metodo_pago' => null,
                    'comentario' => "Cargo generado automaticamente desde Taller — Ticket #{$ticket->id}",
                    'registrado_por' => auth()->id(),
                ]);

                $ticket->movimiento_cuenta_id = $movimiento->id;
            }

            // guard permanente: un ticket a credito NUNCA debe quedar
            // "atendido" sin un cargo real en la cuenta del cliente -- si por
            // cualquier motivo la creacion de arriba no dejo un
            // movimiento_cuenta_id valido, toda la transaccion revierte
            // (el ticket NO queda atendido) en vez de quedar a medias.
            // Encontrado real: 8 tickets quedaron asi entre 2026-09-18 y
            // 2026-09-29 porque esta funcion de cargo automatico todavia no
            // existia (se agrego en acc2463, 2026-09-29 16:32) -- este guard
            // no corrige esos retroactivamente, solo blinda el flujo de aqui
            // en adelante
            abort_if($seCobra && ! $pagadoEnTaller && ! $ticket->movimiento_cuenta_id, 500, 'No se pudo generar el cargo del servicio -- el ticket no se marco como atendido. Intenta de nuevo.');

            // nunca escribe texto que se imprima sin que nadie lo vea: solo un borrador
            if (blank($ticket->trabajo_realizado)) {
                $ticket->fill(self::borradorDe($this->informeRevision->generarTexto($ticket), 'automatico'));
            }
            // confirmado en pantalla: quien cierra lo aprueba, con su nombre y la hora
            if ($textoPendiente && $confirmacion === 'aprobar') {
                $ticket->fill([
                    'texto_cliente_estado' => 'aprobado',
                    'texto_cliente_aprobado_por' => auth()->id(),
                    'texto_cliente_aprobado_en' => now(),
                    'texto_cliente_hash' => RedactarInforme::hash($ticket->revision_tecnica),
                ]);
            }
            // hoy: la hora actual; otro dia: ese dia a las 18:00 (cierra en la semana del trabajo, no en la del cierre).
            // El cargo del cliente conserva su fecha real de generacion
            $ajustada = $fechaTrabajo !== null && $fechaTrabajo !== now()->toDateString();
            $ticket->estado = 'atendido';
            $ticket->atendido_en = $ajustada ? $fechaTrabajo.' 18:00:00' : now();
            $ticket->pagado_en_taller = $pagadoEnTaller;
            $ticket->save();

            if ($ajustada) {
                activity('taller')->performedOn($ticket)->causedBy(auth()->user())
                    ->withProperties(['anterior' => now()->toDateTimeString(), 'nuevo' => $ticket->atendido_en->toDateTimeString()])
                    ->log('atendido_en_ajustado');
            }
            if ($sinFoto) {
                activity('taller')->performedOn($ticket)->causedBy(auth()->user())->log('cierre_sin_foto');
            }
        });

        return redirect()->route('taller.show', $ticket->id);
    }
}
