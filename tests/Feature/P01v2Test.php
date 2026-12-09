<?php

/**
 * P01 — nueva versión integral (recepción simplificada, precio y seña unificados, tipo de orden,
 * pantalla de trabajo, chat interno, entrega y listado de entregadas).
 *
 * SQLite en memoria; todo por las rutas reales. Cubre los 24 escenarios de validación que tienen
 * comportamiento en el servidor (lo que es solo de pantalla se verifica con tsc/build y a mano).
 */

use App\Models\ArticuloInventario;
use App\Models\ChatMensaje;
use App\Models\ClienteMovimiento;
use App\Models\InventarioMovimiento;
use App\Models\MedioPago;
use App\Models\OrdenCotizacion;
use App\Models\OrdenEntrega;
use App\Models\OrdenNota;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\FlujoOrden;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->medio = MedioPago::claves()[0];
});

function p2Como($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

/** Lleva una orden con precio fijo a «Lista para retirar» (ORDEN LISTA con OK). */
function p2Lista(OrdenReparacion $o, $quien, string $trabajo = 'Cambio de batería'): OrdenReparacion
{
    p2Como($quien)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p2Como($quien)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => $trabajo])->assertSessionHasNoErrors();

    return $o->fresh();
}

test('1–4: se crean órdenes a cotizar, con precio fijo, aproximado y máximo; la modalidad define el precio informado', function () {
    $cot = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    $fijo = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']);
    $rango = e17Orden($this->vendedor, ['precio_modalidad' => 'rango', 'precio_desde' => '20000', 'precio_hasta' => '35000']);
    $max = e17Orden($this->vendedor, ['precio_modalidad' => 'maximo', 'precio_hasta' => '50000']);

    // «A cotizar» se guarda sin modalidad ni precio (como siempre).
    expect($cot->precio_modalidad)->toBeNull()->and($cot->textoPrecio())->toBeNull()
        ->and($fijo->precio_modalidad)->toBe('fijo')->and($fijo->textoPrecio())->toContain('30.000')
        ->and($rango->precio_modalidad)->toBe('rango')->and($rango->textoPrecio())->toContain('20.000')->and($rango->textoPrecio())->toContain('35.000')
        ->and($max->precio_modalidad)->toBe('maximo')->and($max->textoPrecio())->toContain('50.000');

    // Ninguna modalidad crea cobros ni cargos por sí sola (el precio informado no es un pago).
    expect(OrdenPago::query()->count())->toBe(0)->and(ClienteMovimiento::query()->count())->toBe(0);
});

test('5: la seña se registra una sola vez como pago y el resto queda pendiente (no se confunde con el precio)', function () {
    $o = e17Orden($this->programador, ['precio_modalidad' => 'fijo', 'precio_desde' => '40000', 'pago_inicial_importe' => '10000', 'pago_inicial_medio' => $this->medio]);
    expect(OrdenPago::query()->where('orden_id', $o->id)->count())->toBe(1)
        ->and((float) OrdenPago::query()->where('orden_id', $o->id)->sole()->importe)->toBe(10000.0)
        ->and($o->precio_desde)->toBe('40000.00');

    // Al terminar se carga el precio (una vez) y el saldo es precio − seña.
    $o = p2Lista($o, $this->programador);
    expect(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('30000.00')
        ->and(OrdenPago::query()->where('orden_id', $o->id)->count())->toBe(1);
});

test('6: el comprobante para WhatsApp lleva lo necesario para el chat del cliente y nunca datos de acceso', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000', 'desbloqueo' => 'pin', 'credencial_valor' => '4512', 'credencial_consentimiento' => true]);
    p2Como($this->programador)->get(route('panel.ordenes.show', $o))->assertInertia(function (Assert $p) {
        $p->has('orden.para_cliente.whatsapp')->where('orden.para_cliente.numero', fn ($n) => is_string($n));
        $json = json_encode($p->toArray()['props']['orden']['para_cliente']);
        expect($json)->not->toContain('4512');
    });
});

test('7–8: tipo de orden — diagnóstico y cotización sin precio; reparación autorizada con precio fijo o autorización previa', function () {
    $diag = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    $fijo = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '25000']);
    $previa = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar', 'autorizacion_previa_importe' => '60000', 'autorizacion_previa_detalle' => 'Cambio de módulo']);

    expect(FlujoOrden::tieneAutorizacion($diag))->toBeFalse()
        ->and(FlujoOrden::tieneAutorizacion($fijo))->toBeTrue()
        ->and(FlujoOrden::tieneAutorizacion($previa))->toBeTrue();
    p2Como($this->programador)->get(route('panel.ordenes.show', $diag))->assertInertia(fn (Assert $p) => $p->where('orden.p01.autorizada', false));
    p2Como($this->programador)->get(route('panel.ordenes.show', $previa))->assertInertia(fn (Assert $p) => $p->where('orden.p01.autorizada', true));
});

