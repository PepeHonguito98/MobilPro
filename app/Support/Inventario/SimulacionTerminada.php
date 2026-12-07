<?php

namespace App\Support\Inventario;

use RuntimeException;

/** Señal interna para deshacer la transacción de un --dry-run. */
class SimulacionTerminada extends RuntimeException {}
