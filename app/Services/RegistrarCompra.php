<?php

namespace App\Services;

use App\Models\MovimientoCuenta;
use App\Models\PlanFinanciamiento;
use App\Models\Producto;
use App\Models\SerialProducto;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Alta de una compra (el "carrito": una linea de cargo por producto unidas por compra_id), a credito o de contado,
 * con su plan de cuotas / plan de financiamiento / pago inicial y sus seriales. Camino UNICO para:
 *  - el formulario web (MovimientoCuentaController::store), que valida el request y llama aqui sin opciones: el
 *    comportamiento es exactamente el de antes de extraerlo;
 *  - la API del puente ActivoPOS (Api\ActivoPosController::venta), que pasa $opciones (origen, referencia, ticket,
 *    seriales tolerantes, inicial sin plan). Con `plan` (contrato v1.2) la API llama con $esFinanciada = true y los
 *    mismos campos del formulario: la inicial del plan lleva la marca de origen y queda validada.
 *
 * $validated tiene la forma del formulario web: cliente_id, fecha, productos[] (descripcion, cantidad,
 * precio_unitario, pendiente_entrega?, lleva_serial?, seriales?), modalidad_precio, plazo_meses, frecuencia_pago,
 * tasa_cambio?, usa_plan_cuotas?, cuotas[]?, monto_inicial?, metodo_pago_inicial?, numero_cuotas_financiamiento?,
 * porcentaje_mora?.
 */
class RegistrarCompra
{
    private const DIAS_POR_FRECUENCIA = ['semanal' => 7, 'quincenal' => 15, 'mensual' => 30];

    public function __construct(private ImagenUploadService $imagenUploadService)
    {
    }

