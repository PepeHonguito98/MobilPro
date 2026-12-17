<?php

namespace App\Support\Finanzas;

use App\Models\CostoLaboral;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\Personal;
use App\Models\PersonalHora;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\PersonalHoras;
use App\Support\Tesoreria\Bolsillo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Horas trabajadas de los empleados, cargadas a mano, y su pago.
 *
 * Cada carga guarda el precio por hora de ese momento: un aumento vale para las horas nuevas. Pagar registra un costo
 * laboral (que es un gasto en «Sueldos y cargas») por las horas elegidas de una persona en un mes, desde una cuenta o con
 * plata que puso un socio (Bolsillo). Anular ese costo deja las horas otra vez sin pagar.
 */
final class HorasPersonal
{
    private const CATEGORIA = 'Sueldos y cargas';

    /** @param  array{personal_id?: mixed, fecha?: mixed, horas?: mixed, nota?: mixed}  $d */
    public static function cargar(array $d, User $u): PersonalHora
    {
        PersonalHoras::exigir();

        return DB::transaction(function () use ($d, $u) {
            // La ficha bloqueada: dos cargas a la vez no superan juntas las horas del día.
            $p = Personal::query()->where('activo', true)->lockForUpdate()->find((int) ($d['personal_id'] ?? 0))
                ?? throw ValidationException::withMessages(['personal_id' => 'Elegí una persona activa.']);
            if ($p->tipo !== 'empleado') {
                throw ValidationException::withMessages(['personal_id' => 'Las horas se cargan para empleados: un socio tiene sueldo asignado.']);
            }
            if ($p->getRawOriginal('precio_hora') === null) {
                throw ValidationException::withMessages(['personal_id' => "Cargá primero el precio por hora de {$p->nombre}."]);
            }
            $precio = Dinero::normalizar($p->getRawOriginal('precio_hora'));
            $datos = self::validar($d, $p->id, null);

            return PersonalHora::create($datos + ['personal_id' => $p->id, 'precio_hora' => $precio, 'importe' => Dinero::multiplicar($datos['horas'], $precio), 'user_id' => $u->id]);
        });
    }

    /**
     * Corrige la fecha, las horas o la nota de una carga sin pagar. El precio sigue siendo el de cuando se cargó.
     *
     * @param  array{fecha?: mixed, horas?: mixed, nota?: mixed, precio_hora?: mixed}  $d
     * @param  bool  $conPrecio  MODO AVATAR: admite corregir también el precio
     */
    public static function corregir(PersonalHora $hora, array $d, bool $conPrecio = false): PersonalHora
    {
        return DB::transaction(function () use ($hora, $d, $conPrecio) {
            Personal::query()->whereKey($hora->personal_id)->lockForUpdate()->first(['id']);
            $h = self::sinPagar($hora);
            $datos = self::validar($d, $h->personal_id, $h->id);
            $precio = Dinero::normalizar($h->getRawOriginal('precio_hora'));
            if ($conPrecio && filled($d['precio_hora'] ?? null)) {
                $precio = Dinero::desdeEntrada($d['precio_hora']) ?? '0.00';
                if (! Dinero::esPositivo($precio)) {
                    throw ValidationException::withMessages(['precio_hora' => 'Escribí un precio mayor que cero.']);
                }
            }
            $h->update($datos + ['precio_hora' => $precio, 'importe' => Dinero::multiplicar($datos['horas'], $precio)]);

            return $h;
        });
    }

    /** Quita una carga sin pagar (queda anulada). */
    public static function anular(PersonalHora $hora, User $u): void
    {
        DB::transaction(fn () => self::sinPagar($hora)->update(['anulado_at' => now(), 'anulado_por' => $u->id]));
    }

    /**
     * Paga las horas elegidas: de una sola persona y un solo mes.
     *
     * @param  list<int>  $ids
     * @param  array{origen?: ?string, cuenta_origen_id?: int|string|null, socio_id?: int|string|null, modo?: ?string}  $plata  origen: cuenta | bolsillo
     */
    public static function pagar(array $ids, array $plata, User $u): CostoLaboral
    {
        PersonalHoras::exigir();
        $ids = array_values(array_unique($ids));

        return DB::transaction(function () use ($ids, $plata, $u) {
            $horas = PersonalHora::query()->with('persona')->whereIn('id', $ids)->whereNull('anulado_at')->whereNull('costo_laboral_id')->orderBy('id')->lockForUpdate()->get();
            if ($horas->isEmpty() || $horas->count() !== count($ids)) {
                throw ValidationException::withMessages(['ids' => 'Algunas de esas horas ya se pagaron o se quitaron: actualizá la página.']);
            }
            if ($horas->pluck('personal_id')->unique()->count() > 1) {
                throw ValidationException::withMessages(['ids' => 'Pagá las horas de una persona por vez.']);
            }
            $periodos = $horas->map(fn (PersonalHora $h) => substr((string) $h->fecha, 0, 7))->unique();
            if ($periodos->count() > 1) {
                throw ValidationException::withMessages(['ids' => 'Pagá las horas de un mes por vez.']);
            }
            $persona = $horas->first()->persona;
            $importe = self::suma($horas, 'importe');
            $categoria = GastoCategoria::query()->where('nombre', self::CATEGORIA)->where('activo', true)->value('id')
                ?? throw ValidationException::withMessages(['ids' => 'Falta la categoría de gasto «'.self::CATEGORIA.'» (o está desactivada).']);

            $movimiento = null;
            if (($plata['origen'] ?? null) === 'bolsillo') {
                $cuenta = Bolsillo::interna($u);
                $movimiento = Bolsillo::poner((int) ($plata['socio_id'] ?? 0), (string) ($plata['modo'] ?? ''), $cuenta->id, $importe, "Horas de {$persona->nombre} pagadas de su bolsillo", $u);
            } else {
                $cuenta = Bolsillo::exigirPesos((int) ($plata['cuenta_origen_id'] ?? 0), 'cuenta_origen_id');
            }
            $costo = CostoLaboralGestion::registrar([
                'personal_id' => $persona->id, 'periodo' => $periodos->first(), 'concepto' => 'Horas trabajadas ('.self::texto(self::suma($horas, 'horas')).' h)',
                'importe' => $importe, 'categoria_id' => $categoria, 'medio' => $cuenta->medio, 'cuenta_financiera_id' => $cuenta->id,
                'bolsillo_movimiento_id' => $movimiento?->id,
            ], $u, true);
            PersonalHora::query()->whereIn('id', $horas->pluck('id'))->update(['costo_laboral_id' => $costo->id]);
            RegistroActividad::registrar('sistema', 'horas_pagadas', 'info', "Horas de {$persona->nombre} pagadas: ".Dinero::formatear($importe), ['usuario' => $u, 'solo_admin' => true]);

            return $costo;
        });
    }

