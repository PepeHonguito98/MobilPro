/**
 * Líneas de un pago (etapa 17A): un importe y su medio; «Agregar otro medio» permite un
 * pago combinado (por ejemplo, parte en efectivo y parte con transferencia). El servidor
 * valida cada línea y registra todo junto o nada.
 *
 * Cuenta de cada línea: si el medio tiene cuentas financieras, se elige en cuál entra el dinero.
 * El valor vacío es «la cuenta por defecto del medio» (o «sin asignar» si no tiene): el servidor
 * resuelve lo mismo que se muestra.
 */
import { Plus, X } from 'lucide-react';
import { Campo, inputClase } from '@/components/clientes/ui';
import { Select } from '@/components/ordenes/comun';
import { moneda } from '@/types/clientes';
import type { CuentaCobro } from '@/types/finanzas';
import { soloImporte } from '@/lib/importe';
import { LlegadaTransferencia, MEDIO_TRANSFERENCIA } from '@/components/finanzas/LlegadaTransferencia';
import type { Llegada } from '@/components/finanzas/LlegadaTransferencia';

export type LineaPago = { importe: string; medio: string; cuenta_financiera_id?: string; llegada?: Llegada };

/** La cuenta en la que entra la línea: la elegida o, con el valor vacío, la por defecto del medio (null si ninguna). */
export function cuentaElegida(cuentas: CuentaCobro[] | undefined, medio: string, elegida?: string): CuentaCobro | null {
    const delMedio = (cuentas ?? []).filter((c) => c.medio === medio);

    return (elegida ? delMedio.find((c) => String(c.id) === elegida) : delMedio.find((c) => c.por_defecto)) ?? null;
}

/** Alias, CBU y titular de la cuenta elegida, bien visibles y con botón para copiar (nada si no tiene datos). */
export function DatosTransferencia({ cuenta }: { cuenta: CuentaCobro | null }) {
    if (!cuenta || (!cuenta.alias && !cuenta.cbu && !cuenta.titular)) {
        return null;
    }
    const filas: [string, string][] = [
        ...(cuenta.alias ? [['Alias', cuenta.alias] as [string, string]] : []),
        ...(cuenta.cbu ? [['CBU / CVU', cuenta.cbu] as [string, string]] : []),
        ...(cuenta.titular ? [['A nombre de', cuenta.titular] as [string, string]] : []),
    ];

    return (
        <div className="rounded-lg border border-brand-200 bg-brand-50 px-3 py-2" aria-label={`Datos para transferir a ${cuenta.nombre}`}>
            <p className="mb-1 text-xs font-semibold text-brand-700">Transferir a «{cuenta.nombre}»</p>
            <dl className="space-y-1">
                {filas.map(([etiqueta, valor]) => (
                    <div key={etiqueta} className="flex flex-wrap items-center gap-x-2 text-sm">
                        <dt className="w-24 shrink-0 text-xs text-gray-600">{etiqueta}</dt>
                        <dd className={`font-semibold text-gray-900 ${etiqueta === 'A nombre de' ? '' : 'font-mono tracking-wide select-all'}`}>{valor}</dd>
                        {etiqueta !== 'A nombre de' && (
                            <button
                                type="button"
                                onClick={() => void navigator.clipboard?.writeText(valor)}
                                className="text-xs font-medium text-brand-600 hover:underline"
                                aria-label={`Copiar ${etiqueta}`}
                            >
                                Copiar
                            </button>
                        )}
                    </div>
                ))}
            </dl>
        </div>
    );
}

/** « → Cuenta» para un resumen; vacío si el medio no tiene cuentas. */
export function textoCuenta(cuentas: CuentaCobro[] | undefined, medio: string, elegida?: string, porCategoria = false): string {
    const opcion = opcionesCuenta(cuentas, medio, porCategoria).find((o) => o.valor === (elegida ?? ''));

    return opcion ? ` → ${opcion.texto.replace(' (por defecto)', '')}` : '';
}

/**
 * Opciones de cuenta para un medio; vacío si el medio no tiene cuentas (no se muestra el selector).
 * porCategoria (ventas): sin elegir, cada categoría vendida va a su cuenta preferida y el resto a la por defecto.
 */
export function opcionesCuenta(cuentas: CuentaCobro[] | undefined, medio: string, porCategoria = false): { valor: string; texto: string }[] {
    const delMedio = (cuentas ?? []).filter((c) => c.medio === medio);
    if (delMedio.length === 0) {
        return [];
    }
    const defecto = delMedio.find((c) => c.por_defecto);
    // Sin cuenta por defecto, un cobro por transferencia sin cuenta elegida va a «Cuenta desconocida» (cuenta del sistema).
    const desconocida = defecto ? undefined : delMedio.find((c) => c.sistema);

    const base = defecto ? `${defecto.nombre} (por defecto)` : desconocida ? `${desconocida.nombre} (sin especificar)` : 'Sin asignar';

    return [
        { valor: '', texto: porCategoria ? 'Según la categoría' : base },
        ...delMedio.filter((c) => c !== defecto && c !== desconocida).map((c) => ({ valor: String(c.id), texto: c.nombre })),
    ];
}

