/**
 * Selector "Año de lanzamiento desde" con aspecto de calendario de AÑOS
 * (sin días ni meses). Lo usa el catálogo de dispositivos.
 *
 * - Botón con el valor actual; al tocarlo se abre una cuadrícula de años en orden.
 * - Años con dispositivos: habilitados. Años sin ninguno: en gris, no se pueden elegir.
 * - "Todos" (arriba) quita la selección. "Unknown" (al final) muestra solo los sin año.
 * - Elegir un año muestra ese año en adelante; los "Unknown" siguen incluidos
 *   (Laravel los ordena siempre al final de la lista).
 *
 * Solo dibuja y avisa la elección con onElegir(): el filtrado lo hace Laravel
 * (DispositivoController::index, que también manda los datos del calendario).
 */
import { useEffect, useRef, useState } from 'react';

export type Calendario = {
    anios: { anio: number; total: number }[]; // en orden, con los años vacíos incluidos
    unknown: number; // cantidad de dispositivos sin año
};

/** '' = todos · número = desde ese año · 'unknown' = solo los sin año. */
export type ValorDesde = number | '' | 'unknown';

type Props = {
    calendario: Calendario;
    valor: ValorDesde;
    onElegir: (valor: ValorDesde) => void;
    /** "Ocultar modelos sin fecha" activo: la opción Unknown se deshabilita (tiene prioridad). */
    unknownOculto?: boolean;
};

const celdaBase =
    'h-9 rounded-lg text-sm tabular-nums transition-colors focus:outline-none focus-visible:ring-3 focus-visible:ring-brand-500/20';

/** Clases de una celda según esté elegida, habilitada o deshabilitada. */
function claseCelda(elegida: boolean, habilitada: boolean): string {
    if (elegida) {
        return `${celdaBase} bg-brand-500 font-medium text-white`;
    }
    if (!habilitada) {
        return `${celdaBase} cursor-not-allowed bg-gray-50 text-gray-300`;
    }
    return `${celdaBase} text-gray-700 hover:bg-brand-50 hover:text-brand-600`;
}

export default function CalendarioAnios({ calendario, valor, onElegir, unknownOculto = false }: Props) {
    const [abierto, setAbierto] = useState(false);
    const contenedor = useRef<HTMLDivElement>(null);

    // Cerrar al hacer clic afuera o con Escape.
    useEffect(() => {
        if (!abierto) {
            return;
        }
        const clicAfuera = (e: MouseEvent) => {
            if (!contenedor.current?.contains(e.target as Node)) {
                setAbierto(false);
            }
        };
        const escape = (e: KeyboardEvent) => e.key === 'Escape' && setAbierto(false);
        document.addEventListener('mousedown', clicAfuera);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('mousedown', clicAfuera);
            document.removeEventListener('keydown', escape);
        };
    }, [abierto]);

    const elegir = (v: ValorDesde) => {
        setAbierto(false);
        onElegir(v);
    };

    const etiqueta = valor === '' ? 'todos' : valor === 'unknown' ? 'Unknown' : String(valor);

    return (
        <div ref={contenedor} className="relative">
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                aria-haspopup="dialog"
                aria-expanded={abierto}
                aria-label="Año de lanzamiento desde"
                className="flex h-10 w-full items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white px-3 text-left text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none"
            >
                <span className="truncate">
                    <span className="text-gray-500">Año de lanzamiento desde: </span>
                    <span className={valor === '' ? undefined : 'font-medium text-brand-600'}>{etiqueta}</span>
                </span>
                <svg className="size-4 shrink-0 text-gray-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path d="M5.5 2a1 1 0 0 1 1 1v1h7V3a1 1 0 1 1 2 0v1h.5A2 2 0 0 1 18 6v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h.5V3a1 1 0 0 1 1-1ZM4 8v8h12V8H4Z" />
                </svg>
            </button>

            {abierto && (
                <div
                    role="dialog"
                    aria-label="Elegir año de lanzamiento"
                    className="absolute left-0 z-30 mt-2 w-72 rounded-xl border border-gray-200 bg-white p-3 shadow-theme-lg"
                >
                    <button
                        type="button"
                        onClick={() => elegir('')}
                        aria-pressed={valor === ''}
                        className={`${claseCelda(valor === '', true)} mb-2 w-full`}
                    >
                        Todos
                    </button>

                    {/* Cuadrícula de años, del más viejo al más nuevo. */}
                    <div className="grid grid-cols-4 gap-1.5">
                        {calendario.anios.map(({ anio, total }) => (
                            <button
                                key={anio}
                                type="button"
                                disabled={total === 0}
                                onClick={() => elegir(anio)}
                                aria-pressed={valor === anio}
                                title={total === 0 ? `${anio}: sin dispositivos` : `${anio}: ${total} dispositivos`}
                                className={claseCelda(valor === anio, total > 0)}
                            >
                                {anio}
                            </button>
                        ))}
                    </div>

                    {/* Unknown siempre al final. */}
                    <button
                        type="button"
                        disabled={calendario.unknown === 0 || unknownOculto}
                        onClick={() => elegir('unknown')}
                        aria-pressed={valor === 'unknown'}
                        title={
                            unknownOculto
                                ? 'Oculto por "Ocultar modelos sin fecha"'
                                : `Sin año confiable: ${calendario.unknown} dispositivos`
                        }
                        className={`${claseCelda(valor === 'unknown', calendario.unknown > 0 && !unknownOculto)} mt-2 w-full`}
                    >
                        Unknown
                    </button>

                    <p className="mt-2 text-xs text-gray-400">
                        {unknownOculto
                            ? 'Al elegir un año se muestran ese año y los siguientes (los Unknown están ocultos).'
                            : 'Al elegir un año se muestran ese año y los siguientes; los Unknown quedan al final.'}
                    </p>
                </div>
            )}
        </div>
    );
}
