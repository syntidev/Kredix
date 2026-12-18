<?php

namespace App\Console\Commands;

use App\Models\Cliente;
use Illuminate\Console\Command;

class NormalizarCedulasClientes extends Command
{
    /**
     * Lleva la cedula de todos los clientes (incluidos los eliminados con soft-delete) a la forma canonica
     * de Cliente::normalizarCedula: sin puntos, guiones ni espacios; V-/E- descartado; RIF como J/G/P/C + digitos.
     * La data migrada del papel/Excel trae "8.390.140", "V-12.345.678", "J-41234567-8".
     *
     * Corre en modo dry-run por defecto: sin --ejecutar solo reporta, no escribe.
     * Nunca toca:
     *  - una cedula que no se puede leer (la lista para revisarla a mano);
     *  - una cedula que, ya limpia, quedaria igual a la de OTRO cliente: es un posible duplicado y se
     *    decide en la ficha (fusionar o corregir), no lo decide un script.
     * Idempotente: correrlo dos veces no cambia nada la segunda vez.
     */
    protected $signature = 'app:normalizar-cedulas-clientes
        {--ejecutar : Sin este flag no se escribe nada en la base de datos}';

    protected $description = 'Quita puntos/guiones/prefijos de las cedulas y deja los RIF como J/G/P/C + digitos';

    public function handle(): int
    {
        $ejecutar = (bool) $this->option('ejecutar');
        $clientes = Cliente::withTrashed()->whereNotNull('cedula')->where('cedula', '!=', '')->orderBy('id')->get();

        // forma canonica de cada cliente: la usan los cambios y la deteccion de choques
        $canonica = [];
        foreach ($clientes as $c) {
            $canonica[$c->id] = Cliente::normalizarCedula($c->cedula);
        }
        $porCanonica = [];
        foreach ($canonica as $id => $valor) {
            if ($valor !== null) {
                $porCanonica[$valor][] = $id;
            }
        }

        $cambios = [];
        $ilegibles = [];
        $choques = [];
        foreach ($clientes as $c) {
            $nueva = $canonica[$c->id];
            if ($nueva === null) {
                $ilegibles[] = [$c->id, $c->nombre, $c->cedula];

                continue;
            }
            if ($nueva === $c->cedula) {
                continue;
            }
            $otros = array_diff($porCanonica[$nueva], [$c->id]);
            if ($otros !== []) {
                $choques[] = [$c->id, $c->nombre, $c->cedula, $nueva, implode(', ', $otros)];

                continue;
            }
            $cambios[] = [$c->id, $c->nombre, $c->cedula, $nueva];
        }

        $this->info('Clientes con cedula: '.$clientes->count());
        $this->info('A normalizar: '.count($cambios).' · Posibles duplicados (no se tocan): '.count($choques).' · Ilegibles (no se tocan): '.count($ilegibles));

        if ($cambios !== []) {
            $this->table(['id', 'cliente', 'cedula actual', 'queda'], $cambios);
        }
        if ($choques !== []) {
            $this->warn('Posibles duplicados: al limpiar, la cedula queda igual a la de otro cliente. Revisar y fusionar desde la ficha.');
            $this->table(['id', 'cliente', 'cedula actual', 'quedaria', 'choca con id'], $choques);
        }
        if ($ilegibles !== []) {
            $this->warn('Ilegibles: no parecen cedula ni RIF. Corregir a mano en la ficha.');
            $this->table(['id', 'cliente', 'cedula actual'], $ilegibles);
        }

        if (! $ejecutar) {
            $this->line('Dry-run: no se escribio nada. Repite con --ejecutar para aplicar.');

            return self::SUCCESS;
        }

        foreach ($cambios as [$id, , , $nueva]) {
            Cliente::withTrashed()->whereKey($id)->update(['cedula' => $nueva]);
        }
        activity()->withProperties(['cambios' => $cambios, 'choques' => count($choques), 'ilegibles' => count($ilegibles)])
            ->log('app:normalizar-cedulas-clientes: '.count($cambios).' cedulas normalizadas');
        $this->info('Listo: '.count($cambios).' cedulas normalizadas.');

        return self::SUCCESS;
    }
}
