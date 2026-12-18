<?php

namespace Tests\Feature;

use App\Http\Middleware\FirmaActivoPos;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Cuota;
use App\Models\IntegracionEvento;
use App\Models\MovimientoCuenta;
use App\Models\PlanFinanciamiento;
use App\Models\Producto;
use App\Models\SerialProducto;
use App\Models\User;
use App\Services\FusionClientes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// Puente Kredix <-> ActivoPOS (contrato v1, 2026-12-18): firma, clientes, ventas idempotentes, eventos pendientes,
// dinero que no se cuenta dos veces y pantallas de Kredix. Datos inventados.
class PuenteActivoPosTest extends TestCase
{
    private const SECRETO = 'a3f1c9e07b2d4e6f8a1b3c5d7e9f0a2b4c6d8e0f1a3b5c7d9e1f3a5b7c9d1e3f';

    private User $admin;

    private User $operador;

    private Cliente $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $migraciones = collect(glob(database_path('migrations/*.php')))
            ->reject(fn ($p) => str_contains($p, 'replace_procesado_con_estado_en_prospectos_200k'))
            ->values()->all();
        Artisan::call('migrate', ['--path' => $migraciones, '--realpath' => true]);

        config(['services.activopos.hmac_secret' => self::SECRETO, 'services.activopos.business_ids' => '33, 40']);

