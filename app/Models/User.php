<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'es_admin',
        'activo',
        'es_oculto',
        'acceso_conciliacion',
        'rol_taller',
        'es_integracion',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'es_admin' => 'boolean',
            'activo' => 'boolean',
            'es_oculto' => 'boolean',
            'acceso_conciliacion' => 'boolean',
            'rol_taller' => 'boolean',
            'es_integracion' => 'boolean',
        ];
    }

    // Usuario tecnico del puente: causer del ActivityLog y registrado_por de lo que entra desde ActivoPOS.
    // Lo crea la migracion 2026_12_18_100000_create_puente_activopos; nunca puede iniciar sesion (LoginRequest)
    public static function integracionActivoPos(): ?self
    {
        return static::where('es_integracion', true)->orderBy('id')->first();
    }
}
