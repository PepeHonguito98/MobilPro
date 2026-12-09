/** Piezas comunes de la ficha de una orden. */
import type { ReactNode } from 'react';
import { inputClase } from '@/components/clientes/ui';

export function Tarjeta({ id, titulo, acciones, children }: { id: string; titulo: string; acciones?: ReactNode; children: ReactNode }) {
    return (
        <section id={id} className="scroll-mt-24 rounded-2xl border border-gray-200 bg-white">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 px-5 py-3 md:px-6">
                <h3 className="text-base font-semibold text-gray-800">{titulo}</h3>
                {acciones && <div className="flex flex-wrap gap-2">{acciones}</div>}
            </div>
            <div className="px-5 py-4 md:px-6">{children}</div>
        </section>
    );
}

export function Dato({ label, children }: { label: string; children: ReactNode }) {
    if (children === null || children === undefined || children === '') {
        return null;
    }
    return (
        <div>
            <dt className="text-xs font-medium text-gray-500">{label}</dt>
            <dd className="text-sm whitespace-pre-line text-gray-800">{children}</dd>
        </div>
    );
}

export const areaClase = `${inputClase} h-auto py-2`;

export function Select({
    valor,
    onChange,
    opciones,
    etiqueta,
}: {
    valor: string;
    onChange: (v: string) => void;
    opciones: { valor: string; texto: string }[];
    etiqueta?: string;
}) {
    return (
        <select value={valor} onChange={(e) => onChange(e.target.value)} aria-label={etiqueta} className={inputClase}>
            {opciones.map((o) => (
                <option key={o.valor} value={o.valor}>
                    {o.texto}
                </option>
            ))}
        </select>
    );
}

/** Error general de una acción (el primero que mande Laravel). */
export function ErroresForm({ errores }: { errores: Record<string, string | undefined> }) {
    // P01c: la lista de requisitos la muestra components/Requisitos.tsx, no cada formulario.
    const lista = Object.values(errores).filter((e): e is string => Boolean(e) && !String(e).startsWith('{"accion"'));
    if (lista.length === 0) {
        return null;
    }
    return (
        <div role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
            {lista.slice(0, 3).map((e, i) => (
                <p key={i}>{e}</p>
            ))}
        </div>
    );
}
