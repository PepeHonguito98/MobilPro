<?php

namespace App\Support\Finanzas;

use App\Models\Divisa;
use App\Models\DivisaCotizacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Divisas as EsquemaDivisas;
use App\Support\Esquema\DivisasDinero;
use App\Support\Esquema\ProveedoresMoneda;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Divisas y su valor en pesos argentinos (moneda principal, fija). Cada valor nuevo se agrega al historial con fecha y
 * usuario; el actual es el de fecha más reciente (y, en la misma fecha, el último cargado). Las divisas no se borran:
 * se desactivan. El dinero en divisa (cuentas, movimientos y gastos) guarda la cotización que se usó en cada movimiento:
 * se propone la actual y se puede corregir.
 */
final class Divisas
{
    /** La moneda principal: no se carga como divisa. */
    public const PRINCIPAL = 'ARS';

    /** Valores del historial que se envían por divisa. */
    private const HISTORIAL = 20;

    /**
     * @return list<array{id: int, codigo: string, nombre: string, simbolo: string|null, activa: bool,
     *     actual: array{id: int, valor: string, vigente_desde: string, usuario: string|null, nota: string|null}|null,
     *     historial: list<array{id: int, valor: string, vigente_desde: string, usuario: string|null, nota: string|null}>}>
     */
    public static function listar(): array
    {
        if (! EsquemaDivisas::migrada()) {
            return [];
        }

        return Divisa::query()->with(['cotizaciones' => fn ($q) => $q->with('usuario:id,name')])->orderByDesc('activa')->orderBy('codigo')->get()
            ->map(function (Divisa $d) {
                $historial = $d->cotizaciones->take(self::HISTORIAL)->map(fn (DivisaCotizacion $c) => [
                    'id' => $c->id, 'valor' => Dinero::normalizar($c->getRawOriginal('valor')), 'vigente_desde' => $c->vigente_desde->toDateString(),
                    'usuario' => $c->usuario?->name, 'nota' => $c->nota,
                ])->values()->all();

                return [
                    'id' => $d->id, 'codigo' => $d->codigo, 'nombre' => $d->nombre, 'simbolo' => $d->simbolo, 'activa' => $d->activa,
                    'actual' => $historial[0] ?? null, 'historial' => $historial,
                ];
            })->values()->all();
    }

    /** @param array{codigo?: mixed, nombre?: mixed, simbolo?: mixed, valor?: mixed} $datos */
    public static function crear(array $datos, User $u): Divisa
    {
        self::exigirEsquema();
        $d = self::validar($datos);
        $valor = trim((string) ($datos['valor'] ?? '')) === '' ? null : self::valor($datos['valor']);

        return DB::transaction(function () use ($d, $valor, $u) {
            $divisa = Divisa::create($d + ['activa' => true]);
            if ($valor !== null) {
                self::guardarValor($divisa, $valor, now(CuentaCorriente::ZONA)->toDateString(), null, $u);
            }
            self::registrar('divisa_creada', "Divisa {$divisa->codigo} «{$divisa->nombre}» creada".($valor !== null ? " (\$ {$valor})" : ''), $u);

            return $divisa;
        });
    }

    /** @param array{codigo?: mixed, nombre?: mixed, simbolo?: mixed, activa?: mixed} $datos */
    public static function actualizar(Divisa $divisa, array $datos, User $u): void
    {
        self::exigirEsquema();
        $d = self::validar($datos, $divisa);
        if ($d['codigo'] !== $divisa->codigo && $divisa->cotizaciones()->exists()) {
            throw ValidationException::withMessages(['codigo' => 'El código no se cambia cuando la divisa ya tiene valores cargados.']);
        }
        if ($d['codigo'] !== $divisa->codigo && ($uso = self::enUso($divisa->codigo))) {
            throw ValidationException::withMessages(['codigo' => "El código no se cambia: {$uso}."]);
        }
        $activa = filter_var($datos['activa'] ?? $divisa->activa, FILTER_VALIDATE_BOOLEAN);
        $divisa->update($d + ['activa' => $activa]);
        self::registrar('divisa_modificada', "Divisa {$divisa->codigo} «{$divisa->nombre}»".($activa ? '' : ' (desactivada)'), $u);
    }

    /** Agrega un valor al historial: el anterior se conserva. */
    public static function cotizar(Divisa $divisa, mixed $valor, mixed $fecha, ?string $nota, User $u): DivisaCotizacion
    {
        self::exigirEsquema();
        $importe = self::valor($valor);
        $dia = self::fecha($fecha);
        $nota = trim((string) $nota) === '' ? null : mb_substr(trim((string) $nota), 0, 255);

        return DB::transaction(function () use ($divisa, $importe, $dia, $nota, $u) {
            $d = Divisa::query()->lockForUpdate()->findOrFail($divisa->id);
            $c = self::guardarValor($d, $importe, $dia, $nota, $u);
            self::registrar('divisa_valor', "{$d->codigo}: \$ {$importe} desde {$dia}", $u);

            return $c;
        });
    }

    /**
     * Divisas activas con su valor actual, para elegir la moneda de una cuenta y proponer la cotización.
     *
     * @return list<array{codigo: string, nombre: string, simbolo: string|null, valor: string|null}>
     */
    public static function opciones(): array
    {
        if (! EsquemaDivisas::migrada()) {
            return [];
        }

        return Divisa::query()->where('activa', true)->orderBy('codigo')->get()
            ->map(fn (Divisa $d) => ['codigo' => $d->codigo, 'nombre' => $d->nombre, 'simbolo' => $d->simbolo, 'valor' => self::valorActual($d)])
            ->values()->all();
    }

