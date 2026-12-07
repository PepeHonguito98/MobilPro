/**
 * RelojNegocio.tsx — Hora del negocio siempre visible en la barra superior (etapa 17D) y,
 * si la persona tiene un cronómetro corriendo, un acceso a esa orden con el tiempo.
 */
import { Link, usePage } from '@inertiajs/react';
import { Timer } from 'lucide-react';
import { route } from 'ziggy-js';
import { cronometro, useAhora, useZona } from '@/lib/reloj';

type Activo = { orden_id: number; numero: string | null; desde: string } | null;

export default function RelojNegocio() {
    const ahora = useAhora();
    const zona = useZona();
    const activo = usePage().props.cronometro as Activo;
    const fecha = new Date(ahora);
    const hora = fecha.toLocaleTimeString('es-AR', { timeZone: zona, hour: '2-digit', minute: '2-digit' });
    const dia = fecha.toLocaleDateString('es-AR', { timeZone: zona, weekday: 'short', day: 'numeric', month: 'short' });

    return (
        <div className="flex items-center gap-2">
            {activo && (
                <Link
                    href={route('panel.ordenes.show', activo.orden_id) + '#tiempos'}
                    className="flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-800 ring-1 ring-emerald-200 hover:bg-emerald-100"
                    title="Tiempo de trabajo en curso (se mide solo; no hay que pausarlo)"
                >
                    <Timer className="size-3.5" aria-hidden />
                    <span className="hidden sm:inline">{activo.numero}</span>
                    <span className="tabular-nums">{cronometro((ahora - Date.parse(activo.desde)) / 1000)}</span>
                </Link>
            )}
            <time
                dateTime={fecha.toISOString()}
                className="hidden text-right leading-tight text-gray-600 sm:block"
                title={`Hora del negocio (${zona.replace('_', ' ')})`}
            >
                <span className="block text-sm font-semibold text-gray-800 tabular-nums">{hora}</span>
                <span className="block text-[11px] capitalize">{dia}</span>
            </time>
        </div>
    );
}
