<?php

/**
 * Administración → Usuarios → Configuración de roles: vistas por rol, notificaciones por rol y
 * sonido. El admin de beforeEach es el id 1 (superadministrador configurado).
 */

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Notificacion;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Notificaciones\Notificaciones;
use App\Support\Notificaciones\TiposNotificacion;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Permisos\VistasPorRol;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Notificaciones::olvidar();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Pablo Admin']);
});

afterEach(fn () => Notificaciones::olvidar());

function crComo(User $u)
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Guarda la configuración de un tipo (los demás quedan como están). */
function crNotificacion(string $tipo, array $cambio): void
{
    $tipos = TiposNotificacion::configuracion();
    $tipos[$tipo] = array_merge($tipos[$tipo], $cambio);
    crComo(test()->admin)->put(route('panel.usuarios.configuracion.notificaciones'), ['tipos' => $tipos])
        ->assertSessionHasNoErrors()->assertRedirect();
}

function crVistas(array $cambio)
{
    return crComo(test()->admin)->put(route('panel.usuarios.configuracion.vistas'), ['vistas' => array_merge(VistasPorRol::configuracion(), $cambio)]);
}

function crEnReparacion(array $campos = []): OrdenReparacion
{
    $o = e17Orden(test()->admin);
    FlujoAutomatico::verificarEquipo($o, test()->admin);
    $o->refresh()->forceFill(['estado' => 'en_reparacion'] + $campos)->save();

    return $o->fresh();
}

function crCambiar(OrdenReparacion $o, string $estado): void
{
    FlujoOrden::cambiar($o->fresh(), $estado, null, test()->admin->fresh());
}

/** @return list<int> */
function crAvisados(string $tipo): array
{
    return Notificacion::query()->where('tipo', $tipo)->orderBy('user_id')->pluck('user_id')->all();
}

function crSonora(User $u): int
{
    return crComo($u)->postJson(route('panel.presencia.latido'), ['pestana' => 'pestana-sonido-01', 'ruta' => '/panel'])
        ->assertOk()->json('notificacion_sonora');
}

dataset('sin administración', ['socio', 'vendedor', 'asistente', 'tecnico']);

// ------------------------------------------------------------------ Acceso

test('solo quien administra usuarios entra o cambia la configuración', function (string $rol) {
    $usuario = e17Usuario($rol);
    crComo($usuario)->get(route('panel.usuarios.configuracion'))->assertForbidden();
    $this->put(route('panel.usuarios.configuracion.vistas'), ['vistas' => VistasPorRol::configuracion()])->assertForbidden();
    $this->put(route('panel.usuarios.configuracion.notificaciones'), ['tipos' => TiposNotificacion::configuracion()])->assertForbidden();

    expect(Ajuste::query()->whereIn('clave', [VistasPorRol::AJUSTE, TiposNotificacion::AJUSTE])->exists())->toBeFalse();
})->with('sin administración');

test('sin sesión no se entra', function () {
    $this->get(route('panel.usuarios.configuracion'))->assertRedirect(route('login'));
});

test('el programador conserva el acceso aunque esté usando la vista de otro rol', function () {
    crComo($this->admin)->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico'])->assertRedirect();

    $this->get(route('panel.usuarios.configuracion'))->assertOk();
    $this->put(route('panel.usuarios.configuracion.vistas'), ['vistas' => ['vendedor' => []] + VistasPorRol::configuracion()])->assertSessionHasNoErrors();
    expect(VistasPorRol::de('vendedor'))->toBe(['vendedor']);
});

test('la pantalla muestra lo configurado para cada rol y cada tipo', function () {
    crVistas(['vendedor' => ['tecnico']])->assertSessionHasNoErrors();

    crComo($this->admin)->get(route('panel.usuarios.configuracion'))->assertInertia(fn (Assert $p) => $p->component('Usuarios/Configuracion')
        ->where('vistas', ['socio' => ['vendedor', 'tecnico', 'asistente'], 'vendedor' => ['tecnico'], 'asistente' => ['tecnico']])
        ->has('tipos', count(TiposNotificacion::TIPOS))
        ->where('notificaciones.orden_lista', ['activa' => true, 'roles' => ['socio', 'vendedor', 'tecnico', 'asistente'], 'sonido' => true])
        ->where('notificaciones.orden_nueva.activa', false));
});

