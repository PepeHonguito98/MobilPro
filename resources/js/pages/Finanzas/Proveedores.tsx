/**
 * Cuentas de proveedores (/panel/finanzas/proveedores) — etapa 19D.
 *
 * Deuda y vencido de cada proveedor, calculados de sus movimientos (compras, pagos,
 * devoluciones y notas de crédito). No hay saldos editables.
 */
import { Link, router } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { AvisoGestion, PestanasFinanzas } from '@/components/finanzas/Comun';
import { Cifra } from '@/components/graficos/Graficos';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';
import type { ProveedorSaldo } from '@/types/finanzas';

type Props = { filtros: { solo: string }; proveedores: ProveedorSaldo[]; totales: { deuda: string; vencido: string } };

export default function Proveedores({ filtros, proveedores, totales }: Props) {
    return (
        <AdminLayout title="Cuentas de proveedores">
            <PestanasFinanzas actual="panel.finanzas.proveedores" />
            <AvisoGestion />
            <div className="mb-4 grid gap-3 sm:grid-cols-2">
                <Cifra titulo="Deuda total con proveedores" valor={moneda(totales.deuda)} />
                <Cifra titulo="Vencido sin pagar" valor={moneda(totales.vencido)} tono={Number(totales.vencido) > 0 ? 'mal' : undefined} />
            </div>
            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="flex items-center justify-between gap-2 border-b border-gray-200 px-4 py-3">
                    <label className="flex items-center gap-2 text-sm text-gray-700">
                        <input
                            type="checkbox"
                            checked={filtros.solo === 'deuda'}
                            onChange={(e) =>
                                router.get(route('panel.finanzas.proveedores'), e.target.checked ? { solo: 'deuda' } : {}, { replace: true })
                            }
                            className="size-4 rounded border-gray-300"
                        />
                        Solo con deuda
                    </label>
                    <Link href={route('panel.proveedores.index')} className="text-xs font-medium text-brand-600 hover:underline">
                        Datos de proveedores
                    </Link>
                </div>
                {proveedores.length === 0 ? (
                    <p className="p-6 text-center text-sm text-gray-500">No hay proveedores para mostrar.</p>
                ) : (
                    <ul className="divide-y divide-gray-100">
                        {proveedores.map((p) => (
                            <li key={p.id}>
                                <Link
                                    href={route('panel.finanzas.proveedores.show', p.id)}
                                    className="flex flex-col gap-1 px-4 py-3 hover:bg-gray-50 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <span className="text-sm font-medium text-gray-800">
                                        {p.nombre}
                                        {!p.activo && (
                                            <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] text-gray-600">Inactivo</span>
                                        )}
                                    </span>
                                    <span className="flex flex-wrap gap-x-4 text-xs text-gray-600 sm:text-sm">
                                        <span>
                                            Compras: <span className="tabular-nums">{moneda(p.compras)}</span>
                                        </span>
                                        <span>
                                            Pagado: <span className="tabular-nums">{moneda(p.pagos)}</span>
                                        </span>
                                        <span className={Number(p.deuda) > 0 ? 'font-semibold text-gray-800' : ''}>
                                            {Number(p.deuda) < 0 ? 'A favor' : 'Deuda'}:{' '}
                                            <span className="tabular-nums">{moneda(Math.abs(Number(p.deuda)).toFixed(2))}</span>
                                        </span>
                                        {Number(p.vencido) > 0 && (
                                            <span className="font-semibold text-red-700">
                                                Vencido: <span className="tabular-nums">{moneda(p.vencido)}</span>
                                            </span>
                                        )}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </AdminLayout>
    );
}
