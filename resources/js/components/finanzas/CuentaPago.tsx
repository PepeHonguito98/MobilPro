/**
 * De dónde sale un pago (gasto, pago mensual, personal o compra) y cuánto: la cuenta elegida, con su saldo, o solo el medio
 * (va a la cuenta por defecto de ese medio). Una cuenta en divisa pide la cantidad y la cotización. Son campos de una
 * grilla de dos columnas.
 */
import { Campo, inputClase } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { CamposDivisa, cotizacionPropuesta, enMoneda } from '@/components/finanzas/Divisa';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import { soloImporte } from '@/lib/importe';
import type { Opcion } from '@/types/finanzas';

/** Cuenta de la que puede salir un pago (Cuentas::paraPago), con su saldo en su moneda. */
export type CuentaPagoOpcion = Opcion & { medio: string; moneda: string; saldo: string; color?: string };

export type DatosPago = { cuenta_financiera_id: string; medio: string; importe: string; importe_moneda: string; cotizacion: string };

/** Divisa de la cuenta elegida (null: en pesos o sin cuenta elegida). */
export function divisaDePago(cuentas: CuentaPagoOpcion[], cuentaId: string): string | null {
    const moneda = cuentas.find((c) => c.valor === cuentaId)?.moneda ?? 'ARS';
    return moneda === 'ARS' ? null : moneda;
}

export default function CuentaPago({
    cuentas,
    medios,
    divisas,
    valor,
    errores,
    etiqueta = 'Importe',
    onChange,
}: {
    cuentas: CuentaPagoOpcion[];
    medios: Opcion[];
    divisas: DivisaOpcion[];
    valor: DatosPago;
    errores: Partial<Record<keyof DatosPago, string>>;
    etiqueta?: string;
    onChange: (cambio: Partial<DatosPago>) => void;
}) {
    const divisa = divisaDePago(cuentas, valor.cuenta_financiera_id);
    const elegir = (id: string) => {
        const c = cuentas.find((x) => x.valor === id);
        const nueva = divisaDePago(cuentas, id);
        onChange({
            cuenta_financiera_id: id,
            medio: c?.medio ?? valor.medio,
            ...(nueva === divisa ? {} : { importe_moneda: '', cotizacion: nueva ? cotizacionPropuesta(divisas, nueva) : '' }),
        });
    };
    return (
        <>
            {cuentas.length > 0 && (
                <Campo label="Sale de" error={errores.cuenta_financiera_id}>
                    <select value={valor.cuenta_financiera_id} onChange={(e) => elegir(e.target.value)} className={inputClase}>
                        <option value="">La cuenta por defecto del medio</option>
                        {cuentas.map((c) => (
                            <option key={c.valor} value={c.valor}>
                                {c.texto} · {enMoneda(c.moneda, c.saldo)}
                            </option>
                        ))}
                    </select>
                </Campo>
            )}
            {valor.cuenta_financiera_id === '' && (
                <Campo label="Pagado con" error={errores.medio}>
                    <select value={valor.medio} onChange={(e) => onChange({ medio: e.target.value })} className={inputClase}>
                        <Opciones opciones={medios} />
                    </select>
                </Campo>
            )}
            {divisa ? (
                <CamposDivisa
                    codigo={divisa}
                    cantidad={valor.importe_moneda}
                    cotizacion={valor.cotizacion}
                    onCantidad={(v) => onChange({ importe_moneda: v })}
                    onCotizacion={(v) => onChange({ cotizacion: v })}
                    errores={{ cantidad: errores.importe_moneda, cotizacion: errores.cotizacion, importe: errores.importe }}
                    etiqueta={etiqueta}
                />
            ) : (
                <Campo label={etiqueta} error={errores.importe ?? errores.importe_moneda}>
                    <input
                        inputMode="decimal"
                        value={valor.importe}
                        onChange={(e) => onChange({ importe: soloImporte(e.target.value) })}
                        className={inputClase}
                        placeholder="0,00"
                    />
                </Campo>
            )}
        </>
    );
}
