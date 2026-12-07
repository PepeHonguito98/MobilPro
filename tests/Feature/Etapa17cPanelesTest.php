<?php

/**
 * Etapa 17C — Paneles de inicio por rol: cada rol recibe sus bloques y nada más; técnico y
 * asistente nunca reciben importes.
 */

use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->vendedor = e17Usuario('vendedor');
});

/** Claves de importes en cualquier nivel del arreglo. */
function e17cClavesDinero(array $datos): array
{
    $dinero = ['total', 'vendido', 'cobrado', 'neto', 'devuelto', 'ventas_hoy', 'finanzas', 'ticket', 'importe', 'precio'];
    $halladas = [];
    $recorrer = function ($d) use (&$recorrer, &$halladas, $dinero) {
        foreach ($d as $k => $v) {
            if (is_string($k) && in_array($k, $dinero, true)) {
                $halladas[] = $k;
            }
            if (is_array($v)) {
                $recorrer($v);
            }
        }
    };
    $recorrer($datos);

    return array_values(array_unique($halladas));
}

test('cada rol recibe su panel con los bloques que le corresponden', function (string $rol, string $tipo, array $bloques, array $ausentes) {
    e17Orden($this->vendedor);
    $u = e17Usuario($rol);
    $this->actingAs($u)->get(route('panel'))->assertOk()
        ->assertInertia(function (Assert $p) use ($tipo, $bloques, $ausentes) {
            $p->component('Panel/Inicio')->where('panel.tipo', $tipo);
            foreach ($bloques as $bq) {
                $p->has("panel.bloques.{$bq}");
            }
            foreach ($ausentes as $bq) {
                $p->missing("panel.bloques.{$bq}");
            }
        });
})->with([
    'admin' => ['admin_programador', 'admin', ['resumen', 'conectados', 'actividad', 'finanzas', 'rendimiento', 'inventario', 'alertas', 'accesos'], ['disponibles']],
    'socio' => ['socio', 'socio', ['resumen', 'conectados', 'actividad', 'finanzas', 'rendimiento', 'inventario', 'alertas'], ['disponibles', 'mis_ventas']],
    'vendedor' => ['vendedor', 'vendedor', ['accesos', 'mis_ventas', 'mis_ordenes', 'tareas', 'alertas'], ['finanzas', 'conectados', 'disponibles']],
    'técnico' => ['tecnico', 'tecnico', ['disponibles', 'mis_ordenes', 'rendimiento', 'alertas'], ['finanzas', 'resumen', 'mis_ventas', 'conectados']],
    'asistente' => ['asistente', 'asistente', ['accesos', 'para_entregar', 'mis_ordenes', 'hoy', 'alertas'], ['finanzas', 'resumen', 'mis_ventas']],
]);

test('técnico y asistente no reciben importes en su panel', function (string $rol) {
    e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '20000']);
    $u = e17Usuario($rol);
    $panel = null;
    $this->actingAs($u)->get(route('panel'))->assertInertia(function (Assert $p) use (&$panel) {
        $panel = $p->toArray()['props']['panel'];
    });
    expect(e17cClavesDinero($panel['bloques']))->toBe([]);
})->with(['tecnico', 'asistente']);

test('una cuenta sin rol ve el aviso y ningún bloque', function () {
    $this->actingAs(e17Usuario(null))->get(route('panel'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('panel.tipo', 'sin_rol')->where('panel.bloques', []));
});

test('el técnico ve sus disponibles y sus órdenes en el inicio', function () {
    $tec = e17Usuario('tecnico');
    $o = e17Orden($this->vendedor);
    $this->actingAs($tec)->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('panel.bloques.disponibles.cantidad', 1)->where('panel.bloques.mis_ordenes.en_proceso', 0));
    $this->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $this->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('panel.bloques.disponibles.cantidad', 0)->where('panel.bloques.mis_ordenes.tomadas', 1)->where('panel.bloques.mis_ordenes.en_proceso', 1)->where('panel.bloques.mis_ordenes.pendientes', 0));
});
