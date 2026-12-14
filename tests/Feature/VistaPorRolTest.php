<?php

/**
 * Vista de trabajo por rol (selector flotante): cada usuario elige su rol o uno inferior, y se
 * adapta lo que se muestra sin cambiar sus permisos reales ni lo que ven los demás.
 */

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\OrdenReparacion;
use App\Models\UsuarioRol;
use App\Support\Ordenes\Tecnicos;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador', ['name' => 'Pablo Programador']);
    config(['permisos.superadministradores' => [$this->programador->id]]);
});

dataset('roles', ['socio', 'vendedor', 'tecnico', 'asistente']);

/** El programador con la vista de $rol elegida por el selector. */
function vrComo(string $rol)
{
    auth()->forgetGuards();

    return tap(test()->actingAs(test()->programador), fn ($t) => $t->put(route('panel.vista-previa-rol'), ['rol' => $rol])->assertRedirect());
}

/** Props de una pantalla, sin cambiar de usuario ni de vista. */
function vrProps(string $url): array
{
    return test()->get($url)->assertOk()->viewData('page')['props'];
}

/** @return list<string> */
function vrOrdenadas(array $capacidades): array
{
    return collect($capacidades)->sort()->values()->all();
}

// ------------------------------------------------------------------ Lo que se muestra

test('cada rol muestra sus capacidades y su panel de inicio, y el selector indica cuál está activo', function (string $rol) {
    vrComo($rol);

    $props = vrProps(route('panel'));

    expect(vrOrdenadas($props['capacidades']))->toBe(vrOrdenadas(Permisos::ROLES[$rol][2]))
        ->and($props['rol']['clave'])->toBe($rol)
        ->and($props['vista_rol']['activa'])->toBe($rol)
        ->and($props['panel']['tipo'])->toBe($rol);
})->with('roles');

test('la vista se mantiene al navegar y recargar, y volver a Programador restaura la completa', function (?string $vuelta) {
    vrComo('tecnico');
    expect(vrProps(route('panel.tablero'))['rol']['clave'])->toBe('tecnico')
        ->and(vrProps(route('panel.tablero'))['rol']['clave'])->toBe('tecnico');

    $this->put(route('panel.vista-previa-rol'), ['rol' => $vuelta])->assertRedirect();

    $props = vrProps(route('panel'));
    expect($props['vista_rol']['activa'])->toBe('admin_programador')
        ->and($props['rol']['clave'])->toBe('admin_programador')
        ->and(vrOrdenadas($props['capacidades']))->toBe(vrOrdenadas(array_keys(Permisos::CAPACIDADES)));
})->with(['con null' => [null], 'eligiendo su rol' => ['admin_programador']]);

