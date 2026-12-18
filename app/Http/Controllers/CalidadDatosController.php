<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Services\CalidadDatosClientes;
use App\Services\FusionClientes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

// Configuracion > Calidad de datos: reporte de posibles duplicados (solo lectura) y fusion de dos fichas elegidas
// por una persona. Solo admin: el gate va aqui en el backend (403), el dato nunca viaja a otro rol.
class CalidadDatosController extends Controller
{
    private function soloAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->es_admin, 403, 'Solo un administrador puede ver la calidad de datos.');
    }

    public function index(Request $request)
    {
        $this->soloAdmin($request);
        $reporte = new CalidadDatosClientes;

        return Inertia::render('Configuracion/CalidadDatos', [
            'resumen' => $reporte->resumen(),
            'grupos' => $reporte->gruposDuplicados(),
            'ilegibles' => $reporte->ilegibles(),
            'sinCedula' => $reporte->sinCedula(),
            'sinTelefono' => $reporte->sinTelefono(),
            'prospectos' => $reporte->prospectosQueYaSonCliente(),
            'compartidos' => $reporte->contactosCompartidos(),
        ]);
    }

    // pantalla de confirmacion: las dos fichas, campo por campo, lo que se mueve y el saldo antes y despues
    public function confirmar(Request $request)
    {
        $this->soloAdmin($request);
        [$queda, $va, $usar] = $this->par($request);

        return Inertia::render('Configuracion/FusionarClientes', [
            'queda' => CalidadDatosClientes::fichas([$queda->id])[$queda->id],
            'va' => CalidadDatosClientes::fichas([$va->id])[$va->id],
            'vista' => FusionClientes::vistaPrevia($queda, $va, $usar),
            'usar' => $usar,
        ]);
    }

    public function fusionar(Request $request)
    {
        $this->soloAdmin($request);
        [$queda, $va, $usar] = $this->par($request);

        $resumen = FusionClientes::fusionar($queda, $va, $request->user(), $usar);

        // la ficha que se queda muestra en sus notas la fusion (y el ActivityLog guarda el detalle)
        return redirect()->route('clientes.show', $resumen['queda_id']);
    }

    /** @return array{0: Cliente, 1: Cliente, 2: list<string>} */
    private function par(Request $request): array
    {
        $validated = $request->validate([
            'queda' => ['required', 'integer', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'va' => ['required', 'integer', 'different:queda', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'usar' => ['nullable', 'array'],
            'usar.*' => [Rule::in(FusionClientes::CAMPOS)],
        ], [
            'va.different' => 'Una ficha no se puede fusionar consigo misma: elige dos fichas distintas.',
            'queda.exists' => 'La ficha que se queda no existe o ya fue eliminada.',
            'va.exists' => 'La ficha que se va no existe o ya fue eliminada.',
        ]);

        return [Cliente::findOrFail($validated['queda']), Cliente::findOrFail($validated['va']), array_values($validated['usar'] ?? [])];
    }
}
