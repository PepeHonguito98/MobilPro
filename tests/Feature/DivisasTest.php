<?php

/**
 * Divisas (/panel/divisas): monedas y su valor en pesos argentinos, con historial de valores. Programador y Socio ven
 * y editan; los demás roles no entran. El MODO AVATAR elimina divisas y valores.
 */

use App\Models\AvatarIntervencion;
use App\Models\Divisa;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
});

function divComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

test('crea una divisa con su primer valor y valida código, nombre y valor', function () {
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'usd', 'nombre' => 'Dólar', 'simbolo' => 'US$', 'valor' => '1200,50'])
        ->assertSessionHasNoErrors();

    $usd = Divisa::query()->sole();
    expect($usd->codigo)->toBe('USD')
        ->and(DB::table('divisa_cotizaciones')->where('divisa_id', $usd->id)->sole())
        ->valor->toEqual('1200.50')
        ->registrada_por->toBe($this->admin->id);

    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'USD', 'nombre' => 'Otro'])->assertSessionHasErrors('codigo');
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'ARS', 'nombre' => 'Peso'])->assertSessionHasErrors('codigo');
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'U1', 'nombre' => 'Raro'])->assertSessionHasErrors('codigo');
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'EUR', 'nombre' => 'Dólar'])->assertSessionHasErrors('nombre');
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'EUR', 'nombre' => 'Euro', 'valor' => '0'])->assertSessionHasErrors('valor');
    expect(Divisa::query()->count())->toBe(1);
});

test('un valor nuevo pasa a ser el actual y el anterior queda en el historial', function () {
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'USDT', 'nombre' => 'Tether', 'valor' => '1100']);
    $usdt = Divisa::query()->sole();

    divComo($this->admin)->post(route('panel.divisas.cotizar', $usdt), ['valor' => '1250.75', 'vigente_desde' => now('America/Argentina/Buenos_Aires')->toDateString(), 'nota' => 'Blue'])
        ->assertSessionHasNoErrors();
    divComo($this->admin)->post(route('panel.divisas.cotizar', $usdt), ['valor' => '-5'])->assertSessionHasErrors('valor');
    divComo($this->admin)->post(route('panel.divisas.cotizar', $usdt), ['valor' => 'abc'])->assertSessionHasErrors('valor');
    divComo($this->admin)->post(route('panel.divisas.cotizar', $usdt), ['valor' => '10', 'vigente_desde' => now()->addDay()->toDateString()])
        ->assertSessionHasErrors('vigente_desde');

    divComo($this->admin)->get(route('panel.divisas.index'))->assertOk()
        ->assertInertia(fn ($p) => $p->component('Finanzas/Divisas')
            ->where('migrada', true)
            ->where('principal', 'ARS')
            ->where('divisas.0.actual.valor', '1250.75')
            ->where('divisas.0.actual.nota', 'Blue')
            ->where('divisas.0.actual.usuario', 'Programador')
            ->where('divisas.0.historial.1.valor', '1100.00')
            ->has('divisas.0.historial', 2));
});

test('se edita y se desactiva; el código no cambia si ya tiene valores', function () {
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'EUR', 'nombre' => 'Euro', 'valor' => '1300']);
    $eur = Divisa::query()->sole();

    divComo($this->admin)->put(route('panel.divisas.update', $eur), ['codigo' => 'EURO', 'nombre' => 'Euro', 'activa' => true])->assertSessionHasErrors('codigo');
    divComo($this->admin)->put(route('panel.divisas.update', $eur), ['codigo' => 'EUR', 'nombre' => 'Euro europeo', 'simbolo' => '€', 'activa' => false])
        ->assertSessionHasNoErrors();

    expect($eur->fresh())->nombre->toBe('Euro europeo')->simbolo->toBe('€')->activa->toBeFalse();
});

test('Socio ve y edita; vendedor, técnico y asistente no entran', function () {
    $socio = e17Usuario('socio');
    divComo($socio)->get(route('panel.divisas.index'))->assertOk();
    divComo($socio)->post(route('panel.divisas.store'), ['codigo' => 'BRL', 'nombre' => 'Real'])->assertSessionHasNoErrors();
    $brl = Divisa::query()->sole();

    foreach (['vendedor', 'tecnico', 'asistente'] as $rol) {
        $u = e17Usuario($rol);
        divComo($u)->get(route('panel.divisas.index'))->assertForbidden();
        divComo($u)->post(route('panel.divisas.store'), ['codigo' => 'CLP', 'nombre' => 'Peso chileno'])->assertForbidden();
        divComo($u)->put(route('panel.divisas.update', $brl), ['codigo' => 'BRL', 'nombre' => 'X', 'activa' => true])->assertForbidden();
        divComo($u)->post(route('panel.divisas.cotizar', $brl), ['valor' => '200'])->assertForbidden();
    }
    // El socio no usa el MODO AVATAR.
    divComo($socio)->delete(route('panel.avatar.divisas.eliminar', $brl), ['motivo' => 'Cargada por error', 'confirmacion' => 'BRL'])->assertForbidden();
    expect(Divisa::query()->count())->toBe(1);
});

test('MODO AVATAR: elimina un valor del historial y una divisa con todo su historial', function () {
    divComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'USD', 'nombre' => 'Dólar', 'valor' => '1000']);
    $usd = Divisa::query()->sole();
    divComo($this->admin)->post(route('panel.divisas.cotizar', $usd), ['valor' => '9999']);
    $equivocado = DB::table('divisa_cotizaciones')->where('valor', '9999')->value('id');

    divComo($this->admin)->delete(route('panel.avatar.divisas.valores.eliminar', $equivocado), ['motivo' => 'Valor mal cargado'])->assertForbidden();
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();

    divComo($this->admin)->delete(route('panel.avatar.divisas.valores.eliminar', $equivocado), ['motivo' => 'Valor mal cargado'])->assertSessionHasNoErrors();
    divComo($this->admin)->get(route('panel.divisas.index'))->assertInertia(fn ($p) => $p->where('divisas.0.actual.valor', '1000.00')->has('divisas.0.historial', 1));

    divComo($this->admin)->delete(route('panel.avatar.divisas.eliminar', $usd), ['motivo' => 'Cargada por error', 'confirmacion' => 'EUR'])
        ->assertSessionHasErrors('confirmacion');
    divComo($this->admin)->delete(route('panel.avatar.divisas.eliminar', $usd), ['motivo' => 'Cargada por error', 'confirmacion' => 'usd'])
        ->assertSessionHasNoErrors();

    expect(Divisa::query()->count())->toBe(0)
        ->and(DB::table('divisa_cotizaciones')->count())->toBe(0)
        ->and(AvatarIntervencion::query()->orderBy('id')->pluck('operacion')->all())->toBe(['cotizacion_eliminar', 'divisa_eliminar'])
        ->and(AvatarIntervencion::query()->pluck('referencia')->every(fn ($r) => mb_strlen($r) <= 30))->toBeTrue();
});
