/**
 * Recorrido de un recuento de stock: muestra un producto por vez y pregunta cuántas unidades hay (sin mostrar el
 * stock del sistema, para no condicionar el conteo). Al guardar, Laravel ajusta el stock si hay diferencia y el
 * producto pasa a verde. «Saltar» lo deja para después. La pestaña «Contados» lista lo hecho; con el MODO AVATAR
 * cada conteo se puede deshacer (vuelve a rojo).
 */
import { router, useForm } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { enviarJson } from '@/lib/http';
import { moneda } from '@/types/clientes';
import type { ValoresArticulo } from '@/types/inventario';

/** valores: solo Socio y Programador («inventario.valores»): precio y costo para cargarlos al contar. */
type ArticuloRecuento = { id: number; nombre: string; foto: string | null; valores?: ValoresArticulo };
type Contado = {
    id: number;
    articulo: ArticuloRecuento;
    stock_sistema: number;
    cantidad: number;
    diferencia: number;
    origen: 'recuento' | 'venta';
    usuario: string | null;
    fecha: string | null;
};
type Datos = {
    id: number;
    categoria: string;
    abierto: boolean;
    resumen: { total: number; contados: number; pendientes: number; con_diferencia: number };
    pendientes: ArticuloRecuento[];
    contados: Contado[];
};

