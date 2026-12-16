<?php

/**
 * Plan maestro económico, etapa 4: costo laboral de gestión (sin cálculos legales).
 */

use App\Models\GastoCategoria;
use App\Support\Finanzas\CostoLaboralGestion;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->categoria = GastoCategoria::where('nombre', 'Sueldos y cargas')->firstOrFail();
    $this->persona = CostoLaboralGestion::crearPersona('Persona Uno', 'Técnico', null, $this->admin);
    $this->costo = fn (string $periodo, string $importe, string $concepto = 'Sueldo') => CostoLaboralGestion::registrar(
        ['personal_id' => $this->persona->id, 'periodo' => $periodo, 'concepto' => $concepto, 'importe' => $importe, 'categoria_id' => $this->categoria->id, 'medio' => 'transferencia'], $this->admin);
});

test('cada costo se paga como un gasto y el resumen suma por persona y período sin anulados', function () {
    $a = ($this->costo)('2026-11', '100000');
    ($this->costo)('2026-12', '120000');
    ($this->costo)('2026-12', '30000', 'Cargas');
    CostoLaboralGestion::anular(($this->costo)('2026-12', '999', 'Error'), 'Cargado por error', $this->admin);

    $r = CostoLaboralGestion::resumen('2026-11', '2026-12');
    expect($r['total'])->toBe('250000.00')->and($r['periodos'])->toBe(['2026-11', '2026-12'])
        ->and($r['filas'][0]['periodos'])->toBe(['2026-11' => '100000.00', '2026-12' => '150000.00'])
        ->and(DB::table('gastos')->whereNull('anulado_at')->count())->toBe(3)
        ->and(DB::table('caja_movimientos')->where('tipo', 'gasto')->count())->toBeGreaterThanOrEqual(3);
    expect(fn () => $a->update(['importe' => 5]))->toThrow(LogicException::class);
    expect(fn () => CostoLaboralGestion::anular($a->fresh(), 'Error de carga', $this->admin))->not->toThrow(Exception::class);
});

test('validaciones: persona activa, importe positivo y nombre único', function () {
    expect(fn () => ($this->costo)('2026-12', '0'))->toThrow(ValidationException::class);
    expect(fn () => CostoLaboralGestion::crearPersona('Persona Uno', null, null, $this->admin))->toThrow(ValidationException::class);
    CostoLaboralGestion::activar($this->persona, false);
    expect(fn () => ($this->costo)('2026-12', '10'))->toThrow(ValidationException::class);
});

test('la pantalla de personal exige la capacidad de costos', function () {
    $this->actingAs(e17Usuario('tecnico'))->get(route('panel.finanzas.nomina'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('panel.finanzas.nomina'))->assertOk();
});
