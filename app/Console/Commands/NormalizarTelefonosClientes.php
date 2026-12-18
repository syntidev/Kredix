<?php

namespace App\Console\Commands;

use App\Models\Cliente;
use Illuminate\Console\Command;

class NormalizarTelefonosClientes extends Command
{
    /**
     * Lleva telefono y contacto_alterno_telefono de todos los clientes (incluidos los eliminados con soft-delete)
     * a la forma canonica de Cliente::normalizarTelefono (E.164): "0414-123.45.67" -> "+584141234567".
     * Mismo patron que app:normalizar-cedulas-clientes.
     *
     * Corre en modo dry-run por defecto: sin --ejecutar solo reporta, no escribe.
     * Nunca toca:
     *  - un telefono que no se puede leer (lo lista para corregirlo a mano);
     *  - un telefono principal que, ya limpio, quedaria igual al de OTRO cliente: es un posible duplicado y
     *    se decide en Configuracion > Calidad de datos (fusionar o corregir), no lo decide un script.
     *    El contacto alterno no cuenta como choque: dos clientes pueden tener el mismo familiar de contacto.
     * Idempotente: correrlo dos veces no cambia nada la segunda vez.
     */
    protected $signature = 'app:normalizar-telefonos-clientes
        {--ejecutar : Sin este flag no se escribe nada en la base de datos}';

    protected $description = 'Deja telefono y telefono de contacto alterno de los clientes en E.164 (+58...)';

    private const CAMPOS = ['telefono', 'contacto_alterno_telefono'];

    public function handle(): int
    {
        $ejecutar = (bool) $this->option('ejecutar');
        $clientes = Cliente::withTrashed()
            ->where(fn ($q) => $q->where('telefono', '!=', '')->orWhere('contacto_alterno_telefono', '!=', ''))
            ->orderBy('id')->get();

        // telefono principal canonico de cada cliente: lo usa la deteccion de choques
        $porCanonico = [];
        foreach ($clientes as $c) {
            $canonico = Cliente::normalizarTelefono($c->telefono);
            if ($canonico !== null) {
                $porCanonico[$canonico][] = $c->id;
            }
        }

        $cambios = [];
        $ilegibles = [];
        $choques = [];
        foreach ($clientes as $c) {
            foreach (self::CAMPOS as $campo) {
                $actual = $c->{$campo};
                if ($actual === null || trim($actual) === '') {
                    continue;
                }
                $nuevo = Cliente::normalizarTelefono($actual);
                if ($nuevo === null) {
                    $ilegibles[] = [$c->id, $c->nombre, $campo, $actual];

                    continue;
                }
                if ($nuevo === $actual) {
                    continue;
                }
                if ($campo === 'telefono') {
                    $otros = array_diff($porCanonico[$nuevo], [$c->id]);
                    if ($otros !== []) {
                        $choques[] = [$c->id, $c->nombre, $actual, $nuevo, implode(', ', $otros)];

                        continue;
                    }
                }
                $cambios[] = [$c->id, $c->nombre, $campo, $actual, $nuevo];
            }
        }

        $this->info('Clientes con algun telefono: '.$clientes->count());
        $this->info('A normalizar: '.count($cambios).' · Posibles duplicados (no se tocan): '.count($choques).' · Ilegibles (no se tocan): '.count($ilegibles));

        if ($cambios !== []) {
            $this->table(['id', 'cliente', 'campo', 'actual', 'queda'], $cambios);
        }
        if ($choques !== []) {
            $this->warn('Posibles duplicados: al limpiar, el telefono queda igual al de otro cliente. Revisar en Configuracion > Calidad de datos.');
            $this->table(['id', 'cliente', 'telefono actual', 'quedaria', 'choca con id'], $choques);
        }
        if ($ilegibles !== []) {
            $this->warn('Ilegibles: no parecen un telefono. Corregir a mano en la ficha.');
            $this->table(['id', 'cliente', 'campo', 'valor actual'], $ilegibles);
        }

        if (! $ejecutar) {
            $this->line('Dry-run: no se escribio nada. Repite con --ejecutar para aplicar.');

            return self::SUCCESS;
        }

        foreach ($cambios as [$id, , $campo, , $nuevo]) {
            Cliente::withTrashed()->whereKey($id)->update([$campo => $nuevo]);
        }
        activity()->withProperties(['cambios' => $cambios, 'choques' => count($choques), 'ilegibles' => count($ilegibles)])
            ->log('app:normalizar-telefonos-clientes: '.count($cambios).' telefonos normalizados');
        $this->info('Listo: '.count($cambios).' telefonos normalizados.');

        return self::SUCCESS;
    }
}
