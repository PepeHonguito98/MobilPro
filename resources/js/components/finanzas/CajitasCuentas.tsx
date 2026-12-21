/**
 * De qué cuentas salió un pago: las cajitas de colores de las cuentas (con su saldo). Un toque marca o desmarca una
 * cuenta y cada marcada lleva su importe: la primera se completa con el total y las siguientes con lo que falta. Una
 * cuenta en divisa pide la cantidad y la cotización. Sin ninguna marcada, el pago va a la cuenta por defecto del medio.
 */
import { Check } from 'lucide-react';
import { Campo, inputClase } from '@/components/clientes/ui';
import type { CuentaPagoOpcion } from '@/components/finanzas/CuentaPago';
import { CamposDivisa, cotizacionPropuesta, enMoneda, equivalentePesos } from '@/components/finanzas/Divisa';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';
import { centavos, desdeCentavos, importeDesdeEntrada } from '@/types/operaciones';

export type PagoCuenta = { cuenta_financiera_id: string; importe: string; importe_moneda: string; cotizacion: string };

/** Pesos de una línea: el importe o, en divisa, cantidad × cotización (0 si falta algo). */
function pesosDe(p: PagoCuenta, cuenta: CuentaPagoOpcion | undefined): number {
    if (cuenta && cuenta.moneda !== 'ARS') {
        const eq = equivalentePesos(p.importe_moneda, p.cotizacion);
        return eq === null ? 0 : centavos(eq.toFixed(2));
    }
    return centavos(importeDesdeEntrada(p.importe) ?? '0');
}

export default function CajitasCuentas({
    cuentas,
    divisas,
    total,
    pagos,
    onChange,
    errores,
}: {
    cuentas: CuentaPagoOpcion[];
    divisas: DivisaOpcion[];
    /** Total de la compra, en pesos (texto con punto decimal). */
    total: string;
    pagos: PagoCuenta[];
    onChange: (pagos: PagoCuenta[]) => void;
    errores: Record<string, string | undefined>;
}) {
    const deCuenta = (id: string) => cuentas.find((c) => c.valor === id);
    const pagado = pagos.reduce((s, p) => s + pesosDe(p, deCuenta(p.cuenta_financiera_id)), 0);
    const totalCentavos = centavos(total || '0');
    const alternar = (c: CuentaPagoOpcion) => {
        if (pagos.some((p) => p.cuenta_financiera_id === c.valor)) {
            onChange(pagos.filter((p) => p.cuenta_financiera_id !== c.valor));
            return;
        }
        const falta = Math.max(0, totalCentavos - pagado);
        const enDivisa = c.moneda !== 'ARS';
        onChange([
            ...pagos,
            {
                cuenta_financiera_id: c.valor,
                importe: !enDivisa && falta > 0 ? desdeCentavos(falta).replace('.', ',') : '',
                importe_moneda: '',
                cotizacion: enDivisa ? cotizacionPropuesta(divisas, c.moneda) : '',
            },
        ]);
    };
    const cambiar = (id: string, cambio: Partial<PagoCuenta>) =>
        onChange(pagos.map((p) => (p.cuenta_financiera_id === id ? { ...p, ...cambio } : p)));

    return (
        <div className="space-y-3">
            <p className="text-xs font-medium text-gray-600">
                ¿De qué cuentas salió? Tocá una o varias (sin marcar: la cuenta por defecto del medio).
            </p>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                {cuentas.map((c) => {
                    const marcada = pagos.some((p) => p.cuenta_financiera_id === c.valor);
                    return (
                        <button
                            key={c.valor}
                            type="button"
                            onClick={() => alternar(c)}
                            aria-pressed={marcada}
                            className={`relative rounded-xl px-3 py-2 text-left text-white shadow-sm transition ${marcada ? 'ring-2 ring-gray-900 ring-offset-2' : 'opacity-60'}`}
                            style={{ backgroundColor: c.color ?? '#64748b' }}
                        >
                            <span className="block truncate pr-5 text-sm font-medium [text-shadow:0_1px_2px_rgb(0_0_0/0.35)]">{c.texto}</span>
                            <span className="block text-sm font-semibold tabular-nums [text-shadow:0_1px_2px_rgb(0_0_0/0.35)]">
                                {enMoneda(c.moneda, c.saldo)}
                            </span>
                            {marcada && <Check className="absolute top-2 right-2 size-4" aria-hidden="true" />}
                        </button>
                    );
                })}
            </div>
            {pagos.map((p, i) => {
                const c = deCuenta(p.cuenta_financiera_id);
                if (!c) return null;
                return c.moneda !== 'ARS' ? (
                    <div key={p.cuenta_financiera_id} className="grid gap-3 sm:grid-cols-2">
                        <CamposDivisa
                            codigo={c.moneda}
                            cantidad={p.importe_moneda}
                            cotizacion={p.cotizacion}
                            onCantidad={(v) => cambiar(p.cuenta_financiera_id, { importe_moneda: v })}
                            onCotizacion={(v) => cambiar(p.cuenta_financiera_id, { cotizacion: v })}
                            errores={{ cantidad: errores[`pagos.${i}.importe_moneda`], cotizacion: errores[`pagos.${i}.cotizacion`] }}
                            etiqueta={`Salió de ${c.texto}`}
                        />
                    </div>
                ) : (
                    <Campo
                        key={p.cuenta_financiera_id}
                        label={`Salió de ${c.texto} $`}
                        error={errores[`pagos.${i}.importe`] ?? errores[`pagos.${i}.cuenta_financiera_id`]}
                    >
                        <input
                            inputMode="decimal"
                            value={p.importe}
                            onChange={(e) => cambiar(p.cuenta_financiera_id, { importe: soloImporte(e.target.value) })}
                            className={inputClase}
                            placeholder="0,00"
                        />
                    </Campo>
                );
            })}
            {pagos.length > 0 && (
                <p className={`text-sm ${pagado > totalCentavos ? 'text-red-600' : 'text-gray-700'}`}>
                    Pagado {moneda(desdeCentavos(pagado))} de {moneda(desdeCentavos(totalCentavos))}
                    {pagado > totalCentavos
                        ? ': supera el total de la compra.'
                        : pagado < totalCentavos
                          ? `; lo que falta (${moneda(desdeCentavos(totalCentavos - pagado))}) queda en Por pagar.`
                          : '.'}
                </p>
            )}
            {errores.pagos && <p className="text-sm text-red-600">{errores.pagos}</p>}
        </div>
    );
}
