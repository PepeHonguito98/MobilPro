/**
 * Una carga de Clini (/panel/clini/{id}): lo que leyó, a qué artículo corresponde cada renglón y la confirmación.
 * El servidor vuelve a controlar todo al confirmar (App\Support\Clini\Cargas).
 */
import { Link, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, FileText, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal, ModalConfirmar } from '@/components/clientes/ui';
import { ModalMotivo, Opciones } from '@/components/finanzas/Comun';
import { AltaRapida } from '@/components/finanzas/CompraRetiro';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import AdminLayout from '@/layouts/AdminLayout';
import { normalizarImporte, soloImporte } from '@/lib/importe';
import { EtiquetaEstado } from '@/pages/Clini/Index';
import type { ResumenCarga } from '@/pages/Clini/Index';
import { moneda } from '@/types/clientes';
import type { MarcaOpcion } from '@/types/inventario';

type Articulo = { id: number; nombre: string; stock?: number | null };
type Leido = {
    texto: string;
    nombre: string | null;
    categoria: string | null;
    en_dolares: string | null;
    marca?: string | null;
    modelo?: string | null;
    calidad?: string | null;
    con_marco?: boolean | null;
    color?: string | null;
};
type Renglon = {
    id: number;
    coincidencia: 'encontrado' | 'dudoso' | 'nuevo';
    cantidad: number | null;
    costo: string | null;
    precio_venta: string | null;
    articulo: Articulo | null;
    candidatos: Articulo[];
    leido: Leido | null;
};
type Carga = ResumenCarga & {
    texto: string | null;
    aviso: string | null;
    proveedor_leido: string | null;
    comprobante_leido: string | null;
    proveedor_elegido: ProveedorElegido | null;
    motivo_reversion: string | null;
    compra_revertida: boolean;
    renglones: Renglon[];
};
type Props = {
    carga: Carga;
    demo: boolean;
    maximo: number;
    comprobantes: { valor: string; texto: string }[];
    marcas: MarcaOpcion[];
    categorias: Record<string, string> | null;
    puede_revertir: boolean;
};

/** Renglón mientras se corrige. clave: estable aunque todavía no tenga id. */
type Fila = { clave: string; id: number | null; articulo: Articulo | null; cantidad: string; costo: string; precio: string; candidatos: Articulo[]; leido: Leido | null; coincidencia: Renglon['coincidencia'] | null };

