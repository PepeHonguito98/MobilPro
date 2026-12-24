<?php

namespace App\Support\Panel;

use App\Models\ArticuloInventario;
use App\Models\OrdenReparacion;
use App\Models\OrdenSolicitud;
use App\Models\User;
use App\Support\Actividad\CentroOperaciones;
use App\Support\Actividad\Presencia;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Estadisticas\EstadisticasPersonas;
use App\Support\Estadisticas\Rendimiento;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Transferencias;
use App\Support\Ordenes\ClienteInformado;
use App\Support\Ordenes\Pactos;
use App\Support\Ordenes\TableroTaller;
use App\Support\Ordenes\Tecnicos;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Ventas\HistorialVentas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Panel de inicio según el rol (etapa 17C). Cada rol recibe solo los bloques que le
 * corresponden, y cada bloque se arma únicamente si la persona tiene la capacidad que lo
 * protege: el panel nunca muestra lo que el rol no puede ver (técnico y asistente no
 * reciben importes). Lee la base en uso (la demo con la simulación activa).
 *
 * Tipos de panel: admin (Admin programador), socio, vendedor, tecnico, asistente.
 */
final class PanelInicio
{
    /** @return array{tipo: string, bloques: array<string, mixed>} */
    public static function para(User $u): array
    {
        $rol = VistaPreviaRol::de($u) ?? Permisos::rol($u); // vista de trabajo elegida, si hay una
        $tipo = match ($rol) {
            'admin_programador' => 'admin',
            'socio', 'vendedor', 'tecnico', 'asistente' => $rol,
            default => 'sin_rol',
        };
        $puede = fn (string $c) => VistaPreviaRol::muestra($u, $c);
        $hoy = RelojNegocio::operativo()->setTimezone(CuentaCorriente::ZONA)->startOfDay(); // S9: hora virtual durante una corrida
        $b = [];

        if (in_array($tipo, ['admin', 'socio'], true)) {
            $b['resumen'] = self::resumen($puede);
            if ($puede('actividad.ver')) {
                $b['conectados'] = array_slice(array_map(fn ($p) => array_intersect_key($p, array_flip(['id', 'nombre', 'iniciales', 'rol_texto', 'estado', 'haciendo'])), Presencia::lista($u)), 0, 8);
                $b['actividad'] = CentroOperaciones::eventos($u, [], null, null, 8);
            }
            if ($puede('analisis.ver')) {
                $mes = $hoy->copy()->startOfMonth();
                [$antD, $antH] = [$mes->copy()->subMonth(), $mes->copy()->subMonth()->setDay(min($hoy->day, $mes->copy()->subMonth()->daysInMonth))];
                $b['finanzas'] = [
                    'hoy' => Indicadores::caja(...Indicadores::limites($hoy, $hoy)),
                    'mes' => Rendimiento::general($mes, $hoy, 'mes')['totales'],
                    'mes_anterior' => Rendimiento::general($antD, $antH, 'mes')['totales'],
                ];
                $b['rendimiento'] = [
                    'tecnicos' => array_slice(Rendimiento::tecnicos($mes, $hoy), 0, 6),
                    'vendedores' => array_slice(Rendimiento::vendedores($mes, $hoy), 0, 6),
                ];
            }
            if ($puede('inventario.ver')) {
                $b['inventario'] = self::inventario();
            }
            $b['alertas'] = self::alertas($u, $puede);
            $b['accesos'] = self::accesos($puede);
        }

        if ($tipo === 'vendedor') {
            $b['accesos'] = self::accesos($puede);
            $b['mis_ventas'] = self::misVentas($u, $hoy);
            $b['mis_ordenes'] = self::recibidas($u);
            $b['para_entregar'] = self::paraEntregar($u);
            $b['tareas'] = self::tareasVendedor();
            $b['rendimiento'] = Rendimiento::vendedores($hoy->copy()->startOfMonth(), $hoy, $u->id)[0] ?? null;
            $b['alertas'] = self::alertas($u, $puede);
        }

        if ($tipo === 'tecnico') {
            $disp = TableroTaller::disponibles(TableroTaller::consulta());
            $b['disponibles'] = ['cantidad' => (clone $disp)->count(), 'tarjetas' => TableroTaller::conEstrellas($disp->limit(4)->get()->map(fn ($o) => TableroTaller::tarjeta($o, $u))->all())];
            $mias = TableroTaller::misOrdenes($u);
            $b['mis_ordenes'] = [
                'asignadas' => count($mias['asignadas']), 'tomadas' => count($mias['tomadas']), 'en_proceso' => count($mias['en_proceso']),
                'pendientes' => count($mias['pendientes']), 'finalizadas' => count($mias['finalizadas']),
                'tarjetas' => array_slice(array_merge($mias['en_proceso'], $mias['pendientes']), 0, 6),
            ];
            $b['rendimiento'] = [
                'hoy' => Rendimiento::tecnicos($hoy, $hoy, $u->id)[0] ?? null,
                'semana' => Rendimiento::tecnicos($hoy->copy()->startOfWeek(), $hoy, $u->id)[0] ?? null,
            ];
            $b['alertas'] = self::alertas($u, $puede);
        }

        if ($tipo === 'asistente') {
            $b['accesos'] = self::accesos($puede);
            $b['para_entregar'] = self::paraEntregar($u);
            $b['mis_ordenes'] = self::recibidas($u);
            [$ini, $fin] = Indicadores::limites($hoy, $hoy);
            $b['hoy'] = [
                'recibidas' => DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->where('recibido_por', $u->id)->whereBetween('fecha_ingreso', [$ini, $fin])->count(),
                'entregas' => DB::table('orden_entregas')->where('entregado_por', $u->id)->whereBetween('fecha', [Indicadores::utc($ini), Indicadores::utc($fin)])->count(),
                'listas' => OrdenReparacion::query()->where('estado', 'listo_para_retirar')->count(),
            ];
            $b['alertas'] = self::alertas($u, $puede);
        }

        // Estadísticas propias (hoy, semana y mes) para todo rol: el taller a quien trabaja o toma órdenes, las ventas a quien
        // vende o recibe órdenes. Importes, solo a quien ya ve las ventas.
        if ($tipo !== 'sin_rol') {
            $b['mis_estadisticas'] = EstadisticasPersonas::persona($u, $hoy, $puede('ventas.ver')) + [
                'taller' => $puede('ordenes.trabajar') || $puede('ordenes.tomar'),
                'ventas' => $puede('ventas.crear') || $puede('ordenes.crear') || $puede('ordenes.entregar'),
            ];
        }

        // Órdenes listas o con presupuesto que todavía no se le avisaron al cliente (lista «Para avisar al cliente»).
        if ($tipo !== 'sin_rol' && $puede('ordenes.ver')) {
            $b['para_avisar'] = ClienteInformado::pendientesDeAviso($u);
        }

        // Etapa 22: primero lo que está a cargo del usuario (repara o supervisa) y lo que requiere
        // intervención; los paneles de cada rol siguen debajo, sin cambios.
        if ($tipo !== 'sin_rol' && $puede('ordenes.ver')) {
            $mias = TableroTaller::aCargo(TableroTaller::consulta(), $u);
            // Primero el trabajo en curso; lo terminado en el taller (listo o sin reparación) al final.
            $ordenes = $mias->getQuery()->orders ?? [];
            array_unshift($ordenes, ['type' => 'Raw', 'sql' => "CASE WHEN ordenes_reparacion.estado IN ('listo_para_retirar', 'sin_reparacion') THEN 1 ELSE 0 END"]);
            $mias->getQuery()->orders = $ordenes;
            $b = ['a_cargo' => [
                'cantidad' => (clone $mias)->reorder()->count(),
                'tarjetas' => TableroTaller::conEstrellas($mias->limit(6)->get()->map(fn ($o) => TableroTaller::tarjeta($o, $u))->all()),
                'intervencion' => TableroTaller::requierenIntervencion(TableroTaller::consulta(), $u)->reorder()->count(),
                'supervisa' => TableroTaller::muestraSupervision($u),
                // Quien toma órdenes ve «Mis órdenes» separadas (tomadas, asignadas, en pausa, listas y entregadas).
                'mis' => $puede('ordenes.tomar') || $puede('ordenes.trabajar') ? TableroTaller::misPendientes($u) : null,
            ]] + $b;
        }

        return ['tipo' => $tipo, 'bloques' => $b];
    }

