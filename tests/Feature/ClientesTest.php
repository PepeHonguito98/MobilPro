<?php

/**
 * Etapa 11 — Clientes, contactos, datos fiscales y cuenta corriente.
 */

use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function clienteDePrueba(string $nombre = 'Ana', string $apellido = 'García'): Cliente
{
    return Cliente::create(['nombre' => $nombre, 'apellido' => $apellido]);
}

/** Registra un movimiento por HTTP, como la ficha. */
function movimiento($test, Cliente $cliente, string $tipo, string $importe, array $extra = [])
{
    return $test->actingAs($test->user)->post(route('panel.clientes.movimientos.store', $cliente), $extra + [
        'tipo' => $tipo,
        'importe' => $importe,
        'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
        'concepto' => "Prueba {$tipo}",
        // Etapa 17A: pagos y devoluciones mueven dinero y llevan medio (en los demás se ignora).
        'medio' => 'efectivo',
    ]);
}

function cuentaDe(Cliente $cliente): array
{
    return CuentaCorriente::resumenDe($cliente);
}

// --- Clientes ---------------------------------------------------------------------------

test('crea un cliente solo con nombre y apellido (sin DNI ni datos fiscales)', function () {
    $this->actingAs($this->user)->post(route('panel.clientes.store'), ['nombre' => '  Juan ', 'apellido' => 'Pérez', 'categoria' => 'minorista']) // correcciones funcionales: clasificación obligatoria
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $cliente = Cliente::sole();
    expect($cliente->nombre)->toBe('Juan')
        ->and($cliente->apellido)->toBe('Pérez')
        ->and($cliente->datosFiscales)->toBeNull()
        ->and($cliente->contactos)->toHaveCount(0);
});

test('nombre y apellido son obligatorios; la fecha de nacimiento no puede ser futura', function () {
    $this->actingAs($this->user)->post(route('panel.clientes.store'), ['nombre' => '', 'apellido' => ''])
        ->assertSessionHasErrors(['nombre', 'apellido']);
    $this->actingAs($this->user)->post(route('panel.clientes.store'), ['nombre' => 'A', 'apellido' => 'B', 'fecha_nacimiento' => now()->addYear()->format('Y-m-d')])
        ->assertSessionHasErrors('fecha_nacimiento');
    expect(Cliente::count())->toBe(0);
});

test('edita los datos personales del cliente', function () {
    $cliente = clienteDePrueba();
    $this->actingAs($this->user)->put(route('panel.clientes.update', $cliente), [
        'nombre' => 'Ana María', 'apellido' => 'García', 'fecha_nacimiento' => '1990-05-20', 'observaciones' => 'Prefiere WhatsApp',
    ])->assertSessionHasNoErrors()->assertRedirect(route('panel.clientes.show', $cliente));

    $cliente->refresh();
    expect($cliente->nombre)->toBe('Ana María')
        ->and($cliente->fecha_nacimiento->format('Y-m-d'))->toBe('1990-05-20')
        ->and($cliente->observaciones)->toBe('Prefiere WhatsApp');
});

test('la ficha y el listado exigen sesión iniciada', function () {
    $cliente = clienteDePrueba();
    $this->get(route('panel.clientes.index'))->assertRedirect(route('login'));
    $this->get(route('panel.clientes.show', $cliente))->assertRedirect(route('login'));
    movimiento($this, $cliente, 'credito', '100'); // con sesión: funciona
    auth()->logout();
    $this->post(route('panel.clientes.movimientos.store', $cliente), ['tipo' => 'credito', 'importe' => '100'])->assertRedirect(route('login'));
    expect(ClienteMovimiento::count())->toBe(1);
});

// --- Contactos --------------------------------------------------------------------------

test('guarda varios contactos en el alta con un solo principal', function () {
    $this->actingAs($this->user)->post(route('panel.clientes.store'), [
        'nombre' => 'Lucía', 'apellido' => 'Sosa', 'categoria' => 'minorista',
        'contactos' => [
            ['tipo' => 'telefono', 'valor' => '0351 422-1234', 'etiqueta' => 'Trabajo'],
            ['tipo' => 'whatsapp', 'valor' => '+54 9 351 555-1234', 'etiqueta' => 'Personal', 'principal' => true],
            ['tipo' => 'email', 'valor' => 'lucia@example.com'],
            ['tipo' => 'instagram', 'valor' => '@lucia.sosa', 'principal' => true], // segundo "principal": se ignora
        ],
    ])->assertSessionHasNoErrors();

    $contactos = Cliente::sole()->contactos;
    expect($contactos)->toHaveCount(4)
        ->and($contactos->where('principal', true)->pluck('valor')->all())->toBe(['+54 9 351 555-1234'])
        ->and($contactos->firstWhere('tipo', 'telefono')->valor)->toBe('0351 422-1234'); // tal como se cargó
});

