<?php

namespace App\Ai\Tools\Clini;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\TipoTrabajo;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Propuestas;
use App\Support\Esquema\PreciosReparacion as Esquema;
use App\Support\Ordenes\PreciosReparacion;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Stringable;

/**
 * Propone cargar, cambiar o quitar precios de la lista de reparaciones (general o de un modelo, minorista o mayorista,
 * total o mano de obra). Guarda el precio de antes de cada renglón: al confirmar no se aplica si alguien lo cambió.
 */
class ProponerPreciosReparacion extends Proponer
{
    public const MAXIMO = 300;

    protected function capacidad(): string
    {
        return 'inventario.valores';
    }

    public function description(): Stringable|string
    {
        return 'Propone cargar, cambiar o quitar precios de la lista de reparaciones. Cada renglón: tipo de trabajo (id o nombre, de '
            .'consultar_precios_reparacion), modelo (id de buscar_modelos; vacío = precio general para cualquier modelo), categoría '
            .'(minorista o mayorista), concepto (total = lo que paga el cliente con repuesto; mano_obra = solo el trabajo) y precio en '
            .'pesos (vacío = quitarlo). El precio de un modelo manda sobre el general. Hasta '.self::MAXIMO.' renglones. '
            .'No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'renglones' => $schema->array()->required()->items($schema->object([
                'tipo_trabajo' => $schema->string()->required()->description('Id o nombre del tipo de trabajo.'),
                'modelo' => $schema->integer()->description('Id del modelo del catálogo. Sin modelo = precio general.'),
                'categoria' => $schema->string()->enum(array_keys(Cliente::CATEGORIAS))->required(),
                'concepto' => $schema->string()->enum(array_keys(PreciosReparacion::CONCEPTOS))->required(),
                'precio' => $schema->string()->description('Importe en pesos, ej. "8000" o "8000,50". Vacío = quitar el precio.'),
            ])),
            'motivo' => $schema->string()->description('Por qué se cambian (opcional). Si elegiste modelos por lo que sabés (gama, pantalla curva), decilo acá.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        if (! Esquema::migrada()) {
            return 'Esta base todavía no tiene la lista de precios de reparaciones (falta una migración).';
        }
        $renglones = is_array($datos['renglones'] ?? null) ? array_values($datos['renglones']) : [];
        if ($renglones === []) {
            return 'No indicaste ningún precio.';
        }
        if (count($renglones) > self::MAXIMO) {
            return 'Son más de '.self::MAXIMO.' renglones: dividilo en varias propuestas.';
        }

        $cambios = [];
        foreach ($renglones as $i => $r) {
            try {
                $c = self::validar(is_array($r) ? $r : []);
            } catch (ValidationException $e) {
                return 'Renglón '.($i + 1).': '.implode(' ', $e->validator->errors()->all());
            }
            $c['anterior'] = PreciosReparacion::actual($c['tipo_trabajo_id'], $c['dispositivo_id'], $c['categoria'], $c['concepto']);
            $clave = "{$c['tipo_trabajo_id']}|{$c['dispositivo_id']}|{$c['categoria']}|{$c['concepto']}";
            if ($c['anterior'] !== $c['nuevo']) {
                $cambios[$clave] = $c;
            }
        }
        if ($cambios === []) {
            return 'No hay nada para cambiar: la lista ya tiene esos precios.';
        }
        $cambios = array_values($cambios);
        $motivo = trim((string) ($datos['motivo'] ?? ''));
        Propuestas::crear($this->conversacion, $this->usuario, 'precios_reparacion',
            ['cambios' => $cambios, 'motivo' => $motivo === '' ? null : mb_substr($motivo, 0, 250)],
            self::resumen($cambios, $motivo));

        return self::LISTO;
    }

    /**
     * Valida un renglón y devuelve sus ids resueltos.
     *
     * @param  array<string, mixed>  $r
     * @return array{tipo_trabajo_id: int, dispositivo_id: ?int, categoria: string, concepto: string, nuevo: ?string}
     */
    public static function validar(array $r): array
    {
        $tipo = self::tipo((string) ($r['tipo_trabajo'] ?? ''));
        $modelo = is_numeric($r['modelo'] ?? null) && (int) $r['modelo'] > 0 ? (int) $r['modelo'] : null;
        if ($modelo !== null && ! Dispositivo::query()->whereKey($modelo)->exists()) {
            throw ValidationException::withMessages(['modelo' => "El modelo {$modelo} no está en el catálogo: buscalo con buscar_modelos."]);
        }
        $categoria = (string) ($r['categoria'] ?? '');
        if (! array_key_exists($categoria, Cliente::CATEGORIAS)) {
            throw ValidationException::withMessages(['categoria' => 'La categoría es minorista o mayorista.']);
        }
        $concepto = (string) ($r['concepto'] ?? '');
        if (! array_key_exists($concepto, PreciosReparacion::CONCEPTOS)) {
            throw ValidationException::withMessages(['concepto' => 'El concepto es total o mano_obra.']);
        }
        if ($concepto === 'mano_obra' && ! Esquema::conManoObra()) {
            throw ValidationException::withMessages(['concepto' => 'Esta base todavía no tiene la mano de obra en la lista (falta una migración).']);
        }
        $texto = trim((string) ($r['precio'] ?? ''));
        $precio = $texto === '' ? null : Dinero::desdeEntrada($texto);
        if ($texto !== '' && ($precio === null || Dinero::comparar($precio, '0') <= 0)) {
            throw ValidationException::withMessages(['precio' => "«{$texto}» no es un importe válido (ej. 8000 o 8000,50)."]);
        }

        return ['tipo_trabajo_id' => $tipo->id, 'dispositivo_id' => $modelo, 'categoria' => $categoria, 'concepto' => $concepto, 'nuevo' => $precio];
    }

    /** Por id o por nombre (exacto o una sola coincidencia parcial), entre los activos. */
    private static function tipo(string $valor): TipoTrabajo
    {
        $valor = trim($valor);
        $activos = TipoTrabajo::query()->where('activo', true)->get(['id', 'nombre']);
        $tipo = ctype_digit($valor) ? $activos->firstWhere('id', (int) $valor) : null;
        $tipo ??= $activos->first(fn ($t) => mb_strtolower($t->nombre) === mb_strtolower($valor));
        if ($tipo === null && $valor !== '') {
            $parecidos = $activos->filter(fn ($t) => str_contains(mb_strtolower($t->nombre), mb_strtolower($valor)));
            $tipo = $parecidos->count() === 1 ? $parecidos->first() : null;
        }

        return $tipo ?? throw ValidationException::withMessages(['tipo_trabajo' => "No encontré el tipo de trabajo «{$valor}». Tipos: ".$activos->pluck('nombre')->implode(', ').'.']);
    }

    /** @param  list<array{tipo_trabajo_id: int, dispositivo_id: ?int, categoria: string, concepto: string, anterior: ?string, nuevo: ?string}>  $cambios */
    private static function resumen(array $cambios, string $motivo): string
    {
        $tipos = TipoTrabajo::query()->whereIn('id', array_column($cambios, 'tipo_trabajo_id'))->pluck('nombre', 'id');
        $modelos = Dispositivo::query()->with('marca:id,nombre')->whereIn('id', array_filter(array_column($cambios, 'dispositivo_id')))->get()
            ->mapWithKeys(fn (Dispositivo $d) => [$d->id => Dispositivo::nombreVisible($d->marca?->nombre, $d->modelo)]);
        $f = fn (?string $x) => $x === null ? 'sin precio' : Dinero::formatear($x);
        $lineas = collect($cambios)->map(fn ($c) => '- '.($tipos[$c['tipo_trabajo_id']] ?? 'Trabajo').' · '
            .($c['dispositivo_id'] !== null ? ($modelos[$c['dispositivo_id']] ?? 'modelo '.$c['dispositivo_id']) : 'general')
            .' · '.Cliente::CATEGORIAS[$c['categoria']].' · '.PreciosReparacion::CONCEPTOS[$c['concepto']]
            .": {$f($c['anterior'])} → {$f($c['nuevo'])}");

        return 'Cambiar '.count($cambios).(count($cambios) === 1 ? ' precio' : ' precios')." de la lista de reparaciones:\n".$lineas->implode("\n")
            .($motivo !== '' ? "\nMotivo: {$motivo}" : '');
    }
}
