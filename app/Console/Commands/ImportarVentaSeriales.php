<?php

namespace App\Console\Commands;

use App\Http\Controllers\ClienteController;
use App\Http\Controllers\MovimientoCuentaController;
use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\Producto;
use App\Models\SerialProducto;
use App\Models\User;
use App\Services\SerialesVenta;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

// Importa UNA venta a credito con seriales (sin plan ni abonos) a un cliente desde un CSV.
// El alta del cliente y de la venta pasa por los MISMOS metodos que la pantalla
// (ClienteController::store y MovimientoCuentaController::store): aqui no hay formulas ni inserts propios.
// Sin --apply es un ensayo: no escribe nada.
class ImportarVentaSeriales extends Command
{
    private const ENCABEZADO = ['sku', 'producto', 'serial', 'precio_neto_usd'];

    // palabras que no identifican a un cliente al buscar nombres parecidos
    private const PALABRAS_GENERICAS = ['EMPRESA', 'EMPRESAS', 'GRUPO', 'INVERSIONES', 'COMERCIAL', 'CORPORACION', 'DE', 'DEL', 'LA', 'LOS', 'LAS', 'CA', 'C.A.', 'SA', 'S.A.'];

    protected $signature = 'ventas:importar-seriales
        {archivo : Ruta al CSV (sku,producto,serial,precio_neto_usd)}
        {--cliente= : Nombre del cliente}
        {--fecha= : Fecha de la venta, YYYY-MM-DD}
        {--usuario= : Id o email del usuario que registra}
        {--cedula= : Solo si el cliente se crea}
        {--telefono= : Solo si el cliente se crea, formato +58...}
        {--direccion= : Solo si el cliente se crea}
        {--cliente-nuevo : Crea el cliente aunque haya otros con nombre parecido (nunca si hay uno exacto)}
        {--plazo-meses=1 : La venta a credito exige plazo}
        {--frecuencia=mensual : semanal, quincenal o mensual}
        {--pendiente-entrega : Marca todas las lineas como pendientes de entrega}
        {--apply : Sin este flag es un ensayo que no escribe nada}';

    protected $description = 'Importa una venta a credito con seriales a un cliente desde un CSV (ensayo salvo --apply)';

