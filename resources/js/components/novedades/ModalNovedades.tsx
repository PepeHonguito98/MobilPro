/**
 * Modal de novedades: un carrusel con las capturas de una o varias novedades, poco texto y avance manual
 * (flechas, puntos, teclado ← → o deslizando). «Ir al final» salta a la última captura, que cierra con «Entendido».
 *
 * - NovedadesPendientes (en AdminLayout): se abre solo con las novedades de la página que la persona todavía no vio
 *   (prop compartida «novedades»). Al cerrarlo quedan vistas y no vuelven a aparecer.
 * - abrirNovedades(): la opción «Novedades» del menú de usuario las vuelve a mostrar todas (no marca nada).
 */
import { Dialog, DialogBackdrop, DialogPanel, DialogTitle } from '@headlessui/react';
import { router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import type { Novedad } from '@/types/novedades';

const EVENTO = 'mobilpro:novedades';

/** Abre el modal con todas las novedades activas que la persona puede ver. */
export function abrirNovedades(): void {
    window.dispatchEvent(new Event(EVENTO));
}

export default function ModalNovedades({ novedades, abierto, onCerrar }: { novedades: Novedad[]; abierto: boolean; onCerrar: () => void }) {
    const pasos = novedades.flatMap((n) => n.pasos.map((p) => ({ ...p, titulo: n.titulo, fecha: n.fecha })));
    const [actual, setActual] = useState(0);
    const toque = useRef<number | null>(null);
    const ultimo = Math.max(0, pasos.length - 1);
    const paso = pasos[Math.min(actual, ultimo)];

    useEffect(() => {
        if (abierto) {
            setActual(0);
        }
    }, [abierto]);

    useEffect(() => {
        if (!abierto) {
            return;
        }
        const tecla = (e: KeyboardEvent) => {
            if (e.key === 'ArrowRight') {
                setActual((a) => Math.min(a + 1, ultimo));
            } else if (e.key === 'ArrowLeft') {
                setActual((a) => Math.max(a - 1, 0));
            }
        };
        window.addEventListener('keydown', tecla);
        return () => window.removeEventListener('keydown', tecla);
    }, [abierto, ultimo]);

    // Sin capturas (ej. «Novedades» del menú cuando no hay ninguna activa): un aviso corto.
    if (!paso) {
        return (
            <Dialog open={abierto} onClose={onCerrar} className="relative z-[70]">
                <DialogBackdrop className="fixed inset-0 bg-gray-900/60" />
                <div className="fixed inset-0 flex items-center justify-center p-4">
                    <DialogPanel className="w-full max-w-sm rounded-2xl bg-white p-6 text-center shadow-theme-lg">
                        <DialogTitle className="text-base font-semibold text-gray-800">No hay novedades por ahora</DialogTitle>
                        <button type="button" onClick={onCerrar} className="mt-4 rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
                            Cerrar
                        </button>
                    </DialogPanel>
                </div>
            </Dialog>
        );
    }

    const flecha = 'flex size-10 shrink-0 items-center justify-center rounded-full bg-white/90 text-gray-700 shadow hover:bg-white disabled:opacity-30';

    return (
        <Dialog open={abierto} onClose={onCerrar} className="relative z-[70]">
            <DialogBackdrop className="fixed inset-0 bg-gray-900/60" />
            <div className="fixed inset-0 flex items-center justify-center p-2 sm:p-6">
                <DialogPanel className="flex max-h-[calc(100dvh-1rem)] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-theme-lg">
                    <div className="flex items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 sm:px-6">
                        <div className="min-w-0">
                            <p className="text-xs font-semibold tracking-wide text-brand-600 uppercase">Novedades</p>
                            <DialogTitle className="truncate text-base font-semibold text-gray-800 sm:text-lg">{paso.titulo}</DialogTitle>
                        </div>
                        <button
                            type="button"
                            onClick={onCerrar}
                            aria-label="Cerrar"
                            className="flex size-9 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 hover:bg-gray-200 hover:text-gray-700"
                        >
                            <X className="size-4" aria-hidden="true" />
                        </button>
                    </div>

                    {/* Captura: se pasa a mano (flechas, puntos, teclado o deslizando). */}
                    <div
                        className="relative flex min-h-0 flex-1 items-center bg-gray-100"
                        onTouchStart={(e) => (toque.current = e.touches[0].clientX)}
                        onTouchEnd={(e) => {
                            if (toque.current === null) {
                                return;
                            }
                            const dx = e.changedTouches[0].clientX - toque.current;
                            toque.current = null;
                            if (Math.abs(dx) > 40) {
                                setActual((a) => (dx < 0 ? Math.min(a + 1, ultimo) : Math.max(a - 1, 0)));
                            }
                        }}
                    >
                        <img key={paso.imagen} src={paso.imagen} alt={paso.texto} className="mx-auto max-h-[60dvh] w-full object-contain" />
                        {pasos.length > 1 && (
                            <>
                                <button
                                    type="button"
                                    aria-label="Anterior"
                                    onClick={() => setActual((a) => Math.max(a - 1, 0))}
                                    disabled={actual === 0}
                                    className={`${flecha} absolute top-1/2 left-2 -translate-y-1/2`}
                                >
                                    <ChevronLeft className="size-5" aria-hidden="true" />
                                </button>
                                <button
                                    type="button"
                                    aria-label="Siguiente"
                                    onClick={() => setActual((a) => Math.min(a + 1, ultimo))}
                                    disabled={actual === ultimo}
                                    className={`${flecha} absolute top-1/2 right-2 -translate-y-1/2`}
                                >
                                    <ChevronRight className="size-5" aria-hidden="true" />
                                </button>
                            </>
                        )}
                    </div>

                    <div className="space-y-3 px-4 py-4 sm:px-6">
                        <p className="text-sm text-gray-700 sm:text-base">{paso.texto}</p>
                        <div className="flex items-center justify-between gap-3">
                            <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Capturas">
                                {pasos.map((_, i) => (
                                    <button
                                        key={i}
                                        type="button"
                                        role="tab"
                                        aria-selected={i === actual}
                                        aria-label={`Captura ${i + 1} de ${pasos.length}`}
                                        onClick={() => setActual(i)}
                                        className={`h-2 rounded-full transition-all ${i === actual ? 'w-6 bg-brand-500' : 'w-2 bg-gray-300 hover:bg-gray-400'}`}
                                    />
                                ))}
                            </div>
                            {actual < ultimo ? (
                                <button
                                    type="button"
                                    onClick={() => setActual(ultimo)}
                                    className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                >
                                    Ir al final
                                </button>
                            ) : (
                                <button type="button" onClick={onCerrar} className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
                                    Entendido
                                </button>
                            )}
                        </div>
                    </div>
                </DialogPanel>
            </div>
        </Dialog>
    );
}

/** En AdminLayout: muestra las novedades pendientes de la página y atiende «Novedades» del menú de usuario. */
export function NovedadesPendientes() {
    const { novedades = [] } = usePage().props as { novedades?: Novedad[] };
    const [cerradas, setCerradas] = useState<string[]>([]);
    const [todas, setTodas] = useState<Novedad[] | null>(null);
    const pendientes = novedades.filter((n) => !cerradas.includes(n.clave));

    useEffect(() => {
        const abrir = async () => {
            const r = await fetch(route('panel.novedades'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (r.ok) {
                setTodas((await r.json()) as Novedad[]);
            }
        };
        window.addEventListener(EVENTO, abrir);
        return () => window.removeEventListener(EVENTO, abrir);
    }, []);

    const cerrarPendientes = () => {
        const claves = pendientes.map((n) => n.clave);
        setCerradas((c) => [...c, ...claves]);
        router.post(route('panel.novedades.vistas'), { claves }, { preserveScroll: true, preserveState: true, only: ['novedades'] });
    };

    if (todas !== null) {
        return <ModalNovedades novedades={todas} abierto onCerrar={() => setTodas(null)} />;
    }

    return <ModalNovedades novedades={pendientes} abierto={pendientes.length > 0} onCerrar={cerrarPendientes} />;
}
