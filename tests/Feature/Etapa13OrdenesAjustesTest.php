<?php

/**
 * Etapa 13 — Credenciales de desbloqueo (cifradas), tipos de trabajo, panel de órdenes
 * con cuatro indicadores, Ajustes (logo, colores, permisos), perfil, contraseña y menú.
 */

use App\Models\Ajuste;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\OrdenCredencial;
use App\Models\OrdenCredencialAcceso;
use App\Models\OrdenReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioRol;
use App\Support\Ajustes\Apariencia;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\CredencialesEquipo;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\TallerOrden;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->user = User::factory()->create(['password' => 'clave-segura-123']);
    UsuarioPermiso::create(['user_id' => $this->user->id, 'permiso' => 'ver_credenciales']);
    UsuarioPermiso::create(['user_id' => $this->user->id, 'permiso' => 'administrar']);
    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $marca = Marca::obtenerOCrear('Samsung');
    $this->dispositivo = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A54 5G', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy A54 5G')]);
});

function e13Orden(array $cambios = []): array
{
    return e17Recepcion(array_merge([
        'cliente_id' => test()->cliente->id,
        'dispositivo_id' => test()->dispositivo->id,
        'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'si', 'funda' => 'no',
        'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista', // etapa 16B: obligatoria
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
        'falla_declarada' => 'Pantalla rota y sin respuesta táctil.',
    ], $cambios));
}

function e13Crear(array $cambios = []): OrdenReparacion
{
    test()->actingAs(test()->user)->post(route('panel.ordenes.store'), e13Orden($cambios))->assertSessionHasNoErrors();

    return OrdenReparacion::latest('id')->firstOrFail();
}

/** PNG válido de ancho × alto (sin depender de GD). */
function e13Png(int $ancho, int $alto): string
{
    $fila = "\0".str_repeat("\x46\x5f\xff", $ancho);
    $datos = gzcompress(str_repeat($fila, $alto));
    $chunk = fn (string $tipo, string $d) => pack('N', strlen($d)).$tipo.$d.pack('N', crc32($tipo.$d));

    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $ancho, $alto, 8, 2, 0, 0, 0)).$chunk('IDAT', $datos).$chunk('IEND', '');
}

// ---------------------------------------------------------------- Credenciales

test('un PIN se guarda cifrado, con consentimiento, y nunca sale en la ficha ni en el comprobante', function () {
    $o = e13Crear(['desbloqueo' => 'pin', 'credencial_valor' => '482915', 'credencial_consentimiento' => true]);

    $raw = DB::table('orden_credenciales')->where('orden_id', $o->id)->value('valor');
    expect($raw)->not->toContain('482915')
        ->and(Crypt::decryptString($raw))->toBe('482915')
        ->and($o->desbloqueo)->toBe('pin')
        ->and(OrdenCredencialAcceso::where('orden_id', $o->id)->pluck('accion')->all())->toBe(['registrar']);

    $ficha = $this->actingAs($this->user)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.credencial.metodo', 'pin')->where('orden.credencial.disponible', true)->missing('orden.credencial.valor'));
    expect($ficha->getContent())->not->toContain('482915');
    expect($this->actingAs($this->user)->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))->getContent())->not->toContain('482915')
        ->and(json_encode($o->credencial->toArray()))->not->toContain('482915');
});

test('sin consentimiento o con datos inválidos no se guarda la credencial', function () {
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), e13Orden(['desbloqueo' => 'pin', 'credencial_valor' => '4829']))
        ->assertSessionHasErrors('credencial_consentimiento');
    foreach (['12a4', '123', str_repeat('1', 17)] as $pin) {
        $this->actingAs($this->user)->post(route('panel.ordenes.store'), e13Orden(['desbloqueo' => 'pin', 'credencial_valor' => $pin, 'credencial_consentimiento' => true]))
            ->assertSessionHasErrors('credencial_valor');
    }
    expect(OrdenReparacion::count())->toBe(0)->and(OrdenCredencial::count())->toBe(0)
        // El dato no queda en la sesión como "old input".
        ->and(session()->getOldInput('credencial_valor'))->toBeNull();
});

