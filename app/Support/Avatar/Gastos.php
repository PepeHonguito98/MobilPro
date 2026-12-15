<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\CostoLaboral;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\MedioPago;
use App\Models\Proveedor;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Etapa4Nomina;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Tesoreria;
use App\Support\Impuestos\Desglose;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre los gastos de la caja. Un gasto no se borra ni se edita en el lugar, y una salida
 * de caja es única por gasto: corregirlo anula el gasto (reversión de su salida) y registra otro con los
 * datos correctos; recuperar un gasto anulado registra otro igual. El gasto original queda anulado y
 * enlazado en el historial. Todo es aditivo (caja, asientos), así que la caja, la contabilidad y los
 * balances se mantienen consistentes sin tocar nada de lo ya registrado.
 */
final class Gastos
{
    public const MODULO = 'gasto';

    private const CAMPOS = ['fecha' => 'Fecha y hora', 'categoria_id' => 'Categoría', 'descripcion' => 'Descripción', 'importe' => 'Importe', 'medio' => 'Medio de pago',
        'proveedor_id' => 'Proveedor', 'comprobante_numero' => 'N.º de comprobante'];

    /**
     * Corrige un gasto vigente: lo anula y registra otro con los datos nuevos. Devuelve el gasto nuevo.
     *
     * @param  array{fecha?: ?string, categoria_id: int|string, proveedor_id?: int|string|null, descripcion: string, importe: string, medio: string, comprobante_numero?: ?string}  $d
     */
    public static function editar(Gasto $gasto, array $d, Intervencion $i): Gasto
    {
        return DB::transaction(function () use ($gasto, $d, $i) {
            $g = self::bloquear($gasto);
            if ($g->anulado_at !== null) {
                throw ValidationException::withMessages(['gasto' => 'El gasto está anulado: recuperalo antes de modificarlo.']);
            }
            self::exigirEditable($g);
            $categoria = GastoCategoria::query()->find($d['categoria_id'] ?? 0)
                ?? throw ValidationException::withMessages(['categoria_id' => 'Elegí una categoría.']);
            if (! $categoria->activo && $categoria->id !== $g->categoria_id) {
                throw ValidationException::withMessages(['categoria_id' => 'Elegí una categoría activa.']);
            }
            Caja::exigirMedio($d['medio'] ?? null);
            $proveedor = ($d['proveedor_id'] ?? null) ? (Proveedor::query()->find($d['proveedor_id']) ?? throw ValidationException::withMessages(['proveedor_id' => 'El proveedor no existe.'])) : null;
            $importe = Dinero::desdeEntrada((string) ($d['importe'] ?? '')) ?? '0';
            if (! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
            }
            $descripcion = trim((string) ($d['descripcion'] ?? ''));
            if (mb_strlen($descripcion) < 3) {
                throw ValidationException::withMessages(['descripcion' => 'Escribí la descripción (mínimo 3 caracteres).']);
            }
            $fecha = ($d['fecha'] ?? null) ? CuentaCorriente::fecha($d['fecha']) : $g->fecha;
            $numero = trim((string) ($d['comprobante_numero'] ?? ''));

            $antes = [
                'fecha' => $g->fecha->format('Y-m-d H:i'), 'categoria_id' => $g->categoria_id, 'descripcion' => $g->descripcion,
                'importe' => Dinero::normalizar($g->getRawOriginal('importe')), 'medio' => $g->medio, 'proveedor_id' => $g->proveedor_id,
                'comprobante_numero' => $g->comprobante_numero ?? '',
            ];
            $despues = [
                'fecha' => $fecha->format('Y-m-d H:i'), 'categoria_id' => $categoria->id, 'descripcion' => $descripcion,
                'importe' => Dinero::normalizar($importe), 'medio' => $d['medio'], 'proveedor_id' => $proveedor?->id, 'comprobante_numero' => $numero,
            ];
            $cambios = array_keys(array_filter(self::CAMPOS, fn ($_, $campo) => $antes[$campo] !== $despues[$campo], ARRAY_FILTER_USE_BOTH));
            if ($cambios === []) {
                throw ValidationException::withMessages(['gasto' => 'No hay cambios para guardar.']);
            }

            $nuevo = self::copiar($g, [
                'fecha' => $fecha, 'categoria_id' => $categoria->id, 'proveedor_id' => $proveedor?->id, 'descripcion' => $descripcion,
                'importe' => $despues['importe'], 'medio' => $despues['medio'], 'comprobante_numero' => $numero === '' ? null : $numero,
            ], $categoria, $i);
            Tesoreria::anularGasto($g, "MODO AVATAR: corregido en el gasto #{$nuevo->id}. {$i->motivo}", $i->usuario);

            $t0 = self::textos($antes);
            $t1 = self::textos($despues);
            foreach ($cambios as $campo) {
                self::registrar($nuevo, 'gasto_editar', self::CAMPOS[$campo], ['valor' => $antes[$campo], 'texto' => $t0[$campo]], ['valor' => $despues[$campo], 'texto' => $t1[$campo]], $i, $g);
            }
            self::registrar($g, 'gasto_editar', 'Reemplazado por', ['texto' => 'Vigente'], ['texto' => "Gasto #{$nuevo->id}"], $i);

            return $nuevo;
        });
    }

