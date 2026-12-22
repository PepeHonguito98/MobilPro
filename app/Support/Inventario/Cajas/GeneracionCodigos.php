<?php

namespace App\Support\Inventario\Cajas;

use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\SimulacionTerminada;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Códigos de caja desde la página de etiquetas (botones del Programador, decisión del propietario de diciembre de
 * 2026). Es lo mismo que el comando inventario:codigos-caja, con dos modos:
 * - «faltantes»: numera solo los módulos sin código (AsignadorCodigos::numerarTodo). Los ya asignados no cambian.
 * - «todo»: borra todos los códigos, pone en cero los contadores CAJA-* y numera desde 001. Es la única excepción a
 *   «el contador solo avanza»: la pidió el propietario y cambia las etiquetas ya pegadas y los códigos escritos a
 *   mano. Los prefijos de las marcas se conservan.
 *
 * Todo en una transacción: si cambia la huella de los datos originales del inventario no se aplica nada, y la
 * simulación se deshace al final.
 */
final class GeneracionCodigos
{
    public const MODOS = ['faltantes', 'todo'];

    /**
     * @return array{modo: string, simulacion: bool, asignados: int, borrados: int,
     *   por_marca: list<array{marca: string, prefijo: string, cantidad: int, desde: string, hasta: string}>,
     *   con_agregado: list<array{id: int, codigo: string, modelo: string}>, sin_modelo: list<array{id: int, marca: string, texto: string}>}
     */
    public static function ejecutar(string $modo, bool $simular, User $u): array
    {
        $todo = $modo === 'todo';
        $antes = IntegridadInventario::huella();
        $resumen = null;

        try {
            DB::transaction(function () use ($todo, $simular, $modo, $antes, $u, &$resumen) {
                $borrados = 0;
                if ($todo) {
                    $borrados = ArticuloInventario::query()->whereNotNull('codigo_caja')->update(['codigo_caja' => null]);
                    DB::table('numeradores')->where('clave', 'like', AsignadorCodigos::contador('').'%')->update(['ultimo' => 0, 'updated_at' => now()]);
                }
                $r = AsignadorCodigos::numerarTodo();
                $resumen = self::resumen($r, $modo, $simular, $borrados);

                if (IntegridadInventario::huella() !== $antes) {
                    throw new RuntimeException('Cambió la huella de los datos originales del inventario: no se aplicó nada.');
                }
                if ($simular) {
                    throw new SimulacionTerminada;
                }
                RegistroActividad::registrar('inventario', $todo ? 'codigos_caja_regenerados' : 'codigos_caja_generados', $todo ? 'advertencia' : 'info',
                    ($todo ? "Códigos de caja regenerados: se borraron {$borrados} y " : 'Códigos de caja generados: ')
                    ."se asignaron {$resumen['asignados']}.", ['usuario' => $u, 'solo_admin' => true]);
            });
        } catch (SimulacionTerminada) {
            // Simulación: la transacción ya se deshizo.
        }

        return $resumen ?? throw new RuntimeException('No se pudo generar el resumen de los códigos de caja.');
    }

    /**
     * @param  array{asignados: list<array{id: int, marca: string, modelo: string, codigo: string, stock: int}>, sin_modelo: list<array{id: int, marca: string, texto: string}>}  $r
     * @return array<string, mixed>
     */
    private static function resumen(array $r, string $modo, bool $simular, int $borrados): array
    {
        $prefijos = Marca::query()->whereNotNull('prefijo_caja')->pluck('prefijo_caja', 'nombre');
        $porMarca = collect($r['asignados'])->groupBy('marca')->map(function ($filas, $marca) use ($prefijos) {
            $codigos = $filas->pluck('codigo')->sort(SORT_NATURAL)->values();

            return ['marca' => (string) $marca, 'prefijo' => (string) ($prefijos[$marca] ?? '?'), 'cantidad' => $filas->count(),
                'desde' => (string) $codigos->first(), 'hasta' => (string) $codigos->last()];
        })->sortBy('marca')->values()->all();
        // Mismo modelo y variante con otro color (o repetidos): el código lleva un agregado.
        $agregados = collect($r['asignados'])->filter(fn ($a) => preg_match('/-\d{3,4}(\/[A-Z]{1,2})?-/', $a['codigo']) === 1)
            ->map(fn ($a) => ['id' => $a['id'], 'codigo' => $a['codigo'], 'modelo' => $a['modelo']])->values()->all();

        return ['modo' => $modo, 'simulacion' => $simular, 'asignados' => count($r['asignados']), 'borrados' => $borrados,
            'por_marca' => $porMarca, 'con_agregado' => $agregados, 'sin_modelo' => $r['sin_modelo']];
    }
}