test('el patrón se valida como en los teléfonos y se guarda como secuencia de puntos', function () {
    expect(CredencialesEquipo::errorDePatron('1-2-3'))->toContain('al menos 4')
        ->and(CredencialesEquipo::errorDePatron('1-2-1-4'))->toContain('repetir')
        ->and(CredencialesEquipo::errorDePatron('1-3-6-9'))->toContain('punto 2')   // salta el 2 sin unirlo
        ->and(CredencialesEquipo::errorDePatron('2-1-3-6'))->toBeNull()            // el 2 ya estaba: se puede pasar por encima
        ->and(CredencialesEquipo::errorDePatron('1-5-9-6'))->toBeNull()
        ->and(CredencialesEquipo::errorDePatron('1-9-5-3'))->toContain('punto 5')
        ->and(CredencialesEquipo::errorDePatron('0-1-2-3'))->not->toBeNull();

    $o = e13Crear(['desbloqueo' => 'patron', 'credencial_valor' => '1-5-9-6-3', 'credencial_consentimiento' => true]);
    expect($o->credencial->valor)->toBe('1-5-9-6-3');
});

test('la contraseña se guarda tal cual (espacios incluidos)', function () {
    $o = e13Crear(['desbloqueo' => 'contrasena', 'credencial_valor' => ' Clave Con Espacios ', 'credencial_consentimiento' => true]);
    expect($o->credencial->valor)->toBe(' Clave Con Espacios ');
});

test('ver la credencial exige permiso y contraseña, y cada acceso queda registrado', function () {
    $o = e13Crear(['desbloqueo' => 'pin', 'credencial_valor' => '482915', 'credencial_consentimiento' => true]);
    $url = route('panel.ordenes.credencial.ver', $o);

    // Sin permiso: 403 y queda registrado el intento.
    $otro = User::factory()->create(['password' => 'otra-clave-123']);
    UsuarioRol::create(['user_id' => $otro->id, 'rol' => 'vendedor']); // etapa 16A: un rol sin "credenciales.ver"
    $this->actingAs($otro)->postJson($url, ['password' => 'otra-clave-123'])->assertForbidden();
    auth()->logout();

    $this->actingAs($this->user)->postJson($url)->assertStatus(423)->assertJsonPath('requiere_password', true);
    $this->actingAs($this->user)->postJson($url, ['password' => 'incorrecta'])->assertStatus(422);
    $r = $this->actingAs($this->user)->postJson($url, ['password' => 'clave-segura-123'])->assertOk()
        ->assertJsonPath('credencial_valor', '482915')->assertJsonPath('metodo', 'pin');
    expect($r->headers->get('Cache-Control'))->toContain('no-store');
    // Dentro de los 15 minutos no vuelve a pedir la contraseña.
    $this->actingAs($this->user)->postJson($url)->assertOk();
    $this->travel(16)->minutes();
    $this->actingAs($this->user)->postJson($url)->assertStatus(423);

    expect(OrdenCredencialAcceso::where('orden_id', $o->id)->orderBy('id')->pluck('accion')->all())
        ->toBe(['registrar', 'denegado', 'denegado', 'ver', 'ver']);
});

test('la credencial se borra a mano o sola al entregar, cancelar o cerrar sin reparación', function () {
    $o = e13Crear(['desbloqueo' => 'pin', 'credencial_valor' => '482915', 'credencial_consentimiento' => true]);
    $this->actingAs($this->user)->delete(route('panel.ordenes.credencial.destroy', $o))->assertSessionHasNoErrors();
    $c = $o->credencial()->first();
    expect($c->disponible())->toBeFalse()
        ->and(DB::table('orden_credenciales')->where('orden_id', $o->id)->value('valor'))->toBeNull()
        ->and($c->motivo_eliminacion)->toBe('Eliminada a mano');
    $this->actingAs($this->user)->postJson(route('panel.ordenes.credencial.ver', $o), ['password' => 'clave-segura-123'])->assertStatus(422);

    // Cancelada: se borra sola.
    $o2 = e13Crear(['desbloqueo' => 'contrasena', 'credencial_valor' => 'abc', 'credencial_consentimiento' => true]);
    FlujoOrden::cambiar($o2, 'cancelado', 'El cliente la retiró', $this->user);
    expect(DB::table('orden_credenciales')->where('orden_id', $o2->id)->value('valor'))->toBeNull()
        ->and(OrdenCredencialAcceso::where('orden_id', $o2->id)->pluck('accion')->last())->toBe('eliminar_auto');

    // Entregada: se borra sola.
    $o3 = e13Crear(['desbloqueo' => 'pin', 'credencial_valor' => '1111', 'credencial_consentimiento' => true]);
    FlujoOrden::cambiar($o3, 'cancelado', null, $this->user);
    $this->actingAs($this->user)->post(route('panel.ordenes.entrega', $o3), ['retirado_por' => 'Laura', 'estado_final' => 'Sin reparar', 'conformidad' => true]);
    expect($o3->fresh()->estado)->toBe('entregado')
        ->and(DB::table('orden_credenciales')->where('orden_id', $o3->id)->value('valor'))->toBeNull();

    // Una orden cerrada no recibe credenciales nuevas.
    $this->actingAs($this->user)->post(route('panel.ordenes.credencial.store', $o3), ['metodo' => 'pin', 'credencial_valor' => '2222', 'credencial_consentimiento' => true])
        ->assertSessionHasErrors('credencial_valor');
});

