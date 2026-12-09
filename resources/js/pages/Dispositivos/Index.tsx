/**
 * Catálogo de dispositivos (/panel/dispositivos).
 *
 * Lo renderiza DispositivoController::index(). La búsqueda (modelo o código
 * técnico), los filtros y la paginación los resuelve Laravel.
 *
 * "Año de lanzamiento desde" (calendario de años, CalendarioAnios.tsx): muestra
 * los modelos de ese año en adelante y, además, los de año desconocido
 * ("Unknown"), que nunca se ocultan y van siempre al final de la lista.
 * Elegir "Unknown" en el calendario muestra solo los que no tienen año.
 *
 * "Ocultar modelos sin fecha" excluye los Unknown y tiene prioridad sobre el
 * calendario (con él activo, la opción Unknown del calendario se deshabilita).
 * "Orden": predeterminado (marca y modelo), más nuevos o más antiguos primero;
 * en todos los casos los Unknown quedan al final.
 * "Activo" es automático: un dispositivo está activo si algún módulo lo usa.
 * El año se muestra al lado del nombre ("Galaxy A13 — 2022"); el nombre
 * guardado no cambia.
 *
 * Dos vistas (menú del engranaje; se recuerdan por usuario):
 * - "Compacta" (predeterminada, para celulares): punto de stock, modelo con su marca y
 *   precio. Sin desplazamiento horizontal. Stock y precio son del inventario COMERCIAL
 *   de equipos para la venta, que todavía no existe: hasta entonces el punto es neutro
 *   (gris, hueco) y el precio dice "A definir". Nunca se usan el stock, el precio ni las
 *   compatibilidades de los módulos.
 *   Cuando haya datos: verde = stock > mínimo · amarillo = 1..mínimo · rojo = 0.
 * - "Extendida": la tabla técnica (marca, modelo y año, códigos, artículos, estado),
 *   con las columnas elegidas en "Configuración de tabla".
 * Búsqueda siempre visible; los filtros, el calendario y el orden van en el panel "Filtros".
 */
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import CalendarioAnios from '@/components/dispositivos/CalendarioAnios';
import type { Calendario, ValorDesde } from '@/components/dispositivos/CalendarioAnios';
import MenuDispositivos from '@/components/dispositivos/MenuDispositivos';
import type { ColumnaDisponible, VistaDispositivos } from '@/components/dispositivos/MenuDispositivos';
import FiltrosPanel from '@/components/ui/Filtros';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import type { Paginado } from '@/types/inventario';

/** Una fila tal como la manda DispositivoController::index(). */
type Dispositivo = {
    id: number;
    marca: string;
    modelo: string;
    anio: number | null; // año de lanzamiento; null = "Unknown"
    codigos: string[];
    activo: boolean;
    articulos: number; // cantidad de artículos del inventario compatibles
    nombre: string; // modelo con su marca (vista compacta)
    // Inventario comercial de equipos (todavía sin datos: null). No son datos de módulos.
    stock: number | null;
    stock_minimo: number | null;
    precio: number | null;
    /** P01 v3: clave del tipo de equipo (null = se deduce del modelo). */
    tipo_equipo?: string | null;
};

/** P01 v3: nombre de cada tipo (si el servidor no manda «tipos»). */
const NOMBRE_TIPO: Record<string, string> = {
    celular: 'Celular',
    tablet: 'Tablet',
    reloj: 'Reloj inteligente',
    laptop: 'Notebook',
    consola: 'Consola',
    televisor: 'Televisor',
    otro: 'Otro',
};

function ChipTipo({ tipo, tipos }: { tipo?: string | null; tipos: { clave: string; nombre: string }[] }) {
    if (!tipo) return null;
    const nombre = tipos.find((t) => t.clave === tipo)?.nombre ?? NOMBRE_TIPO[tipo] ?? tipo;
    return <span className="ml-2 inline-flex rounded-full bg-sky-50 px-2 py-0.5 align-middle text-xs font-medium text-sky-800">{nombre}</span>;
}

