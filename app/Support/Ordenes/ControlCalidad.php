<?php

namespace App\Support\Ordenes;

use App\Models\OrdenControlCalidad;
use App\Models\OrdenControlItem;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Correcciones;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Control de calidad como checklist real (correcciones funcionales).
 *
 * - Cada ítem (config('taller.control_calidad')) se marca Verificado, No verificado o No
 *   corresponde (solo si el ítem lo admite), con observación opcional.
 * - Los obligatorios tienen que estar todos respondidos para registrar el control; el
 *   control queda «aprobado» si cada obligatorio está Verificado (o No corresponde).
 * - Cada control se guarda aparte e inmutable (usuario, rol, fecha, resultado, notas): un
 *   segundo control de otra persona (técnico, vendedor u otro usuario habilitado) NO borra
 *   el primero. La misma persona no repite un control aprobado de la misma vuelta.
 * - Registrar el control desde «En reparación» pasa la orden a «En control de calidad» en la
 *   misma transacción (abre la vuelta). Volver a reparación abre una vuelta nueva.
 * - «Orden lista» exige un control aprobado en la vuelta actual y que el último control de
 *   esa vuelta no esté rechazado (FlujoOrden lo valida en el servidor).
 */
final class ControlCalidad
{
    public const RESULTADOS_ITEM = ['verificado' => 'Verificado', 'no_verificado' => 'No verificado', 'no_corresponde' => 'No corresponde'];

    /** @return array<string, array{texto: string, obligatorio: bool, no_corresponde: bool}> */
    public static function items(): array
    {
        return (array) config('taller.control_calidad', []);
    }

