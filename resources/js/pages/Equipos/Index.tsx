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
 * Costo y ganancia: siempre visibles para quien tiene «inventario.costos» (Laravel no los envía sin ella).
 * «Modo edición» («inventario.valores»): precio y costo con doble clic, como en el inventario.
 */
import { Link, router, usePage } from '@inertiajs/react';
import { MessageCircle, Pencil, Smartphone } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, inputFiltro } from '@/components/clientes/ui';
import MenuDispositivos from '@/components/dispositivos/MenuDispositivos';
import type { ColumnaDisponible, VistaDispositivos } from '@/components/dispositivos/MenuDispositivos';
import DetalleEquipo from '@/components/equipos/DetalleEquipo';
import MensajeDisponibles from '@/components/equipos/MensajeDisponibles';
import CeldaEditable from '@/components/inventario/CeldaEditable';
import Ganancia from '@/components/inventario/Ganancia';
import { PestanasInventario } from '@/components/inventario/Unificado';
import type { Clasificacion } from '@/components/inventario/Unificado';
import AvisoGuardado from '@/components/ui/AvisoGuardado';
import FiltrosPanel from '@/components/ui/Filtros';
import Paginacion from '@/components/ui/Paginacion';
import VistaRegistros, { SelectorVista, useModoVista } from '@/components/ui/VistaRegistros';
import type { Registro } from '@/components/ui/VistaRegistros';
import AdminLayout from '@/layouts/AdminLayout';
import { useAlEscribir } from '@/lib/busqueda';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import { ESTADOS_STOCK_EQUIPO, capacidad, precioEquipo } from '@/types/equipos';
import type { EquipoListado } from '@/types/equipos';
import type { MarcaOpcion, Paginado, ValoresArticulo } from '@/types/inventario';

type Filtros = {
    buscar: string;
    marca: string;
    estado: '' | 'disponible' | 'bajo' | 'sin_stock' | 'sin_cargar';
    condicion: '' | 'nuevo' | 'usado' | 'sin_dato';
    revision: '' | '1';
    /** Id del proveedor ('' = todos). */
    proveedor?: string;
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
    /** Proveedores con equipos cargados, para filtrar (vacío sin la migración). */
    proveedores?: { id: number; nombre: string }[];
    pendientes: { sin_stock_cargado: number; a_revisar: number };
    preferencias: {
        vista: VistaDispositivos;
        columnas: { disponibles: ColumnaDisponible[]; obligatoria: string; visibles: string[] };
    };
    /** Socio y Programador («inventario.valores»): modo edición de precio y costo con doble clic. */
    puede_valores?: boolean;
};

