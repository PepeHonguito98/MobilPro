<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\ForgotPasswordEmail;
use App\Notifications\VerifyEmail;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Billable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property array|null $preferencias preferencias de pantalla (ej. columnas visibles del inventario)
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use Billable, HasFactory, Notifiable;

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
            'preferencias' => 'array',
            'activo' => 'boolean',
            'desactivado_at' => 'datetime',
        ];
    }

    /** Etapa 16A: capacidad efectiva (rol + permisos individuales). Ver Permisos. */
    public function tieneCapacidad(string $capacidad): bool
    {
        if (Permisos::esSuperadmin($this)) {
            // Vista previa de roles: limitado a lo que puede el rol elegido (nunca agrega permisos).
            $previa = VistaPreviaRol::de($this);

            return $previa === null || VistaPreviaRol::permite($previa, $capacidad);
        }

        return Permisos::tiene($this, $capacidad);
    }

    public function esSuperadmin(): bool
    {
        return Permisos::esSuperadmin($this);
    }

    /** La cuenta puede entrar y operar (las desactivadas no). */
    public function estaActivo(): bool
    {
        return $this->activo ?? true;
    }

    public function sendEmailVerificationNotification()
    {
        // dd('Sending email verification notification');
        $this->notify(new VerifyEmail);
    }

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new ForgotPasswordEmail($token));
    }

    /** Permisos puntuales (etapa 13). Ver UsuarioPermiso::PERMISOS. */
    public function permisos(): HasMany
    {
        return $this->hasMany(UsuarioPermiso::class);
    }

    public function tienePermiso(string $permiso): bool
    {
        return UsuarioPermiso::query()->where('user_id', $this->id)->where('permiso', $permiso)->exists();
    }

    /**
     * Rol guardado (etapa 16A: admin_programador, socio, vendedor, tecnico, asistente) o
     * null. Para decidir permisos usar tieneCapacidad(), no este valor.
     */
    public function rol(): ?string
    {
        return UsuarioRol::query()->where('user_id', $this->id)->value('rol');
    }

    /**
     * Modo simulación activado por este usuario (se guarda en sus preferencias). Etapa 16A:
     * solo cuenta si además tiene la capacidad "simulacion.usar" (una preferencia vieja de
     * alguien sin el permiso no lo pasa a la base demo).
     */
    public function enSimulacion(): bool
    {
        return (bool) ($this->preferencias['simulacion'] ?? false) && $this->tieneCapacidad('simulacion.usar');
    }

    public function budgets()
    {
        return $this->hasMany(Budget::class);
    }

    public function currentPlan(): ?string
    {
        if (! $this->subscribed('default')) {
            return null;
        }

        return match (true) {
            $this->subscribedToPrice(config('services.stripe.price_ai_yearly'), 'default') => 'yearly',
            $this->subscribedToPrice(config('services.stripe.price_ai_monthly'), 'default') => 'monthly',
            default => null
        };
    }

    public function isOnMonthlyPlan(): bool
    {
        return $this->currentPlan() === 'monthly';
    }

    public function isOnYearlyPlan(): bool
    {
        return $this->currentPlan() === 'yearly';
    }
}