// ------------------------------------------------------------------ Vistas por rol

test('una vista deshabilitada no se ofrece ni se acepta, y la propia queda siempre', function () {
    crVistas(['vendedor' => ['tecnico']])->assertSessionHasNoErrors();
    $vendedor = e17Usuario('vendedor');

    crComo($vendedor)->put(route('panel.vista-previa-rol'), ['rol' => 'asistente'])->assertForbidden();
    $this->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico'])->assertRedirect();
    $this->put(route('panel.vista-previa-rol'), ['rol' => 'vendedor'])->assertRedirect();
    $this->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('vista_rol.roles', fn ($r) => collect($r)->pluck('valor')->all() === ['vendedor', 'tecnico']));
});

test('si se deshabilita la vista que alguien está usando, vuelve a la suya sin perder permisos', function () {
    $vendedor = e17Usuario('vendedor');
    crComo($vendedor)->withSession([VistaPreviaRol::CLAVE => 'asistente'])->get(route('panel'))
        ->assertInertia(fn (Assert $p) => $p->where('vista_rol.activa', 'asistente'));
    crVistas(['vendedor' => []])->assertSessionHasNoErrors();

    crComo($vendedor)->withSession([VistaPreviaRol::CLAVE => 'asistente'])->get(route('panel'))
        ->assertInertia(fn (Assert $p) => $p->where('vista_rol.activa', 'vendedor')->where('capacidades', fn ($c) => collect($c)->contains('ventas.crear')));
});

test('no se puede habilitar una vista superior ni configurar al programador o al técnico', function (array $vistas) {
    crVistas($vistas)->assertSessionHasErrors();
    expect(Ajuste::query()->where('clave', VistasPorRol::AJUSTE)->exists())->toBeFalse();
})->with([
    'superior' => [['vendedor' => ['socio']]],
    'la del programador' => [['socio' => ['admin_programador']]],
    'el programador' => [['admin_programador' => []]],
    'un técnico con vista de vendedor' => [['tecnico' => ['vendedor']]],
    'rol inexistente' => [['vendedor' => ['gerente']]],
]);

test('un valor superior o restrictivo escrito a mano en el ajuste no tiene efecto', function () {
    Ajuste::guardar(VistasPorRol::AJUSTE, ['admin_programador' => [], 'tecnico' => ['socio'], 'vendedor' => ['admin_programador', 'socio', 'tecnico']]);

    expect(VistasPorRol::de('admin_programador'))->toBe(array_keys(Permisos::ROLES))
        ->and(VistasPorRol::de('tecnico'))->toBe(['tecnico'])
        ->and(VistasPorRol::de('vendedor'))->toBe(['vendedor', 'tecnico']);
});

test('con todo deshabilitado, el programador conserva todas las vistas y todos sus permisos', function () {
    crVistas(['socio' => [], 'vendedor' => [], 'asistente' => []])->assertSessionHasNoErrors();
    $tipos = array_map(fn () => ['activa' => false, 'roles' => [], 'sonido' => false], TiposNotificacion::TIPOS);
    $this->put(route('panel.usuarios.configuracion.notificaciones'), ['tipos' => $tipos])->assertSessionHasNoErrors();

    crComo($this->admin)->get(route('panel'))->assertInertia(fn (Assert $p) => $p
        ->where('vista_rol.roles', fn ($r) => collect($r)->pluck('valor')->all() === array_keys(Permisos::ROLES))
        ->where('capacidades', fn ($c) => count($c) === count(Permisos::CAPACIDADES)));
    foreach (array_keys(Permisos::CAPACIDADES) as $capacidad) {
        expect($this->admin->fresh()->can($capacidad))->toBeTrue();
    }
    $this->get(route('panel.usuarios.configuracion'))->assertOk();
});

