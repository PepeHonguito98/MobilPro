<?php

namespace App\Console\Commands;

use App\Support\Catalogo\Csv;
use App\Support\Catalogo\ImportadorCatalogo;
use App\Support\Catalogo\PlanificadorImportacion;
use App\Support\Catalogo\VerificadorRespaldo;
use App\Support\Inventario\IntegridadInventario;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Importa el catálogo (catalogo-modelos.csv + catalogo-codigos.csv) a marcas,
 * dispositivos y dispositivo_codigos.
 *
 * --dry-run: calcula y reporta todo SIN escribir en la base (se controla que
 *            solo se ejecuten SELECT). Deja el detalle en catalogo-dispositivos/simulacion/.
 * Real:      exige --confirmar, la migración de trazabilidad aplicada y un
 *            --respaldo=RUTA de pg_dump reciente y verificable.
 */
#[Signature('catalogo:importar
    {--dry-run : Simular sin escribir en la base de datos}
    {--confirmar : Necesario para la importación real}
    {--respaldo= : Archivo pg_dump (-Fc) hecho justo antes de importar}')]
#[Description('Importa el catálogo de dispositivos (solo modelos y códigos "ok"); usar primero --dry-run')]
class CatalogoImportarCommand extends Command
{
    public const SIMULACION = 'catalogo-dispositivos/simulacion';

    public function handle(VerificadorRespaldo $verificador, ImportadorCatalogo $importador): int
    {
        $c = CatalogoNormalizarCommand::CARPETA;
        $registroRuta = CatalogoDescargarCommand::CARPETA.'/checksums.json';
        foreach (["{$c}/catalogo-modelos.csv", "{$c}/catalogo-codigos.csv", $registroRuta] as $ruta) {
            if (! Storage::exists($ruta)) {
                $this->error("Falta {$ruta}. Ejecutá catalogo:descargar y catalogo:normalizar.");

                return self::FAILURE;
            }
        }

        // Trazabilidad: qué original se usó (sha256 del CSV de Google / revid de Wikipedia)
        // y el sha256 de los dos CSV del catálogo que se van a importar.
        $fuentes = json_decode(Storage::get($registroRuta), true);
        $referencias = [
            'google_play' => isset($fuentes['google_play']['sha256']) ? 'sha256:'.$fuentes['google_play']['sha256'] : null,
            'wikipedia' => isset($fuentes['wikipedia_iphone']['revid']) ? 'revid:'.$fuentes['wikipedia_iphone']['revid'] : null,
        ];
        $meta = [
            'fuentes' => $fuentes,
            'sha256_modelos' => hash('sha256', Storage::get("{$c}/catalogo-modelos.csv")),
            'sha256_codigos' => hash('sha256', Storage::get("{$c}/catalogo-codigos.csv")),
        ];

        $planificador = new PlanificadorImportacion(
            Csv::leer("{$c}/catalogo-modelos.csv"),
            Csv::leer("{$c}/catalogo-codigos.csv"),
            $referencias,
        );

        return $this->option('dry-run')
            ? $this->simular($planificador, $meta)
            : $this->importar($planificador, $meta, $verificador, $importador);
    }

