<?php

/**
 * P01b — Simplificación del taller y corrección de «Tomar orden».
 *
 * - Tomar: los administradores con acceso total también toman (en la base real no había
 *   técnicos y nadie podía); la vista previa de roles decide con el rol que se está viendo.
 * - Al tomarla, la orden sale de «Disponibles» y pasa a «En trabajo».
 * - Cotización simple (descripción + precio), diagnóstico con un solo campo obligatorio y
 *   reparación que completa inicio y técnico con lo que el sistema ya sabe.
 * - Recorrido completo: recepción → tomar → diagnóstico → cotización simple → autorización →
 *   reparación → cerrar → control de calidad → orden lista → entrega.
 *
 * SQLite en memoria; todo por las rutas reales.
 */

use App\Models\OrdenAsignacion;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\VerificacionEquipo;
use App\Support\Permisos\VistaPreviaRol;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Pablo Admin']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
});

function p01bComo($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

/** Props del tablero único como $u (con la sesión que se pase). */
function p01bTablero($u, array $sesion = []): array
{
    auth()->forgetGuards();
    $props = [];
    test()->actingAs($u)->withSession($sesion)->get(route('panel.tablero'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$props) {
            $props = $p->toArray()['props'];
        });

    return $props;
}

function p01bIds(array $sector): array
{
    return collect($sector)->pluck('id')->all();
}

test('un administrador con acceso total puede tomar órdenes: queda asignada, con historial, reloj y estado', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    expect(Tecnicos::puedeTomar($this->admin))->toBeTrue()
        // Sigue sin ser «técnico» a efectos de sus vistas (inicio, «A mi cargo»).
        ->and(Tecnicos::esTecnico($this->admin))->toBeFalse()
        ->and(p01bTablero($this->admin)['puede_tomar'])->toBeTrue();

    p01bComo($this->admin)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors()->assertSessionHas('success');
    $o->refresh();
    expect($o->tecnico_id)->toBe($this->admin->id)
        ->and($o->toma_at)->not->toBeNull()
        ->and($o->estado)->toBe('en_diagnostico')
        ->and(OrdenAsignacion::query()->where('orden_id', $o->id)->where('accion', 'tomar')->where('tecnico_id', $this->admin->id)->exists())->toBeTrue()
        ->and($o->historial()->where('estado_nuevo', 'en_diagnostico')->exists())->toBeTrue();

    // Sale de «Disponibles» y aparece en «En trabajo»; la ficha abre sin errores.
    $sectores = p01bTablero($this->admin)['sectores'];
    expect(p01bIds($sectores['disponibles']))->not->toContain($o->id)
        ->and(p01bIds($sectores['en_trabajo']))->toContain($o->id);
    p01bComo($this->admin)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.puede_tomar', false)->where('orden.tecnico_valido', true));

    // Una orden que tiene un administrador no figura como asignación inválida.
    expect(collect(Tecnicos::asignacionesInvalidas())->pluck('id'))->not->toContain($o->id)
        ->and(collect(Tecnicos::opciones($this->admin))->pluck('valor'))->toContain((string) $this->admin->id);
});

test('un técnico toma una orden: pasa de «Disponibles» a «En trabajo» y la puede trabajar', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    $antes = p01bTablero($this->tecnico);
    expect($antes['puede_tomar'])->toBeTrue()
        ->and(p01bIds($antes['sectores']['disponibles']))->toContain($o->id)
        ->and(collect($antes['sectores']['disponibles'])->firstWhere('id', $o->id)['disponible'])->toBeTrue();

    p01bComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $despues = p01bTablero($this->tecnico)['sectores'];
    expect(p01bIds($despues['disponibles']))->not->toContain($o->id)
        ->and(collect($despues['en_trabajo'])->firstWhere('id', $o->id)['mia'])->toBeTrue();

    // Trabajarla: diagnóstico con un solo campo.
    p01bComo($this->tecnico)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Pin de carga sulfatado'])->assertSessionHasNoErrors();
    expect($o->diagnosticos()->count())->toBe(1)->and($o->diagnosticos()->value('tecnico_id'))->toBe($this->tecnico->id);
});

