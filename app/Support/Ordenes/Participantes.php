<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 22: participantes de una orden.
 *
 * No hay un registro aparte: la participación sale de los historiales que ya guardan quién
 * hizo cada cosa (recepción, estados, asignaciones, pacto, equipo, diagnóstico, pruebas,
 * cotizaciones, repuestos, fotos, pagos, calidad, solicitudes, cambios de datos, notas y
 * entrega). Así nadie puede «borrar» su participación y no se duplica información.
 */
final class Participantes
{
    /** @return list<array{user_id: int, tipo: string, texto: string, fecha: Carbon}> */
    public static function intervenciones(OrdenReparacion $o): array
    {
        $id = $o->id;
        $res = [];
        $utc = fn ($v) => $v === null ? null : Carbon::parse($v, 'UTC');
        $local = fn ($v) => $v === null ? null : Carbon::parse($v, CuentaCorriente::ZONA)->utc();
        $agregar = function ($user, string $tipo, string $texto, ?Carbon $fecha) use (&$res) {
            if ($user !== null && $fecha !== null) {
                $res[] = ['user_id' => (int) $user, 'tipo' => $tipo, 'texto' => $texto, 'fecha' => $fecha];
            }
        };

        $agregar($o->recibido_por, 'recepcion', 'Recibió el equipo', $local($o->fecha_ingreso));
        foreach (DB::table('orden_estados_historial')->where('orden_id', $id)->get(['user_id', 'estado_anterior', 'estado_nuevo', 'created_at']) as $h) {
            if ($h->estado_anterior !== null) {
                $agregar($h->user_id, 'estado', 'Cambió el estado a «'.(OrdenReparacion::ESTADOS[$h->estado_nuevo] ?? $h->estado_nuevo).'»', $utc($h->created_at));
            }
        }
        $acciones = ['asignar' => 'Asignó la orden', 'tomar' => 'Tomó la orden', 'liberar' => 'Liberó la orden', 'quitar' => 'Quitó el técnico', 'traspasar' => 'Pasó la orden a otro técnico'];
        foreach (DB::table('orden_asignaciones')->where('orden_id', $id)->get(['user_id', 'accion', 'created_at']) as $a) {
            $agregar($a->user_id, 'asignacion', $acciones[$a->accion] ?? $a->accion, $utc($a->created_at));
        }
        foreach (DB::table('orden_pacto_historial')->where('orden_id', $id)->where('campo', '!=', 'solicitud')->get(['user_id', 'campo', 'created_at']) as $p) {
            $agregar($p->user_id, 'pacto', 'Cambió el pacto ('.str_replace('_', ' ', $p->campo).')', $utc($p->created_at));
        }
        foreach (DB::table('orden_diagnosticos')->where('orden_id', $id)->get(['tecnico_id', 'created_at']) as $d) {
            $agregar($d->tecnico_id, 'diagnostico', 'Registró un diagnóstico', $utc($d->created_at));
        }
        foreach (DB::table('orden_pruebas')->where('orden_id', $id)->get(['user_id', 'prueba', 'resultado', 'created_at']) as $p) {
            $agregar($p->user_id, 'prueba', "Prueba: {$p->prueba} ({$p->resultado})", $utc($p->created_at));
        }
        foreach (DB::table('orden_cotizaciones')->where('orden_id', $id)->get(['user_id', 'created_at']) as $c) {
            $agregar($c->user_id, 'cotizacion', 'Preparó una cotización', $utc($c->created_at));
        }
        foreach (DB::table('orden_repuestos')->where('orden_id', $id)->get(['user_id', 'created_at']) as $r) {
            $agregar($r->user_id, 'repuesto', 'Usó un repuesto', $utc($r->created_at));
        }
        foreach (DB::table('orden_adjuntos')->where('orden_id', $id)->get(['user_id', 'created_at']) as $a) {
            $agregar($a->user_id, 'adjunto', 'Agregó una foto o adjunto', $utc($a->created_at));
        }
        foreach (DB::table('orden_entregas')->where('orden_id', $id)->get(['entregado_por', 'created_at']) as $e) {
            $agregar($e->entregado_por, 'entrega', 'Entregó el equipo', $utc($e->created_at));
        }
        foreach (DB::table('orden_solicitudes')->where('orden_id', $id)->get(['user_id', 'resuelto_por', 'estado', 'created_at', 'resuelto_at']) as $s) {
            $agregar($s->user_id, 'solicitud', 'Pidió un cambio', $utc($s->created_at));
            $agregar($s->resuelto_por, 'solicitud', $s->estado === 'aprobada' ? 'Aprobó una solicitud' : 'Resolvió una solicitud', $utc($s->resuelto_at));
        }
        if (Correcciones::migrada()) {
            foreach (DB::table('orden_equipo_cambios')->where('orden_id', $id)->get(['user_id', 'accion', 'campo', 'created_at']) as $c) {
                $agregar($c->user_id, 'equipo', $c->accion === 'confirmar' ? 'Verificó los datos del equipo'
                    : 'Corrigió '.mb_strtolower(VerificacionEquipo::CAMPOS[$c->campo] ?? (string) $c->campo), $utc($c->created_at));
            }
            foreach (DB::table('orden_controles_calidad')->where('orden_id', $id)->get(['user_id', 'resultado', 'created_at']) as $c) {
                $agregar($c->user_id, 'calidad', "Control de calidad ({$c->resultado})", $utc($c->created_at));
            }
            foreach (DB::table('orden_pagos')->where('orden_id', $id)->get(['user_id', 'created_at']) as $p) {
                $agregar($p->user_id, 'pago', 'Registró un pago', $utc($p->created_at));
            }
        }
        if (Etapa22::migrada()) {
            foreach (DB::table('orden_cambios')->where('orden_id', $id)->where('campo', '!=', 'solicitud')->get(['user_id', 'campo', 'created_at']) as $c) {
                $agregar($c->user_id, 'dato', 'Cambió «'.DatosProtegidos::etiqueta($c->campo).'»', $utc($c->created_at));
            }
            foreach (DB::table('orden_notas')->where('orden_id', $id)->get(['user_id', 'created_at']) as $n) {
                $agregar($n->user_id, 'nota', 'Agregó una observación', $utc($n->created_at));
            }
        }
        usort($res, fn ($a, $b) => $b['fecha'] <=> $a['fecha']);

        return $res;
    }

