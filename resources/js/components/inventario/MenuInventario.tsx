/**
 * Menú de acciones y configuración del listado de inventario (botón con engranaje).
 *
 * No ocupa espacio en la lista: todo queda dentro de un panel desplegable.
 * - Acciones: "Nuevo artículo" (formulario de alta existente).
 * - Vista: "Compacta" (estado, nombre y precio; pensada para celulares) o "Tabla" (columnas).
 * - Configuración de tabla: casillas para mostrar u ocultar columnas de la vista "Tabla" (modo Detalles).
 *   La columna obligatoria (Artículo) siempre se ve. La elección solo avisa con
 *   onCambiarColumnas(); la página la aplica y Laravel la guarda en las preferencias
 *   del usuario (las mismas que antes).
 */
import { Link } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

/** bloqueada: columna que exige una capacidad que el usuario no tiene (se ve con candado, no se puede elegir).
 * fija: siempre visible, no se puede ocultar (costo y ganancia para quien ve costos). */
export type ColumnaDisponible = { clave: string; titulo: string; bloqueada?: boolean; fija?: boolean };
export type Vista = 'compacta' | 'tabla';

type Props = {
    /** null: el usuario no puede crear (etapa 16A), no se muestra la opción. */
    urlNuevo: string | null;
    /** Importador de herramientas (solo quien edita inventario); null: no se muestra. */
    urlImportarHerramientas?: string | null;
    /** Opcional: el inventario usa el botón «Ver» común (VistaRegistros) en lugar de esto. */
    vista?: Vista;
    onCambiarVista?: (vista: Vista) => void;
    disponibles: ColumnaDisponible[];
    obligatoria: string;
    visibles: string[];
    onCambiarColumnas: (visibles: string[]) => void;
};

const VISTAS: { valor: Vista; texto: string }[] = [
    { valor: 'compacta', texto: 'Compacta' },
    { valor: 'tabla', texto: 'Tabla' },
];

export default function MenuInventario({ urlNuevo, urlImportarHerramientas, vista, onCambiarVista, disponibles, obligatoria, visibles, onCambiarColumnas }: Props) {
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

    /** Marca o desmarca una columna, respetando el orden de la tabla. */
    const alternar = (clave: string) => {
        const nuevas = visibles.includes(clave) ? visibles.filter((c) => c !== clave) : [...visibles, clave];
        onCambiarColumnas(disponibles.map((d) => d.clave).filter((c) => c === obligatoria || nuevas.includes(c)));
    };

    return (
        <div ref={contenedor} className="relative ml-auto sm:ml-0">
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                aria-haspopup="true"
                aria-expanded={abierto}
                aria-label="Acciones y configuración"
                title="Acciones y configuración"
                className="inline-flex size-10 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 shadow-theme-xs hover:bg-gray-50 hover:text-gray-800"
            >
                {/* Engranaje */}
                <svg className="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
                    <path
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        d="M10.3 4.3c.4-1.7 3-1.7 3.4 0a1.7 1.7 0 0 0 2.6 1.1c1.5-.9 3.3.8 2.4 2.4a1.7 1.7 0 0 0 1 2.5c1.8.4 1.8 3 0 3.4a1.7 1.7 0 0 0-1 2.6c.9 1.5-.9 3.3-2.4 2.4a1.7 1.7 0 0 0-2.6 1c-.4 1.8-3 1.8-3.4 0a1.7 1.7 0 0 0-2.5-1c-1.6.9-3.3-.9-2.4-2.4a1.7 1.7 0 0 0-1.1-2.6c-1.7-.4-1.7-3 0-3.4a1.7 1.7 0 0 0 1.1-2.5c-.9-1.6.8-3.3 2.4-2.4a1.7 1.7 0 0 0 2.5-1.1Z"
                    />
                    <circle cx="12" cy="12" r="3" />
                </svg>
            </button>

            {abierto && (
                <div className="absolute right-0 z-30 mt-2 max-h-[75dvh] w-64 overflow-y-auto rounded-xl border border-gray-200 bg-white p-2 shadow-theme-lg">
                    {/* Acciones */}
                    {urlNuevo && (
                        <Link
                            href={urlNuevo}
                            className="flex items-center gap-2 rounded-lg px-2.5 py-2 text-sm font-medium text-brand-600 hover:bg-brand-50"
                        >
                            <span aria-hidden="true" className="text-base leading-none">
                                +
                            </span>
                            Nuevo artículo
                        </Link>
                    )}
                    {urlImportarHerramientas && (
                        <Link href={urlImportarHerramientas} className="flex items-center gap-2 rounded-lg px-2.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                            Importar herramientas
                        </Link>
                    )}

                    {/* Vista */}
                    {vista && onCambiarVista && (
                        <div className="mt-2 border-t border-gray-100 pt-2">
                            <p className="px-2.5 pb-1.5 text-xs font-semibold tracking-wide text-gray-500 uppercase">Vista</p>
                            <div role="radiogroup" aria-label="Vista del listado" className="grid grid-cols-2 gap-1 px-2.5 pb-1">
                                {VISTAS.map((v) => (
                                    <button
                                        key={v.valor}
                                        type="button"
                                        role="radio"
                                        aria-checked={vista === v.valor}
                                        onClick={() => onCambiarVista(v.valor)}
                                        className={`rounded-lg border px-2 py-1.5 text-sm ${
                                            vista === v.valor
                                                ? 'border-brand-300 bg-brand-50 font-medium text-brand-700'
                                                : 'border-gray-200 text-gray-600 hover:bg-gray-50'
                                        }`}
                                    >
                                        {v.texto}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Configuración de tabla */}
                    <div className="mt-2 border-t border-gray-100 pt-2">
                        <p className="px-2.5 text-xs font-semibold tracking-wide text-gray-500 uppercase">Configuración de tabla</p>
                        <p className="px-2.5 pb-1.5 text-xs text-gray-400">
                            Columnas de la vista Tabla ({visibles.length}/{disponibles.length})
                        </p>
                        {disponibles.map((c) => {
                            const fija = c.clave === obligatoria || Boolean(c.fija);
                            const bloqueada = Boolean(c.bloqueada);
                            return (
                                <label
                                    key={c.clave}
                                    title={bloqueada ? 'Solo Socio y Programador' : undefined}
                                    className={`flex items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm ${fija || bloqueada ? 'text-gray-400' : 'cursor-pointer text-gray-700 hover:bg-gray-50'}`}
                                >
                                    <input
                                        type="checkbox"
                                        checked={fija || (!bloqueada && visibles.includes(c.clave))}
                                        disabled={fija || bloqueada}
                                        onChange={() => alternar(c.clave)}
                                        className="size-4 accent-brand-500"
                                    />
                                    {c.titulo}
                                    {fija && <span className="ml-auto text-xs">siempre</span>}
                                    {bloqueada && (
                                        <span className="ml-auto inline-flex items-center gap-1 text-xs">
                                            <Lock className="size-3.5" aria-hidden="true" />
                                            Bloqueada
                                        </span>
                                    )}
                                </label>
                            );
                        })}
                    </div>
                </div>
            )}
        </div>
    );
}
