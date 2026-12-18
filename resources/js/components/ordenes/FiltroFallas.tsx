/**
 * Botón «Fallas y trabajos» con casillas, el mismo en Órdenes y en el Taller. Se muestran las órdenes que tengan alguna
 * de las marcadas (lo resuelve Laravel: App\Support\Ordenes\FiltroFallas). Va dentro de una fila `flex flex-wrap`: el
 * panel ocupa el renglón siguiente, completo, y así entra también en el celular.
 */
import { ChevronDown, ListChecks, X } from 'lucide-react';
import { useId, useState } from 'react';

/** Números separados por coma, como van en la dirección ('' = nada marcado). */
export type FallasElegidas = { fallas: string; trabajos: string };

type Opcion = { valor: string; texto: string };

export type OpcionesFallas = { fallas: Opcion[]; trabajos: Opcion[] };

/** Trabajos primero, de lo más simple a lo más complejo (el orden de Ajustes → Tipos de trabajo); las fallas, abajo. */
const GRUPOS: [keyof FallasElegidas, string][] = [
    ['trabajos', 'Trabajos (de lo más simple a lo más complejo)'],
    ['fallas', 'Fallas'],
];

const partes = (valor: string) => (valor === '' ? [] : valor.split(','));

const alternar = (valor: string, id: string) => {
    const lista = partes(valor);
    return (lista.includes(id) ? lista.filter((v) => v !== id) : [...lista, id]).join(',');
};

/** Las marcadas con su nombre y lo que queda al quitar cada una (para mostrarlas fuera del panel). */
export function fallasMarcadas(elegidas: FallasElegidas, opciones: OpcionesFallas): { clave: string; texto: string; sin: Partial<FallasElegidas> }[] {
    return GRUPOS.flatMap(([grupo]) =>
        opciones[grupo]
            .filter((o) => partes(elegidas[grupo]).includes(o.valor))
            .map((o) => ({ clave: `${grupo}-${o.valor}`, texto: o.texto, sin: { [grupo]: alternar(elegidas[grupo], o.valor) } })),
    );
}

export default function FiltroFallas({
    elegidas,
    opciones,
    onCambiar,
}: {
    elegidas: FallasElegidas;
    opciones: OpcionesFallas;
    onCambiar: (nuevas: FallasElegidas) => void;
}) {
    const id = useId();
    const [abierto, setAbierto] = useState(false);
    // Copia propia: al marcar varias seguidas no hay que esperar la respuesta de cada una.
    const [actual, setActual] = useState<FallasElegidas>({ fallas: elegidas.fallas, trabajos: elegidas.trabajos });
    const recibido = `${elegidas.fallas}|${elegidas.trabajos}`;
    const [anterior, setAnterior] = useState(recibido);
    if (recibido !== anterior) {
        setAnterior(recibido);
        setActual({ fallas: elegidas.fallas, trabajos: elegidas.trabajos });
    }
    const cantidad = partes(actual.fallas).length + partes(actual.trabajos).length;
    const cambiar = (nuevas: FallasElegidas) => {
        setActual(nuevas);
        onCambiar(nuevas);
    };

    return (
        <>
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                aria-expanded={abierto}
                aria-controls={id}
                className={`inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border px-3 text-sm font-medium shadow-theme-xs transition-colors ${
                    cantidad > 0
                        ? 'border-brand-300 bg-brand-50 text-brand-700 hover:bg-brand-100'
                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                }`}
            >
                <ListChecks className="size-4" aria-hidden />
                Fallas y trabajos
                {cantidad > 0 && (
                    <span
                        className="rounded-full bg-brand-500 px-1.5 text-[11px] leading-5 font-semibold text-white"
                        aria-label={cantidad === 1 ? '1 marcada' : `${cantidad} marcadas`}
                    >
                        {cantidad}
                    </span>
                )}
                <ChevronDown className={`size-4 transition-transform duration-200 ${abierto ? 'rotate-180' : ''}`} aria-hidden />
            </button>
            {cantidad > 0 && (
                <button
                    type="button"
                    onClick={() => cambiar({ fallas: '', trabajos: '' })}
                    className="inline-flex h-10 shrink-0 items-center gap-1 rounded-lg px-2 text-sm text-gray-500 hover:bg-gray-100 hover:text-gray-700"
                >
                    <X className="size-4" aria-hidden />
                    Quitar fallas
                </button>
            )}
            <div id={id} hidden={!abierto} className="basis-full rounded-xl border border-gray-200 bg-gray-50/70 p-3 sm:p-4">
                <p className="mb-3 text-xs text-gray-500">Se muestran las órdenes que tengan alguna de las marcadas.</p>
                <div className="custom-scrollbar max-h-72 space-y-4 overflow-y-auto">
                    {GRUPOS.filter(([grupo]) => opciones[grupo].length > 0).map(([grupo, titulo]) => (
                        <fieldset key={grupo}>
                            <legend className="mb-1 text-sm font-semibold text-gray-800">{titulo}</legend>
                            <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                                {opciones[grupo].map((o) => (
                                    <label key={o.valor} className="flex min-h-9 cursor-pointer items-center gap-2.5 text-sm text-gray-700">
                                        <input
                                            type="checkbox"
                                            checked={partes(actual[grupo]).includes(o.valor)}
                                            onChange={() => cambiar({ ...actual, [grupo]: alternar(actual[grupo], o.valor) })}
                                            className="accent-brand-500 size-4 shrink-0"
                                        />
                                        {o.texto}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    ))}
                </div>
            </div>
        </>
    );
}