    /**
     * Participantes agrupados (con su rol, nivel, cantidad y última intervención) y la
     * línea de tiempo reciente.
     *
     * @return array{personas: list<array<string, mixed>>, linea: list<array<string, mixed>>}
     */
    public static function paraMostrar(OrdenReparacion $o): array
    {
        $todas = self::intervenciones($o);
        $usuarios = User::query()->whereIn('id', array_unique(array_merge(array_column($todas, 'user_id'), array_filter([$o->tecnico_id, $o->responsable_id]))))
            ->get(['id', 'name', 'activo'])->keyBy('id');
        $fmt = fn (Carbon $f) => $f->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i');
        $grupos = [];
        foreach ($todas as $i) {
            $g = &$grupos[$i['user_id']];
            $g ??= ['cantidad' => 0, 'ultima' => $i['fecha'], 'primera' => $i['fecha'], 'tipos' => []];
            $g['cantidad']++;
            $g['primera'] = $i['fecha'];
            $g['tipos'][$i['tipo']] = true;
            unset($g);
        }
        foreach (array_filter([$o->tecnico_id, $o->responsable_id]) as $uid) {
            $grupos[$uid] ??= ['cantidad' => 0, 'ultima' => null, 'primera' => null, 'tipos' => []];
        }
        $personas = [];
        foreach ($grupos as $uid => $g) {
            $u = $usuarios->get($uid);
            $rol = $u ? Permisos::rol($u) : null;
            $personas[] = [
                'id' => $uid, 'nombre' => $u?->name ?? "Usuario #{$uid}",
                'rol' => $rol ? (Permisos::ROLES[$rol][0] ?? $rol) : null,
                'nivel' => Jerarquia::nivel($u),
                'roles_orden' => array_values(array_filter([
                    $o->tecnico_id === $uid ? 'Técnico a cargo' : null,
                    $o->responsable_id === $uid ? 'Responsable' : null,
                    $o->recibido_por === $uid ? 'Recibió' : null,
                ])),
                'cantidad' => $g['cantidad'],
                'ultima' => $g['ultima'] ? $fmt($g['ultima']) : null,
                'primera' => $g['primera'] ? $fmt($g['primera']) : null,
            ];
        }
        usort($personas, fn ($a, $b) => [count($b['roles_orden']) > 0, $b['cantidad']] <=> [count($a['roles_orden']) > 0, $a['cantidad']]);

        return [
            'personas' => $personas,
            'linea' => array_map(fn ($i) => ['usuario' => $usuarios->get($i['user_id'])?->name ?? "Usuario #{$i['user_id']}", 'tipo' => $i['tipo'],
                'texto' => $i['texto'], 'fecha' => $fmt($i['fecha'])], array_slice($todas, 0, 80)),
        ];
    }
}