    /**
     * @param  array<string, array{resultado?: string, observacion?: ?string}>  $respuestas  item => respuesta
     */
    public static function registrar(OrdenReparacion $orden, array $respuestas, ?string $observaciones, User $usuario, ?string $token = null): OrdenControlCalidad
    {
        Correcciones::exigir();
        $items = self::items();
        $errores = [];
        $limpias = [];
        foreach ($items as $clave => $def) {
            $r = $respuestas[$clave] ?? null;
            $resultado = is_array($r) ? ($r['resultado'] ?? null) : null;
            if ($resultado === null || $resultado === '') {
                if ($def['obligatorio']) {
                    $errores["items.{$clave}"] = "Falta responder «{$def['texto']}» (obligatorio).";
                }

                continue;
            }
            if (! array_key_exists($resultado, self::RESULTADOS_ITEM)) {
                $errores["items.{$clave}"] = 'Respuesta no válida.';

                continue;
            }
            if ($resultado === 'no_corresponde' && ! $def['no_corresponde']) {
                $errores["items.{$clave}"] = "«{$def['texto']}» no admite «No corresponde».";

                continue;
            }
            $obs = is_array($r) ? trim((string) ($r['observacion'] ?? '')) : '';
            if ($resultado === 'no_verificado' && $def['obligatorio'] && $obs === '') {
                $errores["items.{$clave}"] = "Explicá por qué «{$def['texto']}» no se pudo verificar.";

                continue;
            }
            $limpias[$clave] = ['resultado' => $resultado, 'observacion' => $obs === '' ? null : Str::limit($obs, 250)];
        }
        foreach (array_keys($respuestas) as $clave) {
            if (! array_key_exists($clave, $items)) {
                $errores["items.{$clave}"] = 'Ese ítem no es parte del control de calidad.';
            }
        }
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
        $aprobado = collect($items)->every(fn ($def, $clave) => ! $def['obligatorio'] || in_array($limpias[$clave]['resultado'] ?? null, ['verificado', 'no_corresponde'], true));
        $obsGeneral = $observaciones !== null && trim($observaciones) !== '' ? trim($observaciones) : null;
        if (! $aprobado && $obsGeneral === null) {
            throw ValidationException::withMessages(['observaciones' => 'El control no aprueba: escribí qué falta o qué falla.']);
        }

        return DB::transaction(function () use ($orden, $limpias, $aprobado, $obsGeneral, $usuario, $token) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($token !== null && ($previo = OrdenControlCalidad::query()->where('token', $token)->first()) !== null) {
                return $previo; // el mismo envío dos veces (doble clic, reintento)
            }
            if ($orden->estado === 'en_reparacion') {
                FlujoOrden::cambiar($orden, 'en_control_calidad', 'Control de calidad', $usuario);
                $orden->refresh();
            }
            if ($orden->estado !== 'en_control_calidad') {
                throw ValidationException::withMessages(['control' => 'El control de calidad se hace con la orden en reparación o en control de calidad.']);
            }
            $ronda = self::ronda($orden);
            $anteriores = OrdenControlCalidad::query()->where('orden_id', $orden->id)->where('historial_id', $ronda)->get();
            if ($anteriores->contains(fn ($c) => $c->user_id === $usuario->id && $c->resultado === 'aprobado')) {
                throw ValidationException::withMessages(['control' => 'Ya aprobaste el control de esta vuelta. El segundo control lo hace otra persona.']);
            }
            $control = OrdenControlCalidad::create([
                'orden_id' => $orden->id, 'historial_id' => $ronda, 'numero' => $anteriores->count() + 1, 'user_id' => $usuario->id,
                'rol' => Permisos::rol($usuario), 'resultado' => $aprobado ? 'aprobado' : 'rechazado', 'observaciones' => $obsGeneral,
                'token' => $token, 'created_at' => now(),
            ]);
            foreach ($limpias as $item => $r) {
                OrdenControlItem::create(['control_id' => $control->id, 'item' => $item, 'resultado' => $r['resultado'], 'observacion' => $r['observacion']]);
            }
            RegistroActividad::registrar('ordenes', 'control_calidad', $aprobado ? 'info' : 'advertencia',
                ($control->numero > 1 ? 'Segundo control' : 'Control').' de calidad '.($aprobado ? 'aprobado' : 'con observaciones')." en {$orden->numero}",
                ['sujeto' => $orden, 'usuario' => $usuario, 'descripcion' => $obsGeneral]);

            return $control;
        });
    }

    /** Vuelta actual a control de calidad (id del historial que la abrió), o null. */
    public static function ronda(OrdenReparacion $orden): ?int
    {
        $id = $orden->historial()->where('estado_nuevo', 'en_control_calidad')->max('id');

        return $id === null ? null : (int) $id;
    }

    /** null si la vuelta actual permite «Orden lista»; si no, qué falta. */
    public static function bloqueoLista(OrdenReparacion $orden): ?string
    {
        if (! Correcciones::migrada()) {
            return null; // base sin actualizar: rige la regla anterior (pruebas)
        }
        $ronda = self::ronda($orden);
        $controles = $ronda === null ? collect() : OrdenControlCalidad::query()->where('orden_id', $orden->id)->where('historial_id', $ronda)->orderBy('id')->get();
        if ($controles->isEmpty()) {
            return 'Completá el checklist de control de calidad.';
        }
        if ($controles->last()->resultado !== 'aprobado') {
            return 'El último control de calidad tiene observaciones: corregí y volvé a controlar.';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function paraMostrar(OrdenReparacion $orden): array
    {
        $items = self::items();
        if (! Correcciones::migrada()) {
            return ['disponible' => false, 'items' => [], 'controles' => [], 'ronda' => null];
        }
        $ronda = self::ronda($orden);
        $controles = OrdenControlCalidad::query()->with(['items', 'usuario:id,name'])->where('orden_id', $orden->id)->orderByDesc('id')->limit(30)->get();

        return [
            'disponible' => true,
            'ronda' => $ronda,
            'items' => collect($items)->map(fn ($d, $k) => ['item' => $k] + $d)->values()->all(),
            'controles' => $controles->map(fn (OrdenControlCalidad $c) => [
                'id' => $c->id, 'numero' => $c->numero, 'vigente' => $c->historial_id === $ronda,
                'usuario' => $c->usuario?->name, 'rol' => $c->rol ? (Permisos::ROLES[$c->rol][0] ?? $c->rol) : null,
                'resultado' => $c->resultado, 'resultado_texto' => OrdenControlCalidad::RESULTADOS[$c->resultado] ?? $c->resultado,
                'observaciones' => $c->observaciones,
                'fecha' => $c->created_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'items' => $c->items->map(fn (OrdenControlItem $i) => [
                    'item' => $i->item, 'texto' => $items[$i->item]['texto'] ?? $i->item,
                    'resultado' => $i->resultado, 'resultado_texto' => self::RESULTADOS_ITEM[$i->resultado] ?? $i->resultado, 'observacion' => $i->observacion,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
}
