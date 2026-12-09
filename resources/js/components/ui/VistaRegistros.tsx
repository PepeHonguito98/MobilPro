/**
 * Modos de vista comunes a los listados (como el menú «Ver» del explorador de archivos):
 * Iconos muy grandes, grandes, medianos y pequeños, Lista, Detalles, Mosaicos y Contenido.
 *
 * Cada página convierte sus filas en `Registro` (título, ícono o foto, datos) una sola vez
 * y este componente las dibuja en el modo elegido. «Detalles» es la tabla propia de cada
 * página (con sus columnas y orden), y una página puede dar su propia tarjeta para
 * «Mosaicos» (órdenes). El modo se recuerda por listado en este equipo (localStorage).
 * Solo usa clases del tema: respeta los colores de la marca y el modo oscuro.
 */
import { Link } from '@inertiajs/react';
import { Grid2x2, Grid3x3, LayoutGrid, LayoutList, List, Rows3, Square, Table2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';

export type ModoVista = 'iconos-xl' | 'iconos-g' | 'iconos-m' | 'iconos-p' | 'lista' | 'detalles' | 'mosaicos' | 'contenido';

export const MODOS_VISTA: { valor: ModoVista; texto: string; icono: ReactNode }[] = [
    { valor: 'iconos-xl', texto: 'Iconos muy grandes', icono: <Square className="size-4" aria-hidden="true" /> },
    { valor: 'iconos-g', texto: 'Iconos grandes', icono: <Grid2x2 className="size-4" aria-hidden="true" /> },
    { valor: 'iconos-m', texto: 'Iconos medianos', icono: <Grid3x3 className="size-4" aria-hidden="true" /> },
    { valor: 'iconos-p', texto: 'Iconos pequeños', icono: <LayoutGrid className="size-4" aria-hidden="true" /> },
    { valor: 'lista', texto: 'Lista', icono: <List className="size-4" aria-hidden="true" /> },
    { valor: 'detalles', texto: 'Detalles', icono: <Table2 className="size-4" aria-hidden="true" /> },
    { valor: 'mosaicos', texto: 'Mosaicos', icono: <LayoutList className="size-4" aria-hidden="true" /> },
    { valor: 'contenido', texto: 'Contenido', icono: <Rows3 className="size-4" aria-hidden="true" /> },
];

const VALIDOS = MODOS_VISTA.map((m) => m.valor);

/** Equivalencias de vistas anteriores guardadas en el equipo (inventario y equipos). */
const ANTERIORES: Record<string, ModoVista> = { compacta: 'lista', tabla: 'detalles', extendida: 'detalles' };

export type Registro = {
    id: number | string;
    /** Texto para lectores de pantalla y para los modos de íconos. */
    titulo: string;
    /** Contenido rico del título (opcional; si no, se usa `titulo`). */
    tituloNodo?: ReactNode;
    subtitulo?: ReactNode;
    /** Ícono de la clasificación (se usa si no hay foto). */
    icono: ReactNode;
    imagen?: string | null;
    /** Clase de color de un punto de estado (ej. bg-green-500). */
    punto?: { clase: string; texto: string } | null;
    etiquetas?: { texto: string; clase?: string }[];
    /** Dato destacado a la derecha (precio, total). */
    destacado?: ReactNode;
    datos?: { etiqueta: string; valor: ReactNode }[];
    descripcion?: ReactNode;
    href?: string;
    onAbrir?: () => void;
};

/** Modo elegido para un listado, recordado en este equipo. Empieza con el predeterminado (igual en servidor y navegador). */
export function useModoVista(listado: string, predeterminado: ModoVista, claveAnterior?: string): [ModoVista, (m: ModoVista) => void] {
    const clave = `mobilpro.vista.${listado}`;
    const [modo, setModo] = useState<ModoVista>(predeterminado);
    useEffect(() => {
        try {
            const guardado = window.localStorage.getItem(clave) ?? (claveAnterior ? window.localStorage.getItem(claveAnterior) : null);
            const valor = guardado ? (ANTERIORES[guardado] ?? guardado) : null;
            if (valor && (VALIDOS as string[]).includes(valor)) setModo(valor as ModoVista);
        } catch {
            // Sin almacenamiento local: vale el predeterminado.
        }
    }, [clave, claveAnterior]);
    const cambiar = (m: ModoVista) => {
        setModo(m);
        try {
            window.localStorage.setItem(clave, m);
        } catch {
            // Sin almacenamiento local: el modo vale solo para esta visita.
        }
    };
    return [modo, cambiar];
}

/** Botón «Ver» con los ocho modos. */
export function SelectorVista({ modo, onCambiar }: { modo: ModoVista; onCambiar: (m: ModoVista) => void }) {
    const [abierto, setAbierto] = useState(false);
    const caja = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!abierto) return;
        const afuera = (e: MouseEvent) => !caja.current?.contains(e.target as Node) && setAbierto(false);
        const escape = (e: KeyboardEvent) => e.key === 'Escape' && setAbierto(false);
        document.addEventListener('mousedown', afuera);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('mousedown', afuera);
            document.removeEventListener('keydown', escape);
        };
    }, [abierto]);
    const actual = MODOS_VISTA.find((m) => m.valor === modo) ?? MODOS_VISTA[4];

    return (
        <div ref={caja} className="relative">
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                aria-haspopup="true"
                aria-expanded={abierto}
                title={`Ver: ${actual.texto}`}
                className="inline-flex h-10 items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs hover:bg-gray-50"
            >
                {actual.icono}
                <span className="hidden md:inline">{actual.texto}</span>
                <span className="sr-only md:hidden">Ver: {actual.texto}</span>
            </button>
            {abierto && (
                <div
                    role="radiogroup"
                    aria-label="Ver"
                    className="absolute right-0 z-30 mt-2 w-56 rounded-xl border border-gray-200 bg-white p-1.5 shadow-theme-lg"
                >
                    {MODOS_VISTA.map((m) => (
                        <button
                            key={m.valor}
                            type="button"
                            role="radio"
                            aria-checked={m.valor === modo}
                            onClick={() => {
                                onCambiar(m.valor);
                                setAbierto(false);
                            }}
                            className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-sm ${
                                m.valor === modo ? 'bg-brand-50 font-medium text-brand-700' : 'text-gray-700 hover:bg-gray-50'
                            }`}
                        >
                            {m.icono}
                            {m.texto}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

/** Contenedor que abre el registro (enlace o botón). */
function Abrir({ r, className, children }: { r: Registro; className: string; children: ReactNode }) {
    const foco = 'focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:outline-none';
    if (r.href) {
        return (
            <Link href={r.href} className={`${className} ${foco}`}>
                {children}
            </Link>
        );
    }
    if (r.onAbrir) {
        return (
            <button type="button" onClick={r.onAbrir} className={`${className} ${foco} text-left`}>
                {children}
            </button>
        );
    }
    return <div className={className}>{children}</div>;
}

/** Foto o ícono en un cuadro del tamaño pedido. */
function Figura({ r, tamano, icono }: { r: Registro; tamano: string; icono: string }) {
    return (
        <span className={`relative flex shrink-0 items-center justify-center overflow-hidden rounded-xl bg-brand-50 text-brand-600 ${tamano}`}>
            {r.imagen ? (
                <img src={r.imagen} alt="" loading="lazy" decoding="async" className="size-full object-cover" />
            ) : (
                <span className={`flex items-center justify-center [&>svg]:size-full ${icono}`}>{r.icono}</span>
            )}
            {r.punto && (
                <span
                    role="img"
                    aria-label={r.punto.texto}
                    title={r.punto.texto}
                    className={`absolute right-1 bottom-1 size-2.5 rounded-full ring-2 ring-white ${r.punto.clase}`}
                />
            )}
        </span>
    );
}

function Etiquetas({ r }: { r: Registro }) {
    if (!r.etiquetas?.length) return null;
    return (
        <span className="flex flex-wrap gap-1">
            {r.etiquetas.map((e) => (
                <span key={e.texto} className={`rounded px-1.5 py-0.5 text-[11px] font-medium ${e.clase ?? 'bg-gray-100 text-gray-700'}`}>
                    {e.texto}
                </span>
            ))}
        </span>
    );
}

const ICONOS: Record<'iconos-xl' | 'iconos-g' | 'iconos-m', { grilla: string; figura: string; icono: string; texto: string }> = {
    'iconos-xl': { grilla: 'grid-cols-[repeat(auto-fill,minmax(11rem,1fr))]', figura: 'size-36', icono: 'size-16', texto: 'text-sm' },
    'iconos-g': { grilla: 'grid-cols-[repeat(auto-fill,minmax(8.5rem,1fr))]', figura: 'size-24', icono: 'size-11', texto: 'text-sm' },
    'iconos-m': { grilla: 'grid-cols-[repeat(auto-fill,minmax(6.5rem,1fr))]', figura: 'size-14', icono: 'size-7', texto: 'text-xs' },
};

type Props = {
    modo: ModoVista;
    registros: Registro[];
    /** Tabla propia de la página para «Detalles». */
    detalles: ReactNode;
    /** Tarjeta propia para «Mosaicos» (si no, la común). */
    mosaico?: (indice: number) => ReactNode;
    vacio?: string;
};

export default function VistaRegistros({ modo, registros, detalles, mosaico, vacio = 'No hay registros con estos filtros.' }: Props) {
    if (modo === 'detalles') return <>{detalles}</>;
    if (registros.length === 0) return <p className="px-4 py-10 text-center text-sm text-gray-500">{vacio}</p>;

    if (modo === 'iconos-xl' || modo === 'iconos-g' || modo === 'iconos-m') {
        const t = ICONOS[modo];
        return (
            <ul className={`grid gap-2 p-3 md:p-4 ${t.grilla}`}>
                {registros.map((r) => (
                    <li key={r.id}>
                        <Abrir r={r} className="flex h-full w-full flex-col items-center gap-2 rounded-xl p-2 text-center hover:bg-gray-50">
                            <Figura r={r} tamano={t.figura} icono={t.icono} />
                            <span className={`line-clamp-3 font-medium break-words text-gray-800 ${t.texto}`}>{r.titulo}</span>
                            {modo !== 'iconos-m' && r.destacado && <span className="text-xs text-gray-500 tabular-nums">{r.destacado}</span>}
                        </Abrir>
                    </li>
                ))}
            </ul>
        );
    }

    if (modo === 'iconos-p') {
        return (
            <ul className="grid grid-cols-1 gap-x-4 p-3 sm:grid-cols-2 md:p-4 lg:grid-cols-3 2xl:grid-cols-4">
                {registros.map((r) => (
                    <li key={r.id} className="min-w-0">
                        <Abrir r={r} className="flex w-full min-w-0 items-center gap-2 rounded-lg px-2 py-1.5 hover:bg-gray-50">
                            <Figura r={{ ...r, punto: null }} tamano="size-6 rounded-md" icono="size-4" />
                            <span className="truncate text-sm text-gray-800">{r.titulo}</span>
                        </Abrir>
                    </li>
                ))}
            </ul>
        );
    }

    if (modo === 'lista') {
        return (
            <ul className="divide-y divide-gray-100">
                {registros.map((r) => (
                    <li key={r.id}>
                        <Abrir r={r} className="flex w-full items-start gap-3 px-4 py-3 hover:bg-gray-50 sm:px-6">
                            <Figura r={r} tamano="size-9 rounded-lg" icono="size-5" />
                            <span className="min-w-0 flex-1">
                                <span className="block text-sm break-words text-gray-800">{r.tituloNodo ?? r.titulo}</span>
                                {r.subtitulo && <span className="block truncate text-xs text-gray-500">{r.subtitulo}</span>}
                            </span>
                            {r.destacado && (
                                <span className="shrink-0 text-right text-sm font-medium whitespace-nowrap text-gray-800 tabular-nums">
                                    {r.destacado}
                                </span>
                            )}
                        </Abrir>
                    </li>
                ))}
            </ul>
        );
    }

    if (modo === 'mosaicos') {
        return (
            <ul className="grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 md:p-5 2xl:grid-cols-3">
                {registros.map((r, i) => (
                    <li key={r.id}>
                        {mosaico ? (
                            mosaico(i)
                        ) : (
                            <Abrir
                                r={r}
                                className="flex h-full w-full items-start gap-3 rounded-xl border border-gray-200 bg-white p-3 transition-shadow hover:shadow-theme-md"
                            >
                                <Figura r={r} tamano="size-14" icono="size-7" />
                                <span className="flex min-w-0 flex-1 flex-col gap-1">
                                    <span className="text-sm font-semibold break-words text-gray-800">{r.tituloNodo ?? r.titulo}</span>
                                    {r.subtitulo && <span className="truncate text-xs text-gray-500">{r.subtitulo}</span>}
                                    <Etiquetas r={r} />
                                    {r.destacado && <span className="text-sm font-semibold text-gray-900 tabular-nums">{r.destacado}</span>}
                                </span>
                            </Abrir>
                        )}
                    </li>
                ))}
            </ul>
        );
    }

    // Contenido: una fila amplia por registro, con descripción y datos a la derecha.
    return (
        <ul className="divide-y divide-gray-100">
            {registros.map((r) => (
                <li key={r.id}>
                    <Abrir r={r} className="flex w-full flex-col gap-3 px-4 py-4 hover:bg-gray-50 sm:flex-row sm:items-start sm:px-6">
                        <span className="flex min-w-0 flex-1 gap-3">
                            <Figura r={r} tamano="size-16" icono="size-8" />
                            <span className="flex min-w-0 flex-1 flex-col gap-1">
                                <span className="text-base font-semibold break-words text-gray-800">{r.tituloNodo ?? r.titulo}</span>
                                {r.subtitulo && <span className="text-sm text-gray-500">{r.subtitulo}</span>}
                                <Etiquetas r={r} />
                                {r.descripcion && <span className="line-clamp-2 text-sm text-gray-600">{r.descripcion}</span>}
                            </span>
                        </span>
                        {(r.datos?.length || r.destacado) && (
                            <dl className="grid shrink-0 grid-cols-2 gap-x-4 gap-y-1 text-sm sm:w-64">
                                {r.destacado && (
                                    <div className="col-span-2 text-right text-base font-semibold text-gray-900 tabular-nums">{r.destacado}</div>
                                )}
                                {r.datos?.map((d) => (
                                    <div key={d.etiqueta} className="contents">
                                        <dt className="text-gray-500">{d.etiqueta}</dt>
                                        <dd className="text-right text-gray-800 tabular-nums">{d.valor}</dd>
                                    </div>
                                ))}
                            </dl>
                        )}
                    </Abrir>
                </li>
            ))}
        </ul>
    );
}
