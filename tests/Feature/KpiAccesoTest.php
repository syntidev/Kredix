<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

// Lote 13: KPI Taller visible para todos; KPI General solo admin, filtrado en el servidor
class KpiAccesoTest extends TestCase
{
    private const GENERAL = ['dineroEnCalle', 'periodos', 'semanasDelMes', 'ultimos6Meses', 'actividadCobradores',
        'antiguedadCartera', 'saludCartera', 'totalClientesActivos', 'clientesNuevosEsteMes', 'crecimientoClientesPct'];

    protected function setUp(): void
    {
        parent::setUp();

        $migraciones = collect(glob(database_path('migrations/*.php')))
            ->reject(fn ($p) => str_contains($p, 'replace_procesado_con_estado_en_prospectos_200k'))
            ->values()->all();
        Artisan::call('migrate', ['--path' => $migraciones, '--realpath' => true]);

        $cliente = Cliente::create(['nombre' => 'Ana Perez', 'telefono' => '+584141234567']);
        MovimientoCuenta::create(['cliente_id' => $cliente->id, 'tipo' => 'cargo', 'monto' => 987.65, 'moneda' => 'USD', 'fecha' => now(),
            'descripcion' => 'bici', 'registrado_por' => User::factory()->create()->id]);
    }

    public function test_quien_no_es_admin_ve_taller_y_ningun_dato_general(): void
    {
        foreach ([['rol_taller' => true], [], ['rol_taller' => true, 'es_admin' => true]] as $atributos) {
            $usuario = User::factory()->create($atributos);

            foreach (['/kpi', '/kpi?rango_taller=mes'] as $url) {
                $respuesta = $this->actingAs($usuario)->get($url)->assertOk();
                $props = $respuesta->viewData('page')['props'];

                $this->assertArrayHasKey('totales', $props['kpiTaller']);
                $this->assertFalse($props['verGeneral']);
                foreach (self::GENERAL as $clave) {
                    $this->assertArrayNotHasKey($clave, $props);
                }
                $this->assertStringNotContainsString('987.65', json_encode($props));
            }

            $this->actingAs($usuario)->get('/kpi?tab=general')->assertRedirect('/kpi');
        }
    }

    public function test_admin_sigue_viendo_general_y_taller(): void
    {
        $admin = User::factory()->create(['es_admin' => true]);
        $props = $this->actingAs($admin)->get('/kpi?tab=general')->assertOk()->viewData('page')['props'];

        $this->assertTrue($props['verGeneral']);
        $this->assertArrayHasKey('kpiTaller', $props);
        foreach (self::GENERAL as $clave) {
            $this->assertArrayHasKey($clave, $props);
        }
        $this->assertSame(987.65, (float) $props['dineroEnCalle']);
    }

    public function test_el_rol_taller_no_gana_ningun_otro_modulo(): void
    {
        $tecnico = User::factory()->create(['rol_taller' => true]);

        foreach (['/cartera', '/clientes', '/configuracion', '/ventas', '/ventas/lineas', '/conciliacion', '/usuarios'] as $url) {
            $this->actingAs($tecnico)->get($url)->assertForbidden();
        }
    }
}
