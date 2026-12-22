<?php

/**
 * K1: «Avisarle cuando haya nuevo ingreso». Cuenta como ingreso lo que entra por una compra, un artículo nuevo con stock
 * y un equipo que se carga en Equipos en venta. Al entrar queda «llegó», se avisa en la campana y aparece en el Inicio;
 * marcarlo avisado lo cierra.
 */

use App\Models\ArticuloInventario;
use App\Models\AvisoIngreso;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\Notificacion;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Inventario\Stock;
use App\Support\Notificaciones\TiposNotificacion;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
    $this->cliente = Cliente::create(['nombre' => 'Lucía', 'apellido' => 'Pérez']);
    $this->cliente->contactos()->create(['tipo' => 'whatsapp', 'valor' => '+5492616350112', 'principal' => true]);
    $this->modulo = ArticuloInventario::create(['marca' => 'MOTOROLA', 'modelo' => 'G54', 'precio_venta' => 30000, 'stock' => 0, 'activo' => true, 'calidad' => 'OLED']);
    $marca = Marca::obtenerOCrear('SAMSUNG');
    $this->dispositivo = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A15', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy A15')]);
});

function aviComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function aviAnotar(User $u, array $datos): mixed
{
    return aviComo($u)->post(route('panel.avisos_ingreso.store'), $datos + ['cliente_id' => test()->cliente->id]);
}

test('un artículo que entra por una compra pasa el aviso a «llegó», avisa en la campana y aparece en el Inicio', function () {
    aviAnotar($this->vendedor, ['tipo' => 'articulo'])->assertSessionHasErrors('articulo_inventario_id');
    aviAnotar($this->vendedor, ['tipo' => 'articulo', 'articulo_inventario_id' => $this->modulo->id, 'nota' => 'Lo quiere en negro'])->assertSessionHasNoErrors();
    $aviso = AvisoIngreso::query()->sole();
    expect($aviso->estado)->toBe('esperando');

    // Una corrección de stock no cuenta como ingreso.
    Stock::mover($this->modulo, 1, 'ajuste_manual', null, $this->admin, 'Corrección');
    expect($aviso->fresh()->estado)->toBe('esperando');

    Stock::mover($this->modulo, 2, 'ingreso_mercaderia', null, $this->admin);
    $aviso->refresh();
    expect($aviso->estado)->toBe('llego')->and($aviso->llego_detalle)->toContain('G54')
        ->and(Notificacion::query()->where('tipo', TiposNotificacion::INGRESO_ESPERADO)->pluck('user_id')->all())
        ->toContain($this->vendedor->id, $this->admin->id)->not->toContain($this->tecnico->id);

    aviComo($this->vendedor)->get(route('panel'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('avisos_ingreso', 1)
            ->where('avisos_ingreso.0.cliente.nombre', $this->cliente->nombreCompleto())
            ->where('avisos_ingreso.0.whatsapp', '5492616350112')
            ->where('avisos_ingreso.0.mensaje', fn ($m) => str_contains($m, 'Hola Lucía') && str_contains($m, 'G54')));

    aviComo($this->vendedor)->post(route('panel.avisos_ingreso.avisado', $aviso))->assertSessionHasNoErrors();
    expect($aviso->fresh()->estado)->toBe('avisado')->and($aviso->fresh()->avisado_por)->toBe($this->vendedor->id);

    // Cerrado: un ingreso nuevo ya no lo toca.
    Stock::mover($this->modulo, 1, 'ingreso_mercaderia', null, $this->admin);
    expect($aviso->fresh()->estado)->toBe('avisado');
});

test('el aviso general salta con un equipo nuevo o un artículo nuevo con stock, y suma lo que siga entrando', function () {
    aviAnotar($this->vendedor, ['tipo' => 'general'])->assertSessionHasNoErrors();
    aviAnotar($this->vendedor, ['tipo' => 'equipo', 'dispositivo_id' => $this->dispositivo->id])->assertSessionHasNoErrors();
    [$general, $equipo] = AvisoIngreso::query()->orderBy('id')->get()->all();

    EquipoVenta::create(['dispositivo_id' => $this->dispositivo->id, 'condicion' => 'usado', 'precio_venta' => 150000, 'stock' => 1]);
    expect($general->fresh()->estado)->toBe('llego')->and($equipo->fresh()->estado)->toBe('llego')
        ->and($equipo->fresh()->llego_detalle)->toContain('Galaxy A15');

    $proveedor = Proveedor::create(['nombre' => 'Proveedor Uno', 'activo' => true]);
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A05', 'precio_venta' => 20000, 'stock' => 3, 'activo' => true]);
    $articulo->proveedores()->attach($proveedor->id, ['preferido' => true]);
    Stock::mover($articulo->fresh(), 2, 'ingreso_mercaderia', null, $this->admin);

    expect($general->fresh()->llego_detalle)->toContain('Galaxy A15')->toContain('A05')
        // Al cliente no se le dice el proveedor.
        ->not->toContain('Proveedor Uno')
        // Una sola campanita por aviso.
        ->and(Notificacion::query()->where('tipo', TiposNotificacion::INGRESO_ESPERADO)->where('user_id', $this->vendedor->id)->count())->toBe(2);
});

test('el técnico no anota avisos y un aviso cerrado no se vuelve a cerrar', function () {
    aviAnotar($this->tecnico, ['tipo' => 'general'])->assertForbidden();
    aviAnotar($this->vendedor, ['tipo' => 'general'])->assertSessionHasNoErrors();
    $aviso = AvisoIngreso::query()->sole();

    aviComo($this->tecnico)->post(route('panel.avisos_ingreso.cancelar', $aviso))->assertForbidden();
    aviComo($this->vendedor)->post(route('panel.avisos_ingreso.cancelar', $aviso))->assertSessionHasNoErrors();
    expect($aviso->fresh()->estado)->toBe('cancelado');
    aviComo($this->vendedor)->post(route('panel.avisos_ingreso.avisado', $aviso))->assertSessionHasErrors('aviso');

    aviComo($this->vendedor)->get(route('panel.clientes.show', $this->cliente))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('avisos_ingreso.0.estado', 'cancelado')->where('avisos_ingreso.0.abierto', false));
});
