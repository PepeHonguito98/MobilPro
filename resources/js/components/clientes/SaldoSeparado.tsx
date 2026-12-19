/**
 * La cuenta del cliente separada: lo que tiene a favor (su billetera) y lo que debe (órdenes y ventas pendientes), sin
 * descontar uno del otro. Sin el resumen separado (pantallas viejas) muestra el saldo neto como antes.
 */
import { claseSaldo, moneda, textoSaldo } from '@/types/clientes';
import type { Cuenta, ResumenBilletera } from '@/types/clientes';

export default function SaldoSeparado({ billetera, cuenta, className = '' }: { billetera?: ResumenBilletera | null; cuenta?: Cuenta | null; className?: string }) {
    if (!billetera) {
        return cuenta ? <span className={`${claseSaldo(cuenta)} ${className}`}>{cuenta.estado === 'sin_movimientos' ? '—' : textoSaldo(cuenta)}</span> : null;
    }
    const aFavor = Number(billetera.a_favor) > 0;
    const debe = Number(billetera.debe) > 0;
    if (!aFavor && !debe) {
        return <span className={`text-gray-500 ${className}`}>Al día</span>;
    }

    return (
        <span className={className}>
            {aFavor && <span className="text-green-700">A favor {moneda(billetera.a_favor)}</span>}
            {aFavor && debe && <span className="text-gray-400"> · </span>}
            {debe && <span className="text-red-600">Debe {moneda(billetera.debe)}</span>}
        </span>
    );
}
