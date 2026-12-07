<?php

namespace App\Support\Catalogo;

use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Ejecuta un plan de PlanificadorImportacion en UNA transacción.
 * Si algo falla, o si cambian los artículos o las compatibilidades, se revierte todo.
 *
 * Escribe solo en: catalogo_importaciones, marcas, dispositivos, dispositivo_codigos.
 * Nunca en articulos_inventario ni articulo_dispositivo.
 */
class ImportadorCatalogo
{
    public const LOTE = 500;

    /** @param  array{fuentes: array, sha256_modelos: string, sha256_codigos: string, respaldo: ?string, ejecutado_por: ?string}  $meta */
    public function ejecutar(array $plan, array $meta): int
    {
        if (! $plan['migracion_aplicada']) {
            throw new RuntimeException('La migración de trazabilidad no está aplicada.');
        }

        $huellaAntes = IntegridadInventario::huella();
        $compatibilidadesAntes = DB::table('articulo_dispositivo')->count();

        return DB::transaction(function () use ($plan, $meta, $huellaAntes, $compatibilidadesAntes) {
            $ahora = now();

            $importacionId = DB::table('catalogo_importaciones')->insertGetId([
                'estado' => 'en_curso',
                'fuentes' => json_encode($meta['fuentes'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'sha256_modelos' => $meta['sha256_modelos'],
                'sha256_codigos' => $meta['sha256_codigos'],
                'respaldo' => $meta['respaldo'],
                'ejecutado_por' => $meta['ejecutado_por'],
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);

            // Marcas
            $marcaId = [];
            foreach ($plan['marcas'] as $nombre => $m) {
                if ($m['accion'] === 'existente') {
                    $marcaId[$nombre] = $m['id'];
                } elseif ($m['accion'] === 'crear') {
                    $marcaId[$nombre] = DB::table('marcas')->insertGetId([
                        'nombre' => $nombre, 'importacion_id' => $importacionId,
                        'created_at' => $ahora, 'updated_at' => $ahora,
                    ]);
                }
            }

            // Dispositivos nuevos
            foreach (array_chunk($plan['modelos_crear'], self::LOTE) as $lote) {
                DB::table('dispositivos')->insert(array_map(fn ($m) => [
                    'marca_id' => $marcaId[$m['marca']],
                    'modelo' => $m['modelo'],
                    'clave' => $m['clave'],
                    // Recién importado: ningún módulo lo usa todavía → inactivo (ver Dispositivo::booted).
                    'activo' => false,
                    'fuente' => $m['fuente'],
                    'fuente_ref' => $m['fuente_ref'],
                    'fecha_fuente' => $m['fecha_fuente'],
                    'importacion_id' => $importacionId,
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ], $lote));
            }

            // Dispositivos ya importados antes: solo trazabilidad (nunca el modelo).
            $anteriores = [];
            foreach ($plan['modelos_actualizar'] as $u) {
                $anteriores[] = (array) DB::table('dispositivos')->where('id', $u['dispositivo_id'])
                    ->first(['id', 'fuente', 'fuente_ref', 'fecha_fuente']);
                DB::table('dispositivos')->where('id', $u['dispositivo_id'])
                    ->update($u['cambios'] + ['updated_at' => $ahora]);
            }

            // Códigos: se resuelve el dispositivo por (marca_id, clave).
            $idPorClave = [];
            foreach (DB::table('dispositivos')->whereNotNull('clave')->get(['id', 'marca_id', 'clave']) as $d) {
                $idPorClave[$d->marca_id.'|'.$d->clave] = $d->id;
            }
            foreach (array_chunk($plan['codigos_crear'], self::LOTE) as $lote) {
                DB::table('dispositivo_codigos')->insert(array_map(function ($c) use ($marcaId, $idPorClave, $importacionId, $ahora) {
                    $id = $idPorClave[$marcaId[$c['marca']].'|'.$c['clave']] ?? throw new RuntimeException("Sin dispositivo para el código {$c['codigo']}");

                    return [
                        'dispositivo_id' => $id, 'codigo' => $c['codigo'], 'tipo' => 'tecnico',
                        'region' => $c['region'], 'fuente' => $c['fuente'], 'fuente_ref' => $c['fuente_ref'],
                        'fecha_fuente' => $c['fecha_fuente'], 'importacion_id' => $importacionId,
                        'created_at' => $ahora, 'updated_at' => $ahora,
                    ];
                }, $lote));
            }

            // Controles finales: si fallan, la excepción revierte la transacción completa.
            if (IntegridadInventario::huella() !== $huellaAntes) {
                throw new RuntimeException('Cambió la huella de los artículos: importación cancelada.');
            }
            if (DB::table('articulo_dispositivo')->count() !== $compatibilidadesAntes) {
                throw new RuntimeException('Cambiaron las compatibilidades: importación cancelada.');
            }

            DB::table('catalogo_importaciones')->where('id', $importacionId)->update([
                'estado' => 'completa',
                'totales' => json_encode($plan['totales']),
                'detalle' => json_encode(['actualizados_antes' => $anteriores]),
                'updated_at' => now(),
            ]);

            return $importacionId;
        });
    }
}