test('sin contacto marcado, el primero queda como principal', function () {
    $this->actingAs($this->user)->post(route('panel.clientes.store'), [
        'nombre' => 'Lucía', 'apellido' => 'Sosa', 'categoria' => 'minorista',
        'contactos' => [['tipo' => 'telefono', 'valor' => '351 4221234'], ['tipo' => 'email', 'valor' => 'l@example.com']],
    ])->assertSessionHasNoErrors();

    expect(Cliente::sole()->contactoPrincipal->valor)->toBe('351 4221234');
});

test('cambiar el contacto principal desmarca el anterior', function () {
    $cliente = clienteDePrueba();
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'telefono', 'valor' => '351 1111111'])->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'email', 'valor' => 'ana@example.com'])->assertSessionHasNoErrors();
    [$telefono, $email] = ClienteContacto::orderBy('id')->get()->all();
    expect($telefono->principal)->toBeTrue()->and($email->principal)->toBeFalse(); // el primero es el principal

    $this->actingAs($this->user)->patch(route('panel.clientes.contactos.principal', [$cliente, $email]))->assertSessionHasNoErrors();
    expect($telefono->refresh()->principal)->toBeFalse()->and($email->refresh()->principal)->toBeTrue();

    // Uno nuevo marcado como principal también reemplaza al anterior.
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'whatsapp', 'valor' => '+5493511234567', 'principal' => true]);
    expect(ClienteContacto::where('principal', true)->pluck('valor')->all())->toBe(['+5493511234567']);
});

test('la base no admite dos contactos principales para el mismo cliente', function () {
    $cliente = clienteDePrueba();
    ClienteContacto::forceCreate(['cliente_id' => $cliente->id, 'tipo' => 'telefono', 'valor' => '111111', 'principal' => true]);

    expect(fn () => ClienteContacto::forceCreate(['cliente_id' => $cliente->id, 'tipo' => 'telefono', 'valor' => '222222', 'principal' => true]))
        ->toThrow(QueryException::class);
});

test('edita y elimina contactos; si se elimina el principal, pasa a serlo otro', function () {
    $cliente = clienteDePrueba();
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'telefono', 'valor' => '351 1111111']);
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'email', 'valor' => 'ana@example.com']);
    [$telefono, $email] = ClienteContacto::orderBy('id')->get()->all();

    $this->actingAs($this->user)->put(route('panel.clientes.contactos.update', [$cliente, $email]), ['tipo' => 'email', 'valor' => 'ana.garcia@example.com', 'etiqueta' => 'Personal'])
        ->assertSessionHasNoErrors();
    expect($email->refresh()->valor)->toBe('ana.garcia@example.com')->and($email->etiqueta)->toBe('Personal');

    $this->actingAs($this->user)->delete(route('panel.clientes.contactos.destroy', [$cliente, $telefono]))->assertSessionHasNoErrors();
    expect(ClienteContacto::count())->toBe(1)->and($email->refresh()->principal)->toBeTrue();
});

test('valida el dato según el tipo de contacto', function () {
    $cliente = clienteDePrueba();
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'telefono', 'valor' => 'llamar a la tarde'])->assertSessionHasErrors('valor');
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'email', 'valor' => 'no-es-un-correo'])->assertSessionHasErrors('valor');
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'fax', 'valor' => '123456'])->assertSessionHasErrors('tipo');
    $this->actingAs($this->user)->post(route('panel.clientes.store'), ['nombre' => 'A', 'apellido' => 'B', 'contactos' => [['tipo' => 'whatsapp', 'valor' => 'abc']]])
        ->assertSessionHasErrors('contactos.0.valor');
    expect(ClienteContacto::count())->toBe(0);
});