    /** Anula el gasto (reversión de su caja). Se puede recuperar. */
    public static function anular(Gasto $gasto, Intervencion $i): void
    {
        DB::transaction(function () use ($gasto, $i) {
            $g = self::bloquear($gasto);
            self::exigirEditable($g, false);
            Tesoreria::anularGasto($g, "MODO AVATAR: {$i->motivo}", $i->usuario);
            self::registrar($g, 'gasto_anular', null, ['importe' => Dinero::normalizar($g->getRawOriginal('importe')), 'texto' => 'Vigente'], ['texto' => 'Anulado'], $i);
        });
    }

    /**
     * Recupera un gasto anulado: registra otro igual (nueva salida de caja, con fecha del gasto). El
     * anulado queda como está, enlazado al nuevo. Devuelve el gasto nuevo.
     */
    public static function recuperar(Gasto $gasto, Intervencion $i): Gasto
    {
        return DB::transaction(function () use ($gasto, $i) {
            $g = self::bloquear($gasto);
            if ($g->anulado_at === null) {
                throw ValidationException::withMessages(['gasto' => 'El gasto no está anulado.']);
            }
            if (self::reemplazado($g)) {
                throw ValidationException::withMessages(['gasto' => 'Este gasto ya fue corregido o recuperado: el vigente es el que lo reemplaza.']);
            }
            self::exigirEditable($g);
            $categoria = GastoCategoria::query()->find($g->categoria_id) ?? throw ValidationException::withMessages(['gasto' => 'La categoría del gasto ya no existe.']);
            $nuevo = self::copiar($g, [], $categoria, $i);
            self::registrar($nuevo, 'gasto_recuperar', null, ['texto' => "Anulado (gasto #{$g->id})"], ['importe' => Dinero::normalizar($g->getRawOriginal('importe')), 'texto' => 'Vigente'], $i, $g);
            self::registrar($g, 'gasto_recuperar', 'Recuperado como', ['texto' => 'Anulado'], ['texto' => "Gasto #{$nuevo->id}"], $i);

            return $nuevo;
        });
    }

    /** ¿Se puede recuperar? Anulado, sin haber sido corregido o recuperado, y sin vínculos que lo impidan. */
    public static function recuperable(Gasto $g): bool
    {
        return $g->anulado_at !== null && ! self::reemplazado($g) && self::motivoBloqueo($g) === null && $g->movimiento !== null;
    }

    /** Por qué un gasto no se interviene desde acá, o null. */
    public static function motivoBloqueo(Gasto $g): ?string
    {
        return match (true) {
            Desglose::tiene($g) => 'El gasto tiene su desglose impositivo (neto, impuesto y total) y el desglose no se modifica: anulalo y registrá el gasto de nuevo con el formulario.',
            Etapa4Nomina::migrada() && CostoLaboral::query()->where('gasto_id', $g->id)->whereNull('anulado_at')->exists() => 'El gasto pertenece a un costo laboral: se corrige o anula desde Personal.',
            self::enDivisa($g) => 'El gasto es en divisa (salió de una cuenta en divisa a su cotización): anulalo y registralo de nuevo con el formulario.',
            default => null,
        };
    }

