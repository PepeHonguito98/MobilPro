<?php

/**
 * O4: lista de precios estándar de reparaciones. General por tipo de trabajo y categoría; el de un modelo manda. Se
 * propone al cargar una orden. La editan Programador y socios.
 */

use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\PrecioReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Support\Ordenes\PreciosReparacion;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->socio = e17Usuario('socio');
    $this->vendedor = e17Usuario('vendedor');
    $this->asistente = e17Usuario('asistente');
    $this->modulo = TipoTrabajo::query()->where('activo', true)->orderBy('id')->firstOrFail();
    $this->bateria = TipoTrabajo::query()->where('activo', true)->orderBy('id')->skip(1)->firstOrFail();
    $marca = Marca::obtenerOCrear('SAMSUNG');
    $this->a15 = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A15', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy A15')]);
});

function prComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function prGuardar(User $u, array $datos): mixed
{
    return prComo($u)->post(route('panel.precios_reparacion.guardar'), $datos);
}

test('el socio carga precios generales y por modelo; vaciarlo lo quita', function () {
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'minorista', 'precio' => '45.000'])->assertSessionHasErrors('precio');
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'minorista', 'precio' => '45000,5'])->assertSessionHasNoErrors();
    expect(PrecioReparacion::query()->sole()->getRawOriginal('precio'))->toEqual('45000.50');
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'minorista', 'precio' => '50000'])->assertSessionHasNoErrors();
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'dispositivo_id' => $this->a15->id, 'categoria' => 'minorista', 'precio' => '60000'])->assertSessionHasNoErrors();

    expect(PrecioReparacion::query()->count())->toBe(2)
        ->and(PrecioReparacion::query()->whereNull('dispositivo_id')->sole()->getRawOriginal('precio'))->toEqual('50000.00');

    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'dispositivo_id' => $this->a15->id, 'categoria' => 'minorista', 'precio' => ''])->assertSessionHasNoErrors();
    expect(PrecioReparacion::query()->count())->toBe(1);
});

test('la sugerencia suma los tipos, usa el precio del modelo y respeta la categoría', function () {
    foreach ([[$this->modulo->id, null, 'minorista', '50000'], [$this->modulo->id, $this->a15->id, 'minorista', '60000'],
        [$this->bateria->id, null, 'minorista', '20000'], [$this->modulo->id, null, 'mayorista', '40000']] as [$tipo, $modelo, $cat, $precio]) {
        prGuardar($this->socio, ['tipo_trabajo_id' => $tipo, 'dispositivo_id' => $modelo, 'categoria' => $cat, 'precio' => $precio])->assertSessionHasNoErrors();
    }
    $sugerir = fn (array $q) => prComo($this->vendedor)->getJson(route('panel.precios_reparacion.sugerencia', $q))->assertOk()->json('sugerido');

    expect($sugerir(['tipos' => [$this->modulo->id, $this->bateria->id], 'categoria' => 'minorista'])['total'])->toBe('70000.00')
        ->and($sugerir(['tipos' => [$this->modulo->id, $this->bateria->id], 'categoria' => 'minorista', 'dispositivo_id' => $this->a15->id])['total'])->toBe('80000.00');
    $mayorista = $sugerir(['tipos' => [$this->modulo->id, $this->bateria->id], 'categoria' => 'mayorista']);
    expect($mayorista['total'])->toBe('40000.00')->and($mayorista['sin_precio'])->toBe([$this->bateria->nombre]);
});

test('el vendedor no edita la lista y el asistente (sin importes) no recibe sugerencias', function () {
    prGuardar($this->vendedor, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'minorista', 'precio' => '1'])->assertForbidden();
    prComo($this->vendedor)->get(route('panel.precios_reparacion.index'))->assertForbidden();
    prComo($this->asistente)->getJson(route('panel.precios_reparacion.sugerencia', ['tipos' => [$this->modulo->id], 'categoria' => 'minorista']))->assertForbidden();
    prComo($this->socio)->get(route('panel.precios_reparacion.index'))->assertOk();
});

test('la mano de obra se guarda aparte del total y no cambia lo que se propone al recibir', function () {
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'mayorista', 'precio' => '40000'])->assertSessionHasNoErrors();
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => '8000'])->assertSessionHasNoErrors();
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'dispositivo_id' => $this->a15->id, 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => '15000'])->assertSessionHasNoErrors();
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'mayorista', 'concepto' => 'otro', 'precio' => '1'])->assertSessionHasErrors('concepto');

    expect(PrecioReparacion::query()->count())->toBe(3)
        ->and(PreciosReparacion::actual($this->modulo->id, null, 'mayorista'))->toBe('40000.00')
        ->and(PreciosReparacion::actual($this->modulo->id, null, 'mayorista', 'mano_obra'))->toBe('8000.00');

    // La recepción sigue proponiendo el total; la mano de obra del modelo manda sobre la general.
    $sugerido = prComo($this->vendedor)->getJson(route('panel.precios_reparacion.sugerencia', ['tipos' => [$this->modulo->id], 'categoria' => 'mayorista', 'dispositivo_id' => $this->a15->id]))->json('sugerido');
    expect($sugerido['total'])->toBe('40000.00')
        ->and(PreciosReparacion::manoObra([$this->modulo->id], $this->a15->id, 'mayorista')['total'])->toBe('15000.00')
        ->and(PreciosReparacion::manoObra([$this->modulo->id], null, 'mayorista')['total'])->toBe('8000.00');

    $general = collect(PreciosReparacion::lista()['tipos'])->firstWhere('id', $this->modulo->id);
    expect($general['mayorista'])->toBe('40000.00')->and($general['mano_mayorista'])->toBe('8000.00')->and($general['mano_minorista'])->toBeNull();

    // Vaciar la mano de obra no toca el total.
    prGuardar($this->socio, ['tipo_trabajo_id' => $this->modulo->id, 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => ''])->assertSessionHasNoErrors();
    expect(PreciosReparacion::actual($this->modulo->id, null, 'mayorista', 'mano_obra'))->toBeNull()
        ->and(PreciosReparacion::actual($this->modulo->id, null, 'mayorista'))->toBe('40000.00');
});
