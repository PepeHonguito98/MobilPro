<?php

namespace App\Console\Commands;

use App\Support\Catalogo\Csv;
use App\Support\Inventario\RevisorCompatibilidades;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Revisa la propuesta de compatibilidades (migracion/propuesta-compatibilidades.csv)
 * contra el catálogo de dispositivos y genera, en storage/app/private/migracion/:
 *
 * - propuesta-compatibilidades-revisada.csv  las 489 filas con estado auto / revision_manual /
 *                                             no_identificado y los ids de dispositivos del catálogo
 * - pendientes-revision-manual.csv           un renglón por modelo que necesita una persona
 * - compatibilidades-adicionales.csv         cada referencia de "compatibles_texto" clasificada
 * - proveedores-detectados.csv               GX, GOLD EDITION, ITECNICO, CROWN en los nombres
 * - dispositivos-nuevos-necesarios.csv       nombres completos que el catálogo no tiene
 * - informe-revision-compatibilidades.md     resumen
 *
 * SOLO LEE la base (se comprueba: cualquier escritura hace fallar el comando).
 * No aplica nada: para eso está inventario:aplicar-compatibilidades, que se
 * ejecuta aparte y solo con autorización. El CSV original no se modifica.
 *
 * Estados de cada artículo:
 * - auto             todos sus modelos llevan a UN dispositivo del catálogo (marca real incluida);
 * - revision_manual  algún modelo es ambiguo o no existe en el catálogo;
 * - no_identificado  ningún modelo se pudo identificar (texto incompleto o sin número).
 */
#[Signature('inventario:revisar-compatibilidades {archivo=migracion/propuesta-compatibilidades.csv : Ruta dentro de storage/app/private}')]
#[Description('Revisa la propuesta de compatibilidades contra el catálogo y genera los archivos de revisión (no modifica la base)')]
class RevisarCompatibilidadesCommand extends Command
{
    public const CARPETA = 'migracion';

    /** Columnas del CSV revisado. Las originales se conservan; se agregan las de la revisión. */
    public const COLUMNAS = [
        'articulo_id', 'marca', 'modelo_original', 'dispositivos_propuestos', 'dispositivo_ids',
        'dispositivos_catalogo', 'adicionales_ids', 'con_marco', 'color', 'calidad', 'proveedor_detectado',
        'compatibles_texto', 'notas_revision', 'estado', 'estado_original', 'motivo', 'detalle_revision',
    ];

    public function handle(): int
    {
        $archivo = $this->argument('archivo');
        if (! Storage::exists($archivo)) {
            $this->error("No existe {$archivo}");

            return self::FAILURE;
        }

        // Garantía de solo lectura: se anota cualquier consulta que no sea SELECT.
        $escrituras = [];
        DB::listen(function ($q) use (&$escrituras) {
            if (! preg_match('/^\s*(select|with|pragma|show)\b/i', $q->sql)) {
                $escrituras[] = $q->sql;
            }
        });

        $filas = Csv::leer($archivo);
        $revisor = new RevisorCompatibilidades;

        $revisadas = $pendientes = $adicionales = $proveedores = $nuevos = [];
        foreach ($filas as $f) {
            [$fila, $pend, $adic, $nuevosFila] = $this->revisarFila($f, $revisor);
            $revisadas[] = $fila;
            array_push($pendientes, ...$pend);
            array_push($adicionales, ...$adic);
            array_push($nuevos, ...$nuevosFila);

            foreach (RevisorCompatibilidades::proveedoresEn($f['modelo_original']) as [$nombre, $motivo, $confianza]) {
                $proveedores[] = [$f['articulo_id'], $f['modelo_original'], $nombre, $motivo, $confianza];
            }
        }

        if ($escrituras !== []) {
            $this->error('Se detectaron escrituras en la base: '.implode(' | ', $escrituras));

            return self::FAILURE;
        }

        $c = self::CARPETA;
        Csv::escribir("{$c}/propuesta-compatibilidades-revisada.csv", self::COLUMNAS, $revisadas);
        Csv::escribir("{$c}/pendientes-revision-manual.csv",
            ['articulo_id', 'marca', 'modelo_original', 'estado_articulo', 'modelo', 'marca_buscada', 'resultado', 'candidatos', 'motivo'], $pendientes);
        Csv::escribir("{$c}/compatibilidades-adicionales.csv",
            ['articulo_id', 'marca', 'modelo_original', 'compatibles_texto', 'referencia', 'tipo', 'dispositivo_id', 'dispositivo', 'decision', 'motivo'], $adicionales);
        Csv::escribir("{$c}/proveedores-detectados.csv",
            ['articulo_id', 'nombre_original', 'proveedor_detectado', 'motivo', 'confianza'], $proveedores);
        $nuevos = collect($nuevos)->groupBy(fn ($n) => $n[0].'|'.$n[1])
            ->map(fn ($g) => [$g[0][0], $g[0][1], $g->pluck(2)->unique()->implode(', '), $g[0][3]])->values()->all();
        Csv::escribir("{$c}/dispositivos-nuevos-necesarios.csv", ['marca', 'modelo', 'articulos', 'origen'], $nuevos);

        Storage::put("{$c}/informe-revision-compatibilidades.md",
            $this->informe($filas, $revisadas, $pendientes, $adicionales, $proveedores, $nuevos));

        $porEstado = collect($revisadas)->countBy(fn ($r) => $r[array_search('estado', self::COLUMNAS, true)]);
        $this->table(['Estado', 'Artículos'], $porEstado->map(fn ($n, $e) => [$e, $n])->values()->all());
        $this->info('Revisión generada en storage/app/private/'.$c.'/ — no se modificó la base de datos.');

        return self::SUCCESS;
    }

