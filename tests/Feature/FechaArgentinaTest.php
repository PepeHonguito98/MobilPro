<?php

/**
 * «Hoy» es el día de Argentina aunque la aplicación trabaje en UTC: entre las 21 y las 24, en UTC ya es mañana.
 */

use App\Models\Divisa;
use App\Models\OrdenReparacion;
use App\Support\Finanzas\Divisas;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->travelTo('2026-12-16 01:30:00'); // 15/12 a las 22:30 en Argentina
});

test('una orden que se entrega hoy no figura atrasada a la noche', function () {
    $orden = fn (string $fecha) => (new OrdenReparacion)->forceFill(['estado' => 'recibido', 'fecha_estimada' => $fecha]);

    expect($orden('2026-12-15 00:00:00')->atrasada())->toBeFalse()
        ->and($orden('2026-12-15 18:00:00')->atrasada())->toBeFalse()
        ->and($orden('2026-12-14 18:00:00')->atrasada())->toBeTrue()
        ->and(OrdenReparacion::query()->atrasadas()->getBindings())->toContain('2026-12-15');
});

test('el valor de una divisa cargado a la noche queda con la fecha de hoy y no admite la de mañana', function () {
    Divisas::crear(['codigo' => 'USD', 'nombre' => 'Dólar', 'valor' => '1000'], $this->admin);
    $usd = Divisa::query()->sole();
    expect($usd->cotizaciones()->first()->vigente_desde->toDateString())->toBe('2026-12-15')
        ->and(Divisas::cotizar($usd, '1100', null, null, $this->admin)->vigente_desde->toDateString())->toBe('2026-12-15')
        ->and(fn () => Divisas::cotizar($usd, '1200', '2026-12-16', null, $this->admin))->toThrow(ValidationException::class);
});