    public function handle(): int
    {
        try {
            $usuario = $this->usuario();
            $fecha = $this->fecha();
            $lineas = $this->lineas((string) $this->argument('archivo'));
            [$cliente, $datosCliente] = $this->cliente();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $total = round(collect($lineas)->sum(fn (array $l) => $l['cantidad'] * $l['precio_unitario']), 2);
        $unidades = collect($lineas)->sum('cantidad');
        $problemas = $this->conflictos($lineas);

        $this->info($this->option('apply') ? 'APPLY' : 'ENSAYO (sin --apply no se escribe nada)');
        $this->line($cliente ? "Cliente existente: #{$cliente->id} {$cliente->nombre}" : "Cliente NUEVO: {$datosCliente['nombre']}");
        $this->line("Venta a crédito del {$fecha}, USD (divisa, sin tasa), sin plan, sin inicial y sin abonos. Registra: #{$usuario->id} {$usuario->name}");
        foreach ($lineas as $l) {
            $this->line(sprintf('  %2d x %10s = %11s  %s', $l['cantidad'], number_format($l['precio_unitario'], 2), number_format($l['cantidad'] * $l['precio_unitario'], 2), $l['descripcion']));
            $this->line('       '.implode(' ', $l['seriales']));
        }
        $this->line("Filas: {$unidades} · Líneas/productos: ".count($lineas)." · Seriales: {$unidades} · Total: ".number_format($total, 2, '.', ''));

        if ($problemas !== []) {
            foreach ($problemas as $p) {
                $this->error($p);
            }
            $this->error('No se escribió nada.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->info('Sin colisiones. Repite el comando con --apply para registrar.');

            return self::SUCCESS;
        }

        try {
            [$cliente, $cargos] = $this->aplicar($usuario, $fecha, $lineas, $cliente, $datosCliente);
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $mensaje) {
                $this->error($mensaje);
            }
            $this->error('No se escribió nada.');

            return self::FAILURE;
        }

        $this->info('VERIFICACIÓN');
        $this->line("Cliente #{$cliente->id} {$cliente->nombre}");
        $this->line("Venta (compra_id): {$cargos->first()->compra_id} · cargos #".$cargos->pluck('id')->implode(', #'));
        $this->line('Total de la venta: '.number_format((float) $cargos->sum('monto'), 2, '.', ''));
        $this->line('Saldo pendiente del cliente: '.number_format(MovimientoCuenta::saldoPendiente($cliente->id), 2, '.', ''));
        $this->line('Seriales creados: '.SerialProducto::whereIn('movimiento_cuenta_id', $cargos->pluck('id'))->count());

        return self::SUCCESS;
    }

    // todo o nada: cliente, venta, seriales y evento en una sola transaccion
    private function aplicar(User $usuario, string $fecha, array $lineas, ?Cliente $cliente, array $datosCliente): array
    {
        Auth::setUser($usuario);
        $archivo = basename((string) $this->argument('archivo'));
        $plazo = $this->option('plazo-meses');
        $frecuencia = $this->option('frecuencia');

        return DB::transaction(function () use ($usuario, $fecha, $lineas, $cliente, $datosCliente, $archivo, $plazo, $frecuencia) {
            if (! $cliente) {
                $ultimoCliente = (int) Cliente::withTrashed()->max('id');
                app(ClienteController::class)->store($this->peticion($usuario, $datosCliente));
                $cliente = Cliente::where('id', '>', $ultimoCliente)->sole();
            }

            $ultimo = (int) MovimientoCuenta::withTrashed()->max('id');
            app(MovimientoCuentaController::class)->store($this->peticion($usuario, [
                'tipo' => 'cargo',
                'cliente_id' => $cliente->id,
                'fecha' => $fecha,
                'productos' => $lineas,
                'modalidad_precio' => 'divisa',
                'plazo_meses' => $plazo,
                'frecuencia_pago' => $frecuencia,
                'es_contado' => false,
                'es_financiada' => false,
                'usa_plan_cuotas' => false,
            ]));
            $cargos = MovimientoCuenta::where('id', '>', $ultimo)->where('cliente_id', $cliente->id)->where('tipo', 'cargo')->orderBy('id')->get();

            activity()->causedBy($usuario)->performedOn($cliente)
                ->withProperties(['archivo' => $archivo, 'lineas' => $cargos->count(), 'seriales' => collect($lineas)->sum('cantidad')])
                ->log('importacion_seriales');

            return [$cliente, $cargos];
        });
    }

    private function peticion(User $usuario, array $datos): Request
    {
        return Request::create('/', 'POST', $datos)->setUserResolver(fn () => $usuario);
    }

    private function usuario(): User
    {
        $valor = trim((string) $this->option('usuario'));
        if ($valor === '') {
            throw new RuntimeException('falta --usuario (id o email del usuario que registra)');
        }
        $usuario = ctype_digit($valor) ? User::find((int) $valor) : User::where('email', $valor)->first();
        if (! $usuario || $usuario->rol_taller) {
            throw new RuntimeException("--usuario «{$valor}» no existe o es de solo Taller");
        }

        return $usuario;
    }

    private function fecha(): string
    {
        $fecha = (string) $this->option('fecha');
        if (Validator::make(['f' => $fecha], ['f' => 'required|date_format:Y-m-d'])->fails()) {
            throw new RuntimeException('falta --fecha o no tiene formato YYYY-MM-DD');
        }

        return $fecha;
    }

    // una linea de venta por producto, con un serial por unidad. Todo error lleva su numero de linea
    private function lineas(string $ruta): array
    {
        if (! is_file($ruta) || ($h = fopen($ruta, 'r')) === false) {
            throw new RuntimeException("No se encontró el archivo: {$ruta}");
        }

        $encabezado = fgetcsv($h, escape: '') ?: [];
        $encabezado[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($encabezado[0] ?? ''));
        if ($encabezado !== self::ENCABEZADO) {
            throw new RuntimeException('línea 1: encabezado incorrecto, se esperaba '.implode(',', self::ENCABEZADO));
        }

        $lineas = [];
        $vistos = [];
        $errores = [];
        for ($n = 2; ($fila = fgetcsv($h, escape: '')) !== false; $n++) {
            if ($fila === [null]) {
                continue;
            }
            if (count($fila) !== count(self::ENCABEZADO)) {
                $errores[] = "línea {$n}: se esperaban ".count(self::ENCABEZADO).' columnas';

                continue;
            }
            [, $producto, $serial, $precio] = array_map('trim', $fila);
            $serial = SerialesVenta::normalizar($serial);
            $clave = Producto::normalizarNombre($producto);

            if ($clave === '') {
                $errores[] = "línea {$n}: producto vacío";
            }
            if ($serial === '') {
                $errores[] = "línea {$n}: serial vacío";
            } elseif (isset($vistos[$serial])) {
                $errores[] = "línea {$n}: serial {$serial} repetido (ya está en la línea {$vistos[$serial]})";
            }
            $vistos[$serial] ??= $n;
            if (! is_numeric($precio) || (float) $precio <= 0) {
                $errores[] = "línea {$n}: precio «{$precio}» no es un número mayor que 0";

                continue;
            }
            if (isset($lineas[$clave]) && $lineas[$clave]['precio_unitario'] !== (float) $precio) {
                $errores[] = "línea {$n}: precio distinto para el mismo producto «{$producto}»";

                continue;
            }

            $lineas[$clave] ??= ['descripcion' => $producto, 'cantidad' => 0, 'precio_unitario' => (float) $precio, 'lleva_serial' => true, 'pendiente_entrega' => (bool) $this->option('pendiente-entrega'), 'seriales' => []];
            $lineas[$clave]['cantidad']++;
            $lineas[$clave]['seriales'][] = $serial;
        }
        fclose($h);

        if ($errores !== [] || $lineas === []) {
            throw new RuntimeException($errores === [] ? 'El CSV no tiene filas' : implode("\n", $errores));
        }

        return array_values($lineas);
    }

    /** @return array{0: ?Cliente, 1: array} cliente existente, o null con los datos para crearlo */
    private function cliente(): array
    {
        $nombre = trim((string) $this->option('cliente'));
        if ($nombre === '') {
            throw new RuntimeException('falta --cliente');
        }
        $normal = fn (string $t) => Producto::normalizarNombre(Str::ascii($t));
        $buscado = $normal($nombre);
        $todos = Cliente::orderBy('id')->get(['id', 'nombre']);

        $exactos = $todos->filter(fn (Cliente $c) => $normal($c->nombre) === $buscado);
        if ($exactos->count() === 1) {
            return [$exactos->first(), []];
        }

        $claves = array_values(array_diff(explode(' ', $buscado), self::PALABRAS_GENERICAS)) ?: [$buscado];
        $parecidos = $exactos->count() > 1 ? $exactos : $todos->filter(fn (Cliente $c) => Str::contains($normal($c->nombre), $claves));
        if ($parecidos->isNotEmpty() && ($exactos->isNotEmpty() || ! $this->option('cliente-nuevo'))) {
            throw new RuntimeException("Hay clientes parecidos a «{$nombre}»; no se elige ni se crea ninguno. Usa --cliente con el nombre exacto de uno, o --cliente-nuevo si es otro distinto:\n"
                .$parecidos->map(fn (Cliente $c) => "  #{$c->id} {$c->nombre}")->implode("\n"));
        }

        $datos = array_filter([
            'nombre' => $nombre,
            'cedula' => $this->option('cedula'),
            'telefono' => $this->option('telefono'),
            'direccion' => $this->option('direccion'),
        ], fn ($v) => filled($v));
        $validador = Validator::make($datos, ClienteController::reglasEdicion(), ClienteController::mensajesEdicion());
        if ($validador->fails()) {
            throw new RuntimeException('Datos del cliente nuevo: '.implode(' · ', $validador->errors()->all()));
        }

        return [null, [...$datos, 'nombre' => mb_strtoupper($nombre, 'UTF-8')]];
    }

    // lo que impide aplicar: productos que hoy no llevan serial y seriales ya vigentes (con su dueño)
    private function conflictos(array $lineas): array
    {
        $problemas = Producto::whereIn('nombre', array_map(fn ($l) => Producto::normalizarNombre($l['descripcion']), $lineas))
            ->where('lleva_serial', false)->pluck('nombre')
            ->map(fn (string $n) => "Conflicto: el producto «{$n}» ya existe con lleva_serial = false")->all();

        try {
            SerialesVenta::validar($lineas);
        } catch (ValidationException $e) {
            $problemas = [...$problemas, ...$e->validator->errors()->all()];
        }

        return $problemas;
    }
}