    /** @return array{0: array, 1: list<array>, 2: list<array>, 3: list<array>} */
    private function revisarFila(array $f, RevisorCompatibilidades $revisor): array
    {
        $id = $f['articulo_id'];
        $modelos = array_values(array_filter(array_map('trim', explode('|', $f['dispositivos_propuestos']))));
        $revisados = $revisor->revisarModelos($modelos, $f['marca']);
        $resueltos = fn ($r) => in_array($r['estado'], ['unico', 'codigo'], true);

        $ids = [];
        $nombres = [];
        $detalle = [];
        $pendientes = [];
        $nuevos = [];
        foreach ($revisados as $r) {
            if ($resueltos($r)) {
                $d = $r['dispositivos'][0];
                $ids[$d['id']] = true;
                $nombres[$d['id']] = "{$d['marca']} {$d['modelo']}";
                $detalle[] = "{$r['texto']} → {$d['marca']} {$d['modelo']} #{$d['id']}";
            } else {
                $detalle[] = "{$r['texto']} → {$r['estado']}";
                $pendientes[] = [$id, $f['marca'], $f['modelo_original'], '', $r['texto'], $r['marca'], $r['estado'],
                    implode(', ', array_map(fn ($d) => "{$d['marca']} {$d['modelo']} #{$d['id']}", $r['dispositivos'])),
                    $r['motivo'].' (probado: '.implode(' / ', $r['probados']).')'];
                if ($r['estado'] === 'nuevo') {
                    $nuevos[] = [$r['marca'], end($r['probados']), $id, 'modelo del artículo'];
                }
            }
        }

        // Estado del artículo.
        $todos = $revisados !== [] && collect($revisados)->every($resueltos);
        $ninguno = collect($revisados)->every(fn ($r) => $r['estado'] === 'insuficiente');
        $estado = $todos ? 'auto' : ($ninguno ? 'no_identificado' : 'revision_manual');
        $motivo = match ($estado) {
            'auto' => 'todos los modelos coinciden con un único dispositivo del catálogo',
            'no_identificado' => 'ningún modelo se pudo identificar con la información disponible',
            default => 'hay modelos ambiguos o que no existen en el catálogo',
        };
        foreach ($pendientes as &$p) {
            $p[3] = $estado;
        }
        unset($p);

        // Compatibles adicionales (texto "Compatibles: ..." de la descripción original).
        $adicionales = [];
        $adicionalesIds = [];
        $referencias = array_values(array_filter(array_map('trim', preg_split('/[;,]/', $f['compatibles_texto']))));
        foreach ($referencias as $ref) {
            $r = $revisor->resolver($ref, $f['marca'], $modelos[0] ?? null);
            $d = $r['dispositivos'][0] ?? null;
            [$tipo, $decision] = match (true) {
                $resueltos($r) && isset($ids[$d['id']]) => ['ya_incluido', 'no_incorporada'],
                $r['estado'] === 'codigo' => ['codigo_tecnico', 'incorporada'],
                $r['estado'] === 'unico' => ['modelo_comercial', 'incorporada'],
                $r['estado'] === 'ambiguo' => ['referencia_ambigua', 'revision_manual'],
                $r['estado'] === 'nuevo' => ['no_en_catalogo', 'revision_manual'],
                default => ['texto_descriptivo', 'no_incorporada'],
            };
            if ($decision === 'incorporada') {
                $adicionalesIds[$d['id']] = true;
                $nombres[$d['id']] = "{$d['marca']} {$d['modelo']}";
            }
            if ($r['estado'] === 'nuevo') {
                $nuevos[] = [$r['marca'], end($r['probados']), $id, 'compatibles_texto'];
            }
            $adicionales[] = [$id, $f['marca'], $f['modelo_original'], $f['compatibles_texto'], $ref, $tipo,
                $d && $resueltos($r) ? $d['id'] : '', $d && $resueltos($r) ? "{$d['marca']} {$d['modelo']}" : '',
                $decision, $r['motivo'].($r['estado'] === 'ambiguo' ? '' : '')];
        }
        $pendientesAdic = collect($adicionales)->where(8, 'revision_manual')->count();

        // Proveedores con confianza alta (se suman a los ya detectados; los de baja solo van al reporte).
        $prov = collect(explode(',', $f['proveedor_detectado']))->map(fn ($p) => trim($p))->filter()
            ->merge(collect(RevisorCompatibilidades::proveedoresEn($f['modelo_original']))->where(2, 'alta')->pluck(0))
            ->unique()->implode(', ');

        $todosIds = array_keys($ids + $adicionalesIds);
        $notas = array_filter([$f['notas_revision'], $pendientesAdic > 0 ? "{$pendientesAdic} compatibles adicionales por revisar" : null]);

        $fila = [
            $id, $f['marca'], $f['modelo_original'], $f['dispositivos_propuestos'],
            implode('|', $todosIds),
            implode(' | ', array_map(fn ($i) => $nombres[$i], $todosIds)),
            implode('|', array_keys($adicionalesIds)),
            $f['con_marco'], $f['color'], $f['calidad'], $prov,
            $f['compatibles_texto'], implode(' | ', $notas),
            $estado, $f['estado'], $motivo, implode(' ; ', $detalle),
        ];

        return [$fila, $pendientes, $adicionales, $nuevos];
    }