    /**
     * Horas para la pantalla: las sin pagar y las últimas pagadas.
     *
     * @return array{pendientes: list<array<string, mixed>>, pagadas: list<array<string, mixed>>}
     */
    public static function paraMostrar(): array
    {
        if (! PersonalHoras::migrada()) {
            return ['pendientes' => [], 'pagadas' => []];
        }
        $q = PersonalHora::query()->with('persona:id,nombre')->whereNull('anulado_at');
        $fila = fn (PersonalHora $h) => [
            'id' => $h->id, 'personal_id' => $h->personal_id, 'persona' => $h->persona?->nombre, 'fecha' => substr((string) $h->fecha, 0, 10), 'periodo' => substr((string) $h->fecha, 0, 7),
            'horas' => self::texto(Dinero::normalizar($h->getRawOriginal('horas'))), 'precio_hora' => Dinero::normalizar($h->getRawOriginal('precio_hora')),
            'importe' => Dinero::normalizar($h->getRawOriginal('importe')), 'nota' => $h->nota, 'costo_id' => $h->costo_laboral_id,
        ];

        return [
            'pendientes' => (clone $q)->whereNull('costo_laboral_id')->orderBy('fecha')->orderBy('id')->get()->map($fila)->values()->all(),
            'pagadas' => (clone $q)->whereNotNull('costo_laboral_id')->orderByDesc('fecha')->orderByDesc('id')->limit(50)->get()->map($fila)->values()->all(),
        ];
    }

    /** ¿Con este gasto se pagaron horas (o lo puso un socio de su bolsillo) y el pago sigue vigente? */
    public static function pagadasCon(Gasto $g): bool
    {
        return PersonalHoras::migrada() && CostoLaboral::query()->where('gasto_id', $g->id)->whereNull('anulado_at')
            ->where(fn ($q) => $q->whereNotNull('bolsillo_movimiento_id')
                ->orWhereExists(fn ($x) => $x->selectRaw('1')->from('personal_horas')->whereColumn('personal_horas.costo_laboral_id', 'costos_laborales.id')))
            ->exists();
    }

    /** «8.50» → «8,5» */
    public static function texto(string $horas): string
    {
        return str_replace('.', ',', rtrim(rtrim($horas, '0'), '.'));
    }

    /** @param  iterable<PersonalHora>  $horas */
    private static function suma(iterable $horas, string $campo): string
    {
        $suma = '0.00';
        foreach ($horas as $h) {
            $suma = Dinero::sumar($suma, Dinero::normalizar($h->getRawOriginal($campo)));
        }

        return $suma;
    }

    private static function sinPagar(PersonalHora $hora): PersonalHora
    {
        $h = PersonalHora::query()->lockForUpdate()->findOrFail($hora->id);
        if ($h->anulado_at !== null) {
            throw ValidationException::withMessages(['horas' => 'Esas horas ya se quitaron.']);
        }
        if ($h->costo_laboral_id !== null) {
            throw ValidationException::withMessages(['horas' => 'Esas horas ya se pagaron: anulá el pago para corregirlas.']);
        }

        return $h;
    }

    /** @return array{fecha: string, horas: string, nota: ?string} */
    private static function validar(array $d, int $personaId, ?int $propia): array
    {
        $v = validator($d, ['fecha' => ['required', 'date_format:Y-m-d'], 'nota' => ['nullable', 'string', 'max:255']],
            ['fecha.required' => 'Elegí el día.', 'fecha.date_format' => 'Elegí el día.'])->validate();
        if (Carbon::parse($v['fecha'], CuentaCorriente::ZONA)->gt(now(CuentaCorriente::ZONA))) {
            throw ValidationException::withMessages(['fecha' => 'El día no puede ser futuro.']);
        }
        $horas = Dinero::desdeEntrada($d['horas'] ?? null);
        if ($horas === null || ! Dinero::esPositivo($horas)) {
            throw ValidationException::withMessages(['horas' => 'Escribí las horas, por ejemplo 8 o 7,5.']);
        }
        $delDia = PersonalHora::query()->where('personal_id', $personaId)->whereDate('fecha', $v['fecha'])->whereNull('anulado_at')
            ->when($propia !== null, fn ($q) => $q->whereKeyNot($propia))->sum('horas');
        if (Dinero::comparar(Dinero::sumar($horas, Dinero::normalizar((string) $delDia)), '24') > 0) {
            throw ValidationException::withMessages(['horas' => 'Ese día quedaría con más de 24 horas.']);
        }
        $nota = trim((string) ($v['nota'] ?? ''));

        return ['fecha' => $v['fecha'], 'horas' => $horas, 'nota' => $nota === '' ? null : $nota];
    }
}