    /**
     * Historial de intervenciones del gasto y de los que lo originaron (de la más reciente a la más antigua).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function historial(Gasto $gasto): Collection
    {
        $ids = [$gasto->id];
        do {
            $origen = AvatarIntervencion::query()->where('modulo', self::MODULO)->whereIn('modulo_id', $ids)->whereColumn('registro_id', '!=', 'modulo_id')->pluck('registro_id')->unique()->diff($ids);
            $ids = array_merge($ids, $origen->all());
        } while ($origen->isNotEmpty());

        return AvatarIntervencion::query()->where('modulo', self::MODULO)->whereIn('modulo_id', $ids)->orderByDesc('id')->get()->map(fn (AvatarIntervencion $x) => [
            'id' => $x->id, 'gasto' => $x->modulo_id, 'fecha' => $x->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'usuario' => $x->usuario,
            'entorno' => $x->entorno, 'operacion' => AvatarIntervencion::OPERACIONES[$x->operacion] ?? $x->operacion, 'campo' => $x->campo,
            'anterior' => $x->anterior['texto'] ?? null, 'nuevo' => $x->nuevo['texto'] ?? null, 'motivo' => $x->motivo,
        ]);
    }

    private static function reemplazado(Gasto $g): bool
    {
        return AvatarIntervencion::query()->where('modulo', self::MODULO)->where('modulo_id', $g->id)->whereColumn('registro_id', 'modulo_id')->whereIn('operacion', ['gasto_editar', 'gasto_recuperar'])->exists();
    }

    private static function bloquear(Gasto $gasto): Gasto
    {
        return Gasto::query()->lockForUpdate()->findOrFail($gasto->id);
    }

    private static function enDivisa(Gasto $g): bool
    {
        return ($g->getAttributes()['moneda'] ?? null) !== null;
    }

    private static function exigirEditable(Gasto $g, bool $contraDesglose = true): void
    {
        $motivo = self::motivoBloqueo($g);
        // Anular sí se puede con desglose o en divisa (se revierte tal cual); corregir o recuperar, no.
        if ($motivo !== null && ($contraDesglose || ! (Desglose::tiene($g) || self::enDivisa($g)))) {
            throw ValidationException::withMessages(['gasto' => $motivo]);
        }
    }

    /**
     * Gasto nuevo igual al $g (con los cambios indicados) y su salida de caja.
     *
     * @param  array<string, mixed>  $cambios
     */
    private static function copiar(Gasto $g, array $cambios, GastoCategoria $categoria, Intervencion $i): Gasto
    {
        $datos = $cambios + $g->only(['fecha', 'categoria_id', 'proveedor_id', 'descripcion', 'medio', 'comprobante_numero']) + ['importe' => Dinero::normalizar($g->getRawOriginal('importe'))];
        $fecha = Carbon::parse($datos['fecha']);
        if (Contabilidad::periodoCerrado($fecha->format('Y-m'))) {
            throw ValidationException::withMessages(['gasto' => 'El gasto es de un período contable cerrado: no se puede corregir ni recuperar.']);
        }
        $nuevo = Gasto::create($datos + ['comprobante' => $g->comprobante, 'user_id' => $g->user_id]);
        $caja = Caja::registrar(['tipo' => 'gasto', 'importe' => $datos['importe'], 'medio' => $datos['medio'], 'concepto' => "{$categoria->nombre}: {$datos['descripcion']}",
            'referencia' => $nuevo, 'fecha' => $nuevo->fecha->format('Y-m-d H:i:s'), 'observaciones' => "MODO AVATAR: {$i->motivo}"], $i->usuario);
        $nuevo->forceFill(['caja_movimiento_id' => $caja->id])->save();

        return $nuevo;
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array<string, ?string>
     */
    private static function textos(array $v): array
    {
        return [
            'fecha' => Carbon::parse($v['fecha'])->format('d/m/Y H:i'), 'categoria_id' => GastoCategoria::query()->find($v['categoria_id'])?->nombre,
            'descripcion' => $v['descripcion'] ?: null, 'importe' => Dinero::formatear($v['importe']), 'medio' => MedioPago::nombre($v['medio']),
            'proveedor_id' => $v['proveedor_id'] ? Proveedor::query()->find($v['proveedor_id'])?->nombre : null, 'comprobante_numero' => $v['comprobante_numero'] ?: null,
        ];
    }

    /**
     * Una fila del historial en el gasto $g. $registro, si es otro gasto, es el que lo originó.
     *
     * @param  array<string, mixed>|null  $anterior
     * @param  array<string, mixed>|null  $nuevo
     */
    private static function registrar(Gasto $g, string $operacion, ?string $campo, ?array $anterior, ?array $nuevo, Intervencion $i, ?Gasto $registro = null): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $g->id, 'referencia' => "Gasto #{$g->id}", 'operacion' => $operacion, 'entidad' => self::MODULO, 'registro_id' => ($registro ?? $g)->id,
            'campo' => $campo, 'anterior' => $anterior, 'nuevo' => $nuevo, 'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
