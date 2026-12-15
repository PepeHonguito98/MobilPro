<?php

namespace App\Support\Equipos;

use App\Models\EquipoVenta;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Divisas;
use App\Support\Inventario\Stock;
use App\Support\Inventario\ValoresArticulo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Precio de venta y costo de un equipo a la venta desde el «Modo edición» de la tabla (Socio y Programador,
 * «inventario.valores»).
 *
 * El costo de un equipo se registra en pesos en el historial de costos (Costos): los equipos no tienen proveedor en
 * divisa. Cada cambio agrega un registro; el historial no se edita.
 */
final class ValoresEquipo
{
    public static function precio(EquipoVenta $equipo, mixed $valor, User $usuario): void
    {
        $nuevo = Dinero::desdeEntrada($valor);
        if ($nuevo === null) {
            throw ValidationException::withMessages(['valor' => 'Precio inválido: un número de hasta 2 decimales (ej. 350000 o 350000,50).']);
        }
        DB::transaction(function () use ($equipo, $nuevo, $usuario) {
            $e = EquipoVenta::query()->lockForUpdate()->findOrFail($equipo->id);
            $crudo = $e->getRawOriginal('precio_venta');
            $anterior = $crudo === null ? null : Dinero::normalizar((string) $crudo);
            if ($anterior !== null && Dinero::comparar($anterior, $nuevo) === 0) {
                return;
            }
            $e->update(['precio_venta' => $nuevo]);
            RegistroActividad::registrar('equipos', 'precio_cambiado', 'info', 'Precio de '.Stock::nombre($e).': $'.($anterior ?? 'A definir')." → \${$nuevo}",
                ['usuario' => $usuario, 'sujeto' => $e]);
        });
    }

    public static function costo(EquipoVenta $equipo, mixed $valor, User $usuario): void
    {
        $nuevo = Dinero::desdeEntrada($valor);
        if ($nuevo === null) {
            throw ValidationException::withMessages(['valor' => 'Costo inválido: un número de hasta 2 decimales (ej. 280000).']);
        }
        DB::transaction(function () use ($equipo, $nuevo, $usuario) {
            $e = EquipoVenta::query()->lockForUpdate()->findOrFail($equipo->id);
            $anterior = Costos::actual('equipo', $e->id);
            if ($anterior !== null && Dinero::comparar($anterior, $nuevo) === 0) {
                return;
            }
            Costos::registrar('equipo', $e->id, $nuevo, $usuario);
            RegistroActividad::registrar('equipos', 'costo_cambiado', 'info', 'Costo de '.Stock::nombre($e).': $'.($anterior ?? '—')." → \${$nuevo}",
                ['usuario' => $usuario, 'sujeto' => $e]);
        });
    }

    /**
     * Valores para la fila editada (misma forma que ValoresArticulo::edicion).
     *
     * @return array{precio: ?string, costo_moneda: string, costo_valor: ?string, costo_proveedor: null, costo: ?string, ganancia: ?string, ganancia_pct: ?string, aviso: null}
     */
    public static function edicion(int $id): array
    {
        $crudo = DB::table('equipos_venta')->where('id', $id)->value('precio_venta');
        $precio = $crudo === null ? null : Dinero::normalizar((string) $crudo);
        $costo = Costos::actual('equipo', $id);

        return [
            'precio' => $precio,
            'costo_moneda' => Divisas::PRINCIPAL,
            'costo_valor' => $costo,
            'costo_proveedor' => null,
            ...ValoresArticulo::ganancia($precio, $costo),
            'aviso' => null,
        ];
    }
}
