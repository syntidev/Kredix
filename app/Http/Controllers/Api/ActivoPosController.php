<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Cuota;
use App\Models\IntegracionEvento;
use App\Models\MovimientoCuenta;
use App\Models\PlanFinanciamiento;
use App\Models\ReglaPlazo;
use App\Models\User;
use App\Services\CalidadDatosClientes;
use App\Services\RegistrarCompra;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * API del puente ActivoPOS (contrato v1, claude/CONTRATO_Puente_Kredix_ActivoPOS.md). Unica API de Kredix.
 * Todo pasa por FirmaActivoPos (HMAC); lo que se escribe queda a nombre del usuario tecnico "ActivoPOS (integracion)".
 * Nunca expone agregados de cartera: solo datos de UN cliente (los mismos que ya muestra su ficha).
 * Errores: { "error": "codigo", "mensaje": "texto para el cajero" }.
 */
class ActivoPosController extends Controller
{
    private const MAX_RESULTADOS = 20;

    // [Suposicion declarada en el reporte] "en mora" para el cajero: debe algo y (tiene una cuota de plan vencida o
    // pasaron mas de estos dias sin pagar -- desde el ultimo abono, o desde la primera compra si nunca abono)
    private const DIAS_SIN_PAGAR_MORA = 30;

    private const METODOS = ['efectivo', 'zelle', 'binance', 'transferencia', 'pago_movil', 'punto_venta'];

    // mismo tope que el formulario web (numero_cuotas_financiamiento max:36) -- contrato v1.2
    private const CUOTAS_MAX = 36;

    public function __construct(private RegistrarCompra $registrarCompra)
    {
    }

    // GET /clientes/buscar?q= -- busqueda unica (scopeBuscar). Las fichas fusionadas se devuelven como su sobreviviente
    public function buscarClientes(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->error(422, 'faltan_datos', 'Escribe al menos 2 letras o números para buscar.');
        }
        $q = mb_substr($q, 0, 60);

        $encontrados = Cliente::withTrashed()->buscar($q)
            ->where(fn ($w) => $w->whereNull('clientes.deleted_at')->orWhereNotNull('clientes.fusionado_en_id'))
            ->orderBy('clientes.nombre')
            ->limit(self::MAX_RESULTADOS * 2)
            ->get();

        $clientes = $encontrados
            ->map(fn (Cliente $c) => $c->trashed() ? Cliente::sobreviviente($c->id) : $c)
            ->filter()
            ->unique('id')
            ->take(self::MAX_RESULTADOS)
            ->values();