export default function ModoRecuento({ recuentoId, avatarActivo, onClose }: { recuentoId: number; avatarActivo: boolean; onClose: () => void }) {
    const [datos, setDatos] = useState<Datos | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [pestana, setPestana] = useState<'contar' | 'contados'>('contar');
    const [indice, setIndice] = useState(0);
    const [cantidad, setCantidad] = useState('');
    const [precio, setPrecio] = useState('');
    const [costo, setCosto] = useState('');
    const [guardando, setGuardando] = useState(false);
    const [aviso, setAviso] = useState<string | null>(null);
    const [deshacer, setDeshacer] = useState<Contado | null>(null);
    const campo = useRef<HTMLInputElement>(null);

    const cargar = useCallback(async () => {
        const r = await fetch(route('panel.inventario.recuentos.show', recuentoId), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) {
            setError('No se pudo cargar el recuento.');
            return;
        }
        setDatos(await r.json());
    }, [recuentoId]);

    useEffect(() => {
        void cargar();
    }, [cargar]);

    const pendientes = datos?.pendientes ?? [];
    const actual = pendientes.length > 0 ? pendientes[indice % pendientes.length] : null;

    const aTexto = (v: string | null | undefined) => (v ? v.replace('.', ',') : '');
    useEffect(() => {
        campo.current?.focus();
        setPrecio(aTexto(actual?.valores?.precio));
        setCosto(aTexto(actual?.valores?.costo_valor));
    }, [actual?.id, actual?.valores]);

    const guardar = async () => {
        if (!actual || cantidad === '') {
            return;
        }
        setGuardando(true);
        setError(null);
        const r = await enviarJson<{ diferencia: number; errors?: Record<string, string[]> }>(route('panel.inventario.recuentos.contar', recuentoId), 'POST', {
            articulo_id: actual.id,
            cantidad: Number(cantidad),
            // Solo lo que cambió (y solo si el servidor mandó los valores: Socio y Programador).
            ...(actual.valores && precio !== '' && precio !== aTexto(actual.valores.precio) ? { precio } : {}),
            ...(actual.valores && costo !== '' && costo !== aTexto(actual.valores.costo_valor) ? { costo } : {}),
        });
        setGuardando(false);
        if (!r.ok) {
            setError(Object.values(r.datos.errors ?? {})[0]?.[0] ?? r.datos.message ?? 'No se pudo guardar el conteo.');
            return;
        }
        const d = r.datos.diferencia;
        setAviso(`${actual.nombre}: ${d === 0 ? 'coincide con el sistema.' : `stock ajustado (${d > 0 ? '+' : ''}${d}).`}`);
        setCantidad('');
        await cargar();
    };

    const saltar = () => {
        setCantidad('');
        setError(null);
        setIndice((i) => i + 1);
    };

    const cerrar = () => {
        router.reload({ only: ['articulos', 'recuentos'] });
        onClose();
    };

    const resumen = datos?.resumen;
    const avance = resumen && resumen.total > 0 ? Math.round((resumen.contados / resumen.total) * 100) : 0;

    return (
        <Modal abierto titulo={datos ? `Recuento de ${datos.categoria}` : 'Recuento'} onClose={cerrar}>
            {!datos ? (
                <p className="text-sm text-gray-500">{error ?? 'Cargando…'}</p>
            ) : (
                <div className="space-y-4">
                    <div>
                        <div className="flex justify-between text-xs text-gray-600">
                            <span>
                                {resumen?.contados} de {resumen?.total} contados
                            </span>
                            <span>{resumen?.con_diferencia} con diferencia</span>
                        </div>
                        <div className="mt-1 h-2 overflow-hidden rounded-full bg-red-100">
                            <div className="h-full bg-green-500 transition-all" style={{ width: `${avance}%` }} />
                        </div>
                    </div>

                    <div className="flex gap-2 border-b border-gray-200 text-sm" role="tablist">
                        {(['contar', 'contados'] as const).map((p) => (
                            <button
                                key={p}
                                type="button"
                                role="tab"
                                aria-selected={pestana === p}
                                onClick={() => setPestana(p)}
                                className={`-mb-px border-b-2 px-3 py-2 ${pestana === p ? 'border-brand-500 font-medium text-brand-600' : 'border-transparent text-gray-500'}`}
                            >
                                {p === 'contar' ? `Sin contar (${pendientes.length})` : `Contados (${datos.contados.length})`}
                            </button>
                        ))}
                    </div>

                    {aviso && <p className="rounded-lg bg-green-50 px-3 py-2 text-sm text-green-800">{aviso}</p>}

                    {pestana === 'contar' &&
                        (actual ? (
                            <div className="space-y-3">
                                <div className="flex items-center gap-3 rounded-xl border-2 border-red-300 bg-red-50 p-3">
                                    {actual.foto && <img src={actual.foto} alt="" className="size-14 rounded-lg object-cover" />}
                                    <div>
                                        <p className="text-xs text-red-700">Sin contar · {(indice % pendientes.length) + 1} de {pendientes.length}</p>
                                        <p className="font-medium text-gray-800">{actual.nombre}</p>
                                    </div>
                                </div>
                                <Campo label="¿Cuántas unidades hay?" error={error ?? undefined}>
                                    <input
                                        ref={campo}
                                        value={cantidad}
                                        inputMode="numeric"
                                        onChange={(e) => setCantidad(e.target.value.replace(/\D/g, '').slice(0, 6))}
                                        onKeyDown={(e) => e.key === 'Enter' && void guardar()}
                                        className={inputClase}
                                    />
                                </Campo>
                                {actual.valores && (
                                    <div className="grid gap-3 rounded-xl border border-gray-200 p-3 sm:grid-cols-2">
                                        <Campo label="Precio de venta ($)">
                                            <input
                                                value={precio}
                                                inputMode="decimal"
                                                onChange={(e) => setPrecio(e.target.value.replace(/[^\d.,]/g, ''))}
                                                onKeyDown={(e) => e.key === 'Enter' && void guardar()}
                                                className={inputClase}
                                            />
                                        </Campo>
                                        <Campo
                                            label={`Costo (${actual.valores.costo_moneda === 'ARS' ? '$' : actual.valores.costo_moneda}${actual.valores.costo_proveedor ? ` · ${actual.valores.costo_proveedor}` : ''})`}
                                        >
                                            <input
                                                value={costo}
                                                inputMode="decimal"
                                                onChange={(e) => setCosto(e.target.value.replace(/[^\d.,]/g, ''))}
                                                onKeyDown={(e) => e.key === 'Enter' && void guardar()}
                                                className={inputClase}
                                            />
                                        </Campo>
                                        <p className="text-xs text-gray-500 sm:col-span-2">
                                            {actual.valores.costo ? `Costo actual en pesos: ${moneda(actual.valores.costo)}` : 'Sin costo en pesos.'}
                                            {actual.valores.ganancia && ` · Ganancia: ${moneda(actual.valores.ganancia)}`}
                                            {actual.valores.aviso && <span className="block text-amber-600">{actual.valores.aviso}</span>}
                                        </p>
                                    </div>
                                )}
                                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                                    <button type="button" onClick={saltar} disabled={pendientes.length < 2} className={botonSecundario}>
                                        Saltar
                                    </button>
                                    <button type="button" onClick={() => void guardar()} disabled={guardando || cantidad === ''} className={botonPrimario}>
                                        {guardando ? 'Guardando…' : 'Guardar y seguir'}
                                    </button>
                                </div>
                            </div>
                        ) : (
                            <p className="rounded-lg bg-green-50 px-3 py-6 text-center text-sm text-green-800">
                                Todo contado. Podés cerrar el recuento desde la banda de arriba de la tabla.
                            </p>
                        ))}

                    {pestana === 'contados' && (
                        <ul className="max-h-80 divide-y divide-gray-100 overflow-y-auto text-sm">
                            {datos.contados.length === 0 && <li className="py-4 text-center text-gray-500">Todavía no hay conteos.</li>}
                            {datos.contados.map((c) => (
                                <li key={c.id} className="flex items-start justify-between gap-2 py-2">
                                    <div>
                                        <p className="font-medium text-green-700">{c.articulo.nombre}</p>
                                        <p className="text-xs text-gray-500">
                                            Contado {c.cantidad} · sistema {c.stock_sistema}
                                            {c.diferencia !== 0 && (
                                                <span className={c.diferencia > 0 ? 'text-green-700' : 'text-red-600'}>
                                                    {' '}
                                                    · ajuste {c.diferencia > 0 ? '+' : ''}
                                                    {c.diferencia}
                                                </span>
                                            )}
                                            {c.origen === 'venta' && ' · al vender'}
                                            {c.usuario && ` · ${c.usuario}`}
                                            {c.fecha && ` · ${c.fecha}`}
                                        </p>
                                    </div>
                                    {avatarActivo && (
                                        <button
                                            type="button"
                                            onClick={() => setDeshacer(c)}
                                            className="rounded-lg border border-fuchsia-300 px-2 py-1 text-xs font-medium text-fuchsia-700 hover:bg-fuchsia-50"
                                        >
                                            Deshacer
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
            {deshacer && (
                <ModalDeshacer
                    conteo={deshacer}
                    onClose={() => setDeshacer(null)}
                    onHecho={() => {
                        setDeshacer(null);
                        void cargar();
                    }}
                />
            )}
        </Modal>
    );
}

/** MODO AVATAR: deshace un conteo (revierte su ajuste de stock; el producto vuelve a estar sin contar). */
function ModalDeshacer({ conteo, onClose, onHecho }: { conteo: Contado; onClose: () => void; onHecho: () => void }) {
    const form = useForm({ motivo: '' });
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo="Deshacer conteo (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p className="text-xs text-gray-600">
                    «{conteo.articulo.nombre}» vuelve a estar sin contar.
                    {conteo.diferencia !== 0 ? ` Se revierte el ajuste de stock (${conteo.diferencia > 0 ? '−' : '+'}${Math.abs(conteo.diferencia)}).` : ''}
                </p>
                {errores.recuento && <p className="text-red-700">{errores.recuento}</p>}
                <Campo label="Motivo" error={errores.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() =>
                            form.delete(route('panel.avatar.recuentos.conteos.deshacer', conteo.id), { preserveScroll: true, preserveState: true, onSuccess: onHecho })
                        }
                        disabled={form.processing || form.data.motivo.trim().length < 5}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : 'Deshacer conteo'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
