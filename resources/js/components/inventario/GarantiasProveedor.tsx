/**
 * D2: repuestos para devolver al proveedor por garantía. Se apartan desde el inventario (salen del stock), desde la baja
 * de un repuesto de una orden o desde una devolución de venta. Cuando el proveedor responde: repone (vuelve al stock),
 * nota de crédito (baja la deuda con él) o rechaza (pérdida).
 */
import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';

export type Garantia = {
    id: number;
    articulo: string;
    cantidad: number;
    proveedor: { id: number; nombre: string } | null;
    origen: string;
    orden: { id: number; numero: string } | null;
    motivo: string;
    estado: 'apartado' | 'repuesto' | 'nota_credito' | 'rechazado';
    estado_texto: string;
    resolucion: string | null;
    fecha: string | null;
    resuelta_el: string | null;
};

type Proveedor = { id: number; nombre: string };

export function SeccionGarantias({ abiertas, resueltas, proveedores }: { abiertas: Garantia[]; resueltas: Garantia[]; proveedores: Proveedor[] }) {
    const puede = usePuede();
    const [apartando, setApartando] = useState(false);
    const [resolviendo, setResolviendo] = useState<Garantia | null>(null);

    return (
        <section className="mt-6 rounded-2xl border border-gray-200 bg-white p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-base font-semibold text-gray-800">Para devolver al proveedor por garantía ({abiertas.length})</h2>
                    <p className="text-sm text-gray-600">Repuestos fallados que esperan la respuesta del proveedor.</p>
                </div>
                {puede('faltantes.gestionar') && (
                    <button type="button" onClick={() => setApartando(true)} className={botonSecundario}>
                        Apartar del inventario
                    </button>
                )}
            </div>
            {abiertas.length === 0 ? (
                <p className="mt-3 text-sm text-gray-500">No hay repuestos esperando respuesta del proveedor.</p>
            ) : (
                <ul className="mt-3 divide-y divide-gray-100 text-sm">
                    {abiertas.map((g) => (
                        <li key={g.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span>
                                <span className="font-medium text-gray-800">
                                    {g.cantidad} × {g.articulo}
                                </span>
                                <span className="block text-xs text-gray-500">
                                    {g.proveedor?.nombre ?? 'Sin proveedor'} · {g.origen}
                                    {g.orden && (
                                        <>
                                            {' '}
                                            <Link href={route('panel.ordenes.show', g.orden.id)} className="text-brand-700 underline">
                                                {g.orden.numero}
                                            </Link>
                                        </>
                                    )}{' '}
                                    · {g.fecha} · {g.motivo}
                                </span>
                            </span>
                            {puede('faltantes.gestionar') && (
                                <button type="button" onClick={() => setResolviendo(g)} className={botonPrimario}>
                                    Respuesta del proveedor
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {resueltas.length > 0 && (
                <details className="mt-3">
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Ya respondidas ({resueltas.length})</summary>
                    <ul className="mt-2 divide-y divide-gray-100 text-sm">
                        {resueltas.map((g) => (
                            <li key={g.id} className="py-2 text-gray-700">
                                {g.cantidad} × {g.articulo} · <span className="font-medium">{g.estado_texto}</span>
                                <span className="block text-xs text-gray-500">
                                    {g.proveedor?.nombre ?? 'Sin proveedor'} · {g.resuelta_el}
                                    {g.resolucion && ` · ${g.resolucion}`}
                                </span>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {apartando && <ModalApartar proveedores={proveedores} onClose={() => setApartando(false)} />}
            {resolviendo && <ModalResolver garantia={resolviendo} onClose={() => setResolviendo(null)} />}
        </section>
    );
}

export function ModalApartar({ proveedores, onClose }: { proveedores: Proveedor[]; onClose: () => void }) {
    const [nombre, setNombre] = useState('');
    const { data, setData, post, processing, errors } = useForm({
        articulo_inventario_id: null as number | null,
        cantidad: '1',
        proveedor_id: '',
        motivo: '',
    });
    return (
        <Modal abierto titulo="Apartar para devolver al proveedor" onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.garantias_proveedor.store'), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-4 text-sm"
            >
                {data.articulo_inventario_id === null ? (
                    <BuscadorProducto
                        tipo="articulo"
                        placeholder="Buscar el repuesto en el inventario…"
                        onElegir={(p) => {
                            setNombre(p.nombre);
                            setData('articulo_inventario_id', p.id);
                        }}
                    />
                ) : (
                    <p className="font-medium text-gray-800">
                        {nombre}{' '}
                        <button type="button" onClick={() => setData('articulo_inventario_id', null)} className="text-brand-700 underline">
                            Cambiar
                        </button>
                    </p>
                )}
                {errors.articulo_inventario_id && <p className="text-xs text-red-600">{errors.articulo_inventario_id}</p>}
                <div className="grid grid-cols-[6rem_1fr] gap-3">
                    <Campo label="Cantidad" error={errors.cantidad}>
                        <input type="number" min={1} value={data.cantidad} onChange={(e) => setData('cantidad', e.target.value)} className={inputClase} />
                    </Campo>
                    <Campo label="Proveedor" error={errors.proveedor_id}>
                        <select value={data.proveedor_id} onChange={(e) => setData('proveedor_id', e.target.value)} className={inputClase}>
                            <option value="">El elegido del artículo, si tiene</option>
                            {proveedores.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.nombre}
                                </option>
                            ))}
                        </select>
                    </Campo>
                </div>
                <Campo label="Qué falla tiene" error={errors.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} maxLength={300} className={inputClase} />
                </Campo>
                <p className="text-xs text-gray-600">Sale del stock ahora. Si el proveedor lo repone, vuelve al stock al registrar su respuesta.</p>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || data.articulo_inventario_id === null || data.motivo.trim().length < 3} className={botonPrimario}>
                        Apartar
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function ModalResolver({ garantia, onClose }: { garantia: Garantia; onClose: () => void }) {
    const puede = usePuede();
    const { data, setData, post, processing, errors } = useForm({ resultado: 'repuesto', resolucion: '', importe: '' });
    const opciones: [string, string, boolean][] = [
        ['repuesto', 'Lo repuso (vuelve al stock)', true],
        ['nota_credito', 'Nota de crédito (baja la deuda con el proveedor)', puede('compras.registrar') && garantia.proveedor !== null],
        ['rechazado', 'La rechazó (queda como pérdida)', true],
    ];
    return (
        <Modal abierto titulo={`Respuesta del proveedor: ${garantia.articulo}`} onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.garantias_proveedor.resolver', garantia.id), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-4 text-sm"
            >
                <div role="radiogroup" aria-label="Respuesta" className="space-y-1.5">
                    {opciones
                        .filter(([, , visible]) => visible)
                        .map(([v, t]) => (
                            <label
                                key={v}
                                className={`flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 ${data.resultado === v ? 'border-brand-500 bg-brand-50 text-brand-800' : 'border-gray-200 text-gray-700'}`}
                            >
                                <input type="radio" checked={data.resultado === v} onChange={() => setData('resultado', v)} />
                                {t}
                            </label>
                        ))}
                </div>
                {errors.resultado && <p className="text-xs text-red-600">{errors.resultado}</p>}
                {data.resultado === 'nota_credito' && (
                    <Campo label="Importe de la nota de crédito" error={errors.importe}>
                        <input inputMode="decimal" value={data.importe} onChange={(e) => setData('importe', soloImporte(e.target.value))} className={inputClase} />
                    </Campo>
                )}
                <Campo label={data.resultado === 'rechazado' ? 'Por qué la rechazó' : 'Nota (opcional)'} error={errors.resolucion}>
                    <input value={data.resolucion} onChange={(e) => setData('resolucion', e.target.value)} maxLength={300} className={inputClase} />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        Guardar
                    </button>
                </div>
            </form>
        </Modal>
    );
}
