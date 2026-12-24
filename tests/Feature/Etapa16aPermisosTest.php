<?php

/**
 * Etapa 16A — Seguridad, autenticación, usuarios y permisos reales.
 *
 * Trabaja con la denegación real (sinRolImplicito): una cuenta sin rol no puede nada.
 * Cubre la matriz por rol, el superadministrador protegido, la administración de
 * usuarios, cuentas desactivadas, registro cerrado, recuperación de contraseña neutral,
 * intentos de escalar privilegios, cobertura de rutas y el comando usuarios:rol.
 */

use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioRol;
use App\Notifications\ForgotPasswordEmail;
use App\Notifications\InvitacionCuenta;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
    // Id 1: superadministrador principal (como Pablo en la base real).
    $this->admin = e16Usuario('admin_programador', ['name' => 'Admin Principal']);
    expect($this->admin->id)->toBe(1);
    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
});

function e16Usuario(?string $rol, array $datos = []): User
{
    $u = User::factory()->create($datos);
    if ($rol !== null) {
        UsuarioRol::create(['user_id' => $u->id, 'rol' => $rol]);
    }

    return $u->fresh();
}

/** Pide la ruta como $u y devuelve el código HTTP (un 403 es denegación). */
function e16Estado(User $u, string $metodo, string $url, array $datos = []): int
{
    $u = $u->fresh();
    auth()->forgetGuards();

    return test()->actingAs($u)->{$metodo}($url, $datos)->getStatusCode();
}

// ------------------------------------------------------------------ Matriz por rol

test('la matriz de roles es la acordada y deniega por defecto', function () {
    expect(Permisos::ROLES)->toHaveKeys(['admin_programador', 'socio', 'vendedor', 'tecnico', 'asistente'])->toHaveCount(5);
    // Ninguna capacidad de los roles queda fuera del catálogo.
    foreach (Permisos::ROLES as $clave => [, , $caps]) {
        if ($caps !== '*') {
            expect(array_diff($caps, array_keys(Permisos::CAPACIDADES)))->toBe([], $clave);
        }
    }

    $socio = Permisos::ROLES['socio'][2];
    expect($socio)->not->toContain('usuarios.administrar', 'ajustes.sistema', 'credenciales.ver', 'cuentas.ajustar', 'cuentas.anular', 'ventas.anular', 'simulacion.usar')
        // Solo consulta fuera del taller (16B: incluye ordenes.importes e inventario.precios). Excepciones:
        // etapa 18 (pacta), etapa 22 (supervisa, asigna, trabaja, corrige datos y resuelve solicitudes) y caja etapa B
        // (retira, abre y cierra la caja del día y supervisa cierres y retiros), retiros propios desde «Cuenta desconocida»
        // divisas (crea y carga su valor en pesos), recuentos de stock, eliminar artículos, faltantes, plata apartada de módulos y
        // personal (sueldos, horas trabajadas y su pago), las cargas de stock de Clini y (diciembre de 2026) las compras de mercadería.
        // Diciembre de 2026: cierra con su control de calidad la orden de otro técnico y puede quedarse con la reparación.
        ->and(collect($socio)->reject(fn ($c) => in_array($c, ['ordenes.pactar', 'ordenes.editar', 'ordenes.trabajar', 'ordenes.tomar',
            'ordenes.asignar', 'ordenes.supervisar', 'solicitudes.resolver', 'caja.retirar', 'caja.cerrar', 'caja.supervisar', 'tesoreria.retiro_desconocida', 'divisas.editar', 'inventario.recuento', 'inventario.contar', 'inventario.valores',
            'inventario.eliminar', 'faltantes.gestionar', 'modulos.apartar', 'personal.gestionar', 'clini.usar', 'compras.registrar',
            'ordenes.control_calidad', 'ordenes.reparacion_propia'], true))->every(fn ($c) => Permisos::CAPACIDADES[$c][1] === 'ver'))->toBeTrue()
        ->and($socio)->toContain('compras.registrar')
        ->and($socio)->not->toContain('ventas.crear', 'cuentas.cobrar', 'ordenes.cobrar', 'ordenes.asignar_superior');

    $vendedor = Permisos::ROLES['vendedor'][2];
    // Diciembre de 2026: el vendedor cuenta stock en el recuento, pero no lo abre ni lo cierra ni cambia precios o costos.
    expect($vendedor)->toContain('ventas.crear', 'clientes.crear', 'ordenes.crear', 'inventario.ver', 'inventario.contar')
        ->not->toContain('compras.registrar', 'inventario.recuento', 'inventario.valores', 'inventario.costos', 'inventario.editar', 'inventario.eliminar', 'modulos.apartar', 'ajustes.negocio', 'ajustes.sistema', 'ventas.anular', 'cuentas.anular', 'usuarios.administrar');

    $tecnico = Permisos::ROLES['tecnico'][2];
    // I1 (21/12/2026): el técnico ve los precios de venta del inventario; costos, no.
    expect($tecnico)->toContain('ordenes.ver', 'ordenes.trabajar', 'ordenes.importes', 'cotizaciones.crear', 'cotizaciones.aprobar', 'inventario.precios')
        ->not->toContain('inventario.costos', 'inventario.contar', 'ordenes.entregar', 'inventario.eliminar', 'modulos.apartar', 'faltantes.gestionar', 'ventas.ver', 'ventas.crear', 'ordenes.cobrar', 'cuentas.ver', 'usuarios.administrar', 'clientes.ver', 'compras.registrar');

    $asistente = Permisos::ROLES['asistente'][2];
    expect($asistente)->toContain('clientes.crear', 'ordenes.crear', 'ordenes.entregar')
        ->not->toContain('ordenes.cobrar', 'inventario.ver', 'inventario.contar', 'inventario.editar', 'cuentas.ver', 'ventas.ver', 'ventas.anular', 'compras.registrar');

    // Sin rol: nada. Rol desconocido guardado: nada.
    expect(Permisos::capacidades(e16Usuario(null)))->toBe([])
        ->and(Permisos::capacidades(e16Usuario('gerente')))->toBe([]);
});

