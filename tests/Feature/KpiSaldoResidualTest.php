<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

// El KPI decide "tiene saldo" con la misma regla que la Cartelera (saldo redondeado a centavos > 0):
// un cliente pagado con residuo de coma flotante no cuenta como deudor ni como cartera fria.
class KpiSaldoResidualTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $migraciones = collect(glob(database_path('migrations/*.php')))
            ->reject(fn ($p) => str_contains($p, 'replace_procesado_con_estado_en_prospectos_200k'))
            ->values()->all();
        Artisan::call('migrate', ['--path' => $migraciones, '--realpath' => true]);
    }

    private function mov(Cliente $c, string $tipo, float $monto, int $user): void
    {
        MovimientoCuenta::create(['cliente_id' => $c->id, 'tipo' => $tipo, 'monto' => $monto, 'moneda' => 'USD',
            'fecha' => now()->subDays(90), 'descripcion' => 'prueba', 'registrado_por' => $user]);
    }

    public function test_saldo_residual_no_cuenta_como_deudor_y_deuda_real_si(): void
    {
        $user = User::factory()->create(['es_admin' => true]);

        // cargo 0.04 - abonos 0.03 y 0.01: en float el saldo queda en ~1.7e-18 (> 0 sin redondear), en la vida real 0.00
        $pagado = Cliente::create(['nombre' => 'Pagado Residuo']);
        $this->mov($pagado, 'cargo', 0.04, $user->id);
        $this->mov($pagado, 'abono', 0.03, $user->id);
        $this->mov($pagado, 'abono', 0.01, $user->id);

        $debe = Cliente::create(['nombre' => 'Debe Real']);
        $this->mov($debe, 'cargo', 100, $user->id);

        $props = $this->actingAs($user)->get('/kpi?tab=general')->assertOk()->viewData('page')['props'];

        $this->assertSame(1, $props['saludCartera']['fria'], 'solo el deudor real es cartera fria');
        $this->assertSame(0, $props['saludCartera']['al_dia'] + $props['saludCartera']['atrasados']);
        $this->assertEqualsWithDelta(100.0, $props['antiguedadCartera']['60+'], 0.001);
    }
}
