<?php

/**
 * MODO AVATAR sobre gastos de la caja: corregir, anular y recuperar con motivo obligatorio, historial,
 * sin borrar nada y con la caja, la contabilidad y los balances consistentes.
 */

use App\Models\Alicuota;
use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\User;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Informes;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Impuestos\Desglose;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    agEncender($this->admin);
    $this->alquiler = GastoCategoria::where('nombre', 'like', 'Alquiler%')->firstOrFail();
    $this->otra = GastoCategoria::where('id', '!=', $this->alquiler->id)->where('activo', true)->firstOrFail();
});

function agEncender(User $u, bool $si = true): void
{
    $u->forceFill(['preferencias' => array_merge((array) $u->preferencias, ['avatar' => $si])])->save();
}

function agComo(?User $u = null): mixed
{
    auth()->forgetGuards();

    return test()->actingAs(($u ?? test()->admin)->fresh());
}

function agGasto(string $importe = '1000', string $medio = 'efectivo'): Gasto
{
    return Tesoreria::gasto(['categoria_id' => test()->alquiler->id, 'descripcion' => 'Gasto de prueba', 'importe' => $importe, 'medio' => $medio], null, test()->admin);
}

/** @param array<string, mixed> $cambios */
function agEditar(Gasto $g, array $cambios = [], string $motivo = 'Era una carga de prueba')
{
    $datos = ['categoria_id' => $g->categoria_id, 'descripcion' => $g->descripcion, 'importe' => Dinero::normalizar($g->getRawOriginal('importe')), 'medio' => $g->medio, 'motivo' => $motivo];

    return agComo()->put(route('panel.avatar.gasto.editar', $g), array_merge($datos, $cambios));
}

function agSaldoMedio(string $medio): string
{
    return collect(Informes::saldosPorMedio(now(CuentaCorriente::ZONA)->addMinute()->format('Y-m-d H:i:s')))->pluck('saldo', 'medio')->all()[$medio] ?? '0.00';
}

/** Gastos del estado de resultados y saldo de una cuenta de gasto, con la contabilidad al día. */
function agGastosContables(?GastoCategoria $cat = null): string
{
    Contabilidad::sincronizar();
    $desde = '2000-01-01';
    $hasta = '2100-01-01';
    if ($cat === null) {
        return Contabilidad::resultado($desde, $hasta)['gastos'];
    }

    return collect(Contabilidad::sumasYSaldos($desde, $hasta))->firstWhere('id', $cat->cuenta_id)['saldo'] ?? '0.00';
}

function agConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

/** La acción terminó bien: redirigió y sin errores. */
function agOk($r): void
{
    $r->assertRedirect()->assertSessionHasNoErrors();
}

function agVigente(Gasto $g): Gasto
{
    return Gasto::where('id', '>', $g->id)->whereNull('anulado_at')->orderByDesc('id')->firstOrFail();
}

test('corregir un gasto lo anula y registra otro correcto, y deja caja, contabilidad y balances al día', function () {
    $g = agGasto('1000');
    agConsistente();
    expect(agSaldoMedio('efectivo'))->toBe('-1000.00')->and(agGastosContables())->toBe('1000.00');

    agOk(agEditar($g, ['importe' => '2500', 'categoria_id' => $this->otra->id, 'descripcion' => 'Gasto corregido', 'medio' => 'transferencia']));

    $n = agVigente($g);
    expect($g->fresh()->anulado_at)->not->toBeNull()->and($g->fresh()->anulacion_motivo)->toContain("#{$n->id}")
        ->and(Dinero::normalizar($n->getRawOriginal('importe')))->toBe('2500.00')->and($n->categoria_id)->toBe($this->otra->id)->and($n->descripcion)->toBe('Gasto corregido')
        ->and($n->medio)->toBe('transferencia')->and($n->movimiento->tipo)->toBe('gasto');
    // Nada se borra ni se edita: la salida original sigue, con su reversión, y hay otra salida nueva.
    expect(Gasto::count())->toBe(2)->and(CajaMovimiento::count())->toBe(3)
        ->and(CajaMovimiento::where('tipo', 'reversion')->where('revierte_id', $g->caja_movimiento_id)->exists())->toBeTrue()
        ->and(agSaldoMedio('efectivo'))->toBe('0.00')->and(agSaldoMedio('transferencia'))->toBe('-2500.00')
        ->and(agGastosContables())->toBe('2500.00')->and(agGastosContables($this->alquiler))->toBe('0.00')->and(agGastosContables($this->otra))->toBe('2500.00');
    agConsistente();

    // Auditoría: una intervención por dato cambiado, con quién y por qué, y el enlace del original.
    $x = AvatarIntervencion::where('operacion', 'gasto_editar')->get();
    expect($x)->toHaveCount(5)->and($x->pluck('motivo')->unique()->all())->toBe(['Era una carga de prueba'])->and($x->pluck('user_id')->unique()->all())->toBe([$this->admin->id])
        ->and($x->where('modulo_id', $n->id)->firstWhere('campo', 'Importe')->anterior['texto'])->toContain('1.000')
        ->and($x->where('modulo_id', $g->id)->sole()->nuevo['texto'])->toBe("Gasto #{$n->id}");
});