test('cada rol entra a lo suyo y recibe 403 en lo ajeno, también por URL directa', function (string $rol, array $permitidas, array $denegadas) {
    $u = e16Usuario($rol);
    foreach ($permitidas as $ruta) {
        expect(e16Estado($u, 'get', route($ruta)))->toBe(200, "{$rol} debería entrar a {$ruta}");
    }
    foreach ($denegadas as $ruta) {
        expect(e16Estado($u, 'get', route($ruta)))->toBe(403, "{$rol} no debería entrar a {$ruta}");
    }
})->with([
    'socio' => ['socio', ['panel.clientes.index', 'panel.ordenes.index', 'panel.ventas.index', 'panel.inventario', 'panel.operaciones', 'panel.analisis', 'panel.proveedores.index'],
        ['panel.usuarios.index', 'panel.ajustes', 'panel.ventas.create', 'panel.ordenes.create', 'panel.clientes.create', 'panel.inventario.create']],
    'vendedor' => ['vendedor', ['panel.clientes.index', 'panel.ordenes.create', 'panel.ventas.create', 'panel.inventario', 'panel.dispositivos.index'],
        ['panel.usuarios.index', 'panel.ajustes', 'panel.inventario.create', 'panel.equipos.create', 'panel.operaciones', 'panel.analisis', 'panel.proveedores.index']],
    'técnico' => ['tecnico', ['panel.ordenes.index', 'panel.inventario'],
        ['panel.ventas.index', 'panel.ventas.create', 'panel.clientes.index', 'panel.usuarios.index', 'panel.ajustes', 'panel.ordenes.create', 'panel.analisis']],
    'asistente' => ['asistente', ['panel.clientes.index', 'panel.clientes.create', 'panel.ordenes.create', 'panel.ordenes.index'],
        ['panel.inventario', 'panel.ventas.index', 'panel.ventas.create', 'panel.usuarios.index', 'panel.ajustes', 'panel.analisis']],
    'sin rol' => ['', ['panel'], ['panel.clientes.index', 'panel.ordenes.index', 'panel.inventario', 'panel.ventas.index', 'panel.usuarios.index', 'panel.ajustes']],
]);

