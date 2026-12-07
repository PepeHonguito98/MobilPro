<?php

namespace App\Support\Catalogo;

use Illuminate\Support\Facades\Process;

/**
 * Verifica que exista un respaldo pg_dump reciente y legible antes de escribir en la base.
 * "Legible" = pg_restore --list lo abre y contiene las tablas del catálogo y del inventario.
 */
class VerificadorRespaldo
{
    public const MAX_ANTIGUEDAD_MINUTOS = 120;

    private const TABLAS = ['articulos_inventario', 'articulo_dispositivo', 'marcas', 'dispositivos', 'dispositivo_codigos'];

    /** @return list<string> problemas encontrados (vacío = respaldo válido) */
    public function verificar(?string $ruta): array
    {
        if ($ruta === null || $ruta === '') {
            return ['Falta --respaldo=RUTA (archivo de pg_dump en formato custom, -Fc).'];
        }
        if (! is_file($ruta) || filesize($ruta) === 0) {
            return ["El respaldo {$ruta} no existe o está vacío."];
        }

        $problemas = [];
        $minutos = (time() - filemtime($ruta)) / 60;
        if ($minutos > self::MAX_ANTIGUEDAD_MINUTOS) {
            $problemas[] = 'El respaldo tiene '.round($minutos).' minutos; tiene que ser de las últimas '.(self::MAX_ANTIGUEDAD_MINUTOS / 60).' horas.';
        }

        $pgRestore = $this->pgRestore();
        if ($pgRestore === null) {
            return [...$problemas, 'No se encontró pg_restore para verificar el respaldo.'];
        }

        // pg_restore --list solo LEE el archivo y lista su contenido (no restaura nada).
        $lista = Process::run([$pgRestore, '--list', $ruta]);
        if (! $lista->successful()) {
            return [...$problemas, 'pg_restore no pudo leer el respaldo: '.trim($lista->errorOutput())];
        }
        foreach (self::TABLAS as $tabla) {
            if (! preg_match('/TABLE DATA \S+ '.preg_quote($tabla, '/').' /', $lista->output())) {
                $problemas[] = "El respaldo no contiene los datos de la tabla {$tabla}.";
            }
        }

        return $problemas;
    }

    /** Busca pg_restore: primero en la instalación de PostgreSQL de Windows, después en el PATH. */
    private function pgRestore(): ?string
    {
        $candidatos = glob('C:/Program Files/PostgreSQL/*/bin/pg_restore.exe') ?: [];
        rsort($candidatos, SORT_NATURAL);

        foreach ([...$candidatos, 'pg_restore'] as $c) {
            if ($c === 'pg_restore' ? Process::run(['pg_restore', '--version'])->successful() : is_file($c)) {
                return $c;
            }
        }

        return null;
    }
}
