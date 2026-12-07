<?php

namespace App\Console\Commands;

use App\Models\Dispositivo;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\VerificadorRespaldo;
use App\Support\Inventario\MigradorCompatibilidades;
use App\Support\Inventario\RevisorCompatibilidades;
use App\Support\Inventario\SimulacionTerminada;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Etapa 8 — reestructura el inventario: los modelos escritos como texto pasan a ser
 * relaciones con el catálogo (ver App\Support\Inventario\MigradorCompatibilidades).
 *
 *   php artisan inventario:migrar-compatibilidades --dry-run
 *   php artisan inventario:migrar-compatibilidades --confirmar --respaldo=RUTA.dump
 *
 * Todo ocurre en UNA transacción, con auditoría antes y después: si cambia el
 * inventario original (precio, stock, mínimo, en camino, descripción, texto original),
 * un dispositivo existente, un código, un proveedor o un costo, se deshace todo.
 * Queda un lote en compatibilidad_lotes (reversible con inventario:revertir-compatibilidades).
 *
 * Archivos en storage/app/private/migracion/etapa8/ (o etapa8/simulacion/ con --dry-run):
 * compatibilidades-aplicadas.csv, pendientes-compatibilidades.csv, dispositivos-creados.csv,
 * informe-reestructuracion.md.
 */
#[Signature('inventario:migrar-compatibilidades
    {--dry-run : Simula todo y deshace (no guarda nada)}
    {--confirmar : Aplica de verdad}
    {--respaldo= : Archivo pg_dump (-Fc) hecho justo antes}
    {--propuesta=migracion/propuesta-compatibilidades.csv : Propuesta original (storage/app/private)}
    {--datos=database/data/etapa-8 : Carpeta con dispositivos-nuevos.csv y equivalencias.csv}')]
