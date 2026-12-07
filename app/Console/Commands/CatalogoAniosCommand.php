<?php

namespace App\Console\Commands;

use App\Support\Catalogo\AuditoriaCatalogo;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\ParserWikipediaIphone;
use App\Support\Catalogo\PlanificadorAnios;
use App\Support\Catalogo\VerificadorRespaldo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Completa el AÑO DE LANZAMIENTO de los dispositivos del catálogo.
 *
 * Usa los originales ya descargados (catalogo:descargar y catalogo:descargar-anios),
 * verificando antes su SHA-256. La lógica de asociación está en PlanificadorAnios.
 *
 * --dry-run  calcula todo, comprueba que solo hubo SELECT y deja los reportes en
 *            catalogo-dispositivos/anios/ (propuesta, conflictos, resumen).
 * real       exige --confirmar, la migración del año y un --respaldo=RUTA verificable.
 *            Escribe SOLO anio_lanzamiento, anio_fuente y anio_verificado_at, en una
 *            transacción, con auditoría antes y después (AuditoriaCatalogo): si cambió
 *            cualquier otra cosa (artículos, compatibilidades, proveedores, códigos,
 *            resto del dispositivo) se deshace todo.
 *
 * Es idempotente: ejecutarlo de nuevo con las mismas fuentes deja los mismos años.
 */
#[Signature('catalogo:anios
    {--dry-run : Simular sin escribir en la base de datos}
    {--confirmar : Necesario para guardar los años}
    {--respaldo= : Archivo pg_dump (-Fc) hecho justo antes}')]
#[Description('Completa el año de lanzamiento de los dispositivos (fuentes: Wikipedia); usar primero --dry-run')]
class CatalogoAniosCommand extends Command
{
    public const CARPETA = 'catalogo-dispositivos/anios';

    public function handle(VerificadorRespaldo $verificador): int
    {
        if (! Schema::hasColumn('dispositivos', 'anio_lanzamiento')) {
            $this->error('Falta la migración 2026_12_03_130000_add_anio_lanzamiento_to_dispositivos.');

            return self::FAILURE;
        }

        // 1) Fuentes: deben existir y coincidir con el SHA-256 registrado al descargarlas.
        $registroRuta = CatalogoDescargarCommand::CARPETA.'/checksums.json';
        $registro = Storage::exists($registroRuta) ? json_decode(Storage::get($registroRuta), true) : [];
        foreach (['wikipedia_iphone', 'wikipedia_infobox'] as $fuente) {
            $r = $registro[$fuente] ?? null;
            if ($r === null || ! Storage::exists($r['archivo'])) {
                $this->error("Falta la fuente {$fuente}. Ejecutá catalogo:descargar y catalogo:descargar-anios.");

                return self::FAILURE;
            }
            if (hash('sha256', Storage::get($r['archivo'])) !== $r['sha256']) {
                $this->error("El archivo de {$fuente} no coincide con su SHA-256 registrado.");

                return self::FAILURE;
            }
        }

        // 2) Evidencias de las dos fuentes.
        $planificador = new PlanificadorAnios;

        $iphone = json_decode(Storage::get($registro['wikipedia_iphone']['archivo']), true)['parse'];
        $lanzamientos = ParserWikipediaIphone::lanzamientos($iphone['wikitext']);
        foreach ($lanzamientos['avisos'] as $aviso) {
            $this->warn('iPhone: '.$aviso);
        }
        $planificador->agregarIphone($lanzamientos['lanzamientos'], (int) $iphone['revid']);
        $planificador->agregarFichas(json_decode(Storage::get($registro['wikipedia_infobox']['archivo']), true));

        return $this->option('dry-run')
            ? $this->simular($planificador)
            : $this->guardar($planificador, $verificador);
    }

    /** --dry-run: calcula y guarda reportes; falla si detecta cualquier escritura en la base. */
    private function simular(PlanificadorAnios $planificador): int
    {
        $antes = AuditoriaCatalogo::instantanea();
        $escrituras = [];
        DB::listen(function ($q) use (&$escrituras) {
            if (! preg_match('/^\s*(select|with|pragma|show)\b/i', $q->sql)) {
                $escrituras[] = $q->sql;
            }
        });

        $plan = $planificador->planificar();

        if ($escrituras !== [] || AuditoriaCatalogo::diferencias($antes, AuditoriaCatalogo::instantanea()) !== []) {
            $this->error('La simulación detectó escrituras en la base: '.implode(' | ', $escrituras));

            return self::FAILURE;
        }

        $this->guardarReportes($plan, $planificador);
        $this->mostrarResumen($plan);
        $this->line('Simulación — no se escribió nada en la base de datos.');

        return self::SUCCESS;
    }

