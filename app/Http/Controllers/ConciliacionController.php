<?php

namespace App\Http\Controllers;

use App\Models\MovimientoCuenta;
use App\Support\ReferenciaPago;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ConciliacionController extends Controller
{
    // efectivo no requiere conciliacion -- es el unico metodo que no exige
    // referencia (Fase A), y no hay nada que cruzar contra un comprobante
    // bancario/de billetera externo
    private const METODOS_ELECTRONICOS = ['zelle', 'binance', 'transferencia', 'pago_movil', 'bancamiga_divisa', 'punto_venta'];

    public function index(Request $request)
    {
        $desde = $request->query('desde');
        $hasta = $request->query('hasta');
        $metodo = $request->query('metodo');
        $estado = $request->query('estado', 'todos');
        $q = trim((string) $request->query('q', ''));
        // "Referencia ilegible": pagos (abonos) cuya referencia no sirve para conciliar segun ReferenciaPago --
        // para depurar los historicos ("Dani", "Will"). La regla vive en PHP (una sola fuente), por eso se
        // resuelve en ids y se filtra con whereIn
        $referencia = $request->query('referencia') === 'ilegible' ? 'ilegible' : null;

        $query = MovimientoCuenta::query()
            ->whereIn('metodo_pago', self::METODOS_ELECTRONICOS)
            // lo cobrado en la caja de ActivoPOS se concilia alla: nunca aparece aqui (ni como pendiente ni en el total)
            ->cobradoEnKredix()
            ->when($desde, fn ($query) => $query->whereDate('fecha', '>=', $desde))
            ->when($hasta, fn ($query) => $query->whereDate('fecha', '<=', $hasta))
            ->when($metodo && in_array($metodo, self::METODOS_ELECTRONICOS, true), fn ($query) => $query->where('metodo_pago', $metodo))
            // estado_validacion null en un abono es "todavia no fue validado" --
            // mismo significado que 'pendiente' explicito (movimientos historicos
            // importados antes de este campo quedaron en null). ajuste_devolucion
            // nunca requiere validacion, por eso el null ahi no cuenta como pendiente
            ->when($estado === 'pendiente', fn ($query) => $query->where(function ($sub) {
                $sub->where('estado_validacion', 'pendiente')
                    ->orWhere(function ($sub2) {
                        $sub2->where('tipo', 'abono')->whereNull('estado_validacion');
                    });
            }))
            ->when($estado === 'validado', fn ($query) => $query->where('estado_validacion', 'validado'))
            // busqueda unica de clientes (nombre, cedula o telefono en cualquier formato)
            ->when($q !== '', fn ($query) => $query->whereHas('cliente', fn ($sub) => $sub->buscar($q)))
            ->when($referencia, fn ($query) => $query->whereIn('id', $this->idsReferenciaIlegible()));

        // agregado exclusivo admin -- calculado sobre el mismo filtro ya
        // aplicado, antes de paginar, para que sea "total de lo filtrado" y
        // no "total de la pagina actual"; jamas viaja en el payload si el
        // usuario no es admin (invariante CLAUDE.md: agregados de cartera
        // gateados en backend, no solo ocultos en el frontend)
        $esAdmin = (bool) $request->user()?->es_admin;
        $totalFiltrado = $esAdmin ? (clone $query)->sum('monto') : null;

        $movimientos = $query
            ->with(['cliente:id,nombre', 'registradoPor:id,name'])
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (MovimientoCuenta $m) => [
                'id' => $m->id,
                'cliente_id' => $m->cliente_id,
                'cliente_nombre' => $m->cliente?->nombre,
                'tipo' => $m->tipo,
                'fecha' => $m->fecha?->toDateString(),
                'metodo_pago' => $m->metodo_pago,
                'referencia' => $m->referencia,
                'referencia_ilegible' => $m->tipo === 'abono' ? ReferenciaPago::motivoIlegible($m->metodo_pago, $m->referencia) : null,
                'estado_validacion' => $m->tipo === 'abono' ? ($m->estado_validacion ?? 'pendiente') : $m->estado_validacion,
                'monto' => $m->monto,
                'comprobante_url' => $m->getFirstMediaUrl('comprobantes') ?: null,
                'comprobante_thumb_url' => $m->getFirstMediaUrl('comprobantes', 'thumb') ?: null,
                'registrado_por' => $m->registradoPor?->name,
            ]);

        return Inertia::render('Conciliacion/Index', [
            'movimientos' => $movimientos,
            'filtros' => compact('desde', 'hasta', 'metodo', 'estado', 'q', 'referencia'),
            'totalFiltrado' => $totalFiltrado,
        ]);
    }

    /** @return list<int> abonos electronicos cuya referencia no sirve para conciliar */
    private function idsReferenciaIlegible(): array
    {
        return MovimientoCuenta::query()->where('tipo', 'abono')->whereIn('metodo_pago', self::METODOS_ELECTRONICOS)
            ->get(['id', 'metodo_pago', 'referencia'])
            ->filter(fn (MovimientoCuenta $m) => ReferenciaPago::motivoIlegible($m->metodo_pago, $m->referencia) !== null)
            ->pluck('id')->all();
    }
}
