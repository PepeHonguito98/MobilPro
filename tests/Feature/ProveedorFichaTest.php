<?php

/**
 * Ficha del proveedor (contactos, dirección, artículos y su cuenta) y la compra pagada desde varias cuentas a la vez.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Proveedor;
use App\Models\ProveedorContacto;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Compras;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Sofía Socia']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->proveedor = Proveedor::create(['nombre' => 'PROV A', 'activo' => true]);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 15000, 'stock' => 0, 'activo' => true]);
    $this->modulo->proveedores()->attach($this->proveedor->id, ['preferido' => true, 'precio_venta' => 15000]);
});

function pfComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

test('la ficha del proveedor: artículos con precio solo para quien ve precios; la cuenta solo con finanzas', function () {
    pfComo($this->socio)->get(route('panel.proveedores.show', $this->proveedor))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Proveedores/Show')
            ->where('proveedor.nombre', 'PROV A')
            ->where('articulos.0.preferido', true)
            ->where('articulos.0.precio', '15000.00')
            ->where('cuenta.pendiente', '0.00'));

    // Alguien que solo ve proveedores: sin precios de venta ni la cuenta del proveedor.
    $soloVer = e17Usuario(null, ['name' => 'Solo proveedores']);
    Gate::before(fn (User $u, string $capacidad) => $u->id === $soloVer->id ? $capacidad === 'proveedores.ver' : null);
    pfComo($soloVer)->get(route('panel.proveedores.show', $this->proveedor))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('articulos.0.precio', null)->where('cuenta', null));

    pfComo($this->vendedor)->get(route('panel.proveedores.show', $this->proveedor))->assertForbidden();
});

test('contactos del proveedor: WhatsApp válido, uno inválido da error, editar, borrar y permiso', function () {
    pfComo($this->admin)->post(route('panel.proveedores.contactos.store', $this->proveedor), ['tipo' => 'whatsapp', 'valor' => '261 635 0112', 'etiqueta' => 'Ventas'])
        ->assertSessionHasNoErrors();
    $contacto = ProveedorContacto::query()->sole();
    expect($contacto->principal)->toBeTrue()
        ->and(collect($contacto->acciones())->pluck('tipo')->all())->toContain('whatsapp');

    pfComo($this->admin)->post(route('panel.proveedores.contactos.store', $this->proveedor), ['tipo' => 'whatsapp', 'valor' => '12'])
        ->assertSessionHasErrors('valor');

    pfComo($this->admin)->put(route('panel.proveedores.contactos.update', [$this->proveedor, $contacto]), ['tipo' => 'telefono', 'valor' => '261 444 5555'])
        ->assertSessionHasNoErrors();
    expect($contacto->fresh()->tipo)->toBe('telefono');

    // Un contacto de otro proveedor no se toca desde este.
    $otro = Proveedor::create(['nombre' => 'PROV B', 'activo' => true]);
    pfComo($this->admin)->delete(route('panel.proveedores.contactos.destroy', [$otro, $contacto]))->assertNotFound();

    pfComo($this->tecnico)->post(route('panel.proveedores.contactos.store', $this->proveedor), ['tipo' => 'email', 'valor' => 'a@b.com'])->assertForbidden();

    pfComo($this->admin)->delete(route('panel.proveedores.contactos.destroy', [$this->proveedor, $contacto]))->assertSessionHasNoErrors();
    expect(ProveedorContacto::query()->count())->toBe(0);
});

test('dirección, localidad y notas se guardan desde la ficha', function () {
    pfComo($this->admin)->put(route('panel.proveedores.update', $this->proveedor), [
        'nombre' => 'PROV A', 'direccion' => 'San Martín 123', 'localidad' => 'Mendoza', 'notas' => 'Entrega los martes',
    ])->assertSessionHasNoErrors();
    expect($this->proveedor->fresh()->only(['direccion', 'localidad', 'notas']))
        ->toBe(['direccion' => 'San Martín 123', 'localidad' => 'Mendoza', 'notas' => 'Entrega los martes']);
});

test('compra pagada desde dos cuentas: un pago por cuenta, cada saldo baja lo suyo y el resto queda por pagar', function () {
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    $mp = Cuentas::crearCuenta(['nombre' => 'Mercado Pago', 'tipo' => 'billetera'], $this->admin);
    foreach ([$banco, $mp] as $c) {
        Tesoreria::ingreso(['importe' => '50000', 'medio' => $c->medio, 'cuenta_financiera_id' => $c->id, 'concepto' => 'Fondo'], $this->admin);
    }

    pfComo($this->socio)->post(route('panel.compras.store'), [
        'proveedor_id' => $this->proveedor->id, 'importe' => '30000', 'comprobante_tipo' => 'factura', 'pagar_ahora' => 'transferencia',
        'pagos' => [['cuenta_financiera_id' => $banco->id, 'importe' => '10000'], ['cuenta_financiera_id' => $mp->id, 'importe' => '15000']],
    ])->assertSessionHasNoErrors();

    expect(ProveedorMovimiento::query()->where('tipo', 'pago')->count())->toBe(2)
        ->and(Cuentas::saldo($banco->id))->toBe('40000.00')
        ->and(Cuentas::saldo($mp->id))->toBe('35000.00')
        ->and(Compras::pendientes($this->proveedor->id)->sole()['pendiente'])->toBe('5000.00');
});

test('si lo pagado desde las cuentas supera el total, no se registra nada', function () {
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    Tesoreria::ingreso(['importe' => '50000', 'medio' => $banco->medio, 'cuenta_financiera_id' => $banco->id, 'concepto' => 'Fondo'], $this->admin);
    $cajaAntes = CajaMovimiento::query()->count();

    pfComo($this->socio)->post(route('panel.compras.store'), [
        'proveedor_id' => $this->proveedor->id, 'importe' => '30000', 'comprobante_tipo' => 'factura', 'pagar_ahora' => 'transferencia',
        'pagos' => [['cuenta_financiera_id' => $banco->id, 'importe' => '40000']],
    ])->assertSessionHasErrors('pagos');

    expect(ProveedorMovimiento::query()->count())->toBe(0)
        ->and(CajaMovimiento::query()->count())->toBe($cajaAntes);
});

test('categoría Local o Importador; el listado muestra número, ubicación y categoría; la búsqueda de la lista trae solo locales', function () {
    expect($this->proveedor->fresh()->categoria)->toBe('local');
    pfComo($this->admin)->put(route('panel.proveedores.update', $this->proveedor), ['nombre' => 'PROV A', 'categoria' => 'otra'])->assertSessionHasErrors('categoria');
    pfComo($this->admin)->put(route('panel.proveedores.update', $this->proveedor), [
        'nombre' => 'PROV A', 'categoria' => 'importador', 'direccion' => 'San Martín 123', 'localidad' => 'Mendoza',
    ])->assertSessionHasNoErrors();
    pfComo($this->admin)->post(route('panel.proveedores.contactos.store', $this->proveedor), ['tipo' => 'whatsapp', 'valor' => '261 635 0112'])->assertSessionHasNoErrors();
    $local = Proveedor::create(['nombre' => 'PROV LOCAL', 'activo' => true]);

    pfComo($this->socio)->get(route('panel.proveedores.index', ['buscar' => 'PROV']))->assertOk()->assertInertia(fn ($p) => $p
        ->where('proveedores.data.0.nombre', 'PROV A')
        ->where('proveedores.data.0.categoria', 'importador')
        ->where('proveedores.data.0.ubicacion', 'San Martín 123 · Mendoza')
        ->where('proveedores.data.0.contacto.tipo', 'whatsapp')
        ->where('proveedores.data.0.contacto.url', fn ($url) => str_contains((string) $url, 'wa.me/'))
        ->where('proveedores.data.1.contacto', null));

    $nombres = fn (array $q) => collect(pfComo($this->socio)->getJson(route('panel.compras.proveedores', $q))->assertOk()->json())->pluck('nombre')->all();
    expect($nombres(['locales' => 1, 'q' => 'PROV']))->toBe([$local->nombre])
        ->and($nombres(['q' => 'PROV']))->toContain('PROV A');
});

test('en la ficha del proveedor cada artículo lleva a su ficha o, sin permiso para editarla, al inventario buscándolo', function () {
    pfComo($this->admin)->get(route('panel.proveedores.show', $this->proveedor))
        ->assertInertia(fn (Assert $p) => $p->where('articulos.0.enlace', route('panel.inventario.edit', $this->modulo->id, false)));
    pfComo($this->socio)->get(route('panel.proveedores.show', $this->proveedor))
        ->assertInertia(fn (Assert $p) => $p->where('articulos.0.enlace', route('panel.inventario', ['buscar' => 'A10'], false)));
});

// ------------------------------------------------------------------ Listado: filtros, agrupación y modo edición

test('el listado filtra por categoría, estado, artículos y localidad, y agrupa con la cantidad de cada grupo', function () {
    Proveedor::create(['nombre' => 'IMPO B', 'activo' => true, 'categoria' => 'importador', 'localidad' => 'Córdoba']);
    Proveedor::create(['nombre' => 'LOCAL C', 'activo' => false, 'categoria' => 'local', 'localidad' => 'Rosario']);
    $this->proveedor->update(['categoria' => 'local', 'localidad' => 'Rosario']);
    $nombres = fn (array $q) => collect(pfComo($this->admin)->get(route('panel.proveedores.index', $q))->assertOk()
        ->viewData('page')['props']['proveedores']['data'])->pluck('nombre')->all();

    expect($nombres(['categoria' => 'importador']))->toBe(['IMPO B'])
        ->and($nombres(['estado' => 'inactivo']))->toBe(['LOCAL C'])
        ->and($nombres(['articulos' => 'con']))->toBe(['PROV A'])
        ->and($nombres(['articulos' => 'sin', 'localidad' => 'Rosario']))->toBe(['LOCAL C']);

    pfComo($this->admin)->get(route('panel.proveedores.index', ['agrupar' => 'localidad']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('grupos.Córdoba', 1)->where('grupos.Rosario', 2)
            ->where('proveedores.data.0.nombre', 'IMPO B')->where('localidades', ['Córdoba', 'Rosario']));
});

test('el modo edición guarda un campo por vez con las mismas reglas y solo con proveedores.editar', function () {
    Proveedor::create(['nombre' => 'OTRO', 'activo' => true]);
    $campo = fn (User $u, string $campo, mixed $valor) => pfComo($u)->patchJson(route('panel.proveedores.campo', $this->proveedor), ['campo' => $campo, 'valor' => $valor]);

    $campo($this->admin, 'nombre', '  prov   nuevo ')->assertOk()->assertJsonPath('fila.nombre', 'PROV NUEVO');
    $campo($this->admin, 'nombre', 'otro')->assertUnprocessable()->assertJsonValidationErrors('valor');
    $campo($this->admin, 'localidad', ' Mendoza ')->assertOk()->assertJsonPath('fila.localidad', 'Mendoza');
    $campo($this->admin, 'categoria', 'importador')->assertOk()->assertJsonPath('fila.categoria', 'importador');
    $campo($this->admin, 'categoria', 'mayorista')->assertUnprocessable();
    $campo($this->admin, 'activo', '0')->assertUnprocessable()->assertJsonValidationErrors('campo');
    $campo($this->socio, 'localidad', 'Salta')->assertForbidden();

    expect($this->proveedor->fresh())->nombre->toBe('PROV NUEVO')->localidad->toBe('Mendoza')->categoria->toBe('importador');
});
