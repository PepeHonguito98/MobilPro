<?php

namespace App\Ai\Tools\Clini;

use App\Support\Clini\CamposEditables;
use App\Support\Clini\Propuestas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Stringable;

/**
 * Propone cambiar campos de un artículo, equipo, cliente, proveedor, orden o modelo del catálogo (CamposEditables).
 * Guarda el valor de antes y el nuevo; al confirmar se vuelve a validar y no se aplica si alguien lo cambió en el medio.
 */
class ProponerEditarCampos extends Proponer
{
    /** Cada entidad y cada campo piden su propia capacidad: la herramienta la ofrece a quien usa Clini y controla adentro. */
    protected function capacidad(): string
    {
        return 'clini.usar';
    }

    public function description(): Stringable|string
    {
        $lista = collect(CamposEditables::ENTIDADES)->keys()
            ->map(fn (string $e) => "{$e}: ".implode(', ', array_keys(CamposEditables::campos($e))))->implode('; ');

        return 'Propone cambiar uno o varios campos de un registro. Entidades y campos: '.$lista.'. '
            .'El id es el número que devuelven las búsquedas (la orden también por su número). Precios y costos en pesos; '
            .'sí/no como true/false; fechas AAAA-MM-DD (la fecha estimada de la orden, AAAA-MM-DD HH:MM); valor vacío = borrarlo. '
            .'El stock no se cambia acá (proponer_ajuste_stock) ni el estado de la orden (proponer_estado_orden). '
            .'No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entidad' => $schema->string()->enum(array_keys(CamposEditables::ENTIDADES))->required(),
            'id' => $schema->string()->required()->description('Id del registro. La orden también por su número, el proveedor por su nombre y el equipo por su modelo.'),
            'cambios' => $schema->array()->required()->items($schema->object([
                'campo' => $schema->string()->required(),
                'valor' => $schema->string()->description('Valor nuevo. Vacío = borrarlo.'),
            ])),
            'motivo' => $schema->string()->description('Por qué se cambia (opcional; queda en el registro).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $entidad = (string) ($datos['entidad'] ?? '');
        if (! isset(CamposEditables::ENTIDADES[$entidad])) {
            return 'Esa entidad no se puede editar desde acá. Se puede: '.implode(', ', array_keys(CamposEditables::ENTIDADES)).'.';
        }
        if (! $this->usuario->can(CamposEditables::capacidad($entidad))) {
            return "{$this->usuario->name} no tiene permiso para editar un ".CamposEditables::ENTIDADES[$entidad]['texto'].'. Decíselo y no lo intentes de otra forma.';
        }
        if (CamposEditables::ENTIDADES[$entidad]['personal'] && ! $this->privado) {
            return 'Los datos de clientes solo se cambian en una conversación con la casilla «Tiene datos de clientes» marcada: pedile que empiece una nueva.';
        }
        $m = CamposEditables::buscar($entidad, (string) ($datos['id'] ?? ''));
        if ($m === null) {
            return 'No encontré ese registro (o hay más de uno con ese número). Buscalo primero y usá su id.';
        }

        $campos = CamposEditables::campos($entidad);
        $cambios = [];
        foreach (is_array($datos['cambios'] ?? null) ? $datos['cambios'] : [] as $c) {
            $campo = is_array($c) ? (string) ($c['campo'] ?? '') : '';
            if ($campo === 'stock') {
                return 'El stock no se cambia acá: usá proponer_ajuste_stock.';
            }
            if (! isset($campos[$campo])) {
                return "El campo «{$campo}» no se puede cambiar desde acá. Campos de este registro: ".implode(', ', array_keys($campos)).'.';
            }
            if (! CamposEditables::puede($this->usuario, $entidad, $campo)) {
                return "{$this->usuario->name} no tiene permiso para cambiar «{$campos[$campo]['texto']}». Decíselo y no lo intentes de otra forma.";
            }
            try {
                $nuevo = CamposEditables::normalizar($entidad, $m, $campo, $c['valor'] ?? null);
            } catch (ValidationException $e) {
                return "{$campos[$campo]['texto']}: ".implode(' ', $e->validator->errors()->all());
            }
            $anterior = CamposEditables::actual($entidad, $m, $campo);
            if ($anterior !== $nuevo) {
                $cambios[] = ['campo' => $campo, 'anterior' => $anterior, 'nuevo' => $nuevo];
            }
        }
        if ($cambios === []) {
            return 'No hay nada para cambiar: el registro ya tiene esos valores (o no se indicó ningún campo).';
        }
        $motivo = trim((string) ($datos['motivo'] ?? ''));
        $texto = CamposEditables::ENTIDADES[$entidad]['texto'];
        Propuestas::crear($this->conversacion, $this->usuario, 'editar_campos',
            ['entidad' => $entidad, 'id' => $m->getKey(), 'cambios' => $cambios, 'motivo' => $motivo === '' ? null : mb_substr($motivo, 0, 250)],
            "Cambiar en el {$texto} «".CamposEditables::nombre($entidad, $m).'»: '
            .collect($cambios)->map(fn ($c) => $campos[$c['campo']]['texto'].' de '.CamposEditables::mostrar($entidad, $c['campo'], $c['anterior'])
                .' a '.CamposEditables::mostrar($entidad, $c['campo'], $c['nuevo']))->implode('; ')
            .($motivo !== '' ? ". Motivo: {$motivo}" : '').'.');

        return self::LISTO;
    }
}