test('los importes de las órdenes se ocultan con la vista de quien no los ve', function (string $rol, bool $ve) {
    $o = e17Orden($this->programador, ['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    vrComo($rol);

    $props = vrProps(route('panel.ordenes.show', $o));

    expect($props['ver_importes'])->toBe($ve)->and($props['orden']['recepcion']['precio'] !== null)->toBe($ve);
})->with([['socio', true], ['vendedor', true], ['tecnico', false], ['asistente', false]]);

test('el tablero muestra los botones del rol elegido', function () {
    vrComo('tecnico');
    expect(vrProps(route('panel.tablero')))->toMatchArray(['es_tecnico' => true, 'puede_tomar' => true, 'supervisa' => false, 'puede_pactar' => false]);

    vrComo('vendedor');
    expect(vrProps(route('panel.tablero')))->toMatchArray(['es_tecnico' => false, 'puede_tomar' => false, 'supervisa' => true, 'puede_pactar' => true]);
});

test('al elegir un rol se queda en la pantalla si ese rol la usa, y si no va al inicio', function (string $desde, string $hacia) {
    $this->actingAs($this->programador)->from(route($desde))
        ->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico'])->assertRedirect(route($hacia));
})->with([
    'la usa' => ['panel.tablero', 'panel.tablero'],
    'finanzas' => ['panel.finanzas.caja', 'panel'],
    'usuarios' => ['panel.usuarios.index', 'panel'],
    'reseteo' => ['panel.reseteo.index', 'panel'],
]);

// ------------------------------------------------------------------ Los permisos no cambian

test('con cualquier vista conserva todas sus capacidades, su nivel y su identidad', function (string $rol) {
    $roles = UsuarioRol::query()->orderBy('id')->get(['user_id', 'rol'])->toArray();
    $nivel = Jerarquia::nivel($this->programador);
    vrComo($rol)->get(route('panel'))->assertOk();
    Jerarquia::olvidar();

    foreach (array_keys(Permisos::CAPACIDADES) as $capacidad) {
        expect(Gate::forUser($this->programador)->allows($capacidad))->toBeTrue($capacidad)
            ->and($this->programador->tieneCapacidad($capacidad))->toBeTrue($capacidad);
    }
    expect(Jerarquia::nivel($this->programador))->toBe($nivel)
        ->and(Tecnicos::puedeTomar($this->programador))->toBeTrue()
        ->and(UsuarioRol::query()->orderBy('id')->get(['user_id', 'rol'])->toArray())->toBe($roles);
    $this->assertAuthenticatedAs($this->programador);
})->with('roles');

test('abre los módulos ocultos por su dirección', function (string $rol) {
    vrComo($rol);

    foreach (['panel.finanzas.caja', 'panel.contabilidad', 'panel.usuarios.index', 'panel.ajustes', 'panel.ventas.create', 'panel.ordenes.create',
        'panel.clientes.index', 'panel.inventario', 'panel.equipos.index', 'panel.proveedores.index', 'panel.analisis', 'panel.rendimiento', 'panel.operaciones', 'panel.reseteo.index'] as $ruta) {
        $this->get(route($ruta))->assertOk();
    }
})->with('roles');

test('ejecuta acciones que ese rol no puede: cobrar, crear clientes y tomar órdenes', function () {
    $o = e17Orden($this->programador);
    e17CotizarYAprobar($o, $this->programador, '30000');

    vrComo('tecnico');
    $this->post(route('panel.ordenes.pagos', $o), ['importe' => '5000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $this->post(route('panel.clientes.store'), ['nombre' => 'Nora', 'apellido' => 'Paz', 'categoria' => 'minorista'])->assertSessionHasNoErrors();
    expect(Cliente::query()->where('nombre', 'Nora')->exists())->toBeTrue();

    vrComo('vendedor');
    $this->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->programador->id);
});

test('recibe un equipo con la vista de asistente, que no tiene el precio en pantalla', function () {
    e17Base();
    vrComo('asistente');
    $datos = ['cliente_id' => Cliente::sole()->id, 'dispositivo_id' => Dispositivo::sole()->id, 'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista', 'fecha_ingreso' => now('America/Argentina/Buenos_Aires')->format('Y-m-d\TH:i'),
        'falla_declarada' => 'No carga', 'como_se_dano' => 'Caída'];

    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors();
    expect(OrdenReparacion::sole()->precio_modalidad)->toBeNull();

    // Si el precio llega, se acepta: el permiso es el real.
    $this->post(route('panel.ordenes.store'), $datos + ['precio_modalidad' => 'fijo', 'precio_desde' => '45000'])->assertSessionHasNoErrors();
    expect(OrdenReparacion::query()->latest('id')->first()->precio_modalidad)->toBe('fijo');

    // Con la vista completa sigue siendo obligatorio.
    $this->put(route('panel.vista-previa-rol'), ['rol' => null]);
    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasErrors('precio_modalidad');
});

// ------------------------------------------------------------------ Todos los usuarios

/** Roles que puede elegir cada rol (el suyo y los inferiores: 100, 80, 50, 40 y 30). */
dataset('jerarquia', [
    'programador' => ['admin_programador', ['admin_programador', 'socio', 'vendedor', 'tecnico', 'asistente']],
    'socio' => ['socio', ['socio', 'vendedor', 'tecnico', 'asistente']],
    'vendedor' => ['vendedor', ['vendedor', 'tecnico', 'asistente']],
    'asistente' => ['asistente', ['tecnico', 'asistente']],
    'técnico' => ['tecnico', ['tecnico']],
]);

test('todos reciben el selector, pueden elegir su rol y los inferiores, y los superiores se rechazan', function (string $rol, array $elegibles) {
    config(['permisos.superadministradores' => [999999]]); // tampoco hace falta ser el programador protegido
    $usuario = e17Usuario($rol);
    auth()->forgetGuards();
    $this->actingAs($usuario);

    $selector = vrProps(route('panel'))['vista_rol'];
    expect($selector)->toMatchArray(['propio' => $rol, 'activa' => $rol])
        ->and(array_column($selector['roles'], 'valor'))->toBe($elegibles);

    foreach (array_keys(Permisos::ROLES) as $otro) {
        $this->put(route('panel.vista-previa-rol'), ['rol' => $rol])->assertRedirect();
        $respuesta = $this->put(route('panel.vista-previa-rol'), ['rol' => $otro]);

        in_array($otro, $elegibles, true) ? $respuesta->assertRedirect() : $respuesta->assertForbidden();
        $props = vrProps(route('panel'));
        $esperado = in_array($otro, $elegibles, true) ? $otro : $rol;
        expect($props['vista_rol']['activa'])->toBe($esperado)
            ->and($props['rol']['clave'])->toBe($esperado)
            // Nunca se muestra algo que la persona no puede hacer.
            ->and(array_diff($props['capacidades'], Permisos::capacidades($usuario)))->toBe([])
            ->and(array_diff($props['capacidades'], VistaPreviaRol::capacidadesDe($esperado)))->toBe([]);
    }
})->with('jerarquia');

test('un rol superior puesto a mano en la sesión no muestra ni permite nada de más', function () {
    $vendedor = e17Usuario('vendedor');
    auth()->forgetGuards();

    $props = $this->actingAs($vendedor)->withSession([VistaPreviaRol::CLAVE => 'admin_programador'])->get(route('panel'))->viewData('page')['props'];

    expect($props['rol']['clave'])->toBe('vendedor')->and($props['panel']['tipo'])->toBe('vendedor')
        ->and(vrOrdenadas($props['capacidades']))->toBe(vrOrdenadas(Permisos::ROLES['vendedor'][2]));
    $this->get(route('panel.usuarios.index'))->assertForbidden();
    $this->get(route('panel.reseteo.index'))->assertForbidden();
});

test('con la vista de otro rol no gana permisos que ese rol tiene y la persona no', function () {
    $vendedor = e17Usuario('vendedor');
    $o = e17Orden($this->programador);
    auth()->forgetGuards();
    $this->actingAs($vendedor)->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico'])->assertRedirect();

    // El técnico toma y trabaja órdenes; el vendedor no, y tampoco ve esos botones.
    $props = vrProps(route('panel.tablero'));
    expect($props['puede_tomar'])->toBeFalse()->and($props['capacidades'])->not->toContain('ordenes.tomar', 'ordenes.trabajar');
    $this->post(route('panel.ordenes.tomar', $o))->assertForbidden();
    $this->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Pin de carga'])->assertForbidden();
    expect($o->fresh()->tecnico_id)->toBeNull();
});

test('con la vista de un rol inferior conserva sus propios permisos', function () {
    $vendedor = e17Usuario('vendedor');
    $o = e17Orden($this->programador);
    e17CotizarYAprobar($o, $this->programador, '30000');
    auth()->forgetGuards();
    $this->actingAs($vendedor)->put(route('panel.vista-previa-rol'), ['rol' => 'asistente'])->assertRedirect();

    expect(vrProps(route('panel.ordenes.show', $o))['ver_importes'])->toBeFalse();
    $this->post(route('panel.ordenes.pagos', $o), ['importe' => '5000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $this->get(route('panel.ventas.create'))->assertOk();
    expect(Permisos::rol($vendedor->fresh()))->toBe('vendedor');
});

test('si le bajan el rol con la sesión abierta, la vista que ya no le corresponde deja de valer', function () {
    $usuario = e17Usuario('socio');
    auth()->forgetGuards();
    $this->actingAs($usuario)->put(route('panel.vista-previa-rol'), ['rol' => 'vendedor'])->assertRedirect();

    UsuarioRol::query()->where('user_id', $usuario->id)->update(['rol' => 'asistente']);
    Permisos::olvidar($usuario);

    expect(vrProps(route('panel'))['vista_rol'])->toMatchArray(['propio' => 'asistente', 'activa' => 'asistente']);
});

test('el nivel individual no cambia los roles que se pueden elegir', function () {
    $vendedor = e17Usuario('vendedor');
    Jerarquia::ajustar($vendedor, 90, $this->programador, 'Prueba de nivel');

    expect(VistaPreviaRol::elegibles($vendedor))->toBe(['vendedor', 'tecnico', 'asistente']);
});

test('la vista de una persona no afecta a las demás', function () {
    $vendedor = e17Usuario('vendedor');
    vrComo('tecnico');

    expect(VistaPreviaRol::de($vendedor))->toBeNull()->and(VistaPreviaRol::de($this->programador))->toBe('tecnico')
        ->and(VistaPreviaRol::muestra($vendedor, 'ventas.crear'))->toBeTrue();
});

test('sin rol o sin sesión no hay selector', function () {
    $sinRol = e17Usuario(null);
    $this->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico'])->assertRedirect(route('login'));

    $this->actingAs($sinRol)->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico'])->assertForbidden();
    expect(VistaPreviaRol::paraFrontend($sinRol))->toBeNull();
});

// ------------------------------------------------------------------ Botón «Admin programador»

test('el botón Admin programador apaga y enciende la vista sin tocar permisos', function () {
    $this->actingAs($this->programador);
    $props = vrProps(route('panel'));
    expect($props['vista_rol']['propio'])->toBe('admin_programador')->and($props['vista_rol']['estandar'])->toBe('socio')
        ->and($props['vista_rol']['activa'])->toBe('admin_programador');

    // Apagado: se ve como el rol estándar.
    $this->put(route('panel.vista-previa-rol'), ['rol' => $props['vista_rol']['estandar']])->assertRedirect();
    $apagado = vrProps(route('panel'));
    expect($apagado['vista_rol']['activa'])->toBe('socio')->and($apagado['rol']['clave'])->toBe('socio')
        ->and($apagado['capacidades'])->not->toContain('simulacion.usar');

    // Los permisos reales siguen siendo todos, y las rutas de Programador responden.
    foreach (array_keys(Permisos::CAPACIDADES) as $capacidad) {
        expect($this->programador->can($capacidad))->toBeTrue($capacidad);
    }
    expect(Permisos::rol($this->programador))->toBe('admin_programador');
    $this->get(route('panel.reseteo.index'))->assertOk();

    // Encendido: vuelve la vista completa.
    $this->put(route('panel.vista-previa-rol'), ['rol' => 'admin_programador'])->assertRedirect();
    $encendido = vrProps(route('panel'));
    expect($encendido['vista_rol']['activa'])->toBe('admin_programador')
        ->and(vrOrdenadas($encendido['capacidades']))->toBe(vrOrdenadas(array_keys(Permisos::CAPACIDADES)));
});

test('la vista estándar de cada rol es la inferior de mayor nivel y los demás no la ven alterada', function () {
    expect(VistaPreviaRol::paraFrontend(e17Usuario('socio'))['estandar'])->toBe('vendedor')
        ->and(VistaPreviaRol::paraFrontend(e17Usuario('tecnico'))['estandar'])->toBeNull();
});

test('los botones flotantes están ocultos por defecto y se activan por separado desde Preferencias, sin tocar permisos', function () {
    $this->actingAs($this->programador);
    expect(vrProps(route('panel'))['vista_rol']['botones'])->toBe(['programador' => false, 'selector' => false]);

    $this->put(route('panel.preferencias.vista-botones'), ['boton_programador' => true])->assertRedirect();
    expect(vrProps(route('panel'))['vista_rol']['botones'])->toBe(['programador' => true, 'selector' => false]);
    $this->put(route('panel.preferencias.vista-botones'), ['selector_roles' => true])->assertRedirect();
    expect(vrProps(route('panel'))['vista_rol']['botones'])->toBe(['programador' => true, 'selector' => true]);

    // Con otra vista elegida, ocultar el último control la restablece (no queda atrapado).
    $this->put(route('panel.vista-previa-rol'), ['rol' => 'socio'])->assertRedirect();
    $this->put(route('panel.preferencias.vista-botones'), ['selector_roles' => false])->assertRedirect();
    expect(vrProps(route('panel'))['vista_rol']['activa'])->toBe('socio');
    $this->put(route('panel.preferencias.vista-botones'), ['boton_programador' => false])->assertRedirect();
    $props = vrProps(route('panel'));
    expect($props['vista_rol']['activa'])->toBe('admin_programador')->and($props['vista_rol']['botones'])->toBe(['programador' => false, 'selector' => false]);
    foreach (array_keys(Permisos::CAPACIDADES) as $capacidad) {
        expect($this->programador->can($capacidad))->toBeTrue($capacidad);
    }
});

test('el botón Admin programador es solo de Programador; el selector lo puede activar cualquiera con rol', function () {
    $socio = e17Usuario('socio');
    $this->actingAs($socio);
    $this->put(route('panel.preferencias.vista-botones'), ['boton_programador' => true, 'selector_roles' => true])->assertRedirect();
    expect(vrProps(route('panel'))['vista_rol']['botones'])->toBe(['programador' => false, 'selector' => true]);
});
