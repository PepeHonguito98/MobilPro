<?php

/**
 * Etapa 16B — Parte B: numeración comercial definitiva, sin año.
 *
 * Órdenes OR-F-000001 (minorista) y OR-M-000001 (mayorista) con contadores separados y la
 * categoría guardada en la orden; ventas VT-000001; contadores propios en la base demo;
 * renumeración histórica (opción A) con el número anterior guardado y buscable.
 */

use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\OrdenReserva;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Numeracion\RenumeracionHistorica;
use App\Support\Numerador;
use App\Support\Ordenes\RegistroOrden;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->minorista = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez', 'categoria' => 'minorista']);
    $this->mayorista = Cliente::create(['nombre' => 'Taller', 'apellido' => 'Norte', 'categoria' => 'mayorista']);
    $marca = Marca::obtenerOCrear('Samsung');
    $this->dispositivo = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A13', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy A13')]);
});

/**
 * Correcciones funcionales: la categoría de la orden es la de la ficha del cliente. Para
 * probar las series, la ficha queda con la categoría pedida (como si se hubiera elegido al
 * dar de alta al cliente) y la orden manda la misma.
 */
function e16nDatos(Cliente $cliente, string $categoria, array $cambios = []): array
{
    if (in_array($categoria, ['minorista', 'mayorista'], true) && $cliente->fresh()->categoria !== $categoria) {
        $cliente->forceFill(['categoria' => $categoria])->save();
    }

    return e17Recepcion(array_merge([
        'cliente_id' => $cliente->id,
        'categoria_cliente' => $categoria,
        'dispositivo_id' => test()->dispositivo->id,
        'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no',
        'desbloqueo' => 'no_informado',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
        'falla_declarada' => 'No carga',
    ], $cambios));
}

function e16nOrden(Cliente $cliente, string $categoria, array $cambios = []): OrdenReparacion
{
    test()->actingAs(test()->user)->post(route('panel.ordenes.store'), e16nDatos($cliente, $categoria, $cambios))->assertSessionHasNoErrors();

    return OrdenReparacion::latest('id')->firstOrFail();
}

function e16nContador(string $serie): ?int
{
    $v = DB::table('numeradores')->where('clave', $serie)->value('ultimo');

    return $v === null ? null : (int) $v;
}

/** Orden "vieja" (como las de antes de 16B): número con año y sin categoría guardada. */
function e16nOrdenVieja(Cliente $cliente, string $numero): OrdenReparacion
{
    $o = e16nOrden($cliente, 'minorista');
    DB::table('ordenes_reparacion')->where('id', $o->id)->update(['numero' => $numero, 'categoria_cliente' => null, 'numero_anterior' => null]);
    // Antes de 16B no existían los contadores OR-F / OR-M.
    DB::table('numeradores')->whereIn('clave', [Numerador::ORDEN_MINORISTA, Numerador::ORDEN_MAYORISTA])->delete();

    return $o->fresh();
}

// ------------------------------------------------------------------ Órdenes

test('minoristas y mayoristas tienen series OR-F y OR-M con contadores independientes y la categoría queda en la orden', function () {
    $secuencia = [];
    foreach ([[$this->minorista, 'minorista'], [$this->minorista, 'minorista'], [$this->mayorista, 'mayorista'], [$this->minorista, 'minorista'], [$this->mayorista, 'mayorista']] as [$c, $cat]) {
        $o = e16nOrden($c, $cat);
        $secuencia[] = [$o->numero, $o->categoria_cliente];
    }
    expect($secuencia)->toBe([
        ['OR-F-000001', 'minorista'], ['OR-F-000002', 'minorista'], ['OR-M-000001', 'mayorista'],
        ['OR-F-000003', 'minorista'], ['OR-M-000002', 'mayorista'],
    ])->and(e16nContador('OR-F'))->toBe(3)->and(e16nContador('OR-M'))->toBe(2)
        // Sin año en el número ni en el contador.
        ->and(DB::table('numeradores')->pluck('clave')->all())->each->not->toContain((string) now()->year);
});