test('el panel de inicio avisa a una cuenta sin rol y comparte capacidades vacías', function () {
    $u = e16Usuario(null);
    $this->actingAs($u)->get(route('panel'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('rol', null)->where('capacidades', []));

    $this->actingAs($this->admin->fresh())->get(route('panel'))
        ->assertInertia(fn (Assert $p) => $p->where('rol.clave', 'admin_programador')->has('capacidades', count(Permisos::CAPACIDADES)));
});

test('las acciones de escritura también se deniegan en el backend', function () {
    $tecnico = e16Usuario('tecnico');
    $asistente = e16Usuario('asistente');
    $socio = e16Usuario('socio');

    // Técnico: no vende, no cobra, no crea clientes.
    expect(e16Estado($tecnico, 'post', route('panel.ventas.store'), ['lineas' => []]))->toBe(403)
        ->and(e16Estado($tecnico, 'post', route('panel.clientes.store'), ['nombre' => 'X']))->toBe(403)
        ->and(e16Estado($tecnico, 'post', route('panel.clientes.movimientos.store', $this->cliente), ['tipo' => 'pago']))->toBe(403);
    // Asistente: no toca cuentas ni inventario.
    expect(e16Estado($asistente, 'post', route('panel.clientes.movimientos.store', $this->cliente), ['tipo' => 'pago']))->toBe(403)
        ->and(e16Estado($asistente, 'post', route('panel.inventario.store'), []))->toBe(403);
    // Socio: solo consulta.
    expect(e16Estado($socio, 'post', route('panel.clientes.store'), ['nombre' => 'X']))->toBe(403)
        ->and(e16Estado($socio, 'delete', route('panel.clientes.destroy', $this->cliente)))->toBe(403)
        ->and(e16Estado($socio, 'put', route('panel.ajustes.colores'), []))->toBe(403)
        ->and(e16Estado($socio, 'put', route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'demo']))->toBe(403);
    expect(Cliente::count())->toBe(1);
});

test('el vendedor cobra pagos de cuenta corriente pero no registra ajustes manuales', function () {
    $vendedor = e16Usuario('vendedor');
    $this->actingAs($vendedor)->post(route('panel.clientes.movimientos.store', $this->cliente), [
        'tipo' => 'ajuste', 'importe' => '1000', 'sentido' => 'deuda', 'descripcion' => 'Ajuste de prueba',
    ])->assertForbidden();
});