/** "15.000,50" o "15000.50" → número (para mostrar el total; el servidor vuelve a interpretar). */
const numero = (texto: string): number => {
    const limpio = texto.trim().replace(/\$/g, '').replace(/\s/g, '');
    const normal = limpio.includes(',') ? limpio.replace(/\./g, '').replace(',', '.') : limpio;
    const n = Number(normal);
    return Number.isFinite(n) ? n : 0;
};

export default function LineasPago({
    lineas,
    onChange,
    medios,
    cuentas,
    errores,
    pideLlegada = false,
    etiquetaImporte = 'Importe $',
    maximo = 6,
    alElegirMedio,
}: {
    lineas: LineaPago[];
    onChange: (lineas: LineaPago[]) => void;
    medios: { valor: string; texto: string }[];
    /** Cuentas financieras activas (sin ellas no se muestra el selector de cuenta). */
    cuentas?: CuentaCobro[];
    errores: Record<string, string | undefined>;
    /** Con transferencia hay que elegir «Ya llegó» o «Llega más tarde» (base migrada). */
    pideLlegada?: boolean;
    etiquetaImporte?: string;
    maximo?: number;
    /** Al elegir un medio puede rearmar las líneas (p. ej. la billetera completa su importe); null = cambio común. */
    alElegirMedio?: (lineas: LineaPago[], i: number, medio: string) => LineaPago[] | null;
}) {
    // Al cambiar el medio se vuelve a proponer la cuenta por defecto del medio nuevo.
    const cambiar = (i: number, campo: keyof LineaPago, valor: string) => {
        const rearmadas = campo === 'medio' && alElegirMedio ? alElegirMedio(lineas, i, valor) : null;
        if (rearmadas) {
            onChange(rearmadas);
            return;
        }
        onChange(lineas.map((l, j) => (j === i ? { ...l, [campo]: valor, ...(campo === 'medio' ? { cuenta_financiera_id: '', llegada: '' as Llegada } : {}) } : l)));
    };
    const total = lineas.reduce((s, l) => s + numero(l.importe), 0);
    const usados = new Set(lineas.map((l) => l.medio));
    const libre = medios.find((m) => !usados.has(m.valor))?.valor ?? medios[0]?.valor ?? 'efectivo';

    return (
        <div className="space-y-2">
            {lineas.map((l, i) => (
                <div key={i} className="grid grid-cols-[1fr_1fr_auto] items-end gap-2">
                    <Campo
                        label={i === 0 ? etiquetaImporte : `Importe ${i + 1} $`}
                        error={errores[`pagos.${i}.importe`] ?? (i === 0 ? errores.importe : undefined)}
                    >
                        <input
                            value={l.importe}
                            onChange={(e) => cambiar(i, 'importe', soloImporte(e.target.value))}
                            inputMode="decimal"
                            autoFocus={i === 0}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Medio" error={errores[`pagos.${i}.medio`] ?? (i === 0 ? errores.medio : undefined)}>
                        <Select valor={l.medio} onChange={(v) => cambiar(i, 'medio', v)} opciones={medios} etiqueta={`Medio del pago ${i + 1}`} />
                    </Campo>
                    {opcionesCuenta(cuentas, l.medio).length > 0 && (
                        <div className="col-span-2 col-start-1 row-start-2">
                            <Campo label="Cuenta" error={errores[`pagos.${i}.cuenta_financiera_id`] ?? errores.cuenta_financiera_id}>
                                <Select
                                    valor={l.cuenta_financiera_id ?? ''}
                                    onChange={(v) => cambiar(i, 'cuenta_financiera_id', v)}
                                    opciones={opcionesCuenta(cuentas, l.medio)}
                                    etiqueta={`Cuenta del pago ${i + 1}`}
                                />
                            </Campo>
                        </div>
                    )}
                    {cuentaElegida(cuentas, l.medio, l.cuenta_financiera_id) && (
                        <div className="col-span-3 col-start-1 row-start-3">
                            <DatosTransferencia cuenta={cuentaElegida(cuentas, l.medio, l.cuenta_financiera_id)} />
                        </div>
                    )}
                    {pideLlegada && l.medio === MEDIO_TRANSFERENCIA && (
                        <div className="col-span-3 col-start-1 row-start-4">
                            <LlegadaTransferencia
                                valor={l.llegada}
                                onChange={(v) => cambiar(i, 'llegada', v)}
                                error={errores[`pagos.${i}.llegada`]}
                                indice={i}
                                importe={l.importe}
                            />
                        </div>
                    )}
                    {lineas.length > 1 ? (
                        <button
                            type="button"
                            onClick={() => onChange(lineas.filter((_, j) => j !== i))}
                            aria-label={`Quitar el pago ${i + 1}`}
                            className="mb-1 rounded-lg p-2 text-gray-500 hover:bg-gray-100"
                        >
                            <X className="size-4" />
                        </button>
                    ) : (
                        <span className="w-8" />
                    )}
                </div>
            ))}
            {errores.pagos && <p className="text-xs text-red-600">{errores.pagos}</p>}
            <div className="flex items-center justify-between">
                {lineas.length < maximo ? (
                    <button
                        type="button"
                        onClick={() => onChange([...lineas, { importe: '', medio: libre }])}
                        className="inline-flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline"
                    >
                        <Plus className="size-3.5" /> Agregar otro medio
                    </button>
                ) : (
                    <span />
                )}
                {lineas.length > 1 && <span className="text-xs text-gray-600">Total: {moneda(total.toFixed(2))}</span>}
            </div>
        </div>
    );
}
