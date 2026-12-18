<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Firma del puente ActivoPOS (contrato v1). Cada solicitud trae:
 *   X-AP-Business:  business_id de ActivoPOS (debe estar en ACTIVOPOS_BUSINESS_IDS)
 *   X-AP-Timestamp: epoch en segundos (ventana +-300 s)
 *   X-AP-Signature: hex(HMAC_SHA256(secreto, timestamp + "\n" + METODO + "\n" + ruta_con_query + "\n" + sha256_hex(cuerpo)))
 * ruta_con_query es la ruta tal cual viaja en la peticion, con el prefijo (ej. "/api/activopos/v1/clientes/buscar?q=ana").
 *
 * Falla cerrado: sin secreto o sin negocios configurados responde 503 no_configurado (nunca deja pasar).
 * Comparacion en tiempo constante (hash_equals). Si pasa, la peticion queda a nombre del usuario tecnico
 * "ActivoPOS (integracion)" (atributo activopos_usuario) y del negocio (atributo activopos_business).
 */
class FirmaActivoPos
{
    public static function firmar(string $secreto, string $timestamp, string $metodo, string $rutaConQuery, string $cuerpo): string
    {
        return hash_hmac('sha256', $timestamp."\n".strtoupper($metodo)."\n".$rutaConQuery."\n".hash('sha256', $cuerpo), $secreto);
    }

    /** @return list<string> */
    public static function negociosPermitidos(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) config('services.activopos.business_ids'))), fn ($v) => $v !== ''));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $secreto = (string) config('services.activopos.hmac_secret');
        $negocios = self::negociosPermitidos();
        $usuario = User::integracionActivoPos();

        if ($secreto === '' || $negocios === [] || ! $usuario) {
            return self::error(503, 'no_configurado', 'La conexión con Kredix no está configurada.');
        }

        $negocio = (string) $request->header('X-AP-Business', '');
        $timestamp = (string) $request->header('X-AP-Timestamp', '');
        $firma = strtolower((string) $request->header('X-AP-Signature', ''));

        if ($negocio === '' || $timestamp === '' || $firma === '') {
            return self::error(401, 'firma_invalida', 'Solicitud sin firma.');
        }

        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > (int) config('services.activopos.ventana_segundos', 300)) {
            return self::error(401, 'firma_vencida', 'La firma está vencida: revisa la hora del servidor de ActivoPOS.');
        }

        $esperada = self::firmar($secreto, $timestamp, $request->getMethod(), $request->getRequestUri(), (string) $request->getContent());
        if (! hash_equals($esperada, $firma)) {
            return self::error(401, 'firma_invalida', 'La firma no es válida.');
        }

        if (! in_array($negocio, $negocios, true)) {
            return self::error(403, 'negocio_no_permitido', 'Este negocio no está autorizado en Kredix.');
        }

        $request->attributes->set('activopos_business', $negocio);
        $request->attributes->set('activopos_usuario', $usuario);

        return $next($request);
    }

    private static function error(int $estado, string $codigo, string $mensaje): JsonResponse
    {
        return response()->json(['error' => $codigo, 'mensaje' => $mensaje], $estado);
    }
}
