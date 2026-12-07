/**
 * Equipos para la venta (/panel/equipos): inventario comercial de teléfonos.
 *
 * Lo renderiza EquipoVentaController::index(). Búsqueda, filtros, orden y paginación
 * los resuelve Laravel. Es independiente de los módulos: nada sale de articulos_inventario.
 *
 * Dos vistas (menú del engranaje; se recuerdan por usuario):
 * - "Compacta" (predeterminada, para celulares): punto de stock, modelo con su marca
 *   (y la variante: almacenamiento, RAM, nuevo/usado) y precio. Sin desplazamiento horizontal.
 * - "Extendida": tabla con las columnas elegidas en "Configuración de tabla".
 *
 * Punto de stock: verde = stock > mínimo · amarillo = 1..mínimo · rojo = 0 ·
 * gris = stock todavía sin cargar (no es lo mismo que 0).
 * Precio vacío = "A definir". Tocar el modelo abre la ficha (DetalleEquipo) con "Editar".
 */
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import MenuDispositivos from '@/components/dispositivos/MenuDispositivos';
import type { ColumnaDisponible, VistaDispositivos } from '@/components/dispositivos/MenuDispositivos';
import DetalleEquipo from '@/components/equipos/DetalleEquipo';
import FiltrosPanel from '@/components/ui/Filtros';
import { Miniatura, PestanasInventario } from '@/components/inventario/Unificado';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { ESTADOS_STOCK_EQUIPO, capacidad, precioEquipo } from '@/types/equipos';
import type { EquipoListado } from '@/types/equipos';
import type { MarcaOpcion, Paginado } from '@/types/inventario';

type Filtros = {
    buscar: string;
    marca: string;
    estado: '' | 'disponible' | 'bajo' | 'sin_stock' | 'sin_cargar';
    condicion: '' | 'nuevo' | 'usado' | 'sin_dato';
    revision: '' | '1';
    orden: 'marca' | 'modelo' | 'precio' | 'stock';
    dir: 'asc' | 'desc';
    por_pagina: number;
};

type Props = {
    equipos: Paginado<EquipoListado>;
    filtros: Filtros;
    marcas: MarcaOpcion[];
    pendientes: { sin_stock_cargado: number; a_revisar: number };
    preferencias: {
        vista: VistaDispositivos;
        columnas: { disponibles: ColumnaDisponible[]; obligatoria: string; visibles: string[] };
    };
};

/** Columnas de la vista extendida (las configurables + Acciones, que siempre se ve). */
const COLUMNAS: { clave: string; titulo: string; derecha?: boolean }[] = [
    { clave: 'marca', titulo: 'Marca' },
    { clave: 'modelo', titulo: 'Modelo' },
    { clave: 'condicion', titulo: 'Nuevo / usado' },
    { clave: 'ram', titulo: 'RAM', derecha: true },
    { clave: 'almacenamiento', titulo: 'Almacenamiento', derecha: true },
    { clave: 'precio', titulo: 'Precio', derecha: true },
    { clave: 'stock', titulo: 'Stock', derecha: true },
    { clave: 'stock_minimo', titulo: 'Mínimo', derecha: true },
    { clave: 'estado_fisico', titulo: 'Estado físico' },
    { clave: 'bateria', titulo: 'Batería', derecha: true },
    { clave: 'observaciones', titulo: 'Observaciones' },
    { clave: 'acciones', titulo: 'Acciones', derecha: true },
];

const ORDENES: { valor: string; texto: string }[] = [
    { valor: 'marca:asc', texto: 'Marca y modelo (A→Z)' },
    { valor: 'marca:desc', texto: 'Marca y modelo (Z→A)' },
    { valor: 'modelo:asc', texto: 'Modelo (A→Z)' },
    { valor: 'precio:asc', texto: 'Precio (menor a mayor)' },
    { valor: 'precio:desc', texto: 'Precio (mayor a menor)' },
    { valor: 'stock:asc', texto: 'Stock (menor a mayor)' },
    { valor: 'stock:desc', texto: 'Stock (mayor a menor)' },
];

const inputClase =
    'h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

const sinDato = <span className="text-gray-400">—</span>;

