<?php

namespace App\Ai\Tools\Clini;

use App\Models\CliniConversacion;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * Base de las herramientas de Clini en el chat. Cada una actúa con los permisos de la persona que le habla (decisión del
 * propietario): sin la capacidad, responde que esa persona no puede y no consulta nada. Las que devuelven datos
 * personales de clientes solo funcionan en conversaciones marcadas «Tiene datos de clientes» (van a servicios que no
 * entrenan con lo recibido). Ninguna cambia datos: las de cambios crean una propuesta que la persona confirma.
 */
abstract class Herramienta implements Tool
{
    public function __construct(protected User $usuario, protected bool $privado, protected ?CliniConversacion $conversacion = null) {}

    /** Nombre para el servicio de IA: «buscar_articulos». */
    public function name(): string
    {
        return Str::snake(class_basename($this));
    }

    /** Capacidad que necesita la persona para usarla (Permisos.php). */
    abstract protected function capacidad(): string;

    /** ¿La persona puede usarla? (las que no, ni se le ofrecen a la IA) */
    public function permitida(): bool
    {
        return $this->usuario->can($this->capacidad());
    }

    /** ¿Devuelve datos personales de clientes (nombres, teléfonos, documentos)? */
    protected function datosPersonales(): bool
    {
        return false;
    }

    /** @param  array<string, mixed>  $datos */
    abstract protected function ejecutar(array $datos): string;

    public function handle(Request $request): Stringable|string
    {
        if (! $this->usuario->can($this->capacidad())) {
            return "{$this->usuario->name} no tiene permiso para esto en el sistema. Decíselo y no lo intentes de otra forma.";
        }
        if ($this->datosPersonales() && ! $this->privado) {
            return 'Esta consulta tiene datos personales de clientes. Pedile a la persona que empiece una conversación nueva con la '
                .'casilla «Tiene datos de clientes» marcada y que te lo vuelva a pedir ahí.';
        }
        try {
            return $this->ejecutar($request->all());
        } catch (ValidationException $e) {
            return 'No se pudo: '.implode(' ', $e->validator->errors()->all());
        } catch (Throwable $e) {
            // Un error del sistema no es culpa del servicio de IA: no debe ponerlo en pausa.
            report($e);

            return 'Hubo un error del sistema con esta consulta. Decile a la persona que no se pudo y que avise al Programador.';
        }
    }

    /** Fecha «AAAA-MM-DD» válida o null. */
    protected static function fecha(mixed $valor): ?string
    {
        return is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && strtotime($valor) !== false ? $valor : null;
    }
}
