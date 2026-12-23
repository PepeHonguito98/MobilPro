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
import { ClipboardCheck, FileSpreadsheet, PackageX, Pencil, Printer } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, inputFiltro, Modal } from '@/components/clientes/ui';
import { ModalApartar } from '@/components/inventario/GarantiasProveedor';
import CeldaConteo from '@/components/inventario/CeldaConteo';
import type { ResultadoConteo } from '@/components/inventario/CeldaConteo';
import CeldaEditable from '@/components/inventario/CeldaEditable';
import BotonEliminarArticulo from '@/components/inventario/EliminarArticulo';
import DetalleArticulo from '@/components/inventario/DetalleArticulo';
import PreciosProveedor from '@/components/inventario/PreciosProveedor';
import Ganancia from '@/components/inventario/Ganancia';
import MenuInventario from '@/components/inventario/MenuInventario';
import ModoRecuento from '@/components/inventario/ModoRecuento';
import type { ColumnaDisponible } from '@/components/inventario/MenuInventario';
import PlanillaClientes from '@/components/inventario/PlanillaClientes';
import type { EstadoPlanillas } from '@/components/inventario/PlanillaClientes';
import NombreArticulo from '@/components/inventario/NombreArticulo';
import { IconoCategoria, PestanasInventario } from '@/components/inventario/Unificado';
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
    /** Id del proveedor cargado en el artículo (preferido o no); '' = todos. */
    proveedor?: string;
    /** Recuento abierto: solo los sin contar o los contados ('' = todos). */
    recuento?: '' | 'pendiente' | 'contado';
    orden: 'marca' | 'modelo' | 'precio' | 'stock' | 'caja';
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
    /** Proveedores con artículos cargados (filtro «Proveedor»). */
    proveedores?: { id: number; nombre: string }[];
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
    /** Recuentos de stock abiertos (null sin la migración). El nuevo es siempre de todo el inventario. */
    recuentos?: { abiertos: RecuentoAbierto[] } | null;
    /** Solo Socio y Programador: Σ costo × stock, Σ precio × stock y ganancia esperada de todo lo filtrado. */
    totales?: { costo: string; venta: string; ganancia: string; venta_total: string; sin_costo: number; unidades: number } | null;
    /** Planilla de Google para clientes (null sin configurar o sin permiso). */
    planilla?: EstadoPlanillas | null;
    /** Socio y Programador («inventario.valores»): modo edición de precio y costo con doble clic. */
    puede_valores?: boolean;
    /** Vendedor, socio y Programador («inventario.contar»): con un recuento abierto, cuentan en el Modo edición. */
    puede_contar?: boolean;
    /** Códigos de caja (null sin la migración). etiquetas: página para imprimirlas (null sin «inventario.editar»). */
    cajas?: { etiquetas: string | null } | null;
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
    articulo: 330,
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
    { valor: 'caja:asc', texto: 'Caja (SAM-001 → …)' },
    { valor: 'caja:desc', texto: 'Caja (… → SAM-001)' },
];

/** Códigos técnicos que se muestran antes de resumir con "…". */
const CODIGOS_RESUMEN = 4;

/** Complemento P01: etiqueta de la categoría (los módulos, la de siempre, no la llevan). */
const CATEGORIA_CORTA: Record<string, string> = { glass: 'Glass', bateria: 'Batería', subplaca: 'Subplaca', tapa: 'Tapa', refaccionado: 'Refaccionado' };

function CategoriaInsignia({ categoria }: { categoria?: string | null }) {
    if (!categoria || !CATEGORIA_CORTA[categoria]) return null;
    return (
        <span className="mr-1.5 inline-block rounded bg-gray-100 px-1.5 py-0.5 align-middle text-[11px] font-medium text-gray-700 no-underline">
            {CATEGORIA_CORTA[categoria]}
        </span>
    );
}