    private function informe(array $originales, array $revisadas, array $pendientes, array $adicionales, array $proveedores, array $nuevos): string
    {
        $idx = array_flip(self::COLUMNAS);
        $col = fn ($fila, $c) => $fila[$idx[$c]];
        $porEstado = collect($revisadas)->countBy(fn ($r) => $col($r, 'estado'));
        $cambios = collect($revisadas)->countBy(fn ($r) => $col($r, 'estado_original').' → '.$col($r, 'estado'))->sortKeys();
        $pendOrig = collect($revisadas)->filter(fn ($r) => $col($r, 'estado_original') === 'pendiente');
        $tipos = collect($adicionales)->countBy(5)->sortKeys();
        $entreMarcas = collect($revisadas)->filter(function ($r) use ($col) {
            $marcaArt = $col($r, 'marca') === 'IPHONE' ? 'APPLE' : $col($r, 'marca');
            foreach (explode(' | ', $col($r, 'dispositivos_catalogo')) as $n) {
                if ($n !== '' && ! str_starts_with($n, $marcaArt.' ')) {
                    return true;
                }
            }

            return false;
        });

        $md = "# Revisión de la propuesta de compatibilidades\n\n";
        $md .= 'Generado el '.now()->format('d/m/Y H:i')." con `php artisan inventario:revisar-compatibilidades`.\n";
        $md .= "Solo lectura: **no se modificó la base de datos ni se aplicó ninguna compatibilidad**. El CSV original queda intacto.\n\n";

        $md .= "## Resumen\n\n| Dato | Cantidad |\n|---|---|\n";
        $md .= '| Artículos revisados | '.count($revisadas)." |\n";
        foreach (['auto', 'revision_manual', 'no_identificado'] as $e) {
            $md .= "| `{$e}` | ".($porEstado[$e] ?? 0)." |\n";
        }
        $md .= '| Modelos por revisar (renglones de pendientes-revision-manual.csv) | '.count($pendientes)." |\n";
        $md .= '| Referencias de compatibles_texto analizadas | '.count($adicionales).' (en '.collect($originales)->filter(fn ($f) => $f['compatibles_texto'] !== '')->count()." artículos) |\n";
        $md .= '| Compatibilidades adicionales incorporadas | '.collect($adicionales)->where(8, 'incorporada')->count()." |\n";
        $md .= '| Proveedores detectados (alta / baja) | '.collect($proveedores)->where(4, 'alta')->count().' / '.collect($proveedores)->where(4, 'baja')->count()." |\n";
        $md .= '| Dispositivos nuevos eventualmente necesarios | '.count($nuevos)." |\n";
        $md .= '| Artículos con dispositivos de otra marca | '.$entreMarcas->count()." |\n\n";

        $md .= "## Cambios de estado (original → revisado)\n\n| Cambio | Artículos |\n|---|---|\n";
        foreach ($cambios as $k => $n) {
            $md .= "| {$k} | {$n} |\n";
        }

        $md .= "\n## Los 50 pendientes originales, uno por uno\n\n| ID | Nombre original | Estado | Resultado |\n|---|---|---|---|\n";
        foreach ($pendOrig as $r) {
            $md .= '| '.$col($r, 'articulo_id').' | '.$col($r, 'modelo_original').' | `'.$col($r, 'estado').'` | '.str_replace('|', '/', $col($r, 'detalle_revision'))." |\n";
        }

        $md .= "\n## Artículos con dispositivos de otra marca\n\nCada dispositivo queda en su marca real (ej. POCO M2 en POCO, no en REDMI).\n\n| ID | Marca | Nombre original | Dispositivos del catálogo | Estado |\n|---|---|---|---|---|\n";
        foreach ($entreMarcas as $r) {
            $md .= '| '.$col($r, 'articulo_id').' | '.$col($r, 'marca').' | '.$col($r, 'modelo_original').' | '.str_replace(' | ', ', ', $col($r, 'dispositivos_catalogo')).' | `'.$col($r, 'estado')."` |\n";
        }

        $md .= "\n## compatibles_texto (referencias adicionales)\n\n| Tipo | Cantidad |\n|---|---|\n";
        foreach ($tipos as $t => $n) {
            $md .= "| {$t} | {$n} |\n";
        }
        $md .= "\nSolo se incorporan (`incorporada`) las referencias que llevan a UN dispositivo del catálogo por nombre o código técnico. Las ambiguas o que no existen en el catálogo quedan en `revision_manual`. El texto original se conserva en la columna `compatibles_texto`.\n";

        $md .= "\n## Proveedores\n\nGX, GOLD EDITION, ITECNICO y CROWN se tratan como proveedores: se quitan del nombre antes de buscar el modelo y nunca se toman como dispositivo ni como calidad. Detalle en `proveedores-detectados.csv`. No se creó ninguna relación artículo–proveedor.\n\n| Proveedor | Confianza | Artículos |\n|---|---|---|\n";
        foreach (collect($proveedores)->groupBy(fn ($p) => $p[2].'|'.$p[4]) as $k => $g) {
            [$p, $conf] = explode('|', $k);
            $md .= "| {$p} | {$conf} | ".$g->count()." |\n";
        }

        $md .= "\n## Dispositivos nuevos eventualmente necesarios\n\nNombres completos que no existen en el catálogo. **No se crearon**: quedan en `dispositivos-nuevos-necesarios.csv` para decidir.\n\n| Marca | Modelo | Artículos | Origen |\n|---|---|---|---|\n";
        foreach ($nuevos as $n) {
            $md .= "| {$n[0]} | {$n[1]} | {$n[2]} | {$n[3]} |\n";
        }

        $md .= "\n## Cómo leer los archivos\n\n";
        $md .= "- `propuesta-compatibilidades-revisada.csv`: columnas originales + `dispositivo_ids` (ids del catálogo, separados por `|`), `dispositivos_catalogo` (marca y modelo reales), `adicionales_ids` (los que salen de compatibles_texto), `estado` revisado, `estado_original` y `detalle_revision` (qué dispositivo se eligió para cada modelo).\n";
        $md .= "- `pendientes-revision-manual.csv`: un renglón por cada modelo que necesita una persona, con los candidatos del catálogo.\n";
        $md .= "- Para aplicar más adelante (con autorización): `php artisan inventario:aplicar-compatibilidades migracion/propuesta-compatibilidades-revisada.csv --dry-run`. Con este archivo usa los `dispositivo_ids` y no crea dispositivos.\n";

        return $md;
    }
}
