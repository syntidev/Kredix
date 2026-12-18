<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\Prospecto200k;
use App\Models\User;
use App\Services\CalidadDatosClientes;
use Illuminate\Support\Facades\Artisan;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

// Calidad lote 2: la cedula decide el match de prospectos, Atencion hoy por prioridad, una sola cifra de
// "clientes con saldo", referencias reales en pagos nuevos y responsable en lote. Datos inventados.
class CalidadLote2Test extends TestCase
{
    private User $admin;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->admin = User::factory()->create(['name' => 'Admin', 'es_admin' => true]);
        $this->operador = User::factory()->create(['name' => 'Operador']);
    }

    private function cargo(Cliente $c, float $monto, string $fecha = '2026-11-01'): MovimientoCuenta
    {
        return MovimientoCuenta::create([
            'cliente_id' => $c->id, 'fecha' => $fecha, 'tipo' => 'cargo', 'descripcion' => 'Bici', 'cantidad' => 1,
            'precio_unitario' => $monto, 'monto' => $monto, 'moneda' => 'usd', 'modalidad_precio' => 'divisa',
            'plazo_meses' => 1, 'frecuencia_pago' => 'mensual', 'registrado_por' => $this->admin->id,
        ]);
    }

    private function abono(Cliente $c, float $monto, string $fecha, string $metodo = 'zelle', ?string $referencia = 'ZL-90001'): MovimientoCuenta
    {
        return MovimientoCuenta::create([
            'cliente_id' => $c->id, 'fecha' => $fecha, 'tipo' => 'abono', 'descripcion' => 'Abono', 'monto' => $monto,
            'moneda' => 'usd', 'metodo_pago' => $metodo, 'referencia' => $referencia, 'registrado_por' => $this->admin->id,
        ]);
    }

    private function buscarEnEventos(Cliente $c): ?array
    {
        return $this->actingAs($this->admin)->getJson("/clientes/{$c->id}/buscar-en-eventos")->assertOk()->json('prospecto');
    }

    // ---- 1. la cedula decide ----

    public function test_cedulas_distintas_con_el_mismo_correo_no_son_la_misma_persona(): void
    {
        $luz = Cliente::create(['nombre' => 'LUZ PRUEBA ROJAS', 'cedula' => '15111222', 'email' => 'Eventos@Club.test']);
        $otro = Prospecto200k::create(['nombre' => 'Pedro Inventado', 'ci' => '20999888', 'correo' => 'eventos@club.test', 'estado' => 'pendiente', 'lote' => '200K-2026']);

        $this->assertNull($this->buscarEnEventos($luz), 'cedulas distintas: nunca "ya es cliente"');
        $this->assertNull(collect((new CalidadDatosClientes)->prospectosQueYaSonCliente())->firstWhere('prospecto_id', $otro->id));
    }

    public function test_correo_compartido_por_tres_fichas_no_cuenta_como_evidencia(): void
    {
        $luz = Cliente::create(['nombre' => 'LUZ PRUEBA ROJAS', 'email' => 'eventos@club.test']);
        $a = Prospecto200k::create(['nombre' => 'Ana Inventada', 'correo' => 'eventos@club.test', 'estado' => 'pendiente', 'lote' => '200K-2026']);
        $this->assertSame('posible', $this->buscarEnEventos($luz)['nivel'], 'con 2 fichas el correo aun cuenta (como posible)');

        Prospecto200k::create(['nombre' => 'Beto Inventado', 'correo' => 'EVENTOS@club.test ', 'estado' => 'pendiente', 'lote' => '200K-2026']);

        $this->assertNull($this->buscarEnEventos($luz), '3 fichas con el mismo correo: compartido');
        $reporte = new CalidadDatosClientes;
        $this->assertNull(collect($reporte->prospectosQueYaSonCliente())->firstWhere('prospecto_id', $a->id));
        $this->assertSame([['tipo' => 'correo', 'valor' => 'eventos@club.test', 'fichas' => 3]], $reporte->contactosCompartidos());
    }

    public function test_misma_cedula_es_seguro_y_mismo_telefono_sin_cedula_es_posible(): void
    {
        $maria = Cliente::create(['nombre' => 'MARIA PRUEBA', 'cedula' => 'V-8.390.140', 'telefono' => '+584141112233']);
        $seguro = Prospecto200k::create(['nombre' => 'Maria P', 'ci' => '8390140', 'estado' => 'pendiente', 'lote' => '200K-2026']);
        $jose = Cliente::create(['nombre' => 'JOSE PRUEBA', 'telefono' => '+584247778899']);
        $posible = Prospecto200k::create(['nombre' => 'Otro Nombre', 'telefono' => Prospecto200k::normalizarTelefono('0424-7778899'), 'estado' => 'pendiente', 'lote' => '200K-2026']);

        $r = $this->buscarEnEventos($maria);
        $this->assertSame([$seguro->id, 'seguro', 'Misma cédula'], [$r['id'], $r['nivel'], $r['motivo']]);
        $r = $this->buscarEnEventos($jose);
        $this->assertSame([$posible->id, 'posible', 'Mismo teléfono, sin cédula que lo confirme'], [$r['id'], $r['nivel'], $r['motivo']]);

        $filas = collect((new CalidadDatosClientes)->prospectosQueYaSonCliente())->keyBy('prospecto_id');
        $this->assertSame(['seguro', $maria->id], [$filas[$seguro->id]['nivel'], $filas[$seguro->id]['cliente_id']]);
        $this->assertSame(['posible', $jose->id], [$filas[$posible->id]['nivel'], $filas[$posible->id]['cliente_id']]);
        $this->assertSame([$seguro->id, $posible->id], $filas->keys()->all(), 'los seguros primero');
    }

    public function test_mismo_telefono_con_cedulas_distintas_no_es_match(): void
    {
        $maria = Cliente::create(['nombre' => 'MARIA PRUEBA RUEDA', 'cedula' => '11222333', 'telefono' => '+584141112233']);
        $p = Prospecto200k::create(['nombre' => 'Hija Inventada', 'ci' => '30111222', 'telefono' => '04141112233', 'estado' => 'pendiente', 'lote' => '200K-2026']);

        $this->assertNull($this->buscarEnEventos($maria));
        $this->assertNull(collect((new CalidadDatosClientes)->prospectosQueYaSonCliente())->firstWhere('prospecto_id', $p->id));
    }

    // ---- 2. Atencion hoy ----

    public function test_atencion_hoy_ordena_por_saldo_vencido_por_dias_y_dice_el_porque(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18)->startOfDay());

        // A: debe 100, ultimo abono hace 60 dias -> 100 x 60 = 6000
        $a = Cliente::create(['nombre' => 'A PRUEBA']);
        $this->cargo($a, 150, '2026-09-01');
        $this->abono($a, 50, '2026-10-19');
        // B: debe 1000, ultimo abono hace 20 dias -> 1000 x 20 = 20000 (menos dias pero mas prioridad)
        $b = Cliente::create(['nombre' => 'B PRUEBA']);
        $this->cargo($b, 1100, '2026-09-01');
        $this->abono($b, 100, '2026-11-28');
        // C: debe 250, ultimo abono hace 80 dias -> 20000, empata con B; desempate por saldo: B (1000) antes que C (250)
        $c = Cliente::create(['nombre' => 'C PRUEBA']);
        $this->cargo($c, 350, '2026-09-01');
        $this->abono($c, 100, '2026-09-29');
        // D: 70 dias sin abonar pero solo debe 10 -> 700 (antes, por solo dias, salia primero)
        $d = Cliente::create(['nombre' => 'D PRUEBA']);
        $this->cargo($d, 60, '2026-09-01');
        $this->abono($d, 50, '2026-10-09');

        $this->actingAs($this->admin)->get('/home')->assertOk()->assertInertia(function ($p) use ($a, $b, $c) {
            $atencion = collect($p->toArray()['props']['eventosUrgentes']);
            $this->assertSame([$b->id, $c->id, $a->id], $atencion->pluck('cliente_id')->all(), json_encode($atencion->map(fn ($t) => [$t['cliente_nombre'], $t['color'], $t['prioridad'], $t['porque']])));
            $this->assertEquals(20000.0, $atencion[0]['prioridad']);
            $this->assertSame('$1,000.00 vencido × 20 días sin pagar', $atencion[0]['porque']);
            $this->assertSame('$100.00 vencido × 60 días sin pagar', $atencion[2]['porque']);
        });
    }

    // ---- 3. una sola cifra de "clientes con saldo" ----

    public function test_home_y_cartera_muestran_la_misma_cifra_de_clientes_con_saldo(): void
    {
        $vigente = Cliente::create(['nombre' => 'CON SALDO']);
        $this->cargo($vigente, 100);
        // ficha eliminada con saldo: Home la contaba, Cartera no
        $eliminada = Cliente::create(['nombre' => 'ELIMINADA CON SALDO']);
        $this->cargo($eliminada, 80);
        $eliminada->delete();
        // residuo de float: 100.10 - 50.05 - 50.05 en PHP no da 0 exacto; Cartera la contaba
        $residuo = Cliente::create(['nombre' => 'PAGO COMPLETO']);
        $this->cargo($residuo, 100.10);
        $this->abono($residuo, 50.05, '2026-11-02');
        $this->abono($residuo, 50.05, '2026-11-03');

        $home = $cartera = null;
        $this->actingAs($this->admin)->get('/home')->assertInertia(function ($p) use (&$home) {
            $home = $p->toArray()['props']['clientesConSaldo'];
        });
        $this->actingAs($this->operador)->get('/cartera')->assertInertia(function ($p) use (&$cartera) {
            $cartera = $p->toArray()['props']['clientesConSaldo'];
        });

        $this->assertSame(1, $home);
        $this->assertSame($home, $cartera);

        $dif = CalidadDatosClientes::diferenciaClientesConSaldo();
        $this->assertSame(1, $dif['unico']);
        $porId = collect($dif['fichas'])->keyBy('id');
        $this->assertTrue($porId[$eliminada->id]['home_antes']);
        $this->assertStringContainsString('Ficha eliminada', $porId[$eliminada->id]['motivo']);
    }

    // ---- 4. referencias reales en pagos nuevos ----

    private function postAbono(Cliente $c, string $metodo, string $referencia)
    {
        return $this->actingAs($this->operador)->post('/movimientos', [
            'tipo' => 'abono', 'cliente_id' => $c->id, 'fecha' => '2026-12-18', 'descripcion' => 'Abono',
            'monto' => 10, 'metodo_pago' => $metodo, 'referencia' => $referencia, 'comentario' => 'abono',
        ]);
    }

    public function test_referencia_de_pago_movil_exige_digitos_y_zelle_no_acepta_un_nombre(): void
    {
        $c = Cliente::create(['nombre' => 'PAGADOR PRUEBA']);
        $this->cargo($c, 500);

        $this->postAbono($c, 'pago_movil', 'Dani')->assertSessionHasErrors('referencia');
        $this->postAbono($c, 'transferencia', 'ref 12')->assertSessionHasErrors('referencia');
        $this->postAbono($c, 'zelle', 'Will')->assertSessionHasErrors('referencia');
        $this->postAbono($c, 'binance', 'ab1')->assertSessionHasErrors('referencia');
        $this->assertSame(0, MovimientoCuenta::where('tipo', 'abono')->count());

        $this->postAbono($c, 'pago_movil', '0123')->assertSessionHasNoErrors();
        $this->postAbono($c, 'zelle', 'Will Perez 7781')->assertSessionHasNoErrors();
        $this->postAbono($c, 'binance', '3345112')->assertSessionHasNoErrors();
        $this->postAbono($c, 'bancamiga_divisa', 'Dani')->assertSessionHasNoErrors(); // sin regla propia
        $this->assertSame(4, MovimientoCuenta::where('tipo', 'abono')->count());
    }

    public function test_conciliacion_filtra_referencias_ilegibles_sin_tocar_los_historicos(): void
    {
        $c = Cliente::create(['nombre' => 'HISTORICO PRUEBA']);
        $dani = $this->abono($c, 10, '2026-10-01', 'pago_movil', 'Dani');
        $will = $this->abono($c, 10, '2026-10-02', 'zelle', 'Will');
        $buena = $this->abono($c, 10, '2026-10-03', 'pago_movil', '00123456');

        $this->actingAs($this->admin)->get('/conciliacion?referencia=ilegible')->assertOk()->assertInertia(function ($p) use ($dani, $will) {
            $filas = collect($p->toArray()['props']['movimientos']['data']);
            $this->assertEqualsCanonicalizing([$dani->id, $will->id], $filas->pluck('id')->all());
            $this->assertNotNull($filas->firstWhere('id', $dani->id)['referencia_ilegible']);
        });
        $this->assertSame('Dani', $dani->fresh()->referencia, 'el historico no se modifica');
        $this->assertNotNull($buena->fresh());
    }

    // ---- 5. responsable en lote ----

    public function test_asignar_responsable_en_lote_solo_admin_y_queda_en_bitacora(): void
    {
        $uno = Cliente::create(['nombre' => 'UNO PRUEBA']);
        $dos = Cliente::create(['nombre' => 'DOS PRUEBA']);

        // operador: el middleware es_admin lo saca (redirige a home) y el controlador tambien responde 403
        $this->actingAs($this->operador)->post('/cartera/asignar-responsable', [
            'cliente_ids' => [$uno->id, $dos->id], 'usuario_responsable_id' => $this->operador->id,
        ])->assertRedirect(route('home'));
        $this->assertNull($uno->fresh()->usuario_responsable_id);

        $this->actingAs($this->admin)->from('/cartera')->post('/cartera/asignar-responsable', [
            'cliente_ids' => [$uno->id, $dos->id], 'usuario_responsable_id' => $this->operador->id,
        ])->assertSessionHasNoErrors()->assertRedirect('/cartera');

        $this->assertSame($this->operador->id, (int) $uno->fresh()->usuario_responsable_id);
        $this->assertSame($this->operador->id, (int) $dos->fresh()->usuario_responsable_id);
        $log = Activity::where('description', 'responsable_asignado_en_lote')->get();
        $this->assertCount(2, $log);
        $this->assertSame($this->admin->id, (int) $log->first()->causer_id);
        $this->assertSame(['antes' => null, 'despues' => $this->operador->id, 'en_lote' => 2], $log->first()->properties->toArray());

        // la lista de usuarios para asignar solo viaja al admin
        $this->actingAs($this->operador)->get('/cartera')->assertInertia(fn ($p) => $p->where('usuarios', []));
    }
}
