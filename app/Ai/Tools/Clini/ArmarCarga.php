<?php

namespace App\Ai\Tools\Clini;

use App\Support\Clini\Cargas;
use App\Support\Clini\Lectura;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Arma un borrador de carga de mercadería (como la página Clini) con el texto de la lista o remito. La persona lo revisa
 * y lo confirma en la página de la carga: recién ahí entra el stock y la deuda con el proveedor.
 */
class ArmarCarga extends Herramienta
{
    protected function capacidad(): string
    {
        return 'clini.usar';
    }

    public function description(): Stringable|string
    {
        return 'Arma un borrador de carga de mercadería (stock que entra y compra al proveedor) a partir del texto de una lista, remito o factura: '
            .'copiá el texto tal cual (si vino en foto o PDF, transcribilo completo: proveedor, productos, cantidades y costos). '
            .'Devuelve el enlace al borrador, que la persona revisa y confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'texto' => $schema->string()->required()->description('Texto completo de la mercadería, renglón por renglón.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $texto = trim((string) ($datos['texto'] ?? ''));
        if (mb_strlen($texto) < 5) {
            return 'Necesito el texto de la mercadería.';
        }
        $carga = Cargas::crear(Lectura::leer(mb_substr($texto, 0, 20000), null, $this->usuario), $texto, null, $this->usuario);

        return "Borrador de carga n.º {$carga->id} creado con {$carga->renglones()->count()} renglones. No entró stock todavía. "
            .'Pasale a la persona este enlace para revisarlo y confirmarlo: '.route('panel.clini.show', $carga->id);
    }
}
