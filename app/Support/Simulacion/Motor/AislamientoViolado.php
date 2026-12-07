<?php

namespace App\Support\Simulacion\Motor;

use RuntimeException;

/**
 * Riesgo de pérdida de aislamiento entre la base real y la de demostración. Siempre
 * detiene el motor: nunca se trata como un error recuperable.
 *
 * `demoConfiable` dice si se verificó que la conexión demo ES la base de demostración
 * (entonces se puede dejar constancia del error en ella). Si la duda es justamente cuál
 * es la base demo, no se escribe nada en ninguna base.
 */
final class AislamientoViolado extends RuntimeException
{
    public function __construct(string $mensaje, public readonly bool $demoConfiable = false)
    {
        parent::__construct($mensaje);
    }
}
