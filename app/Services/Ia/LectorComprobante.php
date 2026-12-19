<?php

namespace App\Services\Ia;

use Carbon\Carbon;
use JsonException;
use RuntimeException;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;

/**
 * Captura o foto del comprobante de un abono -> {metodo, monto, moneda, referencia, fecha, plataforma, confianza}.
 * Un solo prompt de vision (NVIDIA, via ClienteIa). No guarda nada: el operador revisa y presiona Guardar.
 *
 * Regla de moneda (Carlos, 2026-12-19): lo que importa es monto + referencia. USD/USDT -> monto_usd (1:1).
 * Bolivares -> monto_bs y monto_usd null: NUNCA se convierte, la conversion la decide la persona.
 * Nada se inventa: lo que no se lee con certeza queda vacio y la UI lo marca para revisar.
 */
class LectorComprobante
{
    // misma lista que valida MovimientoCuentaController@store (metodo_pago)
    public const METODOS = ['efectivo', 'zelle', 'binance', 'transferencia', 'pago_movil', 'bancamiga_divisa', 'punto_venta', 'intercambio', 'devolucion'];

    public const MONEDAS = ['USD', 'USDT', 'VES'];

    // comprobantes traen texto chico: 1400 px (ActivoPOS usa 1000 para etiquetas)
    private const LADO_MAXIMO = 1400;

    private const CALIDAD_JPEG = 85;

    private const MAX_REFERENCIA = 40;

    public function __construct(private ClienteIa $ia) {}

