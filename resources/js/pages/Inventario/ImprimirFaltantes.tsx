/**
 * Pedido a los proveedores (/panel/faltantes/exportar?formato=imprimir): los faltantes «Para pedir» y «Pedido», por
 * proveedor, listos para imprimir o guardar como PDF desde el navegador. Sin precios ni costos.
 */
import { Head } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { MarcaDemo } from '@/components/entorno/Entorno';

type Columna = { clave: string; titulo: string; numero: boolean };

type Props = {
    columnas: Columna[];
    filas: Record<string, string>[];
    totales: { renglones: number; unidades: number };
    aplicados: string[];
    generado: string;
};

export default function ImprimirFaltantes({ columnas, filas, totales, aplicados, generado }: Props) {
    return (
        <div className="min-h-screen bg-gray-100 py-6 print:bg-white print:py-0">
            {/* Impresión en negro puro y nítido, como la hoja del inventario. */}
            <style>{'@page { size: A4; margin: 10mm; } @media print { .hoja-negra, .hoja-negra * { color: #000 !important; border-color: #000 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; -webkit-font-smoothing: auto; } }'}</style>
            <MarcaDemo />
            <Head title="Faltantes para imprimir" />
            <div className="mx-auto mb-4 flex max-w-5xl justify-end gap-2 px-4 print:hidden">
                <button
                    type="button"
                    onClick={() => window.close()}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                >
                    Cerrar
                </button>
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600"
                >
                    <Printer className="size-4" aria-hidden="true" />
                    Imprimir o guardar PDF
                </button>
            </div>

            <article className="hoja-negra mx-auto max-w-5xl bg-white p-6 text-[12px] leading-snug font-medium text-black shadow print:max-w-none print:p-0 print:shadow-none">
                <header className="mb-3 flex items-end justify-between gap-6 border-b-2 border-black pb-2">
                    <div>
                        <p className="text-lg font-bold">Faltantes: pedido a proveedores</p>
                        <p>{aplicados.join(' · ')}</p>
                    </div>
                    <p className="text-right">Generado el {generado}</p>
                </header>

                {filas.length === 0 ? (
                    <p className="py-8 text-center">No hay nada para pedir.</p>
                ) : (
                    <table className="w-full border-collapse">
                        <thead className="[display:table-header-group]">
                            <tr className="border-b-2 border-black">
                                {columnas.map((c) => (
                                    <th key={c.clave} className={`px-1.5 py-1 font-bold ${c.numero ? 'text-right' : 'text-left'}`}>
                                        {c.titulo}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {filas.map((f, i) => (
                                <tr key={i} className="break-inside-avoid border-b border-black">
                                    {columnas.map((c) => (
                                        <td key={c.clave} className={`px-1.5 py-0.5 align-top ${c.numero ? 'text-right tabular-nums' : ''}`}>
                                            {c.clave === 'proveedor' && i > 0 && filas[i - 1].proveedor === f.proveedor ? '' : f[c.clave] || '—'}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}

                <footer className="mt-3 flex flex-wrap gap-x-6 gap-y-1 border-t-2 border-black pt-2 font-bold">
                    <span>{totales.renglones} renglones</span>
                    <span>{totales.unidades} unidades para pedir</span>
                </footer>
            </article>
        </div>
    );
}
