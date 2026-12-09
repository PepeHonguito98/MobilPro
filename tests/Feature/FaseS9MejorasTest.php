<?php

/**
 * Fase 3 (S9) del simulador: aviso de tareas sin nadie que las atienda, filtros de período con la
 * hora virtual y autonomía según la experiencia.
 *
 * SQLite en memoria (real y demo).
 */

use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\SimulacionEmpleado;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Estadisticas\Periodo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Personal\ComportamientoEmpleados;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use Illuminate\Http\Request;

beforeEach(function () {
    Marca::obtenerOCrear('SAMSUNG');
    Proveedor::create(['nombre' => 'Proveedor Real', 'activo' => true]);
    PreparadorDemo::preparar();
    Personal::olvidar();
});

function s9Datos(array $cambios = []): array
{
    $h = [];
    foreach (range(1, 7) as $d) {
        $h[(string) $d] = $d <= 5 ? ['entrada' => '09:00', 'salida' => '18:00'] : null;
    }

    return array_merge([
        'nombre' => 'Ana', 'apellido' => 'Prueba', 'rol' => 'tecnico', 'capacidades' => ['diagnostico', 'reparacion', 'control_calidad'],
        'especialidades' => [], 'habilidades' => ['tecnica' => 3, 'atencion' => 3, 'ventas' => 3, 'administracion' => 3, 'calidad' => 3],
        'experiencia_meses' => 36, 'autonomia' => 3, 'productividad' => 100, 'dificultad_maxima' => 5, 'max_ordenes' => 6,
        'horario' => ['dias' => $h, 'descanso' => ['inicio' => null, 'minutos' => 0, 'pago' => false]],
        'asistencia_pct' => 100, 'puntualidad_pct' => 100, 'permite_extra' => false, 'max_extra_min' => 0, 'objetivos' => [], 'modalidad' => 'mensual',
        'sueldo' => 1040000, 'comisiones' => [], 'bono_presentismo' => 0,
    ], $cambios);
}

