/**
 * Transferencias al cobrar (ventas y órdenes): hay que indicar si el dinero ya se vio en la cuenta («Ya llegó») o si
 * llega más tarde. «Llega más tarde» cobra igual y queda a confirmar: después alguien confirma que llegó o informa
 * que no (eso revierte el pago). El servidor exige la elección y controla los permisos de cada botón.
 */
import { Link, router } from '@inertiajs/react';
import { CheckCircle2, Clock } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { ModalMotivo } from '@/components/finanzas/Comun';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

export type Llegada = '' | 'llego' | 'despues';

export const MEDIO_TRANSFERENCIA = 'transferencia';

/**
 * ¿Falta algo en una línea con transferencia? (para no habilitar el confirmar): elegir si llegó o, si ya se eligió,
 * el importe (una línea sin importe no se registra: la venta quedaría como deuda sin avisar).
 */
export function faltaLlegada(lineas: { medio: string; importe: string; llegada?: Llegada }[], pide: boolean | undefined): boolean {
    return (
        Boolean(pide) &&
        lineas.some((l) => l.medio === MEDIO_TRANSFERENCIA && (l.importe.trim() !== '' ? !l.llegada : Boolean(l.llegada)))
    );
}

/** Texto para el resumen previo a confirmar. */
export function textoLlegada(llegada?: Llegada): string {
    return llegada === 'llego' ? ' · ya llegó' : llegada === 'despues' ? ' · llega más tarde (a confirmar)' : '';
}

/** Los dos botones obligatorios de una línea con transferencia. */
export function LlegadaTransferencia({
    valor,
    onChange,
    error,
    indice,
    importe,
}: {
    valor?: Llegada;
    onChange: (v: Llegada) => void;
    error?: string;
    indice: number;
    /** Importe de la línea: si se eligió pero está vacío, se avisa (sin importe no se registra). */
    importe?: string;
}) {
    const opcion = (v: Exclude<Llegada, ''>, texto: string, ayuda: string, Icono: typeof Clock, activo: string) => (
        <button
            type="button"
            role="radio"
            aria-checked={valor === v}
            onClick={() => onChange(v)}
            className={`flex flex-1 items-start gap-2 rounded-lg border px-3 py-2 text-left transition ${
                valor === v ? activo : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
            }`}
        >
            <Icono className="mt-0.5 size-4 shrink-0" />
            <span>
                <span className="block text-sm font-semibold">{texto}</span>
                <span className="block text-xs opacity-80">{ayuda}</span>
            </span>
        </button>
    );

    return (
        <div>
            <p className="mb-1 text-xs font-medium text-gray-700">
                ¿Llegó la transferencia? <span className="text-red-600">*</span>
            </p>
            <div role="radiogroup" aria-label={`¿Llegó la transferencia del pago ${indice + 1}?`} className="flex flex-col gap-2 sm:flex-row">
                {opcion('llego', 'Ya llegó', 'La vi acreditada en la cuenta.', CheckCircle2, 'border-emerald-500 bg-emerald-50 text-emerald-800')}
                {opcion('despues', 'Llega más tarde', 'Se cobra igual y queda a confirmar.', Clock, 'border-amber-500 bg-amber-50 text-amber-800')}
            </div>
            {error && (
                <p role="alert" className="mt-1 text-xs text-red-600">
                    {error}
                </p>
            )}
            {valor && importe !== undefined && importe.trim() === '' && (
                <p role="alert" className="mt-1 text-xs text-red-600">
                    Escribí el importe de la transferencia: sin importe no se registra el pago.
                </p>
            )}
        </div>
    );
}

export type TransferenciaFila = {
    id: number;
    estado: 'llego' | 'pendiente' | 'confirmada' | 'no_llego';
    texto: string;
    motivo: string | null;
    vigente: boolean;
    fecha: string;
    importe: string;
    cuenta: string | null;
    concepto: string;
    cliente: string | null;
    origen: { tipo: 'venta' | 'orden'; id: number; numero: string } | null;
    registrada_por: string | null;
};

