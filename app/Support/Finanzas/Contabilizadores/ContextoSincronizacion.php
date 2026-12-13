<?php

namespace App\Support\Finanzas\Contabilizadores;

use App\Models\Asiento;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Estado compartido de una pasada de sincronización (plan maestro económico, etapa 0): qué
 * asientos ya existen, qué se creó y las reglas comunes a todos los contabilizadores
 * (idempotencia por clave de origen, período cerrado, inicio de la contabilidad).
 *
 * Cada contabilizador conoce UN origen (ventas, órdenes, proveedores, caja, cuenta
 * corriente) y se limita a decir qué líneas lleva su asiento.
 */
final class ContextoSincronizacion
{
    /** @var array<string|int, mixed> claves de origen que ya tienen asiento (como claves del arreglo) */
    public array $hechos;

    /** @var array{creados: int, en_periodo_cerrado: int} */
    public array $res = ['creados' => 0, 'en_periodo_cerrado' => 0];

    public ?string $inicio;

    public function __construct(public readonly ?User $usuario, public readonly ?string $soloPeriodo = null)
    {
        $this->hechos = Asiento::query()->whereNotNull('origen_clave')->pluck('origen_clave')->flip()->all();
        $this->inicio = Contabilidad::fechaInicio();
    }

    /** Fecha (Y-m-d) de un valor guardado en la hora de Argentina. */
    /** @var array<int, int>|null cuenta financiera => cuenta contable (se carga una vez por sincronización) */
    private ?array $cuentasPropias = null;

    /**
     * Cuenta contable de dinero de una fila del libro de caja (etapa 1): la de su cuenta financiera
     * si la tiene; si no, la de su medio de pago, como siempre.
     */
    public function cuentaCaja(object $fila): int
    {
        $this->cuentasPropias ??= Etapa1Tesoreria::migrada()
            ? array_map('intval', DB::table('cuentas_financieras')->pluck('cuenta_contable_id', 'id')->all())
            : [];
        $propia = $fila->cuenta_financiera_id ?? null;

        return $propia !== null && isset($this->cuentasPropias[$propia]) ? $this->cuentasPropias[$propia] : Contabilidad::cuentaMedio($fila->medio);
    }

    public function dia(mixed $valor): string
    {
        return substr((string) $valor, 0, 10);
    }

    /** Fecha (Y-m-d) de Argentina de un valor guardado en UTC. */
    public function deUtc(mixed $valor): string
    {
        return Carbon::parse($valor, 'UTC')->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d');
    }

    public function hecho(string $clave): bool
    {
        return isset($this->hechos[$clave]);
    }

    /**
     * Crea el asiento de una operación si falta. Las anteriores al inicio de la contabilidad
     * no se asientan (quedan «no contabilizadas»); las de un período cerrado se cuentan aparte.
     *
     * @param  list<array<int, mixed>>  $lineas  [cuenta_id, debe, haber, detalle]
     */
    public function crear(string $clave, string $fecha, string $descripcion, array $lineas): void
    {
        if (isset($this->hechos[$clave]) || ($this->soloPeriodo !== null && substr($fecha, 0, 7) > $this->soloPeriodo)) {
            return;
        }
        if ($this->anteriorAlInicio($fecha)) {
            return;
        }
        if (Contabilidad::periodoCerrado(substr($fecha, 0, 7))) {
            $this->res['en_periodo_cerrado']++;

            return;
        }
        $lineas = array_values(array_filter($lineas, fn ($l) => Dinero::esPositivo(Dinero::normalizar((string) $l[1])) || Dinero::esPositivo(Dinero::normalizar((string) $l[2]))));
        if (count($lineas) < 2) {
            $this->hechos[$clave] = true;

            return;
        }
        Contabilidad::registrar($lineas, $fecha, $descripcion, 'automatico', $this->usuario, $clave);
        $this->hechos[$clave] = true;
        $this->res['creados']++;
    }

    /**
     * Revierte el asiento de origen «$origenClave» (una sola vez) bajo la clave «$clave».
     * No hace nada si ya está hecho, si el original no existe o es anterior al inicio de la
     * contabilidad, si la fecha cae en un período cerrado o si ya estaba revertido.
     */
    public function revertir(string $origenClave, string $clave, string $motivo, string $fecha): void
    {
        if (isset($this->hechos[$clave])) {
            return;
        }
        $original = Asiento::query()->where('origen_clave', $origenClave)->first();
        if (! $original || $this->anteriorAlInicio(substr((string) $original->getRawOriginal('fecha'), 0, 10)) || Contabilidad::periodoCerrado(substr($fecha, 0, 7))
            || Asiento::query()->where('revierte_id', $original->id)->exists()) {
            return;
        }
        Contabilidad::revertir($original, $motivo, $this->usuario, $fecha, $clave);
        $this->hechos[$clave] = true;
        $this->res['creados']++;
    }

    public function anteriorAlInicio(string $fecha): bool
    {
        return $this->inicio !== null && substr($fecha, 0, 10) < $this->inicio;
    }

    /**
     * Costo de las líneas que tienen costo guardado (las que no, no se estiman).
     *
     * @param  iterable<object>  $lineas  con cantidad y costo_unitario
     */
    public static function costoLineas(iterable $lineas): string
    {
        $t = '0.00';
        foreach ($lineas as $l) {
            if ($l->costo_unitario !== null && (int) $l->cantidad > 0) {
                $t = Dinero::sumar($t, Dinero::normalizar(bcmul((string) $l->costo_unitario, (string) (int) $l->cantidad, 2)));
            }
        }

        return $t;
    }
}
