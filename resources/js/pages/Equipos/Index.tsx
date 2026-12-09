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
import { Smartphone } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import MenuDispositivos from '@/components/dispositivos/MenuDispositivos';
import type { ColumnaDisponible, VistaDispositivos } from '@/components/dispositivos/MenuDispositivos';
import DetalleEquipo from '@/components/equipos/DetalleEquipo';
import { PestanasInventario } from '@/components/inventario/Unificado';
import type { Clasificacion } from '@/components/inventario/Unificado';
import FiltrosPanel from '@/components/ui/Filtros';
import Paginacion from '@/components/ui/Paginacion';
import VistaRegistros, { SelectorVista, useModoVista } from '@/components/ui/VistaRegistros';
import type { Registro } from '@/components/ui/VistaRegistros';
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
    /** Marcas con equipos a la venta y cuántos tiene cada una. */
    marcas: (MarcaOpcion & { cantidad: number })[];
    clasificaciones?: Clasificacion[];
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

export default function Index({ equipos, filtros, marcas, clasificaciones = [], pendientes, preferencias }: Props) {
    const { url, props } = usePage();
    const puede = usePuede();
    const puedeEditar = puede('equipos.editar');
    // Etapa 16B: sin "inventario.precios" Laravel no envía precios (y quita la columna).
    const verPrecios = puede('inventario.precios');
    const exito = props.flash.success;
    const [cerrado, setCerrado] = useState<string | null>(null);
    const [buscar, setBuscar] = useState(filtros.buscar);
    const [detalle, setDetalle] = useState<EquipoListado | null>(null);

    // Modo de vista (ocho modos comunes); sin elección en este equipo, el de las preferencias del usuario.
    const [modo, setModo] = useModoVista('equipos', preferencias.vista === 'extendida' ? 'detalles' : 'lista');
    // Columnas de «Detalles»: se aplican al instante y se guardan en las preferencias del usuario.
    const [visibles, setVisibles] = useState(preferencias.columnas.visibles);
    const guardarPreferencias = (datos: { vista?: VistaDispositivos; columnas?: string[] }) =>
        router.put(route('panel.preferencias.equipos'), datos, { preserveState: true, preserveScroll: true, only: ['preferencias'] });
    const ver = (clave: string) => clave === 'acciones' || (visibles.includes(clave) && (clave !== 'precio' || verPrecios));

    // Panel de filtros: empieza cerrado; abrirlo o cerrarlo no cambia los filtros.
    // La marca no cuenta: se elige en la barra de marcas, siempre visible.
    const filtrosActivos = [filtros.estado, filtros.condicion, filtros.revision].filter((v) => v !== '').length;
    const marcaActiva = marcas.find((m) => String(m.id) === filtros.marca) ?? null;
    const totalEquipos = marcas.reduce((t, m) => t + m.cantidad, 0);

    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        // Cambiar solo de página no recalcula marcas ni cantidades: se piden solo los equipos.
        const soloPagina = Object.keys(cambios).every((k) => k === 'page');
        router.get(route('panel.equipos.index'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...(soloPagina ? { only: ['equipos', 'filtros'] } : {}),
        });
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

    const vacio =
        equipos.total === 0 && filtros.buscar === '' && filtrosActivos === 0 && !marcaActiva
            ? 'Todavía no hay equipos cargados.'
            : marcaActiva
              ? `No hay equipos ${marcaActiva.nombre} que coincidan con los filtros.`
              : 'No hay equipos que coincidan con los filtros.';

    // Filas en el formato común de los modos de vista.
    const registros: Registro[] = equipos.data.map((e) => ({
        id: e.id,
        titulo: [e.nombre, e.variante].filter(Boolean).join(' '),
        subtitulo: [e.condicion ? (e.condicion === 'nuevo' ? 'Nuevo' : 'Usado') : null, e.estado_fisico].filter(Boolean).join(' · ') || undefined,
        icono: <Smartphone />,
        imagen: e.foto?.url ?? null,
        punto: { clase: ESTADOS_STOCK_EQUIPO[e.estado].punto, texto: ESTADOS_STOCK_EQUIPO[e.estado].texto },
        etiquetas: [
            { texto: ESTADOS_STOCK_EQUIPO[e.estado].texto },
            ...(e.requiere_revision ? [{ texto: 'A revisar', clase: 'bg-amber-50 text-amber-700' }] : []),
        ],
        destacado: verPrecios ? precioEquipo(e.precio) : undefined,
        datos: [
            { etiqueta: 'Stock', valor: e.stock ?? 'Sin cargar' },
            ...(e.ram_gb ? [{ etiqueta: 'RAM', valor: `${e.ram_gb} GB` }] : []),
            ...(e.almacenamiento_gb ? [{ etiqueta: 'Almacenamiento', valor: capacidad(e.almacenamiento_gb) }] : []),
            ...(e.bateria !== null ? [{ etiqueta: 'Batería', valor: `${e.bateria} %` }] : []),
        ],
        descripcion: e.observaciones ?? undefined,
        onAbrir: () => setDetalle(e),
    }));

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

            {clasificaciones.length > 0 && <PestanasInventario actual="equipos" clasificaciones={clasificaciones} />}

            <div id="listado-equipos" className="scroll-mt-20 rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">
                                {marcaActiva ? `Equipos ${marcaActiva.nombre} a la venta` : 'Equipos para la venta'}
                            </h2>
                            <p className="text-sm text-gray-500">
                                {equipos.total} registros
                                {pendientes.sin_stock_cargado > 0 && ` · ${pendientes.sin_stock_cargado} sin stock cargado`}
                                {pendientes.a_revisar > 0 && ` · ${pendientes.a_revisar} a revisar`}
                            </p>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <SelectorVista
                                modo={modo}
                                onCambiar={(m) => {
                                    setModo(m);
                                    // Se sigue guardando la preferencia anterior (compacta / extendida) del usuario.
                                    if (m === 'detalles' || m === 'lista')
                                        guardarPreferencias({ vista: m === 'detalles' ? 'extendida' : 'compacta' });
                                }}
                            />
                            <MenuDispositivos
                                urlNuevo={puedeEditar ? route('panel.equipos.create', { volver: url }) : null}
                                textoNuevo="Nuevo equipo"
                                disponibles={preferencias.columnas.disponibles}
                                obligatoria={preferencias.columnas.obligatoria}
                                visibles={visibles}
                                onCambiarColumnas={(c) => {
                                    setVisibles(c);
                                    guardarPreferencias({ columnas: c });
                                }}
                            />
                        </div>
                    </div>

                    {/* Navegación por marca: cada marca es una página propia del listado (búsqueda y páginas dentro de ella). */}
                    {marcas.length > 0 && (
                        <nav aria-label="Marcas" className="custom-scrollbar -mx-1 overflow-x-auto px-1">
                            <div className="flex w-max gap-1.5 pb-1">
                                {[{ id: '', nombre: 'Todas', cantidad: totalEquipos }, ...marcas].map((m) => {
                                    const activa = filtros.marca === String(m.id);
                                    return (
                                        <button
                                            key={m.id || 'todas'}
                                            type="button"
                                            aria-pressed={activa}
                                            onClick={() => aplicar({ marca: String(m.id) })}
                                            className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-sm font-medium whitespace-nowrap ${
                                                activa
                                                    ? 'border-brand-500 bg-brand-500 text-white'
                                                    : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                            }`}
                                        >
                                            {m.nombre}
                                            <span className={`text-xs tabular-nums ${activa ? 'text-white/80' : 'text-gray-500'}`}>{m.cantidad}</span>
                                        </button>
                                    );
                                })}
                            </div>
                        </nav>
                    )}

                    {/* Búsqueda (siempre visible) y panel de filtros */}
                    <FiltrosPanel
                        activos={filtrosActivos}
                        onLimpiar={() => aplicar({ estado: '', condicion: '', revision: '' })}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder={marcaActiva ? `Buscar en ${marcaActiva.nombre}…` : 'Buscar marca o modelo…'}
                                aria-label="Buscar equipo"
                                className={`${inputClase} w-full`}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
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

                <div className="border-b border-gray-100 px-4 py-2.5 sm:px-6">
                    <Paginacion pagina={equipos} onIr={(page) => aplicar({ page })} nombre={['equipo', 'equipos']} ubicacion="arriba" />
                </div>

                {/* Modos de vista; «Detalles» es la tabla con columnas configurables. */}
                <VistaRegistros
                    modo={modo}
                    registros={registros}
                    vacio={vacio}
                    detalles={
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
                                                {vacio}
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    }
                />

                <Paginacion
                    pagina={equipos}
                    onIr={(page) => aplicar({ page })}
                    nombre={['equipo', 'equipos']}
                    porPagina={{ valor: filtros.por_pagina, onCambiar: (n) => aplicar({ por_pagina: n }) }}
                    ancla="listado-equipos"
                />
            </div>

            <DetalleEquipo equipo={detalle} volver={url} onClose={() => setDetalle(null)} />
        </AdminLayout>
    );
}
