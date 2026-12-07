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
import { Layers } from 'lucide-react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';

export type Modo = 'simple' | 'avanzado';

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
                    title={m === 'simple' ? 'Modo simple: lo esencial de cada pantalla' : 'Modo avanzado: todos los detalles, filtros e informes'}
                    className={`rounded-md px-2.5 py-1 text-xs font-medium ${modo === m ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-500 hover:text-gray-700'}`}
                >
                    {m === 'simple' ? 'Simple' : 'Avanzado'}
                </button>
            ))}
        </div>
    );
}
