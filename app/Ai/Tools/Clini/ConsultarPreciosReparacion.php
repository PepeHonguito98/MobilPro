<?php

namespace App\Ai\Tools\Clini;

use App\Models\Dispositivo;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\PreciosReparacion as Esquema;
use App\Support\Ordenes\PreciosReparacion;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Lista de precios de reparaciones (pantalla «Precios de reparación»): tipos de trabajo con su id, el total (repuesto
 * incluido) y la mano de obra, generales y por modelo. La ve quien la edita (`inventario.valores`).
 */
class ConsultarPreciosReparacion extends Herramienta
{
    private const MODELOS = 200;

    protected function capacidad(): string
    {
        return 'inventario.valores';
    }

    public function description(): Stringable|string
    {
        return 'Muestra la lista de precios de reparaciones: cada tipo de trabajo (con su id) y sus precios generales y por modelo, '
            .'minorista y mayorista, del total (lo que paga el cliente, repuesto incluido) y de la mano de obra sola. '
            .'Usala antes de proponer_precios_reparacion para saber los ids y los precios de ahora.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'tipo' => $schema->string()->description('Solo un tipo de trabajo (parte del nombre, ej. "módulo"). Vacío = todos.'),
            'modelo' => $schema->integer()->description('Solo los precios de este modelo del catálogo (id de buscar_modelos).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        if (! Esquema::migrada()) {
            return 'Esta base todavía no tiene la lista de precios de reparaciones (falta una migración).';
        }
        $lista = PreciosReparacion::lista();
        $buscar = mb_strtolower(trim((string) ($datos['tipo'] ?? '')));
        $tipos = collect($lista['tipos'])->filter(fn ($t) => $buscar === '' || str_contains(mb_strtolower($t['nombre']), $buscar))->keyBy('id');
        if ($tipos->isEmpty()) {
            return 'No hay un tipo de trabajo con ese nombre. Tipos: '.collect($lista['tipos'])->pluck('nombre')->implode(', ').'.';
        }
        $modelo = isset($datos['modelo']) && (int) $datos['modelo'] > 0 ? (int) $datos['modelo'] : null;
        if ($modelo !== null && ! Dispositivo::query()->whereKey($modelo)->exists()) {
            return 'Ese modelo no está en el catálogo: buscalo con buscar_modelos.';
        }

        $lineas = [Esquema::conManoObra() ? 'Precios de lista (total = con repuesto; M.O. = mano de obra sola):'
            : 'Precios de lista (total = con repuesto; esta base todavía no tiene la mano de obra):'];
        $lineas[] = 'Generales:';
        foreach ($tipos as $t) {
            $lineas[] = "- tipo {$t['id']} «{$t['nombre']}»: ".self::valores($t);
        }
        $modelos = collect($lista['modelos'])->filter(fn ($m) => $modelo === null || $m['dispositivo_id'] === $modelo)
            ->map(fn ($m) => $m + ['precios' => collect($m['precios'])->filter(fn ($p) => $tipos->has($p['tipo_trabajo_id']))->values()->all()])
            ->filter(fn ($m) => $m['precios'] !== [])->values();
        $lineas[] = $modelos->isEmpty() ? 'Ningún modelo tiene precio propio'.($modelo !== null ? ' (ese modelo usa los generales).' : '.') : 'Con precio propio (manda sobre el general):';
        foreach ($modelos->take(self::MODELOS) as $m) {
            foreach ($m['precios'] as $p) {
                $lineas[] = "- modelo {$m['dispositivo_id']} {$m['modelo']} · {$tipos[$p['tipo_trabajo_id']]['nombre']}: ".self::valores($p);
            }
        }
        if ($modelos->count() > self::MODELOS) {
            $lineas[] = '(y '.($modelos->count() - self::MODELOS).' modelos más: filtrá por tipo o modelo)';
        }

        return implode("\n", $lineas);
    }

    /** @param  array{minorista: ?string, mayorista: ?string, mano_minorista: ?string, mano_mayorista: ?string}  $v */
    private static function valores(array $v): string
    {
        $f = fn (?string $x) => $x === null ? 'sin precio' : Dinero::formatear($x);
        $texto = "total minorista {$f($v['minorista'])}, mayorista {$f($v['mayorista'])}";

        return Esquema::conManoObra() ? $texto." · M.O. minorista {$f($v['mano_minorista'])}, mayorista {$f($v['mano_mayorista'])}" : $texto;
    }
}