test('la serie sale de la clasificación de la ficha del cliente y la orden no la puede cambiar', function () {
    // Correcciones funcionales (reemplaza la regla de 16B «la categoría se elige en la orden»).
    $base = e16nDatos($this->mayorista, 'mayorista');
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), ['categoria_cliente' => 'minorista'] + $base)
        ->assertSessionHasErrors(['categoria_cliente' => RegistroOrden::categoriaDistinta('mayorista')]);
    expect(OrdenReparacion::count())->toBe(0);

    // Sin categoría en el envío, se aplica la de la ficha automáticamente.
    $sin = $base;
    unset($sin['categoria_cliente']);
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), $sin)->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), array_diff_key(e16nDatos($this->minorista, 'minorista'), ['categoria_cliente' => 1]))->assertSessionHasNoErrors();
    expect(OrdenReparacion::orderBy('id')->pluck('numero')->all())->toBe(['OR-M-000001', 'OR-F-000001'])
        ->and(OrdenReparacion::orderBy('id')->pluck('categoria_cliente')->all())->toBe(['mayorista', 'minorista']);

    // Aunque se llame directo al servicio, una categoría distinta de la ficha se rechaza.
    expect(fn () => RegistroOrden::crear(['categoria_cliente' => 'minorista'] + $base, $this->user))->toThrow(ValidationException::class);
});

test('cambiar la categoría del cliente no cambia número ni categoría de sus órdenes anteriores', function () {
    $vieja = e16nOrden($this->minorista, 'minorista');
    $this->actingAs($this->user)->patch(route('panel.clientes.categoria', $this->minorista), ['categoria' => 'mayorista'])->assertSessionHasNoErrors();

    expect($vieja->fresh()->numero)->toBe('OR-F-000001')->and($vieja->fresh()->categoria_cliente)->toBe('minorista');
    // La próxima orden usa lo que se elija en ella.
    $nueva = e16nOrden($this->minorista->fresh(), 'mayorista');
    expect($nueva->numero)->toBe('OR-M-000001')->and($nueva->categoria_cliente)->toBe('mayorista')
        ->and($vieja->fresh()->numero)->toBe('OR-F-000001');

    $this->actingAs($this->user)->get(route('panel.ordenes.show', $vieja))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.numero', 'OR-F-000001')->where('orden.categoria', 'Minorista'));
    $this->actingAs($this->user)->get(route('panel.ordenes.comprobante', [$vieja, 'recepcion']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.numero', 'OR-F-000001'));
});

test('el formulario de alta toma la clasificación de la ficha del cliente y no la deja editar', function () {
    // Correcciones funcionales: se muestra la de la ficha (solo lectura) y sin cliente no hay categoría.
    $tsx = file_get_contents(resource_path('js/pages/Ordenes/Create.tsx'));
    expect($tsx)->toContain("categoria_cliente: (inicial.cliente?.categoria ?? '') as '' | 'minorista' | 'mayorista'")
        ->toContain('categoria_cliente: c?.categoria ?? \'\'')
        ->toContain('data-campo="categoria_cliente"')
        ->not->toContain("setData('categoria_cliente'");
    // La pantalla de alta no envía ninguna categoría para la orden.
    $this->actingAs($this->user)->get(route('panel.ordenes.create'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->missing('categoria_cliente'));
});

test('una categoría inválida no crea la orden ni consume la serie', function () {
    // Correcciones funcionales: sin categoría se usa la de la ficha (ver arriba); un valor
    // inválido o distinto de la ficha se rechaza sin reservar ni consumir números.
    foreach (['otra', 'F', 'MAYORISTA', 'minorista'] as $valor) {
        $datos = ['categoria_cliente' => $valor] + e16nDatos($this->mayorista, 'mayorista');
        $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), $datos)
            ->assertUnprocessable()->assertJsonValidationErrors('categoria_cliente');
        $this->actingAs($this->user)->post(route('panel.ordenes.store'), $datos)->assertSessionHasErrors('categoria_cliente');
    }

    expect(OrdenReparacion::count())->toBe(0)->and(OrdenReserva::count())->toBe(0)
        ->and(DB::table('numeradores')->count())->toBe(0);
});

test('la vista previa reserva en la serie elegida, cancelarla no consume el número y otra categoría no lo puede usar', function () {
    $r = $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e16nDatos($this->mayorista, 'mayorista'))->assertOk()->json();
    expect($r['numero'])->toBe('OR-M-000001');

    // Cancelar libera el número: la próxima vista previa lo vuelve a ofrecer (no se pierde).
    $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa.liberar'), ['token' => $r['token']])->assertOk();
    $r2 = $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e16nDatos($this->mayorista, 'mayorista'))->json();
    expect($r2['numero'])->toBe('OR-M-000001')->and(e16nContador('OR-M'))->toBe(1);

    // Si la ficha del cliente pasa a minorista antes de confirmar, esa reserva OR-M no sirve.
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), e16nDatos($this->mayorista, 'minorista', ['reserva_token' => $r2['token']]))
        ->assertSessionHasErrors('reserva_token');
    expect(OrdenReparacion::count())->toBe(0);

    // Con una vista previa nueva sale en OR-F.
    $r3 = $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e16nDatos($this->mayorista, 'minorista'))->json();
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), e16nDatos($this->mayorista, 'minorista', ['reserva_token' => $r3['token']]))->assertSessionHasNoErrors();
    expect(OrdenReparacion::sole()->numero)->toBe('OR-F-000001');
});

