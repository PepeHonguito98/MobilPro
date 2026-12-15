<?php

/**
 * Equipos para la venta: costo y ganancia en la tabla (solo con «inventario.costos») y «Modo edición» de precio y
 * costo («inventario.valores»). El costo de un equipo se registra en pesos en el historial de costos.
 */

use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\User;
use App\Support\Finanzas\Costos;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $d = Dispositivo::create(['marca_id' => Marca::obtenerOCrear('SAMSUNG')->id, 'modelo' => 'Galaxy A15']);
    $this->conCosto = EquipoVenta::create(['dispositivo_id' => $d->id, 'condicion' => 'nuevo', 'almacenamiento_gb' => 64, 'precio_venta' => 300000]);
    $this->sinCosto = EquipoVenta::create(['dispositivo_id' => $d->id, 'condicion' => 'nuevo', 'almacenamiento_gb' => 128, 'precio_venta' => 350000]);
    $this->aDefinir = EquipoVenta::create(['dispositivo_id' => $d->id, 'condicion' => 'nuevo', 'almacenamiento_gb' => 256]);
    Costos::registrar('equipo', $this->conCosto->id, '240000', $this->admin);
    Costos::registrar('equipo', $this->aDefinir->id, '400000', $this->admin);
});

function ecgComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

test('Socio y Programador ven costo y ganancia de cada equipo', function () {
    foreach ([$this->admin, e17Usuario('socio')] as $u) {
        ecgComo($u)->get(route('panel.equipos.index'))->assertOk()->assertInertia(fn ($p) => $p
            ->where('ver_costos', true)
            ->where('puede_valores', true)
            // Orden: almacenamiento 64, 128, 256.
            ->where('equipos.data.0.costo', '240000.00')
            ->where('equipos.data.0.ganancia', '60000.00')
            ->where('equipos.data.0.ganancia_pct', '25.0')
            ->where('equipos.data.1.costo', null)
            ->where('equipos.data.1.ganancia', null)
            ->where('equipos.data.2.costo', '400000.00')
            ->where('equipos.data.2.ganancia', null)); // precio «A definir»
    }
});

test('vendedor y técnico no reciben costo ni ganancia', function () {
    foreach (['vendedor', 'tecnico'] as $rol) {
        ecgComo(e17Usuario($rol))->get(route('panel.equipos.index'))->assertOk()->assertInertia(fn ($p) => $p
            ->where('ver_costos', false)
            ->where('puede_valores', false)
            ->missing('equipos.data.0.costo')
            ->missing('equipos.data.0.ganancia')
            ->missing('equipos.data.0.ganancia_pct'));
    }
});

test('modo edición: el costo va al historial (sin repetir el mismo valor) y devuelve la ganancia', function () {
    $antes = DB::table('costos_historial')->where('item_type', 'equipo')->where('item_id', $this->sinCosto->id)->count();

    ecgComo($this->admin)->patchJson(route('panel.equipos.valores', $this->sinCosto), ['campo' => 'costo', 'valor' => '280000'])->assertOk()
        ->assertJsonPath('costo_moneda', 'ARS')
        ->assertJsonPath('costo', '280000.00')
        ->assertJsonPath('ganancia', '70000.00');
    ecgComo($this->admin)->patchJson(route('panel.equipos.valores', $this->sinCosto), ['campo' => 'costo', 'valor' => '280000,00'])->assertOk();

    expect(DB::table('costos_historial')->where('item_type', 'equipo')->where('item_id', $this->sinCosto->id)->count())->toBe($antes + 1)
        ->and(Costos::actual('equipo', $this->sinCosto->id))->toBe('280000.00')
        ->and(DB::table('actividades')->where('accion', 'costo_cambiado')->count())->toBe(1);
});

test('modo edición: el precio se actualiza y un valor inválido se rechaza', function () {
    ecgComo(e17Usuario('socio'))->patchJson(route('panel.equipos.valores', $this->aDefinir), ['campo' => 'precio', 'valor' => '450000,50'])->assertOk()
        ->assertJsonPath('precio', '450000.50')
        ->assertJsonPath('ganancia', '50000.50');
    expect(DB::table('equipos_venta')->where('id', $this->aDefinir->id)->value('precio_venta'))->toEqual('450000.50')
        ->and(DB::table('actividades')->where('accion', 'precio_cambiado')->count())->toBe(1);

    ecgComo($this->admin)->patchJson(route('panel.equipos.valores', $this->aDefinir), ['campo' => 'precio', 'valor' => 'abc'])
        ->assertUnprocessable()->assertJsonValidationErrors('valor');
    ecgComo($this->admin)->patchJson(route('panel.equipos.valores', $this->aDefinir), ['campo' => 'stock', 'valor' => '5'])->assertUnprocessable();
});

test('sin «inventario.valores» no se puede editar precio ni costo', function () {
    foreach (['vendedor', 'tecnico'] as $rol) {
        ecgComo(e17Usuario($rol))->patchJson(route('panel.equipos.valores', $this->conCosto), ['campo' => 'costo', 'valor' => '1'])->assertForbidden();
    }
    expect(Costos::actual('equipo', $this->conCosto->id))->toBe('240000.00');
});