    /** ¿Es una divisa cargada y activa? */
    public static function activa(string $codigo): bool
    {
        return EsquemaDivisas::migrada() && Divisa::query()->where('codigo', $codigo)->where('activa', true)->exists();
    }

    /** Qué registros usan la divisa (cuentas, movimientos de caja o proveedores), o null: sin ella quedarían sin valor en pesos. */
    public static function enUso(string $codigo): ?string
    {
        return match (true) {
            DivisasDinero::migrada() && DB::table('cuentas_financieras')->where('moneda', $codigo)->exists() => "hay cuentas en {$codigo}",
            DivisasDinero::migrada() && DB::table('caja_movimientos')->where('moneda', $codigo)->exists() => "hay movimientos de caja en {$codigo}",
            ProveedoresMoneda::migrada() && DB::table('proveedores')->where('moneda', $codigo)->exists() => "hay proveedores con precios en {$codigo}",
            default => null,
        };
    }

    /** Valor actual en pesos de una divisa (o null si no tiene ninguno). */
    public static function valorActual(Divisa $divisa): ?string
    {
        $c = $divisa->cotizaciones()->first();

        return $c ? Dinero::normalizar($c->getRawOriginal('valor')) : null;
    }

    /**
     * Valor actual en pesos de cada divisa con valor cargado, también de las desactivadas (pueden tener saldo).
     *
     * @return array<string, string> código => pesos por unidad
     */
    public static function valores(): array
    {
        return ! EsquemaDivisas::migrada() ? [] : Divisa::query()->get()
            ->mapWithKeys(fn (Divisa $d) => [$d->codigo => self::valorActual($d)])->filter()->all();
    }

    private static function guardarValor(Divisa $d, string $valor, string $dia, ?string $nota, User $u): DivisaCotizacion
    {
        return DivisaCotizacion::create(['divisa_id' => $d->id, 'valor' => $valor, 'vigente_desde' => $dia, 'registrada_por' => $u->id, 'nota' => $nota]);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{codigo: string, nombre: string, simbolo: string|null}
     */
    private static function validar(array $datos, ?Divisa $actual = null): array
    {
        $limpio = [
            'codigo' => mb_strtoupper(trim((string) ($datos['codigo'] ?? ''))),
            'nombre' => preg_replace('/\s+/u', ' ', trim((string) ($datos['nombre'] ?? ''))),
            'simbolo' => trim((string) ($datos['simbolo'] ?? '')) === '' ? null : trim((string) $datos['simbolo']),
        ];
        validator($limpio, [
            'codigo' => ['required', 'regex:/^[A-Z]{3,5}$/', Rule::notIn([self::PRINCIPAL]), Rule::unique('divisas', 'codigo')->ignore($actual?->id)],
            'nombre' => ['required', 'string', 'min:2', 'max:60', Rule::unique('divisas', 'nombre')->ignore($actual?->id)],
            'simbolo' => ['nullable', 'string', 'max:6'],
        ], [
            'codigo.required' => 'Indicá el código (por ejemplo USD).',
            'codigo.regex' => 'El código son de 3 a 5 letras (por ejemplo USD o USDT).',
            'codigo.not_in' => 'El peso argentino es la moneda principal: no se carga como divisa.',
            'codigo.unique' => 'Ya existe una divisa con ese código.',
            'nombre.required' => 'Indicá el nombre.',
            'nombre.unique' => 'Ya existe una divisa con ese nombre.',
            'nombre.min' => 'El nombre es muy corto.',
            'nombre.max' => 'El nombre admite hasta 60 caracteres.',
            'simbolo.max' => 'El símbolo admite hasta 6 caracteres.',
        ])->validate();

        return $limpio;
    }

    private static function valor(mixed $valor): string
    {
        $importe = Dinero::desdeEntrada($valor); // «1250», «1250,5» o «1250.50» (como soloImporte en la pantalla)
        if ($importe === null || ! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['valor' => 'Indicá cuántos pesos vale 1 unidad (mayor que cero, hasta 2 decimales).']);
        }

        return $importe;
    }

    private static function fecha(mixed $fecha): string
    {
        $texto = trim((string) $fecha);
        if ($texto === '') {
            return now(CuentaCorriente::ZONA)->toDateString();
        }
        validator(['vigente_desde' => $texto], ['vigente_desde' => ['date_format:Y-m-d', 'before_or_equal:'.now(CuentaCorriente::ZONA)->toDateString()]], [
            'vigente_desde.date_format' => 'La fecha no es válida.',
            'vigente_desde.before_or_equal' => 'La fecha no puede ser posterior a hoy.',
        ])->validate();

        return $texto;
    }

    private static function exigirEsquema(): void
    {
        if (! EsquemaDivisas::migrada()) {
            throw ValidationException::withMessages(['codigo' => 'Esta base todavía no tiene divisas.']);
        }
    }

    private static function registrar(string $accion, string $texto, User $u): void
    {
        RegistroActividad::registrar('sistema', $accion, 'info', $texto, ['usuario' => $u, 'solo_admin' => true]);
    }
}
