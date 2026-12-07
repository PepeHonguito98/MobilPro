<?php

namespace App\Support\Catalogo;

use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Deshace una importación del catálogo borrando SOLO lo que ella creó.
 *
 * - Un dispositivo importado que ya tiene compatibilidades (articulo_dispositivo)
 *   o códigos de otro origen NO se borra: se conserva con sus códigos y se informa.
 * - Lo que la importación actualizó vuelve a sus valores anteriores.
 * - Las marcas creadas se borran solo si quedan sin dispositivos.
 * - Nunca toca articulos_inventario ni articulo_dispositivo.
 */
class RevertidorImportacion
{
    public function planificar(int $importacionId): array
    {
        $importacion = DB::table('catalogo_importaciones')->find($importacionId);
        if ($importacion === null) {
            throw new RuntimeException("No existe la importación #{$importacionId}.");
        }
        if ($importacion->estado !== 'completa') {
            throw new RuntimeException("La importación #{$importacionId} está en estado \"{$importacion->estado}\"; solo se revierte una completa.");
        }

        $dispositivos = DB::table('dispositivos')->where('importacion_id', $importacionId)->get(['id', 'modelo']);
        $conCompatibilidades = DB::table('articulo_dispositivo')
            ->whereIn('dispositivo_id', DB::table('dispositivos')->select('id')->where('importacion_id', $importacionId))
            ->distinct()->pluck('dispositivo_id')->flip();
        $conCodigosAjenos = DB::table('dispositivo_codigos')
            ->whereIn('dispositivo_id', DB::table('dispositivos')->select('id')->where('importacion_id', $importacionId))
            ->where(fn ($q) => $q->whereNull('importacion_id')->orWhere('importacion_id', '!=', $importacionId))
            ->distinct()->pluck('dispositivo_id')->flip();

        $borrar = [];
        $conservar = [];
        foreach ($dispositivos as $d) {
            if (isset($conCompatibilidades[$d->id])) {
                $conservar[] = [$d->id, $d->modelo, 'tiene compatibilidades con artículos'];
            } elseif (isset($conCodigosAjenos[$d->id])) {
                $conservar[] = [$d->id, $d->modelo, 'tiene códigos cargados por otro origen'];
            } else {
                $borrar[] = $d->id;
            }
        }
        $idsConservados = array_column($conservar, 0);

        $codigos = DB::table('dispositivo_codigos')->where('importacion_id', $importacionId)
            ->when($idsConservados !== [], fn ($q) => $q->whereNotIn('dispositivo_id', $idsConservados))
            ->pluck('id')->all();

        $marcas = DB::table('marcas')->where('importacion_id', $importacionId)->get(['id', 'nombre']);
        $marcasConOtros = DB::table('dispositivos')->whereIn('marca_id', $marcas->pluck('id'))
            ->where(fn ($q) => $q->whereNull('importacion_id')->orWhere('importacion_id', '!=', $importacionId)->orWhereIn('id', $idsConservados))
            ->distinct()->pluck('marca_id')->flip();

        return [
            'importacion_id' => $importacionId,
            'codigos_borrar' => $codigos,
            'dispositivos_borrar' => $borrar,
            'dispositivos_conservar' => $conservar,
            'marcas_borrar' => $marcas->reject(fn ($m) => isset($marcasConOtros[$m->id]))->pluck('id')->all(),
            'marcas_conservar' => $marcas->filter(fn ($m) => isset($marcasConOtros[$m->id]))->pluck('nombre')->all(),
            'restaurar' => json_decode($importacion->detalle ?? '{}', true)['actualizados_antes'] ?? [],
        ];
    }

    public function ejecutar(array $plan): void
    {
        $huella = IntegridadInventario::huella();
        $compatibilidades = DB::table('articulo_dispositivo')->count();

        DB::transaction(function () use ($plan, $huella, $compatibilidades) {
            foreach (array_chunk($plan['codigos_borrar'], 500) as $lote) {
                DB::table('dispositivo_codigos')->whereIn('id', $lote)->delete();
            }
            foreach (array_chunk($plan['dispositivos_borrar'], 500) as $lote) {
                // Doble control: nunca borra un dispositivo con compatibilidades.
                DB::table('dispositivos')->whereIn('id', $lote)
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('articulo_dispositivo')->whereColumn('articulo_dispositivo.dispositivo_id', 'dispositivos.id'))
                    ->delete();
            }
            foreach ($plan['restaurar'] as $anterior) {
                DB::table('dispositivos')->where('id', $anterior['id'])->update([
                    'fuente' => $anterior['fuente'], 'fuente_ref' => $anterior['fuente_ref'], 'fecha_fuente' => $anterior['fecha_fuente'],
                ]);
            }
            DB::table('marcas')->whereIn('id', $plan['marcas_borrar'])->delete();

            if (IntegridadInventario::huella() !== $huella || DB::table('articulo_dispositivo')->count() !== $compatibilidades) {
                throw new RuntimeException('Cambiaron los artículos o las compatibilidades: reversión cancelada.');
            }

            DB::table('catalogo_importaciones')->where('id', $plan['importacion_id'])->update([
                'estado' => 'revertida', 'revertida_at' => now(), 'updated_at' => now(),
            ]);
        });
    }
}
