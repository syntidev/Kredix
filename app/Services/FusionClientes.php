<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\Prospecto200k;
use App\Models\ProspectoDescarte;
use App\Models\SerialProducto;
use App\Models\TicketTaller;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fusion de dos fichas del mismo cliente real: la que SE QUEDA recibe todo lo de la que SE VA.
 * Generaliza app:fusionar-rosy-de-dominicis (que queda como registro historico de la primera fusion manual).
 *
 * Que se mueve (todo lo que en el esquema apunta a clientes.id, revisado en las migraciones):
 *  - movimientos_cuenta (cargos, abonos, ajustes, gestiones; tambien los anulados con soft-delete). Con ellos viajan
 *    solos sus planes de financiamiento y cuotas (cuelgan del cargo, no del cliente), plan_cuotas y la media
 *    (comprobantes y fotos de producto, que cuelgan del movimiento);
 *  - seriales_producto (incluidos los liberados), tickets_taller (incluidos los eliminados);
 *  - prospectos_200k.cliente_id (vinculo con el prospecto promovido) y prospecto_descartes.
 * Las etiquetas impresas no guardan cliente (solo modo y plantilla en ActivityLog): no hay nada que mover.
 * El ActivityLog historico de la ficha que se va no se reescribe (es auditoria): queda apuntando a su id y la
 * nota "fusionada en #id" deja el rastro.
 *
 * Nunca borra nada fisicamente: la ficha que se va queda con soft-delete. Todo en una transaccion; si el saldo
 * final no es exactamente la suma de los dos saldos de antes, se revierte.
 */
class FusionClientes
{
    // campos de la ficha que se completan en la que se queda si estan vacios (o si el usuario elige el de la otra)
    public const CAMPOS = [
        'nombre', 'cedula', 'telefono', 'email', 'direccion', 'contacto_alterno_nombre', 'contacto_alterno_telefono',
        'usuario_responsable_id', 'mensaje_pdf',
    ];

    /**
     * Lo que se movera y como quedaria la ficha, sin escribir nada (pantalla de confirmacion).
     *
     * @param  list<string>  $usarDeLaOtra  campos en los que el usuario elige el valor de la ficha que se va
     * @return array<string, mixed>
     */
    public static function vistaPrevia(Cliente $queda, Cliente $va, array $usarDeLaOtra = []): array
    {
        $saldos = MovimientoCuenta::saldosPendientes([$queda->id, $va->id]);

        return [
            'saldo_queda' => round($saldos[$queda->id], 2),
            'saldo_va' => round($saldos[$va->id], 2),
            'saldo_final' => round($saldos[$queda->id] + $saldos[$va->id], 2),
            'a_mover' => self::conteos($va->id),
            'campos' => self::camposResultantes($queda, $va, $usarDeLaOtra),
        ];
    }

