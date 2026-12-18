<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Cliente extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'nombre',
        'telefono',
        'email',
        'cedula',
        'direccion',
        'mensaje_pdf',
        'notas',
        'contacto_alterno_nombre',
        'contacto_alterno_telefono',
        'usuario_responsable_id',
        // TEMPORAL -- ver ClienteController::cuentasEnRevision()
        'estado_revision',
        'revisado_por',
        'revisado_en',
        'fusionado_en_id',
    ];

    protected $casts = [
        'revisado_en' => 'datetime',
    ];

    // seriales vigentes de lo que se le ha vendido (garantia); los liberados quedan fuera por el soft-delete
    public function seriales(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SerialProducto::class);
    }

    // Ficha vigente que representa a este cliente: el mismo, o el destino de su fusion (siguiendo la cadena si la
    // ficha destino tambien se fusiono despues). null si la ficha se elimino sin fusionarse
    public static function sobreviviente(int $id): ?self
    {
        $visto = [];
        $actual = static::withTrashed()->find($id);
        while ($actual && $actual->trashed() && $actual->fusionado_en_id && ! isset($visto[$actual->id])) {
            $visto[$actual->id] = true;
            $actual = static::withTrashed()->find($actual->fusionado_en_id);
        }

        return $actual && ! $actual->trashed() ? $actual : null;
    }

    public function usuarioResponsable()
    {
        return $this->belongsTo(User::class, 'usuario_responsable_id');
    }

    // TEMPORAL -- ver ClienteController::cuentasEnRevision()
    public function revisadoPor()
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }

    // Forma canonica de la cedula/RIF: persona natural = solo digitos sin cero inicial (el prefijo V-/E- se
    // descarta, como siempre en Kredix); juridico/gobierno/pasaporte/comunal (J, G, P, C) = letra + digitos,
    // ej "J-41234567-8" -> "J412345678". Quita puntos, guiones, comas, barras y espacios (la data migrada los
    // trae: "8.390.140"). Devuelve null si el texto no se puede leer como cedula/RIF -- quien llama decide
    // (el formulario deja que la validacion muestre su mensaje; el comando lo reporta sin tocarlo).
    public static function normalizarCedula(?string $valor): ?string
    {
        $limpio = mb_strtoupper(preg_replace('/[\s.\-,\/]+/u', '', (string) $valor), 'UTF-8');
        if ($limpio === '') {
            return null;
        }
        if (preg_match('/^[JGPC](\d{5,10})$/', $limpio, $m)) {
            return $limpio[0].$m[1];
        }
        if (preg_match('/^[VE]?(\d{1,10})$/', $limpio, $m)) {
            $digitos = ltrim($m[1], '0');

            return $digitos !== '' ? $digitos : null;
        }

        return null;
    }

    // Forma canonica del telefono (E.164), mismo criterio que Prospecto200k::normalizarTelefono para los
    // numeros venezolanos: "0414-123.45.67", "414 1234567", "+58 414-1234567", "58 4141234567" y
    // "+58 0414 1234567" -> "+584141234567". Un internacional escrito con "+" se respeta ("+1 305 555 1234"
    // -> "+13055551234"). Devuelve null si no se puede leer como telefono -- quien llama decide (el
    // formulario deja que la validacion muestre su mensaje; el comando lo reporta sin tocarlo).
    public static function normalizarTelefono(?string $valor): ?string
    {
        $texto = trim((string) $valor);
        $digitos = (string) preg_replace('/\D/', '', $texto);
        if ($digitos === '') {
            return null;
        }

        // Venezuela: 10 digitos nacionales (area 2xx fijo o 4xx movil)
        if (strlen($digitos) === 11 && $digitos[0] === '0') {
            $digitos = '58'.substr($digitos, 1);
        } elseif (strlen($digitos) === 10 && in_array($digitos[0], ['2', '4'], true)) {
            $digitos = '58'.$digitos;
        } elseif (strlen($digitos) === 13 && str_starts_with($digitos, '580')) {
            $digitos = '58'.substr($digitos, 3);
        }

        if (strlen($digitos) === 12 && str_starts_with($digitos, '58') && in_array($digitos[2], ['2', '4'], true)) {
            return '+'.$digitos;
        }

        // otro pais: solo si se escribio con "+" (sin el no hay forma de saber de donde es) y no es un +58 mal formado
        if (str_starts_with($texto, '+') && ! str_starts_with($digitos, '58') && preg_match('/^[1-9]\d{6,14}$/', $digitos)) {
            return '+'.$digitos;
        }

        return null;
    }

    /**
     * Busqueda unica de clientes (Clientes, Cartera, Home, Conciliacion, Etiquetas y el puente con ActivoPOS):
     *  - nombre: todas las palabras presentes, en cualquier orden ("palacios hector" encuentra "HECTOR JOSE PALACIOS");
     *  - cedula: con o sin puntos/guiones/prefijo ("V-12.345.678" encuentra "12345678");
     *  - telefono: en cualquier formato, comparando solo digitos ("0414-555" encuentra "+584145551234").
     * $extra agrega condiciones OR propias de una pantalla (ej. email o serial en Clientes) dentro del mismo grupo.
     */
    /**
     * DEFINICION UNICA de "cliente con saldo" (Home, Cartera, Clientes, Atencion hoy): ficha vigente (sin
     * soft-delete) cuyo saldo -- cargos - abonos - ajustes, solo movimientos vigentes -- redondeado a centavos es
     * mayor que cero. Antes cada pantalla tenia su consulta: Home agrupaba movimientos sin mirar si la ficha estaba
     * eliminada y Cartera sumaba en float sin redondear (Home 256 vs Cartera 247 en produccion, 2026-12-18). El
     * comando app:reporte-duplicados lista las fichas que cada criterio viejo contaba distinto.
     */
    public function scopeConSaldo($query)
    {
        return $query->whereIn('clientes.id', MovimientoCuenta::subconsultaSaldos(true)->select('cliente_id'));
    }

    // la misma regla sobre un saldo ya calculado en PHP (listas que ya cargaron los movimientos)
    public static function tieneSaldo(float $saldo): bool
    {
        return round($saldo, 2) > 0;
    }

    public function scopeBuscar($query, ?string $q, ?\Closure $extra = null)
    {
        $q = trim((string) $q);
        if ($q === '') {
            return $query;
        }

        ['tokens' => $tokens, 'cedula' => $cedula, 'digitos' => $digitos] = self::criteriosBusqueda($q);
        $tabla = $query->getModel()->getTable();
        // la data vieja puede tener puntos/guiones/espacios guardados: se comparan solo los digitos/letras
        $sinSignos = fn (string $col) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$tabla}.{$col}, '.', ''), '-', ''), ' ', ''), '+', ''), '(', '')";

        return $query->where(function ($w) use ($tokens, $cedula, $digitos, $tabla, $sinSignos, $q, $extra) {
            $w->where(function ($n) use ($tokens, $tabla) {
                foreach ($tokens as $token) {
                    $n->where("{$tabla}.nombre", 'like', '%'.$token.'%');
                }
            });
            $w->orWhere("{$tabla}.cedula", 'like', '%'.$q.'%');
            if ($cedula !== null) {
                $w->orWhereRaw('UPPER('.$sinSignos('cedula').') LIKE ?', ['%'.$cedula.'%']);
            }
            if (strlen($digitos) >= 3) {
                $w->orWhereRaw($sinSignos('telefono').' LIKE ?', ['%'.$digitos.'%']);
            }
            if ($extra) {
                $extra($w);
            }
        });
    }

    /**
     * El mismo criterio de scopeBuscar() evaluado en PHP sobre datos ya cargados (Cartera y Etiquetas filtran
     * una coleccion). Ademas ignora acentos en el nombre sin depender de la collation de la base.
     *
     * @param  array{nombre?: ?string, cedula?: ?string, telefono?: ?string}  $cliente
     */
    public static function coincideBusqueda(array $cliente, ?string $q): bool
    {
        $q = trim((string) $q);
        if ($q === '') {
            return true;
        }
        ['tokens' => $tokens, 'cedula' => $cedula, 'digitos' => $digitos] = self::criteriosBusqueda($q);
        $plano = fn (?string $t) => mb_strtolower(\Illuminate\Support\Str::ascii((string) $t), 'UTF-8');

        $nombre = $plano($cliente['nombre'] ?? null);
        if ($tokens !== [] && collect($tokens)->every(fn ($t) => str_contains($nombre, $plano($t)))) {
            return true;
        }
        $cedulaCliente = mb_strtoupper((string) preg_replace('/[\s.\-+(]+/u', '', (string) ($cliente['cedula'] ?? '')), 'UTF-8');
        if (str_contains($plano($cliente['cedula'] ?? null), $plano($q)) || ($cedula !== null && str_contains($cedulaCliente, $cedula))) {
            return true;
        }

        return strlen($digitos) >= 3 && str_contains((string) preg_replace('/\D/', '', (string) ($cliente['telefono'] ?? '')), $digitos);
    }

    /** @return array{tokens: list<string>, cedula: ?string, digitos: string} */
    private static function criteriosBusqueda(string $q): array
    {
        // telefono venezolano completo: se busca por sus 10 digitos nacionales, asi "+584141234567" encuentra
        // tanto el guardado en E.164 como el viejo "0414-123.45.67"; si no, los digitos sin el 0 inicial
        // ("0414-555" local y "+58414..." guardado comparten "414555")
        $telefono = self::normalizarTelefono($q);
        $digitos = $telefono !== null && str_starts_with($telefono, '+58')
            ? substr($telefono, 3)
            : ltrim((string) preg_replace('/\D/', '', $q), '0');

        return [
            'tokens' => array_values(array_filter(preg_split('/\s+/u', $q))),
            'cedula' => self::normalizarCedula($q),
            'digitos' => $digitos,
        ];
    }
}
