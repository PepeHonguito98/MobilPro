<?php

namespace App\Support\Finanzas;

use App\Models\CostoLaboral;
use App\Models\Gasto;
use App\Models\Personal;
use App\Models\PersonalHora;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa4Nomina;
use App\Support\Esquema\PersonalHoras;
use App\Support\Tesoreria\Bolsillo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Costo laboral de gestión (plan maestro económico, etapa 4). Registra lo que cuesta cada persona en
 * cada período con los importes que carga una persona: NO calcula sueldos, aportes, cargas, aguinaldos ni
 * ningún concepto legal, ni sugiere importes. Cada costo se paga como un gasto común (categoría y medio
 * a elección), así que caja y contabilidad no cambian de circuito. Anular un costo anula su gasto.
 */
final class CostoLaboralGestion
{
    public const TIPOS = ['empleado' => 'Empleado', 'socio' => 'Socio'];

    /** @param  array{tipo?: ?string, precio_hora?: mixed, sueldo_mensual?: mixed}  $sueldo */
    public static function crearPersona(string $nombre, ?string $puesto, ?int $userId, User $u, array $sueldo = []): Personal
    {
        self::exigir();
        $d = validator(['nombre' => $nombre, 'puesto' => $puesto, 'user_id' => $userId], [
            'nombre' => ['required', 'string', 'min:2', 'max:120', Rule::unique('personal', 'nombre')], 'puesto' => ['nullable', 'string', 'max:80'],
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id'), Rule::unique('personal', 'user_id')],
        ], ['nombre.unique' => 'Ya existe una persona con ese nombre.', 'user_id.unique' => 'Ese usuario ya tiene su ficha.'])->validate();
        $p = Personal::create(['nombre' => trim($d['nombre']), 'puesto' => $d['puesto'] ?? null, 'user_id' => $d['user_id'] ?? null, 'activo' => true] + self::sueldo($sueldo));
        RegistroActividad::registrar('sistema', 'personal_creado', 'info', "Ficha de personal «{$p->nombre}» creada", ['usuario' => $u, 'solo_admin' => true]);

        return $p;
    }

    /**
     * Corrige la ficha: nombre, puesto, usuario, si es empleado o socio y su precio por hora o sueldo. Las horas ya
     * cargadas conservan su precio.
     *
     * @param  array{nombre?: mixed, puesto?: mixed, user_id?: mixed, tipo?: ?string, precio_hora?: mixed, sueldo_mensual?: mixed}  $d
     */
    public static function actualizarPersona(Personal $p, array $d, User $u): Personal
    {
        self::exigir();
        $v = validator($d, [
            'nombre' => ['required', 'string', 'min:2', 'max:120', Rule::unique('personal', 'nombre')->ignore($p->id)], 'puesto' => ['nullable', 'string', 'max:80'],
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id'), Rule::unique('personal', 'user_id')->ignore($p->id)],
        ], ['nombre.unique' => 'Ya existe una persona con ese nombre.', 'user_id.unique' => 'Ese usuario ya tiene su ficha.'])->validate();
        $p->update(['nombre' => trim($v['nombre']), 'puesto' => $v['puesto'] ?? null, 'user_id' => $v['user_id'] ?? null] + self::sueldo($d));
        RegistroActividad::registrar('sistema', 'personal_modificado', 'info', "Ficha de personal «{$p->nombre}» modificada", ['usuario' => $u, 'solo_admin' => true]);

        return $p;
    }

    /**
     * Precio por hora (empleado) o sueldo mensual (socio); vacío = sin cargar. Nada en una base sin la migración.
     *
     * @return array{tipo?: string, precio_hora?: ?string, sueldo_mensual?: ?string}
     */
    private static function sueldo(array $d): array
    {
        if (! PersonalHoras::migrada()) {
            return [];
        }
        $tipo = (string) ($d['tipo'] ?? 'empleado');
        if (! isset(self::TIPOS[$tipo])) {
            throw ValidationException::withMessages(['tipo' => 'Elegí si es empleado o socio.']);
        }
        $campo = $tipo === 'socio' ? 'sueldo_mensual' : 'precio_hora';
        $valor = null;
        if (($d[$campo] ?? null) !== null && trim((string) $d[$campo]) !== '') {
            $valor = Dinero::desdeEntrada($d[$campo]);
            if ($valor === null || ! Dinero::esPositivo($valor)) {
                throw ValidationException::withMessages([$campo => 'Escribí un importe mayor que cero.']);
            }
        }

        // Un empleado que pasa a socio (o al revés) deja el valor que ya no usa.
        return ['tipo' => $tipo, 'precio_hora' => $tipo === 'socio' ? null : $valor, 'sueldo_mensual' => $tipo === 'socio' ? $valor : null];
    }

    public static function activar(Personal $p, bool $activo): void
    {
        $p->update(['activo' => $activo]);
    }