    /**
     * @param  array{
     *   origen?: string, referencia_externa?: string, ticket_externo?: ?string, lineas_externas?: array<int, ?string>,
     *   seriales_tolerantes?: bool, inicial_sin_plan?: ?float, comentario_pago?: ?string, pago_validado?: bool,
     * }  $opciones
     * @return array{primero: MovimientoCuenta, movimientos: Collection<int, MovimientoCuenta>, pago: ?MovimientoCuenta,
     *   plan: ?PlanFinanciamiento, compra_id: string, seriales_pendientes: int, avisos: list<string>}
     */
    public function registrar(array $validated, bool $esFinanciada, bool $esContado, float $montoTotal, ?User $usuario, ?UploadedFile $foto = null, bool $usaPlanCuotas = false, array $opciones = []): array
    {
        return DB::transaction(function () use ($validated, $esFinanciada, $esContado, $montoTotal, $usuario, $foto, $usaPlanCuotas, $opciones) {
            $avisos = [];
            $pendientes = 0;

            if (! empty($opciones['seriales_tolerantes'])) {
                // API: un serial repetido o faltante NO rechaza la venta -- esa unidad queda "pendiente de serial"
                [$validated['productos'], $avisos, $pendientes] = $this->depurarSeriales($validated['productos']);
            } else {
                // seriales: cantidad exacta, distintos y sin repetir un vigente; dentro de la transaccion
                // para que la comprobacion y el alta vayan juntas (el indice unico es el respaldo)
                SerialesVenta::validar($validated['productos']);
            }

            // campos del puente (solo los manda la API); en el formulario web la columna toma su default 'kredix'
            $marcaOrigen = isset($opciones['origen']) ? array_filter([
                'origen' => $opciones['origen'],
                'ticket_externo' => $opciones['ticket_externo'] ?? null,
            ], fn ($v) => $v !== null) : [];

            // fecha/modalidad/plazo/frecuencia se comparten entre todos los productos
            // del mismo envio; cada uno crea su propio registro tipo=cargo
            // independiente -- el plan de cuotas y la foto (si se adjunto) quedan
            // en el primero. compra_id une las lineas del mismo envio (el
            // "carrito"): es lo que permite financiar el total de la operacion
            // sin perder el detalle por producto
            $compraId = (string) Str::uuid();

            $movimientos = collect($validated['productos'])->map(function (array $producto, int $i) use ($validated, $compraId, $esContado, $usuario, $marcaOrigen, $opciones) {
                $catalogo = Producto::firstOrCreate(
                    ['nombre' => Producto::normalizarNombre($producto['descripcion'])],
                    ['veces_usado' => 0]
                );
                $catalogo->increment('veces_usado');
                // "lleva serial" se aprende al MARCARLO: la proxima vez que se venda este articulo sale marcado.
                // Desmarcarlo en una venta NO lo quita del catalogo (eso seria desde la edicion del articulo)
                if (! empty($producto['lleva_serial'])) {
                    $catalogo->update(['lleva_serial' => true]);
                }

                return MovimientoCuenta::create([
                    'cliente_id' => $validated['cliente_id'],
                    'compra_id' => $compraId,
                    'fecha' => $validated['fecha'],
                    'tipo' => 'cargo',
                    'descripcion' => $producto['descripcion'],
                    'cantidad' => $producto['cantidad'],
                    'precio_unitario' => $producto['precio_unitario'],
                    'modalidad_precio' => $validated['modalidad_precio'],
                    'plazo_meses' => $esContado ? null : $validated['plazo_meses'],
                    'frecuencia_pago' => $esContado ? null : $validated['frecuencia_pago'],
                    'monto' => $producto['cantidad'] * $producto['precio_unitario'],
                    'pendiente_entrega' => (bool) ($producto['pendiente_entrega'] ?? false),
                    'es_contado' => $esContado,
                    'moneda' => 'usd',
                    'tasa_cambio' => $validated['tasa_cambio'] ?? null,
                    'registrado_por' => $usuario?->id,
                    ...$marcaOrigen,
                    // la referencia externa (idempotencia) solo en la primera linea: es unica con origen
                    ...($marcaOrigen && $i === 0 && isset($opciones['referencia_externa']) ? ['referencia_externa' => $opciones['referencia_externa']] : []),
                    ...($marcaOrigen && isset($opciones['lineas_externas'][$i]) ? ['linea_externa' => (string) $opciones['lineas_externas'][$i]] : []),
                ]);
            });

            $primero = $movimientos->first();

            // un renglon de serial por unidad, ligado a SU linea de cargo
            foreach ($validated['productos'] as $i => $producto) {
                if (! empty($producto['lleva_serial'])) {
                    SerialesVenta::registrar($movimientos[$i], $producto['seriales'] ?? [], $usuario?->id);
                }
            }

            if ($foto) {
                $rutaComprimida = $this->imagenUploadService->comprimir($foto);
                $primero->addMedia($rutaComprimida)->usingFileName($foto->getClientOriginalName())->toMediaCollection('producto');
            }

            if (! $esContado && $usaPlanCuotas) {
                foreach ($validated['cuotas'] as $cuota) {
                    $primero->planCuotas()->create([
                        'numero_cuota' => $cuota['numero_cuota'],
                        'monto_sugerido' => $cuota['monto_sugerido'],
                        'fecha_esperada' => $cuota['fecha_esperada'],
                    ]);
                }
            }

            $marcaPago = $this->marcaPago($marcaOrigen, $opciones, $usuario);
            $pago = null;
            $plan = null;

            if ($esContado) {
                // sin plan ni cuotas: un abono por el total, por el mismo camino que la inicial del plan
                $pago = $this->registrarPagoInicial($primero, $montoTotal, $validated, $usuario, [
                    'descripcion' => 'Pago de contado - '.$primero->descripcion.($movimientos->count() > 1 ? ' (+'.($movimientos->count() - 1).' más)' : ''),
                    'comentario' => $opciones['comentario_pago'] ?? 'Venta de contado (pago completo)',
                    'es_contado' => true,
                    // mismo compra_id que sus lineas: permite reconciliar el grupo si luego se edita o se borra algo
                    'compra_id' => $compraId,
                    ...$marcaPago,
                ]);

                activity()->causedBy($usuario)->performedOn($primero)
                    ->withProperties(['compra_id' => $compraId, 'total' => $montoTotal, 'metodo_pago' => $validated['metodo_pago_inicial'] ?? null, 'lineas' => $movimientos->count()] + ($marcaOrigen ? ['origen' => $marcaOrigen['origen'], 'referencia_externa' => $opciones['referencia_externa'] ?? null] : []))
                    ->log('venta_contado');
            } elseif ($esFinanciada) {
                // web: sin marca (inicial como siempre); API: la inicial ya se cobro en ActivoPOS -> origen + validada
                [$plan, $pago] = $this->crearPlanFinanciamiento($primero, $validated, $usuario, $marcaPago ? [
                    'comentario' => $opciones['comentario_pago'] ?? 'Inicial pactada al financiar la venta',
                    ...$marcaPago,
                ] : []);
            } elseif (($opciones['inicial_sin_plan'] ?? 0) > 0) {
                // solo la API: credito simple (sin plan de financiamiento) con una inicial ya cobrada en la caja de
                // ActivoPOS. Es un abono normal ligado a la compra; reduce el saldo como cualquier abono
                $pago = $this->registrarPagoInicial($primero, (float) $opciones['inicial_sin_plan'], $validated, $usuario, [
                    'descripcion' => "Inicial - {$primero->descripcion}",
                    'comentario' => $opciones['comentario_pago'] ?? 'Inicial de la venta a credito',
                    'compra_id' => $compraId,
                    ...$marcaPago,
                ]);
            }

            return [
                'primero' => $primero,
                'movimientos' => $movimientos,
                'pago' => $pago,
                'plan' => $plan,
                'compra_id' => $compraId,
                'seriales_pendientes' => $pendientes,
                'avisos' => $avisos,
            ];
        });
    }