test('9–13: diagnóstico, aprobación, repuestos y ORDEN LISTA con OK pasan directo a «Lista para retirar»', function () {
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 5, 'activo' => true, 'calidad' => 'OLED']);
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p2Como($this->programador)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p2Como($this->programador)->post(route('panel.ordenes.diagnostico-precio', $o), ['diagnostico' => 'Batería agotada', 'precio' => '30000', 'confirmar_equipo' => true])
        ->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('esperando_aprobacion');
    p2Como($this->programador)->post(route('panel.ordenes.aprobar', $o))->assertSessionHasNoErrors();
    expect(FlujoOrden::tieneAutorizacion($o->fresh()))->toBeTrue();

    p2Como($this->programador)->post(route('panel.ordenes.cerrar', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de batería', 'repuestos' => [['articulo_inventario_id' => $articulo->id, 'cantidad' => 1]],
    ])->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('listo_para_retirar')
        ->and($articulo->fresh()->stock)->toBe(4)
        ->and(InventarioMovimiento::query()->where('tipo', 'uso_reparacion')->count())->toBe(1)
        ->and(OrdenCotizacion::query()->where('orden_id', $o->id)->count())->toBe(1)
        ->and(ClienteMovimiento::query()->where('tipo', 'cargo')->count())->toBe(1);
});

test('14–15: el chat de la orden son sus observaciones internas (con autor y hora) y lo ven los demás', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p2Como($this->tecnico)->postJson(route('panel.ordenes.chat.enviar', $o), ['texto' => 'Le falta el tornillo inferior'])->assertOk()
        ->assertJsonPath('mensajes.0.texto', 'Le falta el tornillo inferior')->assertJsonPath('mensajes.0.propio', true);
    expect(OrdenNota::query()->where('orden_id', $o->id)->sole()->user_id)->toBe($this->tecnico->id);

    p2Como($this->programador)->getJson(route('panel.ordenes.chat', $o))->assertOk()
        ->assertJsonPath('mensajes.0.usuario', 'Técnico Uno')->assertJsonPath('mensajes.0.propio', false)
        ->assertJsonPath('mensajes.0.fecha', fn ($f) => is_string($f) && strlen($f) === 16);

    // La ruta anterior de observaciones sigue funcionando y aparece en el mismo chat.
    p2Como($this->programador)->post(route('panel.ordenes.notas', $o), ['texto' => 'Avisar al cliente'])->assertSessionHasNoErrors();
    p2Como($this->tecnico)->getJson(route('panel.ordenes.chat', $o))->assertJsonCount(2, 'mensajes');

    // Vacío no se guarda.
    p2Como($this->tecnico)->postJson(route('panel.ordenes.chat.enviar', $o), ['texto' => '   '])->assertStatus(422);
    expect(OrdenNota::query()->count())->toBe(2);
});

