<?php

namespace App\Http\Controllers;

use App\Support\ReferenciaPago;
use App\Models\Cuota;
use App\Models\MovimientoCuenta;
use App\Models\PlanFinanciamiento;
use App\Services\RegistrarCompra;
use App\Services\SerialesVenta;
use App\Services\SincronizaPlanConCargos;
use Illuminate\Validation\ValidationException;
use App\Services\ImagenUploadService;
use App\Services\ArchivoPdf;
use App\Services\Expediente;
use App\Services\Ia\LectorComprobante;
use App\Services\Ia\LectorSeriales;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class MovimientoCuentaController extends Controller
{
    // ventana de tiempo para detectar un posible abono duplicado -- ajustable
    private const VENTANA_HORAS_DUPLICADO_ABONO = 12;

    public function __construct(private ImagenUploadService $imagenUploadService, private RegistrarCompra $registrarCompra)
    {
    }

    // comprobante en PDF (adenda v2): se guarda tal cual; las imagenes se comprimen como siempre
    public const REGLA_COMPROBANTE = ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp,gif,pdf'];

    private function adjuntarComprimida(MovimientoCuenta $movimiento, UploadedFile $file, string $coleccion): void
    {
        if (ArchivoPdf::esPdf($file->getRealPath(), $file->getMimeType())) {
            $movimiento->addMedia($file->getRealPath())->preservingOriginal()
                ->usingFileName($file->getClientOriginalName())
                ->toMediaCollection($coleccion);

            return;
        }

        $rutaComprimida = $this->imagenUploadService->comprimir($file);

        $movimiento->addMedia($rutaComprimida)
            ->usingFileName($file->getClientOriginalName())
            ->toMediaCollection($coleccion);
    }

    // pre-chequeo ANTES del submit final -- el frontend llama esto, y solo si
    // hay match muestra el modal de confirmacion. No bloquea nada por si solo:
    // si no hay coincidencia, el formulario sigue su flujo normal sin friccion.
    // Dos chequeos independientes en la misma respuesta (un solo modal en la UI):
    //   duplicado            -> mismo cliente, mismo monto, dentro de la ventana (el de siempre)
    //   referencia_duplicada -> la misma referencia en un abono vigente de CUALQUIER cliente (comprobante reutilizado)
    public function verificarAbonoDuplicado(Request $request)
    {
        $validated = $request->validate([
            'cliente_id' => ['required', 'exists:clientes,id'],
            'monto' => ['required', 'numeric'],
            'moneda' => ['nullable', 'in:usd,ves'],
            'referencia' => ['nullable', 'string', 'max:255'],
            'metodo_pago' => ['nullable', 'string', 'max:40'],
        ]);

        $existente = MovimientoCuenta::where('cliente_id', $validated['cliente_id'])
            ->where('tipo', 'abono')
            ->where('monto', $validated['monto'])
            ->where('moneda', $validated['moneda'] ?? 'usd')
            ->where('created_at', '>=', now()->subHours(self::VENTANA_HORAS_DUPLICADO_ABONO))
            ->with('registradoPor:id,name')
            ->latest('created_at')
            ->first();

        $porReferencia = $this->referenciaYaUsada($validated['referencia'] ?? null, $validated['metodo_pago'] ?? null);

        return response()->json([
            'duplicado' => $existente ? [
                'monto' => (float) $existente->monto,
                'hora' => $existente->created_at->format('H:i'),
                'fecha_hoy' => $existente->created_at->isToday(),
                'usuario' => $existente->registradoPor?->name ?? 'desconocido',
            ] : null,
            'referencia_duplicada' => $porReferencia,
        ]);
    }

    // largo minimo de una referencia que por si sola identifica el pago en cualquier metodo; mas corta
    // (o parcial) solo se compara contra abonos del mismo metodo -- 4 digitos de pago movil se repiten mucho
    private const MIN_REFERENCIA_GLOBAL = 6;

    /**
     * Abono vigente (sin soft-delete) de cualquier cliente con la misma referencia, normalizada sin espacios,
     * guiones ni mayusculas. 'exacta' = iguales; 'posible' = una es la terminacion de la otra (referencia
     * parcial, al menos 4 caracteres). null si no hay o la referencia es muy corta para comparar.
     */
    private function referenciaYaUsada(?string $referencia, ?string $metodo): ?array
    {
        $clave = LectorComprobante::claveReferencia($referencia);
        if (mb_strlen($clave) < 4 || $metodo === 'efectivo') {
            return null;
        }

        $normalizada = "LOWER(REPLACE(REPLACE(referencia, ' ', ''), '-', ''))";
        $candidatos = MovimientoCuenta::where('tipo', 'abono')
            ->whereNotNull('referencia')
            ->whereRaw("{$normalizada} LIKE ?", ['%'.mb_substr($clave, -4)])
            ->with('cliente:id,nombre')
            ->latest('id')
            ->limit(200)
            ->get(['id', 'cliente_id', 'fecha', 'monto', 'metodo_pago', 'referencia']);

        foreach (['exacta', 'posible'] as $tipo) {
            foreach ($candidatos as $m) {
                $otra = LectorComprobante::claveReferencia($m->referencia);
                $corta = min(mb_strlen($otra), mb_strlen($clave));
                $coincide = $tipo === 'exacta'
                    ? $otra === $clave
                    : $corta >= 4 && $otra !== $clave && (str_ends_with($otra, $clave) || str_ends_with($clave, $otra));
                $mismoMetodo = ! $metodo || $m->metodo_pago === $metodo;
                if (! $coincide || (($tipo === 'posible' || $corta < self::MIN_REFERENCIA_GLOBAL) && ! $mismoMetodo)) {
                    continue;
                }

                return [
                    'coincidencia' => $tipo,
                    'movimiento_id' => $m->id,
                    'cliente_id' => $m->cliente_id,
                    'cliente' => $m->cliente?->nombre ?? 'cliente eliminado',
                    'fecha' => $m->fecha?->format('d/m/Y'),
                    'monto' => (float) $m->monto,
                    'metodo_pago' => $m->metodo_pago,
                    'referencia' => $m->referencia,
                ];
            }
        }

        return null;
    }

    // Lee la imagen del comprobante con IA y devuelve lo leido para autocompletar el modal. NO guarda nada.
    // Apagado (IA_OCR_COMPROBANTES), sin key o con cualquier falla de la IA: 200 {disponible:false} y el modal
    // sigue manual. El mensaje de error nunca lleva la key (ClienteIa la enmascara) ni la imagen
    public function leerComprobante(Request $request, LectorComprobante $lector)
    {
        // mismo permiso que registrar un abono (usuario con sesion); la cuenta de integracion no es una persona
        abort_if((bool) $request->user()->es_integracion, 403);

        $request->validate(['comprobante' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp,gif,pdf']]);
        $archivo = $request->file('comprobante');
        // un PDF con texto se lee sin IA (no necesita key); la imagen y el PDF escaneado si
        $esPdf = ArchivoPdf::esPdf($archivo->getRealPath(), $archivo->getMimeType());

        if (! config('ia.ocr_comprobantes')) {
            return response()->json(['disponible' => false, 'motivo' => 'La lectura automática de comprobantes está apagada.']);
        }
        if (! $esPdf && ! config('ia.api_key')) {
            return response()->json(['disponible' => false, 'motivo' => 'La lectura automática no está configurada.']);
        }

        try {
            $r = $lector->leer($archivo->getRealPath(), null, $esPdf ? 'application/pdf' : null);
        } catch (\Throwable $e) {
            Log::warning('leer-comprobante: '.str_replace((string) config('ia.api_key'), '***', $e->getMessage()));

            return response()->json(['disponible' => false, 'motivo' => 'No se pudo leer el comprobante. Completa los datos a mano.']);
        }

        return response()->json(['disponible' => true, 'lectura' => $r['lectura'], 'modelo' => $r['modelo']]);
    }

    /**
     * «Leer seriales de una foto o PDF» (Cargar seriales / Nueva compra). NO guarda nada: devuelve la lista para
     * revisar, cada serial con 'vigente' = donde ya vive (se marca en rojo y no se aplica). Mismo interruptor,
     * misma key y mismo limite (20/min por usuario) que la lectura de comprobantes.
     */
    public function leerSeriales(Request $request, LectorSeriales $lector)
    {
        abort_if((bool) $request->user()->es_integracion, 403);
        $request->validate(['archivo' => ['required', ...Expediente::REGLA_ARCHIVO]]);

        if (! config('ia.ocr_comprobantes') || ! config('ia.api_key')) {
            return response()->json(['disponible' => false, 'motivo' => 'La lectura automática no está disponible.']);
        }

        $archivo = $request->file('archivo');
        try {
            $r = $lector->leer($archivo->getRealPath(), ArchivoPdf::esPdf($archivo->getRealPath(), $archivo->getMimeType()) ? 'application/pdf' : null);
        } catch (\Throwable $e) {
            Log::warning('leer-seriales: '.str_replace((string) config('ia.api_key'), '***', $e->getMessage()));

            return response()->json(['disponible' => false, 'motivo' => 'No se pudieron leer los seriales. Escríbelos a mano.']);
        }

        $vigentes = SerialesVenta::vigentes($r['seriales']);

        return response()->json([
            'disponible' => true,
            'seriales' => array_map(fn (string $s) => ['serial' => $s, 'vigente' => $vigentes[$s] ?? null], $r['seriales']),
            'descartados' => $r['descartados'],
            'fuente' => $r['fuente'],
        ]);
    }

    public function store(Request $request)
    {
        $tipo = $request->input('tipo');
        $esCargo = $tipo === 'cargo';
        $esGestion = $tipo === 'gestion';
        $requiereMonto = in_array($tipo, ['abono', 'ajuste_devolucion'], true);

        if ($esCargo) {
            $esFinanciada = $request->boolean('es_financiada');
            // De contado = inicial igual al total, o el interruptor de la UI. El servidor aplica la regla
            // aunque la UI no use el interruptor (antes inicial == total daba 422 "la inicial debe ser menor")
            $totalEnviado = round(collect($request->input('productos', []))
                ->sum(fn ($p) => (float) ($p['cantidad'] ?? 0) * (float) ($p['precio_unitario'] ?? 0)), 2);
            $esContado = $request->boolean('es_contado')
                || ($esFinanciada && $request->filled('monto_inicial') && $totalEnviado > 0
                    && round((float) $request->input('monto_inicial'), 2) === $totalEnviado);

            $validated = $request->validate([
                'cliente_id' => ['required', 'exists:clientes,id'],
                'fecha' => ['required', 'date'],
                'productos' => ['required', 'array', 'min:1'],
                'productos.*.descripcion' => ['required', 'string', 'max:255'],
                'productos.*.cantidad' => ['required', 'numeric', 'min:0.01'],
                'productos.*.precio_unitario' => ['required', 'numeric', 'min:0.01'],
                'productos.*.pendiente_entrega' => ['nullable', 'boolean'],
                'productos.*.lleva_serial' => ['nullable', 'boolean'],
                'productos.*.seriales' => ['nullable', 'array'],
                'productos.*.seriales.*' => ['nullable', 'string', 'max:100'],
                'es_contado' => ['nullable', 'boolean'],
                'modalidad_precio' => ['required', 'in:divisa,bcv'],
                // plazo y frecuencia son del plan: una venta de contado no los lleva
                'plazo_meses' => [Rule::requiredIf(! $esContado), 'nullable', 'integer', 'min:1'],
                'frecuencia_pago' => [Rule::requiredIf(! $esContado), 'nullable', 'in:semanal,quincenal,mensual'],
                'tasa_cambio' => ['nullable', 'numeric', 'min:0.0001'],
                'foto_producto' => ['nullable', 'image', 'max:5120'],
                'archivo_seriales' => ['nullable', ...Expediente::REGLA_ARCHIVO],
                'usa_plan_cuotas' => ['boolean'],
                'cuotas' => [Rule::requiredIf($request->boolean('usa_plan_cuotas')), 'array'],
                'cuotas.*.numero_cuota' => ['required_with:cuotas', 'integer', 'min:1'],
                'cuotas.*.monto_sugerido' => ['required_with:cuotas', 'numeric', 'min:0.01'],
                'cuotas.*.fecha_esperada' => ['required_with:cuotas', 'date'],
                'es_financiada' => ['boolean'],
                'monto_inicial' => [Rule::requiredIf($esFinanciada), 'nullable', 'numeric', 'min:0'],
                'metodo_pago_inicial' => [Rule::requiredIf(fn () => $esContado || ($esFinanciada && (float) $request->input('monto_inicial', 0) > 0)), 'nullable', 'in:efectivo,zelle,binance,transferencia,pago_movil,bancamiga_divisa,punto_venta,intercambio,devolucion'],
                'numero_cuotas_financiamiento' => [Rule::requiredIf($esFinanciada && ! $esContado), 'nullable', 'integer', 'min:1', 'max:36'],
                'porcentaje_mora' => [Rule::requiredIf($esFinanciada && ! $esContado), 'nullable', 'numeric', 'min:0', 'max:100'],
            ], [
                'productos.*.descripcion.required' => 'descripcion requerida',
                'productos.*.cantidad.required' => 'cantidad requerida',
                'productos.*.precio_unitario.required' => 'precio unitario requerido',
                'plazo_meses.required' => 'plazo requerido',
                'frecuencia_pago.required' => 'frecuencia de pago requerida',
                'cuotas.required' => 'plan de cuotas requerido',
                'monto_inicial.required' => 'monto inicial requerido',
                'metodo_pago_inicial.required' => 'metodo de pago de la inicial requerido',
                'numero_cuotas_financiamiento.required' => 'numero de cuotas requerido',
                'porcentaje_mora.required' => 'porcentaje de mora requerido',
            ]);

            // el carrito completo se financia: el total es la suma de todas
            // las lineas del mismo envio, no la del primer producto
            $montoTotal = round(collect($validated['productos'])
                ->sum(fn (array $p) => (float) $p['cantidad'] * (float) $p['precio_unitario']), 2);

            // inicial == total es venta de contado (arriba); solo una inicial MAYOR al total es un error
            if ($esFinanciada && ! $esContado && (float) $validated['monto_inicial'] > $montoTotal) {
                throw ValidationException::withMessages([
                    'monto_inicial' => 'La inicial ('.number_format((float) $validated['monto_inicial'], 2).') no puede ser mayor al total de la venta ('.number_format($montoTotal, 2).').',
                ]);
            }

            // alta de la compra: camino unico compartido con la API del puente ActivoPOS (RegistrarCompra)
            $compra = $this->registrarCompra->registrar(
                $validated, $esFinanciada, $esContado, $montoTotal, $request->user(),
                $request->file('foto_producto'), $request->boolean('usa_plan_cuotas'),
            );

            // seriales leidos de una foto/PDF: el archivo queda en el expediente, ligado a la primera linea con serial
            if ($request->hasFile('archivo_seriales')) {
                $lineas = collect($compra['movimientos'] ?? []);
                $conSerial = $lineas->first(fn ($m, $i) => ! empty($validated['productos'][$i]['lleva_serial'])) ?? $lineas->first();
                app(Expediente::class)->adjuntar((int) $validated['cliente_id'], $conSerial?->id, $request->file('archivo_seriales'), 'lista_seriales', 'Seriales leídos de este archivo', $request->user());
            }

            return redirect()->route('clientes.show', $validated['cliente_id']);
        }

        $validated = $request->validate([
            'cliente_id' => ['required', 'exists:clientes,id'],
            'tipo' => ['required', 'in:abono,ajuste_devolucion,gestion'],
            'tipo_contacto' => [Rule::requiredIf($esGestion), 'nullable', 'in:llamada,whatsapp,visita,otro'],
            'fecha_prometida' => ['nullable', 'date'],
            'fecha' => ['required', 'date'],
            'descripcion' => ['required', 'string', 'max:255'],
            'tasa_cambio' => ['nullable', 'numeric', 'min:0.0001'],
            'monto' => [Rule::requiredIf($requiereMonto), 'nullable', 'numeric', 'min:0.01'],
            'metodo_pago' => [Rule::requiredIf($requiereMonto), 'nullable', 'in:efectivo,zelle,binance,transferencia,pago_movil,bancamiga_divisa,punto_venta,intercambio,devolucion'],
            'referencia' => [
                Rule::requiredIf($requiereMonto && $request->input('metodo_pago') !== 'efectivo'), 'nullable', 'string', 'max:255',
                // solo pagos NUEVOS (este store): referencia real en Pago Movil/Transferencia/Zelle/Binance
                function (string $attribute, $value, \Closure $fail) use ($tipo, $request) {
                    $metodo = $request->input('metodo_pago');
                    if ($tipo === 'abono' && ReferenciaPago::aplicaA($metodo) && ($motivo = ReferenciaPago::motivoIlegible($metodo, $value))) {
                        $fail($motivo);
                    }
                },
            ],
            'comentario' => ['required', 'string', 'max:1000'],
            'comprobante' => self::REGLA_COMPROBANTE,
            // sin 'nullable' en la rama ajuste_devolucion/gestion, 'exists'
            // igual corria contra el valor null (la key sigue presente en el
            // request aunque el valor sea null) -- Laravel solo salta reglas
            // no-implicitas cuando el campo es null Y 'nullable' esta en la
            // lista. exists:planes_financiamiento,id contra null siempre
            // fallaba ("selected plan financiamiento id is invalid"),
            // bloqueando CUALQUIER ajuste/devolucion. Bug real, confirmado
            // 2026-10-02. Para tipo=abono 'exists' sigue aplicando normal
            'plan_financiamiento_id' => $tipo === 'abono'
                ? ['nullable', 'exists:planes_financiamiento,id']
                : ['nullable', 'prohibited'],
            'duplicado_confirmado' => ['nullable', 'boolean'],
            // lo que leyo la IA del comprobante (JSON que devolvio leer-comprobante), solo para trazabilidad
            'lectura_ia' => ['nullable', 'string', 'max:4000'],
        ], [
            'comentario.required' => 'comentario requerido',
            'monto.required' => 'monto requerido',
            'metodo_pago.required' => 'metodo de pago requerido',
            'referencia.required' => 'referencia requerida para este metodo de pago',
            'tipo_contacto.required' => 'tipo de contacto requerido',
        ]);

        $monto = $validated['monto'] ?? 0;

        $datosBase = [
            'cliente_id' => $validated['cliente_id'],
            'fecha' => $validated['fecha'],
            'tipo' => $validated['tipo'],
            'tipo_contacto' => $esGestion ? $validated['tipo_contacto'] : null,
            'fecha_prometida' => $esGestion ? ($validated['fecha_prometida'] ?? null) : null,
            'descripcion' => $validated['descripcion'],
            'moneda' => 'usd',
            'tasa_cambio' => $validated['tasa_cambio'] ?? null,
            'metodo_pago' => $validated['metodo_pago'] ?? null,
            'referencia' => ($validated['metodo_pago'] ?? null) !== 'efectivo' ? ($validated['referencia'] ?? null) : null,
            'comentario' => $validated['comentario'] ?? null,
            'registrado_por' => auth()->id(),
            // solo tiene sentido para tipo=abono -- el checkbox de confirmacion
            // de duplicado no existe para ajuste_devolucion/gestion
            'duplicado_confirmado' => $tipo === 'abono' && $request->boolean('duplicado_confirmado'),
            'lectura_ia' => $tipo === 'abono' ? $this->trazaLecturaIa($validated['lectura_ia'] ?? null, $validated) : null,
        ];

        $planId = $validated['plan_financiamiento_id'] ?? null;

        // el toggle "no aplica al plan" ya no existe en el frontend, pero se
        // bloquea tambien aqui -- mientras el cliente tenga un plan con saldo
        // pendiente, ningun abono puede "salir por el costado" del plan o el
        // saldo general y las cuotas se desincronizan (bug real, caso Garmin)
        if ($tipo === 'abono' && ! $planId) {
            $tienePlanPendiente = PlanFinanciamiento::whereHas('cargo', fn ($q) => $q->where('cliente_id', $validated['cliente_id']))
                ->whereHas('cuotas', fn ($q) => $q->whereColumn('monto_abonado', '<', 'monto_pactado'))
                ->exists();

            abort_if($tienePlanPendiente, 422, 'Este cliente tiene un plan de financiamiento con saldo pendiente — el abono debe aplicarse a ese plan');
        }

        if ($tipo === 'abono' && $planId) {
            $plan = PlanFinanciamiento::with('cuotas')->findOrFail($planId);
            abort_if($plan->cargo->cliente_id !== (int) $validated['cliente_id'], 422, 'El plan no pertenece a este cliente');

            $movimiento = DB::transaction(function () use ($datosBase, $monto, $plan, $request) {
                return $this->aplicarAbonoAPlan($datosBase, $monto, $plan, $request->hasFile('comprobante'));
            });
        } else {
            $movimiento = MovimientoCuenta::create([
                ...$datosBase,
                'monto' => $monto,
                'estado_validacion' => ($tipo === 'abono' && $request->hasFile('comprobante')) ? 'pendiente' : null,
            ]);
        }

        if ($request->hasFile('comprobante')) {
            $this->adjuntarComprimida($movimiento, $request->file('comprobante'), 'comprobantes');
        }

        return redirect()->route('clientes.show', $validated['cliente_id']);
    }

    /**
     * Trazabilidad de la lectura IA: lo que leyo el modelo (incluido el monto en Bs, que nunca se convierte) y que
     * campos cambio el operador antes de guardar. Solo claves conocidas; lo demas del JSON se descarta.
     */
    private function trazaLecturaIa(?string $json, array $validated): ?array
    {
        $datos = json_decode((string) $json, true);
        if (! is_array($datos)) {
            return null;
        }

        $leido = [];
        foreach (['metodo', 'monto', 'moneda', 'monto_usd', 'monto_bs', 'referencia', 'fecha', 'hora', 'plataforma', 'confianza', 'modelo', 'fuente'] as $clave) {
            $valor = $datos[$clave] ?? null;
            $leido[$clave] = is_scalar($valor) ? mb_substr((string) $valor, 0, 80) : null;
        }
        // lo declara el navegador: se vuelve a limpiar aqui -- nunca cuentas completas, cedulas ni correos (adenda v2)
        foreach (['remitente', 'destinatario', 'mensaje'] as $clave) {
            $valor = $datos[$clave] ?? null;
            $leido[$clave] = is_scalar($valor) && trim((string) $valor) !== '' ? LectorComprobante::sinDatosSensibles((string) $valor) : null;
        }
        $leido['cuenta_origen'] = is_scalar($datos['cuenta_origen'] ?? null) ? (LectorComprobante::ultimos4((string) $datos['cuenta_origen']) ?: null) : null;

        $finales = [
            'metodo' => [$leido['metodo'], $validated['metodo_pago'] ?? null],
            'referencia' => [$leido['referencia'], $validated['referencia'] ?? null],
            'fecha' => [$leido['fecha'], $validated['fecha'] ?? null],
            'monto' => [$leido['monto_usd'], $validated['monto'] ?? null],
        ];
        $vacio = fn ($v) => $v === null || $v === '';
        $cambios = [];
        foreach ($finales as $campo => [$ia, $final]) {
            if ($vacio($ia) && $vacio($final)) {
                continue;
            }
            $igual = ! $vacio($ia) && ! $vacio($final) && match ($campo) {
                'monto' => round((float) $ia, 2) === round((float) $final, 2),
                'referencia' => LectorComprobante::claveReferencia($ia) === LectorComprobante::claveReferencia($final),
                default => (string) $ia === (string) $final,
            };
            if (! $igual) {
                $cambios[$campo] = ['leido' => $vacio($ia) ? null : $ia, 'final' => $vacio($final) ? null : $final];
            }
        }

        return ['leido' => $leido, 'cambios_operador' => $cambios, 'leido_en' => now()->toIso8601String()];
    }

    // Eliminar una linea de contado ajusta SU pago en la misma transaccion (el saldo del cliente queda en 0):
    // sin lineas vivas en la compra el pago se anula (soft-delete); con lineas restantes baja por el monto de la
    // eliminada. El pago esta en USD y conserva la tasa de su transaccion (tasa_cambio no se toca)
    private function ajustarPagoDeContado(MovimientoCuenta $linea, string $motivo): void
    {
        $pago = MovimientoCuenta::where('compra_id', $linea->compra_id)->where('tipo', 'abono')->where('es_contado', true)->first();
        if (! $pago) {
            return;
        }

        $montoAntes = (float) $pago->monto;
        $quedanLineas = MovimientoCuenta::where('compra_id', $linea->compra_id)->where('tipo', 'cargo')->exists();

        if ($quedanLineas) {
            $pago->update(['monto' => round($montoAntes - (float) $linea->monto, 2)]);
        } else {
            $pago->update(['motivo_eliminacion' => 'Venta de contado anulada: '.$motivo, 'eliminado_por' => auth()->id()]);
            $pago->delete();
        }

        activity()->causedBy(auth()->user())->performedOn($pago)
            ->withProperties(['linea_eliminada' => $linea->id, 'monto_linea' => (float) $linea->monto, 'monto_pago_antes' => $montoAntes, 'pago_anulado' => ! $quedanLineas])
            ->log('contado_pago_ajustado');
    }

    // Una venta de contado solo queda fuera de KPI/mora/cartera mientras su cargo y su pago netean cero.
    // Si una edicion o un borrado lo rompe (monto distinto, pago eliminado, linea eliminada), TODA la compra
    // vuelve a credito: asi la deuda que quede es visible y nunca se oculta tras la marca es_contado
    private function reconciliarContado(MovimientoCuenta $tocado): void
    {
        if (! $tocado->es_contado || ! $tocado->compra_id) {
            return;
        }

        $filas = MovimientoCuenta::where('compra_id', $tocado->compra_id)->where('es_contado', true)->get();
        if ($filas->isEmpty()) {
            return; // la compra de contado se anulo completa: no hay nada que revertir
        }
        $cargos = round((float) $filas->where('tipo', 'cargo')->sum('monto'), 2);
        $abonos = round((float) $filas->where('tipo', 'abono')->sum('monto'), 2);

        if ($filas->isEmpty() || $cargos !== $abonos || $cargos <= 0) {
            MovimientoCuenta::where('compra_id', $tocado->compra_id)->where('es_contado', true)->update(['es_contado' => false]);

            activity()->causedBy(auth()->user())->performedOn($tocado)
                ->withProperties(['compra_id' => $tocado->compra_id, 'cargos' => $cargos, 'abonos' => $abonos])
                ->log('contado_revertido_a_credito');
        }
    }

    // Un pago es UNA fila con el monto completo, ligada al plan (no a una
    // cuota). "Llenar y desbordar" lo hace recalcularCascada(): la cuota vigente
    // se completa primero y el excedente pasa a la siguiente; lo que sobre de
    // cubrir TODAS las cuotas se queda en la misma fila (nunca se pierde dinero)
    private function aplicarAbonoAPlan(array $datosBase, float $monto, PlanFinanciamiento $plan, bool $llevaComprobante): MovimientoCuenta
    {
        $fila = MovimientoCuenta::create([
            ...$datosBase,
            'monto' => $monto,
            'plan_financiamiento_id' => $plan->id,
            'estado_validacion' => $llevaComprobante ? 'pendiente' : null,
        ]);

        $plan->recalcularCascada();

        return $fila;
    }

    public function update(Request $request, MovimientoCuenta $movimiento, SincronizaPlanConCargos $sincronizaPlan)
    {
        $esCargo = $movimiento->tipo === 'cargo';
        $esGestion = $movimiento->tipo === 'gestion';
        $requiereMonto = ! $esCargo && ! $esGestion;

        $validated = $request->validate([
            'fecha' => ['required', 'date'],
            'descripcion' => ['required', 'string', 'max:255'],
            'tipo_contacto' => [Rule::requiredIf($esGestion), 'nullable', 'in:llamada,whatsapp,visita,otro'],
            'fecha_prometida' => ['nullable', 'date'],
            'moneda' => ['required', 'in:usd,ves'],
            'tasa_cambio' => ['nullable', 'numeric', 'min:0.0001'],
            'cantidad' => [Rule::requiredIf($esCargo), 'nullable', 'numeric', 'min:0.01'],
            'precio_unitario' => [Rule::requiredIf($esCargo), 'nullable', 'numeric', 'min:0.01'],
            'modalidad_precio' => [Rule::requiredIf($esCargo), 'nullable', 'in:divisa,bcv'],
            'plazo_meses' => [Rule::requiredIf($esCargo), 'nullable', 'integer', 'min:1'],
            'frecuencia_pago' => [Rule::requiredIf($esCargo), 'nullable', 'in:semanal,quincenal,mensual'],
            'monto' => [Rule::requiredIf($requiereMonto), 'nullable', 'numeric', 'min:0.01'],
            'metodo_pago' => [Rule::requiredIf($requiereMonto), 'nullable', 'in:efectivo,zelle,binance,transferencia,pago_movil,bancamiga_divisa,punto_venta,intercambio,devolucion'],
            'referencia' => [Rule::requiredIf($requiereMonto && $request->input('metodo_pago') !== 'efectivo'), 'nullable', 'string', 'max:255'],
            'comentario' => [Rule::requiredIf(! $esCargo), 'nullable', 'string', 'max:1000'],
            'comprobante' => ['nullable', 'image', 'max:5120'],
            'foto_producto' => ['nullable', 'image', 'max:5120'],
            'pendiente_entrega' => ['nullable', 'boolean'],
            'motivo_edicion' => ['required', 'string', 'max:500'],
        ], [
            'comentario.required' => 'comentario requerido',
            'monto.required' => 'monto requerido',
            'metodo_pago.required' => 'metodo de pago requerido',
            'referencia.required' => 'referencia requerida para este metodo de pago',
            'cantidad.required' => 'cantidad requerida',
            'precio_unitario.required' => 'precio unitario requerido',
            'plazo_meses.required' => 'plazo requerido',
            'frecuencia_pago.required' => 'frecuencia de pago requerida',
            'motivo_edicion.required' => 'motivo de edicion requerido',
        ]);

        $monto = $esCargo
            ? $validated['cantidad'] * $validated['precio_unitario']
            : ($validated['monto'] ?? 0);

        $antes = $movimiento->only([
            'fecha', 'descripcion', 'tipo_contacto', 'fecha_prometida', 'cantidad', 'precio_unitario',
            'modalidad_precio', 'plazo_meses', 'frecuencia_pago', 'monto', 'moneda', 'tasa_cambio',
            'metodo_pago', 'referencia', 'comentario', 'pendiente_entrega',
        ]);

        // el plan de financiamiento solo se toca si cambia el monto de la linea; un 422 del
        // recalculo (p. ej. nuevo total menor a lo abonado) deshace tambien la edicion
        $cambiaMonto = $esCargo && round((float) $monto, 2) !== round((float) $movimiento->monto, 2);

        DB::transaction(function () use ($request, $movimiento, $validated, $esCargo, $esGestion, $monto, $cambiaMonto, $sincronizaPlan) {
            $movimiento->update([
                'fecha' => $validated['fecha'],
                'descripcion' => $validated['descripcion'],
                'tipo_contacto' => $esGestion ? $validated['tipo_contacto'] : $movimiento->tipo_contacto,
                'fecha_prometida' => $esGestion ? ($validated['fecha_prometida'] ?? null) : $movimiento->fecha_prometida,
                'cantidad' => $esCargo ? $validated['cantidad'] : null,
                'precio_unitario' => $esCargo ? $validated['precio_unitario'] : null,
                'modalidad_precio' => $esCargo ? $validated['modalidad_precio'] : null,
                'plazo_meses' => $esCargo ? $validated['plazo_meses'] : null,
                'frecuencia_pago' => $esCargo ? $validated['frecuencia_pago'] : null,
                'monto' => $monto,
                'moneda' => $validated['moneda'],
                'tasa_cambio' => $validated['tasa_cambio'] ?? null,
                // una compra sin metodo conserva lo que tenia (nunca se inyecta un valor); el formulario ya no preselecciona
                'metodo_pago' => $validated['metodo_pago'] ?? ($esCargo ? $movimiento->metodo_pago : null),
                'referencia' => ($validated['metodo_pago'] ?? null) !== 'efectivo' ? ($validated['referencia'] ?? null) : null,
                'comentario' => $validated['comentario'] ?? null,
                // solo los cargos; volver a marcar "pendiente" borra la entrega anterior
                ...($esCargo && $request->has('pendiente_entrega')
                    ? ['pendiente_entrega' => $request->boolean('pendiente_entrega')]
                        + ($request->boolean('pendiente_entrega') ? ['entregado_en' => null, 'entregado_por' => null] : [])
                    : []),
            ]);

            if ($cambiaMonto) {
                $sincronizaPlan->alCambiarMonto($movimiento);
            }
        });

        // editar el monto de un abono de plan reparte de nuevo la cascada
        $movimiento->planDeAbono()?->recalcularCascada();

        $this->reconciliarContado($movimiento->fresh());

        if ($request->hasFile('comprobante')) {
            $this->adjuntarComprimida($movimiento, $request->file('comprobante'), 'comprobantes');

            // abonos creados antes de que este campo existiera (o a los que se les
            // adjunta comprobante por primera vez aqui) nunca tuvieron oportunidad
            // de nacer "pendiente" -- se corrige al momento en que de verdad
            // adquieren un comprobante, sin pisar un estado ya decidido
            if ($movimiento->tipo === 'abono' && $movimiento->estado_validacion === null) {
                $movimiento->update(['estado_validacion' => 'pendiente']);
            }
        }

        if ($esCargo && $request->hasFile('foto_producto')) {
            $this->adjuntarComprimida($movimiento, $request->file('foto_producto'), 'producto');
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($movimiento)
            ->withProperties([
                'motivo' => $validated['motivo_edicion'],
                'antes' => $antes,
                'despues' => $movimiento->only(array_keys($antes)),
            ])
            ->log('actualizacion_movimiento');

        return redirect()->route('clientes.show', $movimiento->cliente_id);
    }

    // Agregar seriales a una linea de cargo existente que tiene menos seriales vigentes que unidades: se piden
    // exactamente los que faltan, con las mismas reglas de la venta (normalizado, distintos, sin repetir un vigente)
    public function agregarSeriales(Request $request, MovimientoCuenta $movimiento)
    {
        abort_if($movimiento->tipo !== 'cargo', 422, 'Solo las lineas de cargo llevan seriales');

        $validated = $request->validate([
            'seriales' => ['required', 'array', 'min:1'],
            'seriales.*' => ['nullable', 'string', 'max:100'],
            // foto/PDF de donde se leyeron los seriales: queda en el expediente de la compra (tipo «Lista de seriales»)
            'archivo_seriales' => ['nullable', ...Expediente::REGLA_ARCHIVO],
        ], ['seriales.required' => 'Indica los seriales que faltan.']);

        $faltan = (int) floor((float) $movimiento->cantidad) - $movimiento->seriales()->count();
        abort_if($faltan < 1, 422, 'Esta linea ya tiene todos sus seriales');

        try {
            DB::transaction(function () use ($movimiento, $validated, $faltan, $request) {
                SerialesVenta::validar([['descripcion' => $movimiento->descripcion, 'cantidad' => $faltan, 'lleva_serial' => true, 'seriales' => $validated['seriales']]]);
                SerialesVenta::registrar($movimiento, $validated['seriales'], $request->user()->id);
            });
        } catch (ValidationException $e) {
            // la validacion habla de "productos.0.*" (el formulario de venta); aqui el campo es "seriales"
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => [str_replace('productos.0.', '', $k) => $m])->all());
        }

        if ($request->hasFile('archivo_seriales')) {
            app(Expediente::class)->adjuntar($movimiento->cliente_id, $movimiento->id, $request->file('archivo_seriales'), 'lista_seriales', 'Seriales leídos de este archivo', $request->user());
        }

        return redirect()->back();
    }

    // Corregir un serial mal digitado: misma normalizacion y unicidad que al venderlo, con huella en ActivityLog
    public function corregirSerial(Request $request, \App\Models\SerialProducto $serial)
    {
        $validated = $request->validate(['serial' => ['required', 'string', 'max:100']], ['serial.required' => 'El serial no puede quedar vacío.']);

        SerialesVenta::corregir($serial, $validated['serial'], $request->user());

        return redirect()->back();
    }

    // "Marcar entregado": cierra la venta adelantada. No toca monto, saldo ni plan
    public function entregar(Request $request, MovimientoCuenta $movimiento)
    {
        abort_if($movimiento->tipo !== 'cargo' || ! $movimiento->pendiente_entrega, 422, 'Este cargo no esta pendiente de entrega');

        $movimiento->update([
            'pendiente_entrega' => false,
            'entregado_en' => now(),
            'entregado_por' => $request->user()->id,
        ]);

        activity()
            ->causedBy($request->user())
            ->performedOn($movimiento)
            ->withProperties(['entregado_en' => $movimiento->entregado_en->toDateTimeString()])
            ->log('entrega_movimiento');

        return redirect()->back();
    }

    public function validar(Request $request, MovimientoCuenta $movimiento)
    {
        // requiere validacion cualquier abono electronico (metodo_pago != efectivo),
        // tenga o no comprobante adjunto -- abonos historicos importados antes del
        // flujo de comprobantes tambien necesitan conciliarse; efectivo nunca la
        // requiere (mismo criterio que estadoValidacionEfectivo en el frontend)
        abort_if($movimiento->tipo !== 'abono' || $movimiento->metodo_pago === 'efectivo', 422, 'Este movimiento no requiere validacion');
        // lo cobrado en la caja de ActivoPOS se concilia alla: aqui nace validado y no se puede volver a pendiente
        abort_if($movimiento->esDeActivoPos(), 422, 'Este pago se cobro en ActivoPOS: se concilia alla');

        $nuevoEstado = ($movimiento->estado_validacion ?? 'pendiente') === 'pendiente' ? 'validado' : 'pendiente';

        $movimiento->update([
            'estado_validacion' => $nuevoEstado,
            'validado_por' => $nuevoEstado === 'validado' ? auth()->id() : null,
            'validado_en' => $nuevoEstado === 'validado' ? now() : null,
        ]);

        return redirect()->back();
    }

    public function destroy(Request $request, MovimientoCuenta $movimiento, SincronizaPlanConCargos $sincronizaPlan)
    {
        $validated = $request->validate([
            'motivo' => ['required', 'string', 'max:1000'],
        ], [
            'motivo.required' => 'motivo requerido',
        ]);

        $clienteId = $movimiento->cliente_id;

        // soft-delete real (SoftDeletes ya excluye estos registros de cualquier
        // query normal: saldoPendiente/totalCobrado, tabla de Movimientos, PDF,
        // Resumen del dia, Cartelera y KPI todos usan Eloquent, nunca SQL crudo
        // sobre movimientos_cuenta) -- el registro sigue en la BD para auditoria,
        // nunca forceDelete
        // anular una linea del carrito recalcula o anula su plan; si el plan tiene abonos y era
        // la ultima linea (o el nuevo total no alcanza), el 422 deshace tambien el borrado
        DB::transaction(function () use ($request, $movimiento, $validated, $sincronizaPlan) {
            $movimiento->update([
                'motivo_eliminacion' => $validated['motivo'],
                'eliminado_por' => auth()->id(),
            ]);
            $movimiento->delete();

            if ($movimiento->tipo === 'cargo') {
                $sincronizaPlan->alAnularLinea($movimiento);
                // los seriales de la linea quedan libres (soft-delete) y pueden volver a registrarse
                SerialesVenta::liberarDeLinea($movimiento, $request->user(), 'linea de cargo eliminada: '.$validated['motivo']);

                if ($movimiento->es_contado) {
                    $this->ajustarPagoDeContado($movimiento, $validated['motivo']);
                }
            }
        });

        // anular un abono de plan libera lo que habia cubierto en las cuotas
        $movimiento->planDeAbono()?->recalcularCascada();

        $this->reconciliarContado($movimiento);

        return redirect()->route('clientes.show', $clienteId);
    }
}