export default function PaginaCarga(p: Props) {
    const { carga } = p;
    const avatar = Boolean(usePage().props.avatar?.activo);
    const [modal, setModal] = useState<'revertir' | 'reabrir' | 'eliminar' | null>(null);

    return (
        <AdminLayout title={`Clini · Carga n.º ${carga.id}`}>
            <AvisoExito />
            <header className="mb-4 flex flex-wrap items-start justify-between gap-3 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="min-w-0 text-sm">
                    <Link href={route('panel.clini.index')} className="text-xs font-medium text-brand-600 hover:underline">
                        ← Todas las cargas
                    </Link>
                    <p className="mt-1 flex flex-wrap items-center gap-2 text-base font-semibold text-gray-800">
                        Carga n.º {carga.id} <EtiquetaEstado carga={carga} />
                    </p>
                    <p className="text-gray-600">{[carga.fecha, carga.usuario, carga.destino, carga.proveedor].filter(Boolean).join(' · ')}</p>
                    {carga.confirmada && <p className="text-xs text-gray-500">Confirmada el {carga.confirmada}</p>}
                    {carga.revertida && (
                        <p className="text-xs text-red-700">
                            Revertida el {carga.revertida}: {carga.motivo_reversion}
                        </p>
                    )}
                    {carga.compra_revertida && <p className="text-xs text-red-700">La compra ya se revirtió desde Proveedores: estas unidades salieron del stock.</p>}
                </div>
                <div className="flex flex-wrap gap-2">
                    {carga.archivo && (
                        <a href={route('panel.clini.archivo', carga.id)} target="_blank" rel="noreferrer" className={botonSecundario}>
                            <FileText className="size-4" aria-hidden /> Ver PDF
                        </a>
                    )}
                    {p.puede_revertir && carga.estado === 'confirmada' && (
                        <button type="button" className={botonSecundario} onClick={() => setModal('revertir')}>
                            Revertir
                        </button>
                    )}
                    {avatar && carga.estado !== 'borrador' && (
                        <button type="button" className={botonSecundario} onClick={() => setModal('reabrir')}>
                            Corregir
                        </button>
                    )}
                    {avatar && (
                        <button type="button" className={botonSecundario} onClick={() => setModal('eliminar')}>
                            Eliminar
                        </button>
                    )}
                </div>
            </header>
            {carga.aviso && (
                <p role="status" className="mb-4 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden /> {carga.aviso}
                </p>
            )}
            {carga.texto && (
                <details className="mb-4 rounded-2xl border border-gray-200 bg-white">
                    <summary className="cursor-pointer px-4 py-3 text-sm font-medium text-gray-700">Texto original</summary>
                    <p className="border-t border-gray-100 px-4 py-3 text-sm break-words whitespace-pre-wrap text-gray-600">{carga.texto}</p>
                </details>
            )}

            {carga.estado === 'borrador' ? <Borrador key={carga.id} {...p} /> : <Detalle renglones={carga.renglones} />}

            {modal !== null && (
                <ModalMotivo
                    abierto
                    titulo={{ revertir: 'Revertir la carga', reabrir: 'Corregir la carga', eliminar: 'Eliminar la carga' }[modal]}
                    url={route({ revertir: 'panel.clini.revertir', reabrir: 'panel.avatar.clini.reabrir', eliminar: 'panel.avatar.clini.eliminar' }[modal], carga.id)}
                    boton={{ revertir: 'Revertir', reabrir: 'Corregir', eliminar: 'Eliminar' }[modal]}
                    onClose={() => setModal(null)}
                    texto={
                        <p>
                            {carga.estado === 'confirmada' && 'Las unidades salen del stock y, si fue una compra, también de la cuenta del proveedor. '}
                            {modal === 'reabrir' && 'La carga vuelve a ser un borrador para corregirla y confirmarla otra vez.'}
                            {modal === 'eliminar' && 'La carga y su PDF se borran. Queda registrado en las intervenciones.'}
                        </p>
                    }
                />
            )}
        </AdminLayout>
    );
}

/** Carga cerrada: solo lectura. */
function Detalle({ renglones }: { renglones: Renglon[] }) {
    return (
        <ul className="mb-4 divide-y divide-gray-100 rounded-2xl border border-gray-200 bg-white text-sm">
            {renglones.map((r) => (
                <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <span className="min-w-0">
                        <span className="font-medium text-gray-800">{r.articulo?.nombre ?? 'Sin artículo'}</span>
                        {r.leido && <span className="block text-xs text-gray-500">Leído: {r.leido.texto}</span>}
                    </span>
                    <span className="text-gray-700 tabular-nums">
                        {r.cantidad ?? '—'} u.{r.costo && ` · ${moneda(r.costo)} c/u`}
                    </span>
                </li>
            ))}
        </ul>
    );
}

const ESTADO = {
    encontrado: ['Encontrado', 'bg-green-100 text-green-800'],
    elegido: ['Elegido', 'bg-green-100 text-green-800'],
    dudoso: ['Dudoso', 'bg-amber-100 text-amber-900'],
    nuevo: ['Nuevo', 'bg-blue-100 text-blue-800'],
} as const;

