<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Cuota;
use App\Models\MovimientoCuenta;
use App\Models\PlanFinanciamiento;
use App\Models\Prospecto200k;
use App\Models\SerialProducto;
use App\Models\TicketTaller;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

// Fase 0 del puente con ActivoPOS: telefono normalizado, busqueda unica, reporte de duplicados y fusion general.
// Datos inventados.
class CalidadDatosClientesTest extends TestCase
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

    private function cargo(Cliente $c, float $monto, array $extra = []): MovimientoCuenta
    {
        return MovimientoCuenta::create([
            'cliente_id' => $c->id, 'fecha' => '2026-11-01', 'tipo' => 'cargo', 'descripcion' => 'Bici', 'cantidad' => 1,
            'precio_unitario' => $monto, 'monto' => $monto, 'moneda' => 'usd', 'modalidad_precio' => 'divisa',
            'plazo_meses' => 1, 'frecuencia_pago' => 'mensual', 'registrado_por' => $this->admin->id, ...$extra,
        ]);
    }

    private function abono(Cliente $c, float $monto, string $fecha = '2026-11-05'): MovimientoCuenta
    {
        return MovimientoCuenta::create([
            'cliente_id' => $c->id, 'fecha' => $fecha, 'tipo' => 'abono', 'descripcion' => 'Abono', 'monto' => $monto,
            'moneda' => 'usd', 'metodo_pago' => 'zelle', 'referencia' => 'Z1', 'registrado_por' => $this->admin->id,
        ]);
    }

    // ---- 1. telefono normalizado ----

    public function test_normalizar_telefono_cubre_los_formatos_reales(): void
    {
        foreach (['0414-1234567', '04141234567', '0414 123.45.67', '414 1234567', '4141234567', '+58 414-1234567',
            '58 414-1234567', '584141234567', '+58 0414 1234567', '(0414) 123-4567', '0212-5551234'] as $valor) {
            $esperado = str_contains($valor, '0212') ? '+582125551234' : '+584141234567';
            $this->assertSame($esperado, Cliente::normalizarTelefono($valor), $valor);
        }
        $this->assertSame('+13055551234', Cliente::normalizarTelefono('+1 305 555 1234'), 'internacional con + se respeta');
        $this->assertSame('+34612345678', Cliente::normalizarTelefono('+34 612 34 56 78'));
        $this->assertNull(Cliente::normalizarTelefono('13055551234'), 'sin + no se sabe de que pais es');
        $this->assertNull(Cliente::normalizarTelefono('0414-123'), 'incompleto');
        $this->assertNull(Cliente::normalizarTelefono('sin telefono'));
        $this->assertNull(Cliente::normalizarTelefono(''));
        $this->assertNull(Cliente::normalizarTelefono(null));
    }

    public function test_crear_editar_y_crear_rapido_guardan_el_telefono_normalizado(): void
    {
        $this->actingAs($this->operador)->post(route('clientes.store'), [
            'nombre' => 'Ana Perez', 'telefono' => '0414-123.45.67', 'contacto_alterno_telefono' => '0424 7654321',
        ])->assertSessionHasNoErrors();
        $ana = Cliente::where('nombre', 'ANA PEREZ')->firstOrFail();
        $this->assertSame('+584141234567', $ana->telefono);
        $this->assertSame('+584247654321', $ana->contacto_alterno_telefono);

        $this->actingAs($this->operador)->put(route('clientes.update', $ana), ['nombre' => 'Ana Perez', 'telefono' => '58 412-1112233'])
            ->assertSessionHasNoErrors();
        $this->assertSame('+584121112233', $ana->fresh()->telefono);

        $this->actingAs($this->operador)->postJson(route('clientes.store-rapido'), ['nombre' => 'Rapido', 'telefono' => '0416 9998877'])
            ->assertOk()->assertJsonPath('telefono', '+584169998877');

        // ilegible: la validacion lo rechaza como antes
        $this->actingAs($this->operador)->post(route('clientes.store'), ['nombre' => 'X', 'telefono' => '0414-12'])
            ->assertSessionHasErrors('telefono');
    }

    public function test_etiquetas_guardan_el_telefono_normalizado_en_la_ficha(): void
    {
        $c = Cliente::create(['nombre' => 'MIGUEL']);
        $this->actingAs($this->operador)->putJson("/etiquetas/cliente/{$c->id}", ['telefono' => '0414 123 4567'])
            ->assertOk()->assertJsonPath('telefono', '+584141234567');
    }

    public function test_comando_telefonos_dry_run_ejecutar_choques_ilegibles_e_idempotente(): void
    {
        $a = Cliente::create(['nombre' => 'A', 'telefono' => '0414-1234567', 'contacto_alterno_telefono' => '0424 555 1234']);
        $b = Cliente::create(['nombre' => 'B', 'telefono' => '0412 1112233']);
        $c = Cliente::create(['nombre' => 'C', 'telefono' => '+584121112233']); // ya canonico: B choca con C
        $d = Cliente::create(['nombre' => 'D', 'telefono' => 'llamar al hermano']);
        $borrado = Cliente::create(['nombre' => 'E', 'telefono' => '0416-9998877']);
        $borrado->delete();

        $this->artisan('app:normalizar-telefonos-clientes')->assertSuccessful();
        $this->assertSame('0414-1234567', $a->fresh()->telefono, 'dry-run no escribe');

        $this->artisan('app:normalizar-telefonos-clientes', ['--ejecutar' => true])->assertSuccessful();
        $this->assertSame('+584141234567', $a->fresh()->telefono);
        $this->assertSame('+584245551234', $a->fresh()->contacto_alterno_telefono);
        $this->assertSame('0412 1112233', $b->fresh()->telefono, 'choca con C: posible duplicado, no se toca');
        $this->assertSame('+584121112233', $c->fresh()->telefono);
        $this->assertSame('llamar al hermano', $d->fresh()->telefono, 'ilegible: no se toca');
        $this->assertSame('+584169998877', Cliente::withTrashed()->find($borrado->id)->telefono, 'incluye soft-deleted');
        $this->assertTrue(Activity::where('description', 'like', 'app:normalizar-telefonos-clientes:%')->exists());

        $antes = Activity::count();
        $this->artisan('app:normalizar-telefonos-clientes', ['--ejecutar' => true])
            ->expectsOutputToContain('A normalizar: 0')->assertSuccessful();
        $this->assertSame('+584141234567', $a->fresh()->telefono);
        $this->assertSame($antes + 1, Activity::count());
    }

    // ---- 2. busqueda unica ----

    public function test_busqueda_unica_por_cedula_con_puntos_telefono_en_otro_formato_y_nombre_en_otro_orden(): void
    {
        $hector = Cliente::create(['nombre' => 'HECTOR JOSE PALACIOS', 'cedula' => '12345678', 'telefono' => '+584141234567']);
        $viejo = Cliente::create(['nombre' => 'ROSA VIEJA', 'cedula' => '8.390.140', 'telefono' => '0412-555.66.77']);
        Cliente::create(['nombre' => 'OTRA PERSONA', 'cedula' => '99999999', 'telefono' => '+584260000000']);

        $ids = fn (string $q) => Cliente::buscar($q)->pluck('id')->all();
        $this->assertSame([$hector->id], $ids('V-12.345.678'), 'cedula con puntos y prefijo');
        $this->assertSame([$hector->id], $ids('12345678'));
        $this->assertSame([$hector->id], $ids('0414-123 45 67'), 'telefono local');
        $this->assertSame([$hector->id], $ids('+58 414 1234567'), 'telefono internacional');
        $this->assertSame([$hector->id], $ids('palacios hector'), 'nombre en otro orden');
        $this->assertSame([$viejo->id], $ids('8390140'), 'cedula vieja guardada con puntos');
        $this->assertSame([$viejo->id], $ids('+584125556677'), 'telefono viejo guardado con guiones');
        $this->assertSame([], $ids('zzzz'));

        // el mismo criterio en PHP (Cartera, Etiquetas)
        $this->assertTrue(Cliente::coincideBusqueda($hector->only(['nombre', 'cedula', 'telefono']), 'V-12.345.678'));
        $this->assertTrue(Cliente::coincideBusqueda($viejo->only(['nombre', 'cedula', 'telefono']), '0412 5556677'));
        $this->assertFalse(Cliente::coincideBusqueda($viejo->only(['nombre', 'cedula', 'telefono']), 'palacios'));
    }

    public function test_busqueda_unica_en_clientes_buscador_cartera_y_conciliacion(): void
    {
        $hector = Cliente::create(['nombre' => 'HECTOR JOSE PALACIOS', 'cedula' => '12345678', 'telefono' => '+584141234567']);
        Cliente::create(['nombre' => 'OTRA PERSONA', 'cedula' => '99999999']);
        $this->cargo($hector, 50);
        $this->abono($hector, 10);

        $this->actingAs($this->admin)->getJson('/clientes/buscar?q='.urlencode('0414-1234567'))->assertJsonPath('0.id', $hector->id)->assertJsonCount(1);
        $this->actingAs($this->admin)->get('/clientes?q='.urlencode('V-12.345.678'))
            ->assertInertia(fn ($p) => $p->where('clientes.total', 1)->where('clientes.data.0.id', $hector->id));
        $this->actingAs($this->admin)->get('/cartera?q='.urlencode('palacios hector'))
            ->assertInertia(fn ($p) => $p->where('clientes.total', 1));
        $this->actingAs($this->admin)->get('/conciliacion?q='.urlencode('+58 414 123 4567'))
            ->assertInertia(fn ($p) => $p->where('movimientos.total', 1));
    }

    // ---- 3. reporte ----

    private function escenarioDuplicados(): array
    {
        $a = Cliente::create(['nombre' => 'ROSY DE DOMINICIS', 'cedula' => '19468241', 'telefono' => '+584141112233']);
        $b = Cliente::create(['nombre' => 'ROSY DOMINICIS', 'cedula' => '19468241']);
        $c = Cliente::create(['nombre' => 'CARLOS MENDEZ', 'telefono' => '+584125556677']);
        $d = Cliente::create(['nombre' => 'JUAN PRUEBA', 'telefono' => '+584125556677']);
        $e = Cliente::create(['nombre' => 'MARIA GOMEZ LOPEZ']);
        $f = Cliente::create(['nombre' => 'LOPEZ MARIA GOMEZ']);
        $g = Cliente::create(['nombre' => 'PEDRO PEREZ', 'cedula' => '11111111']);
        $h = Cliente::create(['nombre' => 'PEDRO PERES', 'cedula' => '22222222']); // nombre parecido pero otra cedula: no
        $tel = Cliente::create(['nombre' => 'TEL EN CEDULA', 'cedula' => '04141234567']);
        Cliente::create(['nombre' => 'CLIENTE PRUEBA 1']);
        Cliente::create(['nombre' => 'CLIENTE PRUEBA 2']); // solo difieren en el numero: no se agrupan
        Prospecto200k::create(['nombre' => 'Rosy D', 'ci' => '19468241', 'estado' => 'fusionado', 'cliente_id' => $b->id, 'lote' => '200K-2026']);
        $p = Prospecto200k::create(['nombre' => 'Carlos M', 'telefono' => '0412-5556677', 'estado' => 'pendiente', 'lote' => '200K-2026']);

        return compact('a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'tel', 'p');
    }

    public function test_reporte_agrupa_por_cedula_telefono_y_nombre_y_marca_ilegibles(): void
    {
        $x = $this->escenarioDuplicados();
        $this->cargo($x['a'], 100);
        $this->abono($x['a'], 30);

        $this->actingAs($this->admin)->get('/configuracion/calidad-datos')->assertOk()
            ->assertInertia(function ($p) use ($x) {
                $p->component('Configuracion/CalidadDatos');
                $grupos = collect($p->toArray()['props']['grupos']);
                $porIds = $grupos->keyBy(fn ($g) => implode(',', $g['ids']));

                $ab = $porIds->get($x['a']->id.','.$x['b']->id);
                $this->assertNotNull($ab);
                $this->assertContains('Misma cédula (19468241)', $ab['motivos']);
                $this->assertContains('Nombre muy parecido', $ab['motivos']);
                $this->assertEquals(70.0, $ab['fichas'][0]['saldo']);
                $this->assertSame(2, $ab['fichas'][0]['movimientos']);
                $this->assertTrue($ab['fichas'][1]['de_prospecto']);

                $this->assertContains('Mismo teléfono (+584125556677)', $porIds->get($x['c']->id.','.$x['d']->id)['motivos']);
                $this->assertSame(['Nombre muy parecido'], $porIds->get($x['e']->id.','.$x['f']->id)['motivos']);
                $this->assertNull($porIds->get($x['g']->id.','.$x['h']->id), 'cedulas distintas no se agrupan por nombre');

                $ilegibles = collect($p->toArray()['props']['ilegibles']);
                $this->assertSame('Parece un teléfono escrito en el campo cédula', $ilegibles->firstWhere('id', $x['tel']->id)['motivo']);

                // lote 2 (la cedula decide): el telefono del prospecto lo tienen tambien c y d -> 3 fichas, "compartido",
                // no cuenta como evidencia; antes este prospecto salia como "ya es cliente"
                $prospectos = collect($p->toArray()['props']['prospectos']);
                $this->assertNull($prospectos->firstWhere('prospecto_id', $x['p']->id));
                $this->assertContains('+584125556677', array_column($p->toArray()['props']['compartidos'], 'valor'));

                $this->assertSame(11, $p->toArray()['props']['resumen']['total']);
                $this->assertCount(3, $grupos, 'cedula, telefono y nombre: nada mas');
            });
    }

    public function test_reporte_y_fusion_son_solo_de_admin(): void
    {
        $a = Cliente::create(['nombre' => 'A']);
        $b = Cliente::create(['nombre' => 'B']);
        $this->actingAs($this->operador)->get('/configuracion/calidad-datos')->assertForbidden();
        $this->actingAs($this->operador)->get("/configuracion/calidad-datos/fusionar?queda={$a->id}&va={$b->id}")->assertForbidden();
        $this->actingAs($this->operador)->postJson('/configuracion/calidad-datos/fusionar', ['queda' => $a->id, 'va' => $b->id])->assertForbidden();
        $this->assertNull($b->fresh()->deleted_at);
    }

    public function test_comando_reporte_duplicados_es_solo_lectura(): void
    {
        $x = $this->escenarioDuplicados();
        $antes = Cliente::count();

        $this->artisan('app:reporte-duplicados')
            ->expectsOutputToContain('Misma cédula (19468241)')
            ->expectsOutputToContain('Ilegibles: 1')
            ->expectsOutputToContain('Prospectos 200K pendientes que ya son cliente (seguro, misma cedula): 0')
            ->expectsOutputToContain('Telefonos/correos compartidos por 3+ fichas (no cuentan como evidencia): 1')
            ->assertSuccessful();
        $this->assertSame($antes, Cliente::count());
    }

    // ---- 4. fusion ----

    public function test_fusion_mueve_todo_suma_el_saldo_exacto_y_deja_la_otra_soft_deleted(): void
    {
        $queda = Cliente::create(['nombre' => 'ROSY DE DOMINICIS', 'cedula' => '19468241', 'notas' => 'Cliente fiel']);
        $va = Cliente::create(['nombre' => 'ROSY DOMINICIS', 'cedula' => '19468241', 'telefono' => '+584141112233', 'email' => 'rosy@example.com']);

        $this->cargo($queda, 120.50);
        $this->abono($queda, 20.25);
        $cargoVa = $this->cargo($va, 300);
        $this->abono($va, 45.10);
        $anulado = $this->abono($va, 999);
        $anulado->delete(); // anulado: no cuenta en el saldo, pero tambien se mueve
        $plan = PlanFinanciamiento::create(['movimiento_cuenta_id' => $cargoVa->id, 'monto_inicial' => 0, 'porcentaje_mora' => 10, 'frecuencia_pago' => 'mensual', 'numero_cuotas' => 2]);
        $cuota = Cuota::create(['plan_financiamiento_id' => $plan->id, 'numero' => 1, 'monto_pactado' => 150, 'fecha_vencimiento' => '2026-12-01']);
        $serial = SerialProducto::create(['movimiento_cuenta_id' => $cargoVa->id, 'cliente_id' => $va->id, 'serial' => 'SN-1', 'registrado_por' => $this->admin->id]);
        $ticket = TicketTaller::create([
            'tipo' => 'servicio_cliente', 'cliente_id' => $va->id, 'tipo_servicio' => 'basico', 'monto_servicio' => 15,
            'motivo_ingreso' => 'revision', 'bici_marca_modelo' => 'Trek', 'categoria_bici' => 'mtb', 'talla_rin' => '29',
            'es_electrica' => false, 'diagnostico' => [], 'mecanico_id' => $this->admin->id, 'registrado_por' => $this->admin->id,
        ]);
        $prospecto = Prospecto200k::create(['nombre' => 'Rosy', 'ci' => '19468241', 'estado' => 'fusionado', 'cliente_id' => $va->id, 'lote' => '200K-2026']);

        $saldoQueda = MovimientoCuenta::saldoPendiente($queda->id);
        $saldoVa = MovimientoCuenta::saldoPendiente($va->id);
        $this->assertEquals(100.25, $saldoQueda);
        $this->assertEquals(254.90, $saldoVa);

        // confirmacion: muestra antes y despues sin escribir nada
        $this->actingAs($this->admin)->get("/configuracion/calidad-datos/fusionar?queda={$queda->id}&va={$va->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Configuracion/FusionarClientes')
                ->where('vista.saldo_queda', 100.25)->where('vista.saldo_va', 254.9)->where('vista.saldo_final', 355.15)
                ->where('vista.a_mover.movimientos', 3)->where('vista.a_mover.planes', 1)->where('vista.a_mover.cuotas', 1)
                ->where('vista.a_mover.seriales', 1)->where('vista.a_mover.tickets_taller', 1)->where('vista.a_mover.prospectos', 1)
                ->where('vista.campos.telefono.resultado', '+584141112233'));
        $this->assertNull($va->fresh()->deleted_at);

        $this->actingAs($this->admin)->post('/configuracion/calidad-datos/fusionar', ['queda' => $queda->id, 'va' => $va->id])
            ->assertRedirect(route('clientes.show', $queda->id));

        $this->assertEqualsWithDelta($saldoQueda + $saldoVa, MovimientoCuenta::saldoPendiente($queda->id), 0.0001, 'saldo final = suma exacta');
        $this->assertSame(0, MovimientoCuenta::withTrashed()->where('cliente_id', $va->id)->count());
        $this->assertSame($queda->id, MovimientoCuenta::withTrashed()->find($anulado->id)->cliente_id);
        $this->assertSame($queda->id, $cargoVa->fresh()->cliente_id);
        $this->assertSame($cargoVa->id, $plan->fresh()->movimiento_cuenta_id, 'el plan viaja con su cargo');
        $this->assertSame($plan->id, $cuota->fresh()->plan_financiamiento_id);
        $this->assertSame($queda->id, $serial->fresh()->cliente_id);
        $this->assertSame($queda->id, $ticket->fresh()->cliente_id);
        $this->assertSame($queda->id, $prospecto->fresh()->cliente_id);

        $queda->refresh();
        $this->assertSame('+584141112233', $queda->telefono, 'vacio completado con la otra');
        $this->assertSame('rosy@example.com', $queda->email);
        $this->assertSame('ROSY DE DOMINICIS', $queda->nombre, 'lleno: no se pisa');
        $this->assertStringContainsString('Cliente fiel', $queda->notas);
        $this->assertStringContainsString("Fusionada con la ficha #{$va->id}", $queda->notas);

        $vaBorrada = Cliente::withTrashed()->find($va->id);
        $this->assertNotNull($vaBorrada->deleted_at, 'soft-delete, nunca borrado fisico');
        $this->assertStringContainsString("Fusionada en #{$queda->id}", $vaBorrada->notas);

        $log = Activity::where('description', "cliente_fusionado: #{$va->id} -> #{$queda->id}")->firstOrFail();
        $this->assertSame($this->admin->id, (int) $log->causer_id);
        $this->assertEquals(355.15, $log->properties['saldo_final']);
        $this->assertSame(3, $log->properties['movidos']['movimientos']);
    }

    public function test_fusion_respeta_el_campo_que_el_usuario_elige_de_la_otra(): void
    {
        $queda = Cliente::create(['nombre' => 'ANA', 'telefono' => '+584141111111']);
        $va = Cliente::create(['nombre' => 'ANA P', 'telefono' => '+584142222222']);

        $this->actingAs($this->admin)->post('/configuracion/calidad-datos/fusionar', ['queda' => $queda->id, 'va' => $va->id, 'usar' => ['telefono']])
            ->assertRedirect();
        $this->assertSame('+584142222222', $queda->fresh()->telefono);
        $this->assertSame('ANA', $queda->fresh()->nombre);
    }

    public function test_fusionar_consigo_mismo_o_con_una_ficha_ya_eliminada_da_422(): void
    {
        $a = Cliente::create(['nombre' => 'A']);
        $b = Cliente::create(['nombre' => 'B']);
        $b->delete();

        $this->actingAs($this->admin)->postJson('/configuracion/calidad-datos/fusionar', ['queda' => $a->id, 'va' => $a->id])
            ->assertStatus(422)->assertJsonValidationErrors('va');
        $this->actingAs($this->admin)->postJson('/configuracion/calidad-datos/fusionar', ['queda' => $a->id, 'va' => $b->id])
            ->assertStatus(422)->assertJsonValidationErrors('va');
        $this->assertNull($a->fresh()->deleted_at);
    }
}
