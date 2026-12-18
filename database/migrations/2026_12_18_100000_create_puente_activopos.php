<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Puente Kredix <-> ActivoPOS (contrato v1, 2026-12-18). Aditiva: las filas existentes quedan origen='kredix'.
//  - movimientos_cuenta.origen (kredix|activopos): lo cobrado en la caja de ActivoPOS (origen=activopos) queda fuera de
//    cobrado hoy / cierre del dia / Conciliacion / KPI de cobranza, pero SI suma al saldo y al dinero en calle.
//  - movimientos_cuenta.referencia_externa: "ap:33:sale:12345". Solo la lleva la PRIMERA linea de cargo de la compra
//    (el ancla de la idempotencia: unico con origen); el resto de la compra se une por compra_id como siempre.
//  - ticket_externo ("T-000123") en todas las filas de la compra (insignia) y linea_externa (linea_ap) en cada cargo
//    (para enlazar las lineas de una devolucion/anulacion con su cargo).
//  - integracion_eventos: la venta recibida (para responder lo mismo si se reenvia) y los eventos de devolucion/
//    anulacion, que quedan PENDIENTES hasta que un admin los aplica con las herramientas que ya existen.
//  - users.es_integracion + el usuario tecnico "ActivoPOS (integracion)" (sin login posible: activo=false, oculto).
//  - clientes.fusionado_en_id: el destino de una fusion (FusionClientes), para que la API devuelva al sobreviviente.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimientos_cuenta', function (Blueprint $table) {
            $table->string('origen', 20)->default('kredix')->index();
            $table->string('referencia_externa', 120)->nullable();
            $table->string('ticket_externo', 40)->nullable();
            $table->string('linea_externa', 40)->nullable();
            $table->unique(['origen', 'referencia_externa'], 'movimientos_origen_referencia_unique');
        });

        Schema::create('integracion_eventos', function (Blueprint $table) {
            $table->id();
            $table->string('origen', 20)->default('activopos');
            $table->string('evento_id', 120)->unique();
            $table->string('referencia_externa', 120)->nullable()->index();
            $table->string('tipo', 30); // venta | devolucion | anulacion
            $table->json('payload')->nullable();
            $table->json('respuesta')->nullable();
            $table->string('estado', 20)->default('pendiente')->index(); // pendiente | aplicado | descartado
            $table->string('motivo_cierre', 500)->nullable();
            $table->foreignId('aplicado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('aplicado_en')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('es_integracion')->default(false);
        });

        Schema::table('clientes', function (Blueprint $table) {
            $table->foreignId('fusionado_en_id')->nullable()->constrained('clientes')->nullOnDelete();
        });

        // usuario tecnico: causer del ActivityLog y registrado_por de lo que entra por la API. Idempotente.
        // activo=false + es_integracion: LoginRequest exige activo=true y es_integracion=false, asi que nunca entra.
        if (! DB::table('users')->where('es_integracion', true)->exists()) {
            DB::table('users')->insert([
                'name' => 'ActivoPOS (integración)',
                'email' => 'integracion-activopos@kredix.invalid',
                'password' => Hash::make(Str::random(64)),
                'es_admin' => false,
                'activo' => false,
                'es_oculto' => true,
                'es_integracion' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('users')->where('es_integracion', true)->delete();

        Schema::table('clientes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fusionado_en_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('es_integracion');
        });

        Schema::dropIfExists('integracion_eventos');

        Schema::table('movimientos_cuenta', function (Blueprint $table) {
            $table->dropUnique('movimientos_origen_referencia_unique');
            $table->dropIndex(['origen']);
            $table->dropColumn(['origen', 'referencia_externa', 'ticket_externo', 'linea_externa']);
        });
    }
};
