<?php

namespace App\Services\Ia;

use App\Services\ArchivoPdf;
use RuntimeException;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;

/**
 * Foto o PDF de una lista de seriales (caja, factura del proveedor, etiqueta) -> lista de seriales para REVISAR.
 * PDF con texto -> tokens del texto (sin IA). Imagen o PDF escaneado -> un prompt de vision. En ambos casos el
 * mismo filtro: mayusculas, alfanumerico de 8 a 12 caracteres con al menos un digito, sin EAN/UPC (12-13 digitos
 * solos), sin modelos/SKU con guiones, sin repetidos. No guarda nada: la persona revisa, edita y aplica.
 */
class LectorSeriales
{
    public const MIN = 8;

    public const MAX = 12;

    private const LADO_MAXIMO = 1600;

    public function __construct(private ClienteIa $ia, private ArchivoPdf $pdf) {}

    /**
     * @return array{seriales: list<string>, descartados: list<string>, fuente: string, modelo: string}
     *
     * @throws RuntimeException sin conexion, HTTP de error, host no NVIDIA o archivo ilegible (mensaje sin la key)
     */
    public function leer(string $ruta, ?string $mime = null): array
    {
        if (ArchivoPdf::esPdf($ruta, $mime)) {
            $texto = $this->pdf->texto($ruta);
            if (ArchivoPdf::textoUtil($texto)) {
                return [...self::filtrar(preg_split('/[\s,;|]+/u', $texto) ?: [], false), 'fuente' => 'texto_pdf', 'modelo' => 'texto-pdf'];
            }
            $jpeg = $this->pdf->primeraPaginaJpeg($ruta);
            try {
                return [...$this->vision($jpeg), 'fuente' => 'vision_pdf'];
            } finally {
                @unlink($jpeg);
            }
        }

        return [...$this->vision($ruta), 'fuente' => 'vision'];
    }

    private function vision(string $rutaImagen): array
    {
        if (! LectorComprobante::hostPermitido((string) config('ia.base_url'))) {
            throw new RuntimeException('NVIDIA_BASE_URL no es un host *.nvidia.com por https: la imagen no se envía.');
        }

        $r = $this->ia->chat([[
            'role' => 'user',
            'content' => [
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($this->jpegReducido($rutaImagen))]],
                ['type' => 'text', 'text' => self::prompt()],
            ],
        ]], [
            'model' => config('ia.modelo_vision'),
            'temperature' => 0,
            'max_tokens' => 600,
            'timeout' => config('ia.timeout_vision', 60),
        ]);

        $datos = ClienteIa::extraerJsonTolerante($r['texto'], ['seriales']);
        $lista = $datos['seriales'] ?? [];
        if (is_string($lista)) {
            $lista = preg_split('/[\s,;|"\[\]]+/u', $lista) ?: [];
        }

        return [...self::filtrar(is_array($lista) ? $lista : [], true), 'modelo' => $r['modelo']];
    }

    /**
     * @param  list<mixed>  $candidatos
     * @param  bool  $reportarTodo  vision: todo lo rechazado se lista; texto de PDF: solo codigos con digitos
     *                              (EAN/UPC, numeros largos), no cada palabra del documento
     * @return array{seriales: list<string>, descartados: list<string>}
     */
    public static function filtrar(array $candidatos, bool $reportarTodo): array
    {
        $seriales = [];
        $descartados = [];

        foreach ($candidatos as $c) {
            if (! is_scalar($c)) {
                continue;
            }
            $s = mb_strtoupper(trim((string) $c, " \t\n\r\0\x0B.:,;\"'()[]"), 'UTF-8');
            $s = (string) preg_replace('/^(?:S\/?N|SERIAL|SER\.?|NO\.?|N°|#)[:#\s]*/u', '', $s);
            if ($s === '') {
                continue;
            }

            $esEan = ctype_digit($s) && in_array(strlen($s), [12, 13], true);
            $valido = ! $esEan && preg_match('/^[A-Z0-9]{'.self::MIN.','.self::MAX.'}$/', $s) === 1 && preg_match('/\d/', $s) === 1;

            // listas (no claves de array: un serial solo de digitos se volveria int)
            if ($valido) {
                if (! in_array($s, $seriales, true)) {
                    $seriales[] = $s;
                }
            } elseif (($reportarTodo || $esEan || (preg_match('/\d{6,}/', $s) === 1 && mb_strlen($s) <= 30)) && ! in_array($s, $descartados, true)) {
                $descartados[] = $s;
            }
        }

        return ['seriales' => $seriales, 'descartados' => $descartados];
    }

    private function jpegReducido(string $ruta): string
    {
        $base = (string) tempnam(sys_get_temp_dir(), 'seriales_');
        $tmp = $base.'.jpg';

        try {
            Image::load($ruta)->fit(Fit::Max, self::LADO_MAXIMO, self::LADO_MAXIMO)->quality(85)->save($tmp);

            return (string) file_get_contents($tmp);
        } catch (\Throwable) {
            throw new RuntimeException('No se pudo procesar la imagen de los seriales.');
        } finally {
            @unlink($tmp);
            @unlink($base);
        }
    }

    public static function prompt(): string
    {
        return <<<'PROMPT'
        La imagen es una caja, etiqueta, factura o lista con números de serie de productos (por ejemplo relojes Garmin).
        Responde SOLO un objeto JSON, sin texto ni markdown: {"seriales":["...","..."]}

        - Copia cada número de serie exacto, en mayúsculas, uno por elemento. Suelen estar rotulados "S/N", "SN" o "Serial" y tienen de 8 a 12 letras y dígitos.
        - NO incluyas códigos de barras EAN/UPC (12 o 13 dígitos solos), números de modelo o de parte (ej. 010-02810-00), SKU, precios, fechas ni cantidades.
        - Si un serial aparece dos veces, ponlo una sola vez.
        - No inventes ningún carácter: si un serial no se lee completo, no lo pongas.
        PROMPT;
    }
}