    /** --dry-run: calcula el plan, comprueba que no se escribió nada y guarda los reportes. */
    private function simular(PlanificadorImportacion $planificador, array $meta): int
    {
        $huella = IntegridadInventario::huella();
        $conteos = $this->conteos();

        // Toda consulta debe ser de lectura; si aparece otra cosa, la simulación falla.
        $escrituras = [];
        DB::listen(function ($q) use (&$escrituras) {
            if (! preg_match('/^\s*(select|with|pragma|show)\b/i', $q->sql)) {
                $escrituras[] = $q->sql;
            }
        });

        $plan = $planificador->planificar();

        if ($escrituras !== [] || IntegridadInventario::huella() !== $huella || $this->conteos() !== $conteos) {
            $this->error('La simulación detectó escrituras o cambios en la base. Revisar: '.implode(' | ', $escrituras));

            return self::FAILURE;
        }

        $this->guardarReportes($plan, $meta);

        $this->line('Simulación — no se escribió nada en la base de datos.');
        $this->line('Migración de trazabilidad aplicada: '.($plan['migracion_aplicada'] ? 'sí' : 'NO (pendiente de autorización)'));
        $this->table(['Concepto', 'Cantidad'], collect($plan['totales'])->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->table(['Marca', 'Acción', 'Modelos a crear', 'Códigos a crear'], collect($plan['marcas'])->map(fn ($m, $marca) => [
            $marca,
            $m['accion'],
            collect($plan['modelos_crear'])->where('marca', $marca)->count(),
            collect($plan['codigos_crear'])->where('marca', $marca)->count(),
        ])->values()->all());
        $this->info('Detalle en storage/app/private/'.self::SIMULACION.'/');
        $this->line("Inventario sin cambios: {$huella['total']} artículos, huella {$huella['hash']}");

        return self::SUCCESS;
    }

    /** Importación real: primero todos los controles de seguridad, después ImportadorCatalogo. */
    private function importar(PlanificadorImportacion $planificador, array $meta, VerificadorRespaldo $verificador, ImportadorCatalogo $importador): int
    {
        if (! $this->option('confirmar')) {
            $this->error('La importación real requiere --confirmar (y antes, revisar la simulación con --dry-run).');

            return self::FAILURE;
        }
        if (! PlanificadorImportacion::migracionAplicada()) {
            $this->error('Falta aplicar la migración de trazabilidad (2026_12_03_120000).');

            return self::FAILURE;
        }
        $problemas = $verificador->verificar($this->option('respaldo'));
        if ($problemas !== []) {
            foreach ($problemas as $p) {
                $this->error($p);
            }

            return self::FAILURE;
        }

        $plan = $planificador->planificar();
        $id = $importador->ejecutar($plan, $meta + [
            'respaldo' => $this->option('respaldo'),
            'ejecutado_por' => get_current_user() ?: null,
        ]);

        $this->table(['Concepto', 'Cantidad'], collect($plan['totales'])->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info("Importación #{$id} completa. Para deshacerla: php artisan catalogo:revertir {$id} --dry-run");

        return self::SUCCESS;
    }

    /**
     * Cantidad de filas de las tablas que la simulación no debe modificar.
     *
     * @return array<string, int>
     */
    private function conteos(): array
    {
        return collect(['articulos_inventario', 'articulo_dispositivo', 'marcas', 'dispositivos', 'dispositivo_codigos'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    /** Guarda el plan completo en catalogo-dispositivos/simulacion/ (resumen.json + un CSV por categoría). */
    private function guardarReportes(array $plan, array $meta): void
    {
        $s = self::SIMULACION;

        Storage::put("{$s}/resumen.json", json_encode([
            'fecha' => now()->toIso8601String(),
            'migracion_aplicada' => $plan['migracion_aplicada'],
            'totales' => $plan['totales'],
            'marcas' => $plan['marcas'],
        ] + $meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        Csv::escribir("{$s}/modelos-crear.csv", ['marca', 'modelo', 'clave', 'fuente', 'fuente_ref', 'fecha_fuente'], $plan['modelos_crear']);
        Csv::escribir("{$s}/modelos-actualizar.csv", ['dispositivo_id', 'marca', 'modelo', 'cambios', 'nota'],
            array_map(fn ($u) => [...$u, 'cambios' => json_encode($u['cambios'], JSON_UNESCAPED_SLASHES)], $plan['modelos_actualizar']));
        Csv::escribir("{$s}/codigos-crear.csv", ['marca', 'clave', 'codigo', 'region', 'fuente', 'fuente_ref', 'fecha_fuente'], $plan['codigos_crear']);
        Csv::escribir("{$s}/duplicados.csv", ['tipo', 'marca', 'valor', 'detalle'], $plan['duplicados']);
        Csv::escribir("{$s}/omitidos.csv", ['tipo', 'marca', 'valor', 'motivo'], $plan['omitidos']);
        Csv::escribir("{$s}/conflictos.csv", ['tipo', 'marca', 'valor', 'detalle'], $plan['conflictos']);
        Csv::escribir("{$s}/asociaciones.csv", ['dispositivo_id', 'marca', 'modelo_existente', 'modelo_catalogo', 'clave', 'codigos_sugeridos', 'motivo'],
            array_map(fn ($a) => [...$a, 'codigos_sugeridos' => implode(' ', $a['codigos_sugeridos'])], $plan['asociaciones']));
    }
}
