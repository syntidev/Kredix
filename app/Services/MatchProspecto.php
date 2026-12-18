<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Prospecto200k;

/**
 * Regla unica para decidir si un prospecto del 200K y un cliente son la misma persona. La usan la ficha del
 * cliente ("Buscar en Eventos", Prospecto200k::buscarMatchParaCliente) y el reporte de calidad de datos
 * (CalidadDatosClientes::prospectosQueYaSonCliente), para que nunca digan cosas distintas.
 *
 *  1. La cedula decide: si los dos tienen cedula, iguales = "seguro"; distintas = NO es la misma persona, aunque
 *     coincidan telefono, correo o nombre (caso real: 13 prospectos con cedulas distintas apuntaban a una clienta
 *     solo porque se inscribieron con el mismo correo).
 *  2. Sin cedula que lo confirme, mismo telefono o mismo correo es solo "posible" (una sugerencia para revisar).
 *  3. Un telefono o correo que aparece en 3 fichas o mas (clientes + prospectos pendientes) es "compartido"
 *     (de un organizador, un familiar, una tienda) y NO cuenta como evidencia.
 *  4. Nombre muy parecido, sin cedula que lo contradiga, tambien es solo "posible".
 */
final class MatchProspecto
{
    public const SEGURO = 'seguro';

    public const POSIBLE = 'posible';

    // a partir de cuantas fichas un telefono/correo deja de identificar a una persona
    public const UMBRAL_COMPARTIDO = 3;

    /**
     * @return array{nivel: string, motivo: string}|null null = no hay evidencia de que sean la misma persona
     */
    public static function evaluar(
        ?string $ciProspecto,
        ?string $ciCliente,
        bool $mismoTelefono = false,
        bool $telefonoCompartido = false,
        bool $mismoCorreo = false,
        bool $correoCompartido = false,
        bool $nombreParecido = false,
    ): ?array {
        $a = self::claveCedula($ciProspecto);
        $b = self::claveCedula($ciCliente);
        if ($a !== null && $b !== null) {
            return $a === $b ? ['nivel' => self::SEGURO, 'motivo' => 'Misma cédula'] : null;
        }

        $senales = [];
        if ($mismoTelefono && ! $telefonoCompartido) {
            $senales[] = 'mismo teléfono';
        }
        if ($mismoCorreo && ! $correoCompartido) {
            $senales[] = 'mismo correo';
        }
        if ($senales !== []) {
            return ['nivel' => self::POSIBLE, 'motivo' => ucfirst(implode(' y ', $senales)).', sin cédula que lo confirme'];
        }
        if ($nombreParecido) {
            return ['nivel' => self::POSIBLE, 'motivo' => 'Nombre parecido, sin cédula que lo confirme'];
        }

        return null;
    }

    // solo los digitos, sin ceros a la izquierda: "V-08.390.140", "8390140" y "J-08390140" comparan igual
    public static function claveCedula(?string $ci): ?string
    {
        $digitos = ltrim((string) Prospecto200k::normalizarCi($ci), '0');

        return $digitos !== '' ? $digitos : null;
    }

    public static function claveTelefono(?string $telefono): ?string
    {
        return filled($telefono) ? (Cliente::normalizarTelefono($telefono) ?? Prospecto200k::normalizarTelefono($telefono)) : null;
    }

    public static function claveCorreo(?string $correo): ?string
    {
        $limpio = mb_strtolower(trim((string) $correo), 'UTF-8');

        return $limpio !== '' ? $limpio : null;
    }
}
