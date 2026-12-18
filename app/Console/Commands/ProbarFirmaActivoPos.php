<?php

namespace App\Console\Commands;

use App\Http\Middleware\FirmaActivoPos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Prueba de punta a punta de la firma del puente ActivoPOS con el secreto del .env (ACTIVOPOS_HMAC_SECRET):
 * firma un GET /api/activopos/v1/reglas-credito (solo lectura, no escribe nada) y lo envia a la URL indicada.
 * 200 = firma, secreto y negocio bien configurados. Con --curl solo imprime el comando curl equivalente.
 *
 *   sudo -u www-data php artisan app:probar-firma-activopos --url=https://kredix.synti.cloud --business=33
 */
class ProbarFirmaActivoPos extends Command
{
    protected $signature = 'app:probar-firma-activopos
        {--url= : Base de Kredix (por defecto APP_URL)}
        {--business= : business_id de ActivoPOS (por defecto el primero de ACTIVOPOS_BUSINESS_IDS)}
        {--ruta=/api/activopos/v1/reglas-credito : Ruta GET a firmar, con su query}
        {--curl : Solo imprime el comando curl, sin enviar}';

    protected $description = 'Firma una solicitud de solo lectura al puente ActivoPOS y muestra la respuesta (verifica secreto y negocio)';

    public function handle(): int
    {
        $secreto = (string) config('services.activopos.hmac_secret');
        $negocio = (string) ($this->option('business') ?: (FirmaActivoPos::negociosPermitidos()[0] ?? ''));
        if ($secreto === '' || $negocio === '') {
            $this->error('Falta ACTIVOPOS_HMAC_SECRET o ACTIVOPOS_BUSINESS_IDS en el .env (la API responde 503 no_configurado).');

            return self::FAILURE;
        }

        $base = rtrim((string) ($this->option('url') ?: config('app.url')), '/');
        $ruta = (string) $this->option('ruta');
        $timestamp = (string) time();
        $firma = FirmaActivoPos::firmar($secreto, $timestamp, 'GET', $ruta, '');

        if ($this->option('curl')) {
            $this->line("curl -s -H 'X-AP-Business: {$negocio}' -H 'X-AP-Timestamp: {$timestamp}' -H 'X-AP-Signature: {$firma}' '{$base}{$ruta}'");
            $this->comment('La firma vence en 300 s.');

            return self::SUCCESS;
        }

        $respuesta = Http::withHeaders([
            'X-AP-Business' => $negocio,
            'X-AP-Timestamp' => $timestamp,
            'X-AP-Signature' => $firma,
            'Accept' => 'application/json',
        ])->timeout(10)->get($base.$ruta);

        $this->line('HTTP '.$respuesta->status());
        $this->line($respuesta->body());

        return $respuesta->successful() ? self::SUCCESS : self::FAILURE;
    }
}