function Borrador({ carga, maximo, comprobantes, marcas, categorias }: Props) {
    const [filas, setFilas] = useState<Fila[]>(() =>
        carga.renglones.map((r) => ({
            clave: `r${r.id}`,
            id: r.id,
            articulo: r.articulo,
            cantidad: r.cantidad === null ? '' : String(r.cantidad),
            costo: r.costo === null ? '' : r.costo.replace(/\.00$/, '').replace('.', ','),
            precio: r.precio_venta === null ? '' : r.precio_venta.replace(/\.00$/, '').replace('.', ','),
            candidatos: r.candidatos,
            leido: r.leido,
            coincidencia: r.coincidencia,
        })),
    );
    const [siguiente, setSiguiente] = useState(1);
    const [alta, setAlta] = useState<Fila | null>(null);
    const [descartar, setDescartar] = useState(false);
    const [proveedor, setProveedor] = useState<ProveedorElegido | null>(carga.proveedor_elegido);
    const f = useForm({ destino: '', comprobante_tipo: '', comprobante_numero: carga.comprobante_leido ?? '', vencimiento: '' });
    const borrar = useForm({});
    const errores = f.errors as Record<string, string | undefined>;
    const esCompra = f.data.destino === 'compra';

    const cambiar = (clave: string, c: Partial<Fila>) => setFilas((fs) => fs.map((x) => (x.clave === clave ? { ...x, ...c } : x)));
    const renglones = filas.map((x) => ({ id: x.id, articulo_id: x.articulo?.id ?? null, cantidad: x.cantidad, costo: normalizarImporte(x.costo), precio_venta: normalizarImporte(x.precio) }));
    const sinArticulo = filas.filter((x) => x.articulo === null).length;
    const sinCantidad = filas.filter((x) => !(Number(x.cantidad) > 0)).length;
    const sinCosto = esCompra ? filas.filter((x) => !(Number(x.costo.replace(',', '.')) > 0)).length : 0;
    // Solo para mostrar: el total de la compra lo calcula el servidor.
    const total = filas.reduce((s, x) => s + Math.round((Number(x.costo.replace(',', '.')) || 0) * 100) * (Number(x.cantidad) || 0), 0) / 100;
    const unidades = filas.reduce((s, x) => s + (Number(x.cantidad) || 0), 0);
    const falta = [
        filas.length === 0 && 'agregar un renglón',
        sinArticulo > 0 && `elegir el artículo en ${sinArticulo}`,
        sinCantidad > 0 && `la cantidad en ${sinCantidad}`,
        sinCosto > 0 && `el costo en ${sinCosto}`,
        f.data.destino === '' && 'decir cómo entra',
        esCompra && proveedor === null && 'elegir el proveedor',
    ].filter(Boolean);
    const otros = Object.entries(errores).filter(([k]) => !/^renglones\.\d+\./.test(k) && !['destino', 'proveedor_id', 'vencimiento', 'comprobante_numero'].includes(k));

    const guardar = () => {
        f.transform(() => ({ renglones }) as never);
        f.put(route('panel.clini.update', carga.id), {
            preserveScroll: true,
            // Los renglones nuevos reciben su id.
            onSuccess: (pag) => {
                const ids = (pag.props.carga as Carga | undefined)?.renglones.map((r) => r.id) ?? [];
                setFilas((fs) => fs.map((x, i) => ({ ...x, id: ids[i] ?? x.id })));
            },
        });
    };
    const confirmar = () => {
        f.transform((d) => ({ ...d, renglones, proveedor_id: esCompra ? (proveedor?.id ?? null) : null, comprobante_tipo: d.comprobante_tipo || null, vencimiento: d.vencimiento || null }) as never);
        f.post(route('panel.clini.confirmar', carga.id), { preserveScroll: true });
    };

    return (
        <>
            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                    <h2 className="text-sm font-semibold text-gray-800">
                        {filas.length} {filas.length === 1 ? 'renglón' : 'renglones'} · {unidades} unidades
                    </h2>
                    <p className="text-xs text-gray-500">Compará cada renglón con el original: la IA puede equivocarse.</p>
                </div>
                <ul className="divide-y divide-gray-100">
                    {filas.map((x, i) => (
                        <li key={x.clave} className="grid gap-3 px-4 py-4 lg:grid-cols-[1fr_7rem_10rem_10rem_2rem]">
                            <ElegirArticulo fila={x} error={errores[`renglones.${i}.articulo_id`]} onCambio={(a) => cambiar(x.clave, { articulo: a })} onAlta={() => setAlta(x)} />
                            <Campo label="Cantidad" error={errores[`renglones.${i}.cantidad`]}>
                                <input
                                    inputMode="numeric"
                                    value={x.cantidad}
                                    onChange={(e) => cambiar(x.clave, { cantidad: e.target.value.replace(/\D/g, '') })}
                                    className={`${inputClase} ${x.cantidad === '' ? 'border-amber-400!' : ''}`}
                                />
                            </Campo>
                            <Campo
                                label="Costo c/u ($)"
                                error={errores[`renglones.${i}.costo`] ?? errores[`lineas.${i}.costo_unitario`]}
                                ayuda={x.leido?.en_dolares ? `En la lista: US$ ${x.leido.en_dolares}. Cargalo en pesos.` : undefined}
                            >
                                <input
                                    inputMode="decimal"
                                    value={x.costo}
                                    onChange={(e) => cambiar(x.clave, { costo: soloImporte(e.target.value) })}
                                    className={`${inputClase} ${x.costo === '' && f.data.destino !== 'ingreso' ? 'border-amber-400!' : ''}`}
                                />
                            </Campo>
                            <Campo
                                label="Precio de venta ($)"
                                error={errores[`renglones.${i}.precio_venta`] ?? errores[`lineas.${i}.precio_venta`]}
                                ayuda={f.data.destino === 'ingreso' ? 'Se usa solo en una compra a proveedor.' : 'Opcional: el de este proveedor.'}
                            >
                                <input
                                    inputMode="decimal"
                                    value={x.precio}
                                    placeholder="Sin cambiar"
                                    onChange={(e) => cambiar(x.clave, { precio: soloImporte(e.target.value) })}
                                    className={inputClase}
                                />
                            </Campo>
                            <button
                                type="button"
                                aria-label={`Quitar el renglón ${i + 1}`}
                                className="flex size-9 items-center justify-center justify-self-end rounded-lg text-gray-400 hover:bg-gray-100 hover:text-red-600 lg:mt-6"
                                onClick={() => setFilas((fs) => fs.filter((y) => y.clave !== x.clave))}
                            >
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        </li>
                    ))}
                </ul>
                {filas.length < maximo && (
                    <div className="border-t border-gray-100 px-4 py-3">
                        <button
                            type="button"
                            className="inline-flex items-center gap-1 text-sm font-medium text-brand-600 hover:underline"
                            onClick={() => {
                                setFilas((fs) => [...fs, { clave: `n${siguiente}`, id: null, articulo: null, cantidad: '', costo: '', precio: '', candidatos: [], leido: null, coincidencia: null }]);
                                setSiguiente((n) => n + 1);
                            }}
                        >
                            <Plus className="size-4" aria-hidden /> Agregar un renglón
                        </button>
                    </div>
                )}
            </section>

            <section className="mb-4 space-y-4 rounded-2xl border border-gray-200 bg-white p-4">
                <h2 className="text-sm font-semibold text-gray-800">¿Cómo entra?</h2>
                <div className="grid gap-2 sm:grid-cols-2">
                    {(
                        [
                            ['compra', 'Compra a proveedor', 'Entra al stock, actualiza los costos y queda como deuda. Se paga después desde Proveedores.'],
                            ['ingreso', 'Solo ingreso de stock', 'Suma las unidades. No cambia costos ni deudas.'],
                        ] as const
                    ).map(([v, t, ayuda]) => (
                        <label key={v} className={`flex cursor-pointer gap-2 rounded-lg border p-3 text-sm ${f.data.destino === v ? 'border-brand-500 ring-1 ring-brand-500' : 'border-gray-200'}`}>
                            <input type="radio" name="destino" checked={f.data.destino === v} onChange={() => f.setData('destino', v)} className="mt-0.5 accent-brand-500" />
                            <span>
                                <span className="font-medium text-gray-800">{t}</span>
                                <span className="block text-xs text-gray-500">{ayuda}</span>
                            </span>
                        </label>
                    ))}
                </div>
                {errores.destino && <p className="text-sm text-red-700">{errores.destino}</p>}
                {esCompra && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <SelectorProveedor
                                valor={proveedor}
                                onChange={setProveedor}
                                error={errores.proveedor_id}
                                urlBuscar="panel.clini.proveedores.opciones"
                                urlCrear="panel.clini.proveedores.rapido"
                            />
                            {carga.proveedor_leido && proveedor === null && <p className="mt-1 text-xs text-gray-500">Clini leyó: {carga.proveedor_leido}</p>}
                        </div>
                        <Campo label="Vencimiento (opcional)" error={errores.vencimiento}>
                            <input type="date" value={f.data.vencimiento} onChange={(e) => f.setData('vencimiento', e.target.value)} className={inputClase} />
                        </Campo>
                        <Campo label="Comprobante (opcional)">
                            <select value={f.data.comprobante_tipo} onChange={(e) => f.setData('comprobante_tipo', e.target.value)} className={inputClase}>
                                <Opciones opciones={comprobantes} vacia="Sin comprobante" />
                            </select>
                        </Campo>
                        <Campo label="Número (opcional)" error={errores.comprobante_numero}>
                            <input value={f.data.comprobante_numero} maxLength={60} onChange={(e) => f.setData('comprobante_numero', e.target.value)} className={inputClase} />
                        </Campo>
                    </div>
                )}
                {otros.map(([k, v]) => (
                    <p key={k} role="alert" className="text-sm text-red-700">
                        {v}
                    </p>
                ))}
                {falta.length > 0 && <p className="text-xs text-amber-800">Para confirmar falta: {falta.join(', ')}.</p>}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <button type="button" className={botonSecundario} onClick={() => setDescartar(true)}>
                        Descartar
                    </button>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row">
                        <button type="button" className={botonSecundario} disabled={f.processing} onClick={guardar}>
                            Guardar borrador
                        </button>
                        <button type="button" className={botonPrimario} disabled={f.processing || falta.length > 0} onClick={confirmar}>
                            {f.processing ? 'Guardando…' : esCompra ? `Confirmar compra por ${moneda(total.toFixed(2))}` : `Confirmar ${unidades} unidades`}
                        </button>
                    </div>
                </div>
            </section>

            {alta !== null && (
                <Modal abierto titulo="Artículo nuevo" onClose={() => setAlta(null)}>
                    {alta.leido && <p className="mb-3 text-sm text-gray-600">Clini leyó: «{alta.leido.texto}»</p>}
                    <AltaRapida
                        url={route('panel.clini.articulos.store')}
                        marcas={marcas}
                        categorias={categorias}
                        inicial={{
                            nombre: alta.leido?.nombre,
                            categoria: alta.leido?.categoria,
                            marca: alta.leido?.marca,
                            modelo: alta.leido?.modelo,
                            calidad: alta.leido?.calidad,
                            con_marco: alta.leido?.con_marco,
                            color: alta.leido?.color,
                        }}
                        proveedor={{
                            inicial: proveedor,
                            // El costo en pesos es el del renglón (si la persona lo corrigió, el corregido); si se leyó en dólares, ese.
                            costo: alta.leido?.en_dolares ?? (normalizarImporte(filas.find((f) => f.clave === alta.clave)?.costo ?? '') || null),
                            moneda: alta.leido?.en_dolares ? 'USD' : 'ARS',
                            urlBuscar: 'panel.clini.proveedores.opciones',
                            urlCrear: 'panel.clini.proveedores.rapido',
                        }}
                        onCreado={(a) => {
                            cambiar(alta.clave, { articulo: { ...a, stock: 0 } });
                            setAlta(null);
                        }}
                        onCancelar={() => setAlta(null)}
                    />
                </Modal>
            )}
            <ModalConfirmar
                abierto={descartar}
                titulo="Descartar la carga"
                textoBoton="Descartar"
                peligro
                procesando={borrar.processing}
                onConfirmar={() => borrar.post(route('panel.clini.descartar', carga.id))}
                onClose={() => setDescartar(false)}
            >
                <p>No entra nada al stock{carga.archivo && ' y el PDF se borra'}. Los artículos nuevos que hayas creado quedan en el inventario, con stock 0.</p>
            </ModalConfirmar>
        </>
    );
}

