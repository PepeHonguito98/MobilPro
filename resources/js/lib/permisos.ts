/**
 * Consultas de permisos en el frontend (etapa 16A). Solo para mostrar u ocultar botones y
 * menús: Laravel vuelve a controlar cada acción (un botón oculto no es la protección).
 */
import { usePage } from '@inertiajs/react';
import type { Capacidad } from '@/types/permisos';

/** Devuelve una función que dice si el usuario tiene una capacidad (o alguna de una lista). */
export function usePuede(): (capacidad: Capacidad | Capacidad[]) => boolean {
    const { capacidades } = usePage().props;
    const lista = Array.isArray(capacidades) ? capacidades : [];

    return (capacidad) => (Array.isArray(capacidad) ? capacidad.some((c) => lista.includes(c)) : lista.includes(capacidad));
}
