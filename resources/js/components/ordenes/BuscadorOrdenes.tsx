/**
 * Campo de búsqueda de órdenes, siempre a la vista: el mismo en el listado (/panel/ordenes) y en
 * el tablero. Solo dibuja el campo; la búsqueda es siempre la del listado (OrdenReparacion::buscar).
 * Arriba se elige dónde buscar: en todo (por defecto), por cliente, por número de orden o por equipo.
 */
import { Search, X } from 'lucide-react';
import { useId, useRef } from 'react';
import { botonPrimario } from '@/components/clientes/ui';

export type CampoBusqueda = 'todo' | 'cliente' | 'orden' | 'equipo';

/** Dónde buscar, con su texto de ayuda y el ejemplo del campo. */
export const CAMPOS_BUSQUEDA: { valor: CampoBusqueda; texto: string; ayuda: string; ejemplo: string }[] = [
    { valor: 'todo', texto: 'Todo', ayuda: 'Por número, cliente, teléfono, modelo, IMEI o serie.', ejemplo: 'Buscar…' },
    { valor: 'cliente', texto: 'Cliente', ayuda: 'Por nombre, apellido, teléfono o documento del cliente.', ejemplo: 'Nombre, teléfono o DNI' },
    { valor: 'orden', texto: 'N.º de orden', ayuda: 'Por número de orden: alcanza con los últimos números.', ejemplo: 'Ej.: 123 u OR-F-000123' },
    { valor: 'equipo', texto: 'Equipo', ayuda: 'Por marca y modelo, IMEI, serie o código técnico.', ejemplo: 'Modelo, IMEI o serie' },
];

type Props = {
    valor: string;
    campo: CampoBusqueda;
    onCampo: (campo: CampoBusqueda) => void;
    onCambiar: (valor: string) => void;
    /** Enter o botón «Buscar». */
    onBuscar: () => void;
    /** En el listado, al vaciarlo se vuelve a ver todo. */
    onLimpiar?: () => void;
};

export default function BuscadorOrdenes({ valor, campo: dondeBuscar, onCampo, onCambiar, onBuscar, onLimpiar }: Props) {
    const id = useId();
    const elegido = CAMPOS_BUSQUEDA.find((c) => c.valor === dondeBuscar) ?? CAMPOS_BUSQUEDA[0];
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
            <div role="group" aria-label="Dónde buscar" className="mb-2 flex flex-wrap gap-1.5">
                {CAMPOS_BUSQUEDA.map((c) => (
                    <button
                        key={c.valor}
                        type="button"
                        aria-pressed={c.valor === elegido.valor}
                        onClick={() => {
                            onCampo(c.valor);
                            campo.current?.focus();
                        }}
                        className={`min-h-10 rounded-full border px-3.5 text-sm font-medium transition ${
                            c.valor === elegido.valor
                                ? 'border-brand-500 bg-brand-500 text-white'
                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                        }`}
                    >
                        {c.texto}
                    </button>
                ))}
            </div>
            <div className="flex gap-2">
                <div className="relative min-w-0 flex-1">
                    <Search className="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-gray-400" aria-hidden />
                    <input
                        ref={campo}
                        id={id}
                        type="text"
                        value={valor}
                        onChange={(e) => onCambiar(e.target.value)}
                        placeholder={elegido.ejemplo}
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
                {elegido.ayuda} Incluye entregadas y abandonadas.
            </p>
        </form>
    );
}
