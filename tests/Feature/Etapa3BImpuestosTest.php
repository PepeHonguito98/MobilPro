<?php

/**
 * Plan maestro económico — etapa 3B: libro de impuestos de gestión (solo lectura, neutral).
 */

use App\Models\Alicuota;
use App\Models\GastoCategoria;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Tesoreria;
use App\Support\Impuestos\LibroImpuestos;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
    $this->general = Alicuota::create(['nombre' => 'General', 'tasa' => '21']);
});

test('suma lo discriminado por alícuota, sin anulados, e informa lo no discriminado', function () {
    $cat = GastoCategoria::firstOrFail()->id;
    $g = fn (array $extra) => Tesoreria::gasto(['categoria_id' => $cat, 'descripcion' => 'Gasto', 'medio' => 'transferencia'] + $extra, null, $this->admin);
    $g(['importe' => '12100', 'alicuota_id' => $this->general->id, 'importe_modo' => 'incluido']);
    $anulado = $g(['importe' => '24200', 'alicuota_id' => $this->general->id, 'importe_modo' => 'incluido']);
    Tesoreria::anularGasto($anulado, 'Cargado por error', $this->admin);
    $g(['importe' => '500']);

    $l = LibroImpuestos::resumen($this->hoy, $this->hoy);
    expect($l['disponible'])->toBeTrue()
        ->and($l['compras']['neto'])->toBe('10000.00')->and($l['compras']['impuesto'])->toBe('2100.00')->and($l['compras']['total'])->toBe('12100.00')
        ->and($l['compras']['sin_discriminar'])->toBe(['cantidad' => 1, 'importe' => '500.00'])
        ->and($l['ventas']['comprobantes'])->toBe(0);
});

test('la pantalla y la exportación exigen ver finanzas', function () {
    $this->actingAs(e17Usuario('tecnico'))->get(route('panel.finanzas.impuestos'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('panel.finanzas.impuestos'))->assertOk();
    $this->actingAs($this->admin)->get(route('panel.finanzas.impuestos.exportar'))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
});
