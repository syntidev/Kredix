<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\MovimientoCuenta;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/**
 * Expediente de documentos de un cliente: alta de archivos (imagen comprimida o PDF tal cual) y la lista que
 * muestra la ficha. Los comprobantes de abonos existentes (coleccion 'comprobantes' de MovimientoCuenta) se
 * listan tambien, sin moverlos ni duplicarlos.
 */
class Expediente
{
    // validacion de cada archivo del expediente (imagen o PDF, max. 10 MB)
    public const REGLA_ARCHIVO = ['file', 'max:10240', 'mimes:jpg,jpeg,png,webp,gif,pdf'];

    public function __construct(private ImagenUploadService $imagenes) {}

    public function adjuntar(int $clienteId, ?int $movimientoId, UploadedFile $archivo, string $tipo, ?string $nota, User $usuario): Documento
    {
        $documento = Documento::create([
            'cliente_id' => $clienteId,
            'movimiento_cuenta_id' => $movimientoId,
            'tipo' => $tipo,
            'nota' => $nota !== null && trim($nota) !== '' ? mb_substr(trim($nota), 0, 200) : null,
            'subido_por' => $usuario->id,
        ]);

        $esPdf = ArchivoPdf::esPdf($archivo->getRealPath(), $archivo->getMimeType());
        $ruta = $esPdf ? $archivo->getRealPath() : $this->imagenes->comprimir($archivo);
        $media = $documento->addMedia($ruta)->usingFileName($archivo->getClientOriginalName());
        // el PDF es el archivo subido: se copia (MediaLibrary mueve por defecto y el temporal es de PHP)
        ($esPdf ? $media->preservingOriginal() : $media)->toMediaCollection('archivo');

        activity()->causedBy($usuario)->performedOn($documento)
            ->withProperties(['cliente_id' => $clienteId, 'movimiento_cuenta_id' => $movimientoId, 'tipo' => $tipo, 'archivo' => $archivo->getClientOriginalName()])
            ->log('documento_subido');

        return $documento;
    }

    public function eliminar(Documento $documento, User $usuario): void
    {
        $documento->update(['eliminado_por' => $usuario->id]);
        $documento->delete();

        activity()->causedBy($usuario)->performedOn($documento)
            ->withProperties(['cliente_id' => $documento->cliente_id, 'tipo' => $documento->tipo])
            ->log('documento_eliminado');
    }

    /**
     * Lista para la ficha del cliente: documentos vigentes del expediente + comprobantes de abonos (solo lectura
     * aqui). Mas reciente primero. 'grupo' une los archivos del mismo registro (carrusel del lightbox).
     *
     * @param  Collection<int, MovimientoCuenta>  $movimientos  los del cliente, ya cargados por la ficha
     */
    public function listar(int $clienteId, Collection $movimientos, ?User $usuario): array
    {
        $descripcion = $movimientos->mapWithKeys(fn (MovimientoCuenta $m) => [$m->id => $m->descripcion]);

        $documentos = Documento::where('cliente_id', $clienteId)->with(['media', 'subidoPor:id,name'])->latest('id')->get()
            ->map(function (Documento $d) use ($usuario, $descripcion) {
                $media = $d->getFirstMedia('archivo');

                return $media ? [
                    'clave' => 'd'.$d->id,
                    'id' => $d->id,
                    'origen' => 'expediente',
                    'tipo' => $d->tipo,
                    'tipo_etiqueta' => Documento::TIPOS[$d->tipo] ?? $d->tipo,
                    'nota' => $d->nota,
                    'fecha' => $d->created_at?->format('d/m/Y'),
                    'orden' => $d->created_at?->timestamp ?? 0,
                    'subido_por' => $d->subidoPor?->name,
                    ...self::archivo($media),
                    'movimiento_id' => $d->movimiento_cuenta_id,
                    'movimiento' => $d->movimiento_cuenta_id ? ($descripcion[$d->movimiento_cuenta_id] ?? 'movimiento eliminado') : null,
                    'grupo' => $d->movimiento_cuenta_id ? 'm'.$d->movimiento_cuenta_id : 'cliente',
                    'eliminable' => (bool) $usuario?->es_admin,
                ] : null;
            })->filter();

        $comprobantes = $movimientos->filter(fn (MovimientoCuenta $m) => $m->getFirstMedia('comprobantes') !== null)
            ->map(function (MovimientoCuenta $m) {
                $media = $m->getFirstMedia('comprobantes');

                return [
                    'clave' => 'c'.$m->id,
                    'id' => null,
                    'origen' => 'abono',
                    'tipo' => 'comprobante_pago',
                    'tipo_etiqueta' => Documento::TIPOS['comprobante_pago'],
                    'nota' => trim(($m->metodo_pago ? str_replace('_', ' ', $m->metodo_pago) : '').($m->referencia ? ' · ref. '.$m->referencia : '')) ?: null,
                    'fecha' => $m->fecha?->format('d/m/Y'),
                    'orden' => $media->created_at?->timestamp ?? 0,
                    'subido_por' => $m->registradoPor?->name,
                    ...self::archivo($media),
                    'movimiento_id' => $m->id,
                    'movimiento' => $m->descripcion,
                    'grupo' => 'm'.$m->id,
                    'eliminable' => false,
                ];
            });

        return $documentos->concat($comprobantes)->sortByDesc('orden')->values()->all();
    }

    private static function archivo(\Spatie\MediaLibrary\MediaCollections\Models\Media $media): array
    {
        $esPdf = $media->mime_type === 'application/pdf';

        return [
            'nombre' => $media->file_name,
            'es_pdf' => $esPdf,
            'url' => $media->getUrl(),
            'thumb_url' => ! $esPdf && $media->hasGeneratedConversion('thumb') ? $media->getUrl('thumb') : ($esPdf ? null : $media->getUrl()),
        ];
    }
}