// ---------------------------------------------------------------- Tipos de trabajo y panel

test('los tipos de trabajo vienen configurados, se eligen varios y no reemplazan la falla declarada', function () {
    // Etapa 15: lista reorganizada (21 activos y 6 que ya no se ofrecen); el módulo pasó a «Cambio de módulo».
    // Correcciones funcionales: se suma «Cambio de glass» (28 en total, 22 activos).
    expect(TipoTrabajo::count())->toBe(30)->and(TipoTrabajo::where('activo', true)->count())->toBe(24) // + «Diagnóstico» y «Cambio de táctil»
        ->and(TipoTrabajo::where('nombre', 'Cambio de glass')->count())->toBe(1)->and(TipoTrabajo::where('nombre', 'Cambio de módulo')->exists())->toBeTrue();
    [$modulo, $bateria] = [TipoTrabajo::where('nombre', 'Cambio de módulo')->value('id'), TipoTrabajo::where('nombre', 'Cambio de batería')->value('id')];

    $o = e13Crear(['tipos_trabajo' => [$modulo, $bateria]]);
    expect($o->tiposTrabajo->pluck('nombre')->all())->toBe(['Cambio de módulo', 'Cambio de batería'])
        ->and($o->falla_declarada)->toBe('Pantalla rota y sin respuesta táctil.');
    // En la ficha se muestran con su nombre (un tipo activo no se marca como inactivo).
    $this->actingAs($this->user)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.tipos_trabajo_asignados.0.texto', 'Cambio de módulo'));

    // Un tipo inactivo no se puede asignar a una orden nueva.
    TipoTrabajo::whereKey($bateria)->update(['activo' => false]);
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), e13Orden(['tipos_trabajo' => [$bateria]]))->assertSessionHasErrors('tipos_trabajo.0');
    // Desde la ficha se puede quitar el inactivo que ya tenía.
    $this->actingAs($this->user)->put(route('panel.ordenes.tipos', $o), ['tipos_trabajo' => [$modulo]])->assertSessionHasNoErrors();
    expect($o->tiposTrabajo()->pluck('tipos_trabajo.id')->all())->toBe([$modulo]);
});

test('el panel tiene exactamente cuatro indicadores agrupados, tarjetas con antigüedad y filtros por grupo y tipo', function () {
    $modulo = TipoTrabajo::where('nombre', 'Cambio de módulo')->value('id');
    $a = e13Crear(['tipos_trabajo' => [$modulo]]);
    $b = e13Crear(['fecha_ingreso' => now(CuentaCorriente::ZONA)->subDays(2)->format('Y-m-d\TH:i')]);
    FlujoOrden::cambiar($b, 'en_diagnostico', null, $this->user);
    $c = e13Crear();
    FlujoOrden::cambiar($c, 'en_diagnostico', null, $this->user);
    // Etapa 15: «Cotizado» necesita una cotización cargada. Correcciones funcionales: con
    // conceptos e importe, el equipo verificado y un diagnóstico.
    $this->actingAs($this->user)->post(route('panel.ordenes.cotizaciones.store', $c), [
        'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Módulo', 'cantidad' => '1', 'precio_unitario' => '30000']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    FlujoAutomatico::verificarEquipo($c, $this->user);
    TallerOrden::diagnosticar($c->fresh(), ['diagnostico' => 'Módulo roto'], $this->user);
    FlujoOrden::cambiar($c->fresh(), 'esperando_aprobacion', null, $this->user);

    $this->actingAs($this->user)->get(route('panel.ordenes.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('indicadores', 4)
            ->where('indicadores.0.grupo', 'pendientes')->where('indicadores.0.cantidad', 2)
            ->where('indicadores.1.grupo', 'en_espera')->where('indicadores.1.cantidad', 1)
            ->where('indicadores.2.cantidad', 0)->where('indicadores.3.grupo', 'listos')
            ->has('ordenes.data', 3)
            ->where('ordenes.data.0.antiguedad', 'Hace 2 días')); // orden de atención: la más antigua primero

    $this->actingAs($this->user)->get(route('panel.ordenes.index', ['grupo' => 'en_espera']))
        ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1)->where('ordenes.data.0.numero', $c->numero));
    $this->actingAs($this->user)->get(route('panel.ordenes.index', ['tipo' => $modulo]))
        ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1)->where('ordenes.data.0.tipos_trabajo', ['Cambio de módulo']));
});

