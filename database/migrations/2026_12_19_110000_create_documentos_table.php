<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Expediente de documentos (aditiva): archivos (imagen o PDF) por cliente y, opcional, por compra/movimiento.
// El archivo vive en MediaLibrary (coleccion 'archivo'); la fila es el vinculo con tipo y nota. Nunca se borra:
// soft-delete + ActivityLog (el archivo queda en disco).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->index();
            $table->foreignId('movimiento_cuenta_id')->nullable()->index();
            $table->string('tipo', 30);
            $table->string('nota', 200)->nullable();
            $table->foreignId('subido_por')->nullable();
            $table->foreignId('eliminado_por')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos');
    }
};
