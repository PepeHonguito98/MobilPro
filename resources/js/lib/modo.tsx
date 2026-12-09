/**
 * Modo simple / avanzado (etapa 20).
 *
 * Preferencia de presentación de cada usuario (prop compartida «modo», guardada en el
 * servidor). En modo simple las pantallas muestran lo esencial; en avanzado, además, filtros
 * finos, libros completos, historiales y gráficos.
 *
 * NUNCA reemplaza a los permisos: lo que una persona puede hacer lo decide su rol y Laravel lo
 * controla en cada ruta, igual en los dos modos. Para ocultar algo por permiso se usa
 * usePuede(); para ocultar detalle en modo simple, <SoloAvanzado>.
 */
import { router, usePage } from '@inertiajs/react';
import { HelpCircle, Layers } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { route } from 'ziggy-js';

export type Modo = 'simple' | 'avanzado';

/** P01 v3: resumen corto (encabezado y Preferencias). */
export const RESUMEN_MODO = 'Avanzado muestra costos y detalle contable; Simple oculta lo técnico. No cambia datos ni permisos.';

/**
 * P01 v3: lo que agrega el modo avanzado, pantalla por pantalla (sale de los usos reales de
 * useAvanzado / SoloAvanzado; si se agrega uno, sumarlo acá).
 */
export const DETALLE_AVANZADO: string[] = [
    'Ficha de la orden: costos y margen de la orden, historial del pacto con el cliente y tiempo por etapa.',
    'Caja: filtros por tipo de movimiento y por usuario.',
    'Contabilidad: todas las vistas (en simple quedan libro diario, sumas y saldos y conciliación).',
    'Costos: historial de costos registrados.',
    'Informes: evolución de 12 meses y flujo por tipo de movimiento.',
    'Rendimiento: gráfico por día, semana o mes.',
    'Simulador: opciones, columnas e historiales completos.',
];

export function useModo(): Modo {
    const modo = usePage().props.modo as Modo | undefined;
    return modo === 'simple' ? 'simple' : 'avanzado';
}

export function useAvanzado(): boolean {
    return useModo() === 'avanzado';
}

export function cambiarModo(modo: Modo): void {
    router.put(route('panel.preferencias.modo'), { modo }, { preserveScroll: true, preserveState: true });
}

/**
 * Muestra su contenido solo en modo avanzado. Con «aviso», en modo simple deja una línea que
 * explica qué hay oculto y permite pasar al modo avanzado.
 */
export function SoloAvanzado({ children, aviso }: { children: ReactNode; aviso?: string }) {
    const avanzado = useAvanzado();
    if (avanzado) return <>{children}</>;
    if (!aviso) return null;
    return (
        <p className="flex flex-wrap items-center gap-x-2 rounded-xl border border-dashed border-gray-300 px-4 py-2 text-xs text-gray-500">
            <Layers className="size-3.5" aria-hidden />
            {aviso}
            <button type="button" onClick={() => cambiarModo('avanzado')} className="font-medium text-brand-600 hover:underline">
                Ver en modo avanzado
            </button>
        </p>
    );
}

/** Lo contrario: solo en modo simple (por ejemplo, una ayuda breve). */
export function SoloSimple({ children }: { children: ReactNode }) {
    return useAvanzado() ? null : <>{children}</>;
}

/** P01 v3: botón «?» con la explicación del modo (se cierra con Escape o tocando afuera). */
export function AyudaModo() {
    const [abierta, setAbierta] = useState(false);
    const caja = useRef<HTMLDivElement>(null);
    const id = useId();
    useEffect(() => {
        if (!abierta) return;
        const fuera = (e: MouseEvent) => {
            if (caja.current && !caja.current.contains(e.target as Node)) setAbierta(false);
        };
        const tecla = (e: KeyboardEvent) => e.key === 'Escape' && setAbierta(false);
        document.addEventListener('mousedown', fuera);
        document.addEventListener('keydown', tecla);
        return () => {
            document.removeEventListener('mousedown', fuera);
            document.removeEventListener('keydown', tecla);
        };
    }, [abierta]);
    return (
        <div ref={caja} className="relative">
            <button
                type="button"
                onClick={() => setAbierta(!abierta)}
                aria-expanded={abierta}
                aria-controls={id}
                aria-label="Qué cambia entre Simple y Avanzado"
                title="Qué cambia entre Simple y Avanzado"
                className="flex size-8 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-gray-700"
            >
                <HelpCircle className="size-4" aria-hidden />
            </button>
            {abierta && (
                <div
                    id={id}
                    role="dialog"
                    aria-label="Modo Simple y Avanzado"
                    className="absolute right-0 z-40 mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-xl border border-gray-200 bg-white p-4 text-left text-xs text-gray-700 shadow-theme-lg"
                >
                    <p className="text-sm font-semibold text-gray-800">Simple o Avanzado</p>
                    <p className="mt-1">{RESUMEN_MODO}</p>
                    <p className="mt-2 font-medium text-gray-800">Avanzado agrega:</p>
                    <ul className="mt-1 list-disc space-y-1 pl-4">
                        {DETALLE_AVANZADO.map((d) => (
                            <li key={d}>{d}</li>
                        ))}
                    </ul>
                    <p className="mt-2 text-gray-500">Se guarda para tu usuario: los demás eligen el suyo.</p>
                </div>
            )}
        </div>
    );
}

/** Interruptor compacto Simple | Avanzado (encabezado y Preferencias). */
export function InterruptorModo({ className = '' }: { className?: string }) {
    const modo = useModo();
    return (
        <div
            role="radiogroup"
            aria-label="Modo de la interfaz"
            className={`inline-flex rounded-lg border border-gray-200 bg-gray-50 p-0.5 ${className}`}
        >
            {(['simple', 'avanzado'] as const).map((m) => (
                <button
                    key={m}
                    type="button"
                    role="radio"
                    aria-checked={modo === m}
                    onClick={() => modo !== m && cambiarModo(m)}
                    title={
                        m === 'simple'
                            ? 'Simple: oculta costos y detalle técnico. No cambia datos ni permisos.'
                            : 'Avanzado: muestra costos, detalle contable, historiales y gráficos. No cambia datos ni permisos.'
                    }
                    className={`rounded-md px-2.5 py-1 text-xs font-medium ${modo === m ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-500 hover:text-gray-700'}`}
                >
                    {m === 'simple' ? 'Simple' : 'Avanzado'}
                </button>
            ))}
        </div>
    );
}
