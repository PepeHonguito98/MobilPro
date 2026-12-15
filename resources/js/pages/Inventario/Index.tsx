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
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ClipboardCheck, Pencil } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, inputFiltro, Modal } from '@/components/clientes/ui';
import CeldaEditable from '@/components/inventario/CeldaEditable';
import DetalleArticulo from '@/components/inventario/DetalleArticulo';
import Ganancia from '@/components/inventario/Ganancia';
import MenuInventario from '@/components/inventario/MenuInventario';
import ModoRecuento from '@/components/inventario/ModoRecuento';
import type { ColumnaDisponible } from '@/components/inventario/MenuInventario';
import PlanillaClientes from '@/components/inventario/PlanillaClientes';
import type { EstadoPlanillas } from '@/components/inventario/PlanillaClientes';
import NombreArticulo from '@/components/inventario/NombreArticulo';
import { IconoCategoria, PestanasInventario } from '@/components/inventario/Unificado';
import type { Clasificacion } from '@/components/inventario/Unificado';
import FiltrosPanel from '@/components/ui/Filtros';
import Paginacion from '@/components/ui/Paginacion';
import VistaRegistros, { SelectorVista, useModoVista } from '@/components/ui/VistaRegistros';
import type { Registro } from '@/components/ui/VistaRegistros';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { ArticuloListado, ValoresArticulo } from '@/types/inventario';

type Articulo = ArticuloListado;
type Estado = Articulo['estado'];

type Filtros = {
    buscar: string;
    marca: string;
    estado: string;
    /** Complemento P01: '' = todas las categorías. */
    categoria?: string;
    /** Repuestos (predeterminada), insumos, accesorios u otros. */
    clasificacion?: Exclude<Clasificacion['clave'], 'equipos'>;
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
    /** Complemento P01: módulos, hojas de glass, baterías, subplacas, tapas (null sin la migración). */
    categorias?: Record<string, string> | null;
    /** Barra Repuestos · Equipos · Insumos · Accesorios · Otros, con cantidades. */
    clasificaciones?: Clasificacion[];
    columnas: {
        disponibles: ColumnaDisponible[];
        obligatoria: string;
        visibles: string[]; // elegidas por el usuario (o las predeterminadas)
    };
    /** Recuentos de stock abiertos y categorías para abrir uno (null sin la migración). */
    recuentos?: { abiertos: RecuentoAbierto[]; categorias: Record<string, string> } | null;
    /** Solo Socio y Programador: Σ costo × stock, Σ precio × stock y ganancia esperada de todo lo filtrado. */
    totales?: { costo: string; venta: string; ganancia: string; venta_total: string; sin_costo: number; unidades: number } | null;
    /** Planilla de Google para clientes (null sin configurar o sin permiso). */
    planilla?: EstadoPlanillas | null;
    /** Socio y Programador («inventario.valores»): modo edición de precio y costo con doble clic. */
    puede_valores?: boolean;
};

type RecuentoAbierto = { id: number; categoria: string; nombre: string; total: number; contados: number; pendientes: number; con_diferencia: number };

/** Fondo de la fila según el recuento: verde = contado, rojo = sin contar. */
const FONDO_RECUENTO = { contado: 'bg-green-50', pendiente: 'bg-red-50' } as const;

const ESTADOS: Record<Estado, { texto: string; clase: string; punto: string }> = {
    disponible: { texto: 'Disponible', clase: 'bg-green-50 text-green-700', punto: 'bg-green-500' },
    bajo: { texto: 'Stock bajo', clase: 'bg-amber-50 text-amber-700', punto: 'bg-yellow-400' },
    sin_stock: { texto: 'Sin stock', clase: 'bg-red-50 text-red-700', punto: 'bg-red-500' },
};

/** Vista anterior guardada en el equipo («compacta» → Lista, «tabla» → Detalles). */
const CLAVE_VISTA_ANTERIOR = 'mobilpro.inventario.vista';