test('tomar sigue siendo atómico: el segundo recibe quién la tiene, aunque sea un administrador', function () {
    $o = e17Orden($this->vendedor);
    p01bComo($this->admin)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $r = p01bComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasErrors('orden');
    expect(session('errors')->first('orden'))->toContain('Pablo Admin')
        ->and($o->fresh()->tecnico_id)->toBe($this->admin->id)
        ->and(OrdenAsignacion::query()->where('orden_id', $o->id)->where('accion', 'tomar')->count())->toBe(1);
});

test('vista previa de roles: como Técnico puede tomar; como Vendedor no (ni ve el botón)', function () {
    config(['permisos.superadministradores' => [$this->admin->id]]);
    $o = e17Orden($this->vendedor);

    $comoVendedor = p01bTablero($this->admin, [VistaPreviaRol::CLAVE => 'vendedor']);
    expect($comoVendedor['puede_tomar'])->toBeFalse();
    auth()->forgetGuards();
    $this->actingAs($this->admin)->withSession([VistaPreviaRol::CLAVE => 'vendedor'])->post(route('panel.ordenes.tomar', $o))->assertForbidden();

    $comoTecnico = p01bTablero($this->admin, [VistaPreviaRol::CLAVE => 'tecnico']);
    expect($comoTecnico['puede_tomar'])->toBeTrue()->and($comoTecnico['es_tecnico'])->toBeTrue();
    auth()->forgetGuards();
    $this->actingAs($this->admin)->withSession([VistaPreviaRol::CLAVE => 'tecnico'])->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->admin->id);
});

test('quien no tiene «ordenes.tomar» no toma (vendedor)', function () {
    $o = e17Orden($this->vendedor);
    expect(p01bTablero($this->vendedor)['puede_tomar'])->toBeFalse();
    p01bComo($this->vendedor)->post(route('panel.ordenes.tomar', $o))->assertForbidden();
    expect($o->fresh()->tecnico_id)->toBeNull();
});

test('cotización simple: una descripción y un precio alcanzan; el total es el precio', function () {
    $o = e17Orden($this->vendedor);
    p01bComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    // El técnico no cotiza (no maneja precios: etapa 16B); lo hace la administración.
    p01bComo($this->tecnico)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'servicio', 'descripcion' => 'Cambio de módulo', 'cantidad' => '1', 'precio_unitario' => '85000']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertForbidden();
    p01bComo($this->admin)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'servicio', 'descripcion' => 'Cambio de módulo, limpieza interna y revisión del sistema de carga', 'cantidad' => '1', 'precio_unitario' => '85000']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'), 'vencimiento' => '', 'observaciones' => '',
    ])->assertSessionHasNoErrors();
    $c = $o->cotizaciones()->latest('id')->firstOrFail();
    expect($c->estado)->toBe('borrador')->and($c->detalles()->count())->toBe(1)
        ->and((float) $c->getRawOriginal('total'))->toBe(85000.0);
    // Sin precio no se guarda (se edita la misma, que sigue en borrador).
    p01bComo($this->admin)->put(route('panel.ordenes.cotizaciones.update', [$o, $c]), [
        'lineas' => [['tipo' => 'servicio', 'descripcion' => 'Cambio de módulo', 'cantidad' => '1', 'precio_unitario' => '']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasErrors('lineas.0.precio_unitario');
});

test('reparación: con solo el trabajo, inicio y técnico salen de la toma; lo enviado a mano se respeta', function () {
    $o = e17Orden($this->vendedor);
    e17CotizarYAprobar($o, $this->admin);
    p01bComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $o->refresh();
    p01bComo($this->tecnico)->put(route('panel.ordenes.reparacion', $o), ['reparacion_trabajo' => 'Cambio de pin de carga', 'reparacion_observaciones' => ''])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->reparacion_trabajo)->toBe('Cambio de pin de carga')
        ->and($o->reparacion_tecnico_id)->toBe($this->tecnico->id)
        ->and($o->reparacion_inicio?->toDateTimeString())->toBe($o->toma_at?->toDateTimeString())
        ->and($o->reparacion_fin)->toBeNull();

    // Guardar de nuevo no pisa lo registrado.
    p01bComo($this->tecnico)->put(route('panel.ordenes.reparacion', $o), ['reparacion_trabajo' => 'Cambio de pin de carga y limpieza'])->assertSessionHasNoErrors();
    expect($o->fresh()->reparacion_tecnico_id)->toBe($this->tecnico->id)->and($o->fresh()->reparacion_inicio)->not->toBeNull();
});

