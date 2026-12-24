<?php

namespace App\Support\Ordenes;

use App\Models\OrdenAsignacion;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Estrellas as EsquemaEstrellas;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tablero del taller (etapa 17B): las órdenes que siguen en el taller como notas adhesivas
 * en cinco columnas. La columna sale del estado de la orden y de su cotización vigente:
 *
 * - Pendientes: recibidas o en diagnóstico, sin cotización cargada.
 * - Cotizadas: con una cotización en preparación (borrador) que todavía no se envió.
 * - En espera de aprobación: «Cotizado», con la cotización enviada esperando respuesta.
 * - En reparación: aprobadas (incluye esperando repuesto, pendiente de reparación y
 *   control de calidad).
 * - Listas para retirar: terminadas sin entregar (listas, sin reparación o canceladas).
 *
 * Las tarjetas nunca llevan importes (ni para quien puede verlos: el tablero es de trabajo).
 */
final class TableroTaller
{
    public const COLUMNAS = [
        'pendientes' => 'Pendientes',
        'cotizadas' => 'Cotizadas',
        'espera' => 'En espera de aprobación',
        'reparacion' => 'En reparación',
        'listas' => 'Listas para retirar',
    ];

    /** Tope de tarjetas por consulta (el tablero muestra lo que sigue en el taller). */
    public const LIMITE = 400;

    /** Estados que aparecen en el tablero (lo que sigue en el taller: ni entregado ni abandonado). */
    public static function estados(): array
    {
        return array_values(array_diff(array_keys(OrdenReparacion::ESTADOS), ['entregado', 'abandonada']));
    }

