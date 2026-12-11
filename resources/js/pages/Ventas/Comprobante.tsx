/**
 * Complemento P01: comprobante de una venta (/panel/ventas/{id}/comprobante), listo para imprimir o
 * guardar como PDF desde el navegador. Mismo formato que el comprobante de las órdenes, sin menú.
 * Cada línea se muestra como quedó registrada: las «Otro» con la descripción escrita al vender.
 * No es una factura fiscal.
 */
import { Head, usePage } from '@inertiajs/react';
import { MarcaDemo } from '@/components/entorno/Entorno';
import { Printer } from 'lucide-react';
import { moneda } from '@/types/clientes';

type Props = {
    taller: {
        nombre: string | null;
        direccion: string | null;
        telefono: string | null;
        email: string | null;
        cuit: string | null;
        logo: string | null;
    };
    logo?: string | null;
    venta: {
        numero: string;
        fecha: string;
        vendedor: string | null;
        cliente: { nombre: string } | null;
        estado_texto: string;
        anulada: boolean;
        subtotal: string;
        descuento: string;
        total: string;
        observaciones: string | null;
        detalles: {
            id: number;
            tipo: 'articulo' | 'equipo' | 'otro';
            descripcion: string;
            condicion: string | null;
            cantidad: number;
            cantidad_devuelta: number;
            precio_unitario: string;
            subtotal: string;
        }[];
        pagos: { medio: string; importe: string }[];
    };
};

export default function Comprobante({ taller, logo, venta }: Props) {
    const estiloLogo = useEstiloLogo();
    const conDescuento = Number(venta.descuento) > 0;

    return (
        <div className="min-h-screen bg-gray-100 py-6 print:bg-white print:py-0">
            <MarcaDemo />
            <Head title={`Comprobante de venta ${venta.numero}`} />
            <div className="mx-auto mb-4 flex max-w-3xl justify-end gap-2 px-4 print:hidden">
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600"
                >
                    <Printer className="size-4" aria-hidden="true" />
                    Imprimir o guardar PDF
                </button>
            </div>

            <article className="mx-auto max-w-3xl bg-white p-8 text-[13px] leading-snug text-gray-900 shadow print:max-w-none print:p-0 print:shadow-none">
                <header className="flex items-start justify-between gap-6 border-b-2 border-gray-800 pb-3">
                    <div>
                        {(logo ?? taller.logo) && (
                            <img src={(logo ?? taller.logo)!} alt="" style={estiloLogo} className="mb-1 w-auto object-contain" />
                        )}
                        <p className="text-lg font-bold">{taller.nombre || 'Taller'}</p>
                        {taller.direccion && <p>{taller.direccion}</p>}
                        {(taller.telefono || taller.email) && <p>{[taller.telefono, taller.email].filter(Boolean).join(' · ')}</p>}
                        {taller.cuit && <p>CUIT {taller.cuit}</p>}
                    </div>
                    <div className="text-right">
                        <p className="text-xs">Comprobante de venta</p>
                        <p className="font-mono text-xl font-bold">{venta.numero}</p>
                        <p>{venta.fecha}</p>
                        {venta.anulada && <p className="mt-1 font-bold text-red-700">ANULADA</p>}
                    </div>
                </header>

                <section className="mt-4 grid grid-cols-2 gap-4">
                    <p>
                        <span className="block text-xs text-gray-600">Cliente</span>
                        <span className="font-semibold">{venta.cliente?.nombre ?? 'Consumidor final'}</span>
                    </p>
                    {venta.vendedor && (
                        <p>
                            <span className="block text-xs text-gray-600">Atendió</span>
                            {venta.vendedor}
                        </p>
                    )}
                </section>

                <table className="mt-5 w-full border-collapse">
                    <thead>
                        <tr className="border-b border-gray-800 text-left text-xs">
                            <th className="py-1 font-semibold">Detalle</th>
                            <th className="py-1 text-right font-semibold">Cant.</th>
                            <th className="py-1 text-right font-semibold">Precio</th>
                            <th className="py-1 text-right font-semibold">Importe</th>
                        </tr>
                    </thead>
                    <tbody>
                        {venta.detalles.map((d) => (
                            <tr key={d.id} className="border-b border-gray-200 align-top">
                                <td className="py-1.5">
                                    {d.descripcion}
                                    {d.condicion && <span className="text-gray-600"> ({d.condicion})</span>}
                                    {d.cantidad_devuelta > 0 && <span className="block text-xs text-gray-600">Devuelto: {d.cantidad_devuelta}</span>}
                                </td>
                                <td className="py-1.5 text-right">{d.cantidad}</td>
                                <td className="py-1.5 text-right">{moneda(d.precio_unitario)}</td>
                                <td className="py-1.5 text-right">{moneda(d.subtotal)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>

                <dl className="mt-3 ml-auto max-w-xs space-y-0.5">
                    {conDescuento && (
                        <>
                            <div className="flex justify-between">
                                <dt>Subtotal</dt>
                                <dd>{moneda(venta.subtotal)}</dd>
                            </div>
                            <div className="flex justify-between">
                                <dt>Descuento</dt>
                                <dd>−{moneda(venta.descuento)}</dd>
                            </div>
                        </>
                    )}
                    <div className="flex justify-between border-t border-gray-800 pt-1 text-base font-bold">
                        <dt>Total</dt>
                        <dd>{moneda(venta.total)}</dd>
                    </div>
                    {venta.pagos.map((p, i) => (
                        <div key={i} className="flex justify-between text-gray-700">
                            <dt>{p.medio}</dt>
                            <dd>{moneda(p.importe)}</dd>
                        </div>
                    ))}
                </dl>

                {venta.observaciones && <p className="mt-4 text-gray-700">Observaciones: {venta.observaciones}</p>}
            </article>
        </div>
    );
}

/** P02: tamaño del logo de comprobantes elegido en Ajustes → Apariencia (base 48 px de alto). */
function useEstiloLogo() {
    const escala = (usePage().props.apariencia?.logos?.comprobante?.tamano ?? 100) / 100;
    return { height: Math.round(48 * escala), maxWidth: Math.min(Math.round(220 * escala), 300) };
}
