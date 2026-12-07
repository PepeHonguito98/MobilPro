/**
 * Costos y margen de una reparación (etapa 19C). Solo lo ve quien tiene el permiso de
 * costos. Los insumos o trabajos de terceros se asignan acá; un error se revierte (queda la
 * línea original y su reversión). Los repuestos usados toman el costo registrado al usarse.
 */
import { router, useForm } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { route } from 'ziggy-js';
import { botonPrimario, Campo, inputClase } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { Tarjeta } from '@/components/ordenes/comun';
import { moneda } from '@/types/clientes';
import type { CostosOrden as Costos } from '@/types/finanzas';
import { soloImporte } from '@/lib/importe';

export default function CostosOrden({ ordenId, costos }: { ordenId: number; costos: Costos }) {
    const form = useForm({ tipo: costos.tipos[0]?.valor ?? 'insumo', descripcion: '', importe: '' });
    const revertidos = new Set(costos.lineas.map((l) => l.revierte_id).filter((x): x is number => x !== null));
    const m = costos.margen;

    return (
        <Tarjeta id="costos" titulo="Costos y margen">
            <dl className="mb-3 grid grid-cols-3 gap-3 text-sm">
                <div>
                    <dt className="text-xs text-gray-500">{costos.entregada ? 'Cobrado' : 'Ingreso (al entregar)'}</dt>
                    <dd className="font-semibold tabular-nums">{moneda(m.ingreso)}</dd>
                </div>
                <div>
                    <dt className="text-xs text-gray-500">Costo</dt>
                    <dd className="font-semibold tabular-nums">{moneda(m.costo ?? '0')}</dd>
                </div>
                <div>
                    <dt className="text-xs text-gray-500">Margen</dt>
                    <dd className={`font-semibold tabular-nums ${Number(m.margen) < 0 ? 'text-red-700' : 'text-emerald-700'}`}>
                        {moneda(m.margen ?? '0')}
                    </dd>
                </div>
            </dl>
            {!m.completo && (
                <p className="mb-3 flex items-start gap-1.5 text-xs text-amber-800">
                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" aria-hidden /> Hay repuestos sin costo registrado: el margen real es menor.
                </p>
            )}
            {costos.lineas.length > 0 && (
                <ul className="mb-3 divide-y divide-gray-100 text-sm">
                    {costos.lineas.map((l) => (
                        <li key={l.id} className={`flex items-start justify-between gap-2 py-1.5 ${revertidos.has(l.id) ? 'opacity-60' : ''}`}>
                            <span className="min-w-0">
                                <span className="font-medium text-gray-800">{l.descripcion}</span>
                                <span className="block text-xs text-gray-500">
                                    {l.tipo} · {l.fecha}
                                    {l.usuario && ` · ${l.usuario}`}
                                </span>
                            </span>
                            <span className="flex shrink-0 items-center gap-2">
                                <span className="tabular-nums">{moneda(l.importe)}</span>
                                {l.revierte_id === null && !revertidos.has(l.id) && (
                                    <button
                                        type="button"
                                        className="text-xs font-medium text-red-700 hover:underline"
                                        onClick={() => router.post(route('panel.ordenes.costos.revertir', l.id), {}, { preserveScroll: true })}
                                    >
                                        Revertir
                                    </button>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            <form
                className="grid gap-2 sm:grid-cols-[9rem_1fr_8rem_auto] sm:items-end"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(route('panel.ordenes.costos.store', ordenId), {
                        preserveScroll: true,
                        onSuccess: () => form.reset('descripcion', 'importe'),
                    });
                }}
            >
                <Campo label="Tipo">
                    <select value={form.data.tipo} onChange={(e) => form.setData('tipo', e.target.value)} className={inputClase}>
                        <Opciones opciones={costos.tipos} />
                    </select>
                </Campo>
                <Campo label="Descripción" error={form.errors.descripcion}>
                    <input
                        value={form.data.descripcion}
                        onChange={(e) => form.setData('descripcion', e.target.value)}
                        className={inputClase}
                        maxLength={255}
                    />
                </Campo>
                <Campo label="Importe" error={form.errors.importe}>
                    <input
                        inputMode="decimal"
                        value={form.data.importe}
                        onChange={(e) => form.setData('importe', soloImporte(e.target.value))}
                        className={inputClase}
                        placeholder="0,00"
                    />
                </Campo>
                <button type="submit" disabled={form.processing} className={botonPrimario}>
                    Asignar costo
                </button>
            </form>
        </Tarjeta>
    );
}
