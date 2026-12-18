/**
 * Celda «Stock» del Modo edición con un recuento abierto (como una planilla, en la computadora o en el celular).
 *
 * - Fila roja (sin contar): un toque o Enter abre el campo; se escribe cuántas unidades hay. Enter o Tab guarda y pasa
 *   a la fila roja siguiente; Esc cancela; vacío no guarda. El botón ✓ «Está bien» cuenta con el stock que ya tenía.
 * - Laravel ajusta el stock si hay diferencia (movimiento «recuento») y guarda quién contó y cuándo.
 * - Fila verde (contada): stock, diferencia y «✓ 18/12 14:30 · Juan». No se vuelve a contar.
 */
import { Check } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { enviarJson } from '@/lib/http';
import type { InfoRecuento } from '@/types/inventario';

export type ResultadoConteo = {
    stock: number;
    diferencia: number;
    info: InfoRecuento | null;
};

type Props = {
    recuentoId: number;
    articuloId: number;
    nombre: string;
    stock: number;
    contado: InfoRecuento | null;
    editando: boolean;
    onAbrir: () => void;
    /** siguiente = pasar a la fila roja de abajo (Enter o Tab). */
    onCerrar: (siguiente: boolean) => void;
    onContado: (r: ResultadoConteo) => void;
    /** Otro ya lo contó: se recarga la página para ver el dato. */
    onDesactualizado: () => void;
};

const conSigno = (n: number) => (n > 0 ? `+${n}` : `${n}`.replace('-', '−'));

export default function CeldaConteo({
    recuentoId,
    articuloId,
    nombre,
    stock,
    contado,
    editando,
    onAbrir,
    onCerrar,
    onContado,
    onDesactualizado,
}: Props) {
    const [texto, setTexto] = useState('');
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const cerrando = useRef(false);

    useEffect(() => {
        if (editando) {
            setTexto('');
            setError(null);
            cerrando.current = false;
            requestAnimationFrame(() => input.current?.focus());
        }
    }, [editando]);

    const contar = async (cantidad: number, siguiente: boolean) => {
        setGuardando(true);
        const r = await enviarJson<
            ResultadoConteo & { errors?: Record<string, string[]> }
        >(route('panel.inventario.recuentos.contar', recuentoId), 'POST', {
            articulo_id: articuloId,
            cantidad,
        });
        setGuardando(false);
        if (r.ok) {
            onContado(r.datos);
            onCerrar(siguiente);
            return;
        }
        const mensaje =
            r.datos.errors?.cantidad?.[0] ??
            r.datos.message ??
            'No se pudo guardar.';
        cerrando.current = false;
        setError(mensaje);
        if (mensaje.includes('ya se contó')) {
            onDesactualizado();
        }
    };

    const guardar = (siguiente: boolean) => {
        if (cerrando.current) {
            return;
        }
        cerrando.current = true;
        if (texto.trim() === '') {
            onCerrar(false);
            return;
        }
        void contar(Number(texto), siguiente);
    };

    if (contado) {
        return (
            <div className="text-right">
                <span className="font-semibold text-gray-900">{stock}</span>
                {contado.diferencia !== 0 && (
                    <span
                        className={`ml-1.5 rounded px-1 text-[11px] font-semibold ${contado.diferencia > 0 ? 'bg-blue-100 text-blue-700' : 'bg-amber-100 text-amber-800'}`}
                    >
                        {conSigno(contado.diferencia)}
                    </span>
                )}
                <span className="block text-[11px] whitespace-nowrap text-green-700">
                    ✓ {contado.fecha}
                    {contado.usuario ? ` · ${contado.usuario}` : ''}
                </span>
            </div>
        );
    }

    if (editando) {
        return (
            <div className="relative">
                <input
                    ref={input}
                    value={texto}
                    type="text"
                    inputMode="numeric"
                    enterKeyHint="next"
                    placeholder="¿Cuántos?"
                    aria-label={`Cantidad contada de ${nombre}`}
                    onChange={(e) => {
                        setTexto(e.target.value.replace(/\D/g, '').slice(0, 6));
                        setError(null);
                    }}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === 'Tab') {
                            e.preventDefault();
                            guardar(true);
                        } else if (e.key === 'Escape') {
                            e.preventDefault();
                            cerrando.current = true;
                            onCerrar(false);
                        }
                    }}
                    onBlur={() => guardar(false)}
                    disabled={guardando}
                    className={`w-20 rounded border bg-white px-2 py-1 text-right text-sm tabular-nums focus:outline-none ${error ? 'border-red-500 ring-2 ring-red-200' : 'border-brand-500 ring-2 ring-brand-200'}`}
                />
                {error && (
                    <span className="absolute top-full right-0 z-20 mt-1 w-56 rounded bg-red-600 px-2 py-1 text-left text-xs whitespace-normal text-white shadow">
                        {error}
                    </span>
                )}
            </div>
        );
    }

    return (
        <div className="relative flex items-center justify-end gap-2">
            <button
                type="button"
                onClick={onAbrir}
                title="Tocá para escribir cuántos hay"
                aria-label={`Contar ${nombre} (stock ${stock})`}
                className="min-w-10 cursor-cell rounded px-1.5 py-0.5 text-right font-semibold text-red-700 tabular-nums outline-1 outline-red-300 outline-dashed hover:bg-red-100 focus:outline-red-600"
            >
                {stock}
            </button>
            <button
                type="button"
                onClick={() => void contar(stock, false)}
                disabled={guardando}
                title={`Está bien: hay ${stock}`}
                aria-label={`Está bien: hay ${stock} de ${nombre}`}
                className="rounded-full border border-green-300 bg-white p-1 text-green-700 hover:bg-green-50 disabled:opacity-50"
            >
                <Check className="size-3.5" aria-hidden="true" />
            </button>
            {error && (
                <span className="absolute z-20 mt-14 w-56 rounded bg-red-600 px-2 py-1 text-left text-xs whitespace-normal text-white shadow">
                    {error}
                </span>
            )}
        </div>
    );
}
