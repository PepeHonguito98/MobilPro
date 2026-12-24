/**
 * Faltantes (/panel/faltantes): lo que hay que pedirle a cada proveedor.
 *
 * - Se agregan a mano, desde una orden en pausa por un repuesto o tocando una sugerencia (artículos en su stock mínimo).
 * - Agrupados por proveedor (el elegido del artículo; se puede cambiar) y filtrables por proveedor (?proveedor=).
 * - El mensaje de cada proveedor se arma con las cantidades que se van escribiendo; se copia o se abre en el WhatsApp del
 *   proveedor (si tiene uno cargado en su ficha).
 * - Pedido, recibido y descartado son solo marcas: no suman stock ni cargan deuda (eso se hace en la compra).
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Check, Copy, FileSpreadsheet, MessageCircle, Plus, Printer, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import {
    AvisoExito,
    botonPrimario,
    botonSecundario,
    Campo,
    inputClase,
    Modal,
} from '@/components/clientes/ui';
import { SeccionGarantias } from '@/components/inventario/GarantiasProveedor';
import type { Garantia } from '@/components/inventario/GarantiasProveedor';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import { enlaceChat } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';

type Faltante = {
    id: number;
    articulo_id: number | null;
    descripcion: string;
    cantidad: number;
    nota: string | null;
    estado: 'pendiente' | 'pedido' | 'recibido' | 'descartado';
    estado_texto: string;
    proveedor_id: number | null;
    proveedor: string | null;
    orden: { id: number; numero: string } | null;
    stock: number | null;
    usuario: string | null;
    fecha: string | null;
    pedido: string | null;
    cerrado: string | null;
};
type Sugerido = {
    articulo_id: number;
    descripcion: string;
    stock: number;
    stock_minimo: number;
    en_camino: number;
    cantidad: number;
    proveedor_id?: number | null;
    proveedor: string | null;
};
type Proveedor = { id: number; nombre: string; whatsapp?: string | null };
type Props = {
    disponible: boolean;
    abiertos: Faltante[];
    cerrados: Faltante[];
    sugeridos: Sugerido[];
    proveedores: Proveedor[];
    garantias: { abiertas: Garantia[]; resueltas: Garantia[] };
    garantias_disponible: boolean;
};

const chico = 'px-3 py-1.5 text-xs';

export default function Faltantes({
    disponible,
    abiertos,
    cerrados,
    sugeridos,
    proveedores,
    garantias,
    garantias_disponible,
}: Props) {
    const [agregando, setAgregando] = useState(false);
    // Filtro por proveedor: '' = todos, 'sin' = sin proveedor, o el id. Queda en la dirección (?proveedor=).
    const { url } = usePage();
    const [filtro, setFiltro] = useState(
        () => new URLSearchParams(url.split('?')[1] ?? '').get('proveedor') ?? '',
    );
    const elegirFiltro = (valor: string) => {
        setFiltro(valor);
        const q = new URLSearchParams(window.location.search);
        if (valor === '') q.delete('proveedor');
        else q.set('proveedor', valor);
        window.history.replaceState(
            window.history.state,
            '',
            `${window.location.pathname}${q.toString() ? `?${q}` : ''}`,
        );
    };
    const claveDe = (id: number | null | undefined) =>
        id === null || id === undefined ? 'sin' : String(id);
    const pasaFiltro = (id: number | null | undefined) =>
        filtro === '' || claveDe(id) === filtro;

    const grupos = new Map<string, { nombre: string; filas: Faltante[] }>();
    for (const f of abiertos) {
        const clave = claveDe(f.proveedor_id);
        const grupo = grupos.get(clave) ?? { nombre: f.proveedor ?? '', filas: [] };
        grupos.set(clave, { ...grupo, filas: [...grupo.filas, f] });
    }
    // Proveedores para filtrar: los que tienen algo para pedir o sugerido.
    const conAlgo = new Map<string, string>();
    for (const [clave, g] of grupos) conAlgo.set(clave, g.nombre);
    for (const s of sugeridos) conAlgo.set(claveDe(s.proveedor_id), s.proveedor ?? '');
    const opcionesFiltro = [...conAlgo.entries()].sort(([a, x], [b, y]) =>
        a === 'sin' ? 1 : b === 'sin' ? -1 : x.localeCompare(y, 'es'),
    );
    // Los proveedores por nombre; lo que no tiene proveedor, al final.
    const ordenados = [...grupos.entries()]
        .filter(([clave]) => filtro === '' || clave === filtro)
        .sort(([a, x], [b, y]) =>
            a === 'sin' ? 1 : b === 'sin' ? -1 : x.nombre.localeCompare(y.nombre, 'es'),
        );
    const sugeridosVisibles = sugeridos.filter((s) => pasaFiltro(s.proveedor_id));

    return (
        <AdminLayout title="Faltantes">
            <AvisoExito />
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <p className="max-w-2xl text-sm text-gray-600">
                    Lo que hay que pedir, por proveedor. Marcarlo como recibido
                    no suma stock: eso se hace al cargar la compra.
                </p>
                {disponible && (
                    <div className="flex flex-wrap items-center gap-2">
                        {/* El pedido (lo que se ve con el filtro elegido) para imprimir, guardar como PDF o abrir en Excel. */}
                        <a
                            href={route('panel.faltantes.exportar', { formato: 'imprimir', ...(filtro ? { proveedor: filtro } : {}) })}
                            target="_blank"
                            rel="noopener"
                            className={botonSecundario}
                            title="El pedido, para imprimir o guardar como PDF"
                        >
                            <Printer className="size-4" aria-hidden="true" /> Imprimir / PDF
                        </a>
                        <a
                            href={route('panel.faltantes.exportar', { formato: 'csv', ...(filtro ? { proveedor: filtro } : {}) })}
                            className={botonSecundario}
                            title="El pedido, para abrir en Excel"
                        >
                            <FileSpreadsheet className="size-4" aria-hidden="true" /> Excel
                        </a>
                        <button
                            type="button"
                            onClick={() => setAgregando(true)}
                            className={botonPrimario}
                        >
                            <Plus className="size-4" aria-hidden /> Agregar faltante
                        </button>
                    </div>
                )}
            </div>

            {!disponible && (
                <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    Esta base todavía no tiene la lista de faltantes: falta
                    aplicar una actualización.
                </p>
            )}
            {disponible && opcionesFiltro.length > 1 && (
                <label className="mb-4 flex flex-wrap items-center gap-2 text-sm text-gray-700">
                    <span className="font-medium">Proveedor</span>
                    <select
                        value={filtro}
                        onChange={(e) => elegirFiltro(e.target.value)}
                        className={`${inputClase} h-9 max-w-56`}
                    >
                        <option value="">Todos</option>
                        {opcionesFiltro.map(([clave, nombre]) => (
                            <option key={clave} value={clave}>
                                {clave === 'sin' ? 'Sin proveedor' : nombre}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            {disponible && ordenados.length === 0 && (
                <p className="rounded-2xl border border-dashed border-gray-300 bg-white px-4 py-8 text-center text-sm text-gray-500">
                    {filtro === '' ? 'No hay nada para pedir.' : 'No hay nada para pedirle a este proveedor.'}
                </p>
            )}
            <div className="space-y-4">
                {ordenados.map(([clave, g]) => (
                    <GrupoProveedor
                        key={clave}
                        nombre={g.nombre}
                        whatsapp={proveedores.find((p) => String(p.id) === clave)?.whatsapp ?? null}
                        filas={g.filas}
                        proveedores={proveedores}
                    />
                ))}
            </div>

            {garantias_disponible && (
                <SeccionGarantias
                    abiertas={garantias.abiertas}
                    resueltas={garantias.resueltas}
                    proveedores={proveedores}
                />
            )}

            {sugeridosVisibles.length > 0 && <Sugeridos filas={sugeridosVisibles} />}

            {cerrados.length > 0 && (
                <details className="mt-6 rounded-2xl border border-gray-200 bg-white p-4">
                    <summary className="cursor-pointer text-sm font-semibold text-gray-800">
                        Recibidos y descartados ({cerrados.length})
                    </summary>
                    <ul className="mt-3 divide-y divide-gray-100 text-sm">
                        {cerrados.map((f) => (
                            <Cerrado key={f.id} f={f} />
                        ))}
                    </ul>
                </details>
            )}
            {agregando && (
                <ModalAgregar
                    proveedores={proveedores}
                    onClose={() => setAgregando(false)}
                />
            )}
        </AdminLayout>
    );
}

function marcar(
    ids: number[],
    estado: Faltante['estado'],
    alTerminar?: () => void,
) {
    router.post(
        route('panel.faltantes.marcar'),
        { ids, estado },
        { preserveScroll: true, onSuccess: alTerminar },
    );
}

function GrupoProveedor({
    nombre,
    whatsapp,
    filas,
    proveedores,
}: {
    nombre: string;
    /** WhatsApp del proveedor (solo dígitos, para wa.me); null = se elige el chat al abrirlo. */
    whatsapp: string | null;
    filas: Faltante[];
    proveedores: Proveedor[];
}) {
    const gestiona = usePuede()('faltantes.gestionar');
    const [quitados, setQuitados] = useState<number[]>([]);
    const [copiado, setCopiado] = useState<'si' | 'error' | null>(null);
    // Cantidades mientras se escriben: el mensaje se arma con ellas (al salir del campo se guardan).
    const [cantidades, setCantidades] = useState<Record<number, string>>({});
    const cantidadDe = (f: Faltante) => {
        const n = Number(cantidades[f.id]);
        return cantidades[f.id] !== undefined && Number.isInteger(n) && n >= 1 ? n : f.cantidad;
    };
    const elegidos = filas.filter((f) => !quitados.includes(f.id));
    const ids = elegidos.map((f) => f.id);
    const texto = `Hola! Necesito pedir:\n${elegidos.map((f) => `• ${cantidadDe(f)} × ${f.descripcion}`).join('\n')}`;
    const copiar = async () => {
        try {
            await navigator.clipboard.writeText(texto);
            setCopiado('si');
        } catch {
            setCopiado('error');
        }
    };

    return (
        <section className="rounded-2xl border border-gray-200 bg-white">
            <header className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-4 py-3">
                <h2 className="text-base font-semibold text-gray-800">
                    {nombre || 'Sin proveedor'}{' '}
                    <span className="font-normal text-gray-500">
                        ({filas.length})
                    </span>
                </h2>
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={() => void copiar()}
                        disabled={ids.length === 0}
                        className={`${botonSecundario} ${chico}`}
                    >
                        {copiado === 'si' ? (
                            <Check className="size-3.5" aria-hidden />
                        ) : (
                            <Copy className="size-3.5" aria-hidden />
                        )}
                        {copiado === 'si'
                            ? 'Copiado'
                            : copiado === 'error'
                              ? 'No se pudo copiar'
                              : 'Copiar pedido'}
                    </button>
                    {ids.length > 0 && (
                        <a
                            href={enlaceChat(whatsapp, texto)}
                            title={whatsapp ? `Abrir el chat con ${nombre}` : 'El proveedor no tiene WhatsApp cargado: elegí el chat al abrirlo'}
                            target="_blank"
                            rel="noopener noreferrer"
                            className={`${botonSecundario} ${chico}`}
                        >
                            <MessageCircle className="size-3.5" aria-hidden />{' '}
                            WhatsApp
                        </a>
                    )}
                    {gestiona && (
                        <>
                            <button
                                type="button"
                                disabled={
                                    !elegidos.some(
                                        (f) => f.estado === 'pendiente',
                                    )
                                }
                                onClick={() =>
                                    marcar(
                                        elegidos
                                            .filter(
                                                (f) => f.estado === 'pendiente',
                                            )
                                            .map((f) => f.id),
                                        'pedido',
                                    )
                                }
                                className={`${botonPrimario} ${chico}`}
                            >
                                Marcar pedido
                            </button>
                            <button
                                type="button"
                                disabled={ids.length === 0}
                                onClick={() => marcar(ids, 'recibido')}
                                className={`${botonSecundario} ${chico}`}
                            >
                                Recibido
                            </button>
                            <button
                                type="button"
                                disabled={ids.length === 0}
                                onClick={() => marcar(ids, 'descartado')}
                                className={`${botonSecundario} ${chico}`}
                            >
                                Descartar
                            </button>
                        </>
                    )}
                </div>
            </header>
            <ul className="divide-y divide-gray-100">
                {filas.map((f) => (
                    <li
                        key={f.id}
                        className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3 text-sm"
                    >
                        <input
                            type="checkbox"
                            aria-label={`Elegir ${f.descripcion}`}
                            checked={!quitados.includes(f.id)}
                            onChange={(e) => {
                                setCopiado(null);
                                setQuitados((q) =>
                                    e.target.checked
                                        ? q.filter((id) => id !== f.id)
                                        : [...q, f.id],
                                );
                            }}
                            className="size-4 accent-brand-500"
                        />
                        <div className="min-w-48 flex-1">
                            <p className="font-medium text-gray-800">
                                {f.descripcion}
                                {f.estado === 'pedido' && (
                                    <span className="ml-2 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-900">
                                        Pedido el {f.pedido}
                                    </span>
                                )}
                            </p>
                            <p className="text-xs text-gray-500">
                                {f.orden && (
                                    <>
                                        Para{' '}
                                        <Link
                                            href={route(
                                                'panel.ordenes.show',
                                                f.orden.id,
                                            )}
                                            className="font-medium text-brand-600 hover:underline"
                                        >
                                            {f.orden.numero}
                                        </Link>
                                        {' · '}
                                    </>
                                )}
                                {f.stock !== null && `Stock: ${f.stock} · `}
                                {f.usuario ?? 'Sistema'} · {f.fecha}
                                {f.nota && ` · ${f.nota}`}
                            </p>
                        </div>
                        {gestiona ? (
                            <Editar
                                f={f}
                                proveedores={proveedores}
                                cantidad={cantidades[f.id] ?? String(f.cantidad)}
                                onCantidad={(v) => {
                                    setCopiado(null);
                                    setCantidades((c) => ({ ...c, [f.id]: v }));
                                }}
                            />
                        ) : (
                            <span className="tabular-nums">× {f.cantidad}</span>
                        )}
                    </li>
                ))}
            </ul>
            {ids.length > 0 && (
                <details className="border-t border-gray-100 px-4 py-2">
                    <summary className="cursor-pointer text-xs font-medium text-gray-600">
                        Ver el mensaje
                    </summary>
                    <pre className="mt-2 rounded-lg bg-gray-50 p-3 text-xs whitespace-pre-wrap text-gray-800">
                        {texto}
                    </pre>
                </details>
            )}
        </section>
    );
}

function Editar({
    f,
    proveedores,
    cantidad,
    onCantidad,
}: {
    f: Faltante;
    proveedores: Proveedor[];
    /** La cantidad que se está escribiendo (la lleva el grupo, para armar el mensaje). */
    cantidad: string;
    onCantidad: (valor: string) => void;
}) {
    const setCantidad = onCantidad;
    const guardar = (datos: {
        cantidad?: number;
        proveedor_id?: number | null;
    }) =>
        router.patch(route('panel.faltantes.update', f.id), datos, {
            preserveScroll: true,
        });
    return (
        <div className="flex items-center gap-2">
            <input
                type="number"
                min={1}
                value={cantidad}
                aria-label={`Cantidad de ${f.descripcion}`}
                onChange={(e) => setCantidad(e.target.value)}
                onBlur={() => {
                    const n = Number(cantidad);
                    if (!Number.isInteger(n) || n < 1)
                        setCantidad(String(f.cantidad));
                    else if (n !== f.cantidad) guardar({ cantidad: n });
                }}
                className={`${inputClase} h-9 w-20`}
            />
            <select
                value={f.proveedor_id ?? ''}
                aria-label={`Proveedor de ${f.descripcion}`}
                onChange={(e) =>
                    guardar({
                        proveedor_id:
                            e.target.value === ''
                                ? null
                                : Number(e.target.value),
                    })
                }
                className={`${inputClase} h-9 w-44`}
            >
                <option value="">Sin proveedor</option>
                {/* Un proveedor desactivado sigue a la vista si ya estaba elegido. */}
                {f.proveedor_id !== null &&
                    !proveedores.some((p) => p.id === f.proveedor_id) && (
                        <option value={f.proveedor_id}>{f.proveedor}</option>
                    )}
                {proveedores.map((p) => (
                    <option key={p.id} value={p.id}>
                        {p.nombre}
                    </option>
                ))}
            </select>
            <button
                type="button"
                title="Borrar de la lista (anotado por error)"
                aria-label={`Borrar ${f.descripcion} de la lista`}
                onClick={() =>
                    router.delete(route('panel.faltantes.destroy', f.id), {
                        preserveScroll: true,
                    })
                }
                className="rounded-lg p-2 text-gray-400 hover:bg-red-50 hover:text-red-600"
            >
                <Trash2 className="size-4" />
            </button>
        </div>
    );
}

function Sugeridos({ filas }: { filas: Sugerido[] }) {
    const [agregando, setAgregando] = useState<number | null>(null);
    return (
        <section className="mt-6 rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="text-base font-semibold text-gray-800">
                Sugeridos por stock mínimo{' '}
                <span className="font-normal text-gray-500">
                    ({filas.length})
                </span>
            </h2>
            <p className="text-xs text-gray-500">
                Solo aparecen los artículos con stock mínimo cargado en el
                inventario.
            </p>
            <ul className="mt-2 divide-y divide-gray-100 text-sm">
                {filas.map((s) => (
                    <li
                        key={s.articulo_id}
                        className="flex flex-wrap items-center justify-between gap-2 py-2"
                    >
                        <span>
                            <span className="font-medium text-gray-800">
                                {s.descripcion}
                            </span>
                            <span className="block text-xs text-gray-500">
                                Stock {s.stock} de {s.stock_minimo}
                                {s.en_camino > 0 &&
                                    ` · ${s.en_camino} en camino`}{' '}
                                · {s.proveedor ?? 'Sin proveedor elegido'}
                            </span>
                        </span>
                        <button
                            type="button"
                            disabled={agregando !== null}
                            onClick={() =>
                                router.post(
                                    route('panel.faltantes.store'),
                                    {
                                        articulo_inventario_id: s.articulo_id,
                                        cantidad: s.cantidad,
                                    },
                                    {
                                        preserveScroll: true,
                                        onStart: () =>
                                            setAgregando(s.articulo_id),
                                        onFinish: () => setAgregando(null),
                                    },
                                )
                            }
                            className={`${botonSecundario} ${chico}`}
                        >
                            <Plus className="size-3.5" aria-hidden /> Pedir{' '}
                            {s.cantidad}
                        </button>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Cerrado({ f }: { f: Faltante }) {
    const gestiona = usePuede()('faltantes.gestionar');
    return (
        <li className="flex flex-wrap items-center justify-between gap-2 py-2">
            <span>
                {f.cantidad} × {f.descripcion}
                <span className="block text-xs text-gray-500">
                    {f.estado_texto} el {f.cerrado} ·{' '}
                    {f.proveedor ?? 'Sin proveedor'}
                </span>
            </span>
            {gestiona && (
                <button
                    type="button"
                    onClick={() => marcar([f.id], 'pendiente')}
                    className="text-xs font-medium text-brand-600 underline"
                >
                    Volver a pedir
                </button>
            )}
        </li>
    );
}

function ModalAgregar({
    proveedores,
    onClose,
}: {
    proveedores: Proveedor[];
    onClose: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        articulo_inventario_id: null as number | null,
        descripcion: '',
        cantidad: '1',
        proveedor_id: '',
        nota: '',
    });
    return (
        <Modal abierto titulo="Agregar faltante" onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.faltantes.store'), {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
                className="space-y-4"
            >
                {data.articulo_inventario_id === null && (
                    <BuscadorProducto
                        tipo="articulo"
                        permitirSinStock
                        placeholder="Buscar en el inventario…"
                        onElegir={(p) =>
                            setData((d) => ({
                                ...d,
                                articulo_inventario_id: p.id,
                                descripcion: p.nombre.slice(0, 200),
                            }))
                        }
                    />
                )}
                <div className="grid grid-cols-[1fr_6rem] gap-3">
                    <Campo
                        label="Qué falta"
                        ayuda="Si no está en el inventario, escribilo."
                        error={
                            errors.descripcion ?? errors.articulo_inventario_id
                        }
                    >
                        <input
                            value={data.descripcion}
                            onChange={(e) =>
                                setData((d) => ({
                                    ...d,
                                    descripcion: e.target.value,
                                    articulo_inventario_id: null,
                                }))
                            }
                            maxLength={200}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Cantidad" error={errors.cantidad}>
                        <input
                            type="number"
                            min={1}
                            value={data.cantidad}
                            onChange={(e) =>
                                setData('cantidad', e.target.value)
                            }
                            className={inputClase}
                        />
                    </Campo>
                </div>
                <Campo label="Proveedor" error={errors.proveedor_id}>
                    <select
                        value={data.proveedor_id}
                        onChange={(e) =>
                            setData('proveedor_id', e.target.value)
                        }
                        className={inputClase}
                    >
                        <option value="">
                            El elegido del artículo, si tiene
                        </option>
                        {proveedores.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.nombre}
                            </option>
                        ))}
                    </select>
                </Campo>
                <Campo label="Nota (opcional)" error={errors.nota}>
                    <input
                        value={data.nota}
                        onChange={(e) => setData('nota', e.target.value)}
                        maxLength={500}
                        className={inputClase}
                    />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        disabled={
                            processing || data.descripcion.trim().length < 2
                        }
                        className={botonPrimario}
                    >
                        Agregar
                    </button>
                </div>
            </form>
        </Modal>
    );
}
