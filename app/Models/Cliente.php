<?php

namespace App\Models;

use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\CuentaCorriente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Cliente (etapa 11). Datos personales; contactos, datos fiscales y cuenta corriente
 * viven en sus propias tablas.
 *
 * Baja lógica (SoftDeletes): "dar de baja" no borra contactos, datos fiscales ni el
 * historial de la cuenta corriente, y el cliente se puede restaurar.
 *
 * @property int $id
 * @property string $nombre
 * @property string $apellido
 * @property Carbon|null $fecha_nacimiento
 * @property string|null $observaciones
 */
class Cliente extends Model
{
    use SoftDeletes;

    protected $table = 'clientes';

    protected $fillable = ['nombre', 'apellido', 'fecha_nacimiento', 'observaciones', 'categoria'];

    /**
     * Clasificación (etapa 15). Solo ordena la recepción (ej.: varias órdenes seguidas de un
     * mayorista): no aplica descuentos ni otras reglas comerciales. No es la condición fiscal.
     */
    public const CATEGORIAS = ['minorista' => 'Minorista', 'mayorista' => 'Mayorista'];

    protected function casts(): array
    {
        return ['fecha_nacimiento' => 'date'];
    }

    /** Contactos: primero el principal, después en el orden en que se cargaron. */
    public function contactos(): HasMany
    {
        return $this->hasMany(ClienteContacto::class)->orderByDesc('principal')->orderBy('id');
    }

    public function contactoPrincipal(): HasOne
    {
        return $this->hasOne(ClienteContacto::class)->where('principal', true);
    }

    public function datosFiscales(): HasOne
    {
        return $this->hasOne(ClienteDatosFiscales::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(ClienteMovimiento::class);
    }

    public function nombreCompleto(): string
    {
        return trim("{$this->nombre} {$this->apellido}");
    }

    /** Agrega el saldo (calculado de los movimientos) y la cantidad de movimientos a cada fila. */
    public function scopeConCuenta(Builder $q): Builder
    {
        return $q->addSelect([
            'saldo' => ClienteMovimiento::query()->selectRaw('COALESCE(SUM(importe * signo), 0)')->whereColumn('cliente_id', 'clientes.id'),
            'cantidad_movimientos' => ClienteMovimiento::query()->selectRaw('COUNT(*)')->whereColumn('cliente_id', 'clientes.id'),
        ]);
    }

    /** Filtro por estado de la cuenta: a_favor · deuda · al_dia (saldo 0 con movimientos) · sin_movimientos. */
    public function scopeEstadoCuenta(Builder $q, string $estado): Builder
    {
        $saldo = CuentaCorriente::SALDO_SQL;
        $hay = 'EXISTS (SELECT 1 FROM cliente_movimientos WHERE cliente_movimientos.cliente_id = clientes.id)';

        return match ($estado) {
            'a_favor' => $q->whereRaw("{$saldo} > 0"),
            'deuda' => $q->whereRaw("{$saldo} < 0"),
            'al_dia' => $q->whereRaw($hay)->whereRaw("{$saldo} = 0"),
            'sin_movimientos' => $q->whereRaw("NOT {$hay}"),
            default => $q,
        };
    }

    /**
     * Búsqueda por nombre, apellido (en cualquier orden), contacto (teléfono con o sin
     * espacios y guiones, correo, usuario) o número de identificación (DNI, CUIT…).
     */
    public function scopeBuscar(Builder $q, string $texto): Builder
    {
        $texto = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $texto)));
        if ($texto === '') {
            return $q;
        }
        $like = Normalizador::contiene($texto);
        $digitos = preg_replace('/\D/', '', $texto);

        return $q->where(function (Builder $q) use ($like, $digitos) {
            $q->whereRaw(Normalizador::columna('clientes.nombre').' LIKE ? ESCAPE \'!\'', [$like])
                ->orWhereRaw(Normalizador::columna('clientes.apellido').' LIKE ? ESCAPE \'!\'', [$like])
                ->orWhereRaw(Normalizador::columna("clientes.nombre || ' ' || clientes.apellido")." LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw(Normalizador::columna("clientes.apellido || ' ' || clientes.nombre")." LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('contactos', fn ($c) => $c->whereRaw(Normalizador::columna('valor').' LIKE ? ESCAPE \'!\'', [$like]))
                ->orWhereHas('datosFiscales', fn ($f) => $f->where(fn ($f) => $f->whereRaw(Normalizador::columna('numero_identificacion').' LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw(Normalizador::columna('razon_social').' LIKE ? ESCAPE \'!\'', [$like])));

            // "11 2345-6789", "1123456789" y "20-12345678-9" se encuentran escribiendo solo los números.
            if (strlen($digitos) >= 3) {
                $q->orWhereHas('contactos', fn ($c) => $c->whereIn('tipo', ['telefono', 'whatsapp'])
                    ->whereRaw(self::soloDigitos('valor').' LIKE ?', ['%'.$digitos.'%']))
                    ->orWhereHas('datosFiscales', fn ($f) => $f->whereRaw(self::soloDigitos('numero_identificacion').' LIKE ?', ['%'.$digitos.'%']));
            }
        });
    }

    /** Expresión SQL (PostgreSQL y SQLite) que quita separadores habituales de un número. */
    private static function soloDigitos(string $columna): string
    {
        $sql = $columna;
        foreach ([' ', '-', '.', '(', ')', '+', '/'] as $c) {
            $sql = "REPLACE({$sql}, '{$c}', '')";
        }

        return $sql;
    }
}