test('corregir exige motivo, algo que cambie, un importe válido y no toca nada si falla', function () {
    $g = agGasto('1000');
    $cajas = CajaMovimiento::count();

    agEditar($g, ['importe' => '2000'], '')->assertSessionHasErrors('motivo');
    agEditar($g)->assertSessionHasErrors('gasto');
    agEditar($g, ['importe' => '0'])->assertSessionHasErrors('importe');
    agEditar($g, ['categoria_id' => 99999])->assertSessionHasErrors('categoria_id');

    expect(CajaMovimiento::count())->toBe($cajas)->and(AvatarIntervencion::count())->toBe(0)->and(Gasto::count())->toBe(1)->and($g->fresh()->anulado_at)->toBeNull();
});

test('corregir solo el comprobante conserva el importe y la caja queda igual de neta', function () {
    $g = agGasto('1000');

    agOk(agEditar($g, ['comprobante_numero' => 'A-0001']));

    expect(agVigente($g)->comprobante_numero)->toBe('A-0001')->and(agSaldoMedio('efectivo'))->toBe('-1000.00')->and(agGastosContables())->toBe('1000.00');
    agConsistente();
});

test('un gasto con desglose impositivo no se corrige ni se recupera, pero sí se anula', function () {
    $g = agGasto('1210');
    Desglose::registrar($g, [['alicuota_id' => Alicuota::create(['nombre' => 'General', 'tasa' => '21'])->id, 'importe' => '1210', 'incluido' => true]], '1210', $this->admin);

    agEditar($g, ['importe' => '2000'])->assertSessionHasErrors('gasto');
    agOk(agComo()->post(route('panel.avatar.gasto.anular', $g), ['motivo' => 'Carga de prueba']));
    agComo()->post(route('panel.avatar.gasto.recuperar', $g), ['motivo' => 'Me equivoqué'])->assertSessionHasErrors('gasto');

    expect($g->fresh()->anulado_at)->not->toBeNull()->and(Gasto::count())->toBe(1)->and(agSaldoMedio('efectivo'))->toBe('0.00');
    agConsistente();
});

test('anular un gasto de prueba devuelve el dinero a la caja y se puede recuperar', function () {
    $g = agGasto('1000');
    $ruta = fn (Gasto $x, string $n) => route("panel.avatar.gasto.{$n}", $x);

    agComo()->post($ruta($g, 'anular'), ['motivo' => ''])->assertSessionHasErrors('motivo');
    agOk(agComo()->post($ruta($g, 'anular'), ['motivo' => 'Carga de prueba']));

    expect($g->fresh()->anulado_at)->not->toBeNull()->and(Gasto::count())->toBe(1)->and(CajaMovimiento::count())->toBe(2)
        ->and(agSaldoMedio('efectivo'))->toBe('0.00')->and(agGastosContables())->toBe('0.00');
    agConsistente();
    // Anulado: no se modifica ni se vuelve a anular.
    agEditar($g, ['importe' => '5'])->assertSessionHasErrors('gasto');
    agComo()->post($ruta($g, 'anular'), ['motivo' => 'Otra vez más'])->assertSessionHasErrors('motivo');

    agComo()->post($ruta($g, 'recuperar'), ['motivo' => ''])->assertSessionHasErrors('motivo');
    agOk(agComo()->post($ruta($g, 'recuperar'), ['motivo' => 'Era un gasto real']));

    $n = agVigente($g);
    expect($n->anulado_at)->toBeNull()->and(Dinero::normalizar($n->getRawOriginal('importe')))->toBe('1000.00')->and($n->descripcion)->toBe('Gasto de prueba')
        ->and($g->fresh()->anulado_at)->not->toBeNull()->and(Gasto::count())->toBe(2)->and(CajaMovimiento::count())->toBe(3)
        ->and(agSaldoMedio('efectivo'))->toBe('-1000.00')->and(agGastosContables())->toBe('1000.00');
    agConsistente();
    // El original ya fue recuperado: no se recupera dos veces. El nuevo es un gasto como cualquiera.
    agComo()->post($ruta($g, 'recuperar'), ['motivo' => 'Otra vez más'])->assertSessionHasErrors('gasto');
    agComo()->post($ruta($n, 'recuperar'), ['motivo' => 'Otra vez más'])->assertSessionHasErrors('gasto');
    agOk(agEditar($n, ['importe' => '1500']));
    agOk(agComo()->post($ruta(agVigente($n), 'anular'), ['motivo' => 'Ahora sí, prueba']));
    expect(agSaldoMedio('efectivo'))->toBe('0.00')->and(agGastosContables())->toBe('0.00');
    agConsistente();
});

