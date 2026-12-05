<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\PlanFinanciamiento;
use App\Models\Producto;
use App\Models\SerialProducto;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

// Lote 12: comando ventas:importar-seriales (venta a credito con seriales desde CSV)
class ImportarVentaSerialesTest extends TestCase
{
    // mismo desglose del lote Garmin (unidades, precio), con seriales sinteticos
    private const LOTE = [[3, 945], [5, 693], [3, 693], [2, 693], [1, 693], [1, 693], [1, 693], [7, 437], [6, 437], [3, 437], [1, 437]];

    private User $usuario;

    private array $temporales = [];

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->usuario = User::factory()->create();
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->temporales);
        parent::tearDown();
    }

    private function filas(): array
    {
        $filas = [];
        $n = 0;
        foreach (self::LOTE as $i => [$cantidad, $precio]) {
            for ($u = 0; $u < $cantidad; $u++) {
                $filas[] = ["S$i", "Reloj Demo $i (S$i)", sprintf('T%04d', ++$n), $precio];
            }
        }

        return $filas;
    }

    private function csv(?array $filas = null, string $encabezado = 'sku,producto,serial,precio_neto_usd'): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'lote');
        file_put_contents($ruta, $encabezado."\n".implode("\n", array_map(fn ($f) => implode(',', $f), $filas ?? $this->filas()))."\n");

        return $this->temporales[] = $ruta;
    }

    private function importar(string $archivo, bool $apply = false, array $opciones = []): array
    {
        $codigo = Artisan::call('ventas:importar-seriales', [
            'archivo' => $archivo, '--cliente' => 'Empresa Polar', '--fecha' => '2026-12-04',
            '--usuario' => (string) $this->usuario->id, '--apply' => $apply, ...$opciones,
        ]);

        return [$codigo, Artisan::output()];
    }

    private function conteos(): array
    {
        return [Cliente::withTrashed()->count(), Producto::count(), MovimientoCuenta::withTrashed()->count(), SerialProducto::withTrashed()->count(), Activity::count()];
    }

    public function test_el_ensayo_reporta_el_plan_y_no_escribe_nada(): void
    {
        $antes = $this->conteos();

        [$codigo, $salida] = $this->importar($this->csv());

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('Filas: 33 · Líneas/productos: 11 · Seriales: 33 · Total: 19273.00', $salida);
        $this->assertStringContainsString('Cliente NUEVO: EMPRESA POLAR', $salida);
        $this->assertStringContainsString('T0033', $salida);
        $this->assertSame($antes, $this->conteos());
    }

    public function test_apply_crea_cliente_venta_y_seriales(): void
    {
        [$codigo, $salida] = $this->importar($this->csv(), true);

        $this->assertSame(0, $codigo, $salida);
        $cliente = Cliente::sole();
        $this->assertSame('EMPRESA POLAR', $cliente->nombre);
        $cargos = MovimientoCuenta::orderBy('id')->get();
        $this->assertCount(11, $cargos);
        $this->assertSame(['cargo'], $cargos->pluck('tipo')->unique()->all());
        $this->assertCount(1, $cargos->pluck('compra_id')->unique());
        $this->assertEquals(19273, $cargos->sum('monto'));
        $this->assertEquals(19273, MovimientoCuenta::saldoPendiente($cliente->id));
        $this->assertEquals([$this->usuario->id], $cargos->pluck('registrado_por')->unique()->all());
        $this->assertSame(['2026-12-04'], $cargos->map(fn ($c) => $c->fecha->toDateString())->unique()->all());
        $this->assertFalse((bool) $cargos[0]->pendiente_entrega);
        $this->assertNull($cargos[0]->tasa_cambio);
        $this->assertSame(0, PlanFinanciamiento::count());
        $this->assertSame(33, SerialProducto::count());
        foreach (self::LOTE as $i => [$cantidad]) {
            $this->assertSame($cantidad, SerialProducto::where('movimiento_cuenta_id', $cargos[$i]->id)->count(), "S$i");
            $this->assertSame("Reloj Demo $i (S$i)", $cargos[$i]->descripcion);
        }
        $this->assertSame(11, Producto::where('lleva_serial', true)->count());

        $evento = Activity::where('description', 'importacion_seriales')->sole();
        $this->assertSame($this->usuario->id, (int) $evento->causer_id);
        $this->assertSame($cliente->id, (int) $evento->subject_id);
        $this->assertEquals(['archivo', 'lineas', 'seriales'], array_keys($evento->properties->toArray()));
        $this->assertStringContainsString('Saldo pendiente del cliente: 19273.00', $salida);
        $this->assertStringContainsString('Seriales creados: 33', $salida);
    }

    public function test_el_csv_real_del_lote_cuadra_y_se_aplica(): void
    {
        $real = base_path('.doc/prompts/garmin_polar_seriales.csv');
        if (! is_file($real)) {
            $this->markTestSkipped('El CSV real no se versiona.');
        }

        [$codigo, $salida] = $this->importar($real, true);

        $this->assertSame(0, $codigo, $salida);
        $this->assertSame(11, MovimientoCuenta::count());
        $this->assertSame(33, SerialProducto::count());
        $this->assertEquals(19273, MovimientoCuenta::saldoPendiente(Cliente::sole()->id));
        $porSku = MovimientoCuenta::all()->mapWithKeys(fn ($c) => [
            preg_replace('/.*\((.+)\)$/', '$1', $c->descripcion) => SerialProducto::where('movimiento_cuenta_id', $c->id)->count(),
        ])->sortKeys()->all();
        $this->assertSame([
            '010-02969-01' => 3, '010-02970-00' => 3, '010-02970-01' => 2, '010-02970-02' => 5, '010-02971-00' => 1, '010-02971-01' => 1,
            '010-02971-02' => 1, '010-03920-10' => 7, '010-03920-11' => 3, '010-03920-12' => 1, '010-03920-13' => 6,
        ], $porSku);
    }

    public function test_el_segundo_apply_se_niega_y_no_cambia_nada(): void
    {
        $archivo = $this->csv();
        $this->importar($archivo, true);
        $antes = $this->conteos();

        [$codigo, $salida] = $this->importar($archivo, true);

        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('El serial T0001 ya está registrado en la venta del 04/12/2026', $salida);
        $this->assertStringContainsString('a EMPRESA POLAR', $salida);
        $this->assertSame($antes, $this->conteos());
    }

    public function test_un_serial_de_otra_venta_se_reporta_con_su_dueno(): void
    {
        $this->importar($this->csv([['X', 'Otro (X)', 't0005', 10]]), true, ['--cliente' => 'Juan Rojas']);
        $antes = $this->conteos();

        foreach ([false, true] as $apply) {
            [$codigo, $salida] = $this->importar($this->csv(), $apply);
            $this->assertSame(1, $codigo);
            $this->assertStringContainsString('T0005', $salida);
            $this->assertStringContainsString('a JUAN ROJAS', $salida);
        }
        $this->assertSame($antes, $this->conteos());
    }

    public function test_producto_sin_lleva_serial_es_conflicto(): void
    {
        Producto::create(['nombre' => 'RELOJ DEMO 0 (S0)', 'veces_usado' => 1, 'lleva_serial' => false]);
        $antes = $this->conteos();

        [$codigo, $salida] = $this->importar($this->csv(), true);

        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('lleva_serial = false', $salida);
        $this->assertSame($antes, $this->conteos());
    }

    public function test_csv_invalido_dice_la_linea_y_no_escribe(): void
    {
        $casos = [
            'línea 3: serial vacío' => $this->csv([['A', 'P', 'U1', 5], ['A', 'P', ' ', 5]]),
            'línea 3: serial U1 repetido' => $this->csv([['A', 'P', 'U1', 5], ['A', 'P', 'u1', 5]]),
            'línea 2: precio «abc»' => $this->csv([['A', 'P', 'U1', 'abc']]),
            'línea 2: precio «0»' => $this->csv([['A', 'P', 'U1', 0]]),
            'línea 3: precio distinto' => $this->csv([['A', 'P', 'U1', 5], ['A', 'P', 'U2', 6]]),
            'línea 1: encabezado incorrecto' => $this->csv(null, 'sku,producto,serie,precio'),
        ];
        $antes = $this->conteos();

        foreach ($casos as $mensaje => $archivo) {
            [$codigo, $salida] = $this->importar($archivo, true);
            $this->assertSame(1, $codigo, $mensaje);
            $this->assertStringContainsString($mensaje, $salida);
        }
        $this->assertSame($antes, $this->conteos());
    }

    public function test_un_error_a_mitad_del_apply_no_deja_nada(): void
    {
        $creados = 0;
        SerialProducto::creating(function () use (&$creados) {
            if (++$creados === 20) {
                throw new \LogicException('fallo simulado');
            }
        });
        $antes = $this->conteos();

        try {
            $this->importar($this->csv(), true);
            $this->fail('debia fallar');
        } catch (\LogicException $e) {
            $this->assertSame('fallo simulado', $e->getMessage());
        }
        $this->assertSame($antes, $this->conteos());
    }

    public function test_clientes_parecidos_detienen_y_se_listan(): void
    {
        Cliente::create(['nombre' => 'EMPRESA POLAR C.A.']);
        Cliente::create(['nombre' => 'POLAR EMPRESAS']);
        $antes = $this->conteos();

        [$codigo, $salida] = $this->importar($this->csv(), true);

        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('EMPRESA POLAR C.A.', $salida);
        $this->assertStringContainsString('POLAR EMPRESAS', $salida);
        $this->assertSame($antes, $this->conteos());
    }

    public function test_cliente_nuevo_se_confirma_explicitamente_si_hay_un_parecido(): void
    {
        $persona = Cliente::create(['nombre' => 'JOSE CAMPOS POLAR']);
        $this->assertSame(1, $this->importar($this->csv(), true)[0]);

        [$codigo, $salida] = $this->importar($this->csv(), true, ['--cliente-nuevo' => true]);

        $this->assertSame(0, $codigo, $salida);
        $this->assertSame(0, MovimientoCuenta::where('cliente_id', $persona->id)->count());
        $this->assertSame(11, MovimientoCuenta::where('cliente_id', Cliente::where('nombre', 'EMPRESA POLAR')->sole()->id)->count());
    }

    public function test_cliente_exacto_se_reutiliza_sin_acentos_ni_espacios(): void
    {
        $existente = Cliente::create(['nombre' => 'EMPRÉSA  POLAR']);

        [$codigo, $salida] = $this->importar($this->csv(), true);

        $this->assertSame(0, $codigo, $salida);
        $this->assertSame($existente->id, Cliente::sole()->id);
        $this->assertSame(11, MovimientoCuenta::where('cliente_id', $existente->id)->count());
    }

    public function test_faltantes_y_datos_invalidos_fallan_en_el_ensayo(): void
    {
        $archivo = $this->csv();
        foreach ([
            'falta --cliente' => ['--cliente' => ''],
            'falta --fecha' => ['--fecha' => '04/12/2026'],
            'falta --usuario' => ['--usuario' => ''],
            'La cedula solo debe contener numeros' => ['--cedula' => 'J-123'],
        ] as $mensaje => $opciones) {
            [$codigo, $salida] = $this->importar($archivo, false, $opciones);
            $this->assertSame(1, $codigo, $mensaje);
            $this->assertStringContainsString($mensaje, $salida);
        }
        $this->assertSame(0, Cliente::count());
    }

    public function test_pendiente_entrega_y_usuario_por_email(): void
    {
        [$codigo, $salida] = $this->importar($this->csv(), true, ['--usuario' => $this->usuario->email, '--pendiente-entrega' => true]);

        $this->assertSame(0, $codigo, $salida);
        $this->assertSame(11, MovimientoCuenta::where('pendiente_entrega', true)->count());
    }

    public function test_eliminar_la_venta_por_pantalla_libera_los_seriales_y_permite_reimportar(): void
    {
        $archivo = $this->csv();
        $this->importar($archivo, true);

        foreach (MovimientoCuenta::pluck('id') as $id) {
            $this->actingAs($this->usuario)->delete("/movimientos/$id", ['motivo' => 'importacion errada'])->assertRedirect();
        }
        $this->assertSame(0, SerialProducto::count());
        $this->assertEquals(0, MovimientoCuenta::saldoPendiente(Cliente::sole()->id));

        [$codigo, $salida] = $this->importar($archivo, true);

        $this->assertSame(0, $codigo, $salida);
        $this->assertSame(33, SerialProducto::count());
        $this->assertEquals(19273, MovimientoCuenta::saldoPendiente(Cliente::sole()->id));
    }
}