test('sin cuentas.ver la ficha y el listado de clientes no muestran saldos', function () {
    $asistente = e16Usuario('asistente');
    $this->actingAs($asistente)->get(route('panel.clientes.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('totales', null)->where('clientes.data.0.cuenta', null));
    $this->actingAs($asistente)->get(route('panel.clientes.show', $this->cliente))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('cuenta', null)->where('movimientos', null));
});

test('cada ruta del panel exige una capacidad, salvo una lista corta y revisada', function () {
    $libres = [
        'panel', 'panel.ajustes', 'panel.ajustes.preferencias', 'panel.fotos-demo', 'panel.marca.logo',
        'panel.presencia.latido', 'panel.presencia.salir', 'panel.ordenes.credencial.ver',
        // Etapa 20: cada usuario elige su propio modo de vista (no da permisos).
        'panel.preferencias.modo',
        // Sonido de las notificaciones: preferencia propia (no cambia cuáles recibe).
        'panel.preferencias.sonido',
        // Novedades: cada uno ve las de su propia cuenta, filtradas por sus capacidades, y las marca vistas en sus
        // preferencias (no da permisos). Activarlas exige ajustes.sistema. Ver NovedadesTest.
        'panel.novedades', 'panel.novedades.vistas',
        // Vista de trabajo: el controlador acepta solo el rol propio y los inferiores habilitados.
        'panel.vista-previa-rol', 'panel.preferencias.vista-botones',
        // Reseteo de datos: el controlador exige el rol admin_programador sin vista previa
        // (no es una capacidad, para que no se pueda dar como permiso individual). Ver ReseteoDatosTest.
        'panel.reseteo.index', 'panel.reseteo.ejecutar',
        // Local cerrado: por el mismo motivo, el controlador exige rol socio o Programador. Ver LocalCerradoTest.
        'panel.ajustes.local',
        // Límite de estrellas del taller: el controlador exige el rol Programador. Ver EstrellasTallerTest.
        'panel.ajustes.estrellas',
        // MODO AVATAR: por el mismo motivo, el controlador exige el rol Programador y el interruptor encendido
        // en cada acción. Ver ModoAvatarTest, que recorre todas con los demás roles.
        'panel.preferencias.avatar', 'panel.avatar.index', 'panel.avatar.show', 'panel.avatar.editar', 'panel.avatar.estado', 'panel.avatar.importe',
        'panel.avatar.revertir', 'panel.avatar.huerfanos.revertir', 'panel.avatar.caja.eliminar', 'panel.avatar.caja.recuperar', 'panel.avatar.cobro', 'panel.avatar.gasto.historial', 'panel.avatar.gasto.editar', 'panel.avatar.gasto.anular', 'panel.avatar.gasto.recuperar', 'panel.avatar.restaurar', 'panel.avatar.eliminar', 'panel.avatar.deshacer',
        // Cuentas financieras y cambio de cuenta de un cobro. Ver AvatarCuentasTest, que las recorre con los demás roles.
        'panel.avatar.caja.mover', 'panel.avatar.cuentas.eliminar', 'panel.avatar.cuentas.tipo', 'panel.avatar.cuentas.desactivar', 'panel.avatar.socios.eliminar', 'panel.avatar.entidades.eliminar',
        // Divisas: eliminar una divisa o un valor del historial. Ver DivisasTest.
        'panel.avatar.divisas.eliminar', 'panel.avatar.divisas.valores.eliminar',
        // Recuentos de stock: deshacer un conteo o eliminar un recuento. Ver RecuentoStockTest.
        'panel.avatar.recuentos.conteos.deshacer', 'panel.avatar.recuentos.eliminar', 'panel.avatar.proveedores.eliminar', 'panel.avatar.usuarios.usos', 'panel.avatar.usuarios.eliminar',
        // Personal (personas, horas y costos) e importe de un módulo por reponer. Ver PersonalHorasTest.
        'panel.avatar.personal.eliminar', 'panel.avatar.personal.horas.editar', 'panel.avatar.personal.horas.eliminar', 'panel.avatar.personal.costos.editar', 'panel.avatar.modulos.importe',
        // Cargas de stock de Clini: reabrir y eliminar. Ver CliniTest.
        'panel.avatar.clini.reabrir', 'panel.avatar.clini.eliminar',
        // Pedidos a importadores: corregir y eliminar. Ver PedidosImportadorTest.
        'panel.avatar.importadores.reabrir', 'panel.avatar.importadores.eliminar',
        // Estadísticas del equipo: todo usuario con rol (el controlador exige un rol; los importes, analisis.ver). Ver EstadisticasEquipoTest.
        'panel.estadisticas.equipo',
        // Su detalle auditable, con el mismo control (y los importes solo con analisis.ver). Ver EstadisticasEquipoTest.
        'panel.estadisticas.equipo.detalle',
        // Confirmar una transferencia: ventas.cobrar u ordenes.cobrar según su origen (en el controlador). Ver TransferenciasLlegadaTest.
        'panel.transferencias.confirmar',
    ];
    $sinCan = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with((string) $r->getName(), 'panel'))
        ->reject(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'can:')))
        ->map(fn ($r) => $r->getName())->values()->all();

    expect(array_values(array_diff($sinCan, $libres)))->toBe([]);
    // Y todas usan capacidades que existen.
    $usadas = collect(Route::getRoutes()->getRoutes())->flatMap(fn ($r) => $r->gatherMiddleware())
        ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'can:'))->map(fn ($m) => substr($m, 4))->unique();
    expect($usadas->diff(array_keys(Permisos::CAPACIDADES))->values()->all())->toBe([]);
});

