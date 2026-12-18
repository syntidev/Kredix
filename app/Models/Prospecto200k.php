<?php

namespace App\Models;

use App\Services\MatchProspecto;
use Illuminate\Database\Eloquent\Model;

class Prospecto200k extends Model
{
    protected $table = 'prospectos_200k';

    protected $fillable = [
        'nombre',
        'ci',
        'telefono',
        'correo',
        'lote',
        'estado',
        'cliente_id',
    ];

    private const UMBRAL_SIMILITUD_NOMBRE = 85.0;

    public function descartes()
    {
        return $this->hasMany(ProspectoDescarte::class, 'prospecto_id');
    }

    // mismo criterio E.164 que clientes.telefono (ver migracion
    // normalize_clientes_telefono_a_e164) -- sin esto el match de Nivel 2
    // nunca compara igual aunque sea el mismo numero
    public static function normalizarTelefono(?string $telefono): ?string
    {
        if (! $telefono) {
            return null;
        }

        $digitos = preg_replace('/\D/', '', $telefono);
        if ($digitos === '') {
            return null;
        }

        if (str_starts_with($digitos, '0')) {
            $digitos = '58'.substr($digitos, 1);
        } elseif (! str_starts_with($digitos, '58') && strlen($digitos) === 10) {
            $digitos = '58'.$digitos;
        }

        return '+'.$digitos;
    }

    // clientes.cedula solo guarda digitos (ver Cliente::validarFormatoCedula) --
    // el prefijo de nacionalidad V-/E- NO se conserva, se descarta junto con
    // puntos/comas/espacios: mismo criterio que ya aplica esa validacion (la
    // cedula se identifica solo por sus digitos en todo Kredix, nunca por
    // nacionalidad), asi que "V-12345678" y "E-12345678" normalizan igual
    public static function normalizarCi(?string $ci): ?string
    {
        if (! $ci) {
            return null;
        }

        $digitos = preg_replace('/\D/', '', $ci);

        return $digitos !== '' ? $digitos : null;
    }

    /**
     * Prospecto pendiente (no descartado para este cliente) que podria ser la misma persona, con el nivel de
     * certeza y el motivo. Regla unica en App\Services\MatchProspecto: la cedula decide (si ambos la tienen y
     * difieren, nunca es match); mismo telefono o correo sin cedula que lo confirme, o nombre parecido (>= 85 %,
     * similar_text de PHP), es solo "posible"; un telefono/correo de 3+ fichas es "compartido" y no cuenta.
     * Orden: primero un "seguro"; si no hay, el primer "posible" por telefono, por correo y por nombre.
     * ponytail: scan lineal del nombre sobre prospectos pendientes, correcto mientras la tabla se mida en miles
     * (caso actual: ~690); si crece a decenas de miles, mover a busqueda por indice de trigramas.
     *
     * @return array{prospecto: self, nivel: string, motivo: string}|null
     */
    public static function buscarMatchParaCliente(Cliente $cliente): ?array
    {
        $base = static::where('estado', 'pendiente')
            ->whereDoesntHave('descartes', fn ($q) => $q->where('cliente_id', $cliente->id));

        $resultado = fn (self $p, ?array $eval) => $eval ? ['prospecto' => $p, ...$eval] : null;

        // clientes.cedula puede traer formato legacy sin normalizar (importados via app:importar-lote-clientes,
        // CSV crudo) -- ej "8.390.140" -- se normaliza aqui igual que el dato del prospecto
        $ciCliente = self::normalizarCi($cliente->cedula);
        if ($ciCliente) {
            $match = (clone $base)->where('ci', $ciCliente)->first();
            if ($match && ($r = $resultado($match, MatchProspecto::evaluar($match->ci, $cliente->cedula)))) {
                return $r;
            }
        }

        if ($cliente->telefono) {
            $compartido = Cliente::where('telefono', $cliente->telefono)->count()
                + static::where('estado', 'pendiente')->where('telefono', $cliente->telefono)->count() >= MatchProspecto::UMBRAL_COMPARTIDO;
            foreach ((clone $base)->where('telefono', $cliente->telefono)->orderBy('id')->get() as $p) {
                if ($r = $resultado($p, MatchProspecto::evaluar($p->ci, $cliente->cedula, mismoTelefono: true, telefonoCompartido: $compartido))) {
                    return $r;
                }
            }
        }

        if ($correo = MatchProspecto::claveCorreo($cliente->email)) {
            $compartido = Cliente::whereRaw('LOWER(TRIM(email)) = ?', [$correo])->count()
                + static::where('estado', 'pendiente')->whereRaw('LOWER(TRIM(correo)) = ?', [$correo])->count() >= MatchProspecto::UMBRAL_COMPARTIDO;
            foreach ((clone $base)->whereRaw('LOWER(TRIM(correo)) = ?', [$correo])->orderBy('id')->get() as $p) {
                if ($r = $resultado($p, MatchProspecto::evaluar($p->ci, $cliente->cedula, mismoCorreo: true, correoCompartido: $compartido))) {
                    return $r;
                }
            }
        }

        $nombreCliente = mb_strtoupper(trim($cliente->nombre), 'UTF-8');
        $mejor = null;
        $mejorPct = 0.0;
        foreach ((clone $base)->get() as $candidato) {
            similar_text($nombreCliente, mb_strtoupper(trim($candidato->nombre), 'UTF-8'), $pct);
            // una cedula distinta descarta al candidato aunque el nombre sea casi igual (padre e hijo)
            if ($pct > $mejorPct && MatchProspecto::evaluar($candidato->ci, $cliente->cedula, nombreParecido: true)) {
                $mejorPct = $pct;
                $mejor = $candidato;
            }
        }

        return ($mejor && $mejorPct >= self::UMBRAL_SIMILITUD_NOMBRE)
            ? $resultado($mejor, MatchProspecto::evaluar($mejor->ci, $cliente->cedula, nombreParecido: true))
            : null;
    }
}
