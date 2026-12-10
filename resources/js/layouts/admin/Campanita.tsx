/**
 * Campanita del encabezado (tarea 23): notificaciones internas del usuario.
 *
 * - El número de pendientes llega con el latido de presencia (lib/presencia.ts).
 * - El mismo latido avisa cuándo reproducir el sonido (lib/sonido.ts).
 * - Al abrirla pide las últimas. Elegir una la marca como leída y abre la orden.
 */
import { Link, usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { marcarLeida, marcarTodasLeidas } from '@/lib/notificaciones';
import { usePuede } from '@/lib/permisos';
import { escucharNotificaciones, iniciarPresencia, publicarNotificaciones } from '@/lib/presencia';
import { configurarSonido, prepararSonido } from '@/lib/sonido';
import type { Notificacion } from '@/types/notificaciones';

export default function Campanita() {
    const [sinLeer, setSinLeer] = useState(0);
    const [abierta, setAbierta] = useState(false);
    const [lista, setLista] = useState<Notificacion[] | null>(null);
    const [error, setError] = useState(false);
    const ref = useRef<HTMLDivElement>(null);
    const verOrdenes = usePuede()('ordenes.ver');

    const { sonido } = usePage().props;

    useEffect(() => configurarSonido(sonido), [sonido]);

    useEffect(() => {
        prepararSonido();
        iniciarPresencia();
        return escucharNotificaciones(setSinLeer);
    }, []);

    // Al abrirla, y si llega un aviso nuevo con la lista abierta.
    useEffect(() => {
        if (!abierta) return;
        const pedido = new AbortController();
        const cargar = async () => {
            try {
                const r = await fetch(route('panel.notificaciones.recientes'), {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: pedido.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!r.ok) throw new Error(String(r.status));
                const datos = (await r.json()) as { notificaciones: Notificacion[]; sin_leer: number };
                setLista(datos.notificaciones);
                setError(false);
                publicarNotificaciones(datos.sin_leer);
            } catch {
                if (!pedido.signal.aborted) setError(true);
            }
        };
        void cargar();
        return () => pedido.abort();
    }, [abierta, sinLeer]);

    // Se cierra con Escape o al hacer clic afuera (como el menú de usuario).
    useEffect(() => {
        if (!abierta) return;
        const clic = (e: MouseEvent) => {
            if (!ref.current?.contains(e.target as Node)) setAbierta(false);
        };
        const tecla = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setAbierta(false);
        };
        document.addEventListener('mousedown', clic);
        document.addEventListener('keydown', tecla);
        return () => {
            document.removeEventListener('mousedown', clic);
            document.removeEventListener('keydown', tecla);
        };
    }, [abierta]);

    if (!verOrdenes) {
        return null;
    }

    const titulo = sinLeer > 0 ? `Notificaciones, ${sinLeer} sin leer` : 'Notificaciones';

    return (
        <div className="relative" ref={ref}>
            <button
                type="button"
                onClick={() => setAbierta(!abierta)}
                aria-expanded={abierta}
                aria-label={titulo}
                title={titulo}
                className="relative inline-flex size-10 items-center justify-center rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-100 lg:size-11"
            >
                <Bell className="size-5" aria-hidden />
                {sinLeer > 0 && (
                    <span
                        className="absolute -top-1.5 -right-1.5 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-red-500 px-1 text-[11px] font-semibold text-white"
                        aria-hidden
                    >
                        {sinLeer > 99 ? '99+' : sinLeer}
                    </span>
                )}
            </button>

            {abierta && (
                <div className="shadow-theme-lg fixed inset-x-4 top-16 rounded-2xl border border-gray-200 bg-white sm:absolute sm:inset-x-auto sm:top-full sm:right-0 sm:mt-3 sm:w-96">
                    <div className="flex items-center justify-between gap-3 border-b border-gray-200 px-4 py-3">
                        <p className="text-sm font-semibold text-gray-800">Notificaciones</p>
                        {sinLeer > 0 && (
                            <button
                                type="button"
                                onClick={async () => setError(!(await marcarTodasLeidas()))}
                                className="text-brand-600 text-xs font-medium hover:underline"
                            >
                                Marcar todas como leídas
                            </button>
                        )}
                    </div>

                    <ul className="max-h-96 divide-y divide-gray-100 overflow-y-auto">
                        {error && <li className="px-4 py-6 text-center text-sm text-red-600">No se pudo completar. Probá de nuevo.</li>}
                        {!error && lista === null && <li className="px-4 py-6 text-center text-sm text-gray-500">Cargando…</li>}
                        {!error && lista?.length === 0 && <li className="px-4 py-6 text-center text-sm text-gray-500">No tenés notificaciones.</li>}
                        {!error &&
                            lista?.map((n) => (
                                <li key={n.id}>
                                    <Link
                                        href={route('panel.ordenes.show', n.orden_id)}
                                        onClick={() => {
                                            setAbierta(false);
                                            if (!n.leida) void marcarLeida(n.id);
                                        }}
                                        className={`flex gap-3 px-4 py-3 hover:bg-gray-50 ${n.leida ? '' : 'bg-brand-50'}`}
                                    >
                                        <span
                                            className={`mt-1.5 size-2 shrink-0 rounded-full ${n.leida ? 'bg-transparent' : 'bg-brand-500'}`}
                                            aria-hidden
                                        />
                                        <span className="min-w-0 text-sm">
                                            <span className={`block text-gray-800 ${n.leida ? '' : 'font-semibold'}`}>
                                                {n.numero} {n.texto}
                                                {!n.leida && <span className="sr-only"> (sin leer)</span>}
                                            </span>
                                            <span className="block truncate text-gray-600">
                                                {[n.cliente, n.equipo].filter(Boolean).join(' · ')}
                                            </span>
                                            <span className="block text-xs text-gray-500">{n.fecha}</span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                    </ul>

                    <Link
                        href={route('panel.notificaciones.index')}
                        onClick={() => setAbierta(false)}
                        className="text-brand-600 block border-t border-gray-200 px-4 py-3 text-center text-sm font-medium hover:underline"
                    >
                        Ver todas
                    </Link>
                </div>
            )}
        </div>
    );
}