#[Description('Pasa los modelos escritos en los artículos a relaciones con el catálogo (marca, modelo principal y compatibles)')]
class MigrarCompatibilidadesCommand extends Command
{
    public function handle(VerificadorRespaldo $verificador): int
    {
        $simular = (bool) $this->option('dry-run');
        if (! $simular) {
            if (! $this->option('confirmar')) {
                $this->error('Usá --dry-run para simular, o --confirmar --respaldo=RUTA para aplicar.');

                return self::FAILURE;
            }
            if (($problemas = $verificador->verificar($this->option('respaldo'))) !== []) {
                array_map(fn ($p) => $this->error($p), $problemas);

                return self::FAILURE;
            }
        }
        if (! Storage::exists($this->option('propuesta'))) {
            $this->error('No existe '.$this->option('propuesta'));

            return self::FAILURE;
        }

        $carpeta = $simular ? 'migracion/etapa8/simulacion' : 'migracion/etapa8';
        $propuesta = Csv::leer($this->option('propuesta'));
        $resumen = null;

        try {
            DB::transaction(function () use ($propuesta, $carpeta, $simular, &$resumen) {
                $resumen = $this->ejecutar($propuesta, $carpeta);
                if ($simular) {
                    throw new SimulacionTerminada;
                }
            });
        } catch (SimulacionTerminada) {
            // deshecho a propósito
        } catch (RuntimeException $e) {
            $this->error($e->getMessage().' — no se guardó nada.');

            return self::FAILURE;
        }

        $this->table(['Dato', 'Cantidad'], collect($resumen)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info(($simular ? 'Simulación — no se escribió nada en la base. ' : 'Aplicado. ')
            ."Reportes en storage/app/private/{$carpeta}/");

        return self::SUCCESS;
    }

    private function ejecutar(array $propuesta, string $carpeta): array
    {
        $maxDispositivo = (int) DB::table('dispositivos')->max('id');
        $maxMarca = (int) DB::table('marcas')->max('id');
        $antes = MigradorCompatibilidades::huellaProtegida($maxDispositivo, $maxMarca);
        $relacionesAntes = DB::table('articulo_dispositivo')->count();

        $loteId = DB::table('compatibilidad_lotes')->insertGetId([
            'estado' => 'en_curso',
            'descripcion' => 'Etapa 8: modelos del nombre y de la descripción → relaciones con el catálogo',
            'respaldo' => $this->option('respaldo'),
            'ejecutado_por' => get_current_user(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 1. Marcas y dispositivos aprobados (sin duplicar).
        $nuevos = MigradorCompatibilidades::leerDatos('dispositivos-nuevos.csv', $this->option('datos'));
        $creados = MigradorCompatibilidades::crearDispositivosNuevos($nuevos);

        // 2. Plan con el catálogo ya completo + equivalencias verificadas.
        $revisor = new RevisorCompatibilidades(
            MigradorCompatibilidades::equivalencias(MigradorCompatibilidades::leerDatos('equivalencias.csv', $this->option('datos'))));
        $plan = MigradorCompatibilidades::planificar($propuesta, $revisor);

        // 3. Aplicar y mantener la regla de activos.
        $detalle = MigradorCompatibilidades::aplicar($plan, $loteId);
        $sincronizacion = Dispositivo::sincronizarActivos();

        // 4. Auditoría: nada protegido cambió, y la regla de activos se cumple.
        $despues = MigradorCompatibilidades::huellaProtegida($maxDispositivo, $maxMarca);
        foreach ($antes as $parte => $valor) {
            if ($despues[$parte] !== $valor) {
                throw new RuntimeException("La auditoría detectó cambios en «{$parte}».");
            }
        }
        $usado = fn ($q) => $q->selectRaw('1')->from('articulo_dispositivo')->whereColumn('articulo_dispositivo.dispositivo_id', 'dispositivos.id');
        $incumplen = Dispositivo::where('activo', true)->whereNotExists($usado)->count()
            + Dispositivo::where('activo', false)->whereExists($usado)->count();
        if ($incumplen > 0) {
            throw new RuntimeException("{$incumplen} dispositivos no cumplen la regla de activos.");
        }
        $variosPrincipales = DB::table('articulo_dispositivo')->select('articulo_inventario_id')->where('principal', true)
            ->groupBy('articulo_inventario_id')->havingRaw('COUNT(*) > 1')->get()->count();
        if ($variosPrincipales > 0) {
            throw new RuntimeException("{$variosPrincipales} artículos con más de un modelo principal.");
        }

        $totales = [
            'Artículos conservados' => $despues['inventario']['total'],
            'Marcas nuevas' => count($creados['marcas']),
            'Dispositivos nuevos' => count($creados['dispositivos']),
            'Aprobados que ya existían' => count($creados['ya_existian']),
            'Compatibilidades aplicadas' => $detalle['relaciones'],
            'Relaciones antes / después' => $relacionesAntes.' / '.DB::table('articulo_dispositivo')->count(),
            'Artículos con modelo principal' => DB::table('articulo_dispositivo')->where('principal', true)->count(),
            'Artículos con alguna compatibilidad' => DB::table('articulo_dispositivo')->distinct()->count('articulo_inventario_id'),
            'Artículos con pendientes' => collect($plan)->filter(fn ($p) => $p['pendientes'] !== [])->count(),
            'Modelos pendientes' => collect($plan)->sum(fn ($p) => count($p['pendientes'])),
            'Artículos con marca del catálogo' => DB::table('articulos_inventario')->whereNotNull('marca_id')->count(),
            'Dispositivos activos' => Dispositivo::where('activo', true)->count(),
            'Dispositivos inactivos' => Dispositivo::where('activo', false)->count(),
            'Dispositivos activados' => $sincronizacion['activados'],
        ];

        DB::table('compatibilidad_lotes')->where('id', $loteId)->update([
            'estado' => 'aplicado',
            'totales' => json_encode($totales, JSON_UNESCAPED_UNICODE),
            'detalle' => json_encode($detalle + ['dispositivos_creados' => $creados['dispositivos'], 'marcas_creadas' => $creados['marcas']]),
            'updated_at' => now(),
        ]);

        $this->reportes($carpeta, $plan, $creados, $totales, $loteId, $antes['inventario']);

        return ['Lote' => $loteId] + $totales;
    }

    private function reportes(string $carpeta, array $plan, array $creados, array $totales, int $loteId, array $huella): void
    {
        $aplicadas = $pendientes = [];
        foreach ($plan as $id => $p) {
            foreach ($p['relaciones'] as $r) {
                $d = $r['dispositivo'];
                $aplicadas[] = [$id, $p['marca_original'], $p['nombre_original'], $d['id'], $d['marca'], $d['modelo'],
                    $d['id'] === $p['principal'] ? 'si' : 'no', $r['origen'], $r['texto'], $r['motivo']];
            }
            foreach ($p['pendientes'] as $x) {
                $pendientes[] = [$id, $p['marca_original'], $p['nombre_original'], $x['texto'], $x['candidatos'],
                    $x['motivo'], $x['origen'], $x['resultado']];
            }
        }
        Csv::escribir("{$carpeta}/compatibilidades-aplicadas.csv",
            ['articulo_id', 'marca_original', 'nombre_original', 'dispositivo_id', 'marca', 'modelo', 'principal', 'origen', 'texto', 'motivo'], $aplicadas);
        Csv::escribir("{$carpeta}/pendientes-compatibilidades.csv",
            ['articulo_id', 'marca_original', 'nombre_original', 'modelo_dudoso', 'posibles_candidatos', 'motivo_duda', 'origen', 'resultado'], $pendientes);
        $dispositivos = DB::table('dispositivos')->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
            ->whereIn('dispositivos.id', $creados['dispositivos'])->orderBy('marcas.nombre')->orderBy('modelo')
            ->get(['dispositivos.id', 'marcas.nombre', 'modelo', 'clave', 'activo', 'observaciones'])
            ->map(fn ($d) => [$d->id, $d->nombre, $d->modelo, $d->clave, $d->activo ? 'si' : 'no', $d->observaciones])->all();
        Csv::escribir("{$carpeta}/dispositivos-creados.csv", ['id', 'marca', 'modelo', 'clave', 'activo', 'motivo'], $dispositivos);

        $md = "# Reestructuración del inventario — etapa 8\n\n";
        $md .= 'Generado el '.now()->format('d/m/Y H:i')." · lote {$loteId} · huella de los 489 artículos: `{$huella['hash']}`\n\n";
        $md .= "| Dato | Valor |\n|---|---|\n";
        foreach ($totales as $k => $v) {
            $md .= "| {$k} | {$v} |\n";
        }
        $md .= "\n## Artículos sin modelo principal\n\n";
        $md .= "Ningún modelo del nombre se pudo identificar con certeza dentro de la marca del artículo.\n\n| ID | Nombre original | Pendientes |\n|---|---|---|\n";
        foreach ($plan as $id => $p) {
            if ($p['principal'] === null) {
                $md .= "| {$id} | {$p['marca_original']} {$p['nombre_original']} | ".implode(', ', array_column($p['pendientes'], 'texto'))." |\n";
            }
        }
        $md .= "\n## Modelos que no se pudieron identificar con certeza\n\n| ID | Nombre original | Modelo dudoso | Candidatos | Motivo |\n|---|---|---|---|---|\n";
        foreach ($pendientes as $x) {
            $md .= "| {$x[0]} | {$x[1]} {$x[2]} | {$x[3]} | ".($x[4] ?: '—').' | '.str_replace('|', '/', $x[5])." |\n";
        }
        Storage::put("{$carpeta}/informe-reestructuracion.md", $md);
    }
}