test('acciones directas: solo se ofrecen con datos suficientes (número normalizado con el país configurado)', function () {
    $acciones = fn (string $tipo, string $valor) => (new ClienteContacto(['tipo' => $tipo, 'valor' => $valor]))->acciones();
    $urls = fn (string $tipo, string $valor) => array_column($acciones($tipo, $valor), 'url', 'tipo');

    // WhatsApp con código de país → wa.me con solo dígitos; también se puede llamar.
    expect($urls('whatsapp', '+54 9 11 2345-6789'))->toBe(['whatsapp' => 'https://wa.me/5491123456789', 'llamar' => 'tel:+5491123456789'])
        ->and($urls('whatsapp', '0054 9 351 555 1234')['whatsapp'])->toBe('https://wa.me/5493515551234');
    // Correcciones funcionales: sin código de país se completa con el país configurado (+54 9).
    $local = new ClienteContacto(['tipo' => 'whatsapp', 'valor' => '11 2345-6789']);
    expect(array_column($local->acciones(), 'url', 'tipo'))->toBe(['whatsapp' => 'https://wa.me/5491123456789', 'llamar' => 'tel:+5491123456789'])
        ->and($local->valor)->toBe('11 2345-6789'); // el número guardado no cambia
    // Incompleto (sin código de área): sin enlace de WhatsApp y con aviso.
    $corto = new ClienteContacto(['tipo' => 'whatsapp', 'valor' => '422-1234']);
    expect(array_column($corto->acciones(), 'tipo'))->not->toContain('whatsapp')->and($corto->aviso())->not->toBeNull();

    // Un teléfono fijo no recibe el 9 de celular ni enlace de WhatsApp; con 15 es celular.
    expect($urls('telefono', '(0351) 422-1234'))->toBe(['llamar' => 'tel:+543514221234'])
        ->and($urls('telefono', '0351 15 422-1234'))->toBe(['llamar' => 'tel:+5493514221234'])
        ->and($urls('email', 'ana@example.com'))->toBe(['email' => 'mailto:ana@example.com'])
        ->and($urls('instagram', '@ana.garcia'))->toBe(['enlace' => 'https://www.instagram.com/ana.garcia/'])
        ->and($urls('facebook', 'https://facebook.com/ana'))->toBe(['enlace' => 'https://facebook.com/ana'])
        ->and($acciones('facebook', 'Ana García'))->toBe([]) // sin enlace: se muestra sin acción
        ->and($acciones('otro', 'javascript:alert(1)'))->toBe([])
        ->and($acciones('otro', 'Local de la esquina'))->toBe([]);
});

// --- Datos fiscales -----------------------------------------------------------------------

test('guarda datos fiscales opcionales y no crea fila si quedan vacíos', function () {
    $this->actingAs($this->user)->post(route('panel.clientes.store'), [
        'nombre' => 'Ana', 'apellido' => 'García', 'categoria' => 'minorista',
        'fiscal' => ['tipo_identificacion' => 'cuit', 'numero_identificacion' => '27-12345678-3', 'razon_social' => 'Ana García', 'condicion_iva' => 'monotributista', 'provincia' => 'Córdoba'],
    ])->assertSessionHasNoErrors();
    $cliente = Cliente::sole();
    expect($cliente->datosFiscales->tipo_identificacion)->toBe('CUIT')
        ->and($cliente->datosFiscales->numero_identificacion)->toBe('27-12345678-3')
        ->and($cliente->datosFiscales->localidad)->toBeNull();

    // Vaciar todos los campos borra la fila (ficha personal sin datos fiscales).
    $this->actingAs($this->user)->put(route('panel.clientes.update', $cliente), [
        'nombre' => 'Ana', 'apellido' => 'García', 'fiscal' => ['tipo_identificacion' => '', 'numero_identificacion' => '  '],
    ])->assertSessionHasNoErrors();
    expect($cliente->refresh()->datosFiscales)->toBeNull();

    // Formato: DNI 7-8 dígitos, CUIT 11; número sin tipo no se acepta.
    $base = ['nombre' => 'B', 'apellido' => 'C'];
    $this->actingAs($this->user)->post(route('panel.clientes.store'), $base + ['fiscal' => ['tipo_identificacion' => 'DNI', 'numero_identificacion' => '12']])->assertSessionHasErrors('fiscal.numero_identificacion');
    $this->actingAs($this->user)->post(route('panel.clientes.store'), $base + ['fiscal' => ['tipo_identificacion' => 'CUIT', 'numero_identificacion' => '20-123-9']])->assertSessionHasErrors('fiscal.numero_identificacion');
    $this->actingAs($this->user)->post(route('panel.clientes.store'), $base + ['fiscal' => ['numero_identificacion' => '30111222']])->assertSessionHasErrors('fiscal.tipo_identificacion');
    $this->actingAs($this->user)->post(route('panel.clientes.store'), $base + ['fiscal' => ['email_facturacion' => 'x']])->assertSessionHasErrors('fiscal.email_facturacion');
    expect(Cliente::count())->toBe(1);
});

