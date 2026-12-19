<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * PDF de un comprobante o lista de seriales: texto directo (pdftotext) o primera pagina a JPEG (pdftoppm).
 * Ambos vienen de poppler-utils (apt install poppler-utils). Sin el binario: texto() devuelve '' y
 * primeraPaginaJpeg() lanza RuntimeException -- el llamador responde {disponible:false} y la persona sigue a mano.
 */
class ArchivoPdf
{
    // texto con menos caracteres utiles que esto = PDF escaneado (imagen): se va por vision
    public const MIN_TEXTO_UTIL = 20;

    private const TIMEOUT = 20;

    public static function esPdf(string $ruta, ?string $mime = null): bool
    {
        if ($mime === 'application/pdf') {
            return true;
        }
        $f = @fopen($ruta, 'rb');
        $cabecera = $f ? (string) fread($f, 5) : '';
        if ($f) {
            fclose($f);
        }

        return $cabecera === '%PDF-';
    }

    /** Texto de las 2 primeras paginas ('' si no trae texto o falta pdftotext). */
    public function texto(string $ruta): string
    {
        $p = new Process(['pdftotext', '-enc', 'UTF-8', '-f', '1', '-l', '2', $ruta, '-']);
        $p->setTimeout(self::TIMEOUT);

        try {
            $p->run();
        } catch (\Throwable) {
            return '';
        }

        return $p->isSuccessful() ? trim($p->getOutput()) : '';
    }

    public static function textoUtil(string $texto): bool
    {
        return mb_strlen((string) preg_replace('/\s+/u', '', $texto)) >= self::MIN_TEXTO_UTIL && preg_match('/\d/', $texto) === 1;
    }

    /** Primera pagina a JPEG (150 dpi). Devuelve la ruta de un temporal: el llamador lo borra. */
    public function primeraPaginaJpeg(string $ruta): string
    {
        $base = (string) tempnam(sys_get_temp_dir(), 'pdfpag_');
        @unlink($base);
        $p = new Process(['pdftoppm', '-f', '1', '-l', '1', '-r', '150', '-jpeg', '-singlefile', $ruta, $base]);
        $p->setTimeout(self::TIMEOUT);

        try {
            $p->run();
        } catch (\Throwable) {
            throw new RuntimeException('No se pudo convertir el PDF a imagen (falta pdftoppm / poppler-utils).');
        }

        if (! $p->isSuccessful() || ! is_file($base.'.jpg')) {
            throw new RuntimeException('No se pudo convertir el PDF a imagen.');
        }

        return $base.'.jpg';
    }
}