type Filtros = {
    buscar: string;
    marca: string;
    estado: '' | 'activos' | 'inactivos';
    por_pagina: number;
    desde: ValorDesde; // año de lanzamiento desde ('' = sin filtro, 'unknown' = solo sin año)
    sin_fecha: '' | '1'; // '1' = ocultar modelos sin fecha (Unknown)
    orden: '' | 'nuevos' | 'antiguos'; // '' = marca y modelo
};

type Props = {
    dispositivos: Paginado<Dispositivo>;
    marcas: { id: number; nombre: string }[];
    calendario: Calendario; // años del calendario, con cuántos dispositivos tiene cada uno
    filtros: Filtros;
    conteo: { todos: number; activos: number; inactivos: number }; // todo el catálogo
    preferencias: {
        vista: VistaDispositivos;
        columnas: { disponibles: ColumnaDisponible[]; obligatoria: string; visibles: string[] };
    };
    tipos?: { clave: string; nombre: string }[];
};

type EstadoStock = 'disponible' | 'bajo' | 'sin_stock' | 'sin_datos';

/** Estado del stock comercial; sin cantidades cargadas es neutro (no se inventa). */
const estadoStock = (d: Dispositivo): EstadoStock => {
    if (d.stock === null) {
        return 'sin_datos';
    }
    if (d.stock === 0) {
        return 'sin_stock';
    }
    return d.stock <= (d.stock_minimo ?? 0) ? 'bajo' : 'disponible';
};

const PUNTOS: Record<EstadoStock, { texto: string; clase: string }> = {
    disponible: { texto: 'Stock disponible', clase: 'bg-green-500' },
    bajo: { texto: 'Stock bajo', clase: 'bg-yellow-400' },
    sin_stock: { texto: 'Sin stock', clase: 'bg-red-500' },
    sin_datos: { texto: 'Stock comercial sin cargar', clase: 'border-2 border-gray-300 bg-white' },
};

const precioFormato = new Intl.NumberFormat('es-AR', { style: 'currency', currency: 'ARS' });

/** Vistas del selector de estado. Activo = usado por al menos un módulo del inventario. */
const VISTAS: { valor: Filtros['estado']; etiqueta: string; clave: 'todos' | 'activos' | 'inactivos'; ayuda: string }[] = [
    { valor: '', etiqueta: 'Todos', clave: 'todos', ayuda: 'Activos e inactivos' },
    { valor: 'activos', etiqueta: 'Activos', clave: 'activos', ayuda: 'Usados por al menos un módulo del inventario' },
    { valor: 'inactivos', etiqueta: 'Inactivos', clave: 'inactivos', ayuda: 'Sin ningún módulo que los use' },
];

/** Columnas de la vista extendida (las configurables + Acciones, que siempre se ve). */
const COLUMNAS_TABLA: { clave: string; titulo: string; derecha?: boolean }[] = [
    { clave: 'marca', titulo: 'Marca' },
    { clave: 'modelo', titulo: 'Modelo comercial' },
    { clave: 'codigos', titulo: 'Códigos técnicos' },
    { clave: 'articulos', titulo: 'Artículos', derecha: true },
    { clave: 'estado', titulo: 'Estado' },
    { clave: 'acciones', titulo: 'Acciones', derecha: true },
];

const inputClase =
    'h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

