/**
 * Buscador de productos (módulos y equipos) para el punto de venta y los repuestos de
 * una orden. Muestra precio y stock actuales; los sin stock no se pueden elegir.
 */
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import { moneda } from '@/types/clientes';
import type { ProductoOpcion } from '@/types/operaciones';

type Props = {
    onElegir: (p: ProductoOpcion) => void;
    tipo?: 'articulo' | 'equipo';
    /** Complemento P01: solo artículos de esa categoría del inventario (modulo, glass, bateria, subplaca, tapa). */
    categoria?: string;
    placeholder?: string;
    /** Etapa 19D: en una compra a proveedor se eligen también ítems sin stock. */
    permitirSinStock?: boolean;
};

export default function BuscadorProducto({
    onElegir,
    tipo,
    categoria,
    placeholder = 'Buscar módulo o equipo por modelo o código…',
    permitirSinStock = false,
}: Props) {
    const [texto, setTexto] = useState('');
    const [resultados, setResultados] = useState<ProductoOpcion[]>([]);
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
                const params: Record<string, string> = { q: termino };
                if (tipo) {
                    params.tipo = tipo;
                }
                if (categoria) {
                    params.categoria = categoria;
                }
                const r = await fetch(route('panel.buscar.productos', params), { headers: { Accept: 'application/json' }, signal: control.signal });
                setResultados(r.ok ? await r.json() : []);
                setBuscado(true);
            } catch {
                // cancelada
            } finally {
                setBuscando(false);
            }
        }, 300);
        return () => {
            clearTimeout(t);
            control.abort();
        };
    }, [texto, tipo, categoria]);

    return (
        <div>
            <input
                type="search"
                value={texto}
                onChange={(e) => setTexto(e.target.value)}
                placeholder={placeholder}
                aria-label="Buscar producto"
                className={inputClase}
            />
            {buscando && <p className="mt-2 text-xs text-gray-500">Buscando…</p>}
            {resultados.length > 0 && (
                <ul className="mt-2 max-h-72 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                    {resultados.map((p) => (
                        <li key={p.clave}>
                            <button
                                type="button"
                                disabled={!p.disponible && !permitirSinStock}
                                onClick={() => {
                                    onElegir(p);
                                    setTexto('');
                                }}
                                className="flex w-full items-start justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-gray-50 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:opacity-70"
                            >
                                <span className="min-w-0">
                                    <span className="mr-1.5 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-medium text-gray-600 uppercase">
                                        {p.categoria ?? (p.tipo === 'equipo' ? 'Equipo' : 'Módulo')}
                                    </span>
                                    <span className="font-medium text-gray-800">{p.nombre}</span>
                                    {p.detalle && <span className="block text-xs text-gray-500">{p.detalle}</span>}
                                    {p.aviso && !permitirSinStock && <span className="block text-xs font-medium text-amber-700">⚠ {p.aviso}</span>}
                                </span>
                                <span className="shrink-0 text-right text-xs">
                                    {p.ver_precio && (
                                        <span className="block font-semibold text-gray-800">{p.precio ? moneda(p.precio) : 'Precio a definir'}</span>
                                    )}
                                    <span className="block text-gray-500">Stock: {p.stock ?? 'sin cargar'}</span>
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {buscado && !buscando && resultados.length === 0 && (
                <p className="mt-2 text-sm text-gray-600">No se encontraron productos con «{texto.trim()}».</p>
            )}
        </div>
    );
}