    /** Escritura real, con todos los controles. */
    private function guardar(PlanificadorAnios $planificador, VerificadorRespaldo $verificador): int
    {
        if (! $this->option('confirmar')) {
            $this->error('Para guardar los años hace falta --confirmar (y antes revisar --dry-run).');

            return self::FAILURE;
        }
        if (($problemas = $verificador->verificar($this->option('respaldo'))) !== []) {
            array_map(fn ($p) => $this->error($p), $problemas);

            return self::FAILURE;
        }

        $plan = $planificador->planificar();
        $antes = AuditoriaCatalogo::instantanea();
        Storage::put(self::CARPETA.'/auditoria-antes.json', json_encode($antes, JSON_PRETTY_PRINT));

        $verificado = now();
        try {
            DB::transaction(function () use ($plan, $antes, $verificado) {
                foreach ($plan['dispositivos'] as $d) {
                    // Solo las tres columnas del año; anio_verificado_at también para los "Unknown"
                    // (se buscó y no había dato confiable).
                    DB::table('dispositivos')->where('id', $d['id'])->update([
                        'anio_lanzamiento' => $d['anio'],
                        'anio_fuente' => $d['fuente'],
                        'anio_verificado_at' => $verificado,
                    ]);
                }

                $diferencias = AuditoriaCatalogo::diferencias($antes, AuditoriaCatalogo::instantanea());
                if ($diferencias !== []) {
                    throw new RuntimeException('La auditoría detectó cambios fuera del año: '.implode(' | ', $diferencias));
                }
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage().' — no se guardó nada.');

            return self::FAILURE;
        }

        Storage::put(self::CARPETA.'/auditoria-despues.json', json_encode(AuditoriaCatalogo::instantanea(), JSON_PRETTY_PRINT));
        $this->guardarReportes($plan, $planificador);
        $this->mostrarResumen($plan);
        $this->info('Años guardados. Auditoría: sin cambios fuera de las columnas de año.');

        return self::SUCCESS;
    }

    /** Reportes en catalogo-dispositivos/anios/: propuesta completa, conflictos, sin coincidencia y resumen. */
    private function guardarReportes(array $plan, PlanificadorAnios $planificador): void
    {
        $c = self::CARPETA;
        $columnas = ['id', 'marca', 'modelo', 'anio', 'estado', 'fuente', 'detalle'];

        Csv::escribir("{$c}/propuesta-anios.csv", $columnas, $plan['dispositivos']);
        Csv::escribir("{$c}/conflictos.csv", $columnas, array_filter($plan['dispositivos'], fn ($d) => $d['estado'] === PlanificadorAnios::CONFLICTO));
        Csv::escribir("{$c}/fuente-sin-dispositivo.csv", ['clave', 'nombre', 'anio', 'fuente'], $planificador->sinCoincidencia);

        Storage::put("{$c}/resumen.json", json_encode([
            'fecha' => now()->toIso8601String(),
            'totales' => $plan['totales'],
            'por_anio' => $this->distribucion($plan, fn ($d) => $d['anio'] ?? 'Unknown'),
            'por_marca' => $this->porMarca($plan),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function mostrarResumen(array $plan): void
    {
        $this->table(['Estado', 'Dispositivos'], collect($plan['totales'])->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->table(['Marca', 'Con año', 'Unknown'], collect($this->porMarca($plan))
            ->map(fn ($v, $k) => [$k, $v['con_anio'], $v['unknown']])->values()->all());
    }

    /** @return array<string|int, int> */
    private function distribucion(array $plan, callable $clave): array
    {
        $r = collect($plan['dispositivos'])->countBy($clave)->all();
        krsort($r);

        return $r;
    }

    /** @return array<string, array{con_anio: int, unknown: int}> */
    private function porMarca(array $plan): array
    {
        return collect($plan['dispositivos'])->groupBy('marca')->sortKeys()
            ->map(fn ($g) => ['con_anio' => $g->whereNotNull('anio')->count(), 'unknown' => $g->whereNull('anio')->count()])
            ->all();
    }
}