// ------------------------------------------------------------------ Notificaciones por rol

test('sin configurar, solo avisa que la orden está lista', function () {
    $o = crEnReparacion();
    crCambiar($o, 'esperando_repuesto');
    crCambiar($o, 'en_reparacion');
    crCambiar($o, 'listo_para_retirar');

    expect(Notificacion::query()->distinct()->pluck('tipo')->all())->toBe(['orden_lista']);
});

test('una notificación desactivada no se genera y las anteriores se conservan', function () {
    crCambiar(crEnReparacion(), 'listo_para_retirar');
    $antes = Notificacion::query()->get()->toArray();
    expect($antes)->not->toBe([]);
    crNotificacion('orden_lista', ['activa' => false]);

    crCambiar(crEnReparacion(), 'listo_para_retirar');

    expect(Notificacion::query()->get()->toArray())->toBe($antes);
});

test('la reciben el programador y solo los roles elegidos', function (string $elegido) {
    $usuarios = collect(['socio', 'vendedor', 'asistente', 'tecnico'])->mapWithKeys(fn ($r) => [$r => e17Usuario($r)]);
    crNotificacion('orden_lista', ['roles' => [$elegido]]);

    // El técnico participa: si su rol no está elegido, tampoco recibe.
    crCambiar(crEnReparacion(['tecnico_id' => $usuarios['tecnico']->id, 'responsable_id' => $usuarios['socio']->id]), 'listo_para_retirar');

    expect(crAvisados('orden_lista'))->toBe([$this->admin->id, $usuarios[$elegido]->id]);
})->with('sin administración');

test('sin roles elegidos la recibe solo el programador', function () {
    e17Usuario('vendedor');
    crNotificacion('orden_lista', ['roles' => []]);
    crCambiar(crEnReparacion(), 'listo_para_retirar');

    expect(crAvisados('orden_lista'))->toBe([$this->admin->id]);
});

test('cuenta el rol real aunque se use la vista de otro', function () {
    $vendedor = e17Usuario('vendedor');
    crNotificacion('orden_lista', ['roles' => ['vendedor']]);
    crComo($vendedor)->put(route('panel.vista-previa-rol'), ['rol' => 'asistente'])->assertRedirect();
    crCambiar(crEnReparacion(), 'listo_para_retirar');

    expect(crAvisados('orden_lista'))->toContain($vendedor->id);
    $this->postJson(route('panel.presencia.latido'), ['pestana' => 'pestana-sonido-01', 'ruta' => '/panel'])->assertJson(['notificaciones_sin_leer' => 1]);
});

test('cada tipo activado avisa una sola vez por persona en su cambio de estado', function (string $estado, string $tipo, string $texto) {
    $vendedor = e17Usuario('vendedor');
    crNotificacion($tipo, ['activa' => true]);
    $o = crEnReparacion();
    $o->forceFill(['estado' => $estado === 'en_reparacion' ? 'esperando_repuesto' : 'en_reparacion'])->save();
    $cambio = $o->historial()->create(['estado_anterior' => $o->estado, 'estado_nuevo' => $estado, 'user_id' => $this->admin->id]);

    Notificaciones::alCambiarEstado($o, $o->estado, $cambio, $this->admin);
    Notificaciones::alCambiarEstado($o, $o->estado, $cambio, $this->admin); // repetido

    expect(crAvisados($tipo))->toBe([$this->admin->id, $vendedor->id])
        ->and(Notificaciones::recientes($vendedor)[0]['texto'])->toBe($texto);
})->with([
    ['en_diagnostico', 'orden_diagnostico', 'en diagnóstico'],
    ['esperando_aprobacion', 'orden_aprobacion', 'espera la aprobación del cliente'],
    ['en_reparacion', 'orden_reparacion', 'en reparación'],
    ['esperando_repuesto', 'orden_repuesto', 'espera un repuesto'],
    ['en_control_calidad', 'orden_control', 'espera el control de calidad'],
    ['entregado', 'orden_entregada', 'entregada'],
    ['sin_reparacion', 'orden_sin_reparacion', 'cerrada sin reparación'],
    ['cancelado', 'orden_cancelada', 'cancelada'],
]);

