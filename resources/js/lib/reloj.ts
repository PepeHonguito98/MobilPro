/**
 * Reloj del negocio (etapa 17D). La hora se calcula con la diferencia entre el reloj del
 * servidor y el del equipo (prop compartida «reloj»), así un equipo con la hora mal
 * configurada igual muestra la hora correcta, en la zona horaria del negocio.
 */
import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

type Reloj = { zona: string; servidor: number };

let desfase: number | null = null;

/** Milisegundos «ahora» según el servidor, actualizados cada `cada` ms. */
export function useAhora(cada = 1000): number {
    const reloj = usePage().props.reloj as Reloj | undefined;
    if (desfase === null && reloj) {
        desfase = reloj.servidor - Date.now();
    }
    const [ahora, setAhora] = useState(() => Date.now() + (desfase ?? 0));
    useEffect(() => {
        const id = window.setInterval(() => setAhora(Date.now() + (desfase ?? 0)), cada);
        return () => window.clearInterval(id);
    }, [cada]);
    return ahora;
}

export function useZona(): string {
    const reloj = usePage().props.reloj as Reloj | undefined;
    return reloj?.zona ?? 'America/Argentina/Buenos_Aires';
}

/** «1 h 05 min», «12 min», «45 s». */
export function duracion(segundos: number): string {
    const s = Math.max(0, Math.floor(segundos));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    if (h > 0) return `${h} h ${String(m).padStart(2, '0')} min`;
    if (m > 0) return `${m} min`;
    return `${s} s`;
}

/** «01:05:09» para un cronómetro corriendo. */
export function cronometro(segundos: number): string {
    const s = Math.max(0, Math.floor(segundos));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
}