/**
 * Ancho de cada columna en px (table-layout: fixed). "articulo" toma el espacio que
 * sobra, con este valor como mínimo; la tabla nunca es más angosta que la suma
 * (en celulares se desplaza horizontalmente y el artículo queda fijo a la izquierda).
 */
const ANCHOS: Record<string, number> = {
    articulo: 240,
    modelos_tecnicos: 170,
    precio: 130,
    costo: 120,
    ganancia: 130,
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

/** Complemento P01: etiqueta de la categoría (los módulos, la de siempre, no la llevan). */
const CATEGORIA_CORTA: Record<string, string> = { glass: 'Glass', bateria: 'Batería', subplaca: 'Subplaca', tapa: 'Tapa' };

function CategoriaInsignia({ categoria }: { categoria?: string | null }) {
    if (!categoria || !CATEGORIA_CORTA[categoria]) return null;
    return (
        <span className="mr-1.5 inline-block rounded bg-gray-100 px-1.5 py-0.5 align-middle text-[11px] font-medium text-gray-700 no-underline">
            {CATEGORIA_CORTA[categoria]}
        </span>
    );
}

/** Elegir la categoría del recuento nuevo (las que ya tienen uno abierto no se ofrecen). */
function ModalNuevoRecuento({
    categorias,
    abiertas,
    inicial,
    onClose,
}: {
    categorias: Record<string, string>;
    abiertas: string[];
    inicial: string;
    onClose: () => void;
}) {
    const libres = Object.entries(categorias).filter(([c]) => !abiertas.includes(c));
    const form = useForm({ categoria: libres.some(([c]) => c === inicial) ? inicial : (libres[0]?.[0] ?? '') });
    return (
        <Modal abierto titulo="Nuevo recuento de stock" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    Todos los productos activos de la categoría quedan en rojo hasta que se cuentan. Mientras esté abierto, quien venda un producto en
                    rojo tiene que cargar cuántos hay.
                </p>
                <Campo label="Categoría" error={form.errors.categoria}>
                    <select value={form.data.categoria} onChange={(e) => form.setData('categoria', e.target.value)} className={inputClase}>
                        {libres.map(([c, n]) => (
                            <option key={c} value={c}>
                                {n}
                            </option>
                        ))}
                    </select>
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.post(route('panel.inventario.recuentos.abrir'), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing || form.data.categoria === ''}
                        className={botonPrimario}
                    >
                        Abrir recuento
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** MODO AVATAR: elimina un recuento entero (revierte los ajustes de stock de sus conteos). */
function ModalEliminarRecuento({ recuento, onClose }: { recuento: RecuentoAbierto; onClose: () => void }) {
    const form = useForm({ motivo: '', confirmacion: '' });
    const errores = form.errors as Record<string, string | undefined>;
    const listo = form.data.motivo.trim().length >= 5 && form.data.confirmacion.trim().toUpperCase() === 'ELIMINAR';
    return (
        <Modal abierto titulo="Eliminar recuento (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p className="text-xs text-gray-600">
                    Se elimina el recuento de {recuento.nombre} y se revierten los ajustes de stock de sus {recuento.contados} conteos. No se puede deshacer.
                </p>
                {errores.recuento && <p className="text-red-700">{errores.recuento}</p>}
                <Campo label="Motivo" error={errores.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <Campo label="Escribí ELIMINAR para confirmar" error={errores.confirmacion}>
                    <input value={form.data.confirmacion} onChange={(e) => form.setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.delete(route('panel.avatar.recuentos.eliminar', recuento.id), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing || !listo}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : 'Eliminar recuento'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

export default function Index({ articulos, marcas, filtros, columnas, categorias = null, clasificaciones = [], recuentos = null, totales = null, planilla = null, puede_valores = false }: Props) {
    const clasificacion = filtros.clasificacion ?? 'repuestos';
    const nombreClasificacion = clasificaciones.find((c) => c.clave === clasificacion)?.texto ?? 'Repuestos';
    const [buscar, setBuscar] = useState(filtros.buscar);

    const filtrosActivos = [filtros.marca, filtros.estado, filtros.compatibilidad].filter((v) => v !== '').length;

    // Filas con todos los códigos técnicos desplegados.
    const [codigosAbiertos, setCodigosAbiertos] = useState<number[]>([]);
    const alternarCodigos = (id: number) =>
        setCodigosAbiertos((abiertos) => (abiertos.includes(id) ? abiertos.filter((x) => x !== id) : [...abiertos, id]));

    // Modo de vista (ocho modos comunes); Lista por defecto, como la vista compacta anterior.
    const [modo, setModo] = useModoVista('inventario', 'lista', CLAVE_VISTA_ANTERIOR);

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
    // Modo edición: precio y costo se cambian con doble clic (se fuerzan visibles y la vista de tabla).
    const [edicion, setEdicion] = useState(false);
    const [celda, setCelda] = useState<{ id: number; campo: 'precio' | 'costo' } | null>(null);
    const [cambios, setCambios] = useState<Record<number, ValoresArticulo>>({});
    // Al cambiar de página o de filtros llegan valores nuevos del servidor: se descartan los guardados localmente.
    useEffect(() => setCambios({}), [articulos]);
    const forzadas = edicion ? ['precio', 'costo'] : [];
    const ver = (clave: string) => visibles.includes(clave) || forzadas.includes(clave);

    // url = dirección actual del listado (ej. "/panel/inventario?buscar=a13&page=2").
    // flash.success = mensaje que Laravel deja en la sesión después de guardar.
    const { url, props } = usePage();
    const puede = usePuede();
    const puedeEditar = puede('inventario.editar');
    // Etapa 16B: sin "inventario.precios" Laravel no envía precios; tampoco se ofrece ordenar por precio.
    const verPrecios = puede('inventario.precios');
    // Costo y ganancia: solo con «inventario.costos» (Laravel tampoco envía los datos sin ella).
    const verCostos = puede('inventario.costos');
    const puedeRecontar = puede('inventario.recuento');
    const avatarActivo = Boolean(props.avatar?.activo);
    const [recorrido, setRecorrido] = useState<number | null>(null);
    const [nuevoRecuento, setNuevoRecuento] = useState(false);
    const [eliminarRecuento, setEliminarRecuento] = useState<RecuentoAbierto | null>(null);
    const exito = props.flash.success;
    // Mensaje que el usuario cerró con la ✕ (para no volver a mostrarlo).
    const [cerrado, setCerrado] = useState<string | null>(null);

    // Pide a Laravel la lista con los filtros nuevos (vuelve a la página 1).
    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        // No mandar parámetros vacíos (ni la clasificación predeterminada) para que la URL quede limpia.
        const limpios = Object.fromEntries(
            Object.entries(params).filter(([k, v]) => v !== '' && v !== null && v !== undefined && !(k === 'clasificacion' && v === 'repuestos')),
        );
        // Cambiar solo de página no recalcula marcas ni cantidades: se piden solo los artículos.
        const soloPagina = Object.keys(cambios).every((k) => k === 'page');
        router.get(route('panel.inventario'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...(soloPagina ? { only: ['articulos', 'filtros'] } : {}),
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

    // Filas en el formato común de los modos de vista.
    const registros: Registro[] = articulos.data.map((a) => ({
        id: a.id,
        titulo: a.nombre.texto,
        tituloNodo: (
            <>
                <CategoriaInsignia categoria={a.categoria} />
                <NombreArticulo nombre={a.nombre} />
            </>
        ),
        subtitulo: a.codigos_tecnicos?.length ? a.codigos_tecnicos.slice(0, CODIGOS_RESUMEN).join(' · ') : undefined,
        icono: <IconoCategoria categoria={a.categoria} />,
        imagen: a.fotos[0]?.url ?? a.foto?.url ?? null,
        punto: { clase: ESTADOS[a.estado].punto, texto: `${ESTADOS[a.estado].texto} · stock ${a.stock}` },
        etiquetas: [
            ...(a.recuento === 'pendiente' ? [{ texto: 'Sin contar', clase: 'bg-red-100 text-red-700' }] : []),
            ...(a.recuento === 'contado' ? [{ texto: 'Contado', clase: 'bg-green-100 text-green-700' }] : []),
            { texto: ESTADOS[a.estado].texto, clase: ESTADOS[a.estado].clase },
            ...(a.calidad ? [{ texto: a.calidad }] : []),
        ],
        destacado: a.precio !== null ? moneda(a.precio) : undefined,
        datos: [
            { etiqueta: 'Stock', valor: a.stock },
            { etiqueta: 'Mínimo', valor: a.stock_minimo },
            ...(a.en_camino ? [{ etiqueta: 'En camino', valor: a.en_camino }] : []),
            ...(a.proveedor ? [{ etiqueta: 'Proveedor', valor: a.proveedor }] : []),
            ...(verCostos && a.costo !== undefined ? [{ etiqueta: 'Costo', valor: a.costo ? moneda(a.costo) : '—' }] : []),
            ...(verCostos && a.ganancia !== undefined ? [{ etiqueta: 'Ganancia', valor: <Ganancia ganancia={a.ganancia} pct={a.ganancia_pct} /> }] : []),
        ],
        onAbrir: () => setDetalle(a),
    }));
    const vacio = `No hay ${nombreClasificacion.toLowerCase()} que coincidan con los filtros.`;

    // Ancho mínimo de la tabla = suma de las columnas visibles (+ Acciones).
    const anchoTabla = [...new Set([...visibles, ...forzadas]), 'acciones'].reduce((total, c) => total + (ANCHOS[c] ?? 100), 0);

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

            {clasificaciones.length > 0 && <PestanasInventario actual={clasificacion} clasificaciones={clasificaciones} />}

            {edicion && (
                <div className="mb-4 rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">
                    <span className="font-semibold">Modo edición:</span> doble clic en Precio o Costo para cambiarlo · Enter guarda · Tab pasa a la fila de
                    abajo · Esc cancela. El costo se escribe en la moneda del proveedor (ej. USDT) o en pesos.
                </div>
            )}

            {/* Recuentos de stock abiertos: avance y acciones. */}
            {recuentos?.abiertos.map((r) => (
                <div key={r.id} className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm">
                    <p className="text-amber-900">
                        <span className="font-semibold">Recuento de {r.nombre} en curso:</span> {r.contados} de {r.total} contados
                        {r.con_diferencia > 0 && ` · ${r.con_diferencia} con diferencia`}. Los productos en rojo piden la cantidad al venderlos.
                    </p>
                    <span className="flex flex-wrap gap-2">
                        {puedeRecontar && (
                            <>
                                <button type="button" onClick={() => setRecorrido(r.id)} className={botonPrimario}>
                                    Contar
                                </button>
                                <button
                                    type="button"
                                    onClick={() => router.post(route('panel.inventario.recuentos.cerrar', r.id), {}, { preserveScroll: true })}
                                    className={botonSecundario}
                                >
                                    Cerrar recuento
                                </button>
                            </>
                        )}
                        {avatarActivo && (
                            <button
                                type="button"
                                onClick={() => setEliminarRecuento(r)}
                                className="rounded-lg border border-fuchsia-300 px-3 py-2 text-sm font-medium text-fuchsia-700 hover:bg-fuchsia-50"
                            >
                                Eliminar
                            </button>
                        )}
                    </span>
                </div>
            ))}

            <div id="listado-inventario" className="scroll-mt-20 rounded-2xl border border-gray-200 bg-white">
                {/* Encabezado y filtros */}
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">
                                {categorias && filtros.categoria
                                    ? `${categorias[filtros.categoria]} en inventario`
                                    : categorias
                                      ? `${nombreClasificacion} en inventario`
                                      : 'Módulos en inventario'}
                            </h2>
                            <p className="text-sm text-gray-500">{articulos.total} registros</p>
                        </div>
                        <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                            {puede_valores && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (!edicion) {
                                            setModo('detalles');
                                        }
                                        setEdicion(!edicion);
                                        setCelda(null);
                                    }}
                                    aria-pressed={edicion}
                                    className={edicion ? botonPrimario : botonSecundario}
                                >
                                    <Pencil className="size-4" aria-hidden="true" /> {edicion ? 'Salir de edición' : 'Modo edición'}
                                </button>
                            )}
                            {recuentos && puedeRecontar && (
                                <button type="button" onClick={() => setNuevoRecuento(true)} className={botonSecundario}>
                                    <ClipboardCheck className="size-4" aria-hidden="true" /> Recuento
                                </button>
                            )}
                            <SelectorVista modo={modo} onCambiar={setModo} />
                            {planilla && <PlanillaClientes planilla={planilla} />}
                            <MenuInventario
                                urlImportarHerramientas={puedeEditar ? route('panel.inventario.importar-herramientas') : null}
                                urlNuevo={
                                    puedeEditar
                                        ? route('panel.inventario.create', {
                                              volver: url,
                                              ...(filtros.categoria
                                                  ? { categoria: filtros.categoria }
                                                  : categorias && Object.keys(categorias).length === 1
                                                    ? { categoria: Object.keys(categorias)[0] }
                                                    : {}),
                                          })
                                        : null
                                }
                                disponibles={columnas.disponibles}
                                obligatoria={columnas.obligatoria}
                                visibles={visibles}
                                onCambiarColumnas={cambiarColumnas}
                            />
                        </div>
                    </div>

                    {/* Complemento P01: categorías del inventario, siempre a la vista (un toque filtra). */}
                    {categorias && Object.keys(categorias).length > 1 && (
                        <div className="flex flex-wrap gap-2" role="group" aria-label="Categoría">
                            {[['', 'Todas'] as [string, string], ...Object.entries(categorias)].map(([clave, nombre]) => {
                                const activa = (filtros.categoria ?? '') === clave;
                                return (
                                    <button
                                        key={clave || 'todas'}
                                        type="button"
                                        aria-pressed={activa}
                                        onClick={() => aplicar({ categoria: clave })}
                                        className={`rounded-full border px-3 py-1.5 text-sm font-medium ${
                                            activa
                                                ? 'border-brand-500 bg-brand-500 text-white'
                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                        }`}
                                    >
                                        {clave && <IconoCategoria categoria={clave} className="mr-1.5 inline size-4 align-[-3px]" />}
                                        {nombre}
                                    </button>
                                );
                            })}
                        </div>
                    )}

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
                                className={`${inputFiltro} w-full`}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <select
                                value={filtros.marca}
                                aria-label="Filtrar por marca"
                                onChange={(e) => aplicar({ marca: e.target.value })}
                                className={inputFiltro}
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
                                className={inputFiltro}
                            >
                                <option value="">Todos los estados</option>
                                <option value="disponible">Disponible</option>
                                <option value="bajo">Stock bajo</option>
                                <option value="sin_stock">Sin stock</option>
                                <option value="inactivo">Inactivos</option>
                            </select>
                            <select
                                value={filtros.compatibilidad}
                                aria-label="Filtrar por compatibilidades"
                                onChange={(e) =>
                                    aplicar({
                                        compatibilidad: e.target.value as Filtros['compatibilidad'],
                                    })
                                }
                                className={inputFiltro}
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

                {totales && (
                    <div className="grid grid-cols-2 gap-3 border-b border-gray-100 px-4 py-3 text-sm sm:grid-cols-4 sm:px-6">
                        <div>
                            <p className="text-xs text-gray-500">Costo del stock</p>
                            <p className="font-semibold text-gray-800 tabular-nums">{moneda(totales.costo)}</p>
                        </div>
                        <div>
                            <p className="text-xs text-gray-500">Venta del stock (con costo)</p>
                            <p className="font-semibold text-gray-800 tabular-nums">{moneda(totales.venta)}</p>
                        </div>
                        <div>
                            <p className="text-xs text-gray-500">Ganancia esperada</p>
                            <p className={`font-semibold tabular-nums ${Number(totales.ganancia) < 0 ? 'text-red-600' : 'text-green-700'}`}>
                                {moneda(totales.ganancia)}
                                {Number(totales.costo) > 0 && (
                                    <span className="ml-1 text-xs">({((Number(totales.ganancia) / Number(totales.costo)) * 100).toFixed(1).replace('.', ',')} %)</span>
                                )}
                            </p>
                        </div>
                        <div>
                            <p className="text-xs text-gray-500">{totales.unidades} unidades en stock</p>
                            <p className="text-xs text-gray-600">
                                {totales.sin_costo > 0 ? `${totales.sin_costo} productos sin costo (no suman)` : 'Todos con costo'} · venta total{' '}
                                {moneda(totales.venta_total)}
                            </p>
                        </div>
                    </div>
                )}

                <div className="border-b border-gray-100 px-4 py-2.5 sm:px-6">
                    <Paginacion pagina={articulos} onIr={(page) => aplicar({ page })} nombre={['artículo', 'artículos']} ubicacion="arriba" />
                </div>

                {/* Modos de vista; «Detalles» es la tabla con columnas configurables. */}
                <VistaRegistros
                    modo={modo}
                    registros={registros}
                    vacio={vacio}
                    detalles={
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
                                        {ver('costo') && verCostos && <Encabezado columna="costo" texto="Costo" derecha />}
                                        {ver('ganancia') && verCostos && <Encabezado columna="ganancia" texto="Ganancia" derecha />}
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
                                    {articulos.data.map((original, fila) => ({ a: { ...original, ...(cambios[original.id] ? {
                                        precio: Number(cambios[original.id].precio ?? original.precio), costo: cambios[original.id].costo, ganancia: cambios[original.id].ganancia,
                                        ganancia_pct: cambios[original.id].ganancia_pct, costo_moneda: cambios[original.id].costo_moneda, costo_valor: cambios[original.id].costo_valor,
                                        costo_proveedor: cambios[original.id].costo_proveedor, costo_aviso: cambios[original.id].aviso } : {}) }, fila })).map(({ a, fila }) => (
                                        <tr key={a.id} className={`group hover:bg-gray-50 ${a.recuento ? FONDO_RECUENTO[a.recuento] : ''}`}>
                                            <td
                                                className={`sticky left-0 z-10 px-3 py-3 break-words group-hover:bg-gray-50 sm:px-4 ${a.recuento ? `${FONDO_RECUENTO[a.recuento]} border-l-4 ${a.recuento === 'contado' ? 'border-green-500' : 'border-red-500'}` : 'bg-white'}`}
                                            >
                                                <div className="flex items-start gap-3">
                                                {a.fotos[0] && (
                                                    <img
                                                        src={a.fotos[0].url}
                                                        alt=""
                                                        loading="lazy"
                                                        decoding="async"
                                                        className="size-11 shrink-0 rounded-lg border border-gray-200 object-cover"
                                                    />
                                                )}
                                                {/* Abre la ficha (no el formulario): subrayado punteado como pista. */}
                                                <button
                                                    type="button"
                                                    onClick={() => setDetalle(a)}
                                                    title="Ver ficha del artículo"
                                                    className="min-w-0 cursor-pointer text-left underline decoration-gray-300 decoration-dotted underline-offset-4 hover:decoration-brand-500 focus-visible:rounded focus-visible:ring-2 focus-visible:ring-brand-500/30 focus-visible:outline-none"
                                                >
                                                    <CategoriaInsignia categoria={a.categoria} />
                                                    <NombreArticulo nombre={a.nombre} />
                                                </button>
                                                </div>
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
                                                    {edicion ? (
                                                        <CeldaEditable
                                                            campo="precio"
                                                            valor={String(a.precio)}
                                                            moneda="ARS"
                                                        articuloId={a.id}
                                                        editando={celda?.id === a.id && celda.campo === 'precio'}
                                                        onAbrir={() => setCelda({ id: a.id, campo: 'precio' })}
                                                        onCerrar={(siguiente) => {
                                                            const abajo = articulos.data[fila + 1];
                                                            setCelda(siguiente && abajo ? { id: abajo.id, campo: 'precio' } : null);
                                                        }}
                                                        onGuardado={(v) => {
                                                            setCambios((c) => ({ ...c, [a.id]: v }));
                                                            router.reload({ only: ['totales'] });
                                                        }}
                                                        >
                                                            {moneda(a.precio)}
                                                        </CeldaEditable>
                                                    ) : (
                                                        moneda(a.precio)
                                                    )}
                                                </td>
                                            )}
                                            {ver('costo') && verCostos && (
                                                <td className="px-3 py-3 text-right text-sm whitespace-nowrap text-gray-600 tabular-nums sm:px-4">
                                                    {edicion ? (
                                                        <CeldaEditable
                                                            campo="costo"
                                                            valor={a.costo_valor ?? null}
                                                            moneda={a.costo_moneda ?? 'ARS'}
                                                        articuloId={a.id}
                                                        editando={celda?.id === a.id && celda.campo === 'costo'}
                                                        onAbrir={() => setCelda({ id: a.id, campo: 'costo' })}
                                                        onCerrar={(siguiente) => {
                                                            const abajo = articulos.data[fila + 1];
                                                            setCelda(siguiente && abajo ? { id: abajo.id, campo: 'costo' } : null);
                                                        }}
                                                        onGuardado={(v) => {
                                                            setCambios((c) => ({ ...c, [a.id]: v }));
                                                            router.reload({ only: ['totales'] });
                                                        }}
                                                        >
                                                            {a.costo ? moneda(a.costo) : '—'}
                                                            {a.costo_proveedor && a.costo_valor && (
                                                                <span className="block text-[11px] text-gray-400">
                                                                    {a.costo_moneda} {a.costo_valor.replace('.', ',')} · {a.costo_proveedor}
                                                                </span>
                                                            )}
                                                            {a.costo_aviso && <span className="block text-[11px] whitespace-normal text-amber-600">{a.costo_aviso}</span>}
                                                        </CeldaEditable>
                                                    ) : (
                                                        a.costo ? moneda(a.costo) : '—'
                                                    )}
                                                </td>
                                            )}
                                            {ver('ganancia') && verCostos && (
                                                <td className="px-3 py-3 text-right text-sm whitespace-nowrap tabular-nums sm:px-4">
                                                    <Ganancia ganancia={a.ganancia} pct={a.ganancia_pct} />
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
                                            {ver('color') && (
                                                <td className="px-3 py-3 text-sm break-words text-gray-600 sm:px-4">{a.color ?? '—'}</td>
                                            )}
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
                    pagina={articulos}
                    onIr={(page) => aplicar({ page })}
                    nombre={['artículo', 'artículos']}
                    porPagina={{ valor: filtros.por_pagina, onCambiar: (n) => aplicar({ por_pagina: n }) }}
                    ancla="listado-inventario"
                />
            </div>

            {recorrido !== null && <ModoRecuento recuentoId={recorrido} avatarActivo={avatarActivo} onClose={() => setRecorrido(null)} />}
            {nuevoRecuento && recuentos && (
                <ModalNuevoRecuento
                    categorias={recuentos.categorias}
                    abiertas={recuentos.abiertos.map((r) => r.categoria)}
                    inicial={filtros.categoria ?? ''}
                    onClose={() => setNuevoRecuento(false)}
                />
            )}
            {eliminarRecuento && <ModalEliminarRecuento recuento={eliminarRecuento} onClose={() => setEliminarRecuento(null)} />}

            <DetalleArticulo
                articulo={detalle && (articulos.data.find((a) => a.id === detalle.id) ?? detalle)}
                volver={url}
                onClose={() => setDetalle(null)}
                precio={moneda}
                estados={ESTADOS}
            />
        </AdminLayout>
    );
}