test('muchas reservas y altas intercaladas de distintos usuarios nunca repiten un número', function () {
    $usuarios = User::factory()->count(4)->create();
    $numeros = [];
    foreach (range(1, 6) as $vuelta) {
        foreach ($usuarios as $i => $u) {
            [$cliente, $cat] = $i % 2 === 0 ? [$this->minorista, 'minorista'] : [$this->mayorista, 'mayorista'];
            $r = $this->actingAs($u)->postJson(route('panel.ordenes.vista-previa'), e16nDatos($cliente, $cat))->json();
            if ($vuelta % 3 === 0) {
                $this->actingAs($u)->postJson(route('panel.ordenes.vista-previa.liberar'), ['token' => $r['token']]);
            } else {
                $this->actingAs($u)->post(route('panel.ordenes.store'), e16nDatos($cliente, $cat, ['reserva_token' => $r['token']]))->assertSessionHasNoErrors();
            }
        }
    }
    $numeros = OrdenReparacion::pluck('numero');
    expect($numeros)->toHaveCount(16)->and($numeros->unique())->toHaveCount(16)
        ->and($numeros->filter(fn ($n) => str_starts_with($n, 'OR-F-'))->sort()->values()->all())->toBe(array_map(fn ($n) => sprintf('OR-F-%06d', $n), range(1, 8)))
        ->and($numeros->filter(fn ($n) => str_starts_with($n, 'OR-M-'))->sort()->values()->all())->toBe(array_map(fn ($n) => sprintf('OR-M-%06d', $n), range(1, 8)));
});

test('los números son únicos en la base y el contador nunca vuelve a uno ya asignado', function () {
    $a = e16nOrden($this->minorista, 'minorista');
    // El índice único rechaza un duplicado aunque alguien lo intente fuera del numerador.
    expect(fn () => DB::table('ordenes_reparacion')->where('id', '!=', $a->id)->insert(
        DB::table('ordenes_reparacion')->where('id', $a->id)->get()->map(fn ($f) => collect((array) $f)->except('id')->all())->first()
    ))->toThrow(QueryException::class);

    // Aunque la fila del contador se pierda, la serie sigue desde el mayor número usado.
    e16nOrden($this->minorista, 'minorista');
    DB::table('numeradores')->where('clave', 'OR-F')->delete();
    expect(e16nOrden($this->minorista, 'minorista')->numero)->toBe('OR-F-000003');

    // Una serie desconocida se rechaza (OC está reservada y no se usa).
    expect(fn () => Numerador::siguiente(Numerador::COMPRA))->toThrow(InvalidArgumentException::class);
});

