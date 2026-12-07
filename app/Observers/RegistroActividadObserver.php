<?php

namespace App\Observers;

use App\Models\Cliente;
use App\Models\InventarioMovimiento;
use App\Support\Actividad\EventosNegocio;
use App\Support\Actividad\RegistroActividad;
use Illuminate\Support\Facades\Auth;

/**
 * Etapa 14: actividad de los movimientos de stock (cualquier origen) y de los clientes
 * nuevos. Corre dentro de la misma transacción que la operación.
 */
class RegistroActividadObserver
{
    public function created(InventarioMovimiento|Cliente $modelo): void
    {
        if ($modelo instanceof InventarioMovimiento) {
            RegistroActividad::movimientoStock($modelo);

            return;
        }
        EventosNegocio::clienteCreado($modelo, Auth::user());
    }
}
