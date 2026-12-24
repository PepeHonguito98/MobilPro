<?php

namespace App\Ai\Tools\Clini;

use App\Models\CuentaFinanciera;
use App\Models\GastoCategoria;
use App\Models\Proveedor;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Propuestas;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Stringable;

/**
 * Propone registrar un gasto pagado (luz, alquiler, insumos de limpieza…) desde una cuenta en pesos, como en Gastos. Al
 * confirmar se registra con Tesoreria::gasto (sale de la caja con su movimiento y su asiento), con la fecha de ese momento.
 */
class ProponerGasto extends Proponer
{
    protected function capacidad(): string
    {
        return 'finanzas.registrar';
    }

    public function description(): Stringable|string
    {
        return 'Propone registrar un gasto ya pagado: categoría (id o nombre, de consultar_dinero con ver = gastos), descripción, importe '
            .'en pesos, cuenta de la que salió (id o nombre, de consultar_dinero; solo cuentas en pesos), y opcionales el proveedor y el '
            .'número de comprobante. Se registra con la fecha y hora en que la persona confirma. No cambia nada hasta que confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'categoria' => $schema->string()->required(),
            'descripcion' => $schema->string()->required(),
            'importe' => $schema->string()->required()->description('En pesos, ej. "45000" o "45000,50".'),
            'cuenta' => $schema->string()->required()->description('Id o nombre de la cuenta de la que salió el dinero.'),
            'proveedor' => $schema->string()->description('Id o nombre del proveedor (opcional).'),
            'comprobante' => $schema->string()->description('Número de factura o comprobante (opcional).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $d = self::validar($datos);
        $categoria = GastoCategoria::query()->find($d['categoria_id']);
        $cuenta = CuentaFinanciera::query()->find($d['cuenta_financiera_id']);
        $proveedor = $d['proveedor_id'] ? Proveedor::query()->find($d['proveedor_id']) : null;
        Propuestas::crear($this->conversacion, $this->usuario, 'gasto', $d,
            "Registrar un gasto de {$categoria?->nombre}: {$d['descripcion']} · ".Dinero::formatear($d['importe'])." · sale de {$cuenta?->nombre}"
            .($proveedor ? " · proveedor {$proveedor->nombre}" : '').($d['comprobante_numero'] ? " · comprobante {$d['comprobante_numero']}" : '').'.');

        return self::LISTO;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{categoria_id: int, descripcion: string, importe: string, cuenta_financiera_id: int, medio: string, proveedor_id: ?int, comprobante_numero: ?string}
     */
    public static function validar(array $datos): array
    {
        $categoria = self::buscar(GastoCategoria::query()->where('activo', true), trim((string) ($datos['categoria'] ?? '')), 'categoria', 'categoría de gasto');
        $descripcion = trim((string) ($datos['descripcion'] ?? ''));
        if (mb_strlen($descripcion) < 3) {
            throw ValidationException::withMessages(['descripcion' => 'Falta la descripción del gasto (mínimo 3 letras).']);
        }
        $importe = Dinero::desdeEntrada($datos['importe'] ?? null);
        if ($importe === null || ! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser un número mayor que cero (ej. 45000).']);
        }
        $pagables = collect(Cuentas::paraPago())->pluck('valor')->map(fn ($v) => (int) $v)->all();
        $cuenta = self::buscar(CuentaFinanciera::query()->where('activa', true)->whereIn('id', $pagables), trim((string) ($datos['cuenta'] ?? '')), 'cuenta', 'cuenta de la que se paga');
        if (Cuentas::enDivisa($cuenta)) {
            throw ValidationException::withMessages(['cuenta' => "{$cuenta->nombre} es en {$cuenta->moneda}: un gasto en divisa se carga desde la pantalla de Gastos, con la cotización."]);
        }
        $proveedor = trim((string) ($datos['proveedor'] ?? ''));
        $comprobante = trim((string) ($datos['comprobante'] ?? ''));

        return ['categoria_id' => $categoria->id, 'descripcion' => mb_substr($descripcion, 0, 255), 'importe' => $importe, 'cuenta_financiera_id' => $cuenta->id,
            'medio' => $cuenta->medio, 'proveedor_id' => $proveedor === '' ? null : self::buscar(Proveedor::query(), $proveedor, 'proveedor', 'proveedor')->id,
            'comprobante_numero' => $comprobante === '' ? null : mb_substr($comprobante, 0, 60)];
    }

    /**
     * Por id o nombre: exacto o una sola coincidencia.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $q
     * @return T
     */
    private static function buscar($q, string $valor, string $clave, string $texto)
    {
        if ($valor === '') {
            throw ValidationException::withMessages([$clave => "Falta la {$texto}."]);
        }
        $encontrados = ctype_digit($valor) ? (clone $q)->whereKey((int) $valor)->get()
            : (clone $q)->whereRaw(Normalizador::columna('nombre')." LIKE ? ESCAPE '!'", [Normalizador::contiene($valor)])->limit(10)->get();
        $m = $encontrados->first(fn ($m) => mb_strtolower($m->nombre) === mb_strtolower($valor)) ?? ($encontrados->count() === 1 ? $encontrados->first() : null);
        if ($m === null) {
            $opciones = (clone $q)->orderBy('nombre')->limit(30)->pluck('nombre')->implode(', ');
            throw ValidationException::withMessages([$clave => $encontrados->isEmpty() ? "No encontré «{$valor}» ({$texto}). Opciones: {$opciones}."
                : "Hay varias con «{$valor}» (".$encontrados->pluck('nombre')->implode(', ').'): usá el id.']);
        }

        return $m;
    }
}