test('16: chat global con mensajes y avisos persistidos; incluye las notas de las órdenes; los avisos los manda quien supervisa', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p2Como($this->tecnico)->postJson(route('panel.ordenes.chat.enviar', $o), ['texto' => 'Nota de la orden'])->assertOk();
    $this->travel(1)->seconds();
    p2Como($this->vendedor)->postJson(route('panel.chat.enviar'), ['texto' => 'Hola equipo'])->assertOk();
    $this->travel(1)->seconds();
    p2Como($this->vendedor)->postJson(route('panel.chat.enviar'), ['texto' => 'Aviso falso', 'tipo' => 'aviso'])->assertStatus(422);
    p2Como($this->programador)->postJson(route('panel.chat.enviar'), ['texto' => 'Mañana cerramos a las 13', 'tipo' => 'aviso'])->assertOk();

    expect(ChatMensaje::query()->count())->toBe(2)->and(ChatMensaje::query()->where('tipo', 'aviso')->sole()->user_id)->toBe($this->programador->id);
    $r = p2Como($this->tecnico)->getJson(route('panel.chat.mensajes'))->assertOk()->json('mensajes');
    expect(collect($r)->pluck('texto')->all())->toBe(['Nota de la orden', 'Hola equipo', 'Mañana cerramos a las 13'])
        ->and(collect($r)->firstWhere('texto', 'Nota de la orden')['orden']['numero'])->toBe($o->numero)
        ->and(collect($r)->firstWhere('tipo', 'aviso')['usuario'])->toBe('Programador');

    p2Como($this->programador)->get(route('panel.chat'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Chat/Index')->where('puede_avisar', true)->where('disponible', true)->has('mensajes', 3));
    // Sin sesión no hay chat.
    auth()->forgetGuards();
    app('auth')->guard('web')->logout();
    $this->getJson(route('panel.chat.mensajes'))->assertStatus(403);
});

test('17–19: la entrega usa el trabajo del técnico (sin duplicar) y no se registra sin la conformidad del cliente', function () {
    $o = p2Lista(e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']), $this->programador, 'Cambio de batería');

    // Sin conformidad: no se entrega ni se cobra nada.
    p2Como($this->programador)->post(route('panel.ordenes.entrega', $o), [
        'retirado_por' => 'Laura', 'pagos' => [['importe' => '30000', 'medio' => $this->medio]],
    ])->assertSessionHasErrors('conformidad');
    expect($o->fresh()->estado)->toBe('listo_para_retirar')->and(OrdenPago::query()->count())->toBe(0);

    // Con conformidad, sin «estado en que se entrega» ni trabajos escritos: los trabajos son los del técnico.
    p2Como($this->programador)->post(route('panel.ordenes.entrega', $o), [
        'retirado_por' => 'Laura', 'conformidad' => true, 'trabajos_realizados' => 'Otro texto distinto',
        'pagos' => [['importe' => '30000', 'medio' => $this->medio]],
    ])->assertSessionHasNoErrors();
    $e = OrdenEntrega::query()->where('orden_id', $o->id)->sole();
    expect($o->fresh()->estado)->toBe('entregado')->and($e->trabajos_realizados)->toBe('Cambio de batería')
        ->and($e->estado_final)->toBe('Reparado.')->and($e->conformidad)->toBeTrue();
});

test('20–23: pago completo, parcial y deuda; el listado de entregadas muestra cobrado, medio, saldo y fecha sin tocar los registros', function () {
    $completa = p2Lista(e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']), $this->programador);
    $parcial = p2Lista(e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']), $this->programador);
    $deuda = p2Lista(e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']), $this->programador);

    $entregar = fn ($o, $pagos) => p2Como($this->programador)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => $pagos])
        ->assertSessionHasNoErrors();
    $entregar($completa, [['importe' => '30000', 'medio' => $this->medio]]);
    $entregar($parcial, [['importe' => '10000', 'medio' => $this->medio]]);
    $entregar($deuda, []);

    expect(CuentaCorriente::totalesDeOrigen($completa)['pendiente'])->toBe('0.00')
        ->and(CuentaCorriente::totalesDeOrigen($parcial)['pendiente'])->toBe('20000.00')
        ->and(CuentaCorriente::totalesDeOrigen($deuda)['pendiente'])->toBe('30000.00')
        ->and(OrdenPago::query()->count())->toBe(2)
        ->and(ClienteMovimiento::query()->where('tipo', 'cargo')->count())->toBe(3);

    $antes = OrdenEntrega::query()->orderBy('id')->get()->toArray();
    p2Como($this->programador)->get(route('panel.ordenes.index', ['estado' => 'entregado']))->assertOk()->assertInertia(function (Assert $p) use ($completa, $parcial, $deuda) {
        $filas = collect($p->toArray()['props']['ordenes']['data'])->keyBy('id');
        expect($filas)->toHaveCount(3)
            ->and($filas[$completa->id]['entregada']['medios'])->toBe([MedioPago::nombre($this->medio)])
            ->and($filas[$completa->id]['pendiente'])->toBe('0.00')
            ->and($filas[$parcial->id]['pagado'])->toBe('10000.00')->and($filas[$parcial->id]['pendiente'])->toBe('20000.00')
            ->and($filas[$deuda->id]['entregada']['medios'])->toBe([])->and($filas[$deuda->id]['pendiente'])->toBe('30000.00')
            ->and($filas[$deuda->id]['entregada']['fecha'])->toMatch('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/')
            ->and($filas[$completa->id]['precio'])->toContain('30.000');
    });
    expect(OrdenEntrega::query()->orderBy('id')->get()->toArray())->toBe($antes);
});

test('24: el programador entra a todo lo nuevo; los demás según sus permisos de siempre', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    foreach ([route('panel.chat'), route('panel.chat.mensajes'), route('panel.ordenes.chat', $o), route('panel.ordenes.show', $o), route('panel.ordenes.index')] as $url) {
        p2Como($this->programador)->get($url)->assertOk();
    }
    p2Como($this->programador)->postJson(route('panel.ordenes.chat.enviar', $o), ['texto' => 'Programador escribe'])->assertOk();

    // Un usuario sin rol no ve el chat (no tiene «ordenes.ver»).
    $sinRol = e17Usuario(null);
    p2Como($sinRol)->get(route('panel.chat'))->assertForbidden();
    p2Como($sinRol)->getJson(route('panel.ordenes.chat', $o))->assertForbidden();
});
