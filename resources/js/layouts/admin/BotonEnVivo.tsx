/**
 * Botón «En vivo» del encabezado (etapa 14): acceso al centro de operaciones.
 * Muestra cuántas personas están conectadas y, si hay alertas sin leer, cuántas.
 * Los números llegan con el latido de presencia (lib/presencia.ts), sin pedidos extra.
 *
 * Etapa 16A: el latido corre para todos (así figuran como conectados), pero el botón solo
 * se muestra a quien puede ver la actividad ("actividad.ver").
 */
import { Link } from '@inertiajs/react';
import { Activity } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { usePuede } from '@/lib/permisos';
import type { Contadores } from '@/lib/presencia';
import { escucharContadores, iniciarPresencia } from '@/lib/presencia';

export default function BotonEnVivo() {
    const [c, setC] = useState<Contadores | null>(null);
    const verActividad = usePuede()('actividad.ver');

    useEffect(() => {
        iniciarPresencia();
        return escucharContadores(setC);
    }, []);

    if (!verActividad) {
        return null;
    }

    const alertas = c?.alertas_sin_leer ?? 0;
    const titulo = `Centro de operaciones${c ? ` — ${c.conectados} conectado${c.conectados === 1 ? '' : 's'}` : ''}${alertas > 0 ? `, ${alertas} alerta${alertas === 1 ? '' : 's'} sin leer` : ''}`;

    return (
        <Link
            href={route('panel.operaciones')}
            title={titulo}
            aria-label={titulo}
            className="relative inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border border-gray-200 px-2.5 text-sm font-medium text-gray-700 hover:bg-gray-100 lg:h-11 lg:px-3"
        >
            <Activity className="size-5 text-brand-500" aria-hidden />
            <span className="hidden sm:inline">En vivo</span>
            {c && (
                <span className="hidden items-center gap-1 text-xs text-gray-500 sm:inline-flex" aria-hidden>
                    <span className="size-2 rounded-full bg-emerald-500" />
                    {c.conectados}
                </span>
            )}
            {alertas > 0 && (
                <span
                    className="absolute -top-1.5 -right-1.5 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-red-500 px-1 text-[11px] font-semibold text-white"
                    aria-hidden
                >
                    {alertas > 99 ? '99+' : alertas}
                </span>
            )}
        </Link>
    );
}
