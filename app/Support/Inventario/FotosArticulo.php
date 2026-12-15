<?php

namespace App\Support\Inventario;

use App\Models\ArticuloFoto;
use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\ArticuloFotos;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Fotos opcionales de los artículos del inventario: hasta MAXIMO por artículo, con una principal (la del listado).
 *
 * Los archivos quedan en el disco privado y se sirven solo con sesión iniciada e «inventario.ver». Las de la demo van
 * aparte: el mismo id es otro artículo en cada base. Todo cambio bloquea el artículo, así dos cargas simultáneas no
 * superan el máximo ni dejan dos principales.
 */
final class FotosArticulo
{
    public const MAXIMO = 5;

    /** @return array<string, mixed> */
    public static function reglas(bool $obligatoria = true): array
    {
        return [
            'fotos' => $obligatoria ? ['required', 'array', 'min:1', 'max:'.self::MAXIMO] : ['nullable', 'array', 'max:'.self::MAXIMO],
            'fotos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ];
    }

    /** @return array<string, string> */
    public static function mensajes(): array
    {
        return [
            'fotos.required' => 'Elegí al menos una foto.',
            'fotos.max' => 'Cada artículo admite hasta '.self::MAXIMO.' fotos.',
            'fotos.*.image' => 'Solo se aceptan fotos (JPG, PNG o WEBP).',
            'fotos.*.mimes' => 'Solo se aceptan fotos (JPG, PNG o WEBP).',
            'fotos.*.uploaded' => 'La foto no se pudo subir: puede ser demasiado pesada.',
            'fotos.*.max' => 'Cada foto puede pesar hasta 4 MB.',
        ];
    }

    /** @param  list<UploadedFile>  $archivos */
    public static function agregar(ArticuloInventario $articulo, array $archivos, ?User $usuario): void
    {
        if ($archivos === []) {
            return;
        }
        self::guardar($articulo, array_map(fn (UploadedFile $f) => [
            'archivo' => $f, 'nombre' => $f->getClientOriginalName(), 'mime' => $f->getMimeType(), 'tamano' => $f->getSize(),
        ], $archivos), $usuario);
    }

    /** Copia como foto del artículo un archivo que ya está en el disco (el original no se toca). */
    public static function copiarArchivo(ArticuloInventario $articulo, string $ruta): void
    {
        $archivo = new File($ruta);
        self::guardar($articulo, [['archivo' => $archivo, 'nombre' => $archivo->getFilename(), 'mime' => $archivo->getMimeType(), 'tamano' => $archivo->getSize()]], null);
    }

    public static function hacerPrincipal(ArticuloInventario $articulo, int $fotoId): void
    {
        self::exigirMigrada();
        DB::transaction(function () use ($articulo, $fotoId) {
            self::bloquear($articulo);
            $foto = self::de($articulo, $fotoId);
            ArticuloFoto::query()->where('articulo_inventario_id', $articulo->id)->where('principal', true)->update(['principal' => false]);
            $foto->update(['principal' => true]);
        });
    }

    /** Quita la foto; si era la principal, pasa a serlo la siguiente. El archivo se borra recién con el cambio confirmado. */
    public static function quitar(ArticuloInventario $articulo, int $fotoId, ?User $usuario): void
    {
        self::exigirMigrada();
        $ruta = DB::transaction(function () use ($articulo, $fotoId, $usuario) {
            self::bloquear($articulo);
            $foto = self::de($articulo, $fotoId);
            $foto->delete();
            if ($foto->principal) {
                ArticuloFoto::query()->where('articulo_inventario_id', $articulo->id)->orderBy('orden')->orderBy('id')->first()?->update(['principal' => true]);
            }
            self::registrar($articulo, 'foto_quitada', 'Se quitó una foto de ', $usuario);

            return $foto->ruta;
        });
        Storage::disk('local')->delete($ruta);
    }

    /** La foto, solo si es de ese artículo (si no, 404). */
    public static function de(ArticuloInventario $articulo, int $fotoId): ArticuloFoto
    {
        abort_unless(ArticuloFotos::migrada(), 404);

        return ArticuloFoto::query()->where('articulo_inventario_id', $articulo->id)->findOrFail($fotoId);
    }

    /**
     * Fotos de cada artículo, la principal primero. Los artículos sin fotos no figuran.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{id: int, url: string, principal: bool}>>
     */
    public static function deArticulos(array $ids): array
    {
        if ($ids === [] || ! ArticuloFotos::migrada()) {
            return [];
        }

        return ArticuloFoto::query()->whereIn('articulo_inventario_id', $ids)
            ->orderByDesc('principal')->orderBy('orden')->orderBy('id')->get()
            ->groupBy('articulo_inventario_id')
            ->map(fn ($fotos) => $fotos->map(fn (ArticuloFoto $f) => [
                'id' => $f->id,
                // «v» distingue las fotos de la demo y la real (mismos ids): el navegador las guarda en su caché.
                'url' => route('panel.inventario.fotos.show', ['articulo' => $f->articulo_inventario_id, 'foto' => $f->id, 'v' => substr(md5($f->ruta), 0, 8)]),
                'principal' => $f->principal,
            ])->values()->all())
            ->all();
    }

    /** @param  list<array{archivo: File|UploadedFile, nombre: string, mime: ?string, tamano: int|false}>  $fotos */
    private static function guardar(ArticuloInventario $articulo, array $fotos, ?User $usuario): void
    {
        self::exigirMigrada();
        $rutas = [];
        try {
            DB::transaction(function () use ($articulo, $fotos, $usuario, &$rutas) {
                self::bloquear($articulo);
                $actuales = ArticuloFoto::query()->where('articulo_inventario_id', $articulo->id)->get(['id', 'orden', 'principal']);
                if ($actuales->count() + count($fotos) > self::MAXIMO) {
                    throw ValidationException::withMessages(['fotos' => 'Cada artículo admite hasta '.self::MAXIMO." fotos: este ya tiene {$actuales->count()}."]);
                }
                $orden = (int) $actuales->max('orden');
                $principal = ! $actuales->contains('principal', true);
                foreach ($fotos as $f) {
                    $ruta = Storage::disk('local')->putFile((ModoDemo::activo() ? 'demo/' : '')."inventario/{$articulo->id}", $f['archivo']);
                    if ($ruta === false) {
                        throw new RuntimeException('No se pudo guardar la foto en el disco.');
                    }
                    $rutas[] = $ruta;
                    ArticuloFoto::query()->create([
                        'articulo_inventario_id' => $articulo->id,
                        'ruta' => $ruta,
                        'nombre_original' => mb_substr($f['nombre'], 0, 255),
                        'mime' => $f['mime'] ?? 'application/octet-stream',
                        'tamano' => (int) $f['tamano'],
                        'orden' => ++$orden,
                        'principal' => $principal,
                        'user_id' => $usuario?->id,
                    ]);
                    $principal = false;
                }
                self::registrar($articulo, 'foto_agregada', count($fotos) === 1 ? 'Foto nueva en ' : count($fotos).' fotos nuevas en ', $usuario);
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($rutas);
            throw $e;
        }
    }

    private static function bloquear(ArticuloInventario $articulo): void
    {
        ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id, ['id']);
    }

    private static function registrar(ArticuloInventario $articulo, string $accion, string $texto, ?User $usuario): void
    {
        $a = ArticuloInventario::query()->with(['marcaCatalogo', 'dispositivos.marca', 'dispositivos.codigos', 'proveedores'])->findOrFail($articulo->id);
        RegistroActividad::registrar('inventario', $accion, 'info', $texto.NombreArticulo::para($a)['texto'], ['usuario' => $usuario, 'sujeto' => $a]);
    }

    private static function exigirMigrada(): void
    {
        abort_unless(ArticuloFotos::migrada(), 409, 'Esta base todavía no tiene habilitadas las fotos de artículos.');
    }
}