// ------------------------------------------------------------------ Ventas

test('las ventas usan VT-000001 correlativo e independiente de las órdenes', function () {
    e16nOrden($this->minorista, 'minorista');
    e16nOrden($this->mayorista, 'mayorista');
    expect(Numerador::siguiente(Numerador::VENTA))->toBe('VT-000001')
        ->and(Numerador::siguiente(Numerador::VENTA))->toBe('VT-000002')
        ->and(e16nOrden($this->minorista, 'minorista')->numero)->toBe('OR-F-000002')
        ->and(Numerador::siguiente(Numerador::VENTA))->toBe('VT-000003');
});

// ------------------------------------------------------------------ Históricos y búsqueda

test('la renumeración histórica no deduce categorías, usa las confirmadas, guarda el número anterior y es repetible', function () {
    $f = e16nOrdenVieja($this->minorista, 'OR-2026-000001');
    $m = e16nOrdenVieja($this->mayorista, 'OR-2026-000002');
    // Cliente modificado después de su alta: queda informado en los indicios.
    $dudoso = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Paz', 'categoria' => 'minorista']);
    $d = e16nOrdenVieja($dudoso, 'OR-2026-000003');
    DB::table('clientes')->where('id', $dudoso->id)->update(['updated_at' => now()->addMinute()]);
    // Textos históricos y relaciones que no se tocan.
    CuentaCorriente::registrar($this->minorista, ['tipo' => 'cargo', 'importe' => '1000.00', 'concepto' => 'Reparación OR-2026-000001'], $this->user, $f);
    $venta = Venta::forceCreate(['numero' => 'V-2026-000001', 'fecha' => now(), 'user_id' => $this->user->id, 'subtotal' => 0, 'descuento' => 0, 'total' => 0, 'estado' => 'pagada']);
    $antes = DB::table('ordenes_reparacion')->orderBy('id')->get(['id', 'cliente_id', 'estado', 'fecha_ingreso', 'created_at', 'falla_declarada'])->toArray();

    // Sin clasificación confirmada no se renumera ninguna orden (las ventas sí: no dependen de la categoría).
    $sola = RenumeracionHistorica::planificar(DB::connection());
    expect($sola['ordenes'])->toBe([])->and(collect($sola['pendientes'])->pluck('id')->all())->toBe([$f->id, $m->id, $d->id])
        ->and($sola['pendientes'][0]['indicios'])->toContain('categoría actual: minorista')->toContain('sin modificaciones desde su alta')
        ->and($sola['pendientes'][2]['indicios'])->toContain('modificado después de su alta');

    $r = RenumeracionHistorica::aplicar(DB::connection(), [$f->id => 'minorista', $m->id => 'mayorista']);

    expect(collect($r['ordenes'])->map(fn ($o) => [$o['anterior'], $o['nuevo'], $o['categoria']])->all())->toBe([
        ['OR-2026-000001', 'OR-F-000001', 'minorista'], ['OR-2026-000002', 'OR-M-000001', 'mayorista'],
    ])->and($r['pendientes'])->toHaveCount(1)->and($r['pendientes'][0]['id'])->toBe($d->id)
        ->and($d->fresh()->numero)->toBe('OR-2026-000003')->and($d->fresh()->categoria_cliente)->toBeNull()
        ->and($f->fresh()->numero_anterior)->toBe('OR-2026-000001')
        ->and($venta->fresh()->numero)->toBe('VT-000001')->and($venta->fresh()->numero_anterior)->toBe('V-2026-000001')
        // Nada más cambió: relaciones, estados, fechas y textos históricos.
        ->and(DB::table('ordenes_reparacion')->orderBy('id')->get(['id', 'cliente_id', 'estado', 'fecha_ingreso', 'created_at', 'falla_declarada'])->toArray())->toEqual($antes)
        ->and(ClienteMovimiento::sole()->concepto)->toBe('Reparación OR-2026-000001')
        ->and(ClienteMovimiento::sole()->origen_id)->toBe($f->id);

    // Repetirla no cambia nada.
    $segunda = RenumeracionHistorica::aplicar(DB::connection());
    expect($segunda['ordenes'])->toBe([])->and($segunda['ventas'])->toBe([])->and($segunda['pendientes'])->toHaveCount(1)
        ->and($f->fresh()->numero)->toBe('OR-F-000001');

    // Una persona clasifica la pendiente desde la consola y recién ahí se renumera.
    $this->artisan('ordenes:numeracion', ['--database' => DB::getDefaultConnection()])->assertSuccessful();
    expect($d->fresh()->numero)->toBe('OR-2026-000003'); // sin --aplicar no escribe
    // Una orden que no está pendiente no se puede reclasificar.
    $this->artisan('ordenes:numeracion', ['--database' => DB::getDefaultConnection(), '--clasificar' => ["{$f->id}:mayorista"], '--aplicar' => true])->assertFailed();
    $this->artisan('ordenes:numeracion', ['--database' => DB::getDefaultConnection(), '--clasificar' => ["{$d->id}:mayorista"], '--aplicar' => true])->assertSuccessful();
    expect($d->fresh()->numero)->toBe('OR-M-000002')->and($d->fresh()->categoria_cliente)->toBe('mayorista')
        ->and($d->fresh()->numero_anterior)->toBe('OR-2026-000003');

    // Las nuevas siguen la serie sin repetir.
    expect(e16nOrden($this->minorista, 'minorista')->numero)->toBe('OR-F-000002');
});

