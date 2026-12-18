<?php

namespace App\Console\Commands;

use App\Services\CalidadDatosClientes;
use Illuminate\Console\Command;

class ReporteDuplicados extends Command
{
    /**
     * Mismo reporte que Configuracion > Calidad de datos, en tablas, para correrlo en el VPS.
     * SOLO LECTURA: nunca escribe ni fusiona. La fusion se hace desde la pagina, eligiendo cada par.
     */
    protected $signature = 'app:reporte-duplicados';

    protected $description = 'Reporte de calidad de datos de clientes: fichas completas, ilegibles y posibles duplicados (solo lectura)';

    public function handle(): int
    {
        $reporte = new CalidadDatosClientes;

        $r = $reporte->resumen();
        $this->info("Clientes: {$r['total']} · con cedula: {$r['con_cedula']} · con telefono: {$r['con_telefono']} · completas: {$r['completas']} ({$r['pct_completas']} %)");

        $grupos = $reporte->gruposDuplicados();
        $this->newLine();
        $this->info('Posibles duplicados: '.count($grupos).' grupos');
        foreach ($grupos as $i => $g) {
            $this->line(($i + 1).'. '.implode(' · ', $g['motivos']));
            $this->table(
                ['id', 'nombre', 'cedula', 'telefono', 'saldo', 'movs', 'ultimo mov', 'prospecto'],
                array_map(fn (array $f) => [
                    $f['id'], $f['nombre'], $f['cedula'] ?? '-', $f['telefono'] ?? '-', number_format($f['saldo'], 2),
                    $f['movimientos'], $f['ultimo_movimiento'] ?? '-', $f['de_prospecto'] ? 'si' : '-',
                ], $g['fichas'])
            );
        }

        $ilegibles = $reporte->ilegibles();
        $this->newLine();
        $this->info('Ilegibles: '.count($ilegibles));
        if ($ilegibles !== []) {
            $this->table(['id', 'nombre', 'campo', 'valor', 'motivo'], $ilegibles);
        }

        $prospectos = $reporte->prospectosQueYaSonCliente();
        $this->newLine();
        $this->info('Prospectos 200K pendientes que ya son cliente: '.count($prospectos));
        if ($prospectos !== []) {
            $this->table(['prospecto', 'nombre', 'lote', 'ci', 'telefono', 'cliente', 'nombre cliente', 'motivo'], $prospectos);
        }

        $this->newLine();
        $this->line('Solo lectura: no se escribio nada. Fusionar desde Configuracion > Calidad de datos.');

        return self::SUCCESS;
    }
}
