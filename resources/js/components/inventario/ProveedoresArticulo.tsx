/**
 * Proveedores del artículo en su ficha, con el stock por proveedor (cuando la base lo tiene).
 *
 * - Cada proveedor: stock, precio de venta, costo, referencia y observaciones. «Sin proveedor» si tiene stock.
 * - «Elegir» (con «inventario.editar») lo vuelve el preferido: el artículo pasa a tener su precio.
 * - El precio de cada proveedor se cambia acá con «inventario.valores».
 * - «Pasar stock» (con «inventario.editar»): unidades de un proveedor a otro, con motivo. El total no cambia.
 * El servidor controla todo (ValoresArticulo); acá solo se muestra y se piden los cambios.
 */
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { usePuede } from '@/lib/permisos';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import type { ArticuloListado, PorProveedor } from '@/types/inventario';

type Props = {
    articulo: ArticuloListado;
    precio: (valor: number) => string;
};

const boton = 'rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50';
const campo =
    'h-9 w-full rounded-lg border border-gray-300 px-2 text-sm focus:border-brand-300 focus:ring-2 focus:ring-brand-500/10 focus:outline-none';

function PrecioEditable({ articuloId, fila, precio }: { articuloId: number; fila: PorProveedor; precio: (v: number) => string }) {
    const [editando, setEditando] = useState(false);
    const [valor, setValor] = useState(fila.precio?.replace('.', ',') ?? '');
    const [error, setError] = useState<string | null>(null);
    const [guardando, setGuardando] = useState(false);
    const guardar = (e: FormEvent) => {
        e.preventDefault();
        router.patch(
            route('panel.inventario.proveedor.precio', articuloId),
            { proveedor_id: fila.id, precio: valor },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setGuardando(true),
                onSuccess: () => {
                    setEditando(false);
                    setError(null);
                },
                onError: (er) => setError(er.precio ?? er.proveedor_id ?? 'No se pudo guardar el precio.'),
                onFinish: () => setGuardando(false),
            },
        );
    };
    if (!editando) {
        return (
            <button
                type="button"
                onClick={() => setEditando(true)}
                className="font-medium text-gray-900 tabular-nums underline decoration-dotted underline-offset-2"
            >
                {fila.precio ? precio(Number(fila.precio)) : 'Cargar precio'}
            </button>
        );
    }

    return (
        <form onSubmit={guardar} className="flex items-center gap-1">
            <input
                autoFocus
                value={valor}
                onChange={(e) => setValor(e.target.value)}
                inputMode="decimal"
                aria-label={`Precio con ${fila.nombre}`}
                className="h-8 w-28 rounded-lg border border-gray-300 px-2 text-right text-sm"
            />
            <button type="submit" disabled={guardando} className={boton}>
                Guardar
            </button>
            <button type="button" onClick={() => setEditando(false)} className="px-1 text-xs text-gray-500">
                Cancelar
            </button>
            {error && <span className="block w-full text-xs text-error-600">{error}</span>}
        </form>
    );
}

function PasarStock({ articulo, filas }: { articulo: ArticuloListado; filas: PorProveedor[] }) {
    const [abierto, setAbierto] = useState(false);
    const conStock = filas.filter((f) => f.stock > 0);
    const valorDe = (id: number | null) => (id === null ? '' : String(id));
    const { data, setData, post, processing, errors, reset } = useForm({
        de: valorDe(conStock[0]?.id ?? null),
        a: valorDe(filas.find((f) => f.id !== (conStock[0]?.id ?? null))?.id ?? null),
        cantidad: '1',
        motivo: '',
    });
    if (conStock.length === 0 || filas.length < 2) {
        return null;
    }
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.inventario.pasar_stock', articulo.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                reset();
                setAbierto(false);
            },
        });
    };
    if (!abierto) {
        return (
            <button type="button" onClick={() => setAbierto(true)} className={`${boton} mt-2`}>
                Pasar stock a otro proveedor
            </button>
        );
    }

    return (
        <form onSubmit={enviar} className="mt-2 space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3">
            <p className="text-xs text-gray-600">Para corregir de qué proveedor son las unidades. El stock total no cambia.</p>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-[1fr_1fr_5rem]">
                <label className="text-xs text-gray-600">
                    De
                    <select value={data.de} onChange={(e) => setData('de', e.target.value)} className={campo}>
                        {conStock.map((f) => (
                            <option key={f.id ?? 'sin'} value={valorDe(f.id)}>
                                {f.nombre} ({f.stock})
                            </option>
                        ))}
                    </select>
                </label>
                <label className="text-xs text-gray-600">
                    A
                    <select value={data.a} onChange={(e) => setData('a', e.target.value)} className={campo}>
                        {filas
                            .filter((f) => valorDe(f.id) !== data.de)
                            .map((f) => (
                                <option key={f.id ?? 'sin'} value={valorDe(f.id)}>
                                    {f.nombre}
                                </option>
                            ))}
                        {!filas.some((f) => f.id === null) && data.de !== '' && <option value="">Sin proveedor</option>}
                    </select>
                </label>
                <label className="text-xs text-gray-600">
                    Unidades
                    <input value={data.cantidad} onChange={(e) => setData('cantidad', e.target.value)} inputMode="numeric" className={campo} />
                </label>
            </div>
            <label className="block text-xs text-gray-600">
                Motivo
                <input
                    value={data.motivo}
                    onChange={(e) => setData('motivo', e.target.value)}
                    className={campo}
                    placeholder="Ej.: estaban cargadas en el otro proveedor"
                />
            </label>
            {(errors.cantidad || errors.motivo || errors.a || errors.de) && (
                <p className="text-xs text-error-600">{errors.cantidad ?? errors.motivo ?? errors.a ?? errors.de}</p>
            )}
            <div className="flex justify-end gap-2">
                <button type="button" onClick={() => setAbierto(false)} className={boton}>
                    Cancelar
                </button>
                <button
                    type="submit"
                    disabled={processing}
                    className="rounded-lg bg-brand-500 px-3 py-1 text-xs font-medium text-white hover:bg-brand-600 disabled:opacity-50"
                >
                    Pasar
                </button>
            </div>
        </form>
    );
}

