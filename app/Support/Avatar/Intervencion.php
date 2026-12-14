<?php

namespace App\Support\Avatar;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Quién interviene, por qué y, si deshace otra intervención, cuál. Agrupa lo hecho en una misma acción.
 * confirmaSaldo y confirmaCargo: aceptó expresamente el movimiento de cuenta corriente que se le informó.
 * revertirCobros: al eliminar una orden, acepta revertir también sus cobros vigentes.
 */
final readonly class Intervencion
{
    public string $lote;

    public string $motivo;

    public function __construct(public User $usuario, string $motivo, public ?int $recuperaId = null, public bool $confirmaSaldo = false, public bool $confirmaCargo = false, public bool $revertirCobros = false)
    {
        abort_unless(ModoAvatar::activo($usuario), 403, 'El MODO AVATAR está apagado.');
        $this->motivo = trim($motivo);
        if ($this->motivo === '') {
            throw ValidationException::withMessages(['motivo' => 'Escribí el motivo de la intervención.']);
        }
        $this->lote = (string) Str::uuid();
    }
}
