<?php

namespace App\Support\Ordenes;

use Illuminate\Validation\ValidationException;

/**
 * P01c — Regla global: una acción bloqueada lleva a su solución.
 *
 * Cuando a una acción le faltan datos, se juntan TODOS los faltantes (no solo el primero) y se
 * devuelven juntos en la clave «requisitos» del error de validación. Cada uno dice qué falta
 * y adónde ir para resolverlo: un ancla de la ficha (#diagnostico-precio, #orden-lista…) o
 * una dirección de otro módulo (inventario). La interfaz (components/Requisitos.tsx) los
 * muestra como lista con un botón por cada uno; los datos ya cargados no se pierden porque
 * el formulario no se cierra ni se recarga.
 *
 * Las validaciones de fondo (stock, dinero, historial, integridad) no cambian: esto solo
 * ordena cómo se informan.
 */
final class Requisitos
{
    public const CLAVE = 'requisitos';

    /** @var list<array{texto: string, ancla: ?string, url: ?string, boton: string}> */
    private array $faltan = [];

    public function __construct(private readonly string $accion) {}

    public static function para(string $accion): self
    {
        return new self($accion);
    }

    /** Falta algo que se resuelve en la misma ficha (ancla sin «#»). */
    public function falta(string $texto, ?string $ancla = null, string $boton = 'Ir a completarlo'): self
    {
        $this->faltan[] = ['texto' => $texto, 'ancla' => $ancla, 'url' => null, 'boton' => $boton];

        return $this;
    }

    /** Falta algo que se resuelve en otro módulo (se abre aparte para no perder lo cargado). */
    public function faltaEn(string $texto, string $url, string $boton): self
    {
        $this->faltan[] = ['texto' => $texto, 'ancla' => null, 'url' => $url, 'boton' => $boton];

        return $this;
    }

    public function vacio(): bool
    {
        return $this->faltan === [];
    }

    /** Corta la acción con la lista completa, si falta algo. */
    public function exigir(): void
    {
        if ($this->faltan !== []) {
            throw $this->error();
        }
    }

    public function error(): ValidationException
    {
        return ValidationException::withMessages([
            self::CLAVE => json_encode(['accion' => $this->accion, 'faltan' => $this->faltan], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** @return list<array{texto: string, ancla: ?string, url: ?string, boton: string}> */
    public function lista(): array
    {
        return $this->faltan;
    }

    /** Lee la lista de un error (para pruebas y para quien la reenvía). @return array{accion: string, faltan: list<array<string, mixed>>}|null */
    public static function deError(ValidationException $e): ?array
    {
        $texto = $e->errors()[self::CLAVE][0] ?? null;

        return is_string($texto) ? json_decode($texto, true) : null;
    }
}
