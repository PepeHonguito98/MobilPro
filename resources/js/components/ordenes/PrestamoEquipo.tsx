/**
 * O3: equipo de «Equipos en venta» prestado al cliente mientras se repara el suyo. Sin depósito; sale del stock al
 * prestarlo y vuelve al registrar la devolución. La orden no se entrega con un préstamo abierto.
 */
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { Tarjeta } from '@/components/ordenes/comun';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import { usePuede } from '@/lib/permisos';
import type { OrdenDetalle } from '@/types/operaciones';

export function PrestamoEquipo({ orden }: { orden: OrdenDetalle }) {
    const puede = usePuede()('ordenes.entregar');
    const [prestando, setPrestando] = useState(false);
    const [devolviendo, setDevolviendo] = useState<number | null>(null);
    const lista = orden.prestamos?.lista ?? [];
    if (!orden.prestamos?.disponible || (lista.length === 0 && !puede)) {
        return null;
    }
    const abierto = lista.find((p) => p.estado === 'prestado');
    const cerrada = orden.estado === 'entregado' || orden.estado === 'cancelado';

    return (
        <Tarjeta
            id="prestamo"
            titulo="Equipo prestado"
            acciones={
                puede && !abierto && !cerrada ? (
                    <button type="button" onClick={() => setPrestando(true)} className={botonSecundario}>
                        Prestar un equipo
                    </button>
                ) : undefined
            }
        >
            <div className="px-5 py-4 text-sm md:px-6">
                {lista.length === 0 ? (
                    <p className="text-gray-500">Si el cliente se lleva un equipo de «Equipos en venta» mientras se repara el suyo, registralo acá.</p>
                ) : (
                    <ul className="space-y-2">
                        {lista.map((p) => (
                            <li
                                key={p.id}
                                className={`flex flex-wrap items-center justify-between gap-2 rounded-lg px-3 py-2 ${p.estado === 'prestado' ? 'border border-amber-200 bg-amber-50' : 'bg-gray-50'}`}
                            >
                                <span>
                                    <span className="font-medium text-gray-800">{p.equipo}</span>
                                    <span className="block text-xs text-gray-600">
                                        {p.estado === 'prestado' ? `Prestado el ${p.prestado}` : `Prestado el ${p.prestado} · devuelto el ${p.devuelto}`}
                                        {p.nota && ` · ${p.nota}`}
                                        {p.nota_devolucion && ` · Al devolver: ${p.nota_devolucion}`}
                                    </span>
                                </span>
                                {p.estado === 'prestado' && puede && (
                                    <button type="button" onClick={() => setDevolviendo(p.id)} className={botonPrimario}>
                                        Lo devolvió
                                    </button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {abierto && <p className="mt-2 text-xs text-amber-800">La orden no se entrega hasta registrar que devolvió el equipo prestado.</p>}
            </div>
            {prestando && <ModalPrestar ordenId={orden.id} onClose={() => setPrestando(false)} />}
            {devolviendo !== null && <ModalDevolver ordenId={orden.id} prestamoId={devolviendo} onClose={() => setDevolviendo(null)} />}
        </Tarjeta>
    );
}

function ModalPrestar({ ordenId, onClose }: { ordenId: number; onClose: () => void }) {
    const [nombre, setNombre] = useState('');
    const { data, setData, post, processing, errors } = useForm({ equipo_venta_id: null as number | null, nota: '' });
    return (
        <Modal abierto titulo="Prestar un equipo" onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.ordenes.prestamos.store', ordenId), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-4 text-sm"
            >
                {data.equipo_venta_id === null ? (
                    <BuscadorProducto
                        tipo="equipo"
                        placeholder="Buscar en Equipos en venta…"
                        onElegir={(p) => {
                            setNombre(p.nombre);
                            setData('equipo_venta_id', p.id);
                        }}
                    />
                ) : (
                    <p className="font-medium text-gray-800">
                        {nombre}{' '}
                        <button type="button" onClick={() => setData('equipo_venta_id', null)} className="text-brand-700 underline">
                            Cambiar
                        </button>
                    </p>
                )}
                {errors.equipo_venta_id && <p className="text-xs text-red-600">{errors.equipo_venta_id}</p>}
                <Campo label="Nota (opcional)" error={errors.nota}>
                    <input
                        value={data.nota}
                        onChange={(e) => setData('nota', e.target.value)}
                        maxLength={300}
                        placeholder="Ej.: con cargador, pantalla con un rayón"
                        className={inputClase}
                    />
                </Campo>
                <p className="text-xs text-gray-600">Sin depósito. Sale del stock y queda «prestado» hasta que lo devuelva.</p>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || data.equipo_venta_id === null} className={botonPrimario}>
                        Prestar
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function ModalDevolver({ ordenId, prestamoId, onClose }: { ordenId: number; prestamoId: number; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ nota_devolucion: '' });
    return (
        <Modal abierto titulo="Devolvió el equipo prestado" onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.ordenes.prestamos.devolver', [ordenId, prestamoId]), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-4 text-sm"
            >
                <Campo label="Cómo lo devolvió (opcional)" error={errors.nota_devolucion}>
                    <input value={data.nota_devolucion} onChange={(e) => setData('nota_devolucion', e.target.value)} maxLength={300} className={inputClase} />
                </Campo>
                <p className="text-xs text-gray-600">Vuelve al stock de Equipos en venta.</p>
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
