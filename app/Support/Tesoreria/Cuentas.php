<?php

namespace App\Support\Tesoreria;

use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\EntidadFinanciera;
use App\Models\MedioPago;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\CuentasAliasCbu;
use App\Support\Esquema\CuentasColor;
use App\Support\Esquema\DivisasDinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Divisas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Entidades y cuentas financieras (plan maestro económico, etapa 1; contabilidad de gestión).
 *
 * Todo es configurable y nada viene precargado: ni bancos, ni cuentas, ni saldos. Cada cuenta
 * financiera tiene su cuenta contable propia (hija de «Caja y bancos», código 1.1.NN). Un medio
 * de pago puede tener una cuenta por defecto; sin ella, el movimiento queda «sin asignar» y se
 * contabiliza como hasta ahora, en la cuenta del medio.
 */
final class Cuentas
{
    /** tipo => [texto, medio de pago con el que opera por defecto] */
    /** Paleta para las cuentas sin color elegido (se asigna por orden) y para elegir en el formulario. */
    public const PALETA = ['#22c55e', '#f97316', '#0ea5e9', '#a855f7', '#e11d48', '#14b8a6', '#eab308', '#1d4ed8', '#84cc16', '#ec4899', '#64748b', '#06b6d4'];

    /** Color de los movimientos sin cuenta asignada (anteriores a las cuentas). */
    public const COLOR_SIN_CUENTA = '#9ca3af';

    public const TIPOS = [
        'efectivo' => ['texto' => 'Caja física', 'medio' => 'efectivo'],
        'banco' => ['texto' => 'Cuenta bancaria', 'medio' => 'transferencia'],
        'billetera' => ['texto' => 'Billetera virtual', 'medio' => 'transferencia'],
        'procesador' => ['texto' => 'Procesador de pagos (tarjetas a acreditar)', 'medio' => 'tarjeta'],
    ];