test('un gasto corregido no se recupera: el vigente es el que lo reemplaza', function () {
    $g = agGasto('1000');
    agOk(agEditar($g, ['importe' => '1200']));

    agComo()->post(route('panel.avatar.gasto.recuperar', $g), ['motivo' => 'Quiero el original'])->assertSessionHasErrors('gasto');

    expect(agSaldoMedio('efectivo'))->toBe('-1200.00')->and(Gasto::whereNull('anulado_at')->count())->toBe(1);
});

test('el historial del gasto reúne cada intervención con su motivo, también las de los gastos que lo originaron', function () {
    $g = agGasto('1000');
    agOk(agEditar($g, ['importe' => '1200'], 'Importe mal tipeado'));
    $n = agVigente($g);
    agOk(agComo()->post(route('panel.avatar.gasto.anular', $n), ['motivo' => 'Era de prueba']));
    agOk(agComo()->post(route('panel.avatar.gasto.recuperar', $n), ['motivo' => 'Me equivoqué']));
    $ultimo = agVigente($n);

    $h = agComo()->getJson(route('panel.avatar.gasto.historial', $ultimo))->assertOk()->json('historial');

    expect(array_count_values(array_column($h, 'operacion')))->toBe(['Recuperación de gasto' => 2, 'Anulación de gasto' => 1, 'Modificación de gasto' => 2])
        ->and($h[0]['motivo'])->toBe('Me equivoqué')->and(array_column($h, 'campo'))->toContain('Importe')
        ->and(AvatarIntervencion::where('modulo', 'gasto')->count())->toBe(5);
    // También figuran en el historial general del MODO AVATAR.
    agComo()->get(route('panel.avatar.index'))->assertOk();
});

test('solo el Programador con el modo encendido puede intervenir un gasto', function () {
    $g = agGasto('1000');
    $rutas = fn () => [
        ['put', route('panel.avatar.gasto.editar', $g), ['motivo' => 'x', 'categoria_id' => $g->categoria_id, 'descripcion' => 'Otro', 'importe' => '5', 'medio' => 'efectivo']],
        ['post', route('panel.avatar.gasto.anular', $g), ['motivo' => 'Prueba']],
        ['post', route('panel.avatar.gasto.recuperar', $g), ['motivo' => 'Prueba']],
        ['get', route('panel.avatar.gasto.historial', $g), []],
    ];
    foreach (['socio', 'vendedor', 'tecnico', 'asistente'] as $rol) {
        $u = e17Usuario($rol);
        agEncender($u);
        foreach ($rutas() as [$m, $url, $d]) {
            agComo($u)->{$m}($url, $d)->assertForbidden();
        }
    }
    // El Programador con el modo apagado tampoco.
    agEncender($this->admin, false);
    foreach ($rutas() as [$m, $url, $d]) {
        agComo()->{$m}($url, $d)->assertForbidden();
    }
    $g->refresh();
    expect($g->anulado_at)->toBeNull()->and(Dinero::normalizar($g->getRawOriginal('importe')))->toBe('1000.00')->and(CajaMovimiento::count())->toBe(1)->and(AvatarIntervencion::count())->toBe(0);
});
