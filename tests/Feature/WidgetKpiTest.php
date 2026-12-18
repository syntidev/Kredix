<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class WidgetKpiTest extends TestCase
{
    private const RUTA = '/api/widget/kpi';

    private const CLAVES = ['mes', 'a_cobrar', 'cobrado_hoy', 'abonos_hoy', 'por_entregar', 'por_entregar_dias', 'otorgado_mes', 'cobrado_mes', 'generado'];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate');
        config(['services.widget_kpi' => ['publico' => true, 'token' => 'token-de-prueba']]);
    }

    private function movimiento(Cliente $cliente, string $tipo, float $monto, int $diasAtras): void
    {
        MovimientoCuenta::create([
            'cliente_id' => $cliente->id, 'tipo' => $tipo, 'monto' => $monto, 'moneda' => 'usd', 'descripcion' => 'x',
            'fecha' => now()->subDays($diasAtras)->toDateString(), 'registrado_por' => User::first()?->id ?? User::factory()->create()->id,
        ]);
    }

    public function test_apagado_o_sin_token_configurado_responde_404(): void
    {
        config(['services.widget_kpi.publico' => false]);
        $this->getJson(self::RUTA.'?t=token-de-prueba')->assertNotFound();

        config(['services.widget_kpi' => ['publico' => true, 'token' => null]]);
        $this->getJson(self::RUTA)->assertNotFound();
        $this->getJson(self::RUTA.'?t=')->assertNotFound();
    }

    public function test_token_ausente_malo_o_arreglo_responde_404_y_nunca_429(): void
    {
        $this->getJson(self::RUTA)->assertNotFound();
        $this->getJson(self::RUTA.'?t[]=token-de-prueba')->assertNotFound();
        foreach (range(1, 25) as $i) {
            $this->getJson(self::RUTA.'?t=malo')->assertNotFound();
        }
    }

    public function test_token_bueno_devuelve_solo_las_claves_esperadas_y_un_residuo_decimal_no_es_deuda(): void
    {
        $atrasado = Cliente::create(['nombre' => 'Atrasado', 'telefono' => '+584141234567']);
        $this->movimiento($atrasado, 'cargo', 100, 30);
        $saldado = Cliente::create(['nombre' => 'Saldado', 'telefono' => '+584141234568']);
        $this->movimiento($saldado, 'cargo', 0.10, 90);
        $this->movimiento($saldado, 'cargo', 0.20, 90);
        $this->movimiento($saldado, 'abono', 0.30, 80);

        $json = $this->getJson(self::RUTA.'?t=token-de-prueba')->assertOk()->json();

        $this->assertSame(self::CLAVES, array_keys($json));
        $this->assertSame(1, $json['a_cobrar']);
    }

    public function test_las_cifras_se_guardan_60_segundos(): void
    {
        $cliente = Cliente::create(['nombre' => 'Ana', 'telefono' => '+584141234567']);
        $pedir = fn () => $this->getJson(self::RUTA.'?t=token-de-prueba')->json('abonos_hoy');
        $this->travelTo(now()->setTime(12, 0));
        $this->assertSame(0, $pedir());
        $this->movimiento($cliente, 'abono', 5, 0);

        $this->assertSame(0, $pedir());
        $this->travel(61)->seconds();
        $this->assertSame(1, $pedir());
    }

    public function test_el_limite_de_20_por_minuto_cuenta_la_ip_real_detras_de_cloudflare(): void
    {
        $pedir = fn (string $proxy, string $ip) => $this->call('GET', self::RUTA, ['t' => 'token-de-prueba'], [], [], ['REMOTE_ADDR' => $proxy, 'HTTP_X_FORWARDED_FOR' => $ip]);
        foreach (range(1, 20) as $i) {
            $pedir('172.64.0.1', '203.0.113.1')->assertOk();
        }

        $pedir('104.16.0.1', '203.0.113.1')->assertStatus(429); // mismo visitante por otro borde de Cloudflare
        $pedir('172.64.0.1', '203.0.113.2')->assertOk();        // otro visitante, mismo borde
    }

    public function test_un_origen_que_no_es_cloudflare_no_puede_falsear_su_ip(): void
    {
        Route::get('/_ip', fn () => request()->ip());

        $this->call('GET', '/_ip', [], [], [], ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.1'])->assertSee('198.51.100.7');
        $this->call('GET', '/_ip', [], [], [], ['REMOTE_ADDR' => '172.64.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.1'])->assertSee('203.0.113.1');
    }
}