    // lo cobrado en ActivoPOS ya entro a una caja: queda validado (nunca pendiente en Conciliacion) y marcado por origen
    private function marcaPago(array $marcaOrigen, array $opciones, ?User $usuario): array
    {
        if (! $marcaOrigen) {
            return [];
        }

        return $marcaOrigen + (! empty($opciones['pago_validado']) ? [
            'estado_validacion' => 'validado',
            'validado_por' => $usuario?->id,
            'validado_en' => now(),
        ] : []);
    }

    /**
     * Modo tolerante (API): deja en cada linea solo los seriales validos -- normalizados, no vacios, sin repetir en la
     * venta ni un vigente, como maximo uno por unidad. Lo que no entra se informa en avisos y esa unidad queda
     * "pendiente de serial" (se carga despues con movimientos.seriales.store).
     *
     * @return array{0: array, 1: list<string>, 2: int} productos depurados, avisos, unidades pendientes de serial
     */
    private function depurarSeriales(array $productos): array
    {
        $avisos = [];
        $pendientes = 0;
        $vistos = [];

        foreach ($productos as $i => $linea) {
            if (empty($linea['lleva_serial'])) {
                continue;
            }

            $unidades = (int) $linea['cantidad'];
            $validos = [];
            foreach (array_values($linea['seriales'] ?? []) as $serial) {
                $serial = SerialesVenta::normalizar((string) $serial);
                if ($serial === '') {
                    continue;
                }
                if (isset($vistos[$serial])) {
                    $avisos[] = "El serial {$serial} viene repetido en esta venta: una unidad de «{$linea['descripcion']}» quedó pendiente de serial.";

                    continue;
                }
                $vistos[$serial] = true;
                if (SerialProducto::where('serial', $serial)->exists()) {
                    $avisos[] = "El serial {$serial} ya está registrado en otra venta de Kredix: una unidad de «{$linea['descripcion']}» quedó pendiente de serial.";

                    continue;
                }
                if (count($validos) >= $unidades) {
                    $avisos[] = "El serial {$serial} sobra (más seriales que unidades de «{$linea['descripcion']}»): no se guardó.";

                    continue;
                }
                $validos[] = $serial;
            }

            $productos[$i]['seriales'] = $validos;
            $pendientes += $unidades - count($validos);
        }

        if ($pendientes > 0) {
            $avisos[] = "{$pendientes} unidad(es) quedaron pendientes de serial en Kredix.";
        }

        return [$productos, $avisos, $pendientes];
    }

