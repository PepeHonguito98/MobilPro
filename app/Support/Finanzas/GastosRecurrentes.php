<?php

namespace App\Support\Finanzas;

use App\Models\Gasto;
use App\Models\GastoRecurrente;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa2Compras;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gastos recurrentes (plan maestro económico, etapa 2). Una plantilla recuerda qué gasto toca y
 * cuándo; el gasto real se confirma a mano (importe, medio y fecha) y recién ahí se registra por el
 * circuito normal de gastos. Nada se genera solo ni se inventa un importe.
 */
final class GastosRecurrentes
{
    /** @param array<string, mixed> $d */
    public static function crear(array $d, User $u): GastoRecurrente
    {
        self::exigir();
        $v = validator($d, [
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'categoria_id' => ['required', 'integer', Rule::exists('gasto_categorias', 'id')->where('activo', true)],
            'proveedor_id' => ['nullable', 'integer', Rule::exists('proveedores', 'id')],
            'importe' => ['nullable', 'numeric', 'gt:0'],
            'medio' => ['nullable', 'string'],
            'periodicidad' => ['required', Rule::in(array_keys(GastoRecurrente::PERIODICIDADES))],
            'proxima_fecha' => ['required', 'date_format:Y-m-d'],
        ])->validate();
        if (($v['medio'] ?? null) !== null && $v['medio'] !== '') {
            Caja::exigirMedio($v['medio']);
        }

        return GastoRecurrente::create([
            'descripcion' => trim($v['descripcion']), 'categoria_id' => $v['categoria_id'], 'proveedor_id' => $v['proveedor_id'] ?? null,
            'importe' => isset($v['importe']) ? Dinero::normalizar((string) $v['importe']) : null, 'medio' => ($v['medio'] ?? '') ?: null,
            'periodicidad' => $v['periodicidad'], 'proxima_fecha' => $v['proxima_fecha'], 'activo' => true, 'creado_por' => $u->id,
        ]);
    }

    public static function activar(GastoRecurrente $g, bool $activo): void
    {
        $g->update(['activo' => $activo]);
    }

    /** Siguiente fecha según la periodicidad; los meses cortos no corren el día (31 → fin de mes). */
    public static function siguiente(string $fecha, string $periodicidad): string
    {
        $f = CarbonImmutable::parse($fecha);

        $siguiente = match ($periodicidad) {
            'semanal' => $f->addWeek(),
            'mensual' => $f->addMonthNoOverflow(),
            'bimestral' => $f->addMonthsNoOverflow(2),
            'trimestral' => $f->addMonthsNoOverflow(3),
            default => $f->addYearNoOverflow(),
        };

        return $siguiente->format('Y-m-d');
    }

    /** Las plantillas activas que ya tocan (hasta hoy, o hasta N días si se pasa). */
    public static function pendientes(int $diasAdelante = 0)
    {
        if (! Etapa2Compras::migrada()) {
            return collect();
        }
        $hasta = now(CuentaCorriente::ZONA)->addDays($diasAdelante)->format('Y-m-d');

        return GastoRecurrente::query()->with(['categoria:id,nombre', 'proveedor:id,nombre'])->where('activo', true)->where('proxima_fecha', '<=', $hasta)->orderBy('proxima_fecha')->get();
    }

    /**
     * Registra el gasto de la plantilla (importe y medio confirmados) y adelanta la próxima fecha.
     * Con «omitir» solo adelanta la fecha, sin registrar nada.
     *
     * @param  array{importe?: ?string, medio?: ?string, fecha?: mixed, omitir?: bool}  $d
     */
    public static function registrar(GastoRecurrente $g, array $d, User $u): ?Gasto
    {
        return DB::transaction(function () use ($g, $d, $u) {
            $g = GastoRecurrente::query()->lockForUpdate()->findOrFail($g->id);
            if (! $g->activo) {
                throw ValidationException::withMessages(['importe' => 'La plantilla está pausada.']);
            }
            $gasto = null;
            if (empty($d['omitir'])) {
                $importe = Dinero::normalizar((string) ($d['importe'] ?? $g->getRawOriginal('importe') ?? '0'));
                $gasto = Tesoreria::gasto([
                    'categoria_id' => $g->categoria_id, 'proveedor_id' => $g->proveedor_id, 'descripcion' => $g->descripcion, 'importe' => $importe,
                    'medio' => $d['medio'] ?? $g->medio, 'fecha' => $d['fecha'] ?? null,
                ], null, $u);
            }
            $g->update(['proxima_fecha' => self::siguiente($g->proxima_fecha->format('Y-m-d'), $g->periodicidad),
                'ultimo_gasto_id' => $gasto?->id ?? $g->ultimo_gasto_id, 'ultima_fecha' => $gasto ? now(CuentaCorriente::ZONA)->format('Y-m-d') : $g->ultima_fecha]);

            return $gasto;
        });
    }

    private static function exigir(): void
    {
        if (! Etapa2Compras::migrada()) {
            throw ValidationException::withMessages(['descripcion' => 'Esta base todavía no tiene los gastos recurrentes preparados.']);
        }
    }
}