export default function Index({ dispositivos, marcas, calendario, filtros, conteo, preferencias, tipos = [] }: Props) {
    const { flash } = usePage().props;
    const puede = usePuede();
    const puedeEditar = puede('catalogo.editar');
    const [buscar, setBuscar] = useState(filtros.buscar);

    // Vista y columnas: se aplican al instante y se guardan en las preferencias del usuario.
    const [vista, setVista] = useState<VistaDispositivos>(preferencias.vista);
    const [visibles, setVisibles] = useState(preferencias.columnas.visibles);
    const guardarPreferencias = (datos: { vista?: VistaDispositivos; columnas?: string[] }) =>
        router.put(route('panel.preferencias.dispositivos'), datos, { preserveState: true, preserveScroll: true, only: ['preferencias'] });
    const cambiarVista = (nueva: VistaDispositivos) => {
        setVista(nueva);
        guardarPreferencias({ vista: nueva });
    };
    const cambiarColumnas = (nuevas: string[]) => {
        setVisibles(nuevas);
        guardarPreferencias({ columnas: nuevas });
    };
    const ver = (clave: string) => visibles.includes(clave);

    // Panel de filtros: empieza cerrado; abrirlo o cerrarlo no cambia los filtros.
    const filtrosActivos = [filtros.marca, filtros.estado, filtros.desde, filtros.sin_fecha, filtros.orden].filter((v) => v !== '').length;

    // Pide a Laravel la lista con los filtros nuevos (vuelve a la página 1 salvo que se indique otra).
    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        // No mandar parámetros vacíos para que la URL quede limpia.
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        router.get(route('panel.dispositivos.index'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    // Buscador: espera 400 ms después de la última tecla antes de consultar
    // (y no consulta al abrir la página, porque los datos ya vinieron con ella).
    const primeraVez = useRef(true);
    useEffect(() => {
        if (primeraVez.current) {
            primeraVez.current = false;
            return;
        }
        const t = setTimeout(() => aplicar({ buscar }), 400);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [buscar]);

    const { current_page, last_page } = dispositivos;

    return (
        <AdminLayout title="Dispositivos">
            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Catálogo de dispositivos</h2>
                            <p className="text-sm text-gray-500">{dispositivos.total} dispositivos</p>
                        </div>
                        <div className="flex items-center gap-3">
                            {flash.success && <span className="text-sm text-green-700">{flash.success}</span>}
                            {flash.error && (
                                <span role="alert" className="text-sm text-red-600">
                                    {flash.error}
                                </span>
                            )}
                            <MenuDispositivos
                                urlNuevo={puede('catalogo.crear') ? route('panel.dispositivos.create') : null}
                                vista={vista}
                                onCambiarVista={cambiarVista}
                                disponibles={preferencias.columnas.disponibles}
                                obligatoria={preferencias.columnas.obligatoria}
                                visibles={visibles}
                                onCambiarColumnas={cambiarColumnas}
                            />
                        </div>
                    </div>

                    {/* Búsqueda (siempre visible) y botón del panel de filtros */}
                    <FiltrosPanel
                        activos={filtrosActivos}
                        onLimpiar={() => aplicar({ marca: '', estado: '', desde: '', sin_fecha: '', orden: '' })}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder="Buscar modelo o código técnico…"
                                aria-label="Buscar dispositivo"
                                className={`${inputClase} w-full`}
                            />
                        }
                    >
                        <div className="flex flex-col gap-3">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {/* Año de lanzamiento desde: calendario de años. "Todos" quita el filtro. */}
                                <CalendarioAnios
                                    calendario={calendario}
                                    valor={filtros.desde}
                                    onElegir={(desde) => aplicar({ desde })}
                                    unknownOculto={filtros.sin_fecha === '1'}
                                />
                                <select
                                    value={filtros.marca}
                                    onChange={(e) => aplicar({ marca: e.target.value })}
                                    aria-label="Filtrar por marca"
                                    className={inputClase}
                                >
                                    <option value="">Todas las marcas</option>
                                    {marcas.map((m) => (
                                        <option key={m.id} value={m.id}>
                                            {m.nombre}
                                        </option>
                                    ))}
                                </select>
                                {/* Mostrar todos / solo activos / solo inactivos (con la cantidad de cada uno). */}
                                <div
                                    role="radiogroup"
                                    aria-label="Estado de los dispositivos"
                                    className="flex h-10 overflow-hidden rounded-lg border border-gray-300 bg-white text-sm shadow-theme-xs"
                                >
                                    {VISTAS.map((v) => {
                                        const elegida = filtros.estado === v.valor;
                                        return (
                                            <button
                                                key={v.clave}
                                                type="button"
                                                role="radio"
                                                aria-checked={elegida}
                                                title={v.ayuda}
                                                onClick={() => aplicar({ estado: v.valor })}
                                                className={`flex-1 border-r border-gray-200 px-2 last:border-r-0 ${
                                                    elegida ? 'bg-brand-500 font-medium text-white' : 'text-gray-600 hover:bg-gray-50'
                                                }`}
                                            >
                                                {v.etiqueta}
                                                <span className={`ml-1 text-xs ${elegida ? 'text-white/80' : 'text-gray-400'}`}>
                                                    {conteo[v.clave].toLocaleString('es-AR')}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            {/* Segunda fila: orden por año y ocultar los Unknown. */}
                            <div className="flex flex-wrap items-center gap-3">
                                <select
                                    value={filtros.orden}
                                    onChange={(e) => aplicar({ orden: e.target.value as Filtros['orden'] })}
                                    className={inputClase}
                                    aria-label="Ordenar"
                                >
                                    <option value="">Orden: marca y modelo</option>
                                    <option value="nuevos">Año: más nuevos primero</option>
                                    <option value="antiguos">Año: más antiguos primero</option>
                                </select>

                                {/* Interruptor: con él activo no se muestran los modelos sin año (Unknown). */}
                                <button
                                    type="button"
                                    role="switch"
                                    aria-checked={filtros.sin_fecha === '1'}
                                    onClick={() =>
                                        aplicar({
                                            sin_fecha: filtros.sin_fecha === '1' ? '' : '1',
                                            // "Solo Unknown" no tiene sentido si se ocultan: vuelve a "todos".
                                            desde: filtros.desde === 'unknown' ? '' : filtros.desde,
                                        })
                                    }
                                    className="inline-flex h-10 items-center gap-2.5 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs hover:bg-gray-50"
                                >
                                    <span
                                        className={`relative inline-flex h-5 w-9 shrink-0 rounded-full transition-colors ${filtros.sin_fecha === '1' ? 'bg-brand-500' : 'bg-gray-200'}`}
                                    >
                                        <span
                                            className={`absolute top-0.5 size-4 rounded-full bg-white shadow-theme-xs transition-transform ${filtros.sin_fecha === '1' ? 'translate-x-4.5' : 'translate-x-0.5'}`}
                                        />
                                    </span>
                                    Ocultar modelos sin fecha
                                </button>
                            </div>
                        </div>
                    </FiltrosPanel>
                </div>

                {/* Vista compacta: punto de stock comercial · modelo con marca · precio (sin desplazamiento horizontal). */}
                {vista === 'compacta' && (
                    <ul className="divide-y divide-gray-100">
                        {dispositivos.data.map((d) => {
                            const estado = estadoStock(d);
                            return (
                                <li key={d.id} className="flex items-start gap-3 px-4 py-3 sm:px-6">
                                    <span
                                        role="img"
                                        aria-label={PUNTOS[estado].texto}
                                        title={PUNTOS[estado].texto}
                                        className={`mt-1.5 size-2.5 shrink-0 rounded-full ${PUNTOS[estado].clase}`}
                                    />
                                    {puedeEditar ? (
                                        <Link
                                            href={route('panel.dispositivos.edit', d.id)}
                                            title="Editar dispositivo"
                                            className="min-w-0 flex-1 text-sm font-medium break-words text-gray-800 underline decoration-gray-300 decoration-dotted underline-offset-4 hover:decoration-brand-500"
                                        >
                                            {d.nombre}
                                            <ChipTipo tipo={d.tipo_equipo} tipos={tipos} />
                                        </Link>
                                    ) : (
                                        <span className="min-w-0 flex-1 text-sm font-medium break-words text-gray-800">
                                            {d.nombre}
                                            <ChipTipo tipo={d.tipo_equipo} tipos={tipos} />
                                        </span>
                                    )}
                                    <span
                                        className={`shrink-0 text-right text-sm whitespace-nowrap tabular-nums ${d.precio === null ? 'text-gray-400' : 'font-medium text-gray-800'}`}
                                    >
                                        {d.precio === null ? 'A definir' : precioFormato.format(d.precio)}
                                    </span>
                                </li>
                            );
                        })}
                        {dispositivos.data.length === 0 && (
                            <li className="px-4 py-10 text-center text-sm text-gray-500">No hay dispositivos que coincidan con los filtros.</li>
                        )}
                    </ul>
                )}

                {/* Vista extendida: tabla técnica (con scroll horizontal en pantallas chicas). */}
                {vista === 'extendida' && (
                    <div className="custom-scrollbar overflow-x-auto">
                        <table className="w-full min-w-[700px]">
                            <thead className="border-b border-gray-200 bg-gray-50">
                                <tr>
                                    {COLUMNAS_TABLA.filter((c) => c.clave === 'acciones' || ver(c.clave)).map((c) => (
                                        <th
                                            key={c.clave}
                                            className={`px-4 py-3 text-xs font-medium text-gray-500 ${c.derecha ? 'text-right' : 'text-left'}`}
                                        >
                                            {c.titulo}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {dispositivos.data.map((d) => (
                                    <tr key={d.id} className="hover:bg-gray-50">
                                        {ver('marca') && <td className="px-4 py-3 text-sm text-gray-600">{d.marca}</td>}
                                        <td className="px-4 py-3 text-sm font-medium text-gray-800">
                                            {d.modelo}
                                            {/* Año al lado del nombre (no forma parte del nombre guardado). */}
                                            <span className="font-normal text-gray-400">
                                                {' — '}
                                                {d.anio ?? 'Unknown'}
                                            </span>
                                            <ChipTipo tipo={d.tipo_equipo} tipos={tipos} />
                                        </td>
                                        {ver('codigos') && (
                                            <td className="px-4 py-3 text-xs text-gray-500">{d.codigos.length > 0 ? d.codigos.join(', ') : '—'}</td>
                                        )}
                                        {ver('articulos') && (
                                            <td className="px-4 py-3 text-right text-sm text-gray-600 tabular-nums">{d.articulos}</td>
                                        )}
                                        {ver('estado') && (
                                            <td className="px-4 py-3">
                                                <span
                                                    className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${d.activo ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}
                                                >
                                                    {d.activo ? 'Activo' : 'Inactivo'}
                                                </span>
                                            </td>
                                        )}
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            {puedeEditar && (
                                                <Link
                                                    href={route('panel.dispositivos.edit', d.id)}
                                                    className="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                                                >
                                                    Editar
                                                </Link>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                                {dispositivos.data.length === 0 && (
                                    <tr>
                                        <td colSpan={visibles.length + 1} className="px-4 py-10 text-center text-sm text-gray-500">
                                            No hay dispositivos que coincidan con los filtros.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="flex flex-col items-center justify-between gap-3 border-t border-gray-200 px-5 py-4 sm:flex-row md:px-6">
                    <div className="flex items-center gap-2 text-sm text-gray-500">
                        <span>Mostrar</span>
                        <select
                            value={filtros.por_pagina}
                            onChange={(e) => aplicar({ por_pagina: Number(e.target.value) })}
                            className={`${inputClase} h-9`}
                        >
                            {[10, 25, 50, 100].map((n) => (
                                <option key={n} value={n}>
                                    {n}
                                </option>
                            ))}
                        </select>
                        <span>
                            {dispositivos.from ?? 0}–{dispositivos.to ?? 0} de {dispositivos.total}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            disabled={current_page <= 1}
                            onClick={() => aplicar({ page: current_page - 1 })}
                            className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                        >
                            Anterior
                        </button>
                        <span className="text-sm text-gray-600">
                            Página {current_page} de {last_page}
                        </span>
                        <button
                            type="button"
                            disabled={current_page >= last_page}
                            onClick={() => aplicar({ page: current_page + 1 })}
                            className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                        >
                            Siguiente
                        </button>
                    </div>
                </div>
            </div>
        </AdminLayout>
    );
}
