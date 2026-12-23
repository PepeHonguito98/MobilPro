<?php

namespace App\Ai\Tools\Clini;

/** Base de las herramientas que proponen cambios: necesitan la conversación para guardar la propuesta. */
abstract class Proponer extends Herramienta
{
    protected const LISTO = 'Propuesta creada: en el chat aparece con los botones «Confirmar» y «Descartar». No cambió nada todavía. '
        .'Contale a la persona qué propusiste y que lo confirme si está bien.';

    protected function conversacionId(): int
    {
        return (int) $this->conversacion?->id;
    }
}