// ------------------------------------------------------------------ Superadministrador

test('el superadministrador es id configurado + rol guardado + cuenta activa; el implícito no cuenta', function () {
    expect($this->admin->esSuperadmin())->toBeTrue();
    $otroAdmin = e16Usuario('admin_programador');
    expect($otroAdmin->esSuperadmin())->toBeFalse(); // rol correcto, id no protegido

    // Mismo id sin rol guardado (y con el rol implícito de los tests): no.
    UsuarioRol::where('user_id', 1)->delete();
    config(['permisos.rol_implicito' => 'admin_programador']);
    expect(User::find(1)->esSuperadmin())->toBeFalse();
});

test('nadie puede cambiar el rol, desactivar ni cerrar las sesiones del superadministrador principal', function () {
    $otroAdmin = e16Usuario('admin_programador', ['name' => 'Otra Admin']);
    // Un usuario con permiso de administrar usuarios, pero que no es el superadmin.
    $this->actingAs($otroAdmin)->put(route('panel.usuarios.update', $this->admin), ['nombre' => 'X', 'email' => $this->admin->email, 'rol' => 'socio'])->assertForbidden();
    $this->actingAs($otroAdmin)->patch(route('panel.usuarios.estado', $this->admin), ['activo' => false, 'motivo' => 'Probando el bloqueo'])
        ->assertSessionHasErrors('activo');
    $this->actingAs($otroAdmin)->post(route('panel.usuarios.sesiones', $this->admin))->assertSessionHasErrors('sesiones');
    $this->actingAs($otroAdmin)->put(route('panel.usuarios.permisos', $this->admin), ['permiso' => 'administrar', 'otorgar' => false])->assertForbidden();

    // Él mismo tampoco se quita el rol ni se desactiva.
    $this->actingAs($this->admin->fresh())->put(route('panel.usuarios.update', $this->admin), ['nombre' => 'Admin Principal', 'email' => $this->admin->email, 'rol' => 'socio'])
        ->assertSessionHasErrors('rol');
    $this->actingAs($this->admin->fresh())->patch(route('panel.usuarios.estado', $this->admin), ['activo' => false, 'motivo' => 'Me desactivo'])
        ->assertSessionHasErrors('activo');

    expect($this->admin->fresh()->rol())->toBe('admin_programador')
        ->and($this->admin->fresh()->estaActivo())->toBeTrue()
        ->and($this->admin->fresh()->esSuperadmin())->toBeTrue();
});

test('solo el superadministrador asigna el rol admin programador', function () {
    $otroAdmin = e16Usuario('admin_programador');
    $vendedor = e16Usuario('vendedor');
    $this->actingAs($otroAdmin)->put(route('panel.usuarios.update', $vendedor), ['nombre' => $vendedor->name, 'email' => $vendedor->email, 'rol' => 'admin_programador'])
        ->assertSessionHasErrors('rol');
    // Tampoco puede tocar a otro admin_programador.
    $tercero = e16Usuario('admin_programador');
    $this->actingAs($otroAdmin)->put(route('panel.usuarios.update', $tercero), ['nombre' => 'X', 'email' => $tercero->email, 'rol' => 'socio'])->assertForbidden();

    $this->actingAs($this->admin)->put(route('panel.usuarios.update', $vendedor), ['nombre' => $vendedor->name, 'email' => $vendedor->email, 'rol' => 'admin_programador'])
        ->assertSessionHasNoErrors();
    expect($vendedor->fresh()->rol())->toBe('admin_programador')->and($vendedor->fresh()->esSuperadmin())->toBeFalse();
});

// ------------------------------------------------------------------ Escalada de privilegios

