/**
 * Campo de búsqueda de órdenes, siempre a la vista: el mismo en el listado (/panel/ordenes) y en
 * el tablero. Solo dibuja el campo; la búsqueda es siempre la del listado (OrdenReparacion::buscar).
 */
import { Search, X } from 'lucide-react';
import { useId, useRef } from 'react';
import { botonPrimario } from '@/components/clientes/ui';

type Props = {
    valor: string;
    onCambiar: (valor: string) => void;
    /** Enter o botón «Buscar». */
    onBuscar: () => void;
    /** En el listado, al vaciarlo se vuelve a ver todo. */
    onLimpiar?: () => void;
};

export default function BuscadorOrdenes({ valor, onCambiar, onBuscar, onLimpiar }: Props) {
    const id = useId();
    const campo = useRef<HTMLInputElement>(null);

    return (
        <form
            role="search"
            onSubmit={(e) => {
                e.preventDefault();
                campo.current?.blur(); // en el celular cierra el teclado y deja ver los resultados
                onBuscar();
            }}
            className="mb-4 rounded-2xl border border-gray-200 bg-white p-3 sm:p-4"
        >
            <label htmlFor={id} className="mb-1.5 block text-sm font-semibold text-gray-800">
                Buscar una orden
            </label>
            <div className="flex gap-2">
                <div className="relative min-w-0 flex-1">
                    <Search className="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-gray-400" aria-hidden />
                    <input
                        ref={campo}
                        id={id}
                        type="text"
                        value={valor}
                        onChange={(e) => onCambiar(e.target.value)}
                        placeholder="Buscar…"
                        aria-describedby={`${id}-ayuda`}
                        enterKeyHint="search"
                        autoComplete="off"
                        autoCapitalize="none"
                        spellCheck={false}
                        className="h-12 w-full rounded-lg border border-gray-300 bg-white pr-11 pl-10 text-base text-gray-800 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none"
                    />
                    {valor !== '' && (
                        <button
                            type="button"
                            onClick={() => {
                                onCambiar('');
                                onLimpiar?.();
                                campo.current?.focus();
                            }}
                            aria-label="Borrar la búsqueda"
                            className="absolute top-0 right-0 flex size-12 items-center justify-center text-gray-400 hover:text-gray-600"
                        >
                            <X className="size-5" aria-hidden />
                        </button>
                    )}
                </div>
                <button type="submit" className={`${botonPrimario} h-12 shrink-0`}>
                    Buscar
                </button>
            </div>
            <p id={`${id}-ayuda`} className={`mt-1.5 text-xs text-gray-500 ${valor !== '' ? 'max-sm:sr-only' : ''}`}>
                Por número, cliente, teléfono, modelo, IMEI o serie. Incluye entregadas y abandonadas.
            </p>
        </form>
    );
}
