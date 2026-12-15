/**
 * Dinero en divisa: cantidad en la divisa de la cuenta y cotización (pesos por unidad, propuesta desde Divisas y
 * editable), con el equivalente en pesos. Los saldos en divisa se muestran en su moneda, sin convertir.
 */
import { Campo, inputClase } from '@/components/clientes/ui';
import { normalizarImporte, soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

export type DivisaOpcion = { codigo: string; nombre: string; simbolo: string | null; valor: string | null };

const cantidadFormato = new Intl.NumberFormat('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** «USDT 10,00»; en pesos, el formato de siempre. */
export function enMoneda(codigo: string | null | undefined, importe: string | number): string {
    return !codigo || codigo === 'ARS' ? moneda(importe) : `${codigo} ${cantidadFormato.format(Number(importe))}`;
}

/** Valor cargado de la divisa, con coma decimal, para proponerlo como cotización. */
export function cotizacionPropuesta(divisas: DivisaOpcion[], codigo: string): string {
    const valor = divisas.find((d) => d.codigo === codigo)?.valor;
    return valor ? valor.replace('.', ',') : '';
}

/** Pesos que resultan de la cantidad por la cotización (o null si falta alguno). */
export function equivalentePesos(cantidad: string, cotizacion: string): number | null {
    const c = Number(normalizarImporte(cantidad));
    const k = Number(normalizarImporte(cotizacion));
    return c > 0 && k > 0 ? Math.round(c * k * 100) / 100 : null;
}

export function CamposDivisa({
    codigo,
    cantidad,
    cotizacion,
    onCantidad,
    onCotizacion,
    errores,
    etiqueta = 'Importe',
}: {
    codigo: string;
    cantidad: string;
    cotizacion: string;
    onCantidad: (v: string) => void;
    onCotizacion: (v: string) => void;
    /** importe: rechazos del pago que no son de un campo (p. ej., la caja del día está cerrada). */
    errores: { cantidad?: string; cotizacion?: string; importe?: string };
    etiqueta?: string;
}) {
    const pesos = equivalentePesos(cantidad, cotizacion);
    return (
        <>
            <Campo label={`${etiqueta} en ${codigo}`} error={errores.cantidad}>
                <input inputMode="decimal" value={cantidad} onChange={(e) => onCantidad(soloImporte(e.target.value))} className={inputClase} placeholder="0,00" />
            </Campo>
            <Campo label={`Cotización (pesos por ${codigo})`} error={errores.cotizacion}>
                <input inputMode="decimal" value={cotizacion} onChange={(e) => onCotizacion(soloImporte(e.target.value))} className={inputClase} placeholder="0,00" />
            </Campo>
            {errores.importe && (
                <p className="text-sm text-red-700 sm:col-span-2" role="alert">
                    {errores.importe}
                </p>
            )}
            <p className="text-xs text-gray-600 sm:col-span-2">
                {pesos === null ? 'Indicá la cantidad y la cotización.' : `Equivale a ${moneda(pesos)} (para la contabilidad y los informes en pesos).`}
            </p>
        </>
    );
}
