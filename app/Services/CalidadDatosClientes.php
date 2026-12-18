<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\MovimientoCuenta;
use App\Models\Prospecto200k;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Reporte de calidad de datos de clientes (SOLO LECTURA): fichas completas, fichas sin cedula/telefono, datos
 * ilegibles, grupos de posibles duplicados y prospectos del 200K pendientes que ya son un cliente.
 * Fuente unica de la pagina Configuracion > Calidad de datos y del comando app:reporte-duplicados.
 * Nunca escribe ni fusiona nada: la fusion la decide una persona, par por par (FusionClientes).
 */
class CalidadDatosClientes
{
    // mismo umbral que Prospecto200k::buscarMatchParaCliente (similar_text de PHP)
    public const UMBRAL_NOMBRE = 85.0;

    /** @var Collection<int, Cliente> */
    private Collection $clientes;

    public function __construct()
    {
        // solo fichas vigentes: una ficha eliminada (o ya fusionada) no es un duplicado a resolver
        $this->clientes = Cliente::query()->orderBy('id')
            ->get(['id', 'nombre', 'cedula', 'telefono', 'email', 'created_at']);
    }

    /** @return array{total: int, con_cedula: int, con_telefono: int, completas: int, pct_completas: float} */
    public function resumen(): array
    {
        $total = $this->clientes->count();
        $conCedula = $this->clientes->filter(fn (Cliente $c) => filled($c->cedula))->count();
        $conTelefono = $this->clientes->filter(fn (Cliente $c) => filled($c->telefono))->count();
        $completas = $this->clientes->filter(fn (Cliente $c) => filled($c->cedula) && filled($c->telefono))->count();

        return [
            'total' => $total,
            'con_cedula' => $conCedula,
            'con_telefono' => $conTelefono,
            'completas' => $completas,
            'pct_completas' => $total > 0 ? round($completas * 100 / $total, 1) : 0.0,
        ];
    }

    /** @return list<array{id: int, nombre: string, cedula: ?string, telefono: ?string}> */
    public function sinCedula(): array
    {
        return $this->filas($this->clientes->filter(fn (Cliente $c) => blank($c->cedula)));
    }

    /** @return list<array{id: int, nombre: string, cedula: ?string, telefono: ?string}> */
    public function sinTelefono(): array
    {
        return $this->filas($this->clientes->filter(fn (Cliente $c) => blank($c->telefono)));
    }

    /**
     * Datos que no se pueden leer: cedula que no es cedula/RIF (o que en realidad es un telefono, ej. "04141234567"
     * escrito en el campo cedula) y telefono que no es telefono.
     *
     * @return list<array{id: int, nombre: string, campo: string, valor: string, motivo: string}>
     */
    public function ilegibles(): array
    {
        $filas = [];
        foreach ($this->clientes as $c) {
            if (filled($c->cedula)) {
                $digitos = (string) preg_replace('/\D/', '', $c->cedula);
                if (self::pareceTelefono($c->cedula)) {
                    $filas[] = ['id' => $c->id, 'nombre' => $c->nombre, 'campo' => 'cedula', 'valor' => $c->cedula, 'motivo' => 'Parece un teléfono escrito en el campo cédula'];
                } elseif (Cliente::normalizarCedula($c->cedula) === null || strlen($digitos) > 10) {
                    $filas[] = ['id' => $c->id, 'nombre' => $c->nombre, 'campo' => 'cedula', 'valor' => $c->cedula, 'motivo' => 'No se puede leer como cédula ni RIF'];
                }
            }
            if (filled($c->telefono) && Cliente::normalizarTelefono($c->telefono) === null) {
                $filas[] = ['id' => $c->id, 'nombre' => $c->nombre, 'campo' => 'telefono', 'valor' => $c->telefono, 'motivo' => 'No se puede leer como teléfono'];
            }
        }

        return $filas;
    }

    // "04141234567" / "4141234567" en el campo cedula: una cedula venezolana no llega a 10 digitos que empiecen en 4
    private static function pareceTelefono(string $cedula): bool
    {
        $digitos = (string) preg_replace('/\D/', '', $cedula);

        return preg_match('/^0?4\d{9}$/', $digitos) === 1 || preg_match('/^(\+?58)4\d{9}$/', preg_replace('/[^\d+]/', '', $cedula)) === 1;
    }