test('nadie se eleva a sí mismo: ni rol, ni permisos, ni por la consola de usuarios', function () {
    foreach (['socio', 'vendedor', 'tecnico', 'asistente'] as $rol) {
        $u = e16Usuario($rol);
        expect(e16Estado($u, 'put', route('panel.usuarios.update', $u), ['nombre' => $u->name, 'email' => $u->email, 'rol' => 'admin_programador']))->toBe(403)
            ->and(e16Estado($u, 'put', route('panel.usuarios.permisos', $u), ['permiso' => 'administrar', 'otorgar' => true]))->toBe(403)
            ->and(e16Estado($u, 'post', route('panel.usuarios.store'), ['nombre' => 'Cómplice', 'email' => 'complice@prueba.invalid', 'rol' => 'admin_programador']))->toBe(403)
            ->and(e16Estado($u, 'patch', route('panel.usuarios.estado', $this->admin), ['activo' => false, 'motivo' => 'Golpe de estado']))->toBe(403);
        expect($u->fresh()->rol())->toBe($rol)->and(UsuarioPermiso::where('user_id', $u->id)->count())->toBe(0);
    }
    // Un admin no programador tampoco cambia su propio rol ni sus permisos.
    $otroAdmin = e16Usuario('admin_programador');
    $this->actingAs($otroAdmin)->put(route('panel.usuarios.permisos', $otroAdmin), ['permiso' => 'ver_credenciales', 'otorgar' => true])->assertSessionHasErrors('permiso');
    expect(User::where('email', 'complice@prueba.invalid')->exists())->toBeFalse();
});

test('los campos sensibles del usuario no se asignan por formularios de perfil', function () {
    $u = e16Usuario('vendedor');
    $this->actingAs($u)->put(route('settings.profile.update'), ['name' => 'Vendedor', 'email' => $u->email, 'activo' => true, 'rol' => 'admin_programador', 'id' => 1])
        ->assertSessionHasNoErrors();
    expect($u->fresh()->rol())->toBe('vendedor')->and($u->fresh()->id)->not->toBe(1);
});

// ------------------------------------------------------------------ Administración de usuarios

test('el admin crea una cuenta con rol, sin contraseña conocida, y se envía la invitación', function () {
    Notification::fake();
    $this->actingAs($this->admin)->get(route('panel.usuarios.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Usuarios/Index')->has('usuarios', 1)->has('roles', 5)->where('usuarios.0.protegido', true)
            // La prop compartida "capacidades" (menú) no la pisa el catálogo de la página.
            ->has('capacidades', count(Permisos::CAPACIDADES))->where('capacidades.0', array_key_first(Permisos::CAPACIDADES))->has('catalogo_capacidades', count(Permisos::CAPACIDADES)));

    $this->actingAs($this->admin)->post(route('panel.usuarios.store'), ['nombre' => 'Lucía Vendedora', 'email' => '  Lucia@Prueba.INVALID ', 'rol' => 'vendedor'])
        ->assertSessionHasNoErrors();

    $u = User::where('email', 'lucia@prueba.invalid')->sole();
    expect($u->rol())->toBe('vendedor')
        ->and($u->hasVerifiedEmail())->toBeFalse()
        ->and(UsuarioPermiso::where('user_id', $u->id)->count())->toBe(0)
        ->and(Auditoria::where('accion', 'usuario.crear')->where('entidad_id', $u->id)->value('actor_id'))->toBe($this->admin->id);
    Notification::assertSentTo($u, InvitacionCuenta::class);

    // Email repetido (sin importar mayúsculas) y rol inválido se rechazan.
    $this->actingAs($this->admin)->post(route('panel.usuarios.store'), ['nombre' => 'Otra', 'email' => 'LUCIA@prueba.invalid', 'rol' => 'socio'])->assertSessionHasErrors('email');
    $this->actingAs($this->admin)->post(route('panel.usuarios.store'), ['nombre' => 'Otra', 'email' => 'otra@prueba.invalid', 'rol' => 'gerente'])->assertSessionHasErrors('rol');
});

