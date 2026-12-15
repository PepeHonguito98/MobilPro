/**
 * Celda del «Modo edición» del inventario (como una planilla): doble clic abre el campo; Enter o salir de la celda
 * guarda al instante; Esc cancela; Tab guarda y pasa a la misma columna de la fila siguiente.
 */
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { enviarJson } from '@/lib/http';
import type { ValoresArticulo } from '@/types/inventario';

type Props = {
    articuloId: number;
    campo: 'precio' | 'costo';
    /** Valor inicial del campo (sin formato, «15000.00»). */
    valor: string | null;
    /** Moneda en que se escribe (solo informativa: «USDT» o «ARS»). */
    moneda: string;
    editando: boolean;
    onAbrir: () => void;
    /** siguiente = pasar a la fila de abajo (Tab). */
    onCerrar: (siguiente: boolean) => void;
    onGuardado: (valores: ValoresArticulo) => void;
    /** Dirección donde se guarda (por defecto, la del artículo del inventario; Equipos pasa la suya). */
    url?: string;
    children: ReactNode;
};

const aTexto = (v: string | null) => (v === null ? '' : v.replace('.', ','));

export default function CeldaEditable({ articuloId, campo, valor, moneda, editando, onAbrir, onCerrar, onGuardado, url, children }: Props) {
    const [texto, setTexto] = useState(aTexto(valor));
    const [estado, setEstado] = useState<'normal' | 'guardando' | 'ok' | 'error'>('normal');
    const [error, setError] = useState<string | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const cerrando = useRef(false);

    useEffect(() => {
        if (editando) {
            setTexto(aTexto(valor));
            setError(null);
            cerrando.current = false;
            requestAnimationFrame(() => input.current?.select());
        }
    }, [editando, valor]);

    const guardar = async (siguiente: boolean) => {
        if (cerrando.current) {
            return;
        }
        cerrando.current = true;
        if (texto.trim() === aTexto(valor) || texto.trim() === '') {
            onCerrar(siguiente);
            return;
        }
        setEstado('guardando');
        const r = await enviarJson<ValoresArticulo & { errors?: Record<string, string[]> }>(
            url ?? route('panel.inventario.valores', articuloId),
            'PATCH',
            { campo, valor: texto.trim() },
        );
        if (r.ok) {
            onGuardado(r.datos);
            setEstado('ok');
            setTimeout(() => setEstado('normal'), 900);
            onCerrar(siguiente);
            return;
        }
        cerrando.current = false;
        setEstado('error');
        setError(r.datos.errors?.valor?.[0] ?? r.datos.message ?? 'No se pudo guardar.');
        input.current?.focus();
    };

    if (editando) {
        return (
            <div className="relative">
                <input
                    ref={input}
                    value={texto}
                    inputMode="decimal"
                    aria-label={`${campo === 'precio' ? 'Precio de venta' : 'Costo'} en ${moneda}`}
                    onChange={(e) => {
                        setTexto(e.target.value.replace(/[^\d.,]/g, ''));
                        setError(null);
                    }}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === 'Tab') {
                            e.preventDefault();
                            void guardar(e.key === 'Tab');
                        } else if (e.key === 'Escape') {
                            e.preventDefault();
                            cerrando.current = true;
                            onCerrar(false);
                        }
                    }}
                    onBlur={() => void guardar(false)}
                    disabled={estado === 'guardando'}
                    className={`w-full rounded border bg-white px-2 py-1 text-right text-sm tabular-nums focus:outline-none ${error ? 'border-red-500 ring-2 ring-red-200' : 'border-brand-500 ring-2 ring-brand-200'}`}
                />
                <span className="pointer-events-none absolute top-1/2 left-2 -translate-y-1/2 text-[10px] text-gray-400">{moneda}</span>
                {error && <span className="absolute top-full right-0 z-20 mt-1 w-48 rounded bg-red-600 px-2 py-1 text-left text-xs text-white shadow">{error}</span>}
            </div>
        );
    }

    return (
        <div
            role="button"
            tabIndex={0}
            title="Doble clic para cambiar"
            onDoubleClick={onAbrir}
            onKeyDown={(e) => {
                if (e.key === 'Enter' || e.key === 'F2') {
                    e.preventDefault();
                    onAbrir();
                }
            }}
            className={`-mx-1 cursor-cell rounded px-1 transition-colors outline-dashed outline-1 outline-gray-300 hover:bg-brand-50 focus:outline-brand-500 ${estado === 'ok' ? 'bg-green-100' : ''} ${estado === 'guardando' ? 'opacity-50' : ''}`}
        >
            {children}
        </div>
    );
}