    /**
     * Grupos de posibles duplicados. Cada grupo es un conjunto de fichas vigentes unidas por al menos un motivo:
     * misma cedula normalizada, mismo telefono normalizado o nombre muy parecido (similar_text >= 85 % o las mismas
     * palabras en otro orden). Si el mismo conjunto sale por varios motivos, se muestra una vez con todos.
     * Nombre parecido NO agrupa a dos fichas con cedulas distintas (son dos personas, ej. padre e hijo).
     *
     * @return list<array{ids: list<int>, motivos: list<string>, fichas: list<array<string, mixed>>}>
     */
    public function gruposDuplicados(): array
    {
        $porCedula = [];
        $porTelefono = [];
        $norm = [];
        foreach ($this->clientes as $c) {
            $cedula = Cliente::normalizarCedula($c->cedula);
            if ($cedula !== null && ! self::pareceTelefono((string) $c->cedula)) {
                $porCedula[$cedula][] = $c->id;
            }
            $telefono = Cliente::normalizarTelefono($c->telefono);
            if ($telefono !== null) {
                $porTelefono[$telefono][] = $c->id;
            }
            $norm[$c->id] = [
                'nombre' => self::nombrePlano($c->nombre),
                'tokens' => self::tokensOrdenados($c->nombre),
                'cedula' => $cedula,
            ];
        }

        /** @var array<string, array{ids: list<int>, motivos: list<string>}> $grupos */
        $grupos = [];
        $agregar = function (array $ids, string $motivo) use (&$grupos) {
            sort($ids);
            $clave = implode(',', $ids);
            $grupos[$clave]['ids'] = $ids;
            $grupos[$clave]['motivos'][] = $motivo;
        };

        foreach ($porCedula as $cedula => $ids) {
            if (count($ids) > 1) {
                $agregar($ids, "Misma cédula ({$cedula})");
            }
        }
        foreach ($porTelefono as $telefono => $ids) {
            if (count($ids) > 1) {
                $agregar($ids, "Mismo teléfono ({$telefono})");
            }
        }

        // nombre: pares parecidos -> componentes conexas (union-find)
        $padre = [];
        $raiz = function (int $id) use (&$padre, &$raiz): int {
            return ($padre[$id] ?? $id) === $id ? $id : ($padre[$id] = $raiz($padre[$id]));
        };
        $ids = array_keys($norm);
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            $a = $norm[$ids[$i]];
            if ($a['nombre'] === '') {
                continue;
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $b = $norm[$ids[$j]];
                if ($b['nombre'] === '' || ($a['cedula'] !== null && $b['cedula'] !== null && $a['cedula'] !== $b['cedula'])) {
                    continue;
                }
                if (self::nombresParecidos($a, $b) && ($rj = $raiz($ids[$j])) !== ($ri = $raiz($ids[$i]))) {
                    $padre[$rj] = $ri;
                }
            }
        }
        $componentes = [];
        foreach (array_keys($padre) as $id) {
            $componentes[$raiz($id)][] = $id;
        }
        foreach ($componentes as $r => $miembros) {
            $miembros = array_values(array_unique([...$miembros, $r]));
            if (count($miembros) > 1) {
                $agregar($miembros, 'Nombre muy parecido');
            }
        }

