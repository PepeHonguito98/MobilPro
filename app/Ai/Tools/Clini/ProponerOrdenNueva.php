<?php

namespace App\Ai\Tools\Clini;

use App\Http\Requests\OrdenRequest;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clini\Propuestas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Stringable;

/**
 * Propone una orden de reparación nueva. Se valida con las mismas reglas del formulario de recepción (OrdenRequest) y,
 * al confirmar, se crea con RegistroOrden como desde el formulario. Lo que la persona no dijo no se completa: lo que el
 * formulario permite dejar sin responder queda así («No probado», «No informado», a cotizar).
 */
class ProponerOrdenNueva extends Proponer
{
    /** Campos que Clini puede completar (nunca contraseñas ni pagos). */
    public const CAMPOS = ['cliente_id', 'dispositivo_id', 'equipo_no_catalogado', 'falla_declarada', 'color', 'imei1', 'estado_encendido',
        'precio_modalidad', 'precio_desde', 'precio_hasta', 'fecha_estimada', 'observaciones_recepcion'];

    protected function capacidad(): string
    {
        return 'ordenes.crear';
    }

    protected function datosPersonales(): bool
    {
        return true;
    }

    public function description(): Stringable|string
    {
        return 'Propone recibir un equipo con una orden de reparación nueva. Necesita el cliente (id de buscar_clientes), el modelo (id de '
            .'buscar_modelos, o marca y modelo escritos si no está en el catálogo) y la falla que informa el cliente. El precio va solo si la '
            .'persona lo dijo; si no, "cotizar". No inventes nada: lo que no te dijeron, no lo mandes. No pidas contraseñas ni PIN. '
            .'Si falta algo, la herramienta lo dice: preguntáselo a la persona. No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cliente_id' => $schema->integer()->required(),
            'dispositivo_id' => $schema->integer()->description('Id del catálogo (buscar_modelos).'),
            'equipo_no_catalogado' => $schema->string()->description('Marca y modelo escritos, solo si no está en el catálogo.'),
            'falla_declarada' => $schema->string()->required()->description('Lo que dice el cliente que le pasa al equipo.'),
            'color' => $schema->string(),
            'imei1' => $schema->string(),
            'estado_encendido' => $schema->string()->enum([...array_keys(OrdenReparacion::ENCENDIDO_RECEPCION), 'no_probado'])->description('Solo si lo dijeron.'),
            'precio_modalidad' => $schema->string()->enum(['cotizar', ...array_keys(OrdenReparacion::PRECIO_MODALIDADES)]),
            'precio_desde' => $schema->string()->description('Precio fijo o mínimo, en pesos.'),
            'precio_hasta' => $schema->string()->description('Precio máximo, en pesos.'),
            'fecha_estimada' => $schema->string()->description('Entrega estimada, AAAA-MM-DDTHH:MM.'),
            'observaciones_recepcion' => $schema->string(),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $campos = array_filter(array_intersect_key($datos, array_flip(self::CAMPOS)), fn ($v) => $v !== null && $v !== '');
        $campos['precio_modalidad'] ??= OrdenReparacion::PRECIO_A_COTIZAR;
        try {
            self::validar($campos, $this->usuario);
        } catch (ValidationException $e) {
            return 'Falta o no sirve: '.implode(' ', $e->validator->errors()->all()).' Preguntáselo a la persona; no lo supongas.';
        }
        $cliente = Cliente::query()->find($campos['cliente_id']);
        $equipo = isset($campos['dispositivo_id']) ? Dispositivo::query()->with('marca')->find($campos['dispositivo_id']) : null;
        $precio = match ($campos['precio_modalidad']) {
            'fijo' => 'precio $'.$campos['precio_desde'],
            'rango' => "entre \${$campos['precio_desde']} y \${$campos['precio_hasta']}",
            'maximo' => 'hasta $'.$campos['precio_hasta'],
            default => 'a cotizar',
        };
        Propuestas::crear($this->conversacion, $this->usuario, 'orden_nueva', $campos,
            'Recibir una orden nueva para '.trim($cliente->nombre.' '.$cliente->apellido)." (cliente {$cliente->id}): "
            .($equipo ? Dispositivo::nombreVisible($equipo->marca?->nombre, $equipo->modelo) : $campos['equipo_no_catalogado'])
            .". Falla: {$campos['falla_declarada']}. {$precio}."
            .(isset($campos['estado_encendido']) ? ' Encendido: '.(OrdenReparacion::ENCENDIDO_RECEPCION[$campos['estado_encendido']] ?? 'No probado').'.' : ' Encendido: no probado.')
            .' Lo demás de la recepción (accesorios, daños, desbloqueo) queda sin registrar: completalo después en la ficha.');

        return self::LISTO;
    }

    /**
     * Valida con el formulario de recepción, como si la persona lo hubiera enviado ahora.
     *
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed> los datos validados
     *
     * @throws ValidationException
     */
    public static function validar(array $campos, User $usuario): array
    {
        $pedido = OrdenRequest::create('/', 'POST', $campos + ['fecha_ingreso' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i')]);
        $pedido->setContainer(app())->setRedirector(app('redirect'));
        $pedido->setUserResolver(fn () => $usuario);
        $pedido->validateResolved();

        return $pedido->validated();
    }
}
