/**
 * Página "Inventario" (/panel/inventario).
 *
 * La renderiza InventarioController::index(). Esta página NO filtra ni ordena
 * datos: cada cambio de filtro pide a Laravel la página correspondiente con
 * router.get() de Inertia, y Laravel devuelve solo los registros a mostrar.
 *
 * Al editar o crear un artículo, los enlaces mandan la URL actual del listado
 * en "volver"; al guardar, Laravel redirige de vuelta a esta misma vista
 * (mismos filtros y página) con un cartel verde que describe el cambio.
 *
 * Dos vistas (se eligen en el menú del engranaje y se recuerdan en este equipo):
 * - "Compacta" (predeterminada, pensada para celulares): por artículo, un punto de
 *   estado del stock, el nombre completo y el precio. Sin desplazamiento horizontal.
 *   El punto refleja solo el stock físico (en camino no cuenta):
 *   verde = stock > mínimo · amarillo = 1..mínimo · rojo = 0.
 * - "Tabla": columnas configurables en "Configuración de tabla" (mismo menú); la
 *   elección se guarda en las preferencias del usuario (para próximas visitas).
 *
 * El menú del engranaje también tiene "Nuevo artículo" (no ocupa lugar en la lista).
 *
 * Vista Tabla con anchos fijos (table-layout: fixed): el contenido no decide el ancho de las
 * columnas. Los códigos técnicos saltan de línea; si son muchos se resumen con "…" y
 * "Ver todos" los despliega (nunca se ocultan).
 *
 * Filtros (marca, estado, compatibilidades) y orden: en un panel que se abre con el botón
 * "Filtros". Ocultarlo no los borra; el botón marca cuántos hay activos.
 *
 * Tocar el nombre del artículo abre su ficha (DetalleArticulo), de solo lectura,
 * con el botón "Editar" que lleva al formulario de edición existente.
 */
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import DetalleArticulo from '@/components/inventario/DetalleArticulo';
import MenuInventario from '@/components/inventario/MenuInventario';
import type { ColumnaDisponible, Vista } from '@/components/inventario/MenuInventario';
import NombreArticulo from '@/components/inventario/NombreArticulo';
import FiltrosPanel from '@/components/ui/Filtros';
import { Miniatura, PestanasInventario } from '@/components/inventario/Unificado';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import type { ArticuloListado } from '@/types/inventario';

type Articulo = ArticuloListado;
type Estado = Articulo['estado'];

type Filtros = {
    buscar: string;
    marca: string;
    estado: string;
    compatibilidad: '' | 'sin';
    orden: 'marca' | 'modelo' | 'precio' | 'stock';
    dir: 'asc' | 'desc';
    por_pagina: number;
};

type Props = {
    articulos: {
        data: Articulo[];
        current_page: number;
        last_page: number;
        from: number | null;
        to: number | null;
        total: number;
    };
    marcas: string[];
    filtros: Filtros;
    columnas: {
        disponibles: ColumnaDisponible[];
        obligatoria: string;
        visibles: string[]; // elegidas por el usuario (o las predeterminadas)
    };
};

const ESTADOS: Record<Estado, { texto: string; clase: string; punto: string }> = {
    disponible: { texto: 'Disponible', clase: 'bg-green-50 text-green-700', punto: 'bg-green-500' },
    bajo: { texto: 'Stock bajo', clase: 'bg-amber-50 text-amber-700', punto: 'bg-yellow-400' },
    sin_stock: { texto: 'Sin stock', clase: 'bg-red-50 text-red-700', punto: 'bg-red-500' },
};

/** Vista elegida en este equipo (celular y computadora pueden usar vistas distintas). */
const CLAVE_VISTA = 'mobilpro.inventario.vista';
const vistaGuardada = (): Vista => {
    try {
        return window.localStorage.getItem(CLAVE_VISTA) === 'tabla' ? 'tabla' : 'compacta';
    } catch {
        return 'compacta';
    }
};

const precioFormato = new Intl.NumberFormat('es-AR', {
    style: 'currency',
    currency: 'ARS',
});

/**
 * Ancho de cada columna en px (table-layout: fixed). "articulo" toma el espacio que
 * sobra, con este valor como mínimo; la tabla nunca es más angosta que la suma
 * (en celulares se desplaza horizontalmente y el artículo queda fijo a la izquierda).
 */