test('la búsqueda encuentra la orden por el número nuevo, el anterior o solo los dígitos', function () {
    $o = e16nOrdenVieja($this->mayorista, 'OR-2026-000001');
    RenumeracionHistorica::aplicar(DB::connection(), [$o->id => 'mayorista']);
    e16nOrden($this->minorista, 'minorista'); // OR-F-000001, para que la búsqueda tenga que distinguir

    foreach (['OR-M-000001', 'or-m-000001', 'OR-2026-000001'] as $texto) {
        $this->actingAs($this->user)->get(route('panel.ordenes.index', ['buscar' => $texto, 'vista' => 'todas']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1)->where('ordenes.data.0.id', $o->id)
                ->where('ordenes.data.0.numero', 'OR-M-000001')->where('ordenes.data.0.numero_anterior', 'OR-2026-000001'));
    }
    // Solo dígitos: encuentra ese número en las dos series (como antes con el año).
    $this->actingAs($this->user)->get(route('panel.ordenes.index', ['buscar' => '1', 'vista' => 'todas']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 2));
    // Los comprobantes muestran el número nuevo.
    $this->actingAs($this->user)->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.numero', 'OR-M-000001'));
});

test('las ventas se buscan por el número nuevo y por el anterior', function () {
    $v = Venta::forceCreate(['numero' => 'V-2026-000001', 'fecha' => now(), 'user_id' => $this->user->id, 'subtotal' => 0, 'descuento' => 0, 'total' => 0, 'estado' => 'pagada']);
    RenumeracionHistorica::aplicar(DB::connection());
    foreach (['VT-000001', 'V-2026-000001'] as $texto) {
        $this->actingAs($this->user)->get(route('panel.ventas.index', ['buscar' => $texto]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('ventas.data', 1)->where('ventas.data.0.id', $v->id)->where('ventas.data.0.numero', 'VT-000001'));
    }
});

// ------------------------------------------------------------------ Bases y migraciones

test('la base demo usa los mismos formatos con contadores propios, sin tocar los de la real', function () {
    PreparadorDemo::preparar();
    e16nOrden($this->minorista, 'minorista');
    e16nOrden($this->minorista, 'minorista');

    $demo = ModoDemo::usar(function () {
        $cliente = Cliente::create(['nombre' => 'Demo', 'apellido' => 'Cliente', 'categoria' => 'minorista']);
        $this->actingAs($this->user)->post(route('panel.ordenes.store'), e16nDatos($cliente, 'minorista'))->assertSessionHasNoErrors();

        return [OrdenReparacion::latest('id')->value('numero'), Numerador::siguiente(Numerador::VENTA), e16nContador('OR-F')];
    });

    expect($demo)->toBe(['OR-F-000001', 'VT-000001', 1])
        ->and(e16nContador('OR-F'))->toBe(2)->and(e16nContador('VT'))->toBeNull()
        ->and(OrdenReparacion::pluck('numero')->all())->toBe(['OR-F-000001', 'OR-F-000002']);
});

test('las órdenes demo históricas conservan su número, se encuentran por él y las nuevas usan OR-F / OR-M', function () {
    PreparadorDemo::preparar();
    e16nOrden($this->minorista, 'minorista'); // la real ya tiene OR-F-000001

    $r = ModoDemo::usar(function () {
        $cliente = Cliente::create(['nombre' => 'Demo', 'apellido' => 'Histórico', 'categoria' => 'mayorista']);
        // Como las 96 de la base demo: OR-DEMO-2026-…, sin tipo de cliente registrado.
        $viejas = collect(range(1, 3))->map(fn ($n) => e16nOrdenVieja($cliente, sprintf('OR-DEMO-2026-%06d', $n)));
        DB::table('numeradores')->insert(['clave' => 'OR-DEMO-2026', 'ultimo' => 3, 'created_at' => now(), 'updated_at' => now()]);

        // Ni la renumeración ni el comando sin clasificar las tocan.
        RenumeracionHistorica::aplicar(DB::connection());
        $this->artisan('ordenes:numeracion', ['--database' => DB::getDefaultConnection()])->assertSuccessful();
        $numeros = OrdenReparacion::orderBy('id')->get(['numero', 'numero_anterior', 'categoria_cliente'])->map->only(['numero', 'numero_anterior', 'categoria_cliente'])->all();

        // La búsqueda las encuentra por su número original, sin confundirlas con las nuevas.
        $busquedas = [];
        foreach (['OR-DEMO-2026-000002', 'or-demo-2026-000002'] as $texto) {
            $this->actingAs($this->user)->get(route('panel.ordenes.index', ['buscar' => $texto, 'vista' => 'todas']))->assertOk()
                ->assertInertia(function (Assert $p) use ($viejas, &$busquedas) {
                    $p->has('ordenes.data', 1)->where('ordenes.data.0.id', $viejas[1]->id)
                        ->where('ordenes.data.0.numero', 'OR-DEMO-2026-000002')->where('ordenes.data.0.categoria', null);
                    $busquedas[] = true;
                });
        }
        $this->actingAs($this->user)->get(route('panel.ordenes.show', $viejas[0]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('orden.numero', 'OR-DEMO-2026-000001')->where('orden.categoria', null)->where('orden.numero_anterior', null));
        $this->actingAs($this->user)->get(route('panel.ordenes.comprobante', [$viejas[0], 'recepcion']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('orden.numero', 'OR-DEMO-2026-000001'));

        // Las nuevas de la demo: formatos nuevos y contadores propios.
        $f = e16nOrden($cliente, 'minorista');
        $m = e16nOrden($cliente, 'mayorista');
        $this->actingAs($this->user)->get(route('panel.ordenes.index', ['buscar' => 'OR-F-000001', 'vista' => 'todas']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1)->where('ordenes.data.0.id', $f->id));

        return [$numeros, count($busquedas), $f->numero, $m->numero, e16nContador('OR-F'), e16nContador('OR-M'), e16nContador('OR-DEMO-2026'),
            OrdenReparacion::where('numero', 'like', 'OR-DEMO-2026-%')->count()];
    });

    expect($r[0])->toBe([
        ['numero' => 'OR-DEMO-2026-000001', 'numero_anterior' => null, 'categoria_cliente' => null],
        ['numero' => 'OR-DEMO-2026-000002', 'numero_anterior' => null, 'categoria_cliente' => null],
        ['numero' => 'OR-DEMO-2026-000003', 'numero_anterior' => null, 'categoria_cliente' => null],
    ])->and(array_slice($r, 1))->toBe([2, 'OR-F-000001', 'OR-M-000001', 1, 1, 3, 3])
        // La real no se enteró: su contador sigue en 1 y no hay órdenes DEMO.
        ->and(e16nContador('OR-F'))->toBe(1)->and(e16nContador('OR-M'))->toBeNull()
        ->and(OrdenReparacion::pluck('numero')->all())->toBe(['OR-F-000001']);
});

test('la migración funciona en una base nueva y sobre una base existente, y se puede repetir', function () {
    $migracion = require database_path('migrations/2026_12_07_100000_etapa16b_numeracion.php');
    // Base nueva: RefreshDatabase ya la corrió; las columnas existen y no hay nada que renumerar.
    expect(Schema::hasColumns('ordenes_reparacion', ['categoria_cliente', 'numero_anterior']))->toBeTrue()
        ->and(Schema::hasColumn('ventas', 'numero_anterior'))->toBeTrue();

    // Base existente: se vuelve al estado anterior, aparecen órdenes viejas y se migra.
    $a = e16nOrdenVieja($this->minorista, 'OR-2026-000001');
    $b = e16nOrdenVieja($this->mayorista, 'OR-2026-000002');
    DB::table('numeradores')->insert(['clave' => 'OR-2026', 'ultimo' => 2, 'created_at' => now(), 'updated_at' => now()]);
    $migracion->down();
    expect(Schema::hasColumn('ordenes_reparacion', 'numero_anterior'))->toBeFalse()
        ->and(DB::table('ordenes_reparacion')->orderBy('id')->pluck('numero')->all())->toBe(['OR-2026-000001', 'OR-2026-000002']);

    // La migración agrega las columnas pero no deduce categorías: las órdenes viejas quedan pendientes.
    $migracion->up();
    expect(DB::table('ordenes_reparacion')->orderBy('id')->pluck('numero')->all())->toBe(['OR-2026-000001', 'OR-2026-000002']);
    $this->artisan('ordenes:numeracion', ['--database' => DB::getDefaultConnection(), '--clasificar' => ["{$a->id}:minorista", "{$b->id}:mayorista"], '--aplicar' => true])->assertSuccessful();
    expect(DB::table('ordenes_reparacion')->orderBy('id')->get(['numero', 'numero_anterior', 'categoria_cliente'])->map(fn ($o) => (array) $o)->all())->toBe([
        ['numero' => 'OR-F-000001', 'numero_anterior' => 'OR-2026-000001', 'categoria_cliente' => 'minorista'],
        ['numero' => 'OR-M-000001', 'numero_anterior' => 'OR-2026-000002', 'categoria_cliente' => 'mayorista'],
    ])->and(DB::table('numeradores')->where('clave', 'OR-2026')->value('ultimo'))->toBe(2); // el viejo no se borra

    // Repetirla no cambia nada.
    $migracion->up();
    expect(DB::table('ordenes_reparacion')->orderBy('id')->pluck('numero')->all())->toBe(['OR-F-000001', 'OR-M-000001']);
});