test('una orden nueva avisa a todos los técnicos si no tiene uno asignado', function () {
    $tecnicos = [e17Usuario('tecnico'), e17Usuario('tecnico')];
    crNotificacion('orden_nueva', ['activa' => true, 'roles' => ['tecnico']]);

    e17Orden($this->admin);

    expect(crAvisados('orden_nueva'))->toBe([$this->admin->id, $tecnicos[0]->id, $tecnicos[1]->id]);
});

test('una orden nueva con técnico avisa solo a ese técnico', function () {
    $tecnico = e17Usuario('tecnico');
    e17Usuario('tecnico');
    crNotificacion('orden_nueva', ['activa' => true, 'roles' => ['tecnico']]);
    $o = e17Orden($this->admin);
    Notificacion::query()->delete();
    $o->forceFill(['tecnico_id' => $tecnico->id])->save();

    Notificaciones::alRecibir($o, $o->historial()->firstOrFail(), $this->admin);

    expect(crAvisados('orden_nueva'))->toBe([$this->admin->id, $tecnico->id]);
});

test('el reingreso por garantía avisa si está activado', function () {
    crNotificacion('orden_reingreso', ['activa' => true]);
    $o = crEnReparacion();
    crCambiar($o, 'listo_para_retirar');
    $this->actingAs($this->admin)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura Gómez', 'conformidad' => true, 'pagos' => [['importe' => '90000', 'medio' => 'efectivo']]])->assertSessionHasNoErrors();
    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'Volvió a fallar la pantalla'])->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('recibido')->and(crAvisados('orden_reingreso'))->toBe([$this->admin->id]);
});

test('al salir de un estado de espera, sus avisos sin leer pasan a leídos', function () {
    crNotificacion('orden_repuesto', ['activa' => true]);
    $o = crEnReparacion();
    crCambiar($o, 'esperando_repuesto');
    expect(Notificaciones::sinLeer($this->admin))->toBe(1);
    crCambiar($o, 'en_reparacion');

    expect(Notificaciones::sinLeer($this->admin))->toBe(0)->and(crAvisados('orden_repuesto'))->toHaveCount(1);
});

test('rechaza tipos, roles o datos que no existen', function (Closure $romper) {
    $tipos = $romper(TiposNotificacion::configuracion());
    crComo($this->admin)->put(route('panel.usuarios.configuracion.notificaciones'), ['tipos' => $tipos])->assertSessionHasErrors();

    expect(Ajuste::query()->where('clave', TiposNotificacion::AJUSTE)->exists())->toBeFalse();
})->with([
    'tipo inventado' => [fn (array $t) => $t + ['venta' => ['activa' => true, 'roles' => [], 'sonido' => true]]],
    'rol inventado' => [fn (array $t) => array_replace_recursive($t, ['orden_lista' => ['roles' => ['gerente']]])],
    'el programador como opción' => [fn (array $t) => array_replace_recursive($t, ['orden_lista' => ['roles' => ['admin_programador']]])],
    'sin activa' => [fn (array $t) => ['orden_lista' => ['roles' => [], 'sonido' => true]] + $t],
    'faltan tipos' => [fn (array $t) => ['orden_lista' => $t['orden_lista']]],
    'vacío' => [fn (array $t) => []],
]);

