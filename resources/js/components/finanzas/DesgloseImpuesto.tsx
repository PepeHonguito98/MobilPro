/**
 * Desglose neto / impuesto / total (plan maestro económico, etapa 3A).
 *
 * La alícuota se elige a mano en cada comprobante (no hay ninguna por defecto) y se indica si el
 * importe ingresado es el neto o ya incluye el impuesto. Es solo información del comprobante: el
 * servidor vuelve a calcular y valida todo. Sin alícuotas configuradas no se muestra nada.
 */
import { Campo, inputClase } from '@/components/clientes/ui';
import { moneda } from '@/types/clientes';
import { desdeCentavos } from '@/types/operaciones';

export type AlicuotaOpcion = { id: number; nombre: string; tasa: string };
export type ModoImporte = '' | 'neto' | 'incluido';
export type EleccionImpuesto = { alicuota_id: string; importe_modo: ModoImporte };
export const SIN_IMPUESTO: EleccionImpuesto = { alicuota_id: '', importe_modo: '' };

export type PartesImpuesto = { neto: number; impuesto: number; total: number };

/** Misma cuenta que el servidor (centavos enteros, mitad hacia arriba). `base` y el resultado, en centavos. */
export function calcularDesglose(base: number, alicuota: AlicuotaOpcion | undefined, modo: ModoImporte): PartesImpuesto | null {
    if (!alicuota || modo === '') return null;
    const t = Math.round(Number(alicuota.tasa) * 100);
    const redondear = (numerador: number, denominador: number) => Math.floor((2 * numerador + denominador) / (2 * denominador));
    if (modo === 'incluido') {
        const neto = redondear(base * 10000, 10000 + t);
        return { neto, impuesto: base - neto, total: base };
    }
    const impuesto = redondear(base * t, 10000);
    return { neto: base, impuesto, total: base + impuesto };
}

/** ¿Falta completar la elección? (alícuota elegida sin indicar si el importe es neto o incluye el impuesto) */
export const eleccionIncompleta = (e: EleccionImpuesto) => e.alicuota_id !== '' && e.importe_modo === '';

type Props = {
    alicuotas: AlicuotaOpcion[];
    valor: EleccionImpuesto;
    onChange: (v: EleccionImpuesto) => void;
    /** Importe ingresado, en centavos, para la vista previa. */
    base: number;
    errores?: { alicuota_id?: string; importe_modo?: string };
    /** Texto del importe: «el precio», «el gasto», «el importe de la compra». */
    nombreImporte?: string;
};

export default function DesgloseImpuesto({ alicuotas, valor, onChange, base, errores = {}, nombreImporte = 'el importe' }: Props) {
    if (alicuotas.length === 0) return null;
    const alicuota = alicuotas.find((a) => String(a.id) === valor.alicuota_id);
    const partes = calcularDesglose(base, alicuota, valor.importe_modo);
    return (
        <div className="space-y-2 rounded-xl border border-gray-200 bg-gray-50 p-3">
            <Campo label="Impuesto (opcional)" error={errores.alicuota_id}>
                <select
                    value={valor.alicuota_id}
                    onChange={(e) => onChange(e.target.value === '' ? SIN_IMPUESTO : { alicuota_id: e.target.value, importe_modo: valor.importe_modo })}
                    className={inputClase}
                >
                    <option value="">Sin discriminar</option>
                    {alicuotas.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.nombre} ({Number(a.tasa)} %)
                        </option>
                    ))}
                </select>
            </Campo>
            {valor.alicuota_id !== '' && (
                <fieldset className="space-y-1">
                    <legend className="text-xs font-medium text-gray-700">Indicá qué es {nombreImporte}</legend>
                    {(
                        [
                            ['incluido', 'Ya incluye el impuesto'],
                            ['neto', 'Es el neto (se le suma el impuesto)'],
                        ] as const
                    ).map(([modo, texto]) => (
                        <label key={modo} className="flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="radio"
                                name="importe_modo"
                                checked={valor.importe_modo === modo}
                                onChange={() => onChange({ ...valor, importe_modo: modo })}
                            />
                            {texto}
                        </label>
                    ))}
                    {errores.importe_modo && <span className="text-xs text-red-500">{errores.importe_modo}</span>}
                </fieldset>
            )}
            {partes && base > 0 && (
                <dl className="grid grid-cols-3 gap-2 text-xs text-gray-700">
                    <div>
                        <dt className="text-gray-500">Neto</dt>
                        <dd className="font-medium">{moneda(desdeCentavos(partes.neto))}</dd>
                    </div>
                    <div>
                        <dt className="text-gray-500">Impuesto</dt>
                        <dd className="font-medium">{moneda(desdeCentavos(partes.impuesto))}</dd>
                    </div>
                    <div>
                        <dt className="text-gray-500">Total</dt>
                        <dd className="font-medium">{moneda(desdeCentavos(partes.total))}</dd>
                    </div>
                </dl>
            )}
        </div>
    );
}