// --- Cuenta corriente -----------------------------------------------------------------------

test('un cliente nuevo tiene la cuenta corriente en cero y sin movimientos', function () {
    $cliente = clienteDePrueba();
    expect(cuentaDe($cliente))->toBe(['saldo' => '0.00', 'a_favor' => '0.00', 'deuda' => '0.00', 'estado' => 'sin_movimientos', 'movimientos' => 0]);
});

test('dinero a favor y un cargo: 20.000 a favor menos una reparación de 5.000 deja 15.000 a favor', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'credito', '20000')->assertSessionHasNoErrors();
    expect(cuentaDe($cliente)['a_favor'])->toBe('20000.00');

    movimiento($this, $cliente, 'cargo', '5000', ['concepto' => 'Reparación de pantalla'])->assertSessionHasNoErrors();
    expect(cuentaDe($cliente))->toMatchArray(['saldo' => '15000.00', 'a_favor' => '15000.00', 'deuda' => '0.00', 'estado' => 'a_favor', 'movimientos' => 2]);

    $m = ClienteMovimiento::orderBy('id')->get();
    expect($m[0]->signo)->toBe(1)->and($m[1]->signo)->toBe(-1)
        ->and($m[1]->user_id)->toBe($this->user->id)
        ->and($m[1]->concepto)->toBe('Reparación de pantalla');
});

test('registra una deuda y un pago parcial', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'cargo', '30000')->assertSessionHasNoErrors();
    expect(cuentaDe($cliente))->toMatchArray(['deuda' => '30000.00', 'a_favor' => '0.00', 'estado' => 'deuda']);

    movimiento($this, $cliente, 'pago', '10000')->assertSessionHasNoErrors();
    expect(cuentaDe($cliente))->toMatchArray(['deuda' => '20000.00', 'a_favor' => '0.00', 'estado' => 'deuda']);
});

test('un pago mayor que la deuda deja el excedente a favor', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'cargo', '30000');
    movimiento($this, $cliente, 'pago', '35000')->assertSessionHasNoErrors();
    expect(cuentaDe($cliente))->toMatchArray(['saldo' => '5000.00', 'deuda' => '0.00', 'a_favor' => '5000.00', 'estado' => 'a_favor']);
});

test('los importes son exactos (sin errores de punto flotante) y aceptan coma decimal', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'credito', '0.10');
    movimiento($this, $cliente, 'credito', '0,20');
    movimiento($this, $cliente, 'cargo', '0.30');
    expect(cuentaDe($cliente))->toMatchArray(['saldo' => '0.00', 'estado' => 'al_dia']);
    expect(ClienteMovimiento::orderBy('id')->get()->pluck('importe')->all())->toBe(['0.10', '0.20', '0.30']);
});

test('devoluciones y ajustes quedan como movimientos identificables', function () {
    $cliente = clienteDePrueba();
    Tesoreria::ingreso(['importe' => '4000', 'medio' => 'efectivo', 'concepto' => 'Fondo de caja'], $this->user);
    movimiento($this, $cliente, 'credito', '10000');
    movimiento($this, $cliente, 'devolucion', '4000')->assertSessionHasNoErrors();
    movimiento($this, $cliente, 'ajuste', '500', ['sentido' => 'en_contra', 'observaciones' => 'Diferencia de redondeo acordada'])->assertSessionHasNoErrors();
    movimiento($this, $cliente, 'ajuste', '200', ['sentido' => 'a_favor', 'observaciones' => 'Descuento por demora'])->assertSessionHasNoErrors();

    expect(cuentaDe($cliente)['a_favor'])->toBe('5700.00')
        ->and(ClienteMovimiento::orderBy('id')->pluck('tipo')->all())->toBe(['credito', 'devolucion', 'ajuste', 'ajuste']);
});