export default function Index({ equipos, filtros, marcas, pendientes, preferencias }: Props) {
    const { url, props } = usePage();
    const puede = usePuede();
    const puedeEditar = puede('equipos.editar');
    // Etapa 16B: sin "inventario.precios" Laravel no envía precios (y quita la columna).
    const verPrecios = puede('inventario.precios');
    const exito = props.flash.success;
    const [cerrado, setCerrado] = useState<string | null>(null);
    const [buscar, setBuscar] = useState(filtros.buscar);
    const [detalle, setDetalle] = useState<EquipoListado | null>(null);

    // Vista y columnas: se aplican al instante y se guardan en las preferencias del usuario.
    const [vista, setVista] = useState<VistaDispositivos>(preferencias.vista);
    const [visibles, setVisibles] = useState(preferencias.columnas.visibles);
    const guardarPreferencias = (datos: { vista?: VistaDispositivos; columnas?: string[] }) =>
        router.put(route('panel.preferencias.equipos'), datos, { preserveState: true, preserveScroll: true, only: ['preferencias'] });
    const ver = (clave: string) => clave === 'acciones' || (visibles.includes(clave) && (clave !== 'precio' || verPrecios));

    // Panel de filtros: empieza cerrado; abrirlo o cerrarlo no cambia los filtros.
    const filtrosActivos = [filtros.marca, filtros.estado, filtros.condicion, filtros.revision].filter((v) => v !== '').length;

    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        router.get(route('panel.equipos.index'), limpios, { preserveState: true, preserveScroll: true, replace: true });
    };

    // Buscador: espera 400 ms después de la última tecla.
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

    const { current_page, last_page } = equipos;

    const celda = (e: EquipoListado, clave: string) => {
        switch (clave) {
            case 'marca':
                return e.marca;
            case 'modelo':
                return (
                    <button
                        type="button"
                        onClick={() => setDetalle(e)}
                        className="text-left font-medium text-gray-800 underline decoration-gray-300 decoration-dotted underline-offset-4 hover:decoration-brand-500"
                    >
                        {e.modelo}
                    </button>
                );
            case 'condicion':
                return e.condicion ? (e.condicion === 'nuevo' ? 'Nuevo' : 'Usado') : sinDato;
            case 'ram':
                return e.ram_gb ? `${e.ram_gb} GB` : sinDato;
            case 'almacenamiento':
                return e.almacenamiento_gb ? capacidad(e.almacenamiento_gb) : sinDato;
            case 'precio':
                return <span className={e.precio === null ? 'text-gray-400' : 'whitespace-nowrap'}>{precioEquipo(e.precio)}</span>;
            case 'stock':
                return e.stock ?? <span className="text-gray-400">Sin cargar</span>;
            case 'stock_minimo':
                return e.stock_minimo ?? sinDato;
            case 'estado_fisico':
                return e.estado_fisico ?? sinDato;
            case 'bateria':
                return e.bateria !== null ? `${e.bateria} %` : sinDato;
            case 'observaciones':
                return e.observaciones ?? sinDato;
            default:
                return (
                    puedeEditar && (
                        <Link
                            href={route('panel.equipos.edit', { equipo: e.id, volver: url })}
                            className="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                        >
                            Editar
                        </Link>
                    )
                );
        }
    };

    return (
        <AdminLayout title="Equipos para la venta">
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

            <PestanasInventario actual="equipos" />

            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Equipos para la venta</h2>
                            <p className="text-sm text-gray-500">
                                {equipos.total} registros
                                {pendientes.sin_stock_cargado > 0 && ` · ${pendientes.sin_stock_cargado} sin stock cargado`}
                                {pendientes.a_revisar > 0 && ` · ${pendientes.a_revisar} a revisar`}
                            </p>
                        </div>
                        <MenuDispositivos
                            urlNuevo={puedeEditar ? route('panel.equipos.create', { volver: url }) : null}
                            textoNuevo="Nuevo equipo"
                            vista={vista}
                            onCambiarVista={(v) => {
                                setVista(v);
                                guardarPreferencias({ vista: v });
                            }}
                            disponibles={preferencias.columnas.disponibles}
                            obligatoria={preferencias.columnas.obligatoria}
                            visibles={visibles}
                            onCambiarColumnas={(c) => {
                                setVisibles(c);
                                guardarPreferencias({ columnas: c });
                            }}
                        />
                    </div>

                    {/* Búsqueda (siempre visible) y panel de filtros */}
                    <FiltrosPanel
                        activos={filtrosActivos}
                        onLimpiar={() => aplicar({ marca: '', estado: '', condicion: '', revision: '' })}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder="Buscar marca o modelo…"
                                aria-label="Buscar equipo"
                                className={`${inputClase} w-full`}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                            <select
                                value={filtros.marca}
                                aria-label="Filtrar por marca"
                                onChange={(e) => aplicar({ marca: e.target.value })}
                                className={inputClase}
                            >
                                <option value="">Todas las marcas</option>
                                {marcas.map((m) => (
                                    <option key={m.id} value={m.id}>
                                        {m.nombre}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={filtros.estado}
                                aria-label="Filtrar por stock"
                                onChange={(e) => aplicar({ estado: e.target.value as Filtros['estado'] })}
                                className={inputClase}
                            >
                                <option value="">Todo el stock</option>
                                <option value="disponible">Disponible</option>
                                <option value="bajo">Stock bajo</option>
                                <option value="sin_stock">Sin stock</option>
                                <option value="sin_cargar">Stock sin cargar</option>
                            </select>
                            <select
                                value={filtros.condicion}
                                aria-label="Filtrar por nuevo o usado"
                                onChange={(e) => aplicar({ condicion: e.target.value as Filtros['condicion'] })}
                                className={inputClase}
                            >
                                <option value="">Nuevos y usados</option>
                                <option value="nuevo">Nuevos</option>
                                <option value="usado">Usados</option>
                                <option value="sin_dato">Sin informar</option>
                            </select>
                            <select
                                value={filtros.revision}
                                aria-label="Filtrar a revisar"
                                onChange={(e) => aplicar({ revision: e.target.value as Filtros['revision'] })}
                                className={inputClase}
                            >
                                <option value="">Todos</option>
                                <option value="1">Solo a revisar</option>
                            </select>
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

                {/* Vista compacta: punto · modelo (+ variante) · precio, sin desplazamiento horizontal. */}
                {vista === 'compacta' && (
                    <ul className="divide-y divide-gray-100">
                        {equipos.data.map((e) => (
                            <li key={e.id} className="flex items-start gap-3 px-4 py-3 sm:px-6">
                                <span
                                    role="img"
                                    aria-label={ESTADOS_STOCK_EQUIPO[e.estado].texto}
                                    title={ESTADOS_STOCK_EQUIPO[e.estado].texto}
                                    className={`mt-1.5 size-2.5 shrink-0 rounded-full ${ESTADOS_STOCK_EQUIPO[e.estado].punto}`}
                                />
                                <Miniatura foto={e.foto} alt={e.nombre} />
                                <button
                                    type="button"
                                    onClick={() => setDetalle(e)}
                                    title="Ver ficha del equipo"
                                    className="min-w-0 flex-1 cursor-pointer text-left text-sm break-words focus-visible:rounded focus-visible:ring-2 focus-visible:ring-brand-500/30 focus-visible:outline-none"
                                >
                                    <span className="font-medium text-gray-800 underline decoration-gray-300 decoration-dotted underline-offset-4 hover:decoration-brand-500">
                                        {e.nombre}
                                    </span>
                                    {e.variante && <span className="text-gray-500"> {e.variante}</span>}
                                    {e.requiere_revision && (
                                        <span className="ml-1.5 inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700">
                                            A revisar
                                        </span>
                                    )}
                                </button>
                                {verPrecios && (
                                    <span
                                        className={`shrink-0 text-right text-sm whitespace-nowrap tabular-nums ${e.precio === null ? 'text-gray-400' : 'font-medium text-gray-800'}`}
                                    >
                                        {precioEquipo(e.precio)}
                                    </span>
                                )}
                            </li>
                        ))}
                        {equipos.data.length === 0 && (
                            <li className="px-4 py-10 text-center text-sm text-gray-500">
                                {equipos.total === 0 && filtros.buscar === '' && filtrosActivos === 0
                                    ? 'Todavía no hay equipos cargados.'
                                    : 'No hay equipos que coincidan con los filtros.'}
                            </li>
                        )}
                    </ul>
                )}

                {/* Vista extendida */}
                {vista === 'extendida' && (
                    <div className="custom-scrollbar overflow-x-auto">
                        <table className="w-full min-w-[720px]">
                            <thead className="border-b border-gray-200 bg-gray-50">
                                <tr>
                                    {COLUMNAS.filter((c) => ver(c.clave)).map((c) => (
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
                                {equipos.data.map((e) => (
                                    <tr key={e.id} className="hover:bg-gray-50">
                                        {COLUMNAS.filter((c) => ver(c.clave)).map((c) => (
                                            <td
                                                key={c.clave}
                                                className={`px-4 py-3 text-sm text-gray-700 ${c.derecha ? 'text-right tabular-nums' : ''} ${c.clave === 'observaciones' ? 'max-w-xs break-words' : ''}`}
                                            >
                                                {celda(e, c.clave)}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                                {equipos.data.length === 0 && (
                                    <tr>
                                        <td colSpan={visibles.length + 1} className="px-4 py-10 text-center text-sm text-gray-500">
                                            No hay equipos que coincidan con los filtros.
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
                            aria-label="Equipos por página"
                        >
                            {[10, 25, 50, 100].map((n) => (
                                <option key={n} value={n}>
                                    {n}
                                </option>
                            ))}
                        </select>
                        <span>
                            {equipos.from ?? 0}–{equipos.to ?? 0} de {equipos.total}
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

            <DetalleEquipo equipo={detalle} volver={url} onClose={() => setDetalle(null)} />
        </AdminLayout>
    );
}
