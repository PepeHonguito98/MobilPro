/**
 * Líneas de un pago (etapa 17A): un importe y su medio; «Agregar otro medio» permite un
 * pago combinado (por ejemplo, parte en efectivo y parte con transferencia). El servidor
 * valida cada línea y registra todo junto o nada.
 */
import { Plus, X } from 'lucide-react';
import { Campo, inputClase } from '@/components/clientes/ui';
import { Select } from '@/components/ordenes/comun';
import { moneda } from '@/types/clientes';
import { soloImporte } from '@/lib/importe';

export type LineaPago = { importe: string; medio: string };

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
    errores,
    etiquetaImporte = 'Importe $',
    maximo = 6,
}: {
    lineas: LineaPago[];
    onChange: (lineas: LineaPago[]) => void;
    medios: { valor: string; texto: string }[];
    errores: Record<string, string | undefined>;
    etiquetaImporte?: string;
    maximo?: number;
}) {
    const cambiar = (i: number, campo: keyof LineaPago, valor: string) => onChange(lineas.map((l, j) => (j === i ? { ...l, [campo]: valor } : l)));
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