function ElegirArticulo({ fila, error, onCambio, onAlta }: { fila: Fila; error?: string; onCambio: (a: Articulo | null) => void; onAlta: () => void }) {
    const [buscando, setBuscando] = useState(false);
    const estado = fila.articulo === null ? (fila.coincidencia === 'dudoso' ? 'dudoso' : 'nuevo') : fila.coincidencia === 'encontrado' && fila.candidatos.some((c) => c.id === fila.articulo?.id) ? 'encontrado' : 'elegido';
    const [texto, color] = ESTADO[estado];

    return (
        <div className="min-w-0 space-y-2 text-sm">
            {fila.leido && <p className="text-gray-600">«{fila.leido.texto}»</p>}
            {fila.articulo !== null ? (
                <p className="flex flex-wrap items-center gap-2">
                    <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${color}`}>{texto}</span>
                    <span className="font-medium text-gray-800">{fila.articulo.nombre}</span>
                    {typeof fila.articulo.stock === 'number' && <span className="text-xs text-gray-500">hay {fila.articulo.stock}</span>}
                    <button type="button" className="text-xs font-medium text-brand-600 hover:underline" onClick={() => onCambio(null)}>
                        Cambiar
                    </button>
                </p>
            ) : (
                <div className="space-y-2">
                    <p className="flex flex-wrap items-center gap-2 text-gray-700">
                        <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${color}`}>{texto}</span>
                        {estado === 'dudoso' ? '¿Cuál de estos es?' : fila.candidatos.length > 0 ? 'No está igual. Hay parecidos:' : 'Buscalo o crealo.'}
                    </p>
                    {fila.candidatos.length > 0 && (
                        <ul className="space-y-1">
                            {fila.candidatos.map((c) => (
                                <li key={c.id}>
                                    <button
                                        type="button"
                                        className="w-full rounded-lg border border-gray-200 px-3 py-2 text-left hover:border-brand-400 hover:bg-gray-50"
                                        onClick={() => onCambio(c)}
                                    >
                                        {c.nombre} <span className="text-xs text-gray-500">· hay {c.stock ?? 'sin cargar'}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {buscando && (
                        <BuscadorProducto
                            tipo="articulo"
                            permitirSinStock
                            placeholder="Buscar en el inventario…"
                            onElegir={(a) => {
                                onCambio({ id: a.id, nombre: a.nombre, stock: a.stock });
                                setBuscando(false);
                            }}
                        />
                    )}
                    <div className="flex flex-wrap gap-3 text-xs font-medium text-brand-600">
                        {!buscando && (
                            <button type="button" className="hover:underline" onClick={() => setBuscando(true)}>
                                Buscar otro
                            </button>
                        )}
                        <button type="button" className="hover:underline" onClick={onAlta}>
                            Crear artículo nuevo
                        </button>
                    </div>
                </div>
            )}
            {error && <p className="text-xs text-red-600">{error}</p>}
        </div>
    );
}
