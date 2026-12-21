/**
 * «Órdenes en curso» (Lista de compras): las órdenes de compra que alguien ya se llevó a comprar, como tarjetas. Cada
 * una se abre para cerrarla al volver. La lista abierta y el «Tomar la lista» están en la página.
 */
import { Link } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonSecundario, Modal } from '@/components/clientes/ui';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import { moneda } from '@/types/clientes';

export type ResumenOrdenesCompra = {
    disponible: boolean;
    abierta: {
        id: number;
        descripcion: string;
        cantidad: number;
        orden: string | null;
        orden_id: number | null;
        nota: string | null;
        pidio: string | null;
        proveedor: string | null;
        proveedor_elegido: ProveedorElegido | null;
        /** ¿Es un artículo del inventario? (si no, es un texto libre). */
        inventario: boolean;
        pedido: { id: number; numero: string } | null;
    }[];
    en_curso: {
        id: number;
        numero: string;
        tiene: string | null;
        medio: string | null;
        desde: string;
        renglones: number;
        efectivo: string | null;
    }[];
    destinatarios: { id: number; nombre: string; whatsapp: string | null }[];
    texto: string;
};

export default function OrdenesEnCurso({ resumen }: { resumen: ResumenOrdenesCompra }) {
    const [abierto, setAbierto] = useState(false);
    if (!resumen.disponible) return null;

    return (
        <>
            <button type="button" onClick={() => setAbierto(true)} className={botonSecundario}>
                <ClipboardList className="size-4" aria-hidden="true" />
                Órdenes en curso
                {resumen.en_curso.length > 0 && (
                    <span className="rounded-full bg-brand-50 px-1.5 text-xs font-semibold text-brand-700">{resumen.en_curso.length}</span>
                )}
            </button>
            <Modal abierto={abierto} titulo="Órdenes en curso" onClose={() => setAbierto(false)}>
                <div className="space-y-3 text-sm">
                    {resumen.en_curso.length === 0 && <p className="text-gray-500">Nadie salió a comprar: no hay órdenes de compra en curso.</p>}
                    {resumen.en_curso.map((oc) => (
                        <section key={oc.id} className="rounded-xl border border-amber-200 bg-amber-50/40 p-3">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <h3 className="font-semibold text-gray-800">{oc.numero} · en curso</h3>
                                    <p className="text-xs text-gray-600">
                                        La tiene {oc.tiene ?? '—'} desde {oc.desde} · {oc.renglones} {oc.renglones === 1 ? 'renglón' : 'renglones'}
                                        {oc.efectivo
                                            ? ` · se llevó ${moneda(oc.efectivo)}`
                                            : oc.medio === 'transferencia'
                                              ? ' · por transferencia'
                                              : ''}
                                    </p>
                                </div>
                                <Link href={route('panel.compras.ordenes.show', oc.id)} className={`${botonSecundario} px-2.5 py-1.5 text-xs`}>
                                    Ver y cerrar
                                </Link>
                            </div>
                        </section>
                    ))}
                </div>
            </Modal>
        </>
    );
}
