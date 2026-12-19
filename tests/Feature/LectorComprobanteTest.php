<?php

namespace Tests\Feature;

use App\Models\MovimientoCuenta;
use App\Models\User;
use App\Services\Ia\LectorComprobante;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\TablasCartera;
use Tests\TestCase;

/**
 * Lectura IA del comprobante de abono (POST /movimientos/leer-comprobante) + referencia reutilizada en el validador
 * de duplicados existente. NVIDIA nunca se llama de verdad: Http::fake con respuestas simuladas a partir de las
 * capturas reales de Carlos, anonimizadas (sin nombres, correos ni cedulas).
 */
class LectorComprobanteTest extends TestCase
{
    use TablasCartera;

    private const KEY = 'nvapi-clave-secreta-de-prueba';

    private User $usuario;

    private int $clienteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearTablasCartera();
        Schema::table('users', fn (Blueprint $t) => $t->boolean('es_integracion')->default(false));

        $this->usuario = User::create(['name' => 'Operador', 'email' => 'op@kredix.local', 'password' => bcrypt('x')]);
        $this->clienteId = DB::table('clientes')->insertGetId(['nombre' => 'Cliente Uno', 'created_at' => now(), 'updated_at' => now()]);

        $storage = sys_get_temp_dir().'/kredix-ocr-test';
        @mkdir($storage.'/logs', 0777, true);
        @unlink($storage.'/logs/laravel.log');
        $this->app->useStoragePath($storage);

