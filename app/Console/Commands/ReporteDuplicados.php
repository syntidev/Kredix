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

        // la cedula decide: "seguro" = misma cedula; "posible" = mismo telefono/correo sin cedula que lo confirme
        $prospectos = collect($reporte->prospectosQueYaSonCliente());
        $seguros = $prospectos->where('nivel', 'seguro');
        $posibles = $prospectos->where('nivel', 'posible');
        $columnas = ['prospecto', 'nombre', 'lote', 'ci', 'telefono', 'cliente', 'nombre cliente', 'nivel', 'motivo'];
        $this->newLine();
        $this->info('Prospectos 200K pendientes que ya son cliente (seguro, misma cedula): '.$seguros->count());
        if ($seguros->isNotEmpty()) {
            $this->table($columnas, $seguros->values()->all());
        }
        $this->info('Prospectos 200K que posiblemente son cliente (revisar, sin cedula que lo confirme): '.$posibles->count());
        if ($posibles->isNotEmpty()) {
            $this->table($columnas, $posibles->values()->all());
        }

        $compartidos = $reporte->contactosCompartidos();
        $this->info('Telefonos/correos compartidos por 3+ fichas (no cuentan como evidencia): '.count($compartidos));
        if ($compartidos !== []) {
            $this->table(['tipo', 'valor', 'fichas'], $compartidos);
        }

        // 256 (Home) vs 247 (Cartera): que fichas contaba distinto cada criterio viejo
        $dif = CalidadDatosClientes::diferenciaClientesConSaldo();
        $this->newLine();
        $this->info("Clientes con saldo (definicion unica, Home = Cartera): {$dif['unico']} · criterio viejo Home: {$dif['home_antes']} · criterio viejo Cartera: {$dif['cartera_antes']}");
        if ($dif['fichas'] !== []) {
            $this->table(['id', 'nombre', 'saldo', 'Home antes', 'Cartera antes', 'ahora', 'motivo'], array_map(fn (array $f) => [
                $f['id'], $f['nombre'] ?? '-', number_format($f['saldo'], 2),
                $f['home_antes'] ? 'si' : '-', $f['cartera_antes'] ? 'si' : '-', $f['unico'] ? 'si' : '-', $f['motivo'],
            ], $dif['fichas']));
        }

        $this->newLine();
        $this->line('Solo lectura: no se escribio nada. Fusionar desde Configuracion > Calidad de datos.');

        return self::SUCCESS;
    }
}
