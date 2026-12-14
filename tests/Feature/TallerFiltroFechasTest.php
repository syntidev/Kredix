<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\TicketTaller;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

// Lote 13: filtro desde/hasta del indice de tickets (fecha de ingreso, created_at)
class TallerFiltroFechasTest extends TestCase
{
    private User $tecnico;

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $migraciones = collect(glob(database_path('migrations/*.php')))
            ->reject(fn ($p) => str_contains($p, 'replace_procesado_con_estado_en_prospectos_200k'))
            ->values()->all();
        Artisan::call('migrate', ['--path' => $migraciones, '--realpath' => true]);

        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->tecnico = User::factory()->create(['rol_taller' => true]);
        $this->cliente = Cliente::create(['nombre' => 'Ana Perez', 'telefono' => '+584141234567']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ticket(string $ingreso, array $extra = []): int
    {
        $t = TicketTaller::create([
            'tipo' => 'servicio_cliente', 'cliente_id' => $this->cliente->id, 'tipo_servicio' => 'basico', 'monto_servicio' => 15,
            'motivo_ingreso' => 'revision', 'bici_marca_modelo' => 'Trek', 'categoria_bici' => 'mtb', 'talla_rin' => '29',
            'es_electrica' => false, 'diagnostico' => [], 'mecanico_id' => $this->tecnico->id, 'registrado_por' => $this->tecnico->id,
        ]);
        $t->forceFill(['created_at' => $ingreso, ...$extra])->save();

        return $t->id;
    }

    private function props(string $query): array
    {
        return $this->actingAs($this->tecnico)->get('/taller?'.$query)->assertOk()->viewData('page')['props'];
    }

    private function ids(string $query): array
    {
        return collect($this->props($query)['tickets']['data'])->pluck('id')->sort()->values()->all();
    }

    public function test_rango_desde_hasta_y_bordes_inclusivos(): void
    {
        $antes = $this->ticket('2026-11-04 23:59:59');
        $primero = $this->ticket('2026-11-05 00:00:00');
        $ultimo = $this->ticket('2026-11-10 23:59:59');
        $despues = $this->ticket('2026-11-11 00:00:00');

        $this->assertSame([$primero, $ultimo], $this->ids('desde=2026-11-05&hasta=2026-11-10'));
        $this->assertSame([$primero, $ultimo, $despues], $this->ids('desde=2026-11-05'));
        $this->assertSame([$antes, $primero, $ultimo], $this->ids('hasta=2026-11-10'));
    }

    public function test_rango_invalido_avisa_en_espanol_sin_romper(): void
    {
        $id = $this->ticket('2026-11-05 09:00:00');

        $props = $this->props('desde=2026-11-10&hasta=2026-11-01');
        $this->assertSame('La fecha hasta no puede ser anterior a la fecha desde.', $props['errorFechas']);
        $this->assertSame([$id], array_column($props['tickets']['data'], 'id'));

        $this->assertSame('Fecha no válida.', $this->props('desde=ayer')['errorFechas']);
        $this->assertSame('Fecha no válida.', $this->props('hasta[]=x')['errorFechas']);
    }

    public function test_un_chip_de_periodo_anula_el_rango(): void
    {
        $hoy = $this->ticket('2026-11-20 08:00:00');
        $this->ticket('2026-11-05 09:00:00');

        $this->assertSame([$hoy], $this->ids('rango=hoy&desde=2026-11-01&hasta=2026-11-10'));
        $this->assertNull($this->props('rango=hoy&desde=2026-11-01')['desde']);
    }

    public function test_por_cobrar_combinado_con_rango(): void
    {
        $cargo = MovimientoCuenta::create(['cliente_id' => $this->cliente->id, 'tipo' => 'cargo', 'monto' => 15, 'moneda' => 'USD',
            'fecha' => now(), 'descripcion' => 'taller', 'registrado_por' => $this->tecnico->id]);
        $aCuenta = ['estado' => 'atendido', 'movimiento_cuenta_id' => $cargo->id, 'pagado_en_taller' => false];
        $dentro = $this->ticket('2026-11-05 09:00:00', $aCuenta);
        $this->ticket('2026-10-01 09:00:00', $aCuenta);
        $this->ticket('2026-11-05 09:00:00');

        $this->assertSame([$dentro], $this->ids('por_cobrar=1&desde=2026-11-01'));
    }

    public function test_la_paginacion_conserva_los_filtros(): void
    {
        foreach (range(1, 21) as $i) {
            $this->ticket('2026-11-05 09:00:00');
        }

        $tickets = $this->props('desde=2026-11-01&hasta=2026-11-10&estado=en_proceso')['tickets'];

        $this->assertSame(21, $tickets['total']);
        foreach (['desde=2026-11-01', 'hasta=2026-11-10', 'estado=en_proceso', 'page=2'] as $parte) {
            $this->assertStringContainsString($parte, $tickets['next_page_url']);
        }
    }
}
