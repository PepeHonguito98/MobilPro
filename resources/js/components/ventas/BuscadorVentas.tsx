/**
 * Buscador de ventas: busca mientras se escribe (número, cliente o producto) y lleva a la venta para revisarla,
 * cobrarla, devolver o anular. Sin el historial completo, el servidor solo devuelve las que el usuario puede abrir.
 */
import { Link } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import { moneda } from '@/types/clientes';
import { CLASE_VENTA } from '@/types/operaciones';
import type { VentaFila } from '@/types/operaciones';

export default function BuscadorVentas() {
    const [texto, setTexto] = useState('');
    const [resultados, setResultados] = useState<(VentaFila & { eliminada?: boolean })[]>([]);
    const [buscando, setBuscando] = useState(false);
    const [buscado, setBuscado] = useState(false);

    useEffect(() => {
        const termino = texto.trim();
        if (termino.length < 2) {
            setResultados([]);
            setBuscado(false);
            return;
        }
        const control = new AbortController();
        const t = setTimeout(async () => {
            setBuscando(true);
            try {
                const r = await fetch(route('panel.buscar.ventas', { q: termino }), { headers: { Accept: 'application/json' }, signal: control.signal });
                setResultados(r.ok ? await r.json() : []);
                setBuscado(true);
            } catch {
                // cancelada por una tecla nueva
            } finally {
                setBuscando(false);
            }
        }, 300);
        return () => {
            clearTimeout(t);
            control.abort();
        };
    }, [texto]);

    return (
        <section aria-labelledby="buscar-ventas" className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
            <h2 id="buscar-ventas" className="mb-2 text-sm font-semibold text-gray-800">
                Buscar una venta
            </h2>
            <div className="relative">
                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-gray-400" aria-hidden />
                <input
                    type="search"
                    value={texto}
                    onChange={(e) => setTexto(e.target.value)}
                    placeholder="Número (VT-000007), cliente o producto…"
                    aria-label="Buscar una venta por número, cliente o producto"
                    className={`${inputClase} pl-9`}
                />
            </div>
            {buscando && <p className="mt-2 text-xs text-gray-500">Buscando…</p>}
            {!buscando && buscado && resultados.length === 0 && <p className="mt-2 text-xs text-gray-500">No se encontraron ventas.</p>}
            {resultados.length > 0 && (
                <ul className="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                    {resultados.map((v) => (
                        <li key={v.id}>
                            <Link
                                href={v.eliminada ? route('panel.avatar.show', { modulo: 'venta', id: v.id }) : route('panel.ventas.show', v.id)}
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
                                    {v.eliminada && (
                                        <span className="rounded bg-fuchsia-50 px-1.5 py-0.5 text-[11px] font-medium text-fuchsia-700">En la papelera</span>
                                    )}
                                    <span className={`rounded px-1.5 py-0.5 text-[11px] font-medium ${CLASE_VENTA[v.estado] ?? ''}`}>{v.estado_texto}</span>
                                    <span className="font-semibold tabular-nums">{moneda(v.total)}</span>
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
