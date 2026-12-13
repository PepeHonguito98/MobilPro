/**
 * Libro de impuestos de gestión (/panel/finanzas/impuestos) — plan maestro económico, etapa 3B.
 * Suma lo discriminado en cada comprobante con la alícuota elegida a mano. No es una declaración.
 */
import { Download } from 'lucide-react';
import { route } from 'ziggy-js';
import { botonSecundario } from '@/components/clientes/ui';
import { AvisoDemo, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';

type Linea = { nombre: string; tasa: string; neto: string; impuesto: string; total: string; comprobantes: number };
type Libro = { alicuotas: Linea[]; neto: string; impuesto: string; total: string; comprobantes: number; sin_discriminar: { cantidad: number; importe: string } };
type Props = { filtros: { desde: string; hasta: string }; libro: { disponible: boolean; ventas: Libro; compras: Libro }; demo: boolean };

export default function Impuestos({ filtros, libro, demo }: Props) {
    return (
        <AdminLayout title="Impuestos">
            <PestanasFinanzas actual="panel.finanzas.impuestos" />
            <AvisoDemo demo={demo} />
            <SelectorPeriodo ruta="panel.finanzas.impuestos" filtros={filtros} />
            <p className="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
                Informe de gestión con lo discriminado en cada comprobante. No es una declaración ni un libro fiscal: la alícuota de cada comprobante se eligió a mano y el sistema no decide qué
                impuesto corresponde.
            </p>
            {!libro.disponible ? (
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-600">Esta base todavía no tiene el desglose impositivo.</p>
            ) : (
                <>
                    <div className="mb-3">
                        <a href={route('panel.finanzas.impuestos.exportar', filtros)} className={botonSecundario}>
                            <Download className="size-4" aria-hidden /> Exportar CSV
                        </a>
                    </div>
                    <div className="grid gap-4 lg:grid-cols-2">
                        <Bloque titulo="Ventas" l={libro.ventas} />
                        <Bloque titulo="Compras y gastos" l={libro.compras} />
                    </div>
                </>
            )}
        </AdminLayout>
    );
}

function Bloque({ titulo, l }: { titulo: string; l: Libro }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white">
            <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">{titulo}</h2>
            {l.alicuotas.length === 0 ? (
                <p className="p-4 text-sm text-gray-500">No hay comprobantes discriminados en el período.</p>
            ) : (
                <table className="min-w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs text-gray-500">
                            <th className="px-4 py-2">Alícuota</th>
                            <th className="px-2 py-2 text-right">Neto</th>
                            <th className="px-2 py-2 text-right">Impuesto</th>
                            <th className="px-4 py-2 text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        {l.alicuotas.map((a) => (
                            <tr key={`${a.nombre}${a.tasa}`} className="border-t border-gray-100">
                                <td className="px-4 py-2">
                                    {a.nombre} ({a.tasa}%)<span className="block text-xs text-gray-500">{a.comprobantes} comprobante(s)</span>
                                </td>
                                <td className="px-2 py-2 text-right tabular-nums">{moneda(a.neto)}</td>
                                <td className="px-2 py-2 text-right tabular-nums">{moneda(a.impuesto)}</td>
                                <td className="px-4 py-2 text-right tabular-nums">{moneda(a.total)}</td>
                            </tr>
                        ))}
                        <tr className="border-t border-gray-200 font-semibold">
                            <td className="px-4 py-2">Total</td>
                            <td className="px-2 py-2 text-right tabular-nums">{moneda(l.neto)}</td>
                            <td className="px-2 py-2 text-right tabular-nums">{moneda(l.impuesto)}</td>
                            <td className="px-4 py-2 text-right tabular-nums">{moneda(l.total)}</td>
                        </tr>
                    </tbody>
                </table>
            )}
            <p className="border-t border-gray-100 px-4 py-2 text-xs text-gray-500">
                Sin discriminar: {l.sin_discriminar.cantidad} comprobante(s) por {moneda(l.sin_discriminar.importe)}.
            </p>
        </section>
    );
}
