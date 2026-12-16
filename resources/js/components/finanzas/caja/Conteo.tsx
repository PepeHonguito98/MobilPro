/** Caja del día: lo contado contra lo que dice el sistema. */
import { Campo, inputClase } from '@/components/clientes/ui';
import type { Conteo, CuentaEfectivo } from '@/components/finanzas/caja/tipos';
import { normalizarImporte, soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

export function ResumenConteo({ titulo, c, accion }: { titulo: string; c: Conteo; accion?: React.ReactNode }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4 text-sm">
            <div className="mb-2 flex items-center justify-between gap-2">
                <h2 className="font-semibold text-gray-800">{titulo}</h2>
                {accion}
            </div>
            <p className="text-xs text-gray-500">
                {c.hora} · {c.por}
            </p>
            <dl className="mt-2 grid grid-cols-3 gap-2">
                <Cifra etiqueta="Esperado" valor={c.esperado} />
                <Cifra etiqueta="Contado" valor={c.contado} />
                <Cifra etiqueta="Diferencia" valor={c.diferencia} resaltar />
            </dl>
            {c.cuentas.length > 1 && (
                <ul className="mt-2 space-y-0.5 text-xs text-gray-600">
                    {c.cuentas.map((x) => (
                        <li key={x.id} className="flex justify-between gap-2">
                            <span>{x.nombre}</span>
                            <span className="tabular-nums">
                                {moneda(x.contado)}
                                {Number(x.diferencia) !== 0 && <span className="text-red-700"> (diferencia {moneda(x.diferencia)})</span>}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {c.ajustado && <p className="mt-2 text-xs text-gray-600">La diferencia se registró como ajuste de caja.</p>}
            {c.observaciones && <p className="mt-2 text-xs text-gray-600">Motivo: {c.observaciones}</p>}
        </section>
    );
}

export function Cifra({ etiqueta, valor, resaltar = false }: { etiqueta: string; valor: string | null; resaltar?: boolean }) {
    const rojo = resaltar && valor !== null && Number(valor) !== 0;
    return (
        <div>
            <dt className="text-xs text-gray-500">{etiqueta}</dt>
            <dd className={`font-semibold tabular-nums ${rojo ? 'text-red-700' : 'text-gray-800'}`}>{valor === null ? '—' : moneda(valor)}</dd>
        </div>
    );
}

/** Lo contado en cada cuenta de efectivo, con lo que dice el sistema y la diferencia. */
export function ConteoEfectivo({
    cuentas,
    contado,
    errores,
    onChange,
}: {
    cuentas: CuentaEfectivo[];
    contado: Record<string, string>;
    errores: Record<string, string | undefined>;
    onChange: (contado: Record<string, string>) => void;
}) {
    return (
        <div className="space-y-3">
            {cuentas.map((c) => {
                const diferencia = diferenciaDe(c, contado);
                return (
                    <Campo key={c.id} label={`${c.nombre} · el sistema dice ${moneda(c.saldo)}`} error={errores[`cuentas.${c.id}`]}>
                        <input
                            inputMode="decimal"
                            value={contado[c.id] ?? ''}
                            onChange={(e) => onChange({ ...contado, [c.id]: soloImporte(e.target.value) })}
                            className={inputClase}
                            placeholder="Contado"
                        />
                        {diferencia !== null && Math.abs(diferencia) >= 0.005 && (
                            <span className="mt-1 block text-sm text-red-700">Diferencia: {moneda(diferencia.toFixed(2))}</span>
                        )}
                    </Campo>
                );
            })}
            {(errores.contado ?? errores.efectivo_contado) && <p className="text-sm text-red-700">{errores.contado ?? errores.efectivo_contado}</p>}
        </div>
    );
}

/** Contado menos saldo del sistema (null si todavía no se contó). */
export function diferenciaDe(cuenta: CuentaEfectivo, contado: Record<string, string>): number | null {
    const valor = contado[cuenta.id] ?? '';
    const numero = Number(normalizarImporte(valor));
    return valor === '' || Number.isNaN(numero) ? null : numero - Number(cuenta.saldo);
}

/** Todas las cuentas viajan, también las vacías: el servidor pide contarlas. */
export const conteoCompleto = (cuentas: CuentaEfectivo[], contado: Record<string, string>) => Object.fromEntries(cuentas.map((c) => [c.id, contado[c.id] ?? '']));

export function CasillaAjuste({ valor, onChange }: { valor: boolean; onChange: (v: boolean) => void }) {
    return (
        <label className="mt-2 inline-flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" checked={valor} onChange={(e) => onChange(e.target.checked)} className="rounded border-gray-300" />
            Registrar la diferencia como ajuste de caja (sobrante o faltante)
        </label>
    );
}