const COLORES: Record<TransferenciaFila['estado'], string> = {
    llego: 'bg-emerald-50 text-emerald-700',
    confirmada: 'bg-emerald-50 text-emerald-700',
    pendiente: 'bg-amber-50 text-amber-800',
    no_llego: 'bg-red-50 text-red-700',
};

/**
 * Lista de transferencias con su estado y, en las pendientes, «Confirmar llegada» y «No llegó».
 * conEnlace: muestra a qué venta u orden pertenece (Caja del día).
 */
export function ListaTransferencias({ filas, conEnlace = false, vacia }: { filas: TransferenciaFila[]; conEnlace?: boolean; vacia?: string }) {
    const puede = usePuede();
    const [noLlego, setNoLlego] = useState<TransferenciaFila | null>(null);
    const [enviando, setEnviando] = useState<number | null>(null);
    if (filas.length === 0) {
        return vacia ? <p className="px-4 py-3 text-sm text-gray-500">{vacia}</p> : null;
    }
    const puedeCobrar = (t: TransferenciaFila) => puede(t.origen?.tipo === 'orden' ? 'ordenes.cobrar' : t.origen?.tipo === 'venta' ? 'ventas.cobrar' : ['ventas.cobrar', 'ordenes.cobrar']);
    const confirmar = (t: TransferenciaFila) =>
        router.post(route('panel.transferencias.confirmar', t.id), {}, { preserveScroll: true, onStart: () => setEnviando(t.id), onFinish: () => setEnviando(null) });

    return (
        <>
            <ul className="divide-y divide-gray-100 text-sm">
                {filas.map((t) => (
                    <li key={t.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                        <span className="min-w-0">
                            <span className="font-medium text-gray-800">{moneda(t.importe)}</span>
                            <span className="text-gray-600">
                                {' '}
                                · {t.fecha}
                                {t.cuenta && ` · ${t.cuenta}`}
                                {conEnlace && t.cliente && ` · ${t.cliente}`}
                            </span>
                            {conEnlace && t.origen && (
                                <Link
                                    href={t.origen.tipo === 'venta' ? route('panel.ventas.show', t.origen.id) : route('panel.ordenes.show', t.origen.id)}
                                    className="ml-1 text-xs font-medium text-brand-600 hover:underline"
                                >
                                    {t.origen.tipo === 'venta' ? 'Venta' : 'Orden'} {t.origen.numero}
                                </Link>
                            )}
                            <span className="block text-xs text-gray-500">
                                {t.registrada_por && `Cobró ${t.registrada_por}`}
                                {t.motivo && ` · ${t.motivo}`}
                                {!t.vigente && t.estado !== 'no_llego' && ' · el cobro se anuló'}
                            </span>
                        </span>
                        <span className="flex items-center gap-3">
                            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${COLORES[t.estado]}`}>{t.texto}</span>
                            {t.estado === 'pendiente' && t.vigente && puedeCobrar(t) && (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => confirmar(t)}
                                        disabled={enviando === t.id}
                                        className="text-xs font-semibold text-emerald-700 hover:underline disabled:opacity-50"
                                    >
                                        Confirmar llegada
                                    </button>
                                    {puede('cuentas.anular') && (
                                        <button type="button" onClick={() => setNoLlego(t)} className="text-xs font-medium text-red-700 hover:underline">
                                            No llegó
                                        </button>
                                    )}
                                </>
                            )}
                        </span>
                    </li>
                ))}
            </ul>
            {noLlego && (
                <ModalMotivo
                    abierto
                    titulo="La transferencia no llegó"
                    url={route('panel.transferencias.no_llego', noLlego.id)}
                    boton="Revertir el pago"
                    onClose={() => setNoLlego(null)}
                    texto={
                        <p>
                            Se revierte el pago de {moneda(noLlego.importe)} ({noLlego.concepto}): sale de la caja y de la cuenta corriente, y ese importe vuelve a
                            quedar pendiente de cobro. El pago original queda registrado.
                        </p>
                    }
                />
            )}
        </>
    );
}