        return $this->conFichas(array_values($grupos));
    }

    /**
     * Prospectos del 200K todavia pendientes que ya son un cliente (misma cedula, mismo telefono o mismo correo):
     * no se deben promover de nuevo, se fusionan o descartan desde la ficha del cliente.
     *
     * @return list<array{prospecto_id: int, prospecto: string, lote: ?string, ci: ?string, telefono: ?string, cliente_id: int, cliente: string, motivo: string}>
     */
    public function prospectosQueYaSonCliente(): array
    {
        $porCedula = [];
        $porTelefono = [];
        $porCorreo = [];
        foreach ($this->clientes as $c) {
            if (($ced = Cliente::normalizarCedula($c->cedula)) !== null) {
                $porCedula[$ced] ??= $c;
            }
            if (($tel = Cliente::normalizarTelefono($c->telefono)) !== null) {
                $porTelefono[$tel] ??= $c;
            }
            if (filled($c->email)) {
                $porCorreo[mb_strtolower(trim($c->email))] ??= $c;
            }
        }

        $filas = [];
        foreach (Prospecto200k::where('estado', 'pendiente')->orderBy('id')->get() as $p) {
            $ced = Cliente::normalizarCedula($p->ci);
            $tel = Cliente::normalizarTelefono($p->telefono);
            $correo = filled($p->correo) ? mb_strtolower(trim($p->correo)) : null;
            [$cliente, $motivo] = match (true) {
                $ced !== null && isset($porCedula[$ced]) => [$porCedula[$ced], 'Misma cédula'],
                $tel !== null && isset($porTelefono[$tel]) => [$porTelefono[$tel], 'Mismo teléfono'],
                $correo !== null && isset($porCorreo[$correo]) => [$porCorreo[$correo], 'Mismo correo'],
                default => [null, null],
            };
            if ($cliente) {
                $filas[] = [
                    'prospecto_id' => $p->id, 'prospecto' => $p->nombre, 'lote' => $p->lote, 'ci' => $p->ci, 'telefono' => $p->telefono,
                    'cliente_id' => $cliente->id, 'cliente' => $cliente->nombre, 'motivo' => $motivo,
                ];
            }
        }

        return $filas;
    }

    /**
     * Datos de cada ficha para decidir una fusion: saldo (misma formula que el resto del sistema), cuantos
     * movimientos tiene, el ultimo y si vino de un prospecto del 200K.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public static function fichas(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $saldos = MovimientoCuenta::saldosPendientes($ids);
        $movs = MovimientoCuenta::whereIn('cliente_id', $ids)
            ->selectRaw('cliente_id, COUNT(*) as n, MAX(fecha) as ultima')->groupBy('cliente_id')->get()->keyBy('cliente_id');
        $deProspecto = Prospecto200k::whereIn('cliente_id', $ids)->pluck('lote', 'cliente_id');

        $fichas = [];
        foreach (Cliente::withTrashed()->whereIn('id', $ids)->get() as $c) {
            $fichas[$c->id] = [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'cedula' => $c->cedula,
                'telefono' => $c->telefono,
                'saldo' => round($saldos[$c->id] ?? 0.0, 2),
                'movimientos' => (int) ($movs[$c->id]->n ?? 0),
                'ultimo_movimiento' => isset($movs[$c->id]) && $movs[$c->id]->ultima ? substr((string) $movs[$c->id]->ultima, 0, 10) : null,
                'de_prospecto' => $deProspecto->has($c->id),
                'lote_prospecto' => $deProspecto->get($c->id),
                'creado' => $c->created_at?->toDateString(),
            ];
        }

        return $fichas;
    }

    /**
     * @param  list<array{ids: list<int>, motivos: list<string>}>  $grupos
     * @return list<array{ids: list<int>, motivos: list<string>, fichas: list<array<string, mixed>>}>
     */
    private function conFichas(array $grupos): array
    {
        $fichas = self::fichas(array_values(array_unique(array_merge(...array_column($grupos, 'ids') ?: [[]]))));

        return collect($grupos)
            ->map(fn (array $g) => [
                'ids' => $g['ids'],
                'motivos' => array_values(array_unique($g['motivos'])),
                'fichas' => array_values(array_map(fn (int $id) => $fichas[$id], $g['ids'])),
            ])
            // primero los de cedula/telefono (mas seguros), luego por id
            ->sortBy(fn (array $g) => [str_starts_with($g['motivos'][0], 'Nombre') ? 1 : 0, $g['ids'][0]])
            ->values()->all();
    }

    // mismo criterio de "nombre muy parecido" (>= 85 %) para quien compara dos nombres sueltos (API ActivoPOS)
    public static function nombresSeParecen(?string $a, ?string $b): bool
    {
        $na = self::nombrePlano($a);
        $nb = self::nombrePlano($b);
        if ($na === '' || $nb === '') {
            return false;
        }

        return self::nombresParecidos(['nombre' => $na, 'tokens' => self::tokensOrdenados($a)], ['nombre' => $nb, 'tokens' => self::tokensOrdenados($b)]);
    }

    /**
     * @param  array{nombre: string, tokens: string}  $a
     * @param  array{nombre: string, tokens: string}  $b
     */
    private static function nombresParecidos(array $a, array $b): bool
    {
        if ($a['tokens'] === $b['tokens']) {
            return true;
        }
        // "CLIENTE 1" y "CLIENTE 2" se parecen al 90 % pero el numero los distingue
        if (preg_replace('/\D/', '', $a['nombre']) !== preg_replace('/\D/', '', $b['nombre'])) {
            return false;
        }
        // atajo barato: con longitudes muy distintas similar_text no puede llegar al umbral
        $la = strlen($a['nombre']);
        $lb = strlen($b['nombre']);
        if (min($la, $lb) * 2 * 100 / ($la + $lb) < self::UMBRAL_NOMBRE) {
            return false;
        }
        similar_text($a['nombre'], $b['nombre'], $pct);

        return $pct >= self::UMBRAL_NOMBRE;
    }

    private static function nombrePlano(?string $nombre): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtoupper(Str::ascii((string) $nombre), 'UTF-8')));
    }

    private static function tokensOrdenados(?string $nombre): string
    {
        $tokens = array_filter(explode(' ', self::nombrePlano($nombre)));
        sort($tokens);

        return implode(' ', $tokens);
    }

    /** @return list<array{id: int, nombre: string, cedula: ?string, telefono: ?string}> */
    private function filas(Collection $clientes): array
    {
        return $clientes->map(fn (Cliente $c) => $c->only(['id', 'nombre', 'cedula', 'telefono']))->values()->all();
    }
}
