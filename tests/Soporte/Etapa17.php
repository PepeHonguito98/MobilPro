<?php

/**
 * Ayudantes compartidos por los tests de las etapas 17 a 20 (se cargan desde tests/Pest.php).
 * Prefijo e17 para no chocar con los ayudantes de otros archivos.
 */

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\TallerOrden;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Permisos\Permisos;
use Illuminate\Testing\TestResponse;

/**
 * Correcciones funcionales: la recepción exige «¿Cómo se dañó?» y, para quien ve importes,
 * la modalidad de precio (predeterminada: precio fijo). Se agregan solo si el test no los
 * definió (un test puede mandar null a propósito para probar la validación).
 */
function e17Recepcion(array $datos): array
{
    if (! array_key_exists('como_se_dano', $datos)) {
        $datos['como_se_dano'] = 'Caída';
    }
    $u = auth()->user();
    if (! array_key_exists('precio_modalidad', $datos) && ($u === null || DatosEconomicos::verImportes($u))) {
        $datos['precio_modalidad'] = 'fijo';
        $datos['precio_desde'] ??= '90000';
    }

    return $datos;
}

/** Usuario con un rol guardado (null = sin rol). */
function e17Usuario(?string $rol, array $datos = []): User
{
    $u = User::factory()->create($datos);
    if ($rol !== null) {
        UsuarioRol::create(['user_id' => $u->id, 'rol' => $rol]);
    }
    Permisos::olvidar($u);

    return $u->fresh();
}

/** Cliente y modelo de equipo de prueba (una vez por test). */
function e17Base(): array
{
    $cliente = Cliente::query()->first() ?? Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $dispositivo = Dispositivo::query()->first() ?? Dispositivo::create([
        'marca_id' => Marca::obtenerOCrear('Samsung')->id, 'modelo' => 'Galaxy A13', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy A13'),
    ]);

    return [$cliente, $dispositivo];
}

/** Código de la pantalla de recepción (página y sus partes), para las pruebas que lo revisan. */
function e17FuenteRecepcion(): string
{
    return collect([resource_path('js/pages/Ordenes/Create.tsx'), ...glob(resource_path('js/components/ordenes/recepcion/*.ts*'))])
        ->map(fn (string $ruta) => file_get_contents($ruta))->implode("\n");
}

/** Orden recibida por $quien (por defecto un admin) con los datos mínimos. */
function e17Orden(?User $quien = null, array $cambios = []): OrdenReparacion
{
    [$cliente, $dispositivo] = e17Base();
    $quien ??= e17Usuario('admin_programador');
    auth()->forgetGuards();
    test()->actingAs($quien)->post(route('panel.ordenes.store'), e17Recepcion(array_merge([
        'cliente_id' => $cliente->id, 'dispositivo_id' => $dispositivo->id, 'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
        'falla_declarada' => 'No carga',
    ], $cambios)))->assertSessionHasNoErrors();

    return OrdenReparacion::latest('id')->firstOrFail();
}

/** Lleva la orden a «Cotizado» con una cotización enviada y la aprueba (cargo en cuenta). */
function e17CotizarYAprobar(OrdenReparacion $o, User $quien, string $precio = '30000', bool $aprobar = true): OrdenCotizacion
{
    auth()->forgetGuards();
    if ($o->fresh()->estado === 'recibido') {
        test()->actingAs($quien)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    }
    test()->actingAs($quien)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Pin de carga', 'cantidad' => '1', 'precio_unitario' => $precio]],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    $c = $o->cotizaciones()->latest('id')->firstOrFail();
    // Correcciones funcionales: para cotizar hacen falta el equipo verificado y un diagnóstico.
    FlujoAutomatico::verificarEquipo($o, $quien);
    if (! $o->diagnosticos()->exists()) {
        TallerOrden::diagnosticar($o->fresh(), ['diagnostico' => 'Pin de carga dañado'], $quien);
    }
    test()->actingAs($quien)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'enviada'])->assertSessionHasNoErrors();
    if ($aprobar) {
        test()->actingAs($quien)->post(route('panel.ordenes.cotizaciones.decidir', [$o, $c]), [
            'decision' => 'aprobada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp',
        ])->assertSessionHasNoErrors();
    }

    return $c->fresh();
}

/**
 * Correcciones funcionales: checklist de control de calidad por la ruta real. Todos los
 * ítems «verificado» salvo los que se pasen en $cambios (['audio' => ['resultado' => …]]).
 */
function e17Checklist(OrdenReparacion $o, User $quien, array $cambios = [], ?string $observaciones = null): TestResponse
{
    $items = collect(config('taller.control_calidad'))->map(fn () => ['resultado' => 'verificado'])->merge($cambios)->all();
    auth()->forgetGuards();

    return test()->actingAs($quien)->post(route('panel.ordenes.control-calidad', $o), ['items' => $items, 'observaciones' => $observaciones]);
}

/** Código HTTP de una petición como $u (sin arrastrar la sesión anterior). */
function e17Estado(User $u, string $metodo, string $url, array $datos = []): int
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh())->{$metodo}($url, $datos)->getStatusCode();
}
