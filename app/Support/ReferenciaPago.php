<?php

namespace App\Support;

/**
 * Referencia "real" de un pago electronico: la que permite encontrar el pago en el banco o la billetera al
 * conciliar. Regla minima (no heuristica): Pago Movil y Transferencia llevan al menos 4 digitos del comprobante;
 * Zelle y Binance al menos 4 caracteres que no sean solo un nombre suelto ("Dani", "Will"). Se exige al
 * registrar pagos NUEVOS; los historicos no se tocan, solo se marcan en Conciliacion (filtro "Referencia ilegible").
 */
final class ReferenciaPago
{
    public const MIN_DIGITOS = 4;

    public const MIN_CARACTERES = 4;

    // "solo un nombre propio corto": una sola palabra, solo letras, hasta 12 letras
    private const MAX_LETRAS_NOMBRE = 12;

    private const METODOS_CON_DIGITOS = ['pago_movil', 'transferencia'];

    private const METODOS_CON_CODIGO = ['zelle', 'binance'];

    private const ETIQUETAS = ['pago_movil' => 'Pago Móvil', 'transferencia' => 'Transferencia', 'zelle' => 'Zelle', 'binance' => 'Binance'];

    // metodos a los que se les exige la regla al registrar un pago nuevo
    public static function aplicaA(?string $metodo): bool
    {
        return in_array($metodo, [...self::METODOS_CON_DIGITOS, ...self::METODOS_CON_CODIGO], true);
    }

    /**
     * null = la referencia sirve para conciliar; si no, el motivo en palabras para el operador.
     * Un metodo electronico sin regla propia (Bancamiga, Punto de Venta) solo exige que no venga vacia.
     */
    public static function motivoIlegible(?string $metodo, ?string $referencia): ?string
    {
        $ref = trim((string) $referencia);
        if ($ref === '') {
            return 'Sin referencia';
        }
        $etiqueta = self::ETIQUETAS[$metodo] ?? null;

        if (in_array($metodo, self::METODOS_CON_DIGITOS, true)
            && strlen((string) preg_replace('/\D/', '', $ref)) < self::MIN_DIGITOS) {
            return "La referencia de {$etiqueta} debe tener al menos ".self::MIN_DIGITOS.' dígitos del comprobante (ej. 0123).';
        }

        if (in_array($metodo, self::METODOS_CON_CODIGO, true)) {
            if (mb_strlen($ref) < self::MIN_CARACTERES) {
                return "La referencia de {$etiqueta} debe tener al menos ".self::MIN_CARACTERES.' caracteres (número de confirmación u orden).';
            }
            if (preg_match('/^\p{L}{1,'.self::MAX_LETRAS_NOMBRE.'}$/u', $ref) === 1) {
                return "«{$ref}» parece un nombre, no una referencia de {$etiqueta}: escribe el número de confirmación u orden.";
            }
        }

        return null;
    }
}
