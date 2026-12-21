/**
 * Historial de ventas en Nueva venta: las últimas 30 ventas, con buscador, en un panel que no deja la venta en curso.
 * Cada venta se abre en otra pestaña. Sin el historial completo, el servidor devuelve solo las del día y las pendientes.
 */
import { History, Search } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Modal, botonSecundario, inputClase } from '@/components/clientes/ui';
import { useBusqueda } from '@/lib/busqueda';
import { moneda } from '@/types/clientes';
import { CLASE_VENTA } from '@/types/operaciones';
import type { VentaFila } from '@/types/operaciones';

export default function HistorialVentas() {
    const [abierto, setAbierto] = useState(false);
    const [texto, setTexto] = useState('');
    const termino = texto.trim();
    const { resultados, buscando, buscado } = useBusqueda<VentaFila>(
        abierto ? route('panel.ventas.historial', termino.length >= 2 ? { buscar: termino } : {}) : null,
    );

    return (
        <>
            <button type="button" onClick={() => setAbierto(true)} className={`${botonSecundario} inline-flex items-center gap-1.5`}>
                <History className="size-4" aria-hidden />
                Historial de ventas
            </button>
            <Modal abierto={abierto} titulo="Historial de ventas" onClose={() => setAbierto(false)}>
                <div className="relative">
                    <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-gray-400" aria-hidden />
                    <input
                        type="search"
                        value={texto}
                        onChange={(e) => setTexto(e.target.value)}
                        placeholder="Número (VT-000007), cliente o producto…"
                        aria-label="Buscar en el historial de ventas"
                        className={`${inputClase} pl-9`}
                    />
                </div>
                <p className="mt-2 text-xs text-gray-500">Las últimas 30 ventas. Cada una se abre en otra pestaña, sin perder esta venta.</p>
                {buscando && <p className="mt-2 text-xs text-gray-500">Buscando…</p>}
                {!buscando && buscado && resultados.length === 0 && <p className="mt-2 text-sm text-gray-500">No hay ventas para mostrar.</p>}
                {resultados.length > 0 && (
                    <ul className="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {resultados.map((v) => (
                            <li key={v.id}>
                                <a
                                    href={route('panel.ventas.show', v.id)}
                                    target="_blank"
                                    rel="noopener"
                                    className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm hover:bg-gray-50"
                                >
                                    <span className="min-w-0">
                                        <span className="font-mono font-semibold text-brand-700">{v.numero}</span>
                                        <span className="text-gray-600">
                                            {' '}
                                            · {v.fecha} · {v.cliente?.nombre ?? 'Consumidor final'}
                                        </span>
                                        {v.resumen && <span className="block truncate text-xs text-gray-500">{v.resumen}</span>}
                                    </span>
                                    <span className="flex items-center gap-2">
                                        <span className={`rounded px-1.5 py-0.5 text-[11px] font-medium ${CLASE_VENTA[v.estado] ?? ''}`}>{v.estado_texto}</span>
                                        <span className="font-semibold tabular-nums">{moneda(v.total)}</span>
                                    </span>
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
            </Modal>
        </>
    );
}