test('el historial muestra el saldo resultante y filtra por tipo y período sin alterar el saldo', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'cargo', '30000', ['fecha' => '2026-01-10T10:00']);
    movimiento($this, $cliente, 'pago', '10000', ['fecha' => '2026-02-10T10:00']);
    movimiento($this, $cliente, 'pago', '25000', ['fecha' => '2026-03-10T10:00']);

    $props = fn (array $q = []) => $this->actingAs($this->user)->get(route('panel.clientes.show', [$cliente, ...$q]))->assertOk()->viewData('page')['props'];

    $filas = $props()['movimientos']['data'];
    expect(array_column($filas, 'saldo_resultante'))->toBe(['5000.00', '-20000.00', '-30000.00']) // del más reciente al más antiguo
        ->and($filas[0]['fecha'])->toBe('10/03/2026 10:00')
        ->and($filas[0]['usuario'])->toBe($this->user->name);

    $pagos = $props(['tipo' => 'pago'])['movimientos']['data'];
    expect(array_column($pagos, 'saldo_resultante'))->toBe(['5000.00', '-20000.00']);

    $febrero = $props(['desde' => '2026-02-01', 'hasta' => '2026-02-28'])['movimientos']['data'];
    expect(array_column($febrero, 'importe'))->toBe(['10000.00'])
        ->and($febrero[0]['saldo_resultante'])->toBe('-20000.00');
});

test('registra una reversión que deja constancia del original', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'credito', '20000');
    movimiento($this, $cliente, 'cargo', '8000');
    $cargo = ClienteMovimiento::where('tipo', 'cargo')->sole();

    $this->actingAs($this->user)->post(route('panel.clientes.movimientos.revertir', [$cliente, $cargo]), ['motivo' => 'Se cargó a otro cliente'])
        ->assertSessionHasNoErrors();

    $reversion = ClienteMovimiento::where('tipo', 'reversion')->sole();
    expect($reversion->movimiento_revertido_id)->toBe($cargo->id)
        ->and($reversion->signo)->toBe(1)
        ->and($reversion->importe)->toBe('8000.00')
        ->and($reversion->observaciones)->toBe('Se cargó a otro cliente')
        ->and($cargo->refresh()->importe)->toBe('8000.00') // el original sigue igual
        ->and(cuentaDe($cliente)['a_favor'])->toBe('20000.00');

    // No se revierte dos veces, ni se revierte una reversión, ni sin motivo.
    $this->actingAs($this->user)->post(route('panel.clientes.movimientos.revertir', [$cliente, $cargo]), ['motivo' => 'Otra vez'])->assertSessionHasErrors('motivo');
    $this->actingAs($this->user)->post(route('panel.clientes.movimientos.revertir', [$cliente, $reversion]), ['motivo' => 'Deshacer'])->assertSessionHasErrors('motivo');
    $credito = ClienteMovimiento::where('tipo', 'credito')->sole();
    $this->actingAs($this->user)->post(route('panel.clientes.movimientos.revertir', [$cliente, $credito]), ['motivo' => ''])->assertSessionHasErrors('motivo');
    expect(ClienteMovimiento::count())->toBe(3);

    $filas = $this->actingAs($this->user)->get(route('panel.clientes.show', $cliente))->viewData('page')['props']['movimientos']['data'];
    $porId = collect($filas)->keyBy('id');
    expect($porId[$cargo->id]['revertido_por'])->toBe($reversion->id)
        ->and($porId[$cargo->id]['puede_revertir'])->toBeFalse()
        ->and($porId[$reversion->id]['revierte_a'])->toBe($cargo->id);
});

test('impide movimientos inválidos', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'credito', '0')->assertSessionHasErrors('importe');
    movimiento($this, $cliente, 'credito', '-500')->assertSessionHasErrors('importe');
    movimiento($this, $cliente, 'credito', 'mil')->assertSessionHasErrors('importe');
    movimiento($this, $cliente, 'credito', '10.555')->assertSessionHasErrors('importe');
    movimiento($this, $cliente, 'credito', '100', ['concepto' => ''])->assertSessionHasErrors('concepto');
    movimiento($this, $cliente, 'credito', '100', ['fecha' => now(CuentaCorriente::ZONA)->addDays(2)->format('Y-m-d\TH:i')])->assertSessionHasErrors('fecha');
    movimiento($this, $cliente, 'reversion', '100')->assertSessionHasErrors('tipo'); // la reversión no se carga a mano
    movimiento($this, $cliente, 'ajuste', '100')->assertSessionHasErrors(['observaciones', 'sentido']); // ajuste sin justificar
    movimiento($this, $cliente, 'pago', '100')->assertSessionHasErrors('importe'); // pago sin deuda
    movimiento($this, $cliente, 'devolucion', '100')->assertSessionHasErrors('importe'); // devolución sin saldo a favor

    movimiento($this, $cliente, 'credito', '1000')->assertSessionHasNoErrors();
    movimiento($this, $cliente, 'devolucion', '1000.01')->assertSessionHasErrors('importe'); // más que el saldo a favor
    expect(ClienteMovimiento::count())->toBe(1);
});

