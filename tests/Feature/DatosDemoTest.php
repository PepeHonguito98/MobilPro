<?php

/**
 * Etapa 12 — Datos de demostración (ClientesYOrdenesDemoSeeder y demo:retirar).
 *
 * Desde la etapa 13 el seeder solo escribe en la base de demostración: cada test
 * prepara la demo (copia del catálogo) y trabaja dentro de ella.
 */

use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Ordenes\TallerOrden;
use Database\Seeders\ClientesYOrdenesDemoSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = User::factory()->create();
    // Los modelos que usa la demo (en la base real vienen del catálogo).
    foreach ([['SAMSUNG', ['Galaxy A13', 'Galaxy A32', 'Galaxy A54 5G', 'Galaxy A04']], ['MOTOROLA', ['moto e13', 'moto g54 5G', 'moto g32']],
        ['APPLE', ['iPhone 11', 'iPhone 12', 'iPhone 13', 'iPhone XR']], ['REDMI', ['Redmi Note 10', 'Redmi Note 12', 'Redmi 9A']], ['OPPO', ['A57']]] as [$marca, $modelos]) {
        $m = Marca::obtenerOCrear($marca);
        foreach ($modelos as $modelo) {
            Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe($marca, $modelo)]);
        }
    }
    PreparadorDemo::preparar();
    ModoDemo::entrar();
});

afterEach(function () {
    ModoDemo::salir();
});

test('ejecutado contra la base real se niega y no escribe nada', function () {
    ModoDemo::salir();
    app(ClientesYOrdenesDemoSeeder::class)->run();
    expect(Cliente::count())->toBe(0)->and(OrdenReparacion::count())->toBe(0)->and(DB::table('datos_demo')->count())->toBe(0)
        ->and(ModoDemo::usar(fn () => Cliente::count()))->toBe(0);
});

test('carga 10 clientes y 20 órdenes en distintos estados, sin dinero, stock ni ventas', function () {
    $dispositivos = Dispositivo::count();
    $this->seed(ClientesYOrdenesDemoSeeder::class);

    expect(Cliente::count())->toBe(10)
        ->and(OrdenReparacion::count())->toBe(20)
        ->and(OrdenReparacion::distinct()->count('estado'))->toBe(12)
        ->and(OrdenReparacion::whereNull('dispositivo_id')->count())->toBe(0)
        ->and(Dispositivo::count())->toBe($dispositivos)
        ->and(ClienteMovimiento::count())->toBe(0)
        ->and(InventarioMovimiento::count())->toBe(0)
        ->and(Venta::count())->toBe(0)
        ->and(OrdenReparacion::query()->atrasadas()->count())->toBeGreaterThan(0)
        ->and(DB::table('datos_demo')->where('tipo', '!=', 'preparacion')->count())->toBe(30);
});

test('es idempotente: ejecutarlo de nuevo no duplica', function () {
    $this->seed(ClientesYOrdenesDemoSeeder::class);
    $this->seed(ClientesYOrdenesDemoSeeder::class);
    expect(Cliente::count())->toBe(10)->and(OrdenReparacion::count())->toBe(20);
});

test('si falta un modelo en el catálogo, omite esa orden y no lo inventa', function () {
    Dispositivo::where('modelo', 'A57')->delete();
    $this->seed(ClientesYOrdenesDemoSeeder::class);
    expect(OrdenReparacion::count())->toBe(19)->and(Dispositivo::where('modelo', 'A57')->exists())->toBeFalse();
});

test('no se ejecuta en producción', function () {
    app()->detectEnvironment(fn () => 'production');
    // (db:seed además pide confirmación en producción; acá se prueba la guarda propia del seeder.)
    app(ClientesYOrdenesDemoSeeder::class)->run();
    expect(Cliente::count())->toBe(0)->and(OrdenReparacion::count())->toBe(0);
    $this->artisan('demo:retirar', ['--confirmar' => true])->assertFailed();
});

test('demo:retirar quita solo lo de la demo y conserva lo que tiene operaciones reales', function () {
    $real = Cliente::create(['nombre' => 'Cliente', 'apellido' => 'Real']);
    $this->seed(ClientesYOrdenesDemoSeeder::class);

    // Una orden demo con un pago real encima se conserva (y su cliente también).
    $conPago = OrdenReparacion::where('estado', 'recibido')->orderBy('id')->firstOrFail();
    // Correcciones funcionales: un pago necesita un importe de referencia (no supera el saldo).
    $conPago->forceFill(['precio_modalidad' => 'fijo', 'precio_desde' => '5000.00'])->save();
    TallerOrden::registrarPago($conPago, '1000.00', 'efectivo', $this->user);

    $this->artisan('demo:retirar', ['--dry-run' => true])->assertSuccessful();
    expect(OrdenReparacion::count())->toBe(20);

    $this->artisan('demo:retirar', ['--confirmar' => true])->assertSuccessful();
    expect(OrdenReparacion::pluck('id')->all())->toBe([$conPago->id])
        ->and(Cliente::pluck('id')->sort()->values()->all())->toBe(collect([$real->id, $conPago->cliente_id])->sort()->values()->all())
        ->and(ClienteMovimiento::count())->toBe(1)
        ->and(DB::table('datos_demo')->where('tipo', '!=', 'preparacion')->count())->toBe(2);
});