        $this->admin = User::factory()->create(['name' => 'Admin', 'es_admin' => true]);
        $this->operador = User::factory()->create(['name' => 'Operador']);
        $this->ana = Cliente::create(['nombre' => 'ANA PEREZ', 'cedula' => '12345678', 'telefono' => '+584141234567']);
    }

    // ---- utilidades ----

    private function api(string $metodo, string $uri, ?array $cuerpo = null, array $opciones = []): TestResponse
    {
        $body = $cuerpo === null ? '' : json_encode($cuerpo);
        $ts = (string) ($opciones['ts'] ?? time());
        $firma = $opciones['firma'] ?? FirmaActivoPos::firmar($opciones['secreto'] ?? self::SECRETO, $ts, $metodo, $uri, $opciones['cuerpo_firmado'] ?? $body);

        return $this->call($metodo, $uri, [], [], [], [
            'HTTP_X_AP_BUSINESS' => $opciones['business'] ?? '33',
            'HTTP_X_AP_TIMESTAMP' => $ts,
            'HTTP_X_AP_SIGNATURE' => $firma,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    private function venta(array $extra = []): array
    {
        return array_replace([
            'referencia_externa' => 'ap:33:sale:12345',
            'tipo' => 'credito',
            'cliente_id' => $this->ana->id,
            'fecha' => now()->toDateString(),
            'ticket' => 'T-000123',
            'cajero' => 'María',
            'modalidad_precio' => 'divisa',
            'tasa_cambio' => 98.1234,
            'productos' => [[
                'linea_ap' => 998, 'descripcion' => 'Garmin Forerunner 265 Negro', 'cantidad' => 1,
                'precio_unitario_usd' => 449.00, 'lleva_serial' => true, 'seriales' => ['5AB123XYZ'],
            ]],
            'inicial' => ['monto_usd' => 100.00, 'metodo' => 'zelle'],
            'plazo_meses' => 3,
            'frecuencia_pago' => 'quincenal',
        ], $extra);
    }

    private function props(User $u, string $url): array
    {
        $props = null;
        $this->actingAs($u)->get($url)->assertOk()->assertInertia(function ($p) use (&$props) {
            $props = $p->toArray()['props'];
        });

        return $props;
    }

    // ---- firma ----

    public function test_firma_valida_responde_200(): void
    {
        $this->api('GET', '/api/activopos/v1/reglas-credito')->assertOk()
            ->assertJsonPath('frecuencias', ['semanal', 'quincenal', 'mensual'])
            ->assertJsonPath('modalidades', ['divisa', 'bcv']);
    }

    public function test_firma_vencida_responde_401(): void
    {
        $this->api('GET', '/api/activopos/v1/reglas-credito', null, ['ts' => time() - 301])
            ->assertStatus(401)->assertJsonPath('error', 'firma_vencida');
    }

    public function test_firma_alterada_o_cuerpo_cambiado_responde_401(): void
    {
        $this->api('GET', '/api/activopos/v1/reglas-credito', null, ['firma' => str_repeat('0', 64)])
            ->assertStatus(401)->assertJsonPath('error', 'firma_invalida');
        $this->api('POST', '/api/activopos/v1/clientes', ['nombre' => 'X', 'cedula' => '999'], ['cuerpo_firmado' => '{"nombre":"Y"}'])
            ->assertStatus(401)->assertJsonPath('error', 'firma_invalida');
        $this->api('GET', '/api/activopos/v1/reglas-credito', null, ['secreto' => str_repeat('b', 64)])
            ->assertStatus(401);
        $this->assertSame(0, Cliente::where('cedula', '999')->count());
    }

    public function test_sin_firma_responde_401(): void
    {
        $this->getJson('/api/activopos/v1/reglas-credito')->assertStatus(401)->assertJsonPath('error', 'firma_invalida');
    }

    public function test_negocio_no_permitido_responde_403(): void
    {
        $this->api('GET', '/api/activopos/v1/reglas-credito', null, ['business' => '7'])
            ->assertStatus(403)->assertJsonPath('error', 'negocio_no_permitido');
    }

    public function test_sin_secreto_o_sin_negocios_responde_503_nunca_abierto(): void
    {
        config(['services.activopos.hmac_secret' => null]);
        $this->api('GET', '/api/activopos/v1/reglas-credito')->assertStatus(503)->assertJsonPath('error', 'no_configurado');

        config(['services.activopos.hmac_secret' => self::SECRETO, 'services.activopos.business_ids' => '']);
        $this->api('GET', '/api/activopos/v1/reglas-credito')->assertStatus(503)->assertJsonPath('error', 'no_configurado');
    }

    // ---- clientes ----

    public function test_buscar_por_cedula_con_puntos_y_telefono_en_otro_formato(): void
    {
        Cliente::create(['nombre' => 'PEDRO GOMEZ', 'cedula' => '9876543']);

        $r = $this->api('GET', '/api/activopos/v1/clientes/buscar?q=V-12.345.678')->assertOk();
        $this->assertSame([$this->ana->id], array_column($r->json('clientes'), 'id'));
        $r->assertJsonPath('clientes.0.ficha_completa', true)->assertJsonPath('clientes.0.saldo_usd', 0);

        $r = $this->api('GET', '/api/activopos/v1/clientes/buscar?q=0414-123.45.67')->assertOk();
        $this->assertSame([$this->ana->id], array_column($r->json('clientes'), 'id'));
    }

    public function test_cliente_fusionado_se_devuelve_como_el_sobreviviente(): void
    {
        $va = Cliente::create(['nombre' => 'ANA M PEREZ', 'cedula' => '55667788']);
        FusionClientes::fusionar($this->ana, $va, $this->admin);

        $this->assertSame($this->ana->id, Cliente::withTrashed()->find($va->id)->fusionado_en_id);

        $r = $this->api('GET', '/api/activopos/v1/clientes/buscar?q=55667788')->assertOk();
        $this->assertSame([$this->ana->id], array_column($r->json('clientes'), 'id'));

        $this->api('GET', '/api/activopos/v1/clientes/'.$va->id)->assertOk()
            ->assertJsonPath('id', $this->ana->id)->assertJsonPath('fusionado_desde', $va->id);
    }

    public function test_crear_con_cedula_existente_devuelve_ya_existia_sin_crear(): void
    {
        $this->api('POST', '/api/activopos/v1/clientes', ['nombre' => 'Ana Pérez', 'cedula' => 'V-12.345.678'])
            ->assertStatus(200)->assertJsonPath('ya_existia', true)->assertJsonPath('id', $this->ana->id);
        $this->assertSame(1, Cliente::count());
    }

    public function test_crear_con_telefono_igual_responde_409_y_confirmar_nuevo_crea(): void
    {
        $cuerpo = ['nombre' => 'Luisa Rojas', 'cedula' => '20111222', 'telefono' => '0414-1234567'];

        $this->api('POST', '/api/activopos/v1/clientes', $cuerpo)->assertStatus(409)
            ->assertJsonPath('error', 'posibles_duplicados')->assertJsonPath('candidatos.0.id', $this->ana->id);
        $this->assertSame(1, Cliente::count());

        $r = $this->api('POST', '/api/activopos/v1/clientes', $cuerpo + ['confirmar_nuevo' => true])->assertStatus(201)
            ->assertJsonPath('ya_existia', false)->assertJsonPath('nombre', 'LUISA ROJAS')->assertJsonPath('cedula', '20111222');
        $this->assertSame('+584141234567', Cliente::find($r->json('id'))->telefono);
    }

    public function test_crear_con_nombre_muy_parecido_responde_409(): void
    {
        $this->api('POST', '/api/activopos/v1/clientes', ['nombre' => 'Ana Peres', 'telefono' => '04241112233'])
            ->assertStatus(409)->assertJsonPath('candidatos.0.id', $this->ana->id);
    }

    public function test_crear_sin_cedula_ni_telefono_responde_422(): void
    {
        $this->api('POST', '/api/activopos/v1/clientes', ['nombre' => 'Sin Datos'])
            ->assertStatus(422)->assertJsonPath('error', 'faltan_datos');
    }

    // ---- ventas ----

    public function test_venta_a_credito_con_inicial(): void
    {
        $r = $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201)
            ->assertJsonPath('cliente_id', $this->ana->id)->assertJsonPath('seriales_pendientes', 0)->assertJsonPath('ya_recibida', false);

        $cargo = MovimientoCuenta::where('tipo', 'cargo')->sole();
        $this->assertSame('activopos', $cargo->origen);
        $this->assertSame('ap:33:sale:12345', $cargo->referencia_externa);
        $this->assertSame('T-000123', $cargo->ticket_externo);
        $this->assertSame('998', $cargo->linea_externa);
        $this->assertSame(3, (int) $cargo->plazo_meses);
        $this->assertSame('quincenal', $cargo->frecuencia_pago);
        $this->assertFalse($cargo->es_contado);
        $this->assertSame('98.1234', (string) $cargo->tasa_cambio);

        $inicial = MovimientoCuenta::where('tipo', 'abono')->sole();
        $this->assertSame('activopos', $inicial->origen);
        $this->assertSame(100.0, (float) $inicial->monto);
        $this->assertSame('zelle', $inicial->metodo_pago);
        $this->assertSame('validado', $inicial->estado_validacion);
        $this->assertSame($cargo->compra_id, $inicial->compra_id);
        $this->assertStringContainsString('María', $inicial->comentario);

        $integracion = User::integracionActivoPos();
        $this->assertSame($integracion->id, $cargo->registrado_por);
        $this->assertSame($integracion->id, $inicial->registrado_por);
        $this->assertSame(349.0, MovimientoCuenta::saldoPendiente($this->ana->id));
        $this->assertSame(['5AB123XYZ'], SerialProducto::pluck('serial')->all());
        $this->assertTrue((bool) Producto::where('nombre', Producto::normalizarNombre('Garmin Forerunner 265 Negro'))->value('lleva_serial'));
        $this->assertEqualsCanonicalizing([$cargo->id, $inicial->id], $r->json('movimiento_ids'));
    }

    public function test_venta_de_contado_con_serial_queda_en_cero(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta([
            'tipo' => 'contado', 'inicial' => ['metodo' => 'punto_venta'], 'plazo_meses' => null, 'frecuencia_pago' => null,
        ]))->assertStatus(201);

        $this->assertSame(2, MovimientoCuenta::where('es_contado', true)->where('origen', 'activopos')->count());
        $this->assertSame(0.0, MovimientoCuenta::saldoPendiente($this->ana->id));
        $this->assertSame(1, SerialProducto::count());
    }

    public function test_misma_referencia_dos_veces_crea_una_sola_compra(): void
    {
        $primera = $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);
        $segunda = $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(200)->assertJsonPath('ya_recibida', true);

        $this->assertSame($primera->json('compra_id'), $segunda->json('compra_id'));
        $this->assertSame(1, MovimientoCuenta::where('tipo', 'cargo')->count());
        $this->assertSame(1, MovimientoCuenta::where('tipo', 'abono')->count());
    }

    public function test_serial_repetido_no_rechaza_la_venta_y_deja_la_unidad_pendiente(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);

        $r = $this->api('POST', '/api/activopos/v1/ventas', $this->venta(['referencia_externa' => 'ap:33:sale:12346', 'ticket' => 'T-000124']))
            ->assertStatus(201)->assertJsonPath('seriales_pendientes', 1);
        $this->assertStringContainsString('5AB123XYZ', implode(' ', $r->json('avisos')));

        $this->assertSame(2, MovimientoCuenta::where('tipo', 'cargo')->count());
        $this->assertSame(1, SerialProducto::count());

        // aparece en "Pendientes de serial"
        $lineas = $this->props($this->operador, '/seriales/pendientes')['lineas'];
        $this->assertSame(['T-000124'], array_column($lineas, 'ticket'));
        $this->assertSame(1, $lineas[0]['faltan']);
    }

    public function test_inicial_igual_o_mayor_al_total_en_credito_responde_422(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta(['inicial' => ['monto_usd' => 449, 'metodo' => 'zelle']]))
            ->assertStatus(422)->assertJsonPath('error', 'inicial_invalida');
        $this->assertSame(0, MovimientoCuenta::count());
    }

    public function test_venta_a_un_cliente_fusionado_queda_en_el_sobreviviente(): void
    {
        $va = Cliente::create(['nombre' => 'ANA M PEREZ', 'cedula' => '55667788']);
        FusionClientes::fusionar($this->ana, $va, $this->admin);

        $this->api('POST', '/api/activopos/v1/ventas', $this->venta(['cliente_id' => $va->id]))->assertStatus(201)
            ->assertJsonPath('cliente_id', $this->ana->id);
    }

    // ---- el dinero no se cuenta dos veces ----

    public function test_lo_cobrado_en_activopos_no_entra_a_cobrado_hoy_cierre_conciliacion_ni_kpi_de_cobranza(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);

        // un abono normal de Kredix el mismo dia, para comparar
        MovimientoCuenta::create([
            'cliente_id' => $this->ana->id, 'fecha' => now()->toDateString(), 'tipo' => 'abono', 'monto' => 40, 'moneda' => 'usd',
            'metodo_pago' => 'zelle', 'referencia' => 'Z1', 'comentario' => 'abono', 'descripcion' => 'Abono', 'registrado_por' => $this->operador->id,
        ]);

        $home = $this->props($this->admin, '/home');
        $this->assertSame(40.0, (float) $home['cobradoHoy']);
        $this->assertSame(100.0, (float) $home['cobradoActivoPosHoy']);
        $this->assertSame([40.0], array_map(fn ($f) => (float) $f['total'], $home['cierreDelDia']));
        // dinero en calle SI incluye la compra a credito de ActivoPOS: 449 - 100 - 40
        $this->assertSame(309.0, (float) $home['enCalle']);

        $conciliacion = $this->props($this->admin, '/conciliacion?estado=todos');
        $this->assertSame(['Z1'], array_column($conciliacion['movimientos']['data'], 'referencia'));
        $this->assertSame(40.0, (float) $conciliacion['totalFiltrado']);

        $kpi = $this->props($this->admin, '/kpi');
        $this->assertSame(['Operador'], array_column($kpi['actividadCobradores'], 'nombre'));
        $this->assertSame(40.0, (float) $kpi['periodos']['mes']['actual']['cobrado']);
        $this->assertSame(449.0, (float) $kpi['periodos']['mes']['actual']['otorgado']);
        $this->assertSame(309.0, (float) $kpi['dineroEnCalle']);

        // el operador (no admin) no recibe el agregado informativo
        $this->assertNull($this->props($this->operador, '/home')['cobradoActivoPosHoy']);
    }

    public function test_el_pago_de_activopos_no_se_puede_volver_pendiente(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);
        $inicial = MovimientoCuenta::where('tipo', 'abono')->sole();

        $this->actingAs($this->admin)->patch("/movimientos/{$inicial->id}/validacion")->assertStatus(422);
        $this->assertSame('validado', $inicial->fresh()->estado_validacion);
    }

    // ---- eventos ----

    public function test_eventos_son_idempotentes_quedan_pendientes_y_no_tocan_el_saldo(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);
        $saldo = MovimientoCuenta::saldoPendiente($this->ana->id);
        $movimientos = MovimientoCuenta::count();

        $evento = ['evento_id' => 'ap:33:return:77', 'tipo' => 'devolucion', 'lineas' => [['linea_ap' => 998, 'cantidad' => 1]], 'motivo' => 'Falla de fábrica', 'cajero' => 'María'];
        $this->api('POST', '/api/activopos/v1/ventas/ap:33:sale:12345/eventos', $evento)->assertStatus(202)
            ->assertJsonPath('estado', 'pendiente')->assertJsonPath('ya_recibido', false);
        $this->api('POST', '/api/activopos/v1/ventas/ap:33:sale:12345/eventos', $evento)->assertStatus(202)
            ->assertJsonPath('ya_recibido', true);

        $this->assertSame(1, IntegracionEvento::pendientes()->count());
        $this->assertSame($saldo, MovimientoCuenta::saldoPendiente($this->ana->id));
        $this->assertSame($movimientos, MovimientoCuenta::count());
        $this->assertSame(1, SerialProducto::count());

        // bandeja (admin) con la compra enlazada; aviso en Home
        $eventos = $this->props($this->admin, '/activopos/pendientes')['eventos'];
        $this->assertSame('T-000123', $eventos[0]['ticket']);
        $this->assertSame('Garmin Forerunner 265 Negro', $eventos[0]['lineas'][0]['descripcion']);
        $this->assertSame(1, $this->props($this->admin, '/home')['pendientesActivoPos']);
    }

    public function test_evento_de_una_venta_desconocida_responde_404(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas/ap:33:sale:99999/eventos', ['evento_id' => 'ap:33:return:1', 'tipo' => 'anulacion'])
            ->assertStatus(404)->assertJsonPath('error', 'venta_no_encontrada');
    }

    public function test_bandeja_solo_admin_y_marcar_aplicado_o_descartar(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);
        $this->api('POST', '/api/activopos/v1/ventas/ap:33:sale:12345/eventos', ['evento_id' => 'ap:33:return:77', 'tipo' => 'devolucion'])->assertStatus(202);
        $this->api('POST', '/api/activopos/v1/ventas/ap:33:sale:12345/eventos', ['evento_id' => 'ap:33:void:5', 'tipo' => 'anulacion'])->assertStatus(202);
        [$dev, $anul] = IntegracionEvento::pendientes()->orderBy('id')->get()->all();

        $this->actingAs($this->operador)->get('/activopos/pendientes')->assertForbidden();
        $this->actingAs($this->operador)->post("/activopos/pendientes/{$dev->id}/aplicado")->assertForbidden();

        $this->actingAs($this->admin)->post("/activopos/pendientes/{$dev->id}/descartar", ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->actingAs($this->admin)->post("/activopos/pendientes/{$dev->id}/aplicado", ['nota' => 'Ajuste hecho en la ficha'])->assertRedirect();
        $this->actingAs($this->admin)->post("/activopos/pendientes/{$anul->id}/descartar", ['motivo' => 'Duplicado en ActivoPOS'])->assertRedirect();

        $this->assertSame('aplicado', $dev->fresh()->estado);
        $this->assertSame($this->admin->id, $dev->fresh()->aplicado_por);
        $this->assertSame('descartado', $anul->fresh()->estado);
        $this->assertSame(0, IntegracionEvento::pendientes()->count());
        // nada de esto mueve dinero
        $this->assertSame(349.0, MovimientoCuenta::saldoPendiente($this->ana->id));
    }

    // ---- ventas solo en Kredix ----

    public function test_ventas_solo_en_kredix_lista_lo_vendido_aqui_desde_el_arranque(): void
    {
        $this->actingAs($this->admin)->put('/configuracion/activopos', ['desde' => now()->subDays(5)->toDateString()])->assertRedirect();
        $this->assertSame(now()->subDays(5)->toDateString(), Configuracion::valorDe('activopos_puente_desde'));

        $compra = fn (string $fecha, string $desc) => $this->actingAs($this->operador)->post('/movimientos', [
            'tipo' => 'cargo', 'cliente_id' => $this->ana->id, 'fecha' => $fecha, 'modalidad_precio' => 'divisa',
            'productos' => [['descripcion' => $desc, 'cantidad' => 2, 'precio_unitario' => 30]], 'plazo_meses' => 1, 'frecuencia_pago' => 'mensual',
        ])->assertSessionHasNoErrors();
        $compra(now()->subDays(10)->toDateString(), 'Casco viejo');      // antes del arranque
        $compra(now()->subDays(2)->toDateString(), 'Casco Giro');        // despues
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201); // de ActivoPOS: no se lista

        $props = $this->props($this->admin, '/activopos/ventas-solo-kredix?desde='.now()->subDays(30)->toDateString().'&hasta='.now()->toDateString());
        $this->assertSame(['Casco Giro'], array_column($props['lineas'], 'articulo'));
        $this->assertSame(2.0, (float) $props['porArticulo'][0]['cantidad']);
        $this->assertSame('kredix', MovimientoCuenta::where('descripcion', 'Casco Giro')->value('origen'));

        $this->actingAs($this->operador)->get('/activopos/ventas-solo-kredix')->assertForbidden();
        $this->actingAs($this->operador)->put('/configuracion/activopos', ['desde' => null])->assertForbidden();
    }

    public function test_formulario_avisa_cuando_el_puente_esta_activo(): void
    {
        $this->assertFalse($this->props($this->operador, '/clientes/'.$this->ana->id)['puenteActivoPos']);
        Configuracion::updateOrCreate(['clave' => 'activopos_puente_desde'], ['valor' => now()->toDateString()]);
        $this->assertTrue($this->props($this->operador, '/clientes/'.$this->ana->id)['puenteActivoPos']);
    }

    public function test_la_ficha_recibe_origen_y_ticket_para_la_insignia(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);

        $movs = $this->props($this->operador, '/clientes/'.$this->ana->id)['movimientos'];
        $this->assertSame(['activopos', 'activopos'], array_column($movs, 'origen'));
        $this->assertSame(['T-000123', 'T-000123'], array_column($movs, 'ticket_externo'));
    }

    // ---- venta financiada con plan (contrato v1.2) ----

    public function test_reglas_credito_informa_el_tope_de_cuotas_del_plan(): void
    {
        $this->api('GET', '/api/activopos/v1/reglas-credito')->assertOk()->assertJsonPath('plan.cuotas_max', 36);
    }

    public function test_venta_con_plan_crea_el_plan_con_cuotas_por_frecuencia_mora_e_inicial_de_activopos(): void
    {
        $r = $this->api('POST', '/api/activopos/v1/ventas', $this->venta([
            'fecha' => '2026-12-01',
            'plan' => ['numero_cuotas' => 6, 'porcentaje_mora' => 5],
        ]))->assertStatus(201)->assertJsonPath('ya_recibida', false);

        $cargo = MovimientoCuenta::where('tipo', 'cargo')->sole();
        $plan = PlanFinanciamiento::with('cuotas')->sole();
        $this->assertSame($cargo->id, $plan->movimiento_cuenta_id);
        $this->assertSame(6, (int) $plan->numero_cuotas);
        $this->assertSame(5.0, (float) $plan->porcentaje_mora);
        $this->assertSame(100.0, (float) $plan->monto_inicial);
        $this->assertSame('quincenal', $plan->frecuencia_pago);
        $this->assertFalse((bool) $plan->aplicado_mora);

        // 449 - 100 = 349 en 6 cuotas quincenales desde la fecha de la venta; la ultima absorbe los centavos
        $cuotas = $plan->cuotas->sortBy('numero')->values();
        $this->assertSame(['2026-12-16', '2026-12-31', '2027-01-15', '2027-01-30', '2027-02-14', '2027-03-01'],
            $cuotas->map(fn (Cuota $c) => $c->fecha_vencimiento->toDateString())->all());
        $this->assertSame(349.0, round($cuotas->sum(fn (Cuota $c) => (float) $c->monto_pactado), 2));
        $this->assertSame(58.16, (float) $cuotas[0]->monto_pactado);
        $this->assertSame(58.20, (float) $cuotas[5]->monto_pactado);

        // la respuesta trae el plan tal cual quedo en Kredix
        $this->assertSame($plan->id, $r->json('plan.plan_id'));
        $this->assertSame(['numero' => 1, 'monto_usd' => 58.16, 'vence' => '2026-12-16'], $r->json('plan.cuotas.0'));
        $this->assertSame(['numero' => 6, 'monto_usd' => 58.2, 'vence' => '2027-03-01'], $r->json('plan.cuotas.5'));

        // la inicial del plan: cobrada en ActivoPOS, validada, a nombre del usuario de integracion
        $inicial = MovimientoCuenta::where('tipo', 'abono')->sole();
        $this->assertSame('activopos', $inicial->origen);
        $this->assertSame('T-000123', $inicial->ticket_externo);
        $this->assertSame('validado', $inicial->estado_validacion);
        $this->assertSame($plan->id, $inicial->plan_financiamiento_id);
        $this->assertTrue((bool) $inicial->es_inicial);
        $this->assertSame(100.0, (float) $inicial->monto);
        $this->assertSame('zelle', $inicial->metodo_pago);
        $this->assertStringStartsWith('Cobrado en ActivoPOS · Ticket T-000123', $inicial->comentario);
        $this->assertSame(User::integracionActivoPos()->id, $inicial->registrado_por);
        $this->assertEqualsCanonicalizing([$cargo->id, $inicial->id], $r->json('movimiento_ids'));

        // el cargo sigue siendo el de un credito de ActivoPOS (plazo y frecuencia se guardan igual)
        $this->assertSame('activopos', $cargo->origen);
        $this->assertSame(3, (int) $cargo->plazo_meses);
        $this->assertSame(349.0, MovimientoCuenta::saldoPendiente($this->ana->id));
    }

    public function test_la_inicial_del_plan_no_entra_a_cobrado_hoy_cierre_conciliacion_ni_kpi(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta(['plan' => ['numero_cuotas' => 3, 'porcentaje_mora' => 10]]))->assertStatus(201);

        $home = $this->props($this->admin, '/home');
        $this->assertSame(0.0, (float) $home['cobradoHoy']);
        $this->assertSame(100.0, (float) $home['cobradoActivoPosHoy']);
        $this->assertSame(0.0, (float) collect($home['cierreDelDia'])->sum('total'));
        $this->assertSame(349.0, (float) $home['enCalle']);

        $conciliacion = $this->props($this->admin, '/conciliacion?estado=todos');
        $this->assertSame([], $conciliacion['movimientos']['data']);

        $kpi = $this->props($this->admin, '/kpi');
        $this->assertSame(0.0, (float) $kpi['periodos']['mes']['actual']['cobrado']);
        $this->assertSame([], array_column($kpi['actividadCobradores'], 'nombre'));
    }

    public function test_plan_con_inicial_cero_financia_el_total(): void
    {
        $r = $this->api('POST', '/api/activopos/v1/ventas', $this->venta([
            'inicial' => ['monto_usd' => 0],
            'plan' => ['numero_cuotas' => 4, 'porcentaje_mora' => 0],
        ]))->assertStatus(201);

        $plan = PlanFinanciamiento::with('cuotas')->sole();
        $this->assertSame(0.0, (float) $plan->monto_inicial);
        $this->assertSame(449.0, round($plan->cuotas->sum(fn (Cuota $c) => (float) $c->monto_pactado), 2));
        $this->assertSame(0, MovimientoCuenta::where('tipo', 'abono')->count());
        $this->assertSame(449.0, MovimientoCuenta::saldoPendiente($this->ana->id));
        $this->assertCount(4, $r->json('plan.cuotas'));

        // sin el bloque inicial tambien vale (inicial 0)
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta([
            'referencia_externa' => 'ap:33:sale:12399', 'inicial' => null,
            'productos' => [['linea_ap' => 1, 'descripcion' => 'Casco Giro', 'cantidad' => 1, 'precio_unitario_usd' => 90]],
            'plan' => ['numero_cuotas' => 2, 'porcentaje_mora' => 5],
        ]))->assertStatus(201)->assertJsonPath('plan.cuotas.1.monto_usd', 45);
        $this->assertSame(539.0, MovimientoCuenta::saldoPendiente($this->ana->id));
    }

    public function test_plan_en_venta_de_contado_responde_422_plan_invalido(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta([
            'tipo' => 'contado', 'inicial' => ['metodo' => 'punto_venta'], 'plazo_meses' => null, 'frecuencia_pago' => null,
            'plan' => ['numero_cuotas' => 3, 'porcentaje_mora' => 5],
        ]))->assertStatus(422)->assertJsonPath('error', 'plan_invalido');

        $this->assertSame(0, MovimientoCuenta::count());
        $this->assertSame(0, IntegracionEvento::count());
    }

    public function test_numero_de_cuotas_o_mora_fuera_de_rango_responde_422_plan_invalido(): void
    {
        foreach ([
            ['numero_cuotas' => 0, 'porcentaje_mora' => 5],
            ['numero_cuotas' => 37, 'porcentaje_mora' => 5],
            ['numero_cuotas' => 2.5, 'porcentaje_mora' => 5],
            ['numero_cuotas' => 6, 'porcentaje_mora' => 101],
            ['numero_cuotas' => 6],
            [],
        ] as $plan) {
            $this->api('POST', '/api/activopos/v1/ventas', $this->venta(['plan' => $plan]))
                ->assertStatus(422)->assertJsonPath('error', 'plan_invalido');
        }

        $this->assertSame(0, MovimientoCuenta::count());
        $this->assertSame(0, PlanFinanciamiento::count());

        // los extremos validos pasan
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta(['plan' => ['numero_cuotas' => 36, 'porcentaje_mora' => 100]]))
            ->assertStatus(201);
        $this->assertSame(36, PlanFinanciamiento::sole()->cuotas()->count());
    }

    public function test_reenvio_de_una_venta_con_plan_devuelve_el_mismo_plan_sin_crear_otro(): void
    {
        $cuerpo = $this->venta(['plan' => ['numero_cuotas' => 6, 'porcentaje_mora' => 5]]);
        $primera = $this->api('POST', '/api/activopos/v1/ventas', $cuerpo)->assertStatus(201);
        $segunda = $this->api('POST', '/api/activopos/v1/ventas', $cuerpo)->assertStatus(200)->assertJsonPath('ya_recibida', true);

        $this->assertSame($primera->json('plan'), $segunda->json('plan'));
        $this->assertSame($primera->json('compra_id'), $segunda->json('compra_id'));
        $this->assertSame(1, PlanFinanciamiento::count());
        $this->assertSame(6, Cuota::count());
        $this->assertSame(1, MovimientoCuenta::where('tipo', 'abono')->count());
    }

    public function test_sin_plan_sigue_siendo_credito_simple(): void
    {
        $r = $this->api('POST', '/api/activopos/v1/ventas', $this->venta())->assertStatus(201);

        $this->assertNull($r->json('plan'));
        $this->assertArrayNotHasKey('plan', $r->json());
        $this->assertSame(0, PlanFinanciamiento::count());
        $inicial = MovimientoCuenta::where('tipo', 'abono')->sole();
        $this->assertNull($inicial->plan_financiamiento_id);
        $this->assertFalse((bool) $inicial->es_inicial);
        $this->assertSame(MovimientoCuenta::where('tipo', 'cargo')->value('compra_id'), $inicial->compra_id);
    }

    public function test_la_mora_del_plan_de_activopos_se_aplica_desde_la_ficha_como_cualquier_plan(): void
    {
        $this->api('POST', '/api/activopos/v1/ventas', $this->venta(['plan' => ['numero_cuotas' => 6, 'porcentaje_mora' => 5]]))->assertStatus(201);
        $plan = PlanFinanciamiento::sole();

        $this->actingAs($this->admin)->post("/planes-financiamiento/{$plan->id}/aplicar-mora")->assertRedirect("/clientes/{$this->ana->id}");

        // 5 % del total de la compra (449)
        $mora = MovimientoCuenta::where('descripcion', 'like', 'Mora%')->sole();
        $this->assertSame(22.45, (float) $mora->monto);
        $this->assertTrue((bool) $plan->fresh()->aplicado_mora);
        $this->assertSame(round(349 + 22.45, 2), MovimientoCuenta::saldoPendiente($this->ana->id));
    }

    // ---- usuario de integracion ----

    public function test_usuario_de_integracion_existe_y_no_puede_iniciar_sesion(): void
    {
        $u = User::integracionActivoPos();
        $this->assertNotNull($u);
        $this->assertTrue($u->es_integracion);

        // aun si alguien le pusiera una contrasena conocida y lo activara, el login lo rechaza
        $u->forceFill(['password' => Hash::make('clave-de-prueba'), 'activo' => true])->save();
        $this->post('/login', ['email' => $u->email, 'password' => 'clave-de-prueba'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
