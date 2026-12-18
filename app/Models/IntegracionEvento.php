<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Lo que llega desde ActivoPOS (contrato del puente v1):
//  - tipo=venta: la venta ya registrada (estado aplicado). Guarda la respuesta para devolver lo mismo si se reenvia.
//  - tipo=devolucion|anulacion: NUNCA mueve dinero solo. Queda pendiente en la bandeja "Pendientes de ActivoPOS" hasta
//    que un admin lo aplica con las herramientas que ya existen (ajuste/devolucion, liberar serial) o lo descarta.
class IntegracionEvento extends Model
{
    protected $table = 'integracion_eventos';

    public const TIPO_VENTA = 'venta';

    public const TIPOS_EVENTO = ['devolucion', 'anulacion'];

    protected $fillable = [
        'origen', 'evento_id', 'referencia_externa', 'tipo', 'payload', 'respuesta', 'estado', 'motivo_cierre',
        'aplicado_por', 'aplicado_en',
    ];

    protected $casts = [
        'payload' => 'array',
        'respuesta' => 'array',
        'aplicado_en' => 'datetime',
    ];

    public function aplicadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aplicado_por');
    }

    // eventos de devolucion/anulacion esperando a un admin
    public function scopePendientes($query)
    {
        return $query->whereIn('tipo', self::TIPOS_EVENTO)->where('estado', 'pendiente');
    }
}
