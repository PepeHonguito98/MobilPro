<?php

namespace App\Support\Tesoreria;

use App\Models\CajaMovimiento;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\Socio;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Esquema\PersonalHoras;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Divisas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plata que un socio pone de su bolsillo (para apartar módulos o pagar horas del personal).
 *
 * Cada vez se elige cómo queda (decisión del propietario, diciembre de 2026):
 * - «aporte»: es un aporte al negocio, con contrapartida en «Capital»;
 * - «devolver»: el negocio se la debe, con contrapartida en «Deudas con socios» (pasivo) hasta devolverla.
 *
 * Lo que se paga directo de su bolsillo entra y sale por la cuenta interna «Bolsillo de socios», que queda siempre en
 * cero: así el pago tiene su gasto y su asiento sin alterar el efectivo ni los bancos.
 */
final class Bolsillo
{
    /** modalidad => clave de la cuenta contable de contrapartida */
    public const MODOS = ['aporte' => 'capital', 'devolver' => 'deudas_socios'];

    public const NOMBRE = 'Bolsillo de socios';

    public const CLAVE = 'caja_bolsillo_socios';

    /** Id de la cuenta interna, o null si todavía no se usó. */
    public static function id(): ?int
    {
        if (! Etapa1Tesoreria::migrada()) {
            return null;
        }
        $id = DB::table('cuentas_financieras as f')->join('cuentas_contables as c', 'c.id', '=', 'f.cuenta_contable_id')->where('c.clave', self::CLAVE)->value('f.id');

        return $id === null ? null : (int) $id;
    }

    /** La cuenta interna (se crea la primera vez). */
    public static function interna(User $u): CuentaFinanciera
    {
        if (($id = self::id()) !== null) {
            return CuentaFinanciera::query()->findOrFail($id);
        }
        $nombre = self::NOMBRE.(CuentaFinanciera::query()->where('nombre', self::NOMBRE)->exists() ? ' (sistema)' : '');

        return DB::transaction(function () use ($u, $nombre) {
            // Última en el orden: no cambia los colores automáticos de las demás.
            $c = Cuentas::crearCuenta(['nombre' => $nombre, 'tipo' => CuentaDesconocida::TIPO, 'medio' => CuentaDesconocida::MEDIO, 'orden' => 999], $u, true);
            CuentaContable::query()->whereKey($c->cuenta_contable_id)->update(['clave' => self::CLAVE, 'sistema' => true]);

            return $c;
        });
    }

    /** Entra a la cuenta la plata que puso el socio. */
    public static function poner(int $socioId, string $modo, int $cuentaId, string $importe, string $concepto, User $u, ?string $operacion = null): CajaMovimiento
    {
        PersonalHoras::exigir();
        self::exigirPesos($cuentaId, 'cuenta_destino_id');

        return Socios::mover(['tipo' => 'aporte', 'socio_id' => $socioId, 'cuenta_financiera_id' => $cuentaId, 'importe' => $importe,
            'cuenta_contrapartida_id' => self::contrapartida($modo), 'concepto' => $concepto, 'operacion' => $operacion], $u);
    }

    /** Vuelve al socio lo que había puesto para algo que se deshizo. */
    public static function sacar(int $socioId, string $modo, int $cuentaId, string $importe, string $concepto, User $u): CajaMovimiento
    {
        PersonalHoras::exigir();

        return DB::transaction(function () use ($socioId, $modo, $cuentaId, $importe, $concepto, $u) {
            if ($modo === 'devolver') {
                self::exigirDeuda($socioId, $importe, 'Parte de esa plata ya se le devolvió al socio: primero anulá esa devolución.');
            }

            // Se desactiva a un socio sin perder la posibilidad de deshacer lo suyo.
            return Socios::mover(['tipo' => 'retiro', 'socio_id' => $socioId, 'cuenta_financiera_id' => $cuentaId, 'importe' => $importe,
                'cuenta_contrapartida_id' => self::contrapartida($modo), 'concepto' => $concepto, 'observaciones' => $concepto], $u, true);
        });
    }

    /** Devuelve a un socio, desde una cuenta en pesos, lo que el negocio le debe (todo o una parte). */
    public static function devolver(int $socioId, int $cuentaId, string $importe, ?string $nota, User $u): CajaMovimiento
    {
        PersonalHoras::exigir();
        self::exigirPesos($cuentaId, 'cuenta_financiera_id');
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }

