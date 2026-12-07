/**
 * Filtros — panel de filtros plegable (etapa 14), el mismo en todas las pantallas.
 *
 * - Empieza cerrado: solo se ve el botón «Filtros» (y el buscador, si la pantalla tiene).
 * - Con filtros aplicados, el botón muestra cuántos hay; «Limpiar» los quita todos.
 * - Los filtros se aplican al cambiarlos, como antes, y quedan en la dirección de la
 *   página: se conservan mientras el usuario trabaja en esa pantalla.
 * - El contenido no se desmonta al cerrar (con `inert` no se puede tabular adentro).
 *
 * No es para formularios de carga: los datos de una operación siguen siempre visibles.
 */
import { ChevronDown, Funnel, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { useId, useState } from 'react';

type Props = {
    /** Cantidad de filtros aplicados (0 = ninguno). */
    activos: number;
    onLimpiar?: () => void;
    /** Buscador u otros controles que quedan siempre visibles, a la izquierda del botón. */
    buscador?: ReactNode;
    /** Botones de la pantalla a la derecha (por ejemplo, columnas visibles). */
    extra?: ReactNode;
    children: ReactNode;
    className?: string;
};

export default function Filtros({ activos, onLimpiar, buscador, extra, children, className = '' }: Props) {
    const [abierto, setAbierto] = useState(false);
    const id = useId();

    return (
        <div className={className}>
            <div className="flex flex-wrap items-center gap-2">
                {buscador && <div className="min-w-0 flex-1 basis-56">{buscador}</div>}
                <button
                    type="button"
                    onClick={() => setAbierto(!abierto)}
                    aria-expanded={abierto}
                    aria-controls={id}
                    className={`inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border px-3 text-sm font-medium shadow-theme-xs transition-colors ${
                        activos > 0
                            ? 'border-brand-300 bg-brand-50 text-brand-700 hover:bg-brand-100'
                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                    }`}
                >
                    <Funnel className="size-4" aria-hidden />
                    Filtros
                    {activos > 0 && (
                        <span
                            className="rounded-full bg-brand-500 px-1.5 text-[11px] leading-5 font-semibold text-white"
                            aria-label={`${activos} aplicados`}
                        >
                            {activos}
                        </span>
                    )}
                    <ChevronDown className={`size-4 transition-transform duration-200 ${abierto ? 'rotate-180' : ''}`} aria-hidden />
                </button>
                {activos > 0 && onLimpiar && !abierto && (
                    <button
                        type="button"
                        onClick={onLimpiar}
                        className="inline-flex h-10 shrink-0 items-center gap-1 rounded-lg px-2 text-sm text-gray-500 hover:bg-gray-100 hover:text-gray-700"
                    >
                        <X className="size-4" aria-hidden />
                        Limpiar
                    </button>
                )}
                {extra}
            </div>
            <div
                id={id}
                className={`grid transition-[grid-template-rows] duration-200 ease-out ${abierto ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'}`}
                inert={!abierto}
            >
                <div className="overflow-hidden">
                    <div className="mt-3 rounded-xl border border-gray-200 bg-gray-50/70 p-3 sm:p-4">
                        {children}
                        <div className="mt-3 flex flex-wrap items-center justify-end gap-2 border-t border-gray-200 pt-3">
                            {onLimpiar && (
                                <button
                                    type="button"
                                    onClick={onLimpiar}
                                    disabled={activos === 0}
                                    className="rounded-lg px-3 py-1.5 text-sm text-gray-600 hover:bg-white disabled:opacity-40"
                                >
                                    Limpiar filtros
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setAbierto(false)}
                                className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                            >
                                Listo
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}

/** Cuenta los filtros aplicados de un objeto de filtros (ignora los vacíos y los indicados). */
export function contarFiltros(filtros: Record<string, unknown>, ignorar: string[] = []): number {
    return Object.entries(filtros).filter(([k, v]) => !ignorar.includes(k) && v !== '' && v !== null && v !== undefined && v !== false).length;
}
