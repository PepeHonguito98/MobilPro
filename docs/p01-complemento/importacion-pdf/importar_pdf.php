<?php
// Importación de artículos del PDF (complemento P01). Se ejecuta con tinker:
//   IMPORT_JSON=... IMPORT_DRY=1|0 php artisan tinker --execute="require '.../importar_pdf.php';"
// Idempotente: omite cualquier fila cuya (categoría, marca, modelo) ya exista. Solo escribe en articulos_inventario.

use App\Models\ArticuloInventario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$json = getenv('IMPORT_JSON');
$dry = getenv('IMPORT_DRY') !== '0';
$filas = json_decode(file_get_contents($json), true, 512, JSON_THROW_ON_ERROR);

if (DB::connection()->getDriverName() !== 'pgsql' || DB::selectOne('select current_database() as d')->d !== 'mobilpro') {
    throw new RuntimeException('Base inesperada: se aborta.');
}
if (! Schema::hasColumn('articulos_inventario', 'categoria')) {
    throw new RuntimeException('Falta la columna categoria.');
}

$huellaModulos = fn () => DB::selectOne("select count(*) as n, md5(string_agg(concat_ws('|', id, marca, modelo, codigo, descripcion, precio_venta, stock, stock_minimo, en_camino, activo, created_at, updated_at, con_marco, color, calidad, marca_id, categoria), E'\\n' order by id)) as h from articulos_inventario where id <= 489 or categoria = 'modulo'");
$otras = fn () => [
    'inventario_movimientos' => DB::table('inventario_movimientos')->count(),
    'articulo_dispositivo' => DB::table('articulo_dispositivo')->count(),
    'articulo_proveedor' => DB::table('articulo_proveedor')->count(),
];

$resumen = ['dry' => $dry, 'filas_json' => count($filas), 'insertadas' => [], 'omitidas_existentes' => []];

try {
    DB::transaction(function () use ($filas, $dry, $huellaModulos, $otras, &$resumen) {
        DB::statement('lock table articulos_inventario in share row exclusive mode');
        $h0 = $huellaModulos();
        $o0 = $otras();
        $total0 = DB::table('articulos_inventario')->count();
        $resumen['antes'] = ['total' => $total0, 'modulos' => $h0->n, 'huella_modulos' => $h0->h, 'otras' => $o0];
        $ahora = now();

        foreach ($filas as $f) {
            if (! array_key_exists($f['categoria'], ArticuloInventario::CATEGORIAS) || $f['categoria'] === 'modulo') {
                throw new RuntimeException("Categoría no admitida: {$f['categoria']}");
            }
            if (! is_int($f['precio_venta']) || $f['precio_venta'] <= 0 || ! is_int($f['stock']) || $f['stock'] < 0) {
                throw new RuntimeException("Fila inválida: {$f['marca']} {$f['modelo']}");
            }
            $existe = DB::table('articulos_inventario')
                ->where('categoria', $f['categoria'])
                ->whereRaw('upper(trim(marca)) = ?', [mb_strtoupper(trim($f['marca']))])
                ->whereRaw('upper(trim(modelo)) = ?', [mb_strtoupper(trim($f['modelo']))])
                ->exists();
            if ($existe) {
                $resumen['omitidas_existentes'][] = "{$f['categoria']} {$f['marca']} {$f['modelo']}";
                continue;
            }
            DB::table('articulos_inventario')->insert([
                'categoria' => $f['categoria'], 'marca' => $f['marca'], 'marca_id' => $f['marca_id'], 'modelo' => $f['modelo'],
                'codigo' => null, 'descripcion' => $f['descripcion'], 'precio_venta' => $f['precio_venta'],
                'stock' => $f['stock'], 'stock_minimo' => $f['stock_minimo'], 'en_camino' => $f['en_camino'],
                'activo' => true, 'con_marco' => false, 'color' => $f['color'], 'calidad' => $f['calidad'],
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $resumen['insertadas'][$f['categoria']] = ($resumen['insertadas'][$f['categoria']] ?? 0) + 1;
        }

        $h1 = $huellaModulos();
        $o1 = $otras();
        $total1 = DB::table('articulos_inventario')->count();
        $nuevas = array_sum($resumen['insertadas']);
        $dup = DB::select('select categoria, upper(trim(marca)) m, upper(trim(modelo)) mo, count(*) from articulos_inventario group by 1,2,3 having count(*) > 1');
        $resumen['despues'] = ['total' => $total1, 'modulos' => $h1->n, 'huella_modulos' => $h1->h, 'otras' => $o1, 'duplicados' => count($dup)];

        if ($h1->h !== $h0->h || $h1->n !== $h0->n) {
            throw new RuntimeException('Los módulos existentes cambiaron: se revierte todo.');
        }
        if ($o1 !== $o0) {
            throw new RuntimeException('Otras tablas cambiaron: se revierte todo.');
        }
        if ($total1 !== $total0 + $nuevas) {
            throw new RuntimeException('El total no cuadra: se revierte todo.');
        }
        if (count($dup) > 0) {
            throw new RuntimeException('Hay duplicados: se revierte todo.');
        }
        if ($dry) {
            throw new DomainException('DRY');
        }
    });
    $resumen['resultado'] = 'CONFIRMADO';
} catch (DomainException $e) {
    $resumen['resultado'] = 'PRUEBA REVERTIDA (sin cambios)';
}

echo json_encode($resumen, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