        return DB::transaction(function () use ($socioId, $cuentaId, $importe, $nota, $u) {
            $socio = self::exigirDeuda($socioId, $importe);
            $concepto = "Devolución a {$socio->nombre} de lo que puso de su bolsillo";

            return Socios::mover(['tipo' => 'retiro', 'socio_id' => $socioId, 'cuenta_financiera_id' => $cuentaId, 'importe' => $importe,
                'cuenta_contrapartida_id' => self::contrapartida('devolver'), 'concepto' => $concepto,
                'observaciones' => mb_strlen(trim((string) $nota)) >= 5 ? trim((string) $nota) : $concepto], $u, true);
        });
    }

    /** Anula la entrada de una plata puesta por un socio (por ejemplo, al anular el pago que hizo con ella). */
    public static function revertir(int $movimientoId, string $motivo, User $u): void
    {
        DB::transaction(function () use ($movimientoId, $motivo, $u) {
            $m = CajaMovimiento::query()->lockForUpdate()->find($movimientoId);
            if ($m === null || $m->reversion()->exists()) {
                return;
            }
            $s = DB::table('movimientos_socios')->where('caja_movimiento_id', $m->id)->first();
            if ($s !== null && (int) $s->cuenta_contrapartida_id === Contabilidad::cuenta('deudas_socios')) {
                self::exigirDeuda((int) $s->socio_id, Dinero::normalizar($m->getRawOriginal('importe')), 'Esa plata ya se le devolvió al socio: primero anulá esa devolución.');
            }
            Caja::revertir($m, $motivo, $u);
        });
    }

    /**
     * Lo que el negocio le debe a cada socio (sin los que están en cero).
     *
     * @return array<int, string> socio_id => importe
     */
    public static function deudas(): array
    {
        if (! PersonalHoras::migrada() || ! Etapa1Tesoreria::migrada()) {
            return [];
        }

        return DB::table('movimientos_socios as s')->join('caja_movimientos as m', 'm.id', '=', 's.caja_movimiento_id')
            ->where('s.cuenta_contrapartida_id', Contabilidad::cuenta('deudas_socios'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('caja_movimientos as r')->whereColumn('r.revierte_id', 'm.id'))
            ->groupBy('s.socio_id')->selectRaw('s.socio_id, SUM(m.importe * m.sentido) AS saldo')->pluck('saldo', 'socio_id')
            ->map(fn ($v) => Dinero::normalizar((string) $v))->reject(fn (string $v) => Dinero::comparar($v, '0') === 0)->all();
    }

    /** Por qué un movimiento de caja no se anula suelto (es parte de un apartado o de un pago de personal), o null. */
    public static function bloqueo(CajaMovimiento $m): ?string
    {
        if (! PersonalHoras::migrada()) {
            return null;
        }

        return match (true) {
            $m->operacion !== null && DB::table('modulo_apartados')->where('operacion', $m->operacion)->exists() => 'Es plata apartada para módulos: se deshace desde «Repuestos por reponer».',
            DB::table('costos_laborales')->where('bolsillo_movimiento_id', $m->id)->exists() => 'Es el pago de un costo laboral que puso un socio: se anula desde Personal.',
            $m->tipo === 'aporte' && self::yaDevuelto($m) => 'Esa plata ya se le devolvió al socio: primero anulá esa devolución.',
            default => null,
        };
    }

    /** ¿Es plata a devolver y lo que se le debe hoy al socio es menos que eso? Anularla dejaría al socio debiendo. */
    private static function yaDevuelto(CajaMovimiento $m): bool
    {
        $s = DB::table('movimientos_socios')->where('caja_movimiento_id', $m->id)->first();

        return $s !== null && (int) $s->cuenta_contrapartida_id === Contabilidad::cuenta('deudas_socios')
            && Dinero::comparar(Dinero::normalizar($m->getRawOriginal('importe')), self::deudas()[(int) $s->socio_id] ?? '0.00') > 0;
    }

    /**
     * Socios activos para elegir quién puso la plata; primero, quien está usando el sistema si figura como socio.
     *
     * @return list<array{valor: string, texto: string}>
     */
    public static function socios(User $u): array
    {
        if (! Etapa1Tesoreria::migrada()) {
            return [];
        }
        $propio = mb_strtolower(trim($u->name));

        return Socio::query()->where('activo', true)->orderBy('nombre')->get()
            ->sortByDesc(fn (Socio $s) => mb_strtolower(trim($s->nombre)) === $propio)->map(fn (Socio $s) => ['valor' => (string) $s->id, 'texto' => $s->nombre])->values()->all();
    }

    /** La cuenta tiene que ser en pesos y no la interna. */
    public static function exigirPesos(int $cuentaId, string $campo): CuentaFinanciera
    {
        $c = CuentaFinanciera::query()->where('activa', true)->find($cuentaId);
        if ($c === null) {
            throw ValidationException::withMessages([$campo => 'Elegí una cuenta activa.']);
        }
        if (Cuentas::monedaDe($c) !== Divisas::PRINCIPAL) {
            throw ValidationException::withMessages([$campo => 'Elegí una cuenta en pesos.']);
        }

        return $c;
    }

    /** Bloquea al socio y controla que se le deba al menos ese importe. */
    private static function exigirDeuda(int $socioId, string $importe, ?string $mensaje = null): Socio
    {
        $socio = Socio::query()->lockForUpdate()->find($socioId) ?? throw ValidationException::withMessages(['socio_id' => 'Elegí un socio.']);
        $debe = self::deudas()[$socioId] ?? '0.00';
        if (Dinero::comparar($importe, $debe) > 0) {
            throw ValidationException::withMessages(['importe' => $mensaje ?? "A {$socio->nombre} se le deben ".Dinero::formatear($debe).': no se puede devolver más.']);
        }

        return $socio;
    }

    private static function contrapartida(string $modo): int
    {
        return Contabilidad::cuenta(self::MODOS[$modo] ?? throw ValidationException::withMessages(['modo' => 'Elegí si es un aporte o plata a devolver.']));
    }
}