        config([
            'ia.api_key' => self::KEY,
            'ia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'ia.ocr_comprobantes' => true,
            'ia.modelo_vision' => 'meta/llama-3.2-11b-vision-instruct',
        ]);
    }

    private function fakeModelo(string $contenido): void
    {
        Http::fake(['integrate.api.nvidia.com/*' => Http::response([
            'model' => 'meta/llama-3.2-11b-vision-instruct',
            'choices' => [['message' => ['content' => $contenido]]],
        ])]);
    }

    private function leer(?User $usuario = null)
    {
        return $this->actingAs($usuario ?? $this->usuario)->post('/movimientos/leer-comprobante', [
            'comprobante' => UploadedFile::fake()->image('comprobante.jpg', 900, 1600),
        ], ['Accept' => 'application/json']);
    }

    // --- una prueba por fila de la tabla de ejemplos ---------------------------------------------------------

    public function test_binance_pay_usdt_toma_el_id_de_la_orden_y_llena_el_monto_en_usd(): void
    {
        $this->fakeModelo('{"plataforma":"Binance Pay","metodo":"binance","monto":"100","moneda":"USDT","referencia":"472136679738712064","fecha":"2026-12-16","confianza":"alta"}');

        $this->leer()->assertOk()
            ->assertJsonPath('disponible', true)
            ->assertJsonPath('lectura.metodo', 'binance')
            ->assertJsonPath('lectura.moneda', 'USDT')
            ->assertJsonPath('lectura.monto_usd', 100)
            ->assertJsonPath('lectura.monto_bs', null)
            ->assertJsonPath('lectura.referencia', '472136679738712064')
            ->assertJsonPath('lectura.revisar', []);

        Http::assertSent(function (Request $r) {
            $partes = $r['messages'][0]['content'];

            return $r->url() === 'https://integrate.api.nvidia.com/v1/chat/completions'
                && $r['model'] === 'meta/llama-3.2-11b-vision-instruct'
                && str_starts_with($partes[0]['image_url']['url'], 'data:image/jpeg;base64,')
                && str_contains($partes[1]['text'], 'Id. de la orden');
        });
    }

    public function test_zelle_wells_fargo_toma_la_confirmacion(): void
    {
        $this->fakeModelo('{"plataforma":"Zelle Wells Fargo","metodo":"zelle","monto":"105.00","moneda":"USD","referencia":"WFCT2326W97P","fecha":"","confianza":"alta"}');

        $this->leer()->assertJsonPath('lectura.metodo', 'zelle')
            ->assertJsonPath('lectura.monto_usd', 105)
            ->assertJsonPath('lectura.referencia', 'WFCT2326W97P');
    }

    public function test_zelle_bank_of_america_con_fecha(): void
    {
        $this->fakeModelo('{"plataforma":"Bank of America","metodo":"zelle","monto":"$185.00","moneda":"USD","referencia":"tz6i4ubze","fecha":"2026-12-15","confianza":"media"}');

        $this->leer()->assertJsonPath('lectura.monto_usd', 185)
            ->assertJsonPath('lectura.referencia', 'tz6i4ubze')
            ->assertJsonPath('lectura.fecha', '2026-12-15');
    }

    public function test_zelle_sin_numero_de_confirmacion_deja_la_referencia_vacia_para_que_la_pida_la_persona(): void
    {
        $this->fakeModelo('{"plataforma":"Zelle","metodo":"zelle","monto":"95.00","moneda":"USD","referencia":"","fecha":"","confianza":"media"}');

        $this->leer()->assertJsonPath('lectura.referencia', '')
            ->assertJsonPath('lectura.monto_usd', 95)
            ->assertJsonPath('lectura.revisar', ['referencia']);
    }

    public function test_mercantil_tpago_en_bolivares_no_convierte_ni_llena_el_monto_usd(): void
    {
        $this->fakeModelo('{"plataforma":"Mercantil Tpago","metodo":"pago_movil","monto":"75.180,43","moneda":"Bs.","referencia":"88640033","fecha":"16/12/2026","confianza":"media"}');

        $this->leer()->assertJsonPath('lectura.metodo', 'pago_movil')
            ->assertJsonPath('lectura.moneda', 'VES')
            ->assertJsonPath('lectura.monto_bs', 75180.43)
            ->assertJsonPath('lectura.monto_usd', null)
            ->assertJsonPath('lectura.referencia', '88640033')
            ->assertJsonPath('lectura.fecha', '2026-12-16')
            ->assertJsonPath('lectura.revisar', ['monto']);
    }

    public function test_bancamiga_pago_movil_en_bolivares(): void
    {
        $this->fakeModelo('{"plataforma":"Bancamiga","metodo":"pago movil","monto":"23.650,00","moneda":"VES","referencia":"56169165","fecha":"14/12/26","confianza":"alta"}');

        $this->leer()->assertJsonPath('lectura.metodo', 'pago_movil')
            ->assertJsonPath('lectura.monto_bs', 23650)
            ->assertJsonPath('lectura.monto_usd', null)
            ->assertJsonPath('lectura.referencia', '56169165')
            ->assertJsonPath('lectura.fecha', '2026-12-14');
    }

    public function test_banesco_usd_toma_el_comprobante_nro_y_no_el_id_de_transaccion(): void
    {
        $this->fakeModelo('{"plataforma":"Banesco","metodo":"transferencia","monto":"6,000.00","moneda":"USD","referencia":"FT26349NNWWMW","fecha":"","confianza":"alta"}');

        $this->leer()->assertJsonPath('lectura.metodo', 'transferencia')
            ->assertJsonPath('lectura.monto_usd', 6000)
            ->assertJsonPath('lectura.referencia', 'FT26349NNWWMW');

        $this->assertStringContainsString('Comprobante Nro', LectorComprobante::prompt());
        $this->assertStringContainsString('Nunca uses teléfono, cédula, número de cuenta, correo ni "ID de transacción"', LectorComprobante::prompt());
    }

    // --- robustez ----------------------------------------------------------------------------------------------

    public function test_json_mal_formado_se_lee_de_forma_tolerante(): void
    {
        $this->fakeModelo("Claro, aquí está:\n```json\n{metodo: zelle, monto: \"105.00\", moneda: USD, referencia: WFCT2326W97P, confianza: alta\n```");

        $this->leer()->assertJsonPath('disponible', true)
            ->assertJsonPath('lectura.metodo', 'zelle')
            ->assertJsonPath('lectura.monto_usd', 105)
            ->assertJsonPath('lectura.referencia', 'WFCT2326W97P');
    }

    public function test_metodo_fuera_de_lista_queda_vacio(): void
    {
        $this->fakeModelo('{"metodo":"paypal","monto":"20","moneda":"USD","referencia":"ABCD1234","confianza":"alta"}');

        $this->leer()->assertJsonPath('lectura.metodo', '');
    }

    public function test_telefono_o_cedula_nunca_quedan_como_referencia(): void
    {
        $this->fakeModelo('{"metodo":"pago_movil","monto":"100,00","moneda":"VES","referencia":"0414-1234567","confianza":"media"}');
        $this->leer()->assertJsonPath('lectura.referencia', '');

        $this->assertSame('', LectorComprobante::normalizarReferencia('V-12.345.678'));
        $this->assertSame('', LectorComprobante::normalizarReferencia('cliente@correo.com'));
        $this->assertSame('WFCT2326W97P', LectorComprobante::normalizarReferencia('WFCT 2326-W97P'));
    }

    public function test_formatos_de_monto(): void
    {
        $this->assertSame(75180.43, LectorComprobante::parsearMonto('75.180,43'));
        $this->assertSame(6000.0, LectorComprobante::parsearMonto('6,000.00'));
        $this->assertSame(185.0, LectorComprobante::parsearMonto('$185.00'));
        $this->assertSame(23650.0, LectorComprobante::parsearMonto('Bs. 23.650,00'));
        $this->assertSame(23650.0, LectorComprobante::parsearMonto('23.650'));
        $this->assertSame(1250.5, LectorComprobante::parsearMonto('1.250,50'));
        $this->assertSame(100.0, LectorComprobante::parsearMonto('100'));
        $this->assertSame(12.5, LectorComprobante::parsearMonto('12,5'));
        $this->assertNull(LectorComprobante::parsearMonto('sin monto'));
    }

    // --- interruptor, fallas y seguridad -----------------------------------------------------------------------

    public function test_interruptor_apagado_responde_no_disponible_sin_llamar_a_nvidia(): void
    {
        config(['ia.ocr_comprobantes' => false]);
        Http::fake();

        $this->leer()->assertOk()->assertJsonPath('disponible', false)->assertJsonStructure(['motivo']);
        Http::assertNothingSent();
    }

    public function test_error_http_de_la_ia_responde_no_disponible_sin_la_key(): void
    {
        Http::fake(['integrate.api.nvidia.com/*' => Http::response('fallo interno con '.self::KEY, 500)]);

        $r = $this->leer()->assertOk()->assertJsonPath('disponible', false);
        $this->assertStringNotContainsString(self::KEY, $r->getContent());
        $log = (string) @file_get_contents(storage_path('logs/laravel.log'));
        $this->assertStringNotContainsString(self::KEY, $log);
    }

    public function test_timeout_de_la_ia_responde_no_disponible(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->leer()->assertOk()->assertJsonPath('disponible', false);
    }

    public function test_host_que_no_es_nvidia_no_recibe_la_imagen(): void
    {
        config(['ia.base_url' => 'https://otro-host.example.com/v1']);
        Http::fake();

        $this->leer()->assertOk()->assertJsonPath('disponible', false);
        Http::assertNothingSent();
    }

    public function test_el_endpoint_no_guarda_nada(): void
    {
        $this->fakeModelo('{"metodo":"zelle","monto":"105","moneda":"USD","referencia":"WFCT2326W97P","confianza":"alta"}');

        $this->leer()->assertOk();

        $this->assertSame(0, MovimientoCuenta::count());
        $this->assertSame(0, DB::table('activity_log')->count());
    }

    public function test_cuenta_de_integracion_recibe_403_y_sin_sesion_va_al_login(): void
    {
        Http::fake();
        $integracion = User::create(['name' => 'ActivoPOS', 'email' => 'ap@kredix.local', 'password' => bcrypt('x'), 'es_integracion' => true]);

        $this->leer($integracion)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->post('/movimientos/leer-comprobante')->assertRedirect('/login');
        Http::assertNothingSent();
    }

    public function test_limite_de_20_lecturas_por_minuto_por_usuario(): void
    {
        $this->fakeModelo('{"metodo":"zelle","monto":"1","moneda":"USD","referencia":"ABCD1234","confianza":"alta"}');

        for ($i = 0; $i < 20; $i++) {
            $this->leer()->assertOk();
        }
        $this->leer()->assertStatus(429)->assertJsonPath('disponible', false);
    }

    // --- trazabilidad ------------------------------------------------------------------------------------------

    public function test_el_abono_guarda_lo_leido_en_bs_y_lo_que_cambio_el_operador(): void
    {
        $lectura = ['metodo' => 'pago_movil', 'monto' => 23650, 'moneda' => 'VES', 'monto_usd' => null, 'monto_bs' => 23650,
            'referencia' => '56169165', 'fecha' => '2026-12-14', 'plataforma' => 'Bancamiga', 'confianza' => 'alta', 'modelo' => 'meta/llama-3.2-11b-vision-instruct'];

        $this->actingAs($this->usuario)->post('/movimientos', [
            'tipo' => 'abono', 'cliente_id' => $this->clienteId, 'fecha' => '2026-12-14', 'descripcion' => 'Abono',
            'monto' => 50, 'metodo_pago' => 'pago_movil', 'referencia' => '56169165',
            'comentario' => 'Pendiente de validación · leído del comprobante (Bancamiga, ref. 56169165, Bs 23.650,00)',
            'lectura_ia' => json_encode($lectura),
        ])->assertRedirect();

        $traza = MovimientoCuenta::where('tipo', 'abono')->firstOrFail()->lectura_ia;
        $this->assertSame('23650', $traza['leido']['monto_bs']);
        $this->assertSame('Bancamiga', $traza['leido']['plataforma']);
        // el operador escribio el equivalente en $ (la IA no lo lleno): queda registrado como cambio suyo
        $this->assertEquals(['monto' => ['leido' => null, 'final' => 50]], $traza['cambios_operador']);
    }

    public function test_abono_sin_lectura_ia_deja_la_columna_vacia(): void
    {
        $this->actingAs($this->usuario)->post('/movimientos', [
            'tipo' => 'abono', 'cliente_id' => $this->clienteId, 'fecha' => '2026-12-14', 'descripcion' => 'Abono',
            'monto' => 20, 'metodo_pago' => 'efectivo', 'comentario' => 'efectivo en tienda',
        ])->assertRedirect();

        $this->assertNull(MovimientoCuenta::where('tipo', 'abono')->firstOrFail()->lectura_ia);
    }

    // --- referencia reutilizada dentro del validador de duplicados existente -----------------------------------

    private function abonoExistente(int $clienteId, string $referencia, string $metodo, float $monto = 80): MovimientoCuenta
    {
        return MovimientoCuenta::create([
            'cliente_id' => $clienteId, 'fecha' => '2026-12-10', 'tipo' => 'abono', 'descripcion' => 'Abono',
            'monto' => $monto, 'metodo_pago' => $metodo, 'referencia' => $referencia, 'comentario' => 'x',
            'registrado_por' => $this->usuario->id,
        ]);
    }

    private function verificar(array $datos)
    {
        return $this->actingAs($this->usuario)->postJson('/movimientos/verificar-duplicado-abono', [
            'cliente_id' => $this->clienteId, 'monto' => 105, ...$datos,
        ]);
    }

    public function test_la_misma_referencia_en_otro_cliente_se_detecta_en_el_flujo_existente(): void
    {
        $otro = DB::table('clientes')->insertGetId(['nombre' => 'Cliente Dos', 'created_at' => now(), 'updated_at' => now()]);
        $previo = $this->abonoExistente($otro, 'WFCT-2326 W97P', 'zelle');

        $this->verificar(['referencia' => 'wfct2326w97p', 'metodo_pago' => 'zelle'])->assertOk()
            ->assertJsonPath('duplicado', null)
            ->assertJsonPath('referencia_duplicada.coincidencia', 'exacta')
            ->assertJsonPath('referencia_duplicada.movimiento_id', $previo->id)
            ->assertJsonPath('referencia_duplicada.cliente', 'Cliente Dos')
            ->assertJsonPath('referencia_duplicada.fecha', '10/12/2026');
    }

    public function test_referencia_parcial_es_posible_duplicado_solo_en_el_mismo_metodo(): void
    {
        $this->abonoExistente($this->clienteId, '88640033', 'pago_movil');

        $this->verificar(['referencia' => '0033', 'metodo_pago' => 'pago_movil'])
            ->assertJsonPath('referencia_duplicada.coincidencia', 'posible');
        $this->verificar(['referencia' => '0033', 'metodo_pago' => 'zelle'])
            ->assertJsonPath('referencia_duplicada', null);
        // dos referencias completas distintas con la misma terminacion no son duplicado
        $this->verificar(['referencia' => '12340033', 'metodo_pago' => 'pago_movil'])
            ->assertJsonPath('referencia_duplicada', null);
    }

    public function test_abono_anulado_no_cuenta_como_referencia_usada(): void
    {
        $this->abonoExistente($this->clienteId, 'FT26349NNWWMW', 'transferencia')->delete();

        $this->verificar(['referencia' => 'FT26349NNWWMW', 'metodo_pago' => 'transferencia'])
            ->assertJsonPath('referencia_duplicada', null);
    }

    public function test_el_chequeo_viejo_por_monto_sigue_igual_y_convive_con_el_de_referencia(): void
    {
        $this->abonoExistente($this->clienteId, 'WFCT2326W97P', 'zelle', 105);

        // sin referencia: respuesta de siempre
        $this->verificar([])->assertJsonPath('duplicado.monto', 105)->assertJsonPath('referencia_duplicada', null);
        // con referencia: ambos avisos en la misma respuesta (un solo modal en la UI)
        $this->verificar(['referencia' => 'WFCT2326W97P', 'metodo_pago' => 'zelle'])
            ->assertJsonPath('duplicado.monto', 105)
            ->assertJsonPath('referencia_duplicada.coincidencia', 'exacta');
    }
}
