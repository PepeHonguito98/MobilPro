/** Recepción: recuadros y campos del formulario. */
import { ChevronDown } from 'lucide-react';
import type { ReactNode } from 'react';
import { inputClase } from '@/components/clientes/ui';
import { soloImporte } from '@/lib/importe';

export function Bloque({
    titulo,
    obligatorio = false,
    ayuda,
    plano = false,
    children,
}: {
    titulo: string;
    obligatorio?: boolean;
    ayuda?: string;
    /** P01c: dentro de «Opciones avanzadas», sin tarjeta propia. */
    plano?: boolean;
    children: ReactNode;
}) {
    return (
        <section className={plano ? '' : 'rounded-2xl border border-gray-200 bg-white px-4 py-3 sm:px-5 sm:py-4'}>
            <h3 className="mb-2 text-sm font-semibold text-gray-800">
                {titulo}
                {obligatorio && <span className="ml-1 text-red-500">*</span>}
                {ayuda && <span className="ml-2 text-xs font-normal text-gray-500">{ayuda}</span>}
            </h3>
            {children}
        </section>
    );
}

/** P01 v2: opciones secundarias plegadas dentro del mismo recuadro (con resumen de lo elegido). */
export function Desplegable({
    abierto,
    onToggle,
    titulo,
    resumen,
    conError = false,
    children,
}: {
    abierto: boolean;
    onToggle: () => void;
    titulo: string;
    resumen?: string;
    conError?: boolean;
    children: ReactNode;
}) {
    return (
        <div className={`mt-3 rounded-xl border ${conError ? 'border-red-300' : 'border-gray-200'} bg-gray-50/60`}>
            <button
                type="button"
                onClick={onToggle}
                aria-expanded={abierto}
                className="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left"
            >
                <span className="min-w-0">
                    <span className="block text-sm font-medium text-gray-700">{titulo}</span>
                    {!abierto && resumen && <span className="block truncate text-xs text-gray-500">{resumen}</span>}
                </span>
                <ChevronDown className={`size-4 shrink-0 text-gray-500 transition-transform ${abierto ? 'rotate-180' : ''}`} aria-hidden />
            </button>
            {abierto && <div className="border-t border-gray-200 px-3 py-3">{children}</div>}
        </div>
    );
}

export function Subtitulo({ children }: { children: ReactNode }) {
    return <h4 className="mb-2 text-xs font-semibold tracking-wide text-gray-500 uppercase">{children}</h4>;
}

export function Opcion({
    activo,
    onClick,
    children,
    chico = false,
    multiple = false,
}: {
    activo: boolean;
    onClick: () => void;
    children: ReactNode;
    chico?: boolean;
    multiple?: boolean;
}) {
    return (
        <button
            type="button"
            role={multiple ? 'checkbox' : 'radio'}
            aria-checked={activo}
            onClick={onClick}
            className={`rounded-lg border font-medium transition-colors ${chico ? 'h-9 min-w-12 px-3 text-sm' : 'h-10 px-3.5 text-sm'} ${
                activo
                    ? 'border-brand-500 bg-brand-500 text-white'
                    : 'border-gray-300 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50'
            }`}
        >
            {children}
        </button>
    );
}

export function Select({ valor, onChange, opciones }: { valor: string; onChange: (v: string) => void; opciones: { valor: string; texto: string }[] }) {
    return (
        <select value={valor} onChange={(e) => onChange(e.target.value)} className={inputClase}>
            {opciones.map((o) => (
                <option key={o.valor} value={o.valor}>
                    {o.texto}
                </option>
            ))}
        </select>
    );
}

export function Importe({ valor, onChange, error, etiqueta }: { valor: string; onChange: (v: string) => void; error?: string; etiqueta: string }) {
    return (
        <div className="w-40">
            <div className="relative">
                <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm text-gray-500">$</span>
                <input
                    value={valor}
                    onChange={(e) => onChange(soloImporte(e.target.value))}
                    inputMode="decimal"
                    placeholder="0"
                    aria-label={etiqueta}
                    aria-invalid={Boolean(error)}
                    className={`${inputClase} pl-7 ${error ? 'border-red-400' : ''}`}
                />
            </div>
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
        </div>
    );
}
