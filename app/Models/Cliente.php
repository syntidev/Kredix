<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Cliente extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'nombre',
        'telefono',
        'email',
        'cedula',
        'direccion',
        'mensaje_pdf',
        'notas',
        'contacto_alterno_nombre',
        'contacto_alterno_telefono',
        'usuario_responsable_id',
        // TEMPORAL -- ver ClienteController::cuentasEnRevision()
        'estado_revision',
        'revisado_por',
        'revisado_en',
    ];

    protected $casts = [
        'revisado_en' => 'datetime',
    ];

    // seriales vigentes de lo que se le ha vendido (garantia); los liberados quedan fuera por el soft-delete
    public function seriales(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SerialProducto::class);
    }

    public function usuarioResponsable()
    {
        return $this->belongsTo(User::class, 'usuario_responsable_id');
    }

    // TEMPORAL -- ver ClienteController::cuentasEnRevision()
    public function revisadoPor()
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }

    // Forma canonica de la cedula/RIF: persona natural = solo digitos sin cero inicial (el prefijo V-/E- se
    // descarta, como siempre en Kredix); juridico/gobierno/pasaporte/comunal (J, G, P, C) = letra + digitos,
    // ej "J-41234567-8" -> "J412345678". Quita puntos, guiones, comas, barras y espacios (la data migrada los
    // trae: "8.390.140"). Devuelve null si el texto no se puede leer como cedula/RIF -- quien llama decide
    // (el formulario deja que la validacion muestre su mensaje; el comando lo reporta sin tocarlo).
    public static function normalizarCedula(?string $valor): ?string
    {
        $limpio = mb_strtoupper(preg_replace('/[\s.\-,\/]+/u', '', (string) $valor), 'UTF-8');
        if ($limpio === '') {
            return null;
        }
        if (preg_match('/^[JGPC](\d{5,10})$/', $limpio, $m)) {
            return $limpio[0].$m[1];
        }
        if (preg_match('/^[VE]?(\d{1,10})$/', $limpio, $m)) {
            $digitos = ltrim($m[1], '0');

            return $digitos !== '' ? $digitos : null;
        }

        return null;
    }
}
