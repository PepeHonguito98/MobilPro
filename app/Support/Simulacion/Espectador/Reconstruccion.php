<?php

namespace App\Support\Simulacion\Espectador;

use App\Models\Dispositivo;
use App\Models\OrdenReparacion;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Clientes\CatalogoClientes;
use App\Support\Simulacion\Personal\CatalogoPersonal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Reconstrucción visual de una actividad de un empleado virtual (etapa R10).
 *
 * «escena»: la sección de MobilPro que usa la tarea, con los datos que el empleado tenía a la
 * vista (orden, cliente, cotización, artículo…). «pasos»: la secuencia acción → datos
 * consultados → decisión → acciones registradas → resultado → próxima acción, cada paso con su
 * hora virtual y el elemento de la pantalla al que apunta el cursor simulado.
 *
 * Todo sale de lo registrado (tareas, eventos y operaciones de la demo): es una SIMULACIÓN
 * VISUAL, no una grabación. Solo lee.
 */
final class Reconstruccion
{
    public function __construct(private readonly ConnectionInterface $db, private readonly string $zona, private readonly CarbonImmutable $t) {}

    public function escena(object $tarea): array
    {
        $datos = $this->datos($tarea);
        $def = Espectador::TAREAS[$tarea->tipo] ?? ['verbo' => $tarea->tipo, 'pantalla' => '—', 'sector' => 'administracion'];
        $campos = [];
        $tabla = null;
        $enlace = null;
        $titulo = $def['pantalla'];
        $ordenId = $tarea->sujeto_type === 'orden' ? (int) $tarea->sujeto_id : (int) ($datos['orden_id'] ?? 0);

        if ($ordenId > 0 && ($o = $this->db->table('ordenes_reparacion')->where('id', $ordenId)->first())) {
            $equipo = is_string($o->equipo_snapshot) ? (json_decode($o->equipo_snapshot, true) ?: []) : (array) ($o->equipo_snapshot ?? []);
            $cliente = is_string($o->cliente_snapshot) ? (json_decode($o->cliente_snapshot, true) ?: []) : (array) ($o->cliente_snapshot ?? []);
            $titulo .= ' · '.$o->numero;
            $campos[] = ['clave' => 'orden', 'etiqueta' => 'Orden', 'valor' => $o->numero];
            $campos[] = ['clave' => 'cliente', 'etiqueta' => 'Cliente', 'valor' => $cliente['nombre'] ?? '—']; // solo el nombre: nunca contactos
            $campos[] = ['clave' => 'equipo', 'etiqueta' => 'Equipo', 'valor' => Dispositivo::nombreVisible($equipo['marca'] ?? '', $equipo['modelo'] ?? '') ?: ($o->equipo_no_catalogado ?? 'Equipo sin identificar')];
            $campos[] = ['clave' => 'falla', 'etiqueta' => 'Falla declarada', 'valor' => $o->falla_declarada ?? '—'];
            $campos[] = ['clave' => 'estado', 'etiqueta' => 'Estado actual de la orden', 'valor' => OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado];
            if ($o->fecha_estimada) {
                $campos[] = ['clave' => 'estimada', 'etiqueta' => 'Fecha estimada', 'valor' => CarbonImmutable::parse((string) $o->fecha_estimada, 'UTC')->setTimezone($this->zona)->format('d/m/Y H:i')];
            }
            if (in_array($tarea->tipo, ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad'], true)
                && ($dg = $this->db->table('orden_diagnosticos')->where('orden_id', $ordenId)->orderByDesc('id')->first())) {
                $campos[] = ['clave' => 'diagnostico', 'etiqueta' => 'Diagnóstico', 'valor' => $dg->falla_encontrada ?? $dg->diagnostico ?? '—'];
            }
            if (in_array($tarea->tipo, ['cotizacion', 'aprobacion', 'reparacion', 'entrega'], true)
                && ($cot = $this->db->table('orden_cotizaciones')->where('orden_id', $ordenId)->orderByDesc('version')->orderByDesc('id')->first())) {
                $items = $this->db->table('orden_cotizacion_detalles')->where('cotizacion_id', $cot->id)->get();
                $tabla = ['titulo' => 'Cotización v'.$cot->version.' ('.$cot->estado.')', 'columnas' => ['Concepto', 'Cant.', 'Importe'],
                    'filas' => $items->map(fn ($x) => [$x->descripcion, (string) (float) $x->cantidad, Dinero::formatear(bcadd((string) $x->subtotal, '0', 2))])->values()->all(),
                    'total' => Dinero::formatear(bcadd((string) $cot->total, '0', 2))];
                $campos[] = ['clave' => 'cotizacion', 'etiqueta' => 'Total cotizado', 'valor' => $tabla['total']];
            }
            if ($tarea->tipo === 'reparacion') {
                $rep = $this->db->table('orden_repuestos')->where('orden_id', $ordenId)->whereNull('devuelto_at')->get();
                if ($rep->isNotEmpty()) {
                    $campos[] = ['clave' => 'repuestos', 'etiqueta' => 'Repuestos usados', 'valor' => $rep->pluck('descripcion')->implode(', ')];
                }
            }
            if ($tarea->tipo === 'entrega' && ($en = $this->db->table('orden_entregas')->where('orden_id', $ordenId)->orderByDesc('id')->first())) {
                $campos[] = ['clave' => 'cobro', 'etiqueta' => 'Importe final / pagado', 'valor' => Dinero::formatear(bcadd((string) $en->importe_final, '0', 2)).' / '.Dinero::formatear(bcadd((string) $en->importe_pagado, '0', 2))];
            }
            $enlace = ModoDemo::activo() ? ['texto' => 'Abrir la orden en MobilPro (base demo)', 'url' => route('panel.ordenes.show', $ordenId)] : null;
        }

        if ($tarea->sujeto_type === 'cliente_espera' && ($esp = $this->db->table('simulacion_clientes_espera')->where('id', $tarea->sujeto_id)->first())) {
            $cv = ! empty($esp->cliente_virtual_id) ? $this->db->table('simulacion_clientes_virtuales')->where('id', $esp->cliente_virtual_id)->first() : null;
            $pref = $cv && $cv->preferencias ? (is_string($cv->preferencias) ? json_decode($cv->preferencias, true) : (array) $cv->preferencias) : [];
            array_unshift($campos,
                ['clave' => 'cliente', 'etiqueta' => 'Cliente virtual', 'valor' => $cv ? $cv->nombre.' '.$cv->apellido.' ('.$cv->codigo.')' : 'Cliente en el mostrador'],
                ['clave' => 'motivo', 'etiqueta' => 'Viene a', 'valor' => match ($esp->motivo ?? $esp->tipo) {
                    'compra', 'venta' => 'Comprar', 'reparacion', 'recepcion' => 'Reparar un equipo', 'reclamo' => 'Reclamar', default => $esp->tipo
                }],
                ['clave' => 'espera', 'etiqueta' => 'Esperó', 'valor' => $esp->atendido ? CarbonImmutable::parse((string) $esp->llegada, 'UTC')->diffInMinutes(CarbonImmutable::parse((string) $esp->atendido, 'UTC')).' min' : '—'],
            );
            if ($cv) {
                $campos[] = ['clave' => 'presupuesto', 'etiqueta' => 'Presupuesto del cliente', 'valor' => Dinero::formatear(bcadd((string) $cv->presupuesto, '0', 2))];
                $campos[] = ['clave' => 'preferencia', 'etiqueta' => 'Preferencias', 'valor' => collect([CatalogoClientes::PRODUCTOS[$pref['producto'] ?? ''] ?? null, CatalogoClientes::MEDIOS[$pref['medio'] ?? ''] ?? null])->filter()->implode(' · ') ?: '—'];
                $campos[] = ['clave' => 'paciencia', 'etiqueta' => 'Paciencia', 'valor' => $cv->paciencia_min.' min'];
            }
            if ($tarea->tipo === 'reclamo' && $cv && ($rc = $this->db->table('simulacion_reclamos')->where('cliente_virtual_id', $cv->id)->orderByDesc('id')->first())) {
                $campos[] = ['clave' => 'reclamo', 'etiqueta' => 'Reclamo', 'valor' => ucfirst($rc->tipo).': '.$rc->motivo];
            }
        }
        if (! empty($datos['venta_id']) && ($v = $this->db->table('ventas')->where('id', (int) $datos['venta_id'])->first())) {
            $items = $this->db->table('venta_detalles')->where('venta_id', $v->id)->get();
            $tabla = ['titulo' => 'Venta '.$v->numero, 'columnas' => ['Producto', 'Cant.', 'Importe'],
                'filas' => $items->map(fn ($x) => [$x->descripcion, (string) (float) $x->cantidad, Dinero::formatear(bcadd((string) $x->subtotal, '0', 2))])->values()->all(),
                'total' => Dinero::formatear(bcadd((string) $v->total, '0', 2))];
            $campos[] = ['clave' => 'venta', 'etiqueta' => 'Venta', 'valor' => $v->numero.' · '.$tabla['total']];
            $enlace = ModoDemo::activo() ? ['texto' => 'Abrir la venta en MobilPro (base demo)', 'url' => route('panel.ventas.show', $v->id)] : null;
        }
        if ($tarea->sujeto_type === 'articulo' && ($a = $this->db->table('articulos_inventario')->where('id', $tarea->sujeto_id)->first())) {
            $campos[] = ['clave' => 'articulo', 'etiqueta' => 'Artículo', 'valor' => trim(($a->marca ?? '').' '.($a->modelo ?? '').' '.($a->descripcion ?? '')) ?: ($a->codigo ?? '—')];
            $campos[] = ['clave' => 'stock', 'etiqueta' => 'Stock actual / mínimo', 'valor' => ((int) $a->stock).' / '.((int) $a->stock_minimo)];
        }
        if ($tarea->sujeto_type === 'tarea' && ($otra = $this->db->table('simulacion_empleado_tareas')->where('id', $tarea->sujeto_id)->first())) {
            $quien = $this->db->table('simulacion_empleados')->where('id', $otra->empleado_id)->first();
            $campos[] = ['clave' => 'companero', 'etiqueta' => 'Compañero que pidió ayuda', 'valor' => $quien ? $quien->nombre.' '.$quien->apellido : '—'];
            $campos[] = ['clave' => 'tarea', 'etiqueta' => 'Su tarea', 'valor' => CatalogoPersonal::TAREAS[$otra->tipo]['texto'] ?? $otra->tipo];
        }
        if ($campos === []) {
            $campos[] = ['clave' => 'tarea', 'etiqueta' => 'Tarea', 'valor' => CatalogoPersonal::TAREAS[$tarea->tipo]['texto'] ?? $tarea->tipo];
        }
        $campos[] = ['clave' => 'resultado', 'etiqueta' => 'Resultado', 'valor' => $tarea->resultado ?? ($tarea->fin ? '—' : 'En curso')];

        return ['tipo' => $tarea->tipo, 'verbo' => $def['verbo'], 'pantalla' => $def['pantalla'], 'titulo' => $titulo, 'sector' => $def['sector'],
            'campos' => $campos, 'tabla' => $tabla, 'enlace' => $enlace, 'suficiente' => count($campos) > 2];
    }

    /** Secuencia de la tarea, cada paso con hora virtual y destino del cursor simulado. */
    public function pasos(object $tarea, ?object $siguiente): array
    {
        $datos = $this->datos($tarea);
        $def = Espectador::TAREAS[$tarea->tipo] ?? ['verbo' => $tarea->tipo, 'pantalla' => '—'];
        $inicio = CarbonImmutable::parse((string) $tarea->inicio, 'UTC');
        $fin = $tarea->fin ? CarbonImmutable::parse((string) $tarea->fin, 'UTC') : null;
        $hasta = $fin ?? ($tarea->fin_previsto ? CarbonImmutable::parse((string) $tarea->fin_previsto, 'UTC') : $this->t);
        $dur = max(60, $inicio->diffInSeconds($hasta));
        $en = fn (float $f) => $inicio->addSeconds((int) round($dur * $f));
        $escena = $this->escena($tarea);
        $claves = collect($escena['campos'])->pluck('clave')->reject(fn ($k) => $k === 'resultado')->values();
        $pasos = [];
        $pasos[] = $this->paso('inicio', 'Acción iniciada', ($def['verbo'] ?? $tarea->tipo).': abre «'.$def['pantalla'].'».', $inicio, 'pantalla');
        $pasos[] = $this->paso('consulta', 'Datos consultados', 'Revisa: '.collect($escena['campos'])->reject(fn ($c) => $c['clave'] === 'resultado')->pluck('etiqueta')->implode(', ').'.',
            $en(0.1), $claves->first() ?? 'pantalla', $claves->take(4)->all());

        // Acciones que el motor registró durante la tarea (vinculadas por tarea, o por sujeto y hora).
        foreach ($this->eventos($tarea, $inicio, $hasta) as $ev) {
            $pasos[] = $this->paso('accion', 'Acción registrada', $ev->accion.($ev->resultado ? ' — '.$ev->resultado : ''),
                CarbonImmutable::parse((string) $ev->hora, $this->zona)->utc(), 'boton', [], $ev->codigo);
        }
        if ($tarea->requiere_intervencion) {
            $pasos[] = $this->paso('ayuda', 'Solicita ayuda', 'La tarea supera su autonomía o experiencia: pide ayuda a un supervisor.', $en(0.3), 'ayuda');
            if ($tarea->intervencion_resuelta) {
                $quien = $tarea->intervencion_por ? $this->db->table('simulacion_empleados')->where('id', $tarea->intervencion_por)->first() : null;
                $pasos[] = $this->paso('ayuda', 'Recibe ayuda', ($quien ? $quien->nombre.' '.$quien->apellido : 'Un compañero').' resuelve la consulta y sigue con la tarea.',
                    CarbonImmutable::parse((string) $tarea->intervencion_resuelta, 'UTC'), 'ayuda');
            } elseif (($datos['sin_ayuda'] ?? false) === true) {
                $pasos[] = $this->paso('ayuda', 'Sigue sin ayuda', 'Nadie pudo ayudarlo a tiempo: resolvió por su cuenta.', $en(0.5), 'ayuda');
            }
        }
        if ($fin !== null) {
            if (($d = $this->decision($tarea, $datos)) !== null) {
                $pasos[] = $this->paso('decision', 'Decisión tomada', $d, $en(0.85), 'boton');
            }
            $pasos[] = $this->paso('resultado', $tarea->estado === 'fallida' ? 'Resultado: rechazada' : 'Resultado',
                ($tarea->resultado ?? 'Terminada').($tarea->importe !== null ? ' · '.Dinero::formatear(bcadd((string) $tarea->importe, '0', 2)) : '')
                .($tarea->con_error ? ' · Cometió un error (dato de la simulación)' : ''), $fin, 'resultado');
            $pasos[] = $this->paso('duracion', 'Duración', ((int) $tarea->minutos_reales).' min (estimados '.((int) $tarea->minutos_estimados).' min).', $fin, 'resultado');
            $pasos[] = $this->paso('proxima', 'Próxima acción', $siguiente
                ? ((Espectador::TAREAS[$siguiente->tipo]['verbo'] ?? $siguiente->tipo).' a las '.CarbonImmutable::parse((string) $siguiente->inicio, 'UTC')->setTimezone($this->zona)->format('H:i').'.')
                : 'Queda esperando trabajo.', $fin, 'pantalla');
        } else {
            $pasos[] = $this->paso('en_curso', 'En curso', 'Sigue trabajando'.($tarea->fin_previsto ? '; termina cerca de las '.CarbonImmutable::parse((string) $tarea->fin_previsto, 'UTC')->setTimezone($this->zona)->format('H:i') : '').'.',
                $this->t, 'pantalla');
        }
        // Nada posterior al momento que se está viendo (el paso «en curso» marca ese momento).
        $pasos = array_values(array_filter($pasos, fn ($p) => $p['instante_utc'] <= $this->t->utc()->format('Y-m-d H:i:s') || $p['tipo'] === 'en_curso'));
        usort($pasos, fn ($a, $b) => [$a['instante_utc'], $a['orden']] <=> [$b['instante_utc'], $b['orden']]);

        return array_map(fn ($p, $n) => array_diff_key($p, ['instante_utc' => 1]) + ['numero' => $n + 1], $pasos, array_keys($pasos));
    }

    private function eventos(object $tarea, CarbonImmutable $inicio, CarbonImmutable $hasta)
    {
        $porTarea = $this->db->table('simulacion_eventos')->where('tarea_id', $tarea->id)->orderBy('hora')->orderBy('id')->get();
        if ($porTarea->isNotEmpty()) {
            return $porTarea;
        }
        $datos = $this->datos($tarea);
        [$tipo, $id] = $tarea->sujeto_type === 'orden' ? ['orden', $tarea->sujeto_id]
            : (! empty($datos['venta_id']) ? ['venta', $datos['venta_id']] : (! empty($datos['orden_id']) ? ['orden', $datos['orden_id']] : [null, null]));
        if ($tipo === null) {
            return collect();
        }
        $l = fn (CarbonImmutable $t) => $t->setTimezone($this->zona)->format('Y-m-d H:i:s');

        return $this->db->table('simulacion_eventos')->where('corrida_id', $tarea->corrida_id)->where('sujeto_type', $tipo)->where('sujeto_id', $id)
            ->whereBetween('hora', [$l($inicio), $l($hasta->addMinute())])->whereNotNull('codigo')->orderBy('hora')->orderBy('id')->limit(12)->get();
    }

    private function decision(object $tarea, array $datos): ?string
    {
        return match ($tarea->tipo) {
            'venta' => array_key_exists('concretada', $datos) ? ($datos['concretada'] ? 'El cliente acepta: se confirma la venta.' : 'El cliente no compra: no se registra la venta.') : null,
            'aprobacion' => array_key_exists('aprobada', $datos) ? ($datos['aprobada'] ? 'El cliente aprueba la cotización.' : 'El cliente rechaza la cotización.') : null,
            'recepcion' => array_key_exists('dejo', $datos) && $datos['dejo'] === false ? 'El cliente decide no dejar el equipo.' : (! empty($datos['orden']) ? 'Se recibe el equipo y se crea la orden '.$datos['orden'].'.' : null),
            'reparacion' => array_key_exists('defecto', $datos) ? ($datos['defecto'] ? 'Da la reparación por terminada (quedó un defecto).' : 'Da la reparación por terminada.') : 'Da la reparación por terminada.',
            'control_calidad' => $tarea->con_error ? 'Aprueba el control sin notar el problema.' : 'Revisa el equipo y decide según las pruebas.',
            'cotizacion' => 'Arma la cotización con mano de obra y repuestos.',
            'mercaderia' => 'Decide reponer el artículo con stock bajo.',
            default => null,
        };
    }

    private function paso(string $tipo, string $titulo, string $texto, CarbonImmutable $t, string $objetivo, array $campos = [], ?string $codigo = null): array
    {
        $orden = ['inicio' => 0, 'consulta' => 1, 'ayuda' => 2, 'accion' => 3, 'decision' => 4, 'resultado' => 5, 'duracion' => 6, 'proxima' => 7, 'en_curso' => 8][$tipo] ?? 5;

        return ['tipo' => $tipo, 'titulo' => $titulo, 'texto' => $texto, 'hora' => $t->setTimezone($this->zona)->format('Y-m-d H:i'), 'instante_utc' => $t->utc()->format('Y-m-d H:i:s'),
            'orden' => $orden, 'objetivo' => $objetivo, 'campos' => $campos, 'codigo' => $codigo];
    }

    private function datos(object $tarea): array
    {
        return is_string($tarea->datos) ? (json_decode($tarea->datos, true) ?: []) : (array) ($tarea->datos ?? []);
    }
}