    /**
     * @param  list<string>  $usarDeLaOtra
     * @return array<string, mixed> resumen de lo hecho (tambien queda en ActivityLog)
     */
    public static function fusionar(Cliente $queda, Cliente $va, User $quien, array $usarDeLaOtra = []): array
    {
        if ($queda->is($va)) {
            throw new RuntimeException('Una ficha no se puede fusionar consigo misma.');
        }

        return DB::transaction(function () use ($queda, $va, $quien, $usarDeLaOtra) {
            $queda = Cliente::lockForUpdate()->findOrFail($queda->id);
            $va = Cliente::lockForUpdate()->findOrFail($va->id);

            $antes = MovimientoCuenta::saldosPendientes([$queda->id, $va->id]);
            $saldoEsperado = round($antes[$queda->id] + $antes[$va->id], 2);
            $conteos = self::conteos($va->id);
            $idsMovimientos = MovimientoCuenta::withTrashed()->where('cliente_id', $va->id)->pluck('id')->all();

            MovimientoCuenta::withTrashed()->where('cliente_id', $va->id)->update(['cliente_id' => $queda->id]);
            SerialProducto::withTrashed()->where('cliente_id', $va->id)->update(['cliente_id' => $queda->id]);
            TicketTaller::withTrashed()->where('cliente_id', $va->id)->update(['cliente_id' => $queda->id]);
            Prospecto200k::where('cliente_id', $va->id)->update(['cliente_id' => $queda->id]);
            // un descarte (cliente, prospecto) es unico: si la que se queda ya descarto ese prospecto, el de la otra sobra
            $yaDescartados = ProspectoDescarte::where('cliente_id', $queda->id)->pluck('prospecto_id');
            ProspectoDescarte::where('cliente_id', $va->id)->whereIn('prospecto_id', $yaDescartados)->delete();
            ProspectoDescarte::where('cliente_id', $va->id)->update(['cliente_id' => $queda->id]);

            // ficha: completar vacios (o tomar el de la otra donde el usuario lo eligio) y unir las notas
            $campos = self::camposResultantes($queda, $va, $usarDeLaOtra);
            $antesFicha = $queda->only(self::CAMPOS);
            $cambiosFicha = array_filter(
                array_map(fn (array $c) => $c['resultado'], $campos),
                fn ($valor, $campo) => $valor !== $queda->{$campo},
                ARRAY_FILTER_USE_BOTH,
            );
            $nota = 'Fusionada con la ficha #'.$va->id.' ('.$va->nombre.') el '.now()->format('d/m/Y').' por '.$quien->name.'.';
            $notasOtra = filled($va->notas) ? "\n[De la ficha #{$va->id}] ".$va->notas : '';
            $queda->update([...$cambiosFicha, 'notas' => trim(($queda->notas ? $queda->notas."\n" : '').$nota.$notasOtra)]);

            // fusionado_en_id: el destino queda guardado (no solo en la nota) para que la API de ActivoPOS lo resuelva
            $va->update([
                'notas' => trim(($va->notas ? $va->notas."\n" : '').'Fusionada en #'.$queda->id.' el '.now()->format('d/m/Y').' por '.$quien->name.'.'),
                'fusionado_en_id' => $queda->id,
            ]);
            $va->delete();

            $saldoFinal = round(MovimientoCuenta::saldoPendiente($queda->id), 2);
            if (abs($saldoFinal - $saldoEsperado) > 0.001) {
                throw new RuntimeException("El saldo final ({$saldoFinal}) no es la suma de los dos ({$saldoEsperado}). No se fusiono nada.");
            }

            $resumen = [
                'queda_id' => $queda->id,
                'va_id' => $va->id,
                'saldo_queda_antes' => round($antes[$queda->id], 2),
                'saldo_va_antes' => round($antes[$va->id], 2),
                'saldo_final' => $saldoFinal,
                'movidos' => $conteos,
                'movimientos_ids' => $idsMovimientos,
                'ficha' => collect($cambiosFicha)->map(fn ($nuevo, $campo) => ['anterior' => $antesFicha[$campo], 'nuevo' => $nuevo])->all(),
            ];

            activity('clientes')->performedOn($queda)->causedBy($quien)->withProperties($resumen)
                ->log("cliente_fusionado: #{$va->id} -> #{$queda->id}");
            activity('clientes')->performedOn($va)->causedBy($quien)->withProperties(['fusionada_en' => $queda->id])
                ->log("cliente_fusionado_en: #{$va->id} -> #{$queda->id}");

            return $resumen;
        });
    }

    /** @return array<string, int> */
    public static function conteos(int $clienteId): array
    {
        $movimientos = MovimientoCuenta::withTrashed()->where('cliente_id', $clienteId)->pluck('id');

        return [
            'movimientos' => $movimientos->count(),
            'planes' => DB::table('planes_financiamiento')->whereIn('movimiento_cuenta_id', $movimientos)->count(),
            'cuotas' => DB::table('cuotas')->whereIn('plan_financiamiento_id',
                DB::table('planes_financiamiento')->whereIn('movimiento_cuenta_id', $movimientos)->select('id'))->count(),
            'media' => DB::table('media')->where('model_type', MovimientoCuenta::class)->whereIn('model_id', $movimientos)->count(),
            'seriales' => SerialProducto::withTrashed()->where('cliente_id', $clienteId)->count(),
            'tickets_taller' => TicketTaller::withTrashed()->where('cliente_id', $clienteId)->count(),
            'prospectos' => Prospecto200k::where('cliente_id', $clienteId)->count(),
        ];
    }

    /**
     * @param  list<string>  $usarDeLaOtra
     * @return array<string, array{queda: mixed, va: mixed, resultado: mixed, origen: string}>
     */
    public static function camposResultantes(Cliente $queda, Cliente $va, array $usarDeLaOtra = []): array
    {
        $campos = [];
        foreach (self::CAMPOS as $campo) {
            $a = $queda->{$campo};
            $b = $va->{$campo};
            $tomarOtra = filled($b) && (blank($a) || in_array($campo, $usarDeLaOtra, true));
            $campos[$campo] = ['queda' => $a, 'va' => $b, 'resultado' => $tomarOtra ? $b : $a, 'origen' => $tomarOtra ? 'va' : 'queda'];
        }

        return $campos;
    }
}