    /** @return array<string, mixed> */
    private static function validar(array $d, ?CuentaFinanciera $actual = null, bool $sistema = false): array
    {
        // Alias y CBU: se aceptan con espacios o guiones al pegarlos; se guardan limpios.
        foreach (['alias' => '/\s+/', 'cbu' => '/[\s-]+/'] as $campo => $sobra) {
            if (isset($d[$campo]) && is_string($d[$campo])) {
                $d[$campo] = preg_replace($sobra, '', $d[$campo]) ?: null;
            }
        }
        $v = validator($d, [
            'alias' => ['nullable', 'string', 'regex:/^[A-Za-z0-9.\-]{6,20}$/'],
            'cbu' => ['nullable', 'string', 'regex:/^\d{22}$/'],
            'titular' => ['nullable', 'string', 'max:120'],
            'nombre' => ['required', 'string', 'min:2', 'max:80', Rule::unique('cuentas_financieras', 'nombre')->ignore($actual?->id)],
            'tipo' => ['required', Rule::in($sistema ? [...array_keys(self::TIPOS), CuentaDesconocida::TIPO] : array_keys(self::TIPOS))],
            'entidad_id' => ['nullable', 'integer', Rule::exists('entidades_financieras', 'id')],
            'medio' => ['nullable', 'string'],
            'identificador' => ['nullable', 'string', 'max:80'],
            'orden' => ['nullable', 'integer', 'between:0,9999'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'moneda' => ['nullable', 'string', function (string $campo, mixed $valor, \Closure $falla) {
                if ($valor !== null && $valor !== Divisas::PRINCIPAL && ! (DivisasDinero::migrada() && Divisas::activa((string) $valor))) {
                    $falla('Elegí pesos o una divisa activa.');
                }
            }],
        ], [
            'color.regex' => 'Elegí un color válido.',
            'nombre.unique' => 'Ya existe una cuenta con ese nombre.',
            'alias.regex' => 'El alias tiene de 6 a 20 caracteres: letras, números, puntos o guiones.',
            'cbu.regex' => 'El CBU o CVU tiene 22 números.',
        ]);

        return $v->validate();
    }

    public static function crearEntidad(array $d, User $u): EntidadFinanciera
    {
        self::exigir();
        $datos = validator($d, [
            'nombre' => ['required', 'string', 'min:2', 'max:80', Rule::unique('entidades_financieras', 'nombre')],
            'tipo' => ['required', Rule::in(array_keys(EntidadFinanciera::TIPOS))],
        ], ['nombre.unique' => 'Ya existe una entidad con ese nombre.'])->validate();
        $e = EntidadFinanciera::create(['nombre' => trim($datos['nombre']), 'tipo' => $datos['tipo'], 'activa' => true]);
        self::registrar('entidad_financiera_creada', "Entidad financiera «{$e->nombre}» creada", $u);

        return $e;
    }

    public static function actualizarEntidad(EntidadFinanciera $e, array $d, User $u): EntidadFinanciera
    {
        $datos = validator($d, [
            'nombre' => ['required', 'string', 'min:2', 'max:80', Rule::unique('entidades_financieras', 'nombre')->ignore($e->id)],
            'tipo' => ['required', Rule::in(array_keys(EntidadFinanciera::TIPOS))],
            'activa' => ['required', 'boolean'],
        ], ['nombre.unique' => 'Ya existe una entidad con ese nombre.'])->validate();
        $e->update(['nombre' => trim($datos['nombre']), 'tipo' => $datos['tipo'], 'activa' => (bool) $datos['activa']]);
        self::registrar('entidad_financiera_modificada', "Entidad financiera «{$e->nombre}» modificada", $u);

        return $e;
    }

    /** Crea la cuenta y su cuenta contable (1.1.NN) en una sola transacción. */
    /** @param  bool  $sistema  solo CuentaDesconocida: admite su tipo propio */
    public static function crearCuenta(array $d, User $u, bool $sistema = false): CuentaFinanciera
    {
        self::exigir();
        $datos = self::validar($d, null, $sistema);
        $medio = $datos['medio'] ?? (self::TIPOS[$datos['tipo']]['medio'] ?? CuentaDesconocida::MEDIO);
        self::exigirMedio($medio);
        // Divisas: la cuenta puede llevarse en una divisa cargada (las del sistema siempre en pesos).
        $moneda = $sistema ? Divisas::PRINCIPAL : (string) ($datos['moneda'] ?? Divisas::PRINCIPAL);

        return DB::transaction(function () use ($datos, $medio, $u, $moneda) {
            $contable = CuentaContable::create([
                'codigo' => self::siguienteCodigo(), 'nombre' => trim($datos['nombre']), 'tipo' => 'activo',
                'imputable' => true, 'activa' => true, 'sistema' => false,
            ]);
            $c = CuentaFinanciera::create([
                'entidad_id' => $datos['entidad_id'] ?? null, 'nombre' => trim($datos['nombre']), 'tipo' => $datos['tipo'], 'medio' => $medio,
                'cuenta_contable_id' => $contable->id, 'identificador' => $datos['identificador'] ?? null, 'moneda' => $moneda,
                'activa' => true, 'orden' => (int) ($datos['orden'] ?? 0),
            ] + self::aliasCbu($datos) + self::color($datos));
            self::registrar('cuenta_financiera_creada', "Cuenta financiera «{$c->nombre}» creada (cuenta contable {$contable->codigo}".($moneda === Divisas::PRINCIPAL ? '' : ", en {$moneda}").')', $u);

            return $c;
        });
    }

    /** Nombre, entidad, identificador, orden y estado. El tipo, el medio y la cuenta contable no cambian. */
    public static function actualizarCuenta(CuentaFinanciera $c, array $d, User $u): CuentaFinanciera
    {
        $sistema = CuentaDesconocida::es($c);
        if ($sistema) {
            // Cuenta del sistema: el nombre y el estado no cambian (los cobros sin cuenta dependen de ella).
            $d['nombre'] = $c->nombre;
            $d['activa'] = true;
        }
        $datos = self::validar($d + ['tipo' => $c->tipo], $c, $sistema);
        $activa = array_key_exists('activa', $d) ? (bool) $d['activa'] : $c->activa;
        // Divisas: la moneda se cambia solo mientras la cuenta no tenga movimientos ni sea la cuenta por defecto de un medio.
        $moneda = $sistema || ! array_key_exists('moneda', $datos) || $datos['moneda'] === null ? $c->moneda : (string) $datos['moneda'];
        if ($moneda !== $c->moneda) {
            if (DB::table('caja_movimientos')->where('cuenta_financiera_id', $c->id)->exists()) {
                throw ValidationException::withMessages(['moneda' => 'La cuenta ya tiene movimientos: su moneda no se cambia.']);
            }
            if ($moneda !== Divisas::PRINCIPAL && DB::table('medio_cuenta')->where('cuenta_financiera_id', $c->id)->exists()) {
                throw ValidationException::withMessages(['moneda' => 'Es la cuenta por defecto de un medio de pago: esa cuenta va en pesos.']);
            }
        }
        if (! $activa && $c->activa) {
            $saldo = self::saldo($c->id);
            if (Dinero::comparar($saldo, '0') !== 0) {
                throw ValidationException::withMessages(['activa' => 'La cuenta tiene un saldo de '.Dinero::formatear($saldo).': transferilo o ajustalo antes de desactivarla.']);
            }
        }

        return DB::transaction(function () use ($c, $datos, $activa, $u, $moneda) {
            $c->update(['nombre' => trim($datos['nombre']), 'entidad_id' => $datos['entidad_id'] ?? null, 'identificador' => $datos['identificador'] ?? null,
                'orden' => (int) ($datos['orden'] ?? $c->orden), 'activa' => $activa, 'moneda' => $moneda] + self::aliasCbu($datos) + self::color($datos));
            CuentaContable::query()->whereKey($c->cuenta_contable_id)->update(['nombre' => $c->nombre, 'activa' => $activa]);
            self::registrar('cuenta_financiera_modificada', "Cuenta financiera «{$c->nombre}» modificada".($activa ? '' : ' (desactivada)'), $u);

            return $c;
        });
    }

    /** Cuenta por defecto de un medio de pago (null = sin cuenta por defecto). */
    public static function asignarMedio(string $medio, ?int $cuentaId, User $u): void
    {
        self::exigir();
        self::exigirMedio($medio);
        if ($cuentaId === null) {
            DB::table('medio_cuenta')->where('medio', $medio)->delete();
        } else {
            $c = CuentaFinanciera::query()->where('activa', true)->find($cuentaId);
            if ($c === null || $c->medio !== $medio) {
                throw ValidationException::withMessages(['cuenta_id' => 'Elegí una cuenta activa que opere con ese medio de pago.']);
            }
            if (self::enDivisa($c)) {
                throw ValidationException::withMessages(['cuenta_id' => "La cuenta «{$c->nombre}» es en {$c->moneda}: la cuenta por defecto de un medio va en pesos."]);
            }
            DB::table('medio_cuenta')->upsert([['medio' => $medio, 'cuenta_financiera_id' => $c->id, 'created_at' => now(), 'updated_at' => now()]], ['medio'], ['cuenta_financiera_id', 'updated_at']);
        }
        self::registrar('medio_cuenta_asignado', "Medio «{$medio}»: cuenta por defecto ".($cuentaId === null ? 'quitada' : "#{$cuentaId}"), $u);
    }

    /**
     * Cuenta de un movimiento de caja: la indicada (válida y que opere con el medio) o la que el
     * medio tenga por defecto; null si no hay ninguna (movimiento «sin asignar», como hasta ahora).
     */
    public static function resolver(?int $cuentaId, ?string $medio): ?int
    {
        if (! Etapa1Tesoreria::migrada()) {
            return null;
        }
        if ($cuentaId !== null) {
            $c = CuentaFinanciera::query()->find($cuentaId);
            if ($c === null || ! $c->activa) {
                throw ValidationException::withMessages(['cuenta_financiera_id' => 'Elegí una cuenta financiera activa.']);
            }
            if ($medio !== null && $c->medio !== $medio) {
                throw ValidationException::withMessages(['cuenta_financiera_id' => "La cuenta «{$c->nombre}» opera con otro medio de pago."]);
            }

            return $c->id;
        }
        if ($medio === null) {
            return null;
        }

        $porDefecto = DB::table('medio_cuenta as m')->join('cuentas_financieras as c', 'c.id', '=', 'm.cuenta_financiera_id')
            ->where('m.medio', $medio)->where('c.activa', true)->value('c.id');

        return $porDefecto === null ? null : (int) $porDefecto;
    }

    /** Moneda en que se lleva la cuenta: ARS o el código de su divisa. */
    public static function monedaDe(CuentaFinanciera $c): string
    {
        return self::enDivisa($c) ? (string) $c->moneda : Divisas::PRINCIPAL;
    }

    /** ¿La cuenta se lleva en una divisa (no en pesos)? */
    public static function enDivisa(CuentaFinanciera $c): bool
    {
        return DivisasDinero::migrada() && ! in_array($c->moneda, [null, '', Divisas::PRINCIPAL], true);
    }

    /**
     * Saldo del libro de caja de una cuenta (solo lo asignado a ella), hasta una fecha, en su moneda: pesos, o la
     * cantidad en la divisa si la cuenta es en divisa.
     */
    public static function saldo(int $cuentaId, ?string $hasta = null): string
    {
        $q = DB::table('caja_movimientos')->where('cuenta_financiera_id', $cuentaId);
        if (DivisasDinero::migrada() && ! in_array(CuentaFinanciera::query()->whereKey($cuentaId)->value('moneda'), [null, Divisas::PRINCIPAL], true)) {
            $q->when($hasta !== null, fn ($w) => $w->where('fecha', '<=', $hasta));

            return Dinero::normalizar((string) ($q->selectRaw('SUM(importe_moneda * sentido) AS saldo')->value('saldo') ?? '0'));
        }
        if ($hasta !== null) {
            $q->where('fecha', '<=', $hasta);
        }

        return Dinero::normalizar((string) ($q->selectRaw('SUM(importe * sentido) AS saldo')->value('saldo') ?? '0'));
    }

    /**
     * saldo() de hoy de todas las cuentas con movimientos, en una sola consulta.
     *
     * @return array<int, string>
     */
    private static function saldos(): array
    {
        $divisas = DivisasDinero::migrada();
        $enDivisa = $divisas
            ? CuentaFinanciera::query()->whereNotNull('moneda')->where('moneda', '!=', Divisas::PRINCIPAL)->pluck('id')->flip() : collect();

        return DB::table('caja_movimientos')->whereNotNull('cuenta_financiera_id')->groupBy('cuenta_financiera_id')
            ->selectRaw('cuenta_financiera_id, SUM(importe * sentido) AS pesos'.($divisas ? ', SUM(importe_moneda * sentido) AS unidades' : ''))->get()
            ->mapWithKeys(fn ($f) => [(int) $f->cuenta_financiera_id => Dinero::normalizar((string) (($enDivisa->has($f->cuenta_financiera_id) ? $f->unidades : $f->pesos) ?? '0'))])
            ->all();
    }

    /**
     * Saldo del libro de caja por cuenta CONTABLE hasta una fecha: lo asignado a una cuenta
     * financiera va a la suya; lo demás, a la cuenta de su medio (igual que en los asientos).
     *
     * @return array<int, string>
     */
    public static function saldosPorCuentaContable(string $hasta, ?string $desde = null): array
    {
        $propias = Etapa1Tesoreria::migrada()
            ? DB::table('cuentas_financieras')->pluck('cuenta_contable_id', 'id')->all()
            : [];
        $filas = DB::table('caja_movimientos')->where('fecha', '<=', $hasta)->when($desde !== null, fn ($q) => $q->where('fecha', '>=', $desde));
        $filas = Etapa1Tesoreria::migrada()
            ? $filas->selectRaw('cuenta_financiera_id, medio, SUM('.(DivisasDinero::migrada() ? 'COALESCE(importe_libro, importe)' : 'importe').' * sentido) AS saldo')
                ->groupBy('cuenta_financiera_id', 'medio')->get()
            : $filas->selectRaw('medio, SUM(importe * sentido) AS saldo')->groupBy('medio')->get();
        $porCuenta = [];
        foreach ($filas as $f) {
            $id = ($f->cuenta_financiera_id ?? null) !== null && isset($propias[$f->cuenta_financiera_id])
                ? (int) $propias[$f->cuenta_financiera_id]
                : Contabilidad::cuentaMedio($f->medio);
            $porCuenta[$id] = Dinero::sumar($porCuenta[$id] ?? '0.00', Dinero::normalizar((string) $f->saldo));
        }

        return $porCuenta;
    }

    /** @return list<array{id: int, nombre: string, tipo: string, medio: string, saldo: string, activa: bool, alias: ?string, cbu: ?string, titular: ?string}> */
    public static function listar(bool $soloActivas = false, bool $conInterna = false): array
    {
        if (! Etapa1Tesoreria::migrada()) {
            return [];
        }

        $conMovimientos = DB::table('caja_movimientos')->whereNotNull('cuenta_financiera_id')->distinct()->pluck('cuenta_financiera_id')->flip();
        $interna = Bolsillo::id();
        $delSistema = [...CuentaDesconocida::ids(), ...($interna === null ? [] : [$interna])];
        $saldos = self::saldos();

        return CuentaFinanciera::query()->with(['entidad:id,nombre', 'cuentaContable'])->when($soloActivas, fn ($q) => $q->where('activa', true))
            ->orderByDesc('activa')->orderBy('orden')->orderBy('nombre')->get()
            ->map(fn (CuentaFinanciera $c, int $i) => [
                'id' => $c->id, 'nombre' => $c->nombre, 'color' => self::colorDe($c->getAttributes()['color'] ?? null, $i),
                'color_elegido' => $c->getAttributes()['color'] ?? null, 'tipo' => $c->tipo, 'tipo_texto' => self::TIPOS[$c->tipo]['texto'] ?? 'Cuenta del sistema', 'sistema' => in_array($c->id, $delSistema, true), 'medio' => $c->medio,
                'medio_texto' => MedioPago::nombre($c->medio), 'entidad_id' => $c->entidad_id, 'entidad' => $c->entidad?->nombre, 'identificador' => $c->identificador,
                'orden' => $c->orden, 'activa' => $c->activa, 'saldo' => $saldos[$c->id] ?? '0.00', 'cuenta_contable' => $c->cuentaContable?->codigo,
                'alias' => $c->getAttributes()['alias'] ?? null, 'cbu' => $c->getAttributes()['cbu'] ?? null, 'titular' => $c->getAttributes()['titular'] ?? null,
                'moneda' => self::enDivisa($c) ? $c->moneda : Divisas::PRINCIPAL,
                'saldo_pesos_libro' => self::enDivisa($c) ? Caja::saldoDivisa($c->id)[1] : null,
                // Con movimientos, su moneda ya no se cambia.
                'con_movimientos' => isset($conMovimientos[$c->id]),
            ])
            // «Bolsillo de socios» es de paso y queda en cero: no se ofrece ni se lista, salvo que se pida (nombres de la caja).
            ->reject(fn (array $c) => ! $conInterna && $c['id'] === $interna && Dinero::comparar($c['saldo'], '0') === 0)->values()->all();
    }

    /**
     * Cuentas activas de las que puede salir un pago (gasto, pago mensual, personal o compra), con su saldo en su moneda.
     * Las del sistema no se eligen: reciben lo que no tiene cuenta.
     *
     * @return list<array{valor: string, texto: string, medio: string, moneda: string, saldo: string, color: string}>
     */
    public static function paraPago(): array
    {
        return collect(self::listar(true))->reject(fn (array $c) => $c['sistema'])
            ->map(fn (array $c) => ['valor' => (string) $c['id'], 'texto' => $c['nombre'], 'medio' => $c['medio'], 'moneda' => $c['moneda'], 'saldo' => $c['saldo'], 'color' => $c['color']])
            ->values()->all();
    }

    /**
     * Cuentas activas en pesos, con su saldo: incluye las del sistema (donde queda el efectivo sin cuenta propia) y no la
     * interna de lo que ponen los socios. Para apartar la plata de módulos, pagar horas y devolverle a un socio.
     *
     * @return list<array{valor: string, texto: string, saldo: string}>
     */
    public static function enPesos(): array
    {
        $interna = Bolsillo::id();

        return collect(self::listar(true))->filter(fn (array $c) => $c['moneda'] === Divisas::PRINCIPAL && $c['id'] !== $interna)
            ->map(fn (array $c) => ['valor' => (string) $c['id'], 'texto' => $c['nombre'], 'saldo' => $c['saldo']])->values()->all();
    }

    /**
     * Cuentas activas para elegir dónde entra un cobro (venta, entrega u otro pago), con la del medio
     * por defecto marcada. Sin saldos: la ven también quienes no acceden a Finanzas.
     *
     * Con alias, CBU y titular, para mostrarle al cliente a dónde transferir.
     *
     * @return list<array{id: int, nombre: string, medio: string, por_defecto: bool, alias: ?string, cbu: ?string, titular: ?string}>
     */
    public static function paraCobro(): array
    {
        if (! Etapa1Tesoreria::migrada()) {
            return [];
        }
        $porDefecto = DB::table('medio_cuenta')->pluck('cuenta_financiera_id', 'medio')->map(fn ($id) => (int) $id);
        $delSistema = CuentaDesconocida::ids();
        $interna = Bolsillo::id();

        // Divisas, etapa A: los cobros de ventas y órdenes todavía van en pesos (las cuentas en divisa no se ofrecen).
        return CuentaFinanciera::query()->where('activa', true)->orderBy('orden')->orderBy('nombre')->get()
            ->reject(fn (CuentaFinanciera $c) => self::enDivisa($c) || $c->id === $interna)
            ->map(fn (CuentaFinanciera $c) => ['id' => $c->id, 'nombre' => $c->nombre, 'medio' => $c->medio, 'por_defecto' => ($porDefecto[$c->medio] ?? null) === $c->id, 'sistema' => in_array($c->id, $delSistema, true),
                'alias' => $c->getAttributes()['alias'] ?? null, 'cbu' => $c->getAttributes()['cbu'] ?? null, 'titular' => $c->getAttributes()['titular'] ?? null])
            ->values()->all();
    }

    /**
     * Alias, CBU y titular para guardar: solo los que vinieron en el pedido (así activar o desactivar no los borra).
     * Nada en una base sin la migración 2026_12_29_100000.
     */
    private static function aliasCbu(array $datos): array
    {
        if (isset($datos['titular'])) {
            $datos['titular'] = trim($datos['titular']) ?: null;
        }
        $campos = CuentasAliasCbu::migrada() ? ['alias' => true, 'cbu' => true] + (CuentasAliasCbu::conTitular() ? ['titular' => true] : []) : [];

        return array_intersect_key($datos, $campos);
    }

    /** Color elegido (en minúsculas), solo en bases con la migración 2026_12_29_160000. @return array{color?: ?string} */
    private static function color(array $datos): array
    {
        return CuentasColor::migrada() && array_key_exists('color', $datos) ? ['color' => $datos['color'] ? strtolower($datos['color']) : null] : [];
    }

    /** Color de una cuenta: el elegido o el de la paleta según su posición. */
    public static function colorDe(?string $color, int $posicion): string
    {
        return $color ?: self::PALETA[$posicion % count(self::PALETA)];
    }

    private static function exigir(): void
    {
        if (! Etapa1Tesoreria::migrada()) {
            throw ValidationException::withMessages(['nombre' => 'Esta base todavía no tiene la tesorería preparada.']);
        }
    }

    private static function exigirMedio(string $medio): void
    {
        if (! in_array($medio, MedioPago::claves(), true)) {
            throw ValidationException::withMessages(['medio' => 'Elegí un medio de pago válido.']);
        }
    }

    /** Próximo código libre bajo «1.1 Caja y bancos», desde el 10 (del 01 al 09 están las de sistema). */
    private static function siguienteCodigo(): string
    {
        for ($n = 10; $n <= 99; $n++) {
            $codigo = '1.1.'.$n;
            if (! CuentaContable::query()->where('codigo', $codigo)->exists()) {
                return $codigo;
            }
        }
        throw ValidationException::withMessages(['nombre' => 'No quedan códigos libres en «Caja y bancos»: pedí ayuda para ampliar el plan de cuentas.']);
    }

    private static function registrar(string $accion, string $texto, User $u): void
    {
        RegistroActividad::registrar('sistema', $accion, 'info', $texto, ['usuario' => $u, 'solo_admin' => true]);
    }
}