    /**
     * @return array{lectura: array, crudo: string, modelo: string, latencia_ms: int}
     *
     * @throws RuntimeException sin conexion, HTTP de error, host no NVIDIA o imagen ilegible (mensaje sin la key)
     */
    public function leer(string $rutaImagen, ?string $modelo = null): array
    {
        if (! self::hostPermitido((string) config('ia.base_url'))) {
            throw new RuntimeException('NVIDIA_BASE_URL no es un host *.nvidia.com por https: la imagen no se envía.');
        }

        $r = $this->ia->chat([[
            'role' => 'user',
            'content' => [
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($this->jpegReducido($rutaImagen))]],
                ['type' => 'text', 'text' => self::prompt()],
            ],
        ]], [
            'model' => $modelo ?: config('ia.modelo_vision'),
            'temperature' => 0,
            'max_tokens' => 300,
            'timeout' => config('ia.timeout_vision', 60),
        ]);

        return ['lectura' => self::interpretar($r['texto']), 'crudo' => $r['texto'], 'modelo' => $r['modelo'], 'latencia_ms' => $r['latencia_ms']];
    }

    /** La imagen (y la key) solo viajan a un host de NVIDIA por https. */
    public static function hostPermitido(string $baseUrl): bool
    {
        $partes = parse_url($baseUrl);

        return ($partes['scheme'] ?? '') === 'https' && str_ends_with(strtolower($partes['host'] ?? ''), '.nvidia.com');
    }

    /** Respuesta cruda del modelo -> lectura normalizada. Tolerante a JSON mal formado; lo dudoso queda vacio. */
    public static function interpretar(string $texto): array
    {
        try {
            $datos = ClienteIa::extraerJson($texto);
        } catch (JsonException) {
            $datos = [];
            foreach (['metodo', 'monto', 'moneda', 'referencia', 'fecha', 'plataforma', 'confianza'] as $clave) {
                $datos[$clave] = self::campoTolerante($texto, $clave);
            }
        }

        $moneda = self::normalizarMoneda(self::texto($datos['moneda'] ?? ''));
        $monto = self::normalizarMonto($datos['monto'] ?? null);
        $referencia = self::normalizarReferencia(self::texto($datos['referencia'] ?? ''));
        $confianza = strtolower(self::texto($datos['confianza'] ?? ''));
        $confianza = in_array($confianza, ['alta', 'media', 'baja'], true) ? $confianza : 'baja';

        $lectura = [
            'metodo' => self::normalizarMetodo(self::texto($datos['metodo'] ?? '')),
            'monto' => $monto,
            'moneda' => $moneda,
            // USDT = USD 1:1. Bs (o moneda ilegible) -> sin monto en USD: lo escribe la persona
            'monto_usd' => in_array($moneda, ['USD', 'USDT'], true) ? $monto : null,
            'monto_bs' => $moneda === 'VES' ? $monto : null,
            'referencia' => $referencia,
            'fecha' => self::normalizarFecha(self::texto($datos['fecha'] ?? '')),
            'plataforma' => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', self::texto($datos['plataforma'] ?? ''))), 0, 60),
            'confianza' => $confianza,
        ];

        $lectura['revisar'] = array_values(array_filter([
            $lectura['monto_usd'] === null ? 'monto' : null,
            mb_strlen($referencia) < 4 ? 'referencia' : null,
            $confianza === 'baja' ? 'confianza' : null,
        ]));

        return $lectura;
    }

    /**
     * "75.180,43" (Venezuela), "6,000.00" / "$185.00" (EE. UU.), "100" -> float. Con ambos separadores el ultimo
     * es el decimal; con uno solo seguido de exactamente 3 digitos es separador de miles ("23.650" -> 23650).
     */
    public static function parsearMonto(string $texto): ?float
    {
        $s = (string) preg_replace('/[^\d.,]/', '', $texto);
        $s = trim($s, '.,');
        if ($s === '' || ! preg_match('/\d/', $s)) {
            return null;
        }

        $punto = strrpos($s, '.');
        $coma = strrpos($s, ',');
        if ($punto !== false && $coma !== false) {
            $decimal = $punto > $coma ? '.' : ',';
        } elseif ($punto !== false || $coma !== false) {
            $sep = $punto !== false ? '.' : ',';
            $decimales = strlen($s) - strrpos($s, $sep) - 1;
            $decimal = (substr_count($s, $sep) === 1 && $decimales !== 3) ? $sep : null;
        } else {
            $decimal = null;
        }

        $miles = $decimal === '.' ? ',' : ($decimal === ',' ? '.' : null);
        if ($miles !== null) {
            $s = str_replace($miles, '', $s);
        }
        $s = $decimal === null ? str_replace(['.', ','], '', $s) : str_replace($decimal, '.', $s);

        $valor = round((float) $s, 2);

        return $valor > 0 ? $valor : null;
    }

    /** Solo letras y digitos, sin espacios: "WFCT 2326-W97P" -> "WFCT2326W97P". Telefonos, cedulas y correos -> "". */
    public static function normalizarReferencia(string $ref): string
    {
        if (str_contains($ref, '@')) {
            return '';
        }
        $limpia = (string) preg_replace('/[^A-Za-z0-9]/', '', $ref);

        // celular venezolano (0414..., 58414...) o cedula/RIF (V12345678): nunca son referencia
        if (preg_match('/^(58)?0?4(12|14|16|22|24|26)\d{7}$/', $limpia) || preg_match('/^[VEJGP]\d{6,9}$/i', $limpia)) {
            return '';
        }

        return mb_substr($limpia, 0, self::MAX_REFERENCIA);
    }

    /** Clave de comparacion para duplicados: sin espacios, guiones ni mayusculas. */
    public static function claveReferencia(?string $ref): string
    {
        return strtolower((string) preg_replace('/[\s\-]+/', '', (string) $ref));
    }

    private static function normalizarMetodo(string $metodo): string
    {
        $m = strtolower(trim(strtr($metodo, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'Ó' => 'o'])));
        $m = (string) preg_replace('/[\s\-]+/', '_', $m);
        $m = match ($m) {
            'pagomovil', 'tpago', 'pago_movil_tpago' => 'pago_movil',
            'binance_pay' => 'binance',
            default => $m,
        };

        return in_array($m, self::METODOS, true) ? $m : '';
    }

    private static function normalizarMoneda(string $moneda): string
    {
        $m = strtoupper(trim($moneda));

        return match (true) {
            str_contains($m, 'USDT') => 'USDT',
            $m === 'USD' || $m === '$' || $m === 'US$' || str_starts_with($m, 'DOLAR') || str_starts_with($m, 'DÓLAR') => 'USD',
            in_array($m, ['VES', 'VEF', 'BS', 'BS.', 'BSS', 'BS.S', 'BS.D'], true) || str_starts_with($m, 'BOLIV') || str_starts_with($m, 'BOLÍV') => 'VES',
            default => '',
        };
    }

    private static function normalizarMonto(mixed $monto): ?float
    {
        if (is_int($monto) || is_float($monto)) {
            return $monto > 0 ? round((float) $monto, 2) : null;
        }

        return is_string($monto) ? self::parsearMonto($monto) : null;
    }

    /** AAAA-MM-DD, DD/MM/AAAA o DD/MM/AA. Fuera de 2020..manana o invalida -> "". */
    private static function normalizarFecha(string $fecha): string
    {
        $f = trim($fecha);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $f, $m)) {
            [$a, $mes, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})$/', $f, $m)) {
            [$d, $mes, $a] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $a = $a < 100 ? 2000 + $a : $a;
        } else {
            return '';
        }

        if (! checkdate($mes, $d, $a)) {
            return '';
        }
        $c = Carbon::create($a, $mes, $d);

        return ($c->year >= 2020 && $c->lte(now()->addDay())) ? $c->toDateString() : '';
    }

    private static function texto(mixed $valor): string
    {
        return is_scalar($valor) ? trim((string) $valor) : '';
    }

    /** Valor de una clave en un "JSON" roto (claves o valores sin comillas), igual que ActivoPOS. */
    private static function campoTolerante(string $texto, string $clave): string
    {
        preg_match('/["\']?'.$clave.'["\']?\s*:\s*(?:"([^"]*)"|\'([^\']*)\'|([^,}\n]*))/i', $texto, $m);

        return trim($m[1] ?? '') ?: trim($m[2] ?? '') ?: trim($m[3] ?? '');
    }

    private function jpegReducido(string $ruta): string
    {
        if (! is_file($ruta)) {
            throw new RuntimeException('No se encontró la imagen del comprobante.');
        }
        $base = (string) tempnam(sys_get_temp_dir(), 'comprobante_');
        $tmp = $base.'.jpg';

        try {
            Image::load($ruta)->fit(Fit::Max, self::LADO_MAXIMO, self::LADO_MAXIMO)->quality(self::CALIDAD_JPEG)->save($tmp);

            return (string) file_get_contents($tmp);
        } catch (\Throwable $e) {
            throw new RuntimeException('No se pudo procesar la imagen del comprobante.');
        } finally {
            @unlink($tmp);
            @unlink($base);
        }
    }

    public static function prompt(): string
    {
        return <<<'PROMPT'
        Lees comprobantes de pago (capturas o fotos) que clientes en Venezuela envían por WhatsApp.
        Responde SOLO un objeto JSON, sin texto ni markdown, con esta forma:
        {"plataforma":"","metodo":"","monto":"","moneda":"","referencia":"","fecha":"","confianza":""}

        - plataforma: banco o app tal como aparece (ej. Binance, Zelle Wells Fargo, Bank of America, Mercantil Tpago, Bancamiga, Banesco).
        - metodo: uno de binance, zelle, pago_movil, transferencia, bancamiga_divisa. Binance -> binance. Zelle -> zelle. Pago móvil o Tpago -> pago_movil. Transferencia en bolívares -> transferencia. Transferencia en dólares de banco venezolano -> transferencia, salvo Bancamiga en divisa -> bancamiga_divisa. Si dudas, "".
        - monto: el monto pagado copiado tal como se ve, con sus separadores y sin símbolo (ej. "75.180,43", "6,000.00", "185.00", "100").
        - moneda: USD, USDT o VES (Bs, Bs. o bolívares = VES).
        - referencia: cópiala exacta del campo rotulado "Nro. de referencia", "Número de referencia", "Confirmación", "Nro. de confirmación", "Comprobante Nro" o "Id. de la orden". Nunca uses teléfono, cédula, número de cuenta, correo ni "ID de transacción". Si solo se leen algunos caracteres, pon los últimos legibles (al menos 4). Si el comprobante no trae referencia, "".
        - fecha: fecha del pago en formato AAAA-MM-DD. Si no aparece, "".
        - confianza: alta, media o baja según qué tan legible es la imagen.

        Ejemplos: Binance Pay "100 USDT" e "Id. de la orden 4700000000000000001" -> monto "100", moneda USDT, referencia el Id. de la orden.
        Banesco con "Comprobante Nro: FT00000AAAAAA" y un "ID de transacción" largo -> referencia "FT00000AAAAAA".
        Pago móvil "Monto (Bs.): 75.180,43" -> monto "75.180,43", moneda VES.

        No inventes ningún dato. Si no estás seguro de un dato, déjalo vacío.
        PROMPT;
    }
}