test('los movimientos no se pueden editar ni borrar (modelo y base de datos)', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'credito', '1000');
    $m = ClienteMovimiento::sole();

    expect(fn () => $m->update(['importe' => '1.00']))->toThrow(LogicException::class)
        ->and(fn () => $m->delete())->toThrow(LogicException::class)
        // En un savepoint: en PostgreSQL el error no aborta la transacción de la prueba.
        ->and(fn () => DB::transaction(fn () => DB::table('cliente_movimientos')->where('id', $m->id)->update(['importe' => 1])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('cliente_movimientos')->where('id', $m->id)->delete()))->toThrow(QueryException::class);
    expect(ClienteMovimiento::sole()->importe)->toBe('1000.00');
});

// --- Referencias manipuladas ----------------------------------------------------------------

test('un cliente no puede ver ni revertir movimientos de otro manipulando la URL', function () {
    $ana = clienteDePrueba('Ana', 'García');
    $beto = clienteDePrueba('Beto', 'López');
    movimiento($this, $ana, 'credito', '1000', ['concepto' => 'Anticipo de Ana']);
    movimiento($this, $beto, 'cargo', '9999', ['concepto' => 'Deuda de Beto']);
    $deBeto = ClienteMovimiento::where('cliente_id', $beto->id)->sole();

    // El historial de Ana solo trae lo de Ana, aunque se agreguen parámetros.
    $filas = $this->actingAs($this->user)->get(route('panel.clientes.show', ['cliente' => $ana, 'cliente_id' => $beto->id]))->viewData('page')['props']['movimientos']['data'];
    expect(array_column($filas, 'concepto'))->toBe(['Anticipo de Ana']);

    // Revertir el movimiento de Beto desde la URL de Ana: 404 y nada cambia.
    $this->actingAs($this->user)->post(route('panel.clientes.movimientos.revertir', [$ana, $deBeto]), ['motivo' => 'Intento manipulado'])->assertNotFound();
    expect(ClienteMovimiento::where('tipo', 'reversion')->count())->toBe(0);

    // Lo mismo con los contactos.
    $contactoBeto = ClienteContacto::forceCreate(['cliente_id' => $beto->id, 'tipo' => 'telefono', 'valor' => '351 999999', 'principal' => true]);
    $this->actingAs($this->user)->put(route('panel.clientes.contactos.update', [$ana, $contactoBeto]), ['tipo' => 'telefono', 'valor' => '351 000000'])->assertNotFound();
    $this->actingAs($this->user)->delete(route('panel.clientes.contactos.destroy', [$ana, $contactoBeto]))->assertNotFound();
    expect($contactoBeto->refresh()->valor)->toBe('351 999999');

    // Un movimiento nuevo siempre va al cliente de la URL (no se puede elegir otro).
    movimiento($this, $ana, 'credito', '5', ['cliente_id' => $beto->id])->assertSessionHasNoErrors();
    expect(ClienteMovimiento::where('cliente_id', $beto->id)->count())->toBe(1);
});

// --- Baja lógica ------------------------------------------------------------------------------