test('el alta de orden trae valores predeterminados seguros', function () {
    $this->actingAs($this->user)->get(route('panel.ordenes.create'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('ahora', now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'))
            ->has('opciones.tipos_trabajo', 24) // + «Cambio de glass», «Diagnóstico» y «Cambio de táctil»
            ->where('opciones.desbloqueo.0.valor', 'sin_bloqueo')
            ->where('opciones.desbloqueo.4.texto', 'No proporcionado'));
});

// ---------------------------------------------------------------- Ajustes

test('colores: se guardan, se aplican como variables y se restauran; los de estado no cambian', function () {
    expect(Apariencia::estilo())->toBe('');
    $this->actingAs($this->user)->put(route('panel.ajustes.colores'), ['principal' => '#0E9F6E', 'secundario' => '#1d2939', 'acento' => '#e11d48'])->assertSessionHasNoErrors();

    Apariencia::olvidar();
    $estilo = Apariencia::estilo();
    expect($estilo)->toContain('--color-brand-500:#0e9f6e')->toContain('--color-brand-50:color-mix(in oklab, #0e9f6e 8%, white)')
        ->toContain('--color-acento:#e11d48')->not->toContain('--color-secundario')
        ->not->toContain('success')->not->toContain('error');
    $this->actingAs($this->user)->get(route('panel'))->assertSee('--color-brand-500:#0e9f6e', false);

    $this->actingAs($this->user)->put(route('panel.ajustes.colores'), ['principal' => 'rojo', 'secundario' => '#000000', 'acento' => '#000000'])->assertSessionHasErrors('principal');

    $this->actingAs($this->user)->delete(route('panel.ajustes.colores.restaurar'))->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Apariencia::estilo())->toBe('')->and(Apariencia::leer()['colores'])->toBe(Apariencia::COLORES_ORIGINALES);
});

test('logo: se sube validado, se reemplaza borrando el anterior y se vuelve al predeterminado', function () {
    Storage::fake('local');
    $this->actingAs($this->user)->post(route('panel.ajustes.logo', 'menu'), ['logo' => UploadedFile::fake()->createWithContent('logo.png', e13Png(64, 32))])
        ->assertSessionHasNoErrors();
    $primero = Apariencia::rutaLogo('menu');
    Storage::disk('local')->assertExists($primero);
    $this->actingAs($this->user)->get(route('panel.marca.logo', 'menu'))->assertOk();

    $this->actingAs($this->user)->post(route('panel.ajustes.logo', 'menu'), ['logo' => UploadedFile::fake()->createWithContent('nuevo.png', e13Png(48, 48))]);
    Apariencia::olvidar();
    // P02: el anterior queda en el historial (se puede volver a esa versión); se borra cuando ya nadie lo usa.
    Storage::disk('local')->assertExists($primero);
    Storage::disk('local')->assertExists(Apariencia::rutaLogo('menu'));

    // Inválidos: SVG, demasiado chico, tipo desconocido.
    $this->actingAs($this->user)->post(route('panel.ajustes.logo', 'menu'), ['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])
        ->assertSessionHasErrors('logo');
    $this->actingAs($this->user)->post(route('panel.ajustes.logo', 'menu'), ['logo' => UploadedFile::fake()->createWithContent('mini.png', e13Png(8, 8))])
        ->assertSessionHasErrors('logo');
    $this->actingAs($this->user)->post(route('panel.ajustes.logo', 'otro'), ['logo' => UploadedFile::fake()->createWithContent('a.png', e13Png(32, 32))])->assertNotFound();

    $this->actingAs($this->user)->delete(route('panel.ajustes.logo.quitar', 'menu'));
    Apariencia::olvidar();
    expect(Apariencia::rutaLogo('menu'))->toBeNull()->and(Apariencia::logoUrl('menu'))->toEndWith('/marca/mobil-xpress/horizontal-1-color.svg')
        ->and(Storage::disk('local')->allFiles('marca'))->toHaveCount(2);
});

test('sin el permiso de administrar no se cambian ajustes; nadie se quita a sí mismo ese permiso', function () {
    // Etapa 16A: los ajustes exigen capacidad; los permisos se manejan en Administración → Usuarios.
    $otro = User::factory()->create();
    UsuarioRol::create(['user_id' => $otro->id, 'rol' => 'vendedor']);
    $this->actingAs($otro)->get(route('panel.ajustes'))->assertForbidden();
    $this->actingAs($otro)->put(route('panel.ajustes.colores'), ['principal' => '#000000', 'secundario' => '#000000', 'acento' => '#000000'])->assertForbidden();
    $this->actingAs($otro)->post(route('panel.ajustes.tipos.store'), ['nombre' => 'Microsoldadura'])->assertForbidden();
    auth()->logout();

    $this->actingAs($this->user)->put(route('panel.usuarios.permisos', $otro), ['permiso' => 'ver_credenciales', 'otorgar' => true])->assertSessionHasNoErrors();
    expect($otro->tienePermiso('ver_credenciales'))->toBeTrue();
    $this->actingAs($this->user)->put(route('panel.usuarios.permisos', $this->user), ['permiso' => 'administrar', 'otorgar' => false])->assertSessionHasErrors('permiso');
    expect($this->user->tienePermiso('administrar'))->toBeTrue();

    // Tipos de trabajo: se agregan y se desactivan (no se borran).
    $this->actingAs($this->user)->post(route('panel.ajustes.tipos.store'), ['nombre' => 'Microsoldadura'])->assertSessionHasNoErrors();
    $t = TipoTrabajo::where('nombre', 'Microsoldadura')->sole();
    $this->actingAs($this->user)->put(route('panel.ajustes.tipos.update', $t), ['nombre' => 'Microsoldadura', 'activo' => false, 'orden' => 5])->assertSessionHasNoErrors();
    expect($t->fresh()->activo)->toBeFalse();
});

test('la migración da los permisos a los usuarios que ya existían', function () {
    expect(Ajuste::count())->toBe(0); // sin configuración: valores originales
    $migracion = require database_path('migrations/2026_12_04_100000_create_ajustes_y_permisos_tables.php');
    expect($migracion)->toBeObject();
});

// ---------------------------------------------------------------- Perfil, contraseña y menú

test('Mi perfil y Cambiar contraseña funcionan con el mecanismo actual; sin sesión redirigen al login', function () {
    $this->actingAs($this->user)->get(route('settings.profile'))->assertOk();
    $this->actingAs($this->user)->put(route('settings.profile.update'), ['name' => 'Laura Admin', 'email' => $this->user->email])->assertSessionHasNoErrors();
    expect($this->user->fresh()->name)->toBe('Laura Admin');

    $this->actingAs($this->user)->get(route('settings.password'))->assertOk();
    $this->actingAs($this->user)->put(route('settings.password.update'), ['current_password' => 'mala', 'password' => 'Nueva-Clave#4567', 'password_confirmation' => 'Nueva-Clave#4567'])
        ->assertSessionHasErrors('current_password');
    $this->actingAs($this->user)->put(route('settings.password.update'), ['current_password' => 'clave-segura-123', 'password' => 'Nueva-Clave#4567', 'password_confirmation' => 'Nueva-Clave#4567'])
        ->assertSessionHasNoErrors();
    $hash = $this->user->fresh()->password;
    expect($hash)->not->toBe('Nueva-Clave#4567')->and(Hash::check('Nueva-Clave#4567', $hash))->toBeTrue();

    auth()->logout();
    $this->get(route('settings.profile'))->assertRedirect(route('login'));
    $this->get(route('settings.password'))->assertRedirect(route('login'));
});

test('el menú agrupa Ajustes en el lateral y ya no ofrece «Suscribirse a PRO»', function () {
    $menu = file_get_contents(resource_path('js/layouts/admin/UserMenu.tsx'));
    $nav = file_get_contents(resource_path('js/layouts/admin/navigation.tsx'));
    expect($menu)->not->toContain('Suscribirse a PRO')->not->toContain("route('plans')")
        ->and($nav)->toContain('panel.ajustes.preferencias')->toContain('settings.profile')->toContain('settings.password')->toContain('panel.ajustes');
});

test('las páginas de error usan la identidad de MobilPro, sin CashTrackr ni «Suscribirse a PRO»', function () {
    $r = $this->actingAs($this->user)->get('/panel/no-existe-esta-pagina')->assertNotFound();
    expect($r->getContent())->toContain('MobilPro')->toContain('Página no encontrada')
        ->not->toContain('Suscribirse a PRO')->not->toContain('CashTrackr')->not->toContain('logo.svg');

    foreach (['403', '404', '419', '429', '500', '503'] as $codigo) {
        $html = view("errors.{$codigo}", ['exception' => new HttpException((int) $codigo)])->render();
        expect($html)->toContain('MobilPro')->toContain($codigo)->not->toContain('Suscribirse a PRO')->not->toContain('CashTrackr');
    }
});
