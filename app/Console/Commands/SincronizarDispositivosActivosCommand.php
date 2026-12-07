<?php

namespace App\Console\Commands;

use App\Models\Dispositivo;
use App\Support\Catalogo\AuditoriaCatalogo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Recalcula `activo` de TODO el catálogo según la regla:
 *   activo = true  ⇔ el dispositivo es compatibilidad de al menos un módulo (articulo_dispositivo).
 *
 * Solo cambia `activo` (y su `updated_at`). Con auditoría antes y después
 * (AuditoriaCatalogo): si cambia cualquier otra cosa (artículos, precios, stock,
 * compatibilidades, proveedores, códigos, nombres, años) se deshace todo.
 * No borra dispositivos ni crea relaciones.
 *
 * Deja un registro en storage/app/private/catalogo-dispositivos/sincronizacion-activos-*.json.
 *
 * El día a día no necesita este comando: cada cambio de compatibilidades ya
 * sincroniza los dispositivos afectados (Dispositivo::sincronizarActivos). Sirve
 * para la puesta en marcha y como control (con --dry-run informa si hay desfasajes).
 */
#[Signature('inventario:sincronizar-activos {--dry-run : Solo informa cuántos cambiarían}')]
#[Description('Deja activos solo los dispositivos usados por algún módulo del inventario')]
class SincronizarDispositivosActivosCommand extends Command
{
    /** Columnas de `dispositivos` que este comando puede cambiar. */
    private const COLUMNAS_LIBRES = ['activo', 'updated_at'];

    public function handle(): int
    {
        $usado = fn ($q) => $q->selectRaw('1')->from('articulo_dispositivo')
            ->whereColumn('articulo_dispositivo.dispositivo_id', 'dispositivos.id');

        $previsto = [
            'activar' => Dispositivo::where('activo', false)->whereExists($usado)->pluck('id')->all(),
            'desactivar' => Dispositivo::where('activo', true)->whereNotExists($usado)->count(),
        ];

        $this->table(['Dato', 'Cantidad'], [
            ['Dispositivos en el catálogo', Dispositivo::count()],
            ['Usados por algún módulo', Dispositivo::whereExists($usado)->count()],
            ['Sin relaciones', Dispositivo::whereNotExists($usado)->count()],
            ['A activar', count($previsto['activar'])],
            ['A desactivar', $previsto['desactivar']],
        ]);

        if ($this->option('dry-run')) {
            $this->line('Simulación — no se escribió nada en la base de datos.');

            return self::SUCCESS;
        }

        $antes = AuditoriaCatalogo::instantanea(self::COLUMNAS_LIBRES);
        try {
            $resultado = DB::transaction(function () use ($antes, $previsto) {
                $r = Dispositivo::sincronizarActivos();

                if ($r['activados'] !== count($previsto['activar']) || $r['desactivados'] !== $previsto['desactivar']) {
                    throw new RuntimeException('Los cambios no coinciden con lo previsto: '.json_encode($r));
                }
                $diferencias = AuditoriaCatalogo::diferencias($antes, AuditoriaCatalogo::instantanea(self::COLUMNAS_LIBRES));
                if ($diferencias !== []) {
                    throw new RuntimeException('La auditoría detectó cambios fuera de "activo": '.implode(' | ', $diferencias));
                }

                return $r;
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage().' — no se guardó nada.');

            return self::FAILURE;
        }

        $despues = [
            'activos' => Dispositivo::where('activo', true)->count(),
            'inactivos' => Dispositivo::where('activo', false)->count(),
            'incumplen_regla' => Dispositivo::where('activo', true)->whereNotExists($usado)->count()
                + Dispositivo::where('activo', false)->whereExists($usado)->count(),
        ];
        Storage::put('catalogo-dispositivos/sincronizacion-activos-'.now()->format('Ymd-His').'.json', json_encode([
            'fecha' => now()->toIso8601String(),
            'activados' => $resultado['activados'],
            'desactivados' => $resultado['desactivados'],
            'ids_activados' => $previsto['activar'],
        ] + $despues, JSON_PRETTY_PRINT));

        $this->info("Activados: {$resultado['activados']} · Desactivados: {$resultado['desactivados']} · "
            ."Activos: {$despues['activos']} · Inactivos: {$despues['inactivos']} · Incumplen la regla: {$despues['incumplen_regla']}.");

        return $despues['incumplen_regla'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
