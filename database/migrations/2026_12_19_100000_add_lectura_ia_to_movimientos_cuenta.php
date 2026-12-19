<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Trazabilidad de la lectura IA del comprobante de un abono (nullable, aditiva): lo que leyo el modelo
// (incluido el monto en Bs, que nunca se convierte) y que campos cambio el operador antes de guardar.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimientos_cuenta', function (Blueprint $table) {
            $table->json('lectura_ia')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_cuenta', function (Blueprint $table) {
            $table->dropColumn('lectura_ia');
        });
    }
};
