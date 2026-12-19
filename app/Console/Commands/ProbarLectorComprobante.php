<?php

namespace App\Console\Commands;

use App\Services\Ia\LectorComprobante;
use Illuminate\Console\Command;

/**
 * Prueba la lectura IA de un comprobante real en el VPS, sin pasar por el modal ni guardar nada:
 *
 *   sudo -u www-data php artisan app:probar-lector-comprobante /root/comprobantes/binance.jpg
 *   sudo -u www-data php artisan app:probar-lector-comprobante foto.jpg --modelo=meta/llama-3.2-90b-vision-instruct --crudo
 *
 * Funciona aunque IA_OCR_COMPROBANTES este apagado (para probar antes de prender el interruptor).
 * Nunca imprime la key.
 */
class ProbarLectorComprobante extends Command
{
    protected $signature = 'app:probar-lector-comprobante
        {ruta : Ruta de la imagen del comprobante (jpg, png o webp)}
        {--modelo= : Modelo de vision (por defecto NVIDIA_MODELO_VISION)}
        {--crudo : Muestra tambien la respuesta cruda del modelo}';

    protected $description = 'Lee un comprobante de pago con la IA de vision y muestra lo que autocompletaria (no guarda nada)';

    public function handle(LectorComprobante $lector): int
    {
        $ruta = (string) $this->argument('ruta');
        if (! is_file($ruta)) {
            $this->error("No existe el archivo: {$ruta}");

            return self::FAILURE;
        }
        if (! config('ia.api_key')) {
            $this->error('Falta NVIDIA_API_KEY en el .env.');

            return self::FAILURE;
        }
        if (! config('ia.ocr_comprobantes')) {
            $this->warn('IA_OCR_COMPROBANTES está apagado: el modal NO usará la lectura hasta prenderlo. Esta prueba corre igual.');
        }

        try {
            $r = $lector->leer($ruta, $this->option('modelo') ?: null);
        } catch (\Throwable $e) {
            $this->error('Falló la lectura: '.str_replace((string) config('ia.api_key'), '***', $e->getMessage()));

            return self::FAILURE;
        }

        $l = $r['lectura'];
        $this->table(['Campo', 'Leído'], [
            ['plataforma', $l['plataforma']],
            ['metodo', $l['metodo']],
            ['monto', $l['monto'] === null ? '' : $l['monto'].' '.$l['moneda']],
            ['monto USD (autocompleta)', $l['monto_usd'] ?? '— (no se llena: Bs o ilegible)'],
            ['monto Bs (solo se muestra)', $l['monto_bs'] ?? ''],
            ['referencia', $l['referencia']],
            ['fecha', $l['fecha']],
            ['confianza', $l['confianza']],
            ['revisar', implode(', ', $l['revisar'])],
        ]);
        $this->line("Modelo: {$r['modelo']} · {$r['latencia_ms']} ms");
        if ($this->option('crudo')) {
            $this->line('Respuesta cruda: '.$r['crudo']);
        }

        return self::SUCCESS;
    }
}