test('la invitación lleva a elegir contraseña, confirma el email y permite entrar', function () {
    $u = e16Usuario('tecnico', ['email' => 'tec@prueba.invalid', 'email_verified_at' => null]);
    $token = Password::createToken($u);

    $this->get(route('password.reset', ['token' => $token, 'email' => $u->email, 'invitacion' => 1]))
        ->assertInertia(fn (Assert $p) => $p->component('Login/RestablecerContrasena')->where('invitacion', true));
    $this->post(route('password.update'), ['token' => $token, 'email' => $u->email, 'password' => 'Taller#2026', 'password_confirmation' => 'Taller#2026'])
        ->assertRedirect(route('login'));

    expect($u->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->post(route('login.store'), ['email' => 'tec@prueba.invalid', 'password' => 'Taller#2026'])->assertRedirect(route('panel'));
});

test('editar, permisos extra, desactivar con motivo, reactivar y cerrar sesiones quedan auditados', function () {
    Notification::fake();
    $u = e16Usuario('socio', ['name' => 'Lourdes Prueba']);

    $this->actingAs($this->admin)->put(route('panel.usuarios.update', $u), ['nombre' => 'Lourdes P.', 'email' => $u->email, 'rol' => 'vendedor'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.usuarios.permisos', $u), ['permiso' => 'ver_credenciales', 'otorgar' => true])->assertSessionHasNoErrors();
    expect($u->fresh()->rol())->toBe('vendedor')->and($u->fresh()->tieneCapacidad('credenciales.ver'))->toBeTrue();

    // Desactivar exige motivo.
    $this->actingAs($this->admin)->patch(route('panel.usuarios.estado', $u), ['activo' => false])->assertSessionHasErrors('motivo');
    DB::table('sessions')->insert(['id' => 'sesion-de-prueba-1', 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);
    DB::table('sessions')->insert(['id' => 'sesion-del-admin-1', 'user_id' => $this->admin->id, 'payload' => '', 'last_activity' => time()]);
    $this->actingAs($this->admin)->patch(route('panel.usuarios.estado', $u), ['activo' => false, 'motivo' => 'Licencia prolongada'])->assertSessionHasNoErrors();

    $u = $u->fresh();
    expect($u->estaActivo())->toBeFalse()
        ->and($u->desactivado_por)->toBe($this->admin->id)
        ->and(DB::table('sessions')->where('user_id', $u->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $this->admin->id)->count())->toBe(1) // las de otros no se tocan
        ->and(Permisos::capacidades($u))->toBe([]);

    $this->actingAs($this->admin)->patch(route('panel.usuarios.estado', $u), ['activo' => true])->assertSessionHasNoErrors();
    expect($u->fresh()->estaActivo())->toBeTrue();

    DB::table('sessions')->insert(['id' => 'sesion-de-prueba-2', 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);
    $token = $u->fresh()->remember_token;
    $this->actingAs($this->admin)->post(route('panel.usuarios.sesiones', $u))->assertSessionHasNoErrors();
    expect(DB::table('sessions')->where('user_id', $u->id)->count())->toBe(0)->and($u->fresh()->remember_token)->not->toBe($token);

    expect(Auditoria::where('entidad_id', $u->id)->orderBy('id')->pluck('accion')->all())
        ->toBe(['usuario.rol', 'usuario.editar', 'usuario.permiso', 'usuario.desactivar', 'usuario.activar', 'usuario.sesiones'])
        ->and(Auditoria::where('accion', 'usuario.desactivar')->value('motivo'))->toBe('Licencia prolongada');
});

test('la auditoría no se puede modificar ni borrar', function () {
    $a = Auditoria::registrar('usuario.editar', $this->admin, ['a' => 1], ['a' => 2], null, $this->admin);
    expect(fn () => $a->update(['motivo' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $a->delete())->toThrow(LogicException::class);
    expect(Auditoria::find($a->id)->motivo)->toBeNull();
});

// ------------------------------------------------------------------ Cuentas desactivadas y login

test('una cuenta desactivada no inicia sesión y su sesión abierta se cierra en el próximo pedido', function () {
    $u = e16Usuario('vendedor', ['email' => 'baja@prueba.invalid', 'password' => 'Taller#2026']);
    $this->actingAs($u)->get(route('panel.clientes.index'))->assertOk();

    $u->forceFill(['activo' => false])->save();
    $this->actingAs($u->fresh())->get(route('panel.clientes.index'))->assertRedirect(route('login'));
    $this->assertGuest();

    // El login da el mismo mensaje que una contraseña incorrecta.
    $this->post(route('login.store'), ['email' => 'baja@prueba.invalid', 'password' => 'Taller#2026'])
        ->assertSessionHas('error', 'El email o la contraseña no son correctos.');
    $this->assertGuest();
});

test('el login no revela si el email existe', function () {
    $existe = $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'incorrecta']);
    $noExiste = $this->post(route('login.store'), ['email' => 'nadie@prueba.invalid', 'password' => 'incorrecta']);
    expect($existe->getSession()->get('error'))->toBe($noExiste->getSession()->get('error'))
        ->and($noExiste->getSession()->get('errors'))->toBeNull();
});

test('una cuenta sin verificar no entra al panel', function () {
    $u = e16Usuario('vendedor', ['email_verified_at' => null]);
    $this->actingAs($u)->get(route('panel.clientes.index'))->assertRedirect(route('verification.notice'));
});

// ------------------------------------------------------------------ Recuperación de contraseña

test('recuperar contraseña da el mismo mensaje exista o no el email, y solo envía a cuentas activas', function () {
    Notification::fake();
    $activa = e16Usuario('vendedor', ['email' => 'activa@prueba.invalid']);
    $baja = e16Usuario('vendedor', ['email' => 'baja@prueba.invalid', 'activo' => false]);

    foreach (['activa@prueba.invalid', 'nadie@prueba.invalid', 'baja@prueba.invalid'] as $email) {
        $this->post(route('password.email'), ['email' => $email])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', ForgotPasswordController::MENSAJE);
    }
    Notification::assertSentTo($activa, ForgotPasswordEmail::class);
    Notification::assertNotSentTo($baja, ForgotPasswordEmail::class);
    expect(ForgotPasswordController::MENSAJE)->toBe('Si existe una cuenta asociada a este correo, recibirás instrucciones para recuperar tu contraseña.');
});

test('cambiar la contraseña desde Ajustes exige las mismas reglas fuertes', function () {
    $u = e16Usuario('vendedor', ['password' => 'Actual#2026']);
    $this->actingAs($u)->put(route('settings.password.update'), ['current_password' => 'Actual#2026', 'password' => 'debil123', 'password_confirmation' => 'debil123'])
        ->assertSessionHasErrors('password');
});

// ------------------------------------------------------------------ Simulación

test('una preferencia de simulación vieja no pasa a la demo a quien no tiene el permiso', function () {
    $u = e16Usuario('vendedor');
    $u->forceFill(['preferencias' => ['simulacion' => true]])->save();
    expect($u->fresh()->enSimulacion())->toBeFalse();
});

// ------------------------------------------------------------------ Consola

test('usuarios:rol exige el nombre exacto, no da admin a ids no protegidos y sin --aplicar no cambia nada', function () {
    $u = e16Usuario(null, ['name' => 'Lourdes Soledad Prueba']);

    $this->artisan('usuarios:rol', ['usuario' => $u->id, 'rol' => 'socio', '--nombre' => 'Lourdes'])->assertFailed();
    $this->artisan('usuarios:rol', ['usuario' => $u->id, 'rol' => 'admin_programador', '--nombre' => 'Lourdes Soledad Prueba', '--aplicar' => true])->assertFailed();
    $this->artisan('usuarios:rol', ['usuario' => $u->id, 'rol' => 'socio', '--nombre' => 'Lourdes Soledad Prueba'])->assertSuccessful();
    expect($u->fresh()->rol())->toBeNull();

    $this->artisan('usuarios:rol', ['usuario' => $u->id, 'rol' => 'socio', '--nombre' => 'Lourdes Soledad Prueba', '--aplicar' => true])->assertSuccessful();
    expect($u->fresh()->rol())->toBe('socio')
        ->and(UsuarioRol::count())->toBe(2)
        ->and(Auditoria::where('entidad_id', $u->id)->where('accion', 'usuario.rol')->value('actor'))->toBe('Consola');
});
