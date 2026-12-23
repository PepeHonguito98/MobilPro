/**
 * Billetera del cliente: el dinero a favor que puede usar para pagar, y aparte lo que debe (órdenes y ventas
 * pendientes) y las señas reservadas. Lo calcula Laravel (Billetera::de); acá solo se muestra.
 * Se usa en Nueva venta, en la ficha del cliente y al cobrar una orden.
 */
import { Link } from '@inertiajs/react';
import { Wallet } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { moneda } from '@/types/clientes';
import { desdeCentavos } from '@/types/operaciones';

export type DatosBilletera = {
    billetera: string;
    otras_deudas: string;
    saldo: string;
    /** Total que debe (pendientes + otras deudas) y total de señas reservadas, calculados en el servidor. */
    debe: string;
    senas_total: string;
    pendientes: { tipo: 'orden' | 'venta'; id: number; numero: string; cargado: string; pagado: string; debe: string }[];
    senas: { tipo: 'orden' | 'pedido'; id: number; numero: string; importe: string }[];
};

/** Medio de pago de la billetera (RegistroVentas::MEDIO_SALDO). */
export const MEDIO_BILLETERA = 'saldo';

/**
 * Pone la billetera en la línea n del pago, igual en la venta y en la orden: usa lo que queda de la billetera, sin pasar
 * lo que falta cobrar. Si era la única línea y queda resto, agrega una línea en efectivo por el resto.
 * disponible y aCobrar van en centavos; aCentavos lee el importe escrito en cada línea.
 */
export function armarConBilletera<T extends { medio: string; importe: string }>(
    lista: T[],
    n: number,
    disponible: number,
    aCobrar: number,
    aCentavos: (texto: string) => number,
): T[] {
    const aEntrada = (c: number) => desdeCentavos(c).replace('.', ',');
    const otras = lista.filter((_, j) => j !== n);
    const queda = disponible - otras.filter((p) => p.medio === MEDIO_BILLETERA).reduce((t, p) => t + aCentavos(p.importe), 0);
    const faltaCobrar = aCobrar - otras.reduce((t, p) => t + aCentavos(p.importe), 0);
    const usar = Math.max(0, Math.min(queda, faltaCobrar));
    const nueva = lista.map((x, j) =>
        j === n ? ({ ...x, medio: MEDIO_BILLETERA, importe: usar > 0 ? aEntrada(usar) : '', cuenta_financiera_id: '', llegada: '' } as T) : x,
    );
    const resto = faltaCobrar - usar;
    return lista.length === 1 && resto > 0 ? [...nueva, { medio: 'efectivo', importe: aEntrada(resto) } as T] : nueva;
}