const ANCHOS: Record<string, number> = {
    articulo: 240,
    modelos_tecnicos: 170,
    precio: 130,
    stock: 72,
    stock_minimo: 80,
    en_camino: 92,
    estado: 112,
    proveedor: 130,
    calidad: 96,
    marco: 104,
    color: 96,
    acciones: 92,
};

/** Opciones de orden del panel de filtros (las mismas que acepta Laravel). */
const ORDENES: { valor: string; texto: string }[] = [
    { valor: 'marca:asc', texto: 'Marca (A→Z)' },
    { valor: 'marca:desc', texto: 'Marca (Z→A)' },
    { valor: 'modelo:asc', texto: 'Modelo (A→Z)' },
    { valor: 'modelo:desc', texto: 'Modelo (Z→A)' },
    { valor: 'precio:asc', texto: 'Precio (menor a mayor)' },
    { valor: 'precio:desc', texto: 'Precio (mayor a menor)' },
    { valor: 'stock:asc', texto: 'Stock (menor a mayor)' },
    { valor: 'stock:desc', texto: 'Stock (mayor a menor)' },
];

/** Códigos técnicos que se muestran antes de resumir con "…". */
const CODIGOS_RESUMEN = 4;

const inputClase =
    'h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

export default function Index({ articulos, marcas, filtros, columnas }: Props) {
    const [buscar, setBuscar] = useState(filtros.buscar);

    const filtrosActivos = [filtros.marca, filtros.estado, filtros.compatibilidad].filter((v) => v !== '').length;

    // Filas con todos los códigos técnicos desplegados.
    const [codigosAbiertos, setCodigosAbiertos] = useState<number[]>([]);
    const alternarCodigos = (id: number) =>
        setCodigosAbiertos((abiertos) => (abiertos.includes(id) ? abiertos.filter((x) => x !== id) : [...abiertos, id]));

    // Vista del listado: compacta (predeterminada) o tabla.
    // Empieza en compacta y lee la guardada al montar (igual en el servidor y en el navegador).
    const [vista, setVista] = useState<Vista>('compacta');
    useEffect(() => setVista(vistaGuardada()), []);
    const cambiarVista = (nueva: Vista) => {
        setVista(nueva);
        try {
            window.localStorage.setItem(CLAVE_VISTA, nueva);
        } catch {
            // Sin almacenamiento local: la vista vale solo para esta visita.
        }
    };

    // Ficha del artículo (null = cerrada).
    const [detalle, setDetalle] = useState<Articulo | null>(null);

    // Columnas visibles: se aplican al instante y se guardan en las preferencias del usuario.
    const [visibles, setVisibles] = useState(columnas.visibles);
    const cambiarColumnas = (nuevas: string[]) => {
        setVisibles(nuevas);
        router.put(
            route('panel.preferencias.columnas-inventario'),
            { columnas: nuevas },
            { preserveState: true, preserveScroll: true, only: ['columnas'] },
        );
    };
    const ver = (clave: string) => visibles.includes(clave);

    // url = dirección actual del listado (ej. "/panel/inventario?buscar=a13&page=2").
    // flash.success = mensaje que Laravel deja en la sesión después de guardar.
    const { url, props } = usePage();
    const puede = usePuede();
    const puedeEditar = puede('inventario.editar');
    // Etapa 16B: sin "inventario.precios" Laravel no envía precios; tampoco se ofrece ordenar por precio.
    const verPrecios = puede('inventario.precios');
    const exito = props.flash.success;
    // Mensaje que el usuario cerró con la ✕ (para no volver a mostrarlo).
    const [cerrado, setCerrado] = useState<string | null>(null);

    // Pide a Laravel la lista con los filtros nuevos (vuelve a la página 1).
    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        // No mandar parámetros vacíos para que la URL quede limpia.
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        router.get(route('panel.inventario'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    // Buscador: espera 400 ms después de la última tecla antes de consultar.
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

    const ordenarPor = (orden: Filtros['orden']) =>
        aplicar({
            orden,
            dir: filtros.orden === orden && filtros.dir === 'asc' ? 'desc' : 'asc',
        });

    const flecha = (orden: Filtros['orden']) => (filtros.orden === orden ? (filtros.dir === 'asc' ? '▲' : '▼') : '↕');

    const Encabezado = ({ texto, orden, derecha, columna }: { texto: string; orden?: Filtros['orden']; derecha?: boolean; columna: string }) => (
        <th
            style={{ width: ANCHOS[columna] }}
            className={`px-3 py-3 text-xs font-medium text-gray-500 sm:px-4 ${derecha ? 'text-right' : 'text-left'}`}
        >
            {orden ? (
                <button type="button" onClick={() => ordenarPor(orden)} className="inline-flex items-center gap-1 hover:text-gray-700">
                    {texto}
                    <span className="text-[10px]">{flecha(orden)}</span>
                </button>
            ) : (
                texto
            )}
        </th>
    );

    const { current_page, last_page } = articulos;

    // Ancho mínimo de la tabla = suma de las columnas visibles (+ Acciones).
    const anchoTabla = [...visibles, 'acciones'].reduce((total, c) => total + (ANCHOS[c] ?? 100), 0);

    return (
        <AdminLayout title="Inventario">
            {/* Cartel de éxito después de crear o editar un artículo. */}
            {exito && exito !== cerrado && (
                <div
                    role="status"
                    className="mb-4 flex items-start justify-between gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
                >
                    <p>
                        <span className="mr-1.5 font-semibold">✓ Cambios guardados.</span>
                        {exito}
                    </p>
                    <button type="button" onClick={() => setCerrado(exito)} className="text-green-700 hover:text-green-900" aria-label="Cerrar aviso">
                        ✕
                    </button>
                </div>
            )}

            <PestanasInventario actual="modulos" />

            <div className="rounded-2xl border border-gray-200 bg-white">
                {/* Encabezado y filtros */}
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Módulos en inventario</h2>
                            <p className="text-sm text-gray-500">{articulos.total} registros</p>
                        </div>
                        <MenuInventario
                            urlNuevo={puedeEditar ? route('panel.inventario.create', { volver: url }) : null}
                            vista={vista}
                            onCambiarVista={cambiarVista}
                            disponibles={columnas.disponibles}
                            obligatoria={columnas.obligatoria}
                            visibles={visibles}
                            onCambiarColumnas={cambiarColumnas}
                        />
                    </div>

                    {/* Búsqueda (siempre visible) y panel de filtros (etapa 14: componente común).
                        Ocultarlo no borra lo elegido. */}
                    <FiltrosPanel
                        activos={filtrosActivos}
                        onLimpiar={() => aplicar({ marca: '', estado: '', compatibilidad: '' })}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder="Buscar modelo, código técnico, color…"
                                aria-label="Buscar en el inventario"
                                className={`${inputClase} w-full`}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <select
                                value={filtros.marca}
                                aria-label="Filtrar por marca"
                                onChange={(e) => aplicar({ marca: e.target.value })}
                                className={inputClase}
                            >
                                <option value="">Todas las marcas</option>
                                {marcas.map((m) => (
                                    <option key={m} value={m}>
                                        {m}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={filtros.estado}
                                aria-label="Filtrar por estado"
                                onChange={(e) => aplicar({ estado: e.target.value })}
                                className={inputClase}
                            >
                                <option value="">Todos los estados</option>
                                <option value="disponible">Disponible</option>
                                <option value="bajo">Stock bajo</option>
                                <option value="sin_stock">Sin stock</option>
                            </select>
                            <select
                                value={filtros.compatibilidad}
                                aria-label="Filtrar por compatibilidades"
                                onChange={(e) =>
                                    aplicar({
                                        compatibilidad: e.target.value as Filtros['compatibilidad'],
                                    })
                                }
                                className={inputClase}
                            >
                                <option value="">Todas las compatibilidades</option>
                                <option value="sin">Sin compatibilidades</option>
                            </select>
                            {/* Orden (en la vista Tabla también se ordena desde los encabezados). */}
                            <select
                                value={`${filtros.orden}:${filtros.dir}`}
                                aria-label="Ordenar"
                                onChange={(e) => {
                                    const [orden, dir] = e.target.value.split(':') as [Filtros['orden'], Filtros['dir']];
                                    aplicar({ orden, dir });
                                }}
                                className={inputClase}
                            >
                                {ORDENES.filter((o) => verPrecios || !o.valor.startsWith('precio')).map((o) => (
                                    <option key={o.valor} value={o.valor}>
                                        {o.texto}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </FiltrosPanel>
                </div>

                {/* Vista compacta: punto de stock · nombre · precio (sin desplazamiento horizontal). */}
                {vista === 'compacta' && (
                    <ul className="divide-y divide-gray-100">
                        {articulos.data.map((a) => (
                            <li key={a.id} className="flex items-start gap-3 px-4 py-3 sm:px-6">
                                <span
                                    role="img"
                                    aria-label={ESTADOS[a.estado].texto}
                                    title={`${ESTADOS[a.estado].texto} · stock ${a.stock} (mínimo ${a.stock_minimo})`}
                                    className={`mt-1.5 size-2.5 shrink-0 rounded-full ${ESTADOS[a.estado].punto}`}
                                />
                                <Miniatura foto={a.foto} alt={a.nombre.texto} />
                                <button
                                    type="button"
                                    onClick={() => setDetalle(a)}
                                    title="Ver ficha del artículo"
                                    className="min-w-0 flex-1 cursor-pointer text-left break-words underline decoration-gray-300 decoration-dotted underline-offset-4 hover:decoration-brand-500 focus-visible:rounded focus-visible:ring-2 focus-visible:ring-brand-500/30 focus-visible:outline-none"
                                >
                                    <NombreArticulo nombre={a.nombre} />
                                </button>
                                {a.precio !== null && (
                                    <span className="shrink-0 text-right text-sm font-medium whitespace-nowrap text-gray-800 tabular-nums">
                                        {precioFormato.format(a.precio)}
                                    </span>
                                )}
                            </li>
                        ))}
                        {articulos.data.length === 0 && (
                            <li className="px-4 py-10 text-center text-sm text-gray-500">No hay módulos que coincidan con los filtros.</li>
                        )}
                    </ul>
                )}

                {/* Vista tabla (con scroll horizontal en pantallas chicas) */}
                {vista === 'tabla' && (
                    <div className="custom-scrollbar overflow-x-auto">
                        <table className="w-full table-fixed" style={{ minWidth: anchoTabla }}>
                            <thead className="border-b border-gray-200 bg-gray-50">
                                <tr>
                                    {/* El nombre incluye marca y modelos: se puede ordenar por ambos.
                                    Fija a la izquierda para no perder el artículo al desplazar. */}
                                    <th className="sticky left-0 z-10 bg-gray-50 px-3 py-3 text-left text-xs font-medium whitespace-nowrap text-gray-500 sm:px-4">
                                        <span className="mr-3">Artículo</span>
                                        {(['marca', 'modelo'] as const).map((o) => (
                                            <button
                                                key={o}
                                                type="button"
                                                onClick={() => ordenarPor(o)}
                                                className="mr-2 inline-flex items-center gap-1 font-normal hover:text-gray-700"
                                            >
                                                {o === 'marca' ? 'marca' : 'modelo'}
                                                <span className="text-[10px]">{flecha(o)}</span>
                                            </button>
                                        ))}
                                    </th>
                                    {ver('modelos_tecnicos') && <Encabezado columna="modelos_tecnicos" texto="Modelos técnicos" />}
                                    {ver('precio') && verPrecios && <Encabezado columna="precio" texto="Precio" orden="precio" derecha />}
                                    {ver('stock') && <Encabezado columna="stock" texto="Stock" orden="stock" derecha />}
                                    {ver('stock_minimo') && <Encabezado columna="stock_minimo" texto="Mínimo" derecha />}
                                    {ver('en_camino') && <Encabezado columna="en_camino" texto="En camino" derecha />}
                                    {ver('estado') && <Encabezado columna="estado" texto="Estado" />}
                                    {ver('proveedor') && <Encabezado columna="proveedor" texto="Proveedor" />}
                                    {ver('calidad') && <Encabezado columna="calidad" texto="Calidad" />}
                                    {ver('marco') && <Encabezado columna="marco" texto="Marco" />}
                                    {ver('color') && <Encabezado columna="color" texto="Color" />}
                                    <Encabezado columna="acciones" texto="Acciones" derecha />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {articulos.data.map((a) => (
                                    <tr key={a.id} className="group hover:bg-gray-50">
                                        <td className="sticky left-0 z-10 bg-white px-3 py-3 break-words group-hover:bg-gray-50 sm:px-4">
                                            {/* Abre la ficha (no el formulario): subrayado punteado como pista. */}
                                            <button
                                                type="button"
                                                onClick={() => setDetalle(a)}
                                                title="Ver ficha del artículo"
                                                className="cursor-pointer text-left underline decoration-gray-300 decoration-dotted underline-offset-4 hover:decoration-brand-500 focus-visible:rounded focus-visible:ring-2 focus-visible:ring-brand-500/30 focus-visible:outline-none"
                                            >
                                                <NombreArticulo nombre={a.nombre} />
                                            </button>
                                        </td>
                                        {ver('modelos_tecnicos') && (
                                            <td className="px-3 py-3 align-top text-xs text-gray-500 sm:px-4">
                                                {a.codigos_tecnicos.length === 0 ? (
                                                    '—'
                                                ) : (
                                                    <span className="block [overflow-wrap:anywhere]">
                                                        {(codigosAbiertos.includes(a.id)
                                                            ? a.codigos_tecnicos
                                                            : a.codigos_tecnicos.slice(0, CODIGOS_RESUMEN)
                                                        ).join(' / ')}
                                                        {a.codigos_tecnicos.length > CODIGOS_RESUMEN && (
                                                            <>
                                                                {!codigosAbiertos.includes(a.id) && ' …'}{' '}
                                                                <button
                                                                    type="button"
                                                                    onClick={() => alternarCodigos(a.id)}
                                                                    aria-expanded={codigosAbiertos.includes(a.id)}
                                                                    className="font-medium whitespace-nowrap text-brand-500 hover:text-brand-600"
                                                                >
                                                                    {codigosAbiertos.includes(a.id)
                                                                        ? 'Ver menos'
                                                                        : `Ver todos (${a.codigos_tecnicos.length})`}
                                                                </button>
                                                            </>
                                                        )}
                                                    </span>
                                                )}
                                            </td>
                                        )}
                                        {ver('precio') && a.precio !== null && (
                                            <td className="px-3 py-3 sm:px-4 text-right text-sm whitespace-nowrap text-gray-800 tabular-nums">
                                                {precioFormato.format(a.precio)}
                                            </td>
                                        )}
                                        {ver('stock') && (
                                            <td className="px-3 py-3 sm:px-4 text-right text-sm text-gray-800 tabular-nums">{a.stock}</td>
                                        )}
                                        {ver('stock_minimo') && (
                                            <td className="px-3 py-3 sm:px-4 text-right text-sm text-gray-500 tabular-nums">{a.stock_minimo}</td>
                                        )}
                                        {ver('en_camino') && (
                                            <td className="px-3 py-3 sm:px-4 text-right text-sm text-gray-500 tabular-nums">{a.en_camino}</td>
                                        )}
                                        {ver('estado') && (
                                            <td className="px-3 py-3 sm:px-4">
                                                <span
                                                    className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap ${ESTADOS[a.estado].clase}`}
                                                >
                                                    {ESTADOS[a.estado].texto}
                                                </span>
                                            </td>
                                        )}
                                        {ver('proveedor') && (
                                            <td className="px-3 py-3 text-sm break-words text-gray-600 sm:px-4">{a.proveedor ?? '—'}</td>
                                        )}
                                        {ver('calidad') && (
                                            <td className="px-3 py-3 text-sm break-words text-gray-600 sm:px-4">{a.calidad ?? '—'}</td>
                                        )}
                                        {ver('marco') && (
                                            <td className="px-3 py-3 sm:px-4 text-sm whitespace-nowrap text-gray-600">
                                                {a.con_marco ? 'Con marco' : 'Sin marco'}
                                            </td>
                                        )}
                                        {ver('color') && <td className="px-3 py-3 text-sm break-words text-gray-600 sm:px-4">{a.color ?? '—'}</td>}
                                        <td className="px-3 py-3 sm:px-4 text-right">
                                            {puedeEditar && (
                                                <Link
                                                    href={route('panel.inventario.edit', {
                                                        articulo: a.id,
                                                        volver: url, // para volver a esta misma vista al guardar
                                                    })}
                                                    className="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                                                >
                                                    Editar
                                                </Link>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                                {articulos.data.length === 0 && (
                                    <tr>
                                        <td colSpan={visibles.length + 1} className="px-4 py-10 text-center text-sm text-gray-500">
                                            No hay módulos que coincidan con los filtros.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}

                {/* Paginación */}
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
                            {articulos.from ?? 0}–{articulos.to ?? 0} de {articulos.total}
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

            <DetalleArticulo
                articulo={detalle}
                volver={url}
                onClose={() => setDetalle(null)}
                precio={(v) => precioFormato.format(v)}
                estados={ESTADOS}
            />
        </AdminLayout>
    );
}
