<?php

namespace App\Support\Tesoreria;

use App\Models\CajaMovimiento;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\MovimientoSocio;
use App\Models\Socio;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Caja;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Aportes y retiros de propietarios (plan maestro económico, etapa 1).
 *
 * El dinero entra o sale de una cuenta financiera; la CONTRAPARTIDA contable (capital, aportes
 * irrevocables, cuenta particular del socio, anticipo…) la elige quien registra, porque es un
 * criterio del contador: no hay ninguna por defecto. Un retiro exige motivo. No se asocia a
 * ningún impuesto ni se calcula nada fiscal.
 */
final class Socios
{
    public static function crear(string $nombre, User $u): Socio
    {
        self::exigir();
        $datos = validator(['nombre' => $nombre], ['nombre' => ['required', 'string', 'min:2', 'max:80', Rule::unique('socios', 'nombre')]],
            ['nombre.unique' => 'Ya existe un socio con ese nombre.'])->validate();
        $s = Socio::create(['nombre' => trim($datos['nombre']), 'activo' => true]);
        RegistroActividad::registrar('sistema', 'socio_creado', 'info', "Socio «{$s->nombre}» agregado", ['usuario' => $u, 'solo_admin' => true]);

        return $s;
    }

    public static function actualizar(Socio $s, string $nombre, bool $activo, User $u): Socio
    {
        $datos = validator(['nombre' => $nombre], ['nombre' => ['required', 'string', 'min:2', 'max:80', Rule::unique('socios', 'nombre')->ignore($s->id)]],
            ['nombre.unique' => 'Ya existe un socio con ese nombre.'])->validate();
        $s->update(['nombre' => trim($datos['nombre']), 'activo' => $activo]);
        RegistroActividad::registrar('sistema', 'socio_modificado', 'info', "Socio «{$s->nombre}» modificado".($activo ? '' : ' (desactivado)'), ['usuario' => $u, 'solo_admin' => true]);

        return $s;
    }

    /**
     * @param  array{tipo: string, socio_id: int, cuenta_financiera_id: int, importe: string, cuenta_contrapartida_id: int,
     *     concepto?: ?string, observaciones?: ?string, fecha?: mixed, operacion?: ?string}  $d
     * @param  bool  $inactivo  admite un socio desactivado (devolverle o deshacer lo que puso)
     */
    public static function mover(array $d, User $u, bool $inactivo = false): CajaMovimiento
    {
        self::exigir();
        $tipo = $d['tipo'] ?? '';
        if (! in_array($tipo, ['aporte', 'retiro'], true)) {
            throw ValidationException::withMessages(['tipo' => 'Elegí si es un aporte o un retiro.']);
        }
        $socio = Socio::query()->when(! $inactivo, fn ($q) => $q->where('activo', true))->find((int) ($d['socio_id'] ?? 0));
        if ($socio === null) {
            throw ValidationException::withMessages(['socio_id' => 'Elegí un socio activo.']);
        }
        $contrapartida = CuentaContable::query()->where('imputable', true)->where('activa', true)->whereIn('tipo', ['patrimonio', 'pasivo', 'activo'])
            ->where('codigo', 'not like', '1.1%')->find((int) ($d['cuenta_contrapartida_id'] ?? 0));
        if ($contrapartida === null) {
            throw ValidationException::withMessages(['cuenta_contrapartida_id' => 'Elegí la cuenta contable de contrapartida (la define el contador).']);
        }
        $motivo = trim((string) ($d['observaciones'] ?? ''));
        if ($tipo === 'retiro' && mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['observaciones' => 'Un retiro necesita el motivo.']);
        }
        $cuenta = CuentaFinanciera::query()->where('activa', true)->find((int) ($d['cuenta_financiera_id'] ?? 0));
        if ($cuenta === null) {
            throw ValidationException::withMessages(['cuenta_financiera_id' => 'Elegí la cuenta por donde entra o sale el dinero.']);
        }
        $importe = Dinero::normalizar((string) ($d['importe'] ?? '0'));

        return DB::transaction(function () use ($d, $u, $tipo, $socio, $contrapartida, $cuenta, $importe, $motivo) {
            $m = Caja::registrar(['tipo' => $tipo, 'importe' => $importe, 'medio' => $cuenta->medio, 'cuenta_financiera_id' => $cuenta->id,
                'concepto' => trim((string) ($d['concepto'] ?? '')) !== '' ? trim($d['concepto']) : ucfirst($tipo)." de {$socio->nombre}",
                'observaciones' => $motivo !== '' ? $motivo : null, 'fecha' => $d['fecha'] ?? null, 'operacion' => $d['operacion'] ?? null], $u);
            MovimientoSocio::create(['caja_movimiento_id' => $m->id, 'socio_id' => $socio->id, 'cuenta_contrapartida_id' => $contrapartida->id, 'tipo' => $tipo]);

            return $m;
        });
    }

    /** Cuentas que se ofrecen como contrapartida (todas las imputables que no son de dinero ni de resultado). */
    public static function contrapartidas(): array
    {
        return CuentaContable::query()->where('imputable', true)->where('activa', true)->whereIn('tipo', ['patrimonio', 'pasivo', 'activo'])
            ->where('codigo', 'not like', '1.1%')->orderBy('codigo')->get(['id', 'codigo', 'nombre'])
            ->map(fn ($c) => ['valor' => (string) $c->id, 'texto' => "{$c->codigo} · {$c->nombre}"])->values()->all();
    }

    private static function exigir(): void
    {
        if (! Etapa1Tesoreria::migrada()) {
            throw ValidationException::withMessages(['socio_id' => 'Esta base todavía no tiene la tesorería preparada.']);
        }
    }
}
