<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

// Un archivo del expediente (imagen o PDF) de un cliente, opcionalmente ligado a una compra/movimiento.
// Soft-delete = se quita el vinculo; el archivo de MediaLibrary NO se borra (InteractsWithMedia solo borra
// media en forceDelete).
class Documento extends Model implements HasMedia
{
    use InteractsWithMedia;
    use SoftDeletes;

    // clave guardada => texto visible (orden = orden del selector)
    public const TIPOS = [
        'comprobante_pago' => 'Comprobante de pago',
        'cedula_rif' => 'Cédula / RIF',
        'contrato_pagare' => 'Contrato o pagaré',
        'factura_proveedor' => 'Factura del proveedor',
        'garantia' => 'Garantía',
        'foto_producto' => 'Foto del producto',
        'lista_seriales' => 'Lista de seriales',
        'otro' => 'Otro',
    ];

    protected $fillable = ['cliente_id', 'movimiento_cuenta_id', 'tipo', 'nota', 'subido_por', 'eliminado_por'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(MovimientoCuenta::class, 'movimiento_cuenta_id');
    }

    public function subidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('archivo')->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        // nonQueued: no hay worker de colas (mismo criterio que MovimientoCuenta). Un PDF no genera miniatura
        // (falta spatie/pdf-to-image): la UI muestra el icono PDF
        $this->addMediaConversion('thumb')->width(200)->height(200)->optimize()->nonQueued()->performOnCollections('archivo');
    }
}