test('S9: aviso de tareas que nadie puede atender, por capacidad o por permiso de MobilPro; desaparece al sumar a alguien que puede', function () {
    ModoDemo::usar(function () {
        expect(UsuariosVirtuales::sinCobertura())->toBe([]); // sin empleados no hay aviso
        Empleados::crear(s9Datos(['capacidades' => ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad']]));
        $faltan = collect(UsuariosVirtuales::sinCobertura())->keyBy('tarea');
        expect($faltan->keys()->all())->toContain('recepcion', 'venta', 'entrega', 'cotizacion')
            ->and($faltan['recepcion']['motivo'])->toContain('ningún empleado activo')
            ->and($faltan['cotizacion']['motivo'])->toContain('permiso en MobilPro')->and($faltan['cotizacion']['motivo'])->toContain('cotizaciones.crear')
            ->and($faltan->has('diagnostico'))->toBeFalse();

        $rec = Empleados::crear(s9Datos(['nombre' => 'Camila', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'entrega', 'atencion', 'venta', 'cotizacion']]));
        $faltan = collect(UsuariosVirtuales::sinCobertura())->pluck('tarea')->all();
        expect($faltan)->not->toContain('recepcion')->and($faltan)->not->toContain('cotizacion')->and($faltan)->not->toContain('entrega');
        // Si recepción deja de estar activa, vuelve el aviso.
        Empleados::cambiarEstado($rec->fresh(), 'licencia');
        expect(collect(UsuariosVirtuales::sinCobertura())->pluck('tarea')->all())->toContain('recepcion', 'cotizacion');
    });
});

test('S9: «su rol no le permite» refleja el rol, no la suspensión temporal de una licencia', function () {
    ModoDemo::usar(function () {
        $e = Empleados::crear(s9Datos(['capacidades' => ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad']]));
        expect(Empleados::usuario($e->fresh())['sin_permiso'])->toBe(['Cotización']);
        Empleados::cambiarEstado($e->fresh(), 'licencia');
        $u = Empleados::usuario($e->fresh());
        // Inactivo: el sistema le niega todo mientras dure la licencia, pero el aviso sigue hablando de su rol.
        expect($u['activo'])->toBeFalse()->and($u['sin_permiso'])->toBe(['Cotización']);
    });
});

test('S9 HTTP: el panel de empleados devuelve el aviso de cobertura', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($admin);
    $r = $this->postJson('/panel/simulacion/empleados', s9Datos(['nombre' => 'Diego']))->assertOk();
    expect(collect($r->json('sin_cobertura'))->pluck('tarea')->all())->toContain('recepcion', 'venta', 'cotizacion');
});

test('S9: con una corrida en marcha, el período por defecto de estadísticas e informes es el de la fecha virtual; sin corrida, el real', function () {
    $real = Periodo::desdeRequest(Request::create('/'));
    expect($real[1]->format('Y-m-d'))->toBe(now('America/Argentina/Buenos_Aires')->format('Y-m-d'));

    $semana = [];
    foreach (range(1, 5) as $d) {
        $semana[$d] = ['apertura' => '09:00', 'cierre' => '18:00'];
    }
    ModoDemo::usar(fn () => Corridas::iniciar(Corridas::crear(['nombre' => 'S9', 'inicio' => '2027-03-10T10:00', 'escenario' => 'jornada', 'velocidad' => 1,
        'operaciones_por_hora' => 1, 'ritmo' => 'tiempo', 'fuera_de_horario' => false,
        'calendario' => ['semana' => $semana + [6 => null, 7 => null], 'feriados' => [], 'especiales' => []]])));
    [$desde, $hasta] = ModoDemo::usar(fn () => Periodo::desdeRequest(Request::create('/')));
    expect($desde->format('Y-m-d'))->toBe('2027-03-01')->and($hasta->format('Y-m-d'))->toBe('2027-03-10');
    // Fuera de la demo, el mismo pedido sigue usando la fecha real.
    expect(Periodo::desdeRequest(Request::create('/'))[1]->format('Y-m-d'))->toBe($real[1]->format('Y-m-d'));
});

test('S9: autonomía según la experiencia: el novato pide ayuda con un nivel menos de brecha y, a veces, aun en tareas a su altura', function () {
    $novato = new SimulacionEmpleado(['experiencia_meses' => 3, 'autonomia' => 3]);
    $veterano = new SimulacionEmpleado(['experiencia_meses' => 36, 'autonomia' => 3]);
    $tarea = fn (int $dificultad) => ['tipo' => 'reparacion', 'dificultad' => $dificultad];
    $veces = function (SimulacionEmpleado $e, int $dificultad) use ($tarea) {
        $n = 0;
        for ($s = 1; $s <= 200; $s++) {
            $n += ComportamientoEmpleados::necesitaIntervencion($e, $tarea($dificultad), new GeneradorDemo($s)) ? 1 : 0;
        }

        return $n;
    };
    // Un nivel por encima: el veterano a veces (≈30 %); el novato siempre (cuenta como dos).
    expect($veces($novato, 4))->toBe(200)->and($veces($veterano, 4))->toBeGreaterThan(20)->toBeLessThan(110)
        // A su altura: el veterano nunca; el novato a veces (≈30 %, cuenta como uno).
        ->and($veces($veterano, 3))->toBe(0)->and($veces($novato, 3))->toBeGreaterThan(20)->toBeLessThan(110)
        // Un nivel por debajo: el veterano nunca; el novato rara vez (≈10 %).
        ->and($veces($veterano, 2))->toBe(0)->and($veces($novato, 2))->toBeGreaterThan(3)->toBeLessThan(45)
        // Fuera del taller no hay intervención.
        ->and(ComportamientoEmpleados::necesitaIntervencion($novato, ['tipo' => 'venta', 'dificultad' => 5], new GeneradorDemo(1)))->toBeFalse();
});