test('los cambios quedan en la auditoría con lo que cambió, y guardar igual no agrega nada', function () {
    crNotificacion('orden_lista', ['roles' => ['socio']]);
    crNotificacion('orden_lista', ['roles' => ['socio']]);
    crVistas(['vendedor' => []])->assertSessionHasNoErrors();

    $registro = Auditoria::query()->where('accion', 'like', 'config.%')->orderBy('id')->get();
    expect($registro)->toHaveCount(2)
        ->and($registro[0]->accion)->toBe('config.notificaciones')->and($registro[0]->actor_id)->toBe($this->admin->id)
        ->and($registro[0]->despues)->toBe(['orden_lista' => ['activa' => true, 'roles' => ['socio'], 'sonido' => true]])
        ->and($registro[1]->antes)->toBe(['vendedor' => ['tecnico', 'asistente']])->and($registro[1]->despues)->toBe(['vendedor' => []]);
});

test('configurar no cambia roles ni preferencias de nadie', function () {
    $vendedor = e17Usuario('vendedor');
    $antes = [UsuarioRol::query()->orderBy('user_id')->pluck('rol', 'user_id')->all(), Permisos::capacidades($vendedor), $vendedor->fresh()->preferencias];
    crVistas(['vendedor' => []]);
    crNotificacion('orden_lista', ['roles' => []]);

    Permisos::olvidar($vendedor);
    expect([UsuarioRol::query()->orderBy('user_id')->pluck('rol', 'user_id')->all(), Permisos::capacidades($vendedor), $vendedor->fresh()->preferencias])->toBe($antes);
});

// ------------------------------------------------------------------ Sonido

test('el latido informa el aviso más nuevo que tiene que sonar', function () {
    $vendedor = e17Usuario('vendedor');
    expect(crSonora($vendedor))->toBe(0);
    crCambiar(crEnReparacion(), 'listo_para_retirar');
    crCambiar(crEnReparacion(), 'listo_para_retirar');

    $ultimo = Notificacion::query()->where('user_id', $vendedor->id)->max('id');
    expect(crSonora($vendedor))->toBe($ultimo)->and(crSonora($vendedor))->toBe($ultimo);
    $this->postJson(route('panel.notificaciones.leidas'))->assertOk();
    expect(crSonora($vendedor))->toBe(0);
});

test('no suena un aviso viejo ni uno de un tipo sin sonido, pero llegan igual', function () {
    $vendedor = e17Usuario('vendedor');
    crNotificacion('orden_lista', ['sonido' => false]);
    crCambiar(crEnReparacion(), 'listo_para_retirar');
    expect(crSonora($vendedor))->toBe(0)->and(Notificaciones::sinLeer($vendedor))->toBe(1);

    crNotificacion('orden_lista', ['sonido' => true]);
    expect(crSonora($vendedor))->toBeGreaterThan(0);
    $this->travel(11)->minutes();
    expect(crSonora($vendedor))->toBe(0)->and(Notificaciones::sinLeer($vendedor))->toBe(1);
});

test('cada rol guarda su sonido sin perder otras preferencias ni dejar de recibir avisos', function (string $rol) {
    $usuario = e17Usuario($rol, ['preferencias' => ['modo' => 'simple']]);
    crComo($usuario)->get(route('panel.ajustes.preferencias'))->assertInertia(fn (Assert $p) => $p->where('sonido', ['activo' => true, 'volumen' => 70]));

    $this->put(route('panel.preferencias.sonido'), ['activo' => false, 'volumen' => 25])->assertSessionHasNoErrors();

    expect($usuario->fresh()->preferencias)->toBe(['modo' => 'simple', 'sonido' => ['activo' => false, 'volumen' => 25]])
        ->and($this->admin->fresh()->preferencias['sonido'] ?? null)->toBeNull();
    crCambiar(crEnReparacion(['tecnico_id' => $usuario->id]), 'listo_para_retirar');
    expect(Notificaciones::sinLeer($usuario))->toBe(1);
})->with('sin administración');

test('el volumen va de 0 a 100', function (mixed $volumen) {
    crComo($this->admin)->put(route('panel.preferencias.sonido'), ['activo' => true, 'volumen' => $volumen])->assertSessionHasErrors('volumen');
})->with([-1, 101, 'alto', null]);