        return response()->json(['clientes' => $this->presentar($clientes)]);
    }

    // GET /clientes/{id} -- si se fusiono: 200 con el sobreviviente y "fusionado_desde"
    public function cliente(int $id): JsonResponse
    {
        $cliente = Cliente::sobreviviente($id);
        if (! $cliente) {
            return $this->error(404, 'cliente_no_encontrado', 'Ese cliente no existe en Kredix.');
        }

        $datos = $this->presentar(collect([$cliente]))[0];
        if ($cliente->id !== $id) {
            $datos['fusionado_desde'] = $id;
        }

        return response()->json($datos);
    }

    // POST /clientes -- la cedula decide la identidad; telefono o nombre parecido solo sugieren (409)
    public function crearCliente(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'max:255'],
            'cedula' => ['nullable', 'string', 'max:20'],
            'telefono' => ['nullable', 'string', 'max:20'],
            'confirmar_nuevo' => ['nullable', 'boolean'],
        ], ['nombre.required' => 'El nombre es obligatorio.']);
        if ($v->fails()) {
            return $this->invalido($v->errors()->first(), $v->errors()->toArray());
        }
        $datos = $v->validated();

        if (blank($datos['cedula'] ?? null) && blank($datos['telefono'] ?? null)) {
            return $this->error(422, 'faltan_datos', 'Indica la cédula o el teléfono del cliente.');
        }

        $cedula = filled($datos['cedula'] ?? null) ? Cliente::normalizarCedula($datos['cedula']) : null;
        if (filled($datos['cedula'] ?? null) && $cedula === null) {
            return $this->error(422, 'cedula_invalida', 'La cédula o RIF no se puede leer.');
        }
        $telefono = filled($datos['telefono'] ?? null) ? Cliente::normalizarTelefono($datos['telefono']) : null;
        if (filled($datos['telefono'] ?? null) && $telefono === null) {
            return $this->error(422, 'telefono_invalido', 'El teléfono no se puede leer.');
        }
        $nombre = mb_strtoupper(trim($datos['nombre']), 'UTF-8');

        if ($cedula !== null) {
            $existente = Cliente::buscar($cedula)->get()->first(fn (Cliente $c) => Cliente::normalizarCedula($c->cedula) === $cedula);
            if ($existente) {
                return response()->json([...$this->presentar(collect([$existente]))[0], 'ya_existia' => true], 200);
            }
        }

        if (! $request->boolean('confirmar_nuevo')) {
            $candidatos = $this->posiblesDuplicados($nombre, $telefono);
            if ($candidatos->isNotEmpty()) {
                return response()->json([
                    'error' => 'posibles_duplicados',
                    'mensaje' => 'Ya hay clientes parecidos en Kredix. Revisa si es alguno de ellos; si es otra persona, confirma que es nuevo.',
                    'candidatos' => $this->presentar($candidatos),
                ], 409);
            }
        }

        $usuario = $this->usuario($request);
        $cliente = Cliente::create(['nombre' => $nombre, 'cedula' => $cedula, 'telefono' => $telefono]);
        activity('clientes')->causedBy($usuario)->performedOn($cliente)
            ->withProperties(['origen' => 'activopos', 'business_id' => $request->attributes->get('activopos_business'), 'confirmar_nuevo' => $request->boolean('confirmar_nuevo')])
            ->log('cliente_creado_desde_activopos');

        return response()->json([...$this->presentar(collect([$cliente]))[0], 'ya_existia' => false], 201);
    }

    // GET /reglas-credito -- lo que ActivoPOS necesita para armar una venta a credito (lo cachea 10 min)
    public function reglasCredito(): JsonResponse
    {
        return response()->json([
            'frecuencias' => ['semanal', 'quincenal', 'mensual'],
            'modalidades' => ['divisa', 'bcv'],
            'metodos_inicial' => self::METODOS,
            'plan' => ['cuotas_max' => self::CUOTAS_MAX],
            'plazos_por_monto' => ReglaPlazo::orderBy('monto_min')->get()->map(fn (ReglaPlazo $r) => [
                'monto_min' => (float) $r->monto_min,
                'monto_max' => (float) $r->monto_max,
                'plazo_min_meses' => (int) $r->plazo_min_meses,
                'plazo_max_meses' => (int) $r->plazo_max_meses,
                'requiere_abono' => (bool) $r->requiere_abono,
            ])->values(),
        ]);
    }

    // POST /ventas -- idempotente por referencia_externa. Mismo camino que el formulario web (RegistrarCompra).
    // Con `plan` (v1.2, solo credito) la compra se registra financiada, igual que el interruptor del formulario
    public function venta(Request $request): JsonResponse
    {
        $referencia = (string) $request->input('referencia_externa', '');
        if ($previa = $this->ventaRecibida($referencia)) {
            return response()->json([...$previa->respuesta, 'ya_recibida' => true], 200);
        }

        $esCredito = $request->input('tipo') === 'credito';
        $tienePlan = $request->input('plan') !== null;
        if ($tienePlan && ! $esCredito) {
            return $this->error(422, 'plan_invalido', 'Solo una venta a crédito puede llevar plan de financiamiento.');
        }
        if ($tienePlan) {
            $vp = Validator::make($request->all(), [
                'plan' => ['array'],
                'plan.numero_cuotas' => ['required', 'integer', 'min:1', 'max:'.self::CUOTAS_MAX],
                'plan.porcentaje_mora' => ['required', 'numeric', 'min:0', 'max:100'],
            ], [
                'plan.numero_cuotas.*' => 'El número de cuotas debe ser un entero entre 1 y '.self::CUOTAS_MAX.'.',
                'plan.porcentaje_mora.*' => 'El porcentaje de mora debe estar entre 0 y 100.',
            ]);
            if ($vp->fails()) {
                return response()->json(['error' => 'plan_invalido', 'mensaje' => $vp->errors()->first(), 'campos' => $vp->errors()->toArray()], 422);
            }
        }
        $v = Validator::make($request->all(), [
            'referencia_externa' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9:_\-.]+$/'],
            'tipo' => ['required', 'in:credito,contado'],
            'cliente_id' => ['required', 'integer'],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'ticket' => ['nullable', 'string', 'max:40'],
            'cajero' => ['nullable', 'string', 'max:100'],
            'modalidad_precio' => ['required', 'in:divisa,bcv'],
            'tasa_cambio' => ['nullable', 'numeric', 'min:0.0001'],
            'productos' => ['required', 'array', 'min:1', 'max:50'],
            'productos.*.linea_ap' => ['nullable'],
            'productos.*.descripcion' => ['required', 'string', 'max:255'],
            'productos.*.cantidad' => ['required', 'numeric', 'min:0.01'],
            'productos.*.precio_unitario_usd' => ['required', 'numeric', 'min:0.01'],
            'productos.*.lleva_serial' => ['nullable', 'boolean'],
            'productos.*.seriales' => ['nullable', 'array'],
            'productos.*.seriales.*' => ['nullable', 'string', 'max:100'],
            'inicial' => ['nullable', 'array'],
            'inicial.monto_usd' => [Rule::requiredIf(fn () => $esCredito && $request->filled('inicial')), 'nullable', 'numeric', 'min:0'],
            'inicial.metodo' => [Rule::requiredIf(fn () => $esCredito && (float) $request->input('inicial.monto_usd', 0) > 0), 'nullable', Rule::in(self::METODOS)],
            'plazo_meses' => [Rule::requiredIf($esCredito), 'nullable', 'integer', 'min:1', 'max:60'],
            'frecuencia_pago' => [Rule::requiredIf($esCredito), 'nullable', 'in:semanal,quincenal,mensual'],
        ], [
            'productos.required' => 'La venta no trae productos.',
            'plazo_meses.required' => 'Falta el plazo del crédito.',
            'frecuencia_pago.required' => 'Falta la frecuencia de pago del crédito.',
            'inicial.metodo.required' => 'Falta el método de pago de la inicial.',
        ]);
        if ($v->fails()) {
            return $this->invalido($v->errors()->first(), $v->errors()->toArray());
        }
        $datos = $v->validated();

        $cliente = Cliente::sobreviviente((int) $datos['cliente_id']);
        if (! $cliente) {
            return $this->error(422, 'cliente_no_encontrado', 'El cliente de esta venta no existe en Kredix.');
        }

        // un articulo con serial se vende por unidades enteras (un serial por unidad), igual que en el formulario
        foreach ($datos['productos'] as $i => $p) {
            if (! empty($p['lleva_serial']) && floor((float) $p['cantidad']) !== (float) $p['cantidad']) {
                return $this->invalido('Un artículo con serial se vende por unidades enteras.', ["productos.$i.cantidad" => ['unidades enteras']]);
            }
        }

        $productos = collect($datos['productos'])->map(fn (array $p) => [
            'descripcion' => $p['descripcion'],
            'cantidad' => $p['cantidad'],
            'precio_unitario' => $p['precio_unitario_usd'],
            'pendiente_entrega' => false,
            'lleva_serial' => (bool) ($p['lleva_serial'] ?? false),
            'seriales' => array_values($p['seriales'] ?? []),
        ])->all();
        $montoTotal = round(collect($productos)->sum(fn (array $p) => (float) $p['cantidad'] * (float) $p['precio_unitario']), 2);

        $esContado = $datos['tipo'] === 'contado';
        $inicial = $esContado ? 0.0 : round((float) ($datos['inicial']['monto_usd'] ?? 0), 2);
        if (! $esContado && $inicial >= $montoTotal) {
            return $this->error(422, 'inicial_invalida', 'La inicial ('.number_format($inicial, 2).') debe ser menor al total ('.number_format($montoTotal, 2).'). Si se pagó completa, envía la venta como contado.');
        }

        $usuario = $this->usuario($request);
        $cajero = $datos['cajero'] ?? null;
        $ticket = $datos['ticket'] ?? null;
        $nota = trim('Cobrado en ActivoPOS'.($ticket ? " · Ticket {$ticket}" : '').($cajero ? " · Cajero: {$cajero}" : ''));

        $plan = $tienePlan ? $request->input('plan') : null;

        try {
            $resultado = DB::transaction(function () use ($datos, $cliente, $productos, $montoTotal, $esContado, $inicial, $usuario, $referencia, $ticket, $nota, $request, $plan) {
                $r = $this->registrarCompra->registrar([
                    'cliente_id' => $cliente->id,
                    'fecha' => $datos['fecha'],
                    'productos' => $productos,
                    'modalidad_precio' => $datos['modalidad_precio'],
                    'plazo_meses' => $datos['plazo_meses'] ?? null,
                    'frecuencia_pago' => $datos['frecuencia_pago'] ?? null,
                    'tasa_cambio' => $datos['tasa_cambio'] ?? null,
                    // contado: el metodo es informativo (lo cobrado en ActivoPOS no entra al cierre de Kredix)
                    'metodo_pago_inicial' => $datos['inicial']['metodo'] ?? null,
                    // plan (v1.2): los mismos campos que manda el formulario web con «financiada» encendido
                    ...($plan ? [
                        'monto_inicial' => $inicial,
                        'numero_cuotas_financiamiento' => (int) $plan['numero_cuotas'],
                        'porcentaje_mora' => (float) $plan['porcentaje_mora'],
                    ] : []),
                ], $plan !== null, $esContado, $montoTotal, $usuario, null, false, [
                    'origen' => MovimientoCuenta::ORIGEN_ACTIVOPOS,
                    'referencia_externa' => $referencia,
                    'ticket_externo' => $ticket,
                    'lineas_externas' => collect($datos['productos'])->map(fn ($p) => isset($p['linea_ap']) ? (string) $p['linea_ap'] : null)->all(),
                    'seriales_tolerantes' => true,
                    'inicial_sin_plan' => $esContado || $plan ? null : $inicial,
                    'comentario_pago' => $nota,
                    'pago_validado' => true,
                ]);

                $ids = $r['movimientos']->pluck('id')->merge($r['pago'] ? [$r['pago']->id] : [])->values()->all();
                $respuesta = [
                    'compra_id' => $r['compra_id'],
                    'movimiento_ids' => $ids,
                    'cliente_id' => $cliente->id,
                    'seriales_pendientes' => $r['seriales_pendientes'],
                    'avisos' => $r['avisos'],
                    'url' => rtrim((string) config('app.url'), '/').'/clientes/'.$cliente->id,
                ];
                if ($r['plan']) {
                    $respuesta['plan'] = [
                        'plan_id' => $r['plan']->id,
                        'cuotas' => $r['plan']->cuotas()->orderBy('numero')->get()->map(fn (Cuota $c) => [
                            'numero' => (int) $c->numero,
                            'monto_usd' => (float) $c->monto_pactado,
                            'vence' => $c->fecha_vencimiento->toDateString(),
                        ])->values()->all(),
                    ];
                }

                $evento = IntegracionEvento::create([
                    'origen' => 'activopos',
                    'evento_id' => $referencia,
                    'referencia_externa' => $referencia,
                    'tipo' => IntegracionEvento::TIPO_VENTA,
                    'payload' => $request->all(),
                    'respuesta' => $respuesta,
                    'estado' => 'aplicado',
                    'aplicado_por' => $usuario->id,
                    'aplicado_en' => now(),
                ]);

                // el log va sobre el evento, no sobre el cargo: la ficha marca "editado" cualquier linea con actividad
                activity()->causedBy($usuario)->performedOn($evento)
                    ->withProperties(['compra_id' => $r['compra_id'], 'referencia_externa' => $referencia, 'ticket' => $ticket, 'cajero' => $request->input('cajero'), 'business_id' => $request->attributes->get('activopos_business'), 'tipo' => $datos['tipo'], 'total' => $montoTotal, 'inicial' => $inicial, 'seriales_pendientes' => $r['seriales_pendientes'], 'plan_id' => $r['plan']?->id])
                    ->log('venta_desde_activopos');

                return $respuesta;
            });
        } catch (QueryException $e) {
            // dos envios simultaneos de la misma referencia: el indice unico frena al segundo; se responde lo del primero
            if ($previa = $this->ventaRecibida($referencia)) {
                return response()->json([...$previa->respuesta, 'ya_recibida' => true], 200);
            }
            throw $e;
        }

        return response()->json([...$resultado, 'ya_recibida' => false], 201);
    }

    // POST /ventas/{referencia}/eventos -- devolucion/anulacion: NUNCA mueve dinero; queda pendiente para un admin
    public function evento(Request $request, string $referencia): JsonResponse
    {
        $venta = $this->ventaRecibida($referencia);
        if (! $venta) {
            return $this->error(404, 'venta_no_encontrada', 'Kredix no tiene esa venta.');
        }

        $v = Validator::make($request->all(), [
            'evento_id' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9:_\-.]+$/'],
            'tipo' => ['required', Rule::in(IntegracionEvento::TIPOS_EVENTO)],
            'lineas' => ['nullable', 'array'],
            'lineas.*.linea_ap' => ['required'],
            'lineas.*.cantidad' => ['required', 'numeric', 'min:0.01'],
            'motivo' => ['nullable', 'string', 'max:500'],
            'cajero' => ['nullable', 'string', 'max:100'],
        ]);
        if ($v->fails()) {
            return $this->invalido($v->errors()->first(), $v->errors()->toArray());
        }

        $existente = IntegracionEvento::where('evento_id', $request->input('evento_id'))->first();
        if ($existente) {
            if ($existente->referencia_externa !== $referencia || $existente->tipo === IntegracionEvento::TIPO_VENTA) {
                return $this->error(409, 'evento_duplicado', 'Ese evento_id ya se usó para otra venta.');
            }

            return response()->json(['evento_id' => $existente->evento_id, 'estado' => $existente->estado, 'ya_recibido' => true], 202);
        }

        try {
            $evento = IntegracionEvento::create([
                'origen' => 'activopos',
                'evento_id' => $request->input('evento_id'),
                'referencia_externa' => $referencia,
                'tipo' => $request->input('tipo'),
                'payload' => $request->all(),
                'estado' => 'pendiente',
            ]);
        } catch (QueryException $e) {
            $evento = IntegracionEvento::where('evento_id', $request->input('evento_id'))->firstOrFail();
        }

        activity()->causedBy($this->usuario($request))->performedOn($evento)
            ->withProperties(['referencia_externa' => $referencia, 'tipo' => $evento->tipo, 'cajero' => $request->input('cajero')])
            ->log('evento_activopos_recibido');

        return response()->json(['evento_id' => $evento->evento_id, 'estado' => $evento->estado, 'ya_recibido' => false], 202);
    }

    private function ventaRecibida(string $referencia): ?IntegracionEvento
    {
        return $referencia === '' ? null : IntegracionEvento::where('evento_id', $referencia)->where('tipo', IntegracionEvento::TIPO_VENTA)->first();
    }

    /** @return Collection<int, Cliente> */
    private function posiblesDuplicados(string $nombre, ?string $telefono): Collection
    {
        $porTelefono = $telefono === null ? collect() : Cliente::buscar($telefono)->limit(50)->get()
            ->filter(fn (Cliente $c) => Cliente::normalizarTelefono($c->telefono) === $telefono);

        $porNombre = Cliente::query()->get(['id', 'nombre', 'cedula', 'telefono'])
            ->filter(fn (Cliente $c) => CalidadDatosClientes::nombresSeParecen($c->nombre, $nombre))
            ->pluck('id');

        return $porTelefono->pluck('id')->merge($porNombre)->unique()->take(10)
            ->pipe(fn ($ids) => Cliente::whereIn('id', $ids)->orderBy('nombre')->get());
    }

    /**
     * Datos de cada cliente para el cajero, en pocas consultas (nunca una por fila).
     *
     * @param  Collection<int, Cliente>  $clientes
     * @return list<array<string, mixed>>
     */
    private function presentar(Collection $clientes): array
    {
        $ids = $clientes->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $saldos = MovimientoCuenta::saldosPendientes($ids);
        $movs = MovimientoCuenta::whereIn('cliente_id', $ids)->whereIn('tipo', ['cargo', 'abono'])
            ->get(['id', 'cliente_id', 'tipo', 'fecha', 'compra_id', 'es_contado'])->groupBy('cliente_id');
        $conCuotaVencida = PlanFinanciamiento::with('cuotas', 'cargo:id,cliente_id')
            ->whereHas('cargo', fn ($q) => $q->whereIn('cliente_id', $ids))->get()
            ->filter(fn (PlanFinanciamiento $p) => $p->cuotas->contains(fn (Cuota $c) => $c->estado() === 'vencida'))
            ->map(fn (PlanFinanciamiento $p) => $p->cargo?->cliente_id)->filter()->unique()->all();

        return $clientes->map(function (Cliente $c) use ($saldos, $movs, $conCuotaVencida) {
            $saldo = round($saldos[$c->id] ?? 0.0, 2);
            $propios = $movs->get($c->id, collect());
            $ultimo = MovimientoCuenta::ultimoAbonoInfo($propios);
            $primerCargo = $propios->where('tipo', 'cargo')->where('es_contado', false)->whereNotNull('fecha')->sortBy('fecha')->first();
            $referencia = $ultimo['fecha'] ?? $primerCargo?->fecha;
            $diasReferencia = $referencia ? (int) now()->startOfDay()->diffInDays($referencia, true) : null;
            // compras a credito vivas (lineas del mismo carrito cuentan una vez) mientras haya saldo
            $creditos = $saldo > 0
                ? $propios->where('tipo', 'cargo')->where('es_contado', false)->map(fn ($m) => $m->compra_id ?: 'cargo-'.$m->id)->unique()->count()
                : 0;

            return [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'cedula' => $c->cedula,
                'telefono' => $c->telefono,
                'saldo_usd' => $saldo,
                'en_mora' => $saldo > 0 && (in_array($c->id, $conCuotaVencida, true) || ($diasReferencia !== null && $diasReferencia > self::DIAS_SIN_PAGAR_MORA)),
                'dias_sin_pagar' => $ultimo['dias'] !== null ? (int) $ultimo['dias'] : null,
                'creditos_activos' => $creditos,
                'ficha_completa' => filled($c->cedula) && filled($c->telefono),
            ];
        })->values()->all();
    }

    private function usuario(Request $request): User
    {
        return $request->attributes->get('activopos_usuario');
    }

    private function error(int $estado, string $codigo, string $mensaje): JsonResponse
    {
        return response()->json(['error' => $codigo, 'mensaje' => $mensaje], $estado);
    }

    private function invalido(string $mensaje, array $campos): JsonResponse
    {
        return response()->json(['error' => 'datos_invalidos', 'mensaje' => $mensaje, 'campos' => $campos], 422);
    }
}