test('dar de baja un cliente no borra su historial financiero y se puede restaurar', function () {
    $cliente = clienteDePrueba();
    movimiento($this, $cliente, 'cargo', '7000');
    $this->actingAs($this->user)->post(route('panel.clientes.contactos.store', $cliente), ['tipo' => 'telefono', 'valor' => '351 1234567']);

    $this->actingAs($this->user)->delete(route('panel.clientes.destroy', $cliente))->assertRedirect(route('panel.clientes.index'));
    expect(Cliente::count())->toBe(0)
        ->and(Cliente::withTrashed()->count())->toBe(1)
        ->and(ClienteMovimiento::where('cliente_id', $cliente->id)->count())->toBe(1)
        ->and(ClienteContacto::where('cliente_id', $cliente->id)->count())->toBe(1);

    // Dado de baja: la ficha se ve, pero no se registran movimientos.
    $this->actingAs($this->user)->get(route('panel.clientes.show', $cliente))->assertOk();
    movimiento($this, $cliente, 'pago', '7000')->assertNotFound();
    expect(ClienteMovimiento::count())->toBe(1);

    // Borrado físico: la base lo impide mientras tenga movimientos.
    expect(fn () => DB::transaction(fn () => Cliente::withTrashed()->find($cliente->id)->forceDelete()))->toThrow(QueryException::class);

    $this->actingAs($this->user)->patch(route('panel.clientes.restore', $cliente))->assertRedirect(route('panel.clientes.show', $cliente));
    expect(Cliente::count())->toBe(1)->and(cuentaDe($cliente->refresh())['deuda'])->toBe('7000.00');
});

// --- Listado -------------------------------------------------------------------------------

test('el listado busca por nombre, teléfono, DNI o CUIT y filtra por estado de cuenta', function () {
    $ana = clienteDePrueba('Ana', 'García');
    $beto = clienteDePrueba('Beto', 'López');
    $carla = clienteDePrueba('Carla', 'Díaz');
    ClienteContacto::forceCreate(['cliente_id' => $ana->id, 'tipo' => 'whatsapp', 'valor' => '+54 9 351 555-1234', 'principal' => true]);
    $beto->datosFiscales()->create(['tipo_identificacion' => 'DNI', 'numero_identificacion' => '30.111.222']);
    $carla->datosFiscales()->create(['tipo_identificacion' => 'CUIT', 'numero_identificacion' => '27-12345678-3']);
    movimiento($this, $ana, 'credito', '1000');
    movimiento($this, $beto, 'cargo', '500');

    $nombres = fn (array $q) => array_column($this->actingAs($this->user)->get(route('panel.clientes.index', $q))->assertOk()->viewData('page')['props']['clientes']['data'], 'nombre_completo');

    expect($nombres([]))->toBe(['Carla Díaz', 'Ana García', 'Beto López']) // por apellido
        ->and($nombres(['buscar' => 'garcía ana']))->toBe(['Ana García'])
        ->and($nombres(['buscar' => '3515551234']))->toBe(['Ana García']) // teléfono sin espacios ni guiones
        ->and($nombres(['buscar' => '30111222']))->toBe(['Beto López']) // DNI sin puntos
        ->and($nombres(['buscar' => '27123456783']))->toBe(['Carla Díaz']) // CUIT sin guiones
        ->and($nombres(['cuenta' => 'deuda']))->toBe(['Beto López'])
        ->and($nombres(['cuenta' => 'a_favor']))->toBe(['Ana García'])
        ->and($nombres(['cuenta' => 'sin_movimientos']))->toBe(['Carla Díaz']);

    $fila = collect($this->actingAs($this->user)->get(route('panel.clientes.index'))->viewData('page')['props']['clientes']['data'])->firstWhere('id', $ana->id);
    expect($fila['contacto']['acciones'][0]['url'])->toBe('https://wa.me/5493515551234')
        ->and($fila['cuenta']['a_favor'])->toBe('1000.00');
});

test('los buscadores toman % _ y ! como texto y no como comodines', function () {
    clienteDePrueba('Ana', 'García');
    clienteDePrueba('Beto', 'López');
    $marca = Marca::obtenerOCrear('Apple');
    Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'iPhone 11', 'clave' => Dispositivo::claveDe('Apple', 'iPhone 11')]);
    $orden = fn () => OrdenReparacion::query();

    foreach (['%', '_', '!', 'a%a', 'g_rcía'] as $texto) {
        expect(Cliente::query()->buscar($texto)->count())->toBe(0, "cliente: {$texto}")
            ->and(Dispositivo::query()->buscar($texto)->count())->toBe(0, "dispositivo: {$texto}")
            ->and($orden()->buscar($texto)->count())->toBe(0, "orden: {$texto}");
    }

    // Una búsqueda normal sigue funcionando.
    expect(Cliente::query()->buscar('garc')->count())->toBe(1)
        ->and(Dispositivo::query()->buscar('iphone')->count())->toBe(1)
        ->and(Normalizador::contiene('A_b%c!'))->toBe('%a!_b!%c!!%');
});