/** «Agregar proveedor»: cualquiera del registro o uno nuevo, con su precio de venta (opcional, con «inventario.valores»). */
function AgregarProveedor({ articuloId, conPrecio }: { articuloId: number; conPrecio: boolean }) {
    const [abierto, setAbierto] = useState(false);
    const [proveedor, setProveedor] = useState<ProveedorElegido | null>(null);
    const { data, setData, post, processing, errors, reset } = useForm({ proveedor_id: 0, precio: '' });
    if (!abierto) {
        return (
            <button type="button" onClick={() => setAbierto(true)} className={`${boton} mt-2 mr-2`}>
                + Agregar proveedor
            </button>
        );
    }
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.inventario.proveedor.agregar', articuloId), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                reset();
                setProveedor(null);
                setAbierto(false);
            },
        });
    };

    return (
        <form onSubmit={enviar} className="mt-2 space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3">
            <SelectorProveedor
                valor={proveedor}
                onChange={(p) => {
                    setProveedor(p);
                    setData('proveedor_id', p?.id ?? 0);
                }}
                error={errors.proveedor_id}
                urlBuscar="panel.inventario.proveedores"
                urlCrear="panel.inventario.proveedor_nuevo"
            />
            {conPrecio && (
                <label className="block text-xs text-gray-600">
                    Precio de venta con este proveedor (opcional)
                    <input value={data.precio} onChange={(e) => setData('precio', e.target.value)} inputMode="decimal" className={campo} />
                </label>
            )}
            {errors.precio && <p className="text-xs text-error-600">{errors.precio}</p>}
            <div className="flex justify-end gap-2">
                <button type="button" onClick={() => setAbierto(false)} className={boton}>
                    Cancelar
                </button>
                <button
                    type="submit"
                    disabled={processing || proveedor === null}
                    className="rounded-lg bg-brand-500 px-3 py-1 text-xs font-medium text-white hover:bg-brand-600 disabled:opacity-50"
                >
                    Agregar
                </button>
            </div>
        </form>
    );
}

export default function ProveedoresArticulo({ articulo: a, precio }: Props) {
    const puede = usePuede();
    const puedeEditar = puede('inventario.editar');
    const puedeValores = puede('inventario.valores');
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const filas = a.por_proveedor;
    const datos = new Map(a.detalle.proveedores.map((p) => [p.id, p]));
    const elegir = (proveedorId: number) => {
        router.put(
            route('panel.inventario.proveedor', a.id),
            { proveedor_id: proveedorId },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => {
                    setGuardando(true);
                    setError(null);
                },
                onError: (e) => setError(e.proveedor_id ?? 'No se pudo cambiar el proveedor.'),
                onFinish: () => setGuardando(false),
            },
        );
    };

    return (
        <>
            {filas.length === 0 && <p className="text-sm text-gray-500">Todavía no tiene proveedores.</p>}
            <ul className={filas.length === 0 ? 'hidden' : 'divide-y divide-gray-100 rounded-lg border border-gray-200'}>
                {filas.map((f) => {
                    const extra = f.id !== null ? datos.get(f.id) : undefined;
                    return (
                        <li key={f.id ?? 'sin'} className="px-3 py-2 text-sm text-gray-800">
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span className="font-medium">{f.nombre}</span>
                                {f.preferido && f.id !== null && (
                                    <span className="rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-medium text-brand-600">Elegido</span>
                                )}
                                <span className="text-xs text-gray-500">Stock {f.stock}</span>
                                <span className="ml-auto flex items-center gap-2">
                                    {f.precio !== undefined &&
                                        (puedeValores && f.id !== null ? (
                                            <PrecioEditable articuloId={a.id} fila={f} precio={precio} />
                                        ) : f.precio === null ? (
                                            <span className="text-xs text-gray-500">Sin precio</span>
                                        ) : (
                                            <span className="font-medium tabular-nums">{precio(Number(f.precio))}</span>
                                        ))}
                                    {puedeEditar && f.id !== null && !f.preferido && (
                                        <button type="button" disabled={guardando} onClick={() => elegir(f.id as number)} className={boton}>
                                            Elegir
                                        </button>
                                    )}
                                </span>
                            </div>
                            {f.costo !== undefined && f.id !== null && (
                                <span className="block text-xs text-gray-500">
                                    {f.costo === null
                                        ? 'Sin costo cargado'
                                        : `Costo ${f.costo.pesos === null ? '(falta el valor de la divisa)' : precio(Number(f.costo.pesos))}${f.costo.moneda !== 'ARS' ? ` · ${f.costo.moneda} ${f.costo.precio.replace('.', ',')}` : ''}`}
                                </span>
                            )}
                            {extra?.referencia && <span className="block text-xs text-gray-500">Referencia: {extra.referencia}</span>}
                            {extra?.observaciones && (
                                <span className="block text-xs break-words whitespace-pre-line text-gray-500">{extra.observaciones}</span>
                            )}
                        </li>
                    );
                })}
            </ul>
            {error && <p className="mt-2 text-sm text-error-600">{error}</p>}
            {puedeEditar && <AgregarProveedor key={`agregar-${a.id}`} articuloId={a.id} conPrecio={puedeValores} />}
            {puedeEditar && <PasarStock key={a.id} articulo={a} filas={filas} />}
        </>
    );
}