/** Pide la billetera del cliente (null mientras carga o sin cliente). */
export function useBilletera(clienteId: number | null | undefined): DatosBilletera | null {
    const [datos, setDatos] = useState<{ id: number; billetera: DatosBilletera } | null>(null);

    useEffect(() => {
        if (!clienteId) {
            return;
        }
        let vigente = true;
        fetch(route('panel.clientes.billetera', clienteId), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((r) => (r.ok ? (r.json() as Promise<DatosBilletera>) : null))
            .then((b) => {
                if (vigente && b) setDatos({ id: clienteId, billetera: b });
            })
            .catch(() => undefined);
        return () => {
            vigente = false;
        };
    }, [clienteId]);

    return clienteId && datos?.id === clienteId ? datos.billetera : null;
}

const enlace = (tipo: string, id: number): string =>
    tipo === 'orden' ? route('panel.ordenes.show', id) : tipo === 'venta' ? route('panel.ventas.show', id) : route('panel.pedidos.show', id);

type Props = {
    datos: DatosBilletera | null;
    compacta?: boolean;
    /** Recuadro resaltado (Nueva venta: arriba de todo). */
    destacada?: boolean;
    /** Botón propio de la pantalla (ej. «Usar billetera para pagar»). */
    accion?: ReactNode;
    /** Ficha del cliente: «Pagar con billetera» en cada pendiente que el usuario puede cobrar. */
    onPagar?: (pendiente: DatosBilletera['pendientes'][number]) => void;
    puedePagar?: (pendiente: DatosBilletera['pendientes'][number]) => boolean;
};

export default function BilleteraCliente({ datos, compacta = false, destacada = false, accion, onPagar, puedePagar }: Props) {
    if (datos === null) {
        return <div className="h-16 animate-pulse rounded-xl bg-gray-100" aria-label="Cargando la billetera del cliente" />;
    }
    const conBilletera = Number(datos.billetera) > 0;

    return (
        <section
            aria-label="Billetera del cliente"
            className={`rounded-xl border text-sm ${destacada ? 'p-4' : 'p-3'} ${
                destacada && conBilletera ? 'border-green-300 bg-green-50 shadow-theme-xs' : 'border-gray-200 bg-white'
            }`}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="flex items-center gap-2 font-semibold text-gray-800">
                    <Wallet className="size-5 text-brand-600" aria-hidden />
                    Billetera
                </p>
                <div className="flex flex-wrap items-center gap-3">
                    <p className={`${destacada ? 'text-2xl' : 'text-lg'} font-semibold ${conBilletera ? 'text-green-700' : 'text-gray-500'}`}>{moneda(datos.billetera)}</p>
                    {accion}
                </div>
            </div>
            {!compacta && <p className="mt-0.5 text-xs text-gray-500">Dinero a favor del cliente para pagar. Lo que debe no se descuenta solo: elegís qué pagar.</p>}

            {datos.pendientes.length > 0 && (
                <div className="mt-3">
                    <p className="text-xs font-semibold tracking-wide text-gray-500 uppercase">Pendientes de pago</p>
                    <ul className="mt-1 divide-y divide-gray-100">
                        {datos.pendientes.map((p) => (
                            <li key={`${p.tipo}-${p.id}`} className="flex items-center justify-between gap-2 py-1.5">
                                <Link href={enlace(p.tipo, p.id)} className="font-mono text-brand-600 underline">
                                    {p.numero}
                                </Link>
                                <span className="flex flex-wrap items-center justify-end gap-2">
                                    <span className="text-red-600">
                                        debe {moneda(p.debe)}
                                        {!compacta && <span className="text-gray-500"> de {moneda(p.cargado)}</span>}
                                    </span>
                                    {onPagar && conBilletera && (puedePagar?.(p) ?? true) && (
                                        <button
                                            type="button"
                                            onClick={() => onPagar(p)}
                                            className="rounded-lg border border-green-300 bg-white px-2 py-1 text-xs font-medium text-green-700 hover:bg-green-50"
                                        >
                                            Pagar con billetera
                                        </button>
                                    )}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {datos.senas.length > 0 && (
                <div className="mt-3">
                    <p className="text-xs font-semibold tracking-wide text-gray-500 uppercase">Señas reservadas</p>
                    <ul className="mt-1 divide-y divide-gray-100">
                        {datos.senas.map((s) => (
                            <li key={`${s.tipo}-${s.id}`} className="flex items-center justify-between gap-2 py-1.5">
                                <Link href={enlace(s.tipo, s.id)} className="font-mono text-brand-600 underline">
                                    {s.numero}
                                </Link>
                                <span className="text-gray-700">{moneda(s.importe)}</span>
                            </li>
                        ))}
                    </ul>
                    {!compacta && <p className="mt-1 text-xs text-gray-500">Son de esa orden o pedido: se usan ahí, no en la billetera.</p>}
                </div>
            )}

            {Number(datos.otras_deudas) > 0 && (
                <p className="mt-3 text-red-600">
                    Otras deudas (sin orden ni venta): <span className="font-semibold">{moneda(datos.otras_deudas)}</span>
                </p>
            )}
        </section>
    );
}
