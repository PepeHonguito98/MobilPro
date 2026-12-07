/**
 * Economía del período (etapa 17A): separa lo que se estimó, cotizó, aprobó, realizó y
 * facturó del dinero que efectivamente entró y salió de la caja. Cada cifra lleva su
 * definición a la vista: un trabajo terminado o un saldo a favor no es dinero cobrado.
 */
import { Info } from 'lucide-react';
import type { EconomiaPeriodo as Datos } from '@/types/finanzas';
import { moneda } from '@/types/clientes';

export default function EconomiaPeriodo({ datos, titulo = 'Economía del período' }: { datos: Datos; titulo?: string }) {
    const comercial: { titulo: string; valor: string; detalle: string }[] = [
        {
            titulo: 'Presupuestado',
            valor:
                datos.presupuestado.minimo === datos.presupuestado.maximo
                    ? moneda(datos.presupuestado.minimo)
                    : `${moneda(datos.presupuestado.minimo)} – ${moneda(datos.presupuestado.maximo)}`,
            detalle: `Precio informado al recibir ${datos.presupuestado.ordenes} ${datos.presupuestado.ordenes === 1 ? 'orden' : 'órdenes'} (estimación)`,
        },
        { titulo: 'Cotizado', valor: moneda(datos.cotizado.total), detalle: `${datos.cotizado.cantidad} cotizaciones vigentes enviadas` },
        { titulo: 'Aprobado', valor: moneda(datos.aprobado.total), detalle: `${datos.aprobado.cantidad} aprobadas por el cliente` },
        { titulo: 'Realizado', valor: moneda(datos.realizado.total), detalle: `${datos.realizado.cantidad} trabajos entregados (importe final)` },
        {
            titulo: 'Facturado',
            valor: moneda(datos.facturado.total),
            detalle: `Ventas ${moneda(datos.facturado.ventas)} + trabajos ${moneda(datos.facturado.ordenes)} · a cobrar, no cobrado`,
        },
    ];

    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4 md:p-5" aria-labelledby="economia-titulo">
            <h3 id="economia-titulo" className="text-sm font-semibold text-gray-800">
                {titulo}
            </h3>
            <p className="mb-3 flex items-start gap-1 text-xs text-gray-500">
                <Info className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                Arriba, el valor comercial del trabajo. Abajo, el dinero que efectivamente entró o salió de la caja. Un trabajo terminado o un saldo a
                favor no cuentan como cobrados.
            </p>
            <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
                {comercial.map((c) => (
                    <div key={c.titulo} className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                        <p className="text-xs font-medium text-gray-600">{c.titulo}</p>
                        <p className="mt-0.5 text-base font-semibold text-gray-800 tabular-nums">{c.valor}</p>
                        <p className="mt-0.5 text-[11px] leading-snug text-gray-500">{c.detalle}</p>
                    </div>
                ))}
            </div>

            <div className="mt-3 grid grid-cols-2 gap-3 md:grid-cols-4">
                <Dinero titulo="Cobrado" valor={datos.cobrado} detalle="Dinero que entró por ventas, órdenes y cuentas" />
                <Dinero titulo="Devuelto" valor={datos.devuelto} detalle="Dinero devuelto a clientes" negativo />
                <Dinero titulo="Revertido" valor={datos.revertido} detalle="Correcciones de caja (reversiones)" />
                <Dinero titulo="Neto en caja" valor={datos.neto} detalle="Cobrado − devuelto ± revertido" destacado />
            </div>

            {datos.por_medio.length > 0 && (
                <div className="mt-3">
                    <p className="mb-1 text-xs font-medium text-gray-600">Neto por medio de pago</p>
                    <ul className="flex flex-wrap gap-2">
                        {datos.por_medio.map((m) => (
                            <li key={m.medio || 'sin'} className="rounded-full bg-gray-100 px-3 py-1 text-xs text-gray-700">
                                {m.nombre}: <span className="font-semibold tabular-nums">{moneda(m.neto)}</span>
                            </li>
                        ))}
                    </ul>
                    {datos.sin_medio > 0 && (
                        <p className="mt-1 text-[11px] text-gray-500">
                            {datos.sin_medio} movimientos históricos sin medio informado (anteriores al registro estructurado): se muestran como «Sin
                            informar».
                        </p>
                    )}
                </div>
            )}
        </section>
    );
}

function Dinero({
    titulo,
    valor,
    detalle,
    negativo,
    destacado,
}: {
    titulo: string;
    valor: string;
    detalle: string;
    negativo?: boolean;
    destacado?: boolean;
}) {
    const cero = Number(valor) === 0;
    return (
        <div className={`rounded-xl border p-3 ${destacado ? 'border-brand-200 bg-brand-50' : 'border-gray-200 bg-white'}`}>
            <p className="text-xs font-medium text-gray-600">{titulo}</p>
            <p className={`mt-0.5 text-lg font-semibold tabular-nums ${destacado ? 'text-brand-700' : 'text-gray-800'}`}>
                {negativo && !cero ? '− ' : ''}
                {moneda(valor)}
            </p>
            <p className="mt-0.5 text-[11px] leading-snug text-gray-500">{detalle}</p>
        </div>
    );
}