    public static function columna(string $estado, ?string $cotizacion): string
    {
        return match (true) {
            in_array($estado, ['listo_para_retirar', 'sin_reparacion', 'cancelado'], true) => 'listas',
            in_array($estado, ['esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'en_control_calidad'], true) => 'reparacion',
            $estado === 'esperando_aprobacion' => $cotizacion === 'aprobada' ? 'reparacion' : 'espera',
            $cotizacion === 'borrador' => 'cotizadas',
            default => 'pendientes',
        };
    }

    /** Consulta base: órdenes del tablero con la última cotización vigente y el orden de trabajo. */
    public static function consulta(): Builder
    {
        $ultima = DB::table('orden_cotizaciones')->select('estado')->whereColumn('orden_cotizaciones.orden_id', 'ordenes_reparacion.id')
            ->where('estado', '!=', 'reemplazada')->orderByDesc('version')->orderByDesc('id')->limit(1);

        return OrdenReparacion::query()
            ->select('ordenes_reparacion.*')->selectSub($ultima, 'cotizacion_estado')
            ->with(['dispositivo.marca:id,nombre', 'tecnico:id,name', 'responsable:id,name', 'tiposTrabajo:id,nombre,tipos_trabajo.detalle',
                ...(Correcciones::migrada() ? ['tramosReloj'] : []),
                ...(MejorasOrdenes::migrada() ? ['pausaAbierta', 'informadoPor:id,name'] : [])])
            ->whereIn('estado', self::estados())
            // Etapa 18: primero la posición manual, después la prioridad y la fecha pactada.
            ->orderByRaw('CASE WHEN posicion IS NULL THEN 1 ELSE 0 END')->orderBy('posicion')
            ->orderByRaw(OrdenReparacion::sqlPrioridad())
            // Correcciones funcionales: fecha comprometida (pactada o, si no hay, la entrega estimada).
            ->orderByRaw('CASE WHEN '.Pactos::SQL_FECHA.' IS NULL THEN 1 ELSE 0 END')->orderByRaw(Pactos::SQL_FECHA)
            ->orderBy('fecha_ingreso')->orderBy('id');
    }

    /** Disponibles: sin técnico y en un estado en el que se pueden tomar. */
    public static function disponibles(Builder $q): Builder
    {
        return $q->whereNull('tecnico_id')->whereIn('estado', Tecnicos::ESTADOS_TOMABLES);
    }

    /** De otros (etapa 21.4): con técnico asignado que no es el usuario. */
    public static function deOtros(Builder $q, User $usuario): Builder
    {
        return $q->whereNotNull('tecnico_id')->where('tecnico_id', '!=', $usuario->id);
    }

    /** Etapa 22: a cargo del usuario (técnico que la repara o responsable/supervisor). */
    public static function aCargo(Builder $q, User $usuario): Builder
    {
        return $q->where(fn ($w) => $w->where('tecnico_id', $usuario->id)->orWhere('responsable_id', $usuario->id));
    }

    /** ¿Ve la intervención de todo el taller? (supervisa, resuelve, pacta o asigna). */
    public static function supervisa(User $usuario): bool
    {
        return $usuario->can('ordenes.supervisar') || $usuario->can('solicitudes.resolver') || $usuario->can('ordenes.pactar') || $usuario->can('ordenes.asignar');
    }

    /** Como supervisa(), pero respeta la vista de trabajo elegida. Solo para armar pantallas. */
    public static function muestraSupervision(User $usuario): bool
    {
        return collect(['ordenes.supervisar', 'solicitudes.resolver', 'ordenes.pactar', 'ordenes.asignar'])
            ->contains(fn (string $c) => VistaPreviaRol::muestra($usuario, $c));
    }

    /**
     * Etapa 22: órdenes que requieren intervención. Para quien supervisa: con solicitudes sin
     * resolver, asignadas a alguien que ya no puede recibir órdenes, o atrasadas y sin técnico.
     * Para el resto: sus solicitudes que esperan una aclaración y sus órdenes atrasadas.
     */
    public static function requierenIntervencion(Builder $q, User $usuario): Builder
    {
        $pendientes = fn ($s) => $s->select(DB::raw(1))->from('orden_solicitudes')->whereColumn('orden_solicitudes.orden_id', 'ordenes_reparacion.id');
        if (self::muestraSupervision($usuario)) {
            $invalidas = array_column(Tecnicos::asignacionesInvalidas(), 'id') ?: [0];

            return $q->where(fn ($w) => $w
                ->whereExists(fn ($s) => $pendientes($s)->whereIn('orden_solicitudes.estado', ['pendiente', 'aclaracion']))
                ->orWhereIn('ordenes_reparacion.id', $invalidas)
                // Toda orden atrasada (con o sin técnico) pide intervención de quien supervisa.
                ->orWhere(fn ($x) => $x->atrasadas()));
        }

        return $q->where(fn ($w) => $w
            ->whereExists(fn ($s) => $pendientes($s)->where('orden_solicitudes.estado', 'aclaracion')->where('orden_solicitudes.user_id', $usuario->id))
            ->orWhere(fn ($x) => $x->where('tecnico_id', $usuario->id)->atrasadas()));
    }

    /**
     * Motivos de intervención de cada orden (para las tarjetas de esa vista).
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    public static function motivosIntervencion(array $ids): array
    {
        $res = [];
        foreach (DB::table('orden_solicitudes')->whereIn('orden_id', $ids ?: [0])->whereIn('estado', ['pendiente', 'aclaracion'])
            ->selectRaw('orden_id, estado, COUNT(*) AS n')->groupBy('orden_id', 'estado')->get() as $r) {
            $res[(int) $r->orden_id][] = $r->estado === 'pendiente'
                ? ((int) $r->n === 1 ? '1 solicitud por resolver' : "{$r->n} solicitudes por resolver")
                : ((int) $r->n === 1 ? '1 solicitud espera aclaración' : "{$r->n} solicitudes esperan aclaración");
        }
        foreach (Tecnicos::asignacionesInvalidas() as $x) {
            if (in_array($x['id'], $ids, true)) {
                $res[$x['id']][] = 'Asignada a alguien que ya no puede recibir órdenes';
            }
        }

        return $res;
    }

    /** @return array<string, mixed> */
    public static function tarjeta(OrdenReparacion $o, ?User $usuario = null): array
    {
        $columna = self::columna($o->estado, $o->cotizacion_estado ?? null);

        return [
            'id' => $o->id,
            'numero' => $o->numero,
            'equipo' => $o->nombreEquipoActual(),
            'falla' => Str::limit((string) $o->falla_declarada, 90),
            // P01d: «Otro» se muestra con el trabajo detallado («Cambio de FPC»).
            'tipos_trabajo' => $o->tiposTrabajo->map(fn ($t) => $t->nombreConDetalle($t->pivot?->detalle))->values()->all(),
            'fecha_ingreso' => $o->fecha_ingreso->format('d/m/Y H:i'),
            'dias' => $o->diasEnTaller(),
            'tecnico' => $o->tecnico ? ['id' => $o->tecnico->id, 'nombre' => $o->tecnico->name] : null,
            'estado' => $o->estado,
            'estado_texto' => OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado,
            'prioridad' => $o->prioridad ?? 'normal',
            'columna' => $columna,
            'atrasada' => $o->atrasada(),
            'fecha_estimada' => $o->textoFechaEstimada(),
            'fecha_pactada' => $o->fecha_pactada?->format('d/m/Y H:i'),
            // Fecha comprometida y de dónde sale (pactada o entrega estimada de la recepción).
            'fecha_compromiso' => ($fe = Pactos::fechaEfectiva($o))[0]?->format('d/m/Y H:i'),
            'fecha_compromiso_origen' => $fe[1],
            'estado_pacto' => Pactos::estado($o),
            'posicion' => $o->posicion,
            'mia' => $usuario !== null && $o->tecnico_id === $usuario->id,
            // Etapa 22: responsable/supervisor (distinto del técnico) y situación en una frase.
            'responsable' => $o->responsable_id ? ['id' => $o->responsable_id, 'nombre' => $o->responsable?->name] : null,
            'situacion' => $o->tecnico_id === null ? 'Sin asignar'
                : ($usuario !== null && $o->tecnico_id === $usuario->id ? 'A tu cargo' : 'De '.($o->tecnico?->name ?? 'otro usuario')),
            'puede_liberar' => $usuario !== null && Tecnicos::muestraLiberar($o, $usuario),
            'pausa' => Pausas::paraMostrar($o),
            'cliente_informado' => $usuario !== null ? ClienteInformado::paraMostrar($o, $usuario) : null,
            'disponible' => $o->tecnico_id === null && in_array($o->estado, Tecnicos::ESTADOS_TOMABLES, true),
            // Correcciones funcionales: tiempo desde la toma y tiempo trabajado (reloj automático).
            'reloj' => collect(RelojOrden::resumen($o, false))->only(['toma', 'toma_iso', 'corriendo', 'en_espera', 'transcurrido', 'trabajado', 'desde_iso', 'en_vivo', 'automatico'])->all(),
        ] + ($o->estado === 'entregado' ? self::entregada($o, $usuario) : []);
    }

    /**
     * Suma a las tarjetas las estrellas del taller, de una vez para todas (las que ya las traen no cambian): lista vacía si
     * nadie la marcó, null fuera del taller o sin la migración.
     *
     * @param  list<array<string, mixed>>  $tarjetas
     * @return list<array<string, mixed>>
     */
    public static function conEstrellas(array $tarjetas): array
    {
        $mapa = Estrellas::deOrdenes(array_values(array_unique(array_column($tarjetas, 'id'))));

        return array_map(fn (array $t) => array_key_exists('estrellas', $t) ? $t : $t + [
            'estrellas' => EsquemaEstrellas::migrada() && ! in_array($t['estado'], Estrellas::FUERA_DEL_TALLER, true) ? ($mapa[$t['id']] ?? []) : null,
        ], $tarjetas);
    }

    /**
     * P01 v3: datos de una tarjeta entregada (el tablero no muestra entregadas; sí «Mis órdenes» → finalizadas).
     * La situación de pago solo va a quien ve importes.
     *
     * @return array{sin_reparacion: bool, pago: ?string}
     */
    private static function entregada(OrdenReparacion $o, ?User $usuario): array
    {
        $pago = null;
        if ($usuario === null || DatosEconomicos::mostrarImportes($usuario)) {
            $t = CuentaCorriente::totalesDeOrigen($o);
            $pago = match (true) {
                // Sin nada cargado (p. ej. devuelta sin cobrar) no hay situación de pago que mostrar.
                ! Dinero::esPositivo(Dinero::normalizar((string) ($t['cargado'] ?? '0'))) => null,
                ! Dinero::esPositivo(Dinero::normalizar((string) ($t['pendiente'] ?? '0'))) => 'pagada',
                Dinero::esPositivo(Dinero::normalizar((string) ($t['pagado'] ?? '0'))) => 'parcial',
                default => 'deuda',
            };
        }

        return ['sin_reparacion' => $o->entregadaSinReparacion(), 'pago' => $pago];
    }

    /**
     * «Mis órdenes» de un técnico: asignadas por otra persona, tomadas por él, en proceso,
     * pendientes de una acción suya y finalizadas (últimos 30 días).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function misOrdenes(User $tecnico): array
    {
        $activas = self::consulta()->where('tecnico_id', $tecnico->id)->limit(self::LIMITE)->get();
        // Cómo llegó cada orden: la última asignación hacia este técnico.
        $origen = OrdenAsignacion::query()->whereIn('orden_id', $activas->pluck('id'))->where('tecnico_id', $tecnico->id)
            ->whereIn('accion', ['asignar', 'tomar', 'traspasar'])->orderBy('id')->get(['orden_id', 'accion'])->pluck('accion', 'orden_id');
        $tarjetas = collect(self::conEstrellas($activas->map(fn (OrdenReparacion $o) => self::tarjeta($o, $tecnico)
            + ['origen' => ($origen[$o->id] ?? null) === 'tomar' ? 'tomar' : 'asignar'])->all()));

        $finalizadas = OrdenReparacion::query()
            ->with(['dispositivo.marca:id,nombre', 'tecnico:id,name', 'tiposTrabajo:id,nombre,tipos_trabajo.detalle'])
            ->where(fn ($q) => $q->where('tecnico_id', $tecnico->id)->orWhere('reparacion_tecnico_id', $tecnico->id))
            ->whereIn('estado', ['listo_para_retirar', 'entregado', 'sin_reparacion', 'cancelado'])
            ->where('updated_at', '>=', now()->subDays(30))
            ->orderByDesc('updated_at')->limit(30)->get()
            ->map(fn (OrdenReparacion $o) => self::tarjeta($o, $tecnico));

        $enTaller = $tarjetas->reject(fn ($t) => $t['columna'] === 'listas');

        return [
            'asignadas' => $enTaller->where('origen', 'asignar')->values()->all(),
            'tomadas' => $enTaller->where('origen', 'tomar')->values()->all(),
            'en_proceso' => $enTaller->whereIn('estado', ['en_diagnostico', 'en_reparacion', 'en_control_calidad'])->values()->all(),
            'pendientes' => $enTaller->filter(fn ($t) => in_array($t['estado'], ['recibido', 'pendiente_diagnostico', 'pendiente_reparacion'], true)
                || ($t['columna'] === 'reparacion' && $t['estado'] === 'esperando_aprobacion'))->values()->all(),
            'finalizadas' => $finalizadas->values()->all(),
        ];
    }

    /** Tarjetas por grupo en «Mis órdenes» del Panel de inicio. */
    public const LIMITE_INICIO = 12;

    /**
     * «Mis órdenes» del Panel de inicio: las que tiene a cargo (técnico o responsable) separadas en pendientes (cada una
     * con su origen: «tomar» = la tomó del tablero, «asignar» = se la asignaron, null = la supervisa), en pausa y listas,
     * más las entregadas de los últimos 30 días que reparó. La pantalla filtra las pendientes (por defecto, las tomadas).
     *
     * @return array{pendientes: list<array<string, mixed>>, en_pausa: list<array<string, mixed>>, listas: list<array<string, mixed>>, entregadas: list<array<string, mixed>>, cantidades: array<string, int>}
     */
    public static function misPendientes(User $usuario): array
    {
        $ordenes = self::aCargo(self::consulta(), $usuario)->limit(self::LIMITE)->get();
        $origen = OrdenAsignacion::query()->whereIn('orden_id', $ordenes->pluck('id'))->where('tecnico_id', $usuario->id)
            ->whereIn('accion', ['asignar', 'tomar', 'traspasar'])->orderBy('id')->get(['orden_id', 'accion'])->pluck('accion', 'orden_id');
        $tarjetas = collect(self::conEstrellas($ordenes->map(fn (OrdenReparacion $o) => self::tarjeta($o, $usuario) + [
            'origen' => $o->tecnico_id !== $usuario->id ? null : (($origen[$o->id] ?? null) === 'tomar' ? 'tomar' : 'asignar'),
        ])->all()));
        $listas = $tarjetas->where('columna', 'listas');
        $enPausa = $tarjetas->where('columna', '!=', 'listas')->filter(fn ($t) => ! empty($t['pausa']));
        $pendientes = $tarjetas->where('columna', '!=', 'listas')->filter(fn ($t) => empty($t['pausa']));
        $entregadas = OrdenReparacion::query()
            ->with(['dispositivo.marca:id,nombre', 'tecnico:id,name', 'tiposTrabajo:id,nombre,tipos_trabajo.detalle'])
            ->where(fn ($q) => $q->where('tecnico_id', $usuario->id)->orWhere('reparacion_tecnico_id', $usuario->id))
            ->where('estado', 'entregado')->where('updated_at', '>=', now()->subDays(30))
            ->orderByDesc('updated_at')->limit(self::LIMITE_INICIO)->get()
            ->map(fn (OrdenReparacion $o) => self::tarjeta($o, $usuario));

        return [
            // Las pendientes van todas (hasta el límite del tablero): la pantalla las filtra por origen sin pedir de nuevo.
            'pendientes' => $pendientes->values()->all(),
            'en_pausa' => $enPausa->take(self::LIMITE_INICIO)->values()->all(),
            'listas' => $listas->take(self::LIMITE_INICIO)->values()->all(),
            'entregadas' => $entregadas->values()->all(),
            'cantidades' => [
                'tomadas' => $pendientes->where('origen', 'tomar')->count(),
                'asignadas' => $pendientes->where('origen', 'asignar')->count(),
                'todas' => $pendientes->count(),
                'en_pausa' => $enPausa->count(),
                'listas' => $listas->count(),
                'entregadas' => $entregadas->count(),
            ],
        ];
    }

    /** Órdenes que recibió un usuario y siguen sin entregar (vendedor o asistente). */
    public static function recibidasPor(User $usuario): Collection
    {
        return collect(self::conEstrellas(self::consulta()->where('recibido_por', $usuario->id)->limit(self::LIMITE)->get()
            ->map(fn (OrdenReparacion $o) => self::tarjeta($o, $usuario))->all()));
    }
}