    // Pago al registrar la venta: la inicial de un plan (con plan_financiamiento_id) o el pago total de una
    // venta de contado (sin plan). Es un abono normal: tasa de cambio y autor por transaccion
    private function registrarPagoInicial(MovimientoCuenta $cargo, float $monto, array $validated, ?User $usuario, array $extra): MovimientoCuenta
    {
        return MovimientoCuenta::create([
            'cliente_id' => $cargo->cliente_id,
            'fecha' => $cargo->fecha,
            'tipo' => 'abono',
            'monto' => $monto,
            'moneda' => 'usd',
            'metodo_pago' => $validated['metodo_pago_inicial'] ?? null,
            'tasa_cambio' => $validated['tasa_cambio'] ?? null,
            'registrado_por' => $usuario?->id,
            ...$extra,
        ]);
    }

    // Nueva compra financiada en un solo paso: el Cargo ya existe (creado por el
    // caller), aqui se crea el plan, la inicial (abono normal SIN cuota_id -- ya
    // redujo el monto a financiar antes de generar las cuotas) y las N cuotas
    // restantes sobre el saldo remanente. $marcaInicial (solo la API) se suma a la inicial: origen, validacion y
    // comentario «Cobrado en ActivoPOS · Ticket …»
    /** @return array{0: PlanFinanciamiento, 1: ?MovimientoCuenta} el plan y la inicial (si hubo) */
    private function crearPlanFinanciamiento(MovimientoCuenta $cargo, array $validated, ?User $usuario, array $marcaInicial = []): array
    {
        // total del carrito (todas las lineas con el mismo compra_id), no solo
        // el cargo que sostiene el plan -- misma fuente que usan la mora y la
        // ficha del cliente, para que nunca puedan discrepar
        $montoTotal = PlanFinanciamiento::montoTotalDeCompra($cargo);
        $montoInicial = (float) $validated['monto_inicial'];
        $numeroCuotas = (int) $validated['numero_cuotas_financiamiento'];
        $montoAFinanciar = round($montoTotal - $montoInicial, 2);

        $plan = PlanFinanciamiento::crearParaCargo($cargo, [
            'monto_inicial' => $montoInicial,
            'porcentaje_mora' => $validated['porcentaje_mora'],
            'frecuencia_pago' => $validated['frecuencia_pago'],
            'numero_cuotas' => $numeroCuotas,
        ]);

        $inicial = null;
        if ($montoInicial > 0) {
            $inicial = $this->registrarPagoInicial($cargo, $montoInicial, $validated, $usuario, [
                'descripcion' => "Inicial - {$cargo->descripcion}",
                'plan_financiamiento_id' => $plan->id,
                'es_inicial' => true,
                'comentario' => 'Inicial pactada al financiar la venta',
                ...$marcaInicial,
            ]);
        }

        $dias = self::DIAS_POR_FRECUENCIA[$validated['frecuencia_pago']] ?? 30;
        foreach (PlanFinanciamiento::repartirCuotas($montoAFinanciar, $numeroCuotas) as $i => $montoPactado) {
            $numero = $i + 1;

            $plan->cuotas()->create([
                'numero' => $numero,
                'monto_pactado' => $montoPactado,
                'fecha_vencimiento' => $cargo->fecha->copy()->addDays($dias * $numero),
            ]);
        }

        return [$plan, $inicial];
    }
}