    private static function resumen(callable $puede): array
    {
        $porEstado = OrdenReparacion::query()->selectRaw('estado, COUNT(*) AS n')->groupBy('estado')->pluck('n', 'estado');
        $hoy = RelojNegocio::operativo()->setTimezone(CuentaCorriente::ZONA);
        [$ini, $fin] = Indicadores::limites($hoy, $hoy);
        $ventas = DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin]);

        return [
            'grupos' => collect(OrdenReparacion::GRUPOS)->map(fn ($g, $k) => ['clave' => $k, 'texto' => $g['texto'],
                'cantidad' => collect($g['estados'])->sum(fn ($e) => (int) ($porEstado[$e] ?? 0))])->values()->all(),
            'atrasadas' => OrdenReparacion::query()->atrasadas()->count(),
            'disponibles' => TableroTaller::disponibles(OrdenReparacion::query())->count(),
            'ventas_hoy' => $puede('ventas.ver') ? ['cantidad' => (clone $ventas)->count(),
                'total' => $puede('inventario.precios') || $puede('analisis.ver') ? Dinero::normalizar((string) ((clone $ventas)->sum('total') ?: '0')) : null] : null,
        ];
    }

    private static function inventario(): array
    {
        $activos = ArticuloInventario::query()->where('activo', true)->whereNotNull('stock');

        return [
            'sin_stock' => (clone $activos)->where('stock', 0)->count(),
            'bajo' => (clone $activos)->where('stock_minimo', '>', 0)->where('stock', '>', 0)->whereColumn('stock', '<=', 'stock_minimo')->count(),
        ];
    }

    /** Alertas del rol: cada una con texto, nivel y enlace (solo lo que la persona puede abrir). */
    private static function alertas(User $u, callable $puede): array
    {
        $a = [];
        $atrasadas = OrdenReparacion::query()->atrasadas()
            ->when(Tecnicos::veComoTecnico($u), fn ($q) => $q->where('tecnico_id', $u->id))->count();
        if ($atrasadas > 0 && $puede('ordenes.ver')) {
            $a[] = ['nivel' => 'mal', 'texto' => "{$atrasadas} ".($atrasadas === 1 ? 'orden atrasada' : 'órdenes atrasadas'), 'ruta' => 'panel.ordenes.index', 'params' => ['vista' => 'atrasadas']];
        }
        if ($puede('ordenes.asignar') || $puede('auditoria.ver')) {
            $invalidas = count(Tecnicos::asignacionesInvalidas());
            if ($invalidas > 0) {
                $a[] = ['nivel' => 'alerta', 'texto' => "{$invalidas} ".($invalidas === 1 ? 'orden asignada' : 'órdenes asignadas').' a alguien que no es técnico activo', 'ruta' => 'panel.tablero', 'params' => []];
            }
        }
        // Etapa 18: pactos vencidos o por vencer, solicitudes por resolver y aclaraciones pedidas.
        if ($puede('ordenes.ver')) {
            $limite = RelojNegocio::operativo()->setTimezone(CuentaCorriente::ZONA)->addHours(Pactos::HORAS_PROXIMA)->format('Y-m-d H:i:s');
            $pactos = OrdenReparacion::query()->whereNotNull('fecha_pactada')->where('fecha_pactada', '<', $limite)
                ->whereNotIn('estado', ['listo_para_retirar', 'entregado', 'sin_reparacion', 'cancelado', 'abandonada'])
                ->when(Tecnicos::veComoTecnico($u), fn ($q) => $q->where('tecnico_id', $u->id))->count();
            if ($pactos > 0) {
                $a[] = ['nivel' => 'mal', 'texto' => "{$pactos} ".($pactos === 1 ? 'orden pactada vence' : 'órdenes pactadas vencen').' en las próximas 24 horas o ya vencieron', 'ruta' => 'panel.pactadas', 'params' => ['vista' => 'vencidas']];
            }
        }
        if ($puede('ordenes.pactar')) {
            $sol = OrdenSolicitud::query()->operables()->where('estado', 'pendiente')->count();
            if ($sol > 0) {
                $a[] = ['nivel' => 'alerta', 'texto' => "{$sol} ".($sol === 1 ? 'solicitud de cambio pendiente' : 'solicitudes de cambio pendientes'), 'ruta' => 'panel.pactadas', 'params' => []];
            }
        }
        if ($puede('ordenes.solicitar_cambio')) {
            $acl = OrdenSolicitud::query()->operables()->where('user_id', $u->id)->where('estado', 'aclaracion')->count();
            if ($acl > 0) {
                $a[] = ['nivel' => 'alerta', 'texto' => "Te piden una aclaración en {$acl} ".($acl === 1 ? 'solicitud' : 'solicitudes'), 'ruta' => 'panel.pactadas', 'params' => []];
            }
        }
        $viejas = OrdenReparacion::query()->where('estado', 'listo_para_retirar')->where('updated_at', '<', RelojNegocio::operativo()->subDays(30))->count();
        if ($viejas > 0 && ($puede('ordenes.entregar') || $puede('analisis.ver'))) {
            $a[] = ['nivel' => 'alerta', 'texto' => "{$viejas} ".($viejas === 1 ? 'equipo listo' : 'equipos listos').' sin retirar hace más de 30 días', 'ruta' => 'panel.ordenes.index', 'params' => ['estado' => 'listo_para_retirar']];
        }
        // Transferencias que «llegan más tarde»: se confirman (o se informa que no llegaron) en Caja del día.
        if (($puede('ventas.cobrar') || $puede('ordenes.cobrar')) && $puede('caja.cerrar') && ($tr = Transferencias::cantidadPendientes()) > 0) {
            $a[] = ['nivel' => 'alerta', 'texto' => "{$tr} ".($tr === 1 ? 'transferencia sin confirmar' : 'transferencias sin confirmar').': revisá si llegaron', 'ruta' => 'panel.caja_dia.index', 'params' => []];
        }
        if ($puede('inventario.ver')) {
            $sin = ArticuloInventario::query()->where('activo', true)->where('stock', 0)->count();
            if ($sin > 0) {
                $a[] = ['nivel' => 'alerta', 'texto' => "{$sin} ".($sin === 1 ? 'módulo sin stock' : 'módulos sin stock'), 'ruta' => 'panel.inventario', 'params' => []];
            }
        }

        return $a;
    }

    private static function accesos(callable $puede): array
    {
        $todos = [
            ['ventas.crear', 'panel.ventas.create', 'Nueva venta'],
            ['ordenes.crear', 'panel.ordenes.create', 'Nueva orden'],
            ['clientes.crear', 'panel.clientes.create', 'Nuevo cliente'],
            ['ordenes.ver', 'panel.tablero', 'Tablero del taller'],
            ['ordenes.ver', 'panel.pactadas', 'Órdenes pactadas'],
            ['analisis.ver', 'panel.analisis', 'Análisis e informes'],
            ['analisis.ver', 'panel.rendimiento', 'Rendimiento'],
            ['actividad.ver', 'panel.operaciones', 'Centro de operaciones'],
            ['usuarios.administrar', 'panel.usuarios.index', 'Usuarios y roles'],
            ['ajustes.negocio', 'panel.ajustes', 'Ajustes'],
        ];

        return collect($todos)->filter(fn ($x) => $puede($x[0]) && Route::has($x[1]))
            ->map(fn ($x) => ['ruta' => $x[1], 'texto' => $x[2]])->values()->all();
    }

    private static function misVentas(User $u, Carbon $hoy): array
    {
        [$ini, $fin] = Indicadores::limites($hoy, $hoy);
        $q = DB::table('ventas')->where('user_id', $u->id)->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin]);

        $res = [
            'cantidad' => (clone $q)->count(),
            'total' => Dinero::normalizar((string) ((clone $q)->sum('total') ?: '0')),
            'cobrado' => Indicadores::caja($ini, $fin, $u->id)['neto'],
            'ultimas' => DB::table('ventas')->tap(Papelera::sin('ventas'))->where('user_id', $u->id)->orderByDesc('fecha')->orderByDesc('id')->limit(5)->get(['id', 'numero', 'fecha', 'total', 'estado'])
                ->map(fn ($v) => ['id' => $v->id, 'numero' => $v->numero, 'fecha' => Carbon::parse($v->fecha)->format('d/m H:i'), 'total' => Dinero::normalizar((string) $v->total), 'estado' => $v->estado])->all(),
        ];
        // Caja, etapa D: sin el historial completo, las ventas de otros días no se abren.
        $abribles = HistorialVentas::abribles(array_column($res['ultimas'], 'id'), $u);
        $res['ultimas'] = array_map(fn ($v) => $v + ['abrible' => isset($abribles[$v['id']])], $res['ultimas']);

        return $res;
    }

    /** Equipos que se pueden entregar ya (quien atiende el mostrador). @return list<array<string, mixed>> */
    private static function paraEntregar(User $u): array
    {
        return TableroTaller::conEstrellas(TableroTaller::consulta()->whereIn('estado', OrdenReparacion::ENTREGABLES)->limit(8)->get()
            ->map(fn ($o) => TableroTaller::tarjeta($o, $u))->all());
    }

    private static function recibidas(User $u): array
    {
        $tarjetas = TableroTaller::recibidasPor($u);

        return [
            'cantidad' => $tarjetas->count(),
            'listas' => $tarjetas->where('columna', 'listas')->count(),
            'tarjetas' => $tarjetas->take(6)->values()->all(),
        ];
    }

    /** Tareas del vendedor: cotizaciones por enviar, aprobaciones pendientes y equipos listos para avisar. */
    private static function tareasVendedor(): array
    {
        $borradores = DB::table('orden_cotizaciones as c')->join('ordenes_reparacion as o', 'o.id', '=', 'c.orden_id')
            ->tap(Papelera::sin('o'))->where('c.estado', 'borrador')->whereNotIn('o.estado', ['entregado', 'cancelado', 'sin_reparacion', 'abandonada'])->count();
        $esperando = OrdenReparacion::query()->where('estado', 'esperando_aprobacion')
            ->whereDoesntHave('cotizaciones', fn ($q) => $q->where('estado', 'aprobada'))->count();
        $listas = OrdenReparacion::query()->where('estado', 'listo_para_retirar')->count();

        return array_values(array_filter([
            $borradores > 0 ? ['texto' => "{$borradores} ".($borradores === 1 ? 'cotización preparada' : 'cotizaciones preparadas').' sin enviar al cliente', 'ruta' => 'panel.tablero', 'params' => ['vista' => 'tablero']] : null,
            $esperando > 0 ? ['texto' => "{$esperando} ".($esperando === 1 ? 'orden espera' : 'órdenes esperan').' la respuesta del cliente', 'ruta' => 'panel.ordenes.index', 'params' => ['estado' => 'esperando_aprobacion']] : null,
            $listas > 0 ? ['texto' => "{$listas} ".($listas === 1 ? 'equipo listo' : 'equipos listos').' para retirar: avisar al cliente', 'ruta' => 'panel.ordenes.index', 'params' => ['estado' => 'listo_para_retirar']] : null,
        ]));
    }
}
