<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CedulaNormalizadaTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalizar_cedula_cubre_los_formatos_de_la_data_migrada(): void
    {
        $this->assertSame('8390140', Cliente::normalizarCedula('8.390.140'));
        $this->assertSame('12345678', Cliente::normalizarCedula('V-12.345.678'));
        $this->assertSame('12345678', Cliente::normalizarCedula(' v 12345678 '));
        $this->assertSame('81234567', Cliente::normalizarCedula('E-81.234.567'));
        $this->assertSame('J412345678', Cliente::normalizarCedula('J-41234567-8'));
        $this->assertSame('J000123456', Cliente::normalizarCedula('j-00012345-6'));
        $this->assertSame('G200012345', Cliente::normalizarCedula('G-20001234-5'));
        $this->assertSame('12345678', Cliente::normalizarCedula('012345678'));
        $this->assertNull(Cliente::normalizarCedula('sin cedula'));
        $this->assertNull(Cliente::normalizarCedula('X-123'));
        $this->assertNull(Cliente::normalizarCedula(''));
    }

    public function test_crear_cliente_con_puntos_o_rif_guarda_la_forma_canonica(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('clientes.store'), ['nombre' => 'Ana Perez', 'cedula' => 'V-12.345.678'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clientes', ['nombre' => 'ANA PEREZ', 'cedula' => '12345678']);

        $this->actingAs($user)->post(route('clientes.store'), ['nombre' => 'Empresa Ejemplo', 'cedula' => 'J-41234567-8'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clientes', ['nombre' => 'EMPRESA EJEMPLO', 'cedula' => 'J412345678']);

        $this->actingAs($user)->post(route('clientes.store'), ['nombre' => 'Texto Raro', 'cedula' => 'abc'])
            ->assertSessionHasErrors('cedula');
    }

    public function test_editar_cliente_acepta_rif_y_cedula_con_puntos(): void
    {
        $user = User::factory()->create();
        $cliente = Cliente::create(['nombre' => 'ALCALDIA DE PRUEBA']);

        $this->actingAs($user)->put(route('clientes.update', $cliente), ['nombre' => 'Alcaldia de Prueba', 'cedula' => 'G-20001234-5'])
            ->assertSessionHasNoErrors();
        $this->assertSame('G200012345', $cliente->fresh()->cedula);
    }

    public function test_comando_en_dry_run_no_escribe_y_con_ejecutar_normaliza_sin_tocar_choques_ni_ilegibles(): void
    {
        $a = Cliente::create(['nombre' => 'A', 'cedula' => '8.390.140']);
        $b = Cliente::create(['nombre' => 'B', 'cedula' => 'J-41234567-8']);
        $c = Cliente::create(['nombre' => 'C', 'cedula' => '19.468.241']);
        $d = Cliente::create(['nombre' => 'D', 'cedula' => '19468241']);
        $e = Cliente::create(['nombre' => 'E', 'cedula' => 'pendiente']);
        $f = Cliente::create(['nombre' => 'F', 'cedula' => '12345678']);
        $borrado = Cliente::create(['nombre' => 'G', 'cedula' => 'V-7.654.321']);
        $borrado->delete();

        $this->artisan('app:normalizar-cedulas-clientes')->assertSuccessful();
        $this->assertSame('8.390.140', $a->fresh()->cedula);

        $this->artisan('app:normalizar-cedulas-clientes', ['--ejecutar' => true])->assertSuccessful();

        $this->assertSame('8390140', $a->fresh()->cedula);
        $this->assertSame('J412345678', $b->fresh()->cedula);
        $this->assertSame('19.468.241', $c->fresh()->cedula, 'choca con D: posible duplicado, no se toca');
        $this->assertSame('19468241', $d->fresh()->cedula);
        $this->assertSame('pendiente', $e->fresh()->cedula, 'ilegible: no se toca');
        $this->assertSame('12345678', $f->fresh()->cedula);
        $this->assertSame('7654321', Cliente::withTrashed()->find($borrado->id)->cedula);

        // idempotente
        $this->artisan('app:normalizar-cedulas-clientes', ['--ejecutar' => true])
            ->expectsOutputToContain('A normalizar: 0')
            ->assertSuccessful();
    }
}