    /**
     * @param  array{personal_id: int, periodo: string, concepto: string, importe: string, categoria_id: int, medio: string, fecha?: mixed, observaciones?: ?string,
     *     cuenta_financiera_id?: int|string|null, importe_moneda?: ?string, cotizacion?: ?string, bolsillo_movimiento_id?: ?int}  $d
     * @param  bool  $inactiva  admite una persona desactivada (se le pagan las horas que hizo)
     */
    public static function registrar(array $d, User $u, bool $inactiva = false): CostoLaboral
    {
        self::exigir();
        $v = validator($d, [
            'personal_id' => ['required', 'integer'], 'periodo' => ['required', 'date_format:Y-m'], 'concepto' => ['required', 'string', 'min:3', 'max:80'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], ['periodo.date_format' => 'El período es AAAA-MM.'])->validate();
        $persona = Personal::query()->when(! $inactiva, fn ($q) => $q->where('activo', true))->find((int) $v['personal_id']);
        if ($persona === null) {
            throw ValidationException::withMessages(['personal_id' => 'Elegí una persona activa.']);
        }

        return DB::transaction(function () use ($v, $d, $persona, $u) {
            $gasto = Tesoreria::gasto(['categoria_id' => $d['categoria_id'] ?? null, 'descripcion' => "Costo laboral {$v['periodo']}: {$persona->nombre} · {$v['concepto']}",
                'importe' => $d['importe'] ?? '0', 'medio' => $d['medio'] ?? null, 'fecha' => $d['fecha'] ?? null,
                // Cuenta de la que sale; en divisa, con su cantidad y cotización: el costo es su equivalente en pesos.
                'cuenta_financiera_id' => $d['cuenta_financiera_id'] ?? null, 'importe_moneda' => $d['importe_moneda'] ?? null, 'cotizacion' => $d['cotizacion'] ?? null], null, $u);

            return CostoLaboral::create(['personal_id' => $persona->id, 'periodo' => $v['periodo'], 'concepto' => trim($v['concepto']), 'importe' => Dinero::normalizar((string) $gasto->getRawOriginal('importe')),
                'gasto_id' => $gasto->id, 'observaciones' => $v['observaciones'] ?? null, 'user_id' => $u->id]
                + (($d['bolsillo_movimiento_id'] ?? null) === null ? [] : ['bolsillo_movimiento_id' => $d['bolsillo_movimiento_id']]));
        });
    }

    public static function anular(CostoLaboral $c, string $motivo, User $u): void
    {
        DB::transaction(function () use ($c, $motivo, $u) {
            $c = CostoLaboral::query()->lockForUpdate()->findOrFail($c->id);
            if ($c->anulado_at !== null) {
                throw ValidationException::withMessages(['motivo' => 'Este costo ya está anulado.']);
            }
            // Primero el costo: el gasto de unas horas pagadas solo se anula si su costo ya lo está.
            $c->update(['anulado_at' => now(), 'anulacion_motivo' => mb_substr(trim($motivo), 0, 255)]);
            if ($c->gasto_id !== null && ($g = Gasto::query()->find($c->gasto_id)) && $g->anulado_at === null) {
                Tesoreria::anularGasto($g, $motivo, $u);
            }
            if (PersonalHoras::migrada()) {
                // La plata que puso un socio también se revierte, y las horas vuelven a estar sin pagar.
                if ($c->bolsillo_movimiento_id !== null) {
                    Bolsillo::revertir((int) $c->bolsillo_movimiento_id, 'Anulación del pago de personal: '.trim($motivo), $u);
                }
                PersonalHora::query()->where('costo_laboral_id', $c->id)->update(['costo_laboral_id' => null]);
            }
        });
    }

    /**
     * Costo por persona en un rango de períodos (AAAA-MM), sin anulados.
     *
     * @return array{filas: list<array{id: int, nombre: string, puesto: ?string, total: string, periodos: array<string, string>}>, periodos: list<string>, total: string}
     */
    public static function resumen(string $desde, string $hasta): array
    {
        if (! Etapa4Nomina::migrada()) {
            return ['filas' => [], 'periodos' => [], 'total' => '0.00'];
        }
        $costos = CostoLaboral::query()->whereNull('anulado_at')->whereBetween('periodo', [$desde, $hasta])->get(['personal_id', 'periodo', 'importe']);
        $periodos = $costos->pluck('periodo')->unique()->sort()->values()->all();
        $filas = [];
        $total = '0.00';
        foreach ($costos->groupBy('personal_id') as $id => $items) {
            $p = Personal::query()->find($id);
            $por = [];
            $suma = '0.00';
            foreach ($items as $c) {
                $imp = Dinero::normalizar((string) $c->getRawOriginal('importe'));
                $por[$c->periodo] = Dinero::sumar($por[$c->periodo] ?? '0.00', $imp);
                $suma = Dinero::sumar($suma, $imp);
            }
            $filas[] = ['id' => (int) $id, 'nombre' => $p?->nombre ?? '—', 'puesto' => $p?->puesto, 'total' => $suma, 'periodos' => $por];
            $total = Dinero::sumar($total, $suma);
        }
        usort($filas, fn ($a, $b) => strcmp($a['nombre'], $b['nombre']));

        return ['filas' => $filas, 'periodos' => $periodos, 'total' => $total];
    }

    private static function exigir(): void
    {
        if (! Etapa4Nomina::migrada()) {
            throw ValidationException::withMessages(['nombre' => 'Esta base todavía no tiene el costo laboral preparado.']);
        }
    }
}