test('recorrido completo con la experiencia simplificada: de la recepción a la entrega', function () {
    // Recepción rápida: sin precio, sin «¿Cómo se dañó?» ni observaciones (la falla alcanza).
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    expect($o->estado)->toBe('recibido')->and($o->precio_modalidad)->toBeNull();

    // Tomar como técnico.
    p01bComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_diagnostico');

    // Diagnóstico (un campo) y cotización simple.
    // El equipo se confirma en el mismo paso del diagnóstico (antes era un paso aparte).
    expect(VerificacionEquipo::verificado($o->fresh()))->toBeFalse();
    p01bComo($this->tecnico)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Pin de carga roto', 'confirmar_equipo' => true])
        ->assertSessionHasNoErrors();
    expect(VerificacionEquipo::verificado($o->fresh()))->toBeTrue()->and($o->fresh()->equipo_verificado_por)->toBe($this->tecnico->id);
    p01bComo($this->vendedor)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'servicio', 'descripcion' => 'Cambio de pin de carga', 'cantidad' => '1', 'precio_unitario' => '30000']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    $c = $o->cotizaciones()->latest('id')->firstOrFail();

    // Enviar y registrar la autorización del cliente (lo hace la administración).
    p01bComo($this->vendedor)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'enviada'])->assertSessionHasNoErrors();
    expect(collect(p01bTablero($this->tecnico)['sectores']['espera'])->pluck('id'))->toContain($o->id);
    p01bComo($this->vendedor)->post(route('panel.ordenes.cotizaciones.decidir', [$o, $c]), [
        'decision' => 'aprobada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp',
    ])->assertSessionHasNoErrors();
    expect(collect(p01bTablero($this->tecnico)['sectores']['en_trabajo'])->pluck('id'))->toContain($o->id);

    // Reparación (solo el trabajo) y cierre OK: el cierre no vuelve a pedir lo ya escrito.
    p01bComo($this->tecnico)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion'])->assertSessionHasNoErrors();
    p01bComo($this->tecnico)->put(route('panel.ordenes.reparacion', $o), ['reparacion_trabajo' => 'Cambio de pin de carga'])->assertSessionHasNoErrors();
    p01bComo($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga'])->assertSessionHasNoErrors();
    // P01c: «ORDEN LISTA» la deja lista para retirar (el control de calidad es opcional).
    expect($o->fresh()->estado)->toBe('listo_para_retirar')->and($o->fresh()->reparacion_fin)->not->toBeNull();

    // Entrega (la registra quien atiende; el técnico no entrega).
    p01bComo($this->tecnico)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'estado_final' => 'Reparado', 'conformidad' => true])
        ->assertForbidden();
    p01bComo($this->admin)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'estado_final' => 'Reparado', 'conformidad' => true])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('entregado')->and($o->entrega()->count())->toBe(1)
        ->and(collect(p01bTablero($this->tecnico)['sectores']['entregados'])->pluck('id'))->toContain($o->id);
    // Historial completo de estados.
    expect($o->historial()->pluck('estado_nuevo')->all())->toContain('en_diagnostico', 'en_reparacion', 'listo_para_retirar');
});

test('el diagnóstico no confirma el equipo si no se pide, ni un «modelo a confirmar»', function () {
    $o = e17Orden($this->vendedor);
    p01bComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01bComo($this->tecnico)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Batería inflada'])->assertSessionHasNoErrors();
    expect(VerificacionEquipo::verificado($o->fresh()))->toBeFalse();

    [$cliente] = e17Base();
    p01bComo($this->vendedor)->post(route('panel.ordenes.store'), e17Recepcion([
        'cliente_id' => $cliente->id, 'modelo_a_confirmar' => true, 'tipo_dispositivo' => 'celular', 'estado_encendido' => 'enciende',
        'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'categoria_cliente' => 'minorista',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'), 'falla_declarada' => 'No enciende',
    ]))->assertSessionHasNoErrors();
    $sin = OrdenReparacion::latest('id')->firstOrFail();
    p01bComo($this->tecnico)->post(route('panel.ordenes.diagnostico', $sin), ['diagnostico' => 'Placa en corto', 'confirmar_equipo' => true])->assertSessionHasNoErrors();
    expect(VerificacionEquipo::verificado($sin->fresh()))->toBeFalse();
});
