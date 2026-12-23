<?php

namespace App\Ai\Tools\Clini;

use App\Models\Cliente;
use App\Models\ClienteContacto;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Busca clientes con sus teléfonos (solo en conversaciones con «Tiene datos de clientes»). Con «revisar» lista los que
 * tienen el nombre mal escrito (todo en mayúsculas o minúsculas) o un teléfono que no se pudo normalizar, para proponer
 * corregirlos.
 */
class BuscarClientes extends Herramienta
{
    private const MAXIMO = 40;

    protected function capacidad(): string
    {
        return 'clientes.ver';
    }

    protected function datosPersonales(): bool
    {
        return true;
    }

    public function description(): Stringable|string
    {
        return 'Busca clientes por nombre, teléfono o documento y devuelve id, nombre, apellido, categoría y teléfonos (con id de contacto y si el número es válido). '
            .'Con "revisar": true lista clientes con el nombre todo en mayúsculas o minúsculas, o con teléfonos no válidos o incompletos, para corregirlos.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'buscar' => $schema->string()->description('Nombre, teléfono o documento.'),
            'revisar' => $schema->boolean()->description('Listar los que necesitan corrección de mayúsculas o teléfono.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $texto = trim((string) ($datos['buscar'] ?? ''));
        $consulta = Cliente::query()->with('contactos')
            ->when($texto !== '', fn ($q) => $q->buscar($texto))
            ->orderBy('id');
        $clientes = ($datos['revisar'] ?? false)
            ? $consulta->limit(2000)->get()->filter(fn (Cliente $c) => self::necesitaCorreccion($c))->take(self::MAXIMO)
            : $consulta->limit(self::MAXIMO)->get();
        if ($clientes->isEmpty()) {
            return ($datos['revisar'] ?? false) ? 'No encontré clientes para corregir.' : 'No encontré clientes.';
        }

        return "Clientes ({$clientes->count()}):\n".$clientes->map(fn (Cliente $c) => "- id {$c->id}: nombre «{$c->nombre}», apellido «{$c->apellido}»"
            .' · '.(Cliente::CATEGORIAS[$c->categoria] ?? $c->categoria)
            .$c->contactos->whereIn('tipo', ['telefono', 'whatsapp'])->map(fn (ClienteContacto $t) => " · {$t->tipo} (contacto {$t->id}) «{$t->valor}» "
                .match ($t->normalizacion()['estado']) {
                    'valido', 'manual' => '✓ '.$t->numeroNormalizado(), 'incompleto' => '(incompleto)', default => '(no válido)'
                })->implode(''))
            ->implode("\n");
    }

    private static function necesitaCorreccion(Cliente $c): bool
    {
        foreach ([$c->nombre, $c->apellido] as $parte) {
            $parte = trim((string) $parte);
            if (mb_strlen($parte) > 2 && ($parte === mb_strtoupper($parte) || $parte === mb_strtolower($parte))) {
                return true;
            }
        }

        return $c->contactos->whereIn('tipo', ['telefono', 'whatsapp'])->contains(fn (ClienteContacto $t) => ! in_array($t->normalizacion()['estado'], ['valido', 'manual'], true));
    }
}