/** Columnas de la vista extendida (las configurables + Acciones, que siempre se ve). */
const COLUMNAS: { clave: string; titulo: string; derecha?: boolean }[] = [
    { clave: 'marca', titulo: 'Marca' },
    { clave: 'modelo', titulo: 'Modelo' },
    { clave: 'condicion', titulo: 'Nuevo / usado' },
    { clave: 'ram', titulo: 'RAM', derecha: true },
    { clave: 'almacenamiento', titulo: 'Almacenamiento', derecha: true },
    { clave: 'precio', titulo: 'Precio', derecha: true },
    { clave: 'costo', titulo: 'Costo', derecha: true },
    { clave: 'ganancia', titulo: 'Ganancia', derecha: true },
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

const sinDato = <span className="text-gray-400">—</span>;

export default function Index({ equipos, filtros, marcas, clasificaciones = [], proveedores = [], pendientes, preferencias, puede_valores = false }: Props) {
    const { url, props } = usePage();
    const puede = usePuede();
    const puedeEditar = puede('equipos.editar');
    // Etapa 16B: sin "inventario.precios" Laravel no envía precios (y quita la columna).
    const verPrecios = puede('inventario.precios');
    const [mensaje, setMensaje] = useState(false);
    // Costo y ganancia: siempre visibles con «inventario.costos» (no se pueden ocultar).
    const verCostos = puede('inventario.costos');
    const exito = props.flash.success;
    const [buscar, setBuscar] = useState(filtros.buscar);
    const [detalle, setDetalle] = useState<EquipoListado | null>(null);

    // Modo de vista (ocho modos comunes); sin elección en este equipo, el de las preferencias del usuario.
    const [modo, setModo] = useModoVista('equipos', preferencias.vista === 'extendida' ? 'detalles' : 'lista');
    // Columnas de «Detalles»: se aplican al instante y se guardan en las preferencias del usuario.
    const [visibles, setVisibles] = useState(preferencias.columnas.visibles);
    const guardarPreferencias = (datos: { vista?: VistaDispositivos; columnas?: string[] }) =>
        router.put(route('panel.preferencias.equipos'), datos, { preserveState: true, preserveScroll: true, only: ['preferencias'] });
    // Modo edición: precio y costo se cambian con doble clic (se fuerza la vista de tabla y la columna Precio).
    const [edicion, setEdicion] = useState(false);
    const [celdaEditada, setCeldaEditada] = useState<{ id: number; campo: 'precio' | 'costo' } | null>(null);
    const [cambios, setCambios] = useState<Record<number, ValoresArticulo>>({});
    // Al cambiar de página o de filtros llegan valores nuevos del servidor: se descartan los guardados localmente.
    useEffect(() => setCambios({}), [equipos]);
    const ver = (clave: string) => {
        if (clave === 'acciones') return true;
        if (clave === 'costo' || clave === 'ganancia') return verCostos;
        if (clave === 'precio') return verPrecios && (visibles.includes(clave) || edicion);
        return visibles.includes(clave);
    };
    const columnasVisibles = COLUMNAS.filter((c) => ver(c.clave));
    // Filas con los valores guardados en el modo edición (sin recargar la página).
    const filas: EquipoListado[] = equipos.data.map((e) => {
        const c = cambios[e.id];
        return c ? { ...e, precio: c.precio === null ? null : Number(c.precio), costo: c.costo, ganancia: c.ganancia, ganancia_pct: c.ganancia_pct } : e;
    });

    // Panel de filtros: empieza cerrado; abrirlo o cerrarlo no cambia los filtros.
    // La marca no cuenta: se elige en la barra de marcas, siempre visible.
    const filtrosActivos = [filtros.estado, filtros.condicion, filtros.revision, filtros.proveedor ?? ''].filter((v) => v !== '').length;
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
    useAlEscribir(buscar, () => aplicar({ buscar }));

    const vacio =
        equipos.total === 0 && filtros.buscar === '' && filtrosActivos === 0 && !marcaActiva
            ? 'Todavía no hay equipos cargados.'
            : marcaActiva
              ? `No hay equipos ${marcaActiva.nombre} que coincidan con los filtros.`
              : 'No hay equipos que coincidan con los filtros.';

    // Filas en el formato común de los modos de vista.
    const registros: Registro[] = filas.map((e) => ({
        id: e.id,
        titulo: [e.nombre, e.variante].filter(Boolean).join(' '),
        subtitulo: [e.condicion ? (e.condicion === 'nuevo' ? 'Nuevo' : 'Usado') : null, e.estado_fisico].filter(Boolean).join(' · ') || undefined,
        icono: <Smartphone />,
        imagen: e.foto?.url ?? null,
        punto: { clase: ESTADOS_STOCK_EQUIPO[e.estado].punto, texto: ESTADOS_STOCK_EQUIPO[e.estado].texto },
        etiquetas: [
            { texto: ESTADOS_STOCK_EQUIPO[e.estado].texto },
            ...(e.requiere_revision ? [{ texto: 'A revisar', clase: 'bg-amber-50 text-amber-700' }] : []),
            ...(e.prestado ? [{ texto: `Prestado (${e.prestado.orden})`, clase: 'bg-violet-50 text-violet-700' }] : []),
        ],
        destacado: verPrecios ? precioEquipo(e.precio) : undefined,
        datos: [
            { etiqueta: 'Stock', valor: e.stock ?? 'Sin cargar' },
            ...(e.proveedor ? [{ etiqueta: 'Proveedor', valor: e.proveedor }] : []),
            ...(e.ram_gb ? [{ etiqueta: 'RAM', valor: `${e.ram_gb} GB` }] : []),
            ...(e.almacenamiento_gb ? [{ etiqueta: 'Almacenamiento', valor: capacidad(e.almacenamiento_gb) }] : []),
            ...(e.bateria !== null ? [{ etiqueta: 'Batería', valor: `${e.bateria} %` }] : []),
            ...(verCostos && e.costo !== undefined ? [{ etiqueta: 'Costo', valor: e.costo ? moneda(e.costo) : '—' }] : []),
            ...(verCostos && e.ganancia !== undefined ? [{ etiqueta: 'Ganancia', valor: <Ganancia ganancia={e.ganancia} pct={e.ganancia_pct} /> }] : []),
        ],
        descripcion: e.observaciones ?? undefined,
        onAbrir: () => setDetalle(e),
    }));

    /** Celda de precio o costo en el modo edición (Tab pasa a la misma columna de la fila de abajo). */
    const editable = (e: EquipoListado, fila: number, campo: 'precio' | 'costo', valor: string | null, contenido: ReactNode) => (
        <CeldaEditable
            articuloId={e.id}
            url={route('panel.equipos.valores', e.id)}
            campo={campo}
            valor={valor}
            moneda="ARS"
            editando={celdaEditada?.id === e.id && celdaEditada.campo === campo}
            onAbrir={() => setCeldaEditada({ id: e.id, campo })}
            onCerrar={(siguiente) => {
                const abajo = filas[fila + 1];
                setCeldaEditada(siguiente && abajo ? { id: abajo.id, campo } : null);
            }}
            onGuardado={(v) => setCambios((c) => ({ ...c, [e.id]: v }))}
        >
            {contenido}
        </CeldaEditable>
    );

    const celda = (e: EquipoListado, clave: string, fila: number) => {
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
            case 'precio': {
                const texto = <span className={e.precio === null ? 'text-gray-400' : 'whitespace-nowrap'}>{precioEquipo(e.precio)}</span>;
                return edicion ? editable(e, fila, 'precio', e.precio === null ? null : e.precio.toFixed(2), texto) : texto;
            }
            case 'costo': {
                const texto = e.costo ? <span className="whitespace-nowrap">{moneda(e.costo)}</span> : sinDato;
                return edicion ? editable(e, fila, 'costo', e.costo ?? null, texto) : texto;
            }
            case 'ganancia':
                return <span className="whitespace-nowrap"><Ganancia ganancia={e.ganancia} pct={e.ganancia_pct} /></span>;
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
            <AvisoGuardado mensaje={exito} />

            {clasificaciones.length > 0 && <PestanasInventario actual="equipos" clasificaciones={clasificaciones} />}

            {edicion && (
                <div className="mb-4 rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">
                    <span className="font-semibold">Modo edición:</span> doble clic en Precio o Costo para cambiarlo · Enter guarda · Tab pasa a la fila de
                    abajo · Esc cancela. El costo se escribe en pesos.
                </div>
            )}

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
                            {puede_valores && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (!edicion) {
                                            setModo('detalles');
                                        }
                                        setEdicion(!edicion);
                                        setCeldaEditada(null);
                                    }}
                                    aria-pressed={edicion}
                                    className={edicion ? botonPrimario : botonSecundario}
                                >
                                    <Pencil className="size-4" aria-hidden="true" /> {edicion ? 'Salir de edición' : 'Modo edición'}
                                </button>
                            )}
                            {verPrecios && (
                                <button type="button" onClick={() => setMensaje(true)} className={botonSecundario}>
                                    <MessageCircle className="size-4" aria-hidden="true" /> Mensaje de disponibles
                                </button>
                            )}
                            <MensajeDisponibles abierto={mensaje} onClose={() => setMensaje(false)} />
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
                        onLimpiar={() => aplicar({ estado: '', condicion: '', revision: '', proveedor: '' })}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder={marcaActiva ? `Buscar en ${marcaActiva.nombre}…` : 'Buscar marca o modelo…'}
                                aria-label="Buscar equipo"
                                className={`${inputFiltro} w-full`}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <select
                                value={filtros.estado}
                                aria-label="Filtrar por stock"
                                onChange={(e) => aplicar({ estado: e.target.value as Filtros['estado'] })}
                                className={inputFiltro}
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
                                className={inputFiltro}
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
                                className={inputFiltro}
                            >
                                <option value="">Todos</option>
                                <option value="1">Solo a revisar</option>
                            </select>
                            {proveedores.length > 0 && (
                                <select
                                    value={filtros.proveedor ?? ''}
                                    aria-label="Filtrar por proveedor"
                                    onChange={(e) => aplicar({ proveedor: e.target.value })}
                                    className={inputFiltro}
                                >
                                    <option value="">Todos los proveedores</option>
                                    {proveedores.map((p) => (
                                        <option key={p.id} value={String(p.id)}>
                                            {p.nombre}
                                        </option>
                                    ))}
                                </select>
                            )}
                            <select
                                value={`${filtros.orden}:${filtros.dir}`}
                                aria-label="Ordenar"
                                onChange={(e) => {
                                    const [orden, dir] = e.target.value.split(':') as [Filtros['orden'], Filtros['dir']];
                                    aplicar({ orden, dir });
                                }}
                                className={inputFiltro}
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
                                        {columnasVisibles.map((c) => (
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
                                    {filas.map((e, fila) => (
                                        <tr key={e.id} className="hover:bg-gray-50">
                                            {columnasVisibles.map((c) => (
                                                <td
                                                    key={c.clave}
                                                    className={`px-4 py-3 text-sm text-gray-700 ${c.derecha ? 'text-right tabular-nums' : ''} ${c.clave === 'observaciones' ? 'max-w-xs break-words' : ''}`}
                                                >
                                                    {celda(e, c.clave, fila)}
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                    {equipos.data.length === 0 && (
                                        <tr>
                                            <td colSpan={columnasVisibles.length} className="px-4 py-10 text-center text-sm text-gray-500">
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