/** Confirmar el recuento general: todo el inventario queda en rojo hasta contarlo. */
function ModalNuevoRecuento({ onClose }: { onClose: () => void }) {
    const form = useForm({});
    return (
        <Modal abierto titulo="Iniciar recuento de stock" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-600">
                <p>
                    <span className="font-semibold text-gray-800">Todos los artículos activos del inventario</span> quedan en rojo hasta que alguien los
                    cuenta. Vendedores, socios y programadores cuentan desde el <span className="font-semibold">Modo edición</span>: se escribe cuántos hay
                    en la columna Stock (o ✓ si está bien) y la fila queda en verde con la fecha y quién contó.
                </p>
                <p>Mientras esté abierto, quien venda un artículo en rojo tiene que cargar cuántos hay. Si la cantidad no coincide, el stock se ajusta.</p>
                {(form.errors as Record<string, string>).categoria && <p className="text-red-700">{(form.errors as Record<string, string>).categoria}</p>}
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.post(route('panel.inventario.recuentos.abrir'), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing}
                        className={botonPrimario}
                    >
                        Iniciar recuento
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

export default function Index({ articulos, marcas, proveedores = [], filtros, columnas, categorias = null, clasificaciones = [], recuentos = null, totales = null, planilla = null, puede_valores = false, puede_contar = false, cajas = null }: Props) {
    const clasificacion = filtros.clasificacion ?? 'repuestos';
    const nombreClasificacion = clasificaciones.find((c) => c.clave === clasificacion)?.texto ?? 'Repuestos';
    const [buscar, setBuscar] = useState(filtros.buscar);

    const filtrosActivos = [filtros.marca, filtros.estado, filtros.compatibilidad, filtros.proveedor ?? ''].filter((v) => v !== '').length;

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
    // Recuento en el Modo edición: celda de conteo abierta y conteos guardados en esta página.
    const [celdaConteo, setCeldaConteo] = useState<number | null>(null);
    const [conteos, setConteos] = useState<Record<number, ResultadoConteo>>({});
    // Al cambiar de página o de filtros llegan valores nuevos del servidor: se descartan los guardados localmente.
    useEffect(() => {
        setCambios({});
        setConteos({});
    }, [articulos]);
    const abiertos = recuentos?.abiertos ?? [];
    /** Recuento que cubre el artículo: el general o uno viejo de su categoría. */
    const recuentoDe = (categoria: string | null | undefined) => abiertos.find((r) => r.categoria === 'todas' || r.categoria === (categoria ?? 'modulo')) ?? null;
    const contando = puede_contar && abiertos.length > 0;
    /** Celda de conteo de una fila (Modo edición con recuento): en la columna Stock o, en el celular, bajo el nombre. */
    const conteoDe = (a: ArticuloListado, fila: number) =>
        recuentoDe(a.categoria) && (
            <CeldaConteo
                recuentoId={recuentoDe(a.categoria)!.id}
                articuloId={a.id}
                nombre={a.nombre.texto}
                stock={a.stock}
                contado={a.recuento === 'contado' ? (a.recuento_info ?? { fecha: null, usuario: null, diferencia: 0 }) : null}
                editando={celdaConteo === a.id}
                onAbrir={() => setCeldaConteo(a.id)}
                onCerrar={(siguiente) => {
                    // La siguiente fila roja de esta página (sin contar todavía).
                    const abajo = articulos.data
                        .slice(fila + 1)
                        .find((x) => x.recuento === 'pendiente' && !conteos[x.id] && x.id !== a.id);
                    setCeldaConteo(siguiente && abajo ? abajo.id : null);
                }}
                onContado={(r) => {
                    setConteos((c) => ({ ...c, [a.id]: r }));
                    router.reload({ only: ['recuentos'] });
                }}
                onDesactualizado={() => router.reload({ only: ['articulos', 'recuentos'] })}
            />
        );
    const forzadas = edicion ? [...(puede_valores ? ['precio', 'costo'] : []), ...(contando ? ['stock', 'estado'] : [])] : [];
    const ver = (clave: string) => visibles.includes(clave) || forzadas.includes(clave);

    // url = dirección actual del listado (ej. "/panel/inventario?buscar=a13&page=2").
    // flash.success = mensaje que Laravel deja en la sesión después de guardar.
    const { url, props } = usePage();
    const puede = usePuede();
    const puedeEditar = puede('inventario.editar');
    const [apartandoGarantia, setApartandoGarantia] = useState(false);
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

    // Pide a Laravel la lista con los filtros nuevos (vuelve a la página 1).
    // No mandar parámetros vacíos (ni la clasificación predeterminada) para que la URL quede limpia.
    const sinVacios = (params: Record<string, unknown>): Record<string, string | number> =>
        Object.fromEntries(
            Object.entries(params).filter(([k, v]) => v !== '' && v !== null && v !== undefined && !(k === 'clasificacion' && v === 'repuestos')),
        ) as Record<string, string | number>;
    // Imprimir / PDF o Excel: todo lo filtrado (todas las páginas), con las columnas visibles.
    const exportar = (formato: 'imprimir' | 'csv') => route('panel.inventario.exportar', { ...sinVacios({ ...filtros, por_pagina: '' }), formato });
    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const limpios = sinVacios({ ...filtros, page: 1, ...cambios });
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
    useAlEscribir(buscar, () => aplicar({ buscar }));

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
            ...(a.codigo_caja ? [{ texto: a.codigo_caja, clase: 'bg-gray-900 font-mono text-white' }] : []),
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
            <AvisoGuardado mensaje={exito} />

            {clasificaciones.length > 0 && <PestanasInventario actual={clasificacion} clasificaciones={clasificaciones} />}

            {edicion && (
                <div className="mb-4 rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">
                    <span className="font-semibold">Modo edición:</span>{' '}
                    {contando && (
                        <>
                            tocá el Stock de una fila roja y escribí cuántos hay (o ✓ si está bien) · Enter guarda y pasa a la siguiente roja · Esc cancela.{' '}
                        </>
                    )}
                    {puede_valores && (
                        <>
                            Doble clic en Precio o Costo para cambiarlo · Enter guarda · Tab pasa a la fila de abajo. El costo se escribe en la moneda del
                            proveedor (ej. USDT) o en pesos.
                        </>
                    )}
                </div>
            )}

            {/* Recuentos de stock abiertos: avance y acciones. */}
            {abiertos.map((r) => {
                const avance = r.total > 0 ? Math.round((r.contados / r.total) * 100) : 0;
                return (
                    <div key={r.id} className="mb-4 space-y-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <p className="text-amber-900">
                                <span className="font-semibold">Recuento de {r.nombre} en curso:</span> {r.contados} de {r.total} contados
                                {r.con_diferencia > 0 && ` · ${r.con_diferencia} con diferencia`}. Los artículos en rojo piden la cantidad al venderlos.
                            </p>
                            <span className="flex flex-wrap gap-2">
                                {puede_contar && (
                                    <>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setModo('detalles');
                                                setEdicion(true);
                                                setCelda(null);
                                                if (filtros.recuento !== 'pendiente') {
                                                    aplicar({ recuento: 'pendiente' });
                                                }
                                            }}
                                            className={botonPrimario}
                                        >
                                            <Pencil className="size-4" aria-hidden="true" /> Contar en la tabla
                                        </button>
                                        <button type="button" onClick={() => setRecorrido(r.id)} className={botonSecundario}>
                                            De a uno
                                        </button>
                                    </>
                                )}
                                {puedeRecontar && (
                                    <button
                                        type="button"
                                        onClick={() => router.post(route('panel.inventario.recuentos.cerrar', r.id), {}, { preserveScroll: true })}
                                        className={botonSecundario}
                                    >
                                        Cerrar recuento
                                    </button>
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
                        <div
                            className="h-2 overflow-hidden rounded-full bg-red-200"
                            role="progressbar"
                            aria-valuenow={avance}
                            aria-valuemin={0}
                            aria-valuemax={100}
                            aria-label="Avance del recuento"
                        >
                            <div className="h-full rounded-full bg-green-500 transition-all" style={{ width: `${avance}%` }} />
                        </div>
                    </div>
                );
            })}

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
                            {(puede_valores || contando) && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (!edicion) {
                                            setModo('detalles');
                                        }
                                        setEdicion(!edicion);
                                        setCelda(null);
                                        setCeldaConteo(null);
                                    }}
                                    aria-pressed={edicion}
                                    className={edicion ? botonPrimario : botonSecundario}
                                >
                                    <Pencil className="size-4" aria-hidden="true" /> {edicion ? 'Salir de edición' : 'Modo edición'}
                                </button>
                            )}
                            {recuentos && puedeRecontar && abiertos.length === 0 && (
                                <button type="button" onClick={() => setNuevoRecuento(true)} className={botonSecundario}>
                                    <ClipboardCheck className="size-4" aria-hidden="true" /> Recuento
                                </button>
                            )}
                            {puede('faltantes.gestionar') && (
                                <button type="button" onClick={() => setApartandoGarantia(true)} className={botonSecundario}>
                                    <PackageX className="size-4" aria-hidden="true" /> Garantía al proveedor
                                </button>
                            )}
                            {apartandoGarantia && <ModalApartar proveedores={[]} onClose={() => setApartandoGarantia(false)} />}
                            <a href={exportar('imprimir')} target="_blank" rel="noopener" className={botonSecundario} title="Todo lo filtrado, para imprimir o guardar como PDF">
                                <Printer className="size-4" aria-hidden="true" /> Imprimir / PDF
                            </a>
                            <a href={exportar('csv')} className={botonSecundario} title="Todo lo filtrado, para abrir en Excel">
                                <FileSpreadsheet className="size-4" aria-hidden="true" /> Excel
                            </a>
                            <SelectorVista modo={modo} onCambiar={setModo} />
                            {planilla && <PlanillaClientes planilla={planilla} />}
                            <MenuInventario
                                urlImportarHerramientas={puedeEditar ? route('panel.inventario.importar-herramientas') : null}
                                urlEtiquetas={cajas?.etiquetas ?? null}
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
                        onLimpiar={() => aplicar({ marca: '', estado: '', compatibilidad: '', proveedor: '' })}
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
                            {abiertos.length > 0 && (
                                <select
                                    value={filtros.recuento ?? ''}
                                    aria-label="Filtrar por recuento"
                                    onChange={(e) => aplicar({ recuento: e.target.value as Filtros['recuento'] })}
                                    className={inputFiltro}
                                >
                                    <option value="">Recuento: todos</option>
                                    <option value="pendiente">Sin contar (rojo)</option>
                                    <option value="contado">Contados (verde)</option>
                                </select>
                            )}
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
                                {ORDENES.filter((o) => (verPrecios || !o.valor.startsWith('precio')) && (cajas !== null || !o.valor.startsWith('caja'))).map((o) => (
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
                                            {(cajas ? (['caja', 'marca', 'modelo'] as const) : (['marca', 'modelo'] as const)).map((o) => (
                                                <button
                                                    key={o}
                                                    type="button"
                                                    onClick={() => ordenarPor(o)}
                                                    className="mr-2 inline-flex items-center gap-1 font-normal hover:text-gray-700"
                                                >
                                                    {o}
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
                                        costo_proveedor: cambios[original.id].costo_proveedor, costo_aviso: cambios[original.id].aviso } : {}),
                                        ...(conteos[original.id] ? { stock: conteos[original.id].stock, recuento: 'contado' as const, recuento_info: conteos[original.id].info } : {}) }, fila })).map(({ a, fila }) => (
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
                                                {/* Caja del estante donde está, a la izquierda del nombre. */}
                                                {cajas && (
                                                    <span
                                                        title="Código de caja"
                                                        className={`mt-0.5 w-[5.5rem] shrink-0 rounded px-1.5 py-0.5 text-center font-mono text-xs font-semibold ${a.codigo_caja ? 'bg-gray-900 text-white' : 'text-gray-300'}`}
                                                    >
                                                        {a.codigo_caja ?? '—'}
                                                    </span>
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
                                                {/* Celular: el conteo va bajo el nombre (la columna Stock queda fuera de la pantalla). */}
                                                {edicion && contando && a.recuento && (
                                                    <div className="mt-2 flex items-center gap-3 sm:hidden">
                                                        <span className="text-xs text-gray-500">Stock</span>
                                                        {conteoDe(a, fila)}
                                                    </div>
                                                )}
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
                                                    {edicion && puede_valores ? (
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
                                                        <PreciosProveedor articuloId={a.id} filas={a.por_proveedor} precio={moneda(a.precio)} moneda={moneda} />
                                                    )}
                                                </td>
                                            )}
                                            {ver('costo') && verCostos && (
                                                <td className="px-3 py-3 text-right text-sm whitespace-nowrap text-gray-600 tabular-nums sm:px-4">
                                                    {edicion && puede_valores ? (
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
                                                <td className="px-3 py-3 sm:px-4 text-right text-sm text-gray-800 tabular-nums">
                                                    {edicion && contando && a.recuento && recuentoDe(a.categoria) ? (
                                                        <span className="hidden sm:block">{conteoDe(a, fila)}</span>
                                                    ) : (
                                                        a.stock
                                                    )}
                                                </td>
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
                                                <span className="ml-1.5 inline-block">
                                                    <BotonEliminarArticulo id={a.id} nombre={a.nombre.texto} volver={url} />
                                                </span>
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
            {nuevoRecuento && recuentos && <ModalNuevoRecuento onClose={() => setNuevoRecuento(false)} />}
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
