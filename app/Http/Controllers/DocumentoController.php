<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Documento;
use App\Models\MovimientoCuenta;
use App\Services\Expediente;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// Expediente de documentos de la ficha del cliente. Subir y ver: cualquier usuario con sesion (el mismo que ve la
// ficha). Quitar: solo admin, y es soft-delete + ActivityLog (el archivo no se borra del disco).
class DocumentoController extends Controller
{
    public function __construct(private Expediente $expediente) {}

    public function store(Request $request, Cliente $cliente)
    {
        abort_if((bool) $request->user()->es_integracion, 403);

        $validated = $request->validate([
            'archivos' => ['required', 'array', 'min:1', 'max:10'],
            'archivos.*' => Expediente::REGLA_ARCHIVO,
            'tipo' => ['required', Rule::in(array_keys(Documento::TIPOS))],
            'nota' => ['nullable', 'string', 'max:200'],
            'movimiento_cuenta_id' => ['nullable', 'integer'],
        ], [
            'archivos.required' => 'Elige al menos un archivo.',
            'archivos.*.max' => 'Cada archivo puede pesar hasta 10 MB.',
            'archivos.*.mimes' => 'Solo imágenes (JPG, PNG, WEBP) o PDF.',
            'tipo.required' => 'Indica el tipo de documento.',
        ]);

        $movimientoId = $validated['movimiento_cuenta_id'] ?? null;
        if ($movimientoId !== null) {
            // la compra/movimiento debe ser de ESTE cliente
            abort_unless(MovimientoCuenta::where('id', $movimientoId)->where('cliente_id', $cliente->id)->exists(), 422, 'Ese movimiento no es de este cliente');
        }

        foreach ($request->file('archivos') as $archivo) {
            $this->expediente->adjuntar($cliente->id, $movimientoId, $archivo, $validated['tipo'], $validated['nota'] ?? null, $request->user());
        }

        return redirect()->back();
    }

    public function destroy(Request $request, Documento $documento)
    {
        abort_unless((bool) $request->user()->es_admin, 403);

        $this->expediente->eliminar($documento, $request->user());

        return redirect()->back();
    }
}
