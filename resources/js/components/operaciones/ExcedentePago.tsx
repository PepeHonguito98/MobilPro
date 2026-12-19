/**
 * Pago mayor que lo que se debe (venta o pago de una orden): el usuario elige qué hacer con la
 * diferencia. Nada se decide solo: sin elegir, no se puede confirmar.
 *
 * - Vuelto: se devuelve en efectivo (solo si se recibió al menos ese importe en efectivo).
 * - A cuenta: queda como dinero a favor del cliente (hace falta un cliente). No se ofrece si se pagó con la billetera.
 * - Usar menos billetera: si parte del pago es con la billetera, se usa menos (el cliente conserva ese dinero a favor).
 * - Corrección de costo: solo al entregar una orden; la orden pasa a valer lo que se cobró.
 * El servidor vuelve a controlar todo (App\Support\Clientes\Excedente).
 */
import { moneda } from '@/types/clientes';
import { desdeCentavos } from '@/types/operaciones';

export type DestinoExcedente = 'vuelto' | 'a_cuenta' | 'corregir_precio' | 'menos_billetera';

type Props = {
    /** Diferencia en centavos (> 0). */
    excedente: number;
    /** Lo recibido en efectivo, en centavos. */
    efectivo: number;
    conCliente: boolean;
    valor: DestinoExcedente | null;
    onChange: (v: DestinoExcedente) => void;
    error?: string;
    /** Precio que pasaría a tener la orden, en centavos (solo donde se puede corregir: la entrega). */
    precioCorregido?: number | null;
    /** Lo pagado con la billetera del cliente, en centavos. */
    billetera?: number;
};

/** ¿La elección sigue siendo válida con los importes actuales? */
export function excedenteValido(valor: DestinoExcedente | null, excedente: number, efectivo: number, conCliente: boolean, corregible = false, billetera = 0): boolean {
    if (valor === 'corregir_precio') return corregible && billetera === 0;
    if (valor === 'vuelto') return efectivo >= excedente;
    if (valor === 'menos_billetera') return billetera >= excedente;
    if (valor === 'a_cuenta') return conCliente && billetera === 0;
    return false;
}

/** Texto corto para resúmenes y confirmaciones. */
export function textoExcedente(valor: DestinoExcedente | null, excedente: number): string {
    const importe = moneda(desdeCentavos(excedente));
    if (valor === 'vuelto') return `Vuelto en efectivo: ${importe}`;
    if (valor === 'a_cuenta') return `Queda a cuenta del cliente: ${importe}`;
    if (valor === 'menos_billetera') return `Se usan ${importe} menos de la billetera`;
    if (valor === 'corregir_precio') return `Corrección de costo: sube ${importe}`;
    return `Sobran ${importe}`;
}

export default function ExcedentePago({ excedente, efectivo, conCliente, valor, onChange, error, precioCorregido = null, billetera = 0 }: Props) {
    const importe = moneda(desdeCentavos(excedente));
    const opciones: { v: DestinoExcedente; titulo: string; detalle: string; habilitada: boolean; motivo: string }[] = [
        {
            v: 'vuelto',
            titulo: `Entregar ${importe} de vuelto`,
            detalle: 'Se devuelve en efectivo ahora. A la caja entra solo lo que corresponde.',
            habilitada: efectivo >= excedente,
            motivo: 'El vuelto se da en efectivo: lo recibido en efectivo no alcanza.',
        },
        // Con billetera: en lugar de «a cuenta» (sería lo mismo con un ida y vuelta por la caja), se usa menos billetera.
        ...(billetera > 0
            ? [
                  {
                      v: 'menos_billetera' as const,
                      titulo: `Usar ${importe} menos de la billetera`,
                      detalle: 'El cliente sigue teniendo ese dinero a favor. No hay vuelto.',
                      habilitada: billetera >= excedente,
                      motivo: 'Lo pagado con la billetera no alcanza: entregá el vuelto.',
                  },
              ]
            : [
                  {
                      v: 'a_cuenta' as const,
                      titulo: `Dejar ${importe} a cuenta del cliente`,
                      detalle: 'Queda como dinero a favor en su cuenta corriente y se puede usar en otra operación.',
                      habilitada: conCliente,
                      motivo: 'Elegí un cliente para dejarle el dinero a cuenta.',
                  },
              ]),
        ...(precioCorregido === null || billetera > 0
            ? []
            : [
                  {
                      v: 'corregir_precio' as const,
                      titulo: `Corrección de costo: la orden pasa a valer ${moneda(desdeCentavos(precioCorregido))}`,
                      detalle: `Los ${importe} se suman al precio de la orden. No queda vuelto ni dinero a favor.`,
                      habilitada: true,
                      motivo: '',
                  },
              ]),
    ];
    return (
        <div role="radiogroup" aria-label="Qué hacer con la diferencia" className="space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-3">
            <p className="text-sm font-medium text-amber-900">El pago supera lo que se debe en {importe}. ¿Qué hacemos con la diferencia?</p>
            {opciones.map((o) => (
                <label
                    key={o.v}
                    className={`flex cursor-pointer items-start gap-2 rounded-lg border bg-white px-3 py-2 text-sm ${
                        valor === o.v ? 'border-brand-500 ring-1 ring-brand-500' : 'border-gray-200'
                    } ${o.habilitada ? '' : 'cursor-not-allowed opacity-60'}`}
                >
                    <input
                        type="radio"
                        name="destino-excedente"
                        value={o.v}
                        checked={valor === o.v}
                        disabled={!o.habilitada}
                        onChange={() => onChange(o.v)}
                        className="mt-1"
                    />
                    <span className="min-w-0">
                        <span className="block font-medium text-gray-800">{o.titulo}</span>
                        <span className="block text-xs text-gray-500">{o.habilitada ? o.detalle : o.motivo}</span>
                    </span>
                </label>
            ))}
            {error && <p className="text-xs text-red-600">{error}</p>}
        </div>
    );
}
