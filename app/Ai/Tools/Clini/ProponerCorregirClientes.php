<?php

namespace App\Ai\Tools\Clini;

use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Support\Clini\Propuestas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Propone corregir nombres (mayúsculas) y teléfonos de clientes, en lote. Solo con «Tiene datos de clientes». */
class ProponerCorregirClientes extends Proponer
{
    private const MAXIMO = 50;

    protected function capacidad(): string
    {
        return 'clientes.editar';
    }

    protected function datosPersonales(): bool
    {
        return true;
    }

    public function description(): Stringable|string
    {
        return 'Propone corregir nombre, apellido (mayúscula inicial: "JUAN PEREZ" → "Juan Perez") y teléfonos de uno o varios clientes. '
            .'Usá primero buscar_clientes para los ids de cliente y de contacto. Mandá solo lo que cambia. No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cambios' => $schema->array()->required()->items($schema->object([
                'cliente_id' => $schema->integer()->required(),
                'nombre' => $schema->string()->description('Nombre corregido, si cambia.'),
                'apellido' => $schema->string()->description('Apellido corregido, si cambia.'),
                'contactos' => $schema->array()->items($schema->object([
                    'id' => $schema->integer()->required()->description('Id del contacto (teléfono o WhatsApp).'),
                    'valor' => $schema->string()->required()->description('Número corregido, ej. "11 5555-1234".'),
                ])),
            ])),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $cambios = [];
        $lineas = [];
        foreach (array_slice(is_array($datos['cambios'] ?? null) ? $datos['cambios'] : [], 0, self::MAXIMO) as $cambio) {
            $c = Cliente::query()->with('contactos')->find((int) ($cambio['cliente_id'] ?? 0));
            if ($c === null) {
                continue;
            }
            $limpio = ['cliente_id' => $c->id];
            $partes = [];
            foreach (['nombre', 'apellido'] as $campo) {
                $nuevo = trim((string) ($cambio[$campo] ?? ''));
                if ($nuevo !== '' && $nuevo !== (string) $c->{$campo} && mb_strlen($nuevo) <= 100) {
                    $limpio[$campo] = $nuevo;
                    $partes[] = "{$campo} «{$c->{$campo}}» → «{$nuevo}»";
                }
            }
            foreach (is_array($cambio['contactos'] ?? null) ? $cambio['contactos'] : [] as $t) {
                $contacto = $c->contactos->firstWhere('id', (int) ($t['id'] ?? 0));
                $valor = trim((string) ($t['valor'] ?? ''));
                if ($contacto === null || ! in_array($contacto->tipo, ['telefono', 'whatsapp'], true) || $valor === '' || $valor === $contacto->valor) {
                    continue;
                }
                if (($error = ClienteContacto::errorDeValor($contacto->tipo, $valor)) !== null) {
                    return "El teléfono «{$valor}» del cliente {$c->id} no sirve: {$error} No propuse nada; corregilo y volvé a intentar.";
                }
                $limpio['contactos'][] = ['id' => $contacto->id, 'valor' => $valor];
                $partes[] = "{$contacto->tipo} «{$contacto->valor}» → «{$valor}»";
            }
            if ($partes !== []) {
                $cambios[] = $limpio;
                $lineas[] = "• Cliente {$c->id}: ".implode('; ', $partes);
            }
        }
        if ($cambios === []) {
            return 'No hay nada para cambiar: los datos ya están así o los ids no existen.';
        }
        Propuestas::crear($this->conversacion, $this->usuario, 'corregir_clientes', ['cambios' => $cambios],
            'Corregir '.count($cambios).(count($cambios) === 1 ? ' cliente' : ' clientes').":\n".implode("\n", $lineas));

        return self::LISTO;
    }
}
