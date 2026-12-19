<?php

namespace App\Services\Ia;

use App\Services\ArchivoPdf;
use Carbon\Carbon;
use RuntimeException;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;

/**
 * Captura, foto o PDF del comprobante de un abono -> {metodo, monto, moneda, referencia, fecha, plataforma, confianza,
 * remitente, cuenta_origen, destinatario, mensaje, hora, fuente}. No guarda nada: el operador revisa y presiona Guardar.
 *   imagen            -> un prompt de vision (NVIDIA, via ClienteIa)
 *   PDF con texto     -> el texto se lee directo (pdftotext) y lo extrae un parser por etiquetas, sin IA; solo si
 *                        falta monto o referencia y hay modelo de texto, el mismo prompt va al modelo de texto
 *   PDF escaneado     -> primera pagina a JPEG (pdftoppm) y vision
 * Privacidad (adenda v2): nunca numeros completos de cuenta ni cedulas -- cuenta de origen solo ultimos 4 digitos,
 * cedulas y correos se descartan de los textos libres.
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

    private const MAX_TEXTO_LIBRE = 80;

    public function __construct(private ClienteIa $ia, private ArchivoPdf $pdf) {}

    /**
     * @return array{lectura: array, crudo: string, modelo: string, latencia_ms: int}
     *
     * @throws RuntimeException sin conexion, HTTP de error, host no NVIDIA o imagen ilegible (mensaje sin la key)
     */
    public function leer(string $ruta, ?string $modelo = null, ?string $mime = null): array
    {
        if (! ArchivoPdf::esPdf($ruta, $mime)) {
            return $this->vision($ruta, $modelo);
        }

        $texto = $this->pdf->texto($ruta);
        if (ArchivoPdf::textoUtil($texto)) {
            return $this->desdeTexto($texto);
        }

        // PDF escaneado: primera pagina a imagen y vision
        $jpeg = $this->pdf->primeraPaginaJpeg($ruta);
        try {
            $r = $this->vision($jpeg, $modelo);
        } finally {
            @unlink($jpeg);
        }
        $r['lectura']['fuente'] = 'vision_pdf';

        return $r;
    }

    private function vision(string $rutaImagen, ?string $modelo): array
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
            'max_tokens' => 450,
            'timeout' => config('ia.timeout_vision', 60),
        ]);

        $lectura = self::interpretar($r['texto']);
        $lectura['fuente'] = 'vision';

        return ['lectura' => $lectura, 'crudo' => $r['texto'], 'modelo' => $r['modelo'], 'latencia_ms' => $r['latencia_ms']];
    }

    /**
     * PDF con texto: parser por etiquetas (gratis, exacto). Si no saca monto Y referencia y hay modelo de texto
     * configurado, el mismo prompt va al modelo de texto y lo que el parser si leyo tiene prioridad.
     */
    private function desdeTexto(string $texto): array
    {
        $datos = self::extraerDeTexto($texto);
        $lectura = self::normalizar($datos);
        $lectura['fuente'] = 'texto_pdf';
        $completo = $lectura['monto'] !== null && $lectura['referencia'] !== '';

        if ($completo || ! config('ia.modelo_texto') || ! self::hostPermitido((string) config('ia.base_url'))) {
            return ['lectura' => $lectura, 'crudo' => '', 'modelo' => 'texto-pdf', 'latencia_ms' => 0];
        }

        $r = $this->ia->chat([[
            'role' => 'user',
            'content' => self::prompt()."\n\nTexto del comprobante (extraído de un PDF):\n".mb_substr($texto, 0, 4000),
        ]], ['temperature' => 0, 'max_tokens' => 450]);

        $delModelo = ClienteIa::extraerJsonTolerante($r['texto'], self::CLAVES);
        foreach ($datos as $clave => $valor) {
            if ($valor !== '' && $valor !== null) {
                $delModelo[$clave] = $valor;
            }
        }
        $lectura = self::normalizar($delModelo);
        $lectura['fuente'] = 'texto_pdf_ia';

        return ['lectura' => $lectura, 'crudo' => $r['texto'], 'modelo' => $r['modelo'], 'latencia_ms' => $r['latencia_ms']];
    }

    /** La imagen (y la key) solo viajan a un host de NVIDIA por https. */
    public static function hostPermitido(string $baseUrl): bool
    {
        $partes = parse_url($baseUrl);

        return ($partes['scheme'] ?? '') === 'https' && str_ends_with(strtolower($partes['host'] ?? ''), '.nvidia.com');
    }

    public const CLAVES = ['metodo', 'monto', 'moneda', 'referencia', 'fecha', 'plataforma', 'confianza', 'remitente', 'cuenta_origen', 'destinatario', 'mensaje', 'hora'];

    /** Respuesta cruda del modelo -> lectura normalizada. Tolerante a JSON mal formado; lo dudoso queda vacio. */
    public static function interpretar(string $texto): array
    {
        return self::normalizar(ClienteIa::extraerJsonTolerante($texto, self::CLAVES));
    }

    /** Datos crudos (del modelo o del parser de texto) -> lectura normalizada y sin datos sensibles. */
    public static function normalizar(array $datos): array
    {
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
            'remitente' => self::sinDatosSensibles(self::texto($datos['remitente'] ?? '')),
            'cuenta_origen' => self::ultimos4(self::texto($datos['cuenta_origen'] ?? '')),
            'destinatario' => self::sinDatosSensibles(self::texto($datos['destinatario'] ?? '')),
            'mensaje' => self::sinDatosSensibles(self::texto($datos['mensaje'] ?? '')),
            'hora' => self::normalizarHora(self::texto($datos['hora'] ?? '')),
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

    /**
     * Texto libre (remitente, destinatario, mensaje) sin datos sensibles: fuera correos y cedulas/RIF; cualquier
     * numero de 6+ digitos (cuenta, telefono) queda como «…1234». Recortado a 80 caracteres.
     */
    public static function sinDatosSensibles(string $texto): string
    {
        $t = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $texto);
        $t = (string) preg_replace('/\S+@\S+/u', ' ', $t);
        $t = (string) preg_replace('/\b[VEJGP][\s.\-]?\d{1,3}(?:[.\s]?\d{3}){1,2}(?:-\d)?\b/iu', ' ', $t);
        $t = (string) preg_replace_callback('/\d(?:[\s.\-]?\d){5,}/u', function (array $m) {
            $digitos = (string) preg_replace('/\D/', '', $m[0]);

            return '…'.substr($digitos, -4);
        }, $t);
        $t = trim((string) preg_replace('/\s+/u', ' ', $t), " \t-·:,;");

        return mb_substr($t, 0, self::MAX_TEXTO_LIBRE);
    }

    /** «Adv SafeBalance Banking - 0425» -> «0425». Solo los ultimos 4 digitos; menos de 4 -> «». */
    public static function ultimos4(string $texto): string
    {
        $digitos = (string) preg_replace('/\D/', '', $texto);

        return strlen($digitos) >= 4 ? substr($digitos, -4) : '';
    }

    /** «3:05 p. m.», «15:05», «03:05 PM» -> «15:05». Ilegible -> «». */
    private static function normalizarHora(string $hora): string
    {
        if (! preg_match('/(\d{1,2}):(\d{2})(?::\d{2})?\s*([ap])?\.?\s?(m\.?)?/iu', $hora, $m)) {
            return '';
        }
        [$h, $min] = [(int) $m[1], (int) $m[2]];
        $ampm = strtolower($m[3] ?? '');
        if ($ampm === 'p' && $h < 12) {
            $h += 12;
        } elseif ($ampm === 'a' && $h === 12) {
            $h = 0;
        }

        return ($h <= 23 && $min <= 59) ? sprintf('%02d:%02d', $h, $min) : '';
    }

    private const MESES = ['ene' => 1, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'aug' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12];

    // banco o app: el primero que aparezca en el texto, en este orden
    private const PLATAFORMAS = ['Bank of America', 'Wells Fargo', 'Chase', 'Capital One', 'Citibank', 'Truist', 'PNC', 'TD Bank', 'Binance', 'Bancamiga', 'Banesco', 'Mercantil', 'Provincial', 'Banco de Venezuela', 'BNC', 'Bancaribe', 'Venmo', 'PayPal'];

    // etiquetas (regex, sin acentos obligatorios) por campo; el valor es el resto de la linea o la linea siguiente
    private const ETIQUETAS = [
        'referencia' => ['n[uú]mero de confirmaci[oó]n', 'nro\.? de confirmaci[oó]n', 'confirmation (?:number|code|#)', 'confirmaci[oó]n', 'n[uú]mero de referencia', 'nro\.? de referencia', 'referencia', 'comprobante nro\.?', 'id\.? de la orden', 'order id', 'reference(?: number)?'],
        'monto' => ['cantidad', 'monto(?: \(bs\.?\))?', 'importe', 'amount', 'total'],
        'fecha' => ['fecha(?: de (?:env[ií]o|pago|la operaci[oó]n))?', 'date', 'sent on'],
        'destinatario' => ['a', 'para', 'to', 'destinatario', 'beneficiario', 'recipient'],
        'cuenta_origen' => ['desde', 'from', 'cuenta de origen', 'cuenta origen', 'cuenta debitada'],
        'mensaje' => ['mensaje', 'memo', 'concepto', 'nota', 'message'],
        'remitente' => ['remitente', 'enviado por', 'ordenante', 'sender', 'de parte de'],
    ];

    /**
     * Parser por etiquetas del texto de un PDF (sin IA). Devuelve los mismos campos crudos que el prompt de vision;
     * normalizar() hace el resto. Caso Bank of America (adenda v2): «Inscrito como» = Zelle aunque no diga la palabra.
     */
    public static function extraerDeTexto(string $texto): array
    {
        $lineas = array_values(array_filter(
            array_map(fn ($l) => trim((string) preg_replace('/\s+/u', ' ', $l)), preg_split('/\R/u', $texto) ?: []),
            fn ($l) => $l !== '',
        ));

        $valor = function (string $campo) use ($lineas): string {
            foreach (self::ETIQUETAS[$campo] as $etiqueta) {
                foreach ($lineas as $i => $l) {
                    if (preg_match('/^(?:'.$etiqueta.')(?=$|[\s:#])\s*[:#]?\s*(.*)$/iu', $l, $m)) {
                        $v = trim($m[1]);

                        return $v !== '' ? $v : ($lineas[$i + 1] ?? '');
                    }
                }
            }

            return '';
        };

        $bajo = mb_strtolower($texto);
        $monto = $valor('monto');
        $moneda = match (true) {
            str_contains(mb_strtoupper($monto), 'USDT') || str_contains($bajo, 'usdt') => 'USDT',
            (bool) preg_match('/\$|usd/i', $monto) => 'USD',
            (bool) preg_match('/\bbs\.?/i', $monto) => 'VES',
            (bool) preg_match('/\bbs\.?\s?\d|bol[ií]vares/iu', $texto) => 'VES',
            str_contains($texto, '$') || (bool) preg_match('/\busd\b/i', $texto) => 'USD',
            default => '',
        };

        $plataforma = '';
        foreach (self::PLATAFORMAS as $p) {
            if (stripos($texto, $p) !== false) {
                $plataforma = $p;
                break;
            }
        }

        $metodo = match (true) {
            str_contains($bajo, 'zelle') || str_contains($bajo, 'inscrito como') || str_contains($bajo, 'enrolled as') => 'zelle',
            str_contains($bajo, 'binance') => 'binance',
            (bool) preg_match('/pago\s*m[oó]vil|tpago/iu', $texto) => 'pago_movil',
            str_contains($bajo, 'bancamiga') && in_array($moneda, ['USD', 'USDT'], true) => 'bancamiga_divisa',
            str_contains($bajo, 'transferencia') => 'transferencia',
            default => '',
        };

        preg_match('/\b\d{1,2}:\d{2}(?::\d{2})?\s*(?:[ap]\.?\s?m\.?)?/iu', $texto, $hora);
        $referencia = preg_split('/\s+/', $valor('referencia'))[0] ?? '';

        return [
            'plataforma' => $plataforma,
            'metodo' => $metodo,
            'monto' => $monto,
            'moneda' => $moneda,
            'referencia' => $referencia,
            'fecha' => self::fechaDeTexto($valor('fecha')),
            'remitente' => $valor('remitente'),
            'cuenta_origen' => $valor('cuenta_origen'),
            'destinatario' => $valor('destinatario'),
            'mensaje' => $valor('mensaje'),
            'hora' => $hora[0] ?? '',
            // texto exacto del PDF: alta si se leyeron monto y referencia por su etiqueta
            'confianza' => (self::parsearMonto($monto) !== null && mb_strlen(self::normalizarReferencia($referencia)) >= 4) ? 'alta' : 'media',
        ];
    }

    /** «dic 19, 2026», «19 de diciembre de 2026», «Dec 19, 2026» -> «2026-12-19»; lo demas pasa tal cual. */
    private static function fechaDeTexto(string $fecha): string
    {
        $f = mb_strtolower(strtr($fecha, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']));
        if (preg_match('/([a-z]{3})[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})/', $f, $m) && isset(self::MESES[$m[1]])) {
            return sprintf('%04d-%02d-%02d', $m[3], self::MESES[$m[1]], $m[2]);
        }
        if (preg_match('/(\d{1,2})\s+(?:de\s+)?([a-z]{3})[a-z]*\.?,?\s+(?:de\s+)?(\d{4})/', $f, $m) && isset(self::MESES[$m[2]])) {
            return sprintf('%04d-%02d-%02d', $m[3], self::MESES[$m[2]], $m[1]);
        }

        return trim($fecha);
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
        {"plataforma":"","metodo":"","monto":"","moneda":"","referencia":"","fecha":"","hora":"","remitente":"","cuenta_origen":"","destinatario":"","mensaje":"","confianza":""}

        - plataforma: banco o app tal como aparece (ej. Binance, Zelle Wells Fargo, Bank of America, Mercantil Tpago, Bancamiga, Banesco).
        - metodo: uno de binance, zelle, pago_movil, transferencia, bancamiga_divisa. Binance -> binance. Zelle -> zelle. Pago móvil o Tpago -> pago_movil. Transferencia en bolívares -> transferencia. Transferencia en dólares de banco venezolano -> transferencia, salvo Bancamiga en divisa -> bancamiga_divisa. Si dudas, "".
        - monto: el monto pagado copiado tal como se ve, con sus separadores y sin símbolo (ej. "75.180,43", "6,000.00", "185.00", "100").
        - moneda: USD, USDT o VES (Bs, Bs. o bolívares = VES).
        - referencia: cópiala exacta del campo rotulado "Nro. de referencia", "Número de referencia", "Confirmación", "Nro. de confirmación", "Comprobante Nro" o "Id. de la orden". Nunca uses teléfono, cédula, número de cuenta, correo ni "ID de transacción". Si solo se leen algunos caracteres, pon los últimos legibles (al menos 4). Si el comprobante no trae referencia, "".
        - fecha: fecha del pago en formato AAAA-MM-DD. Si no aparece, "".
        - hora: hora del pago (HH:MM) si aparece; si no, "".
        - remitente: nombre de quien paga, si aparece. Sin cédula ni correo.
        - cuenta_origen: SOLO los últimos 4 dígitos de la cuenta desde la que se pagó (ej. "Adv SafeBalance Banking - 0425" -> "0425"). Nunca el número completo.
        - destinatario: nombre de quien recibe, si aparece. Sin correo ni teléfono.
        - mensaje: el mensaje, concepto o memo del pago, si aparece.
        - confianza: alta, media o baja según qué tan legible es la imagen.

        Ejemplos: Binance Pay "100 USDT" e "Id. de la orden 4700000000000000001" -> monto "100", moneda USDT, referencia el Id. de la orden.
        Banesco con "Comprobante Nro: FT00000AAAAAA" y un "ID de transacción" largo -> referencia "FT00000AAAAAA".
        Pago móvil "Monto (Bs.): 75.180,43" -> monto "75.180,43", moneda VES.
        Bank of America "Su pago fue enviado" con "Inscrito como" y "Número de confirmación" -> metodo zelle (aunque no diga Zelle), referencia el número de confirmación.

        No inventes ningún dato. Si no estás seguro de un dato, déjalo vacío.
        PROMPT;
    }
}
