import { useState } from 'react';
import { botonSecundario, inputClase } from '@/components/clientes/ui';
import { useBusquedaDispositivos } from '@/components/inventario/catalogo';
import type { DispositivoOpcion } from '@/types/inventario';
import { marcaEnModelo, nombreEquipo } from '@/lib/nombreEquipo';

/**
 * Modelo del catálogo (sin alta: si no está, se usa «no está en el catálogo»).
 *
 * Etapa 15: con `detalle` muestra la variante 4G/5G (solo la que respalda el catálogo) y el
 * código técnico que coincidió (buscar «SM-A175F» encuentra el Galaxy A17 4G). Con `tipo`
 * solo ofrece modelos de ese tipo (celular, tablet, reloj…).
 */
export default function SelectorDispositivo({
    valor,
    onChange,
    error,
    tipo,
    detalle = false,
    autoFocus = false,
}: {
    valor: DispositivoOpcion | null;
    onChange: (d: DispositivoOpcion | null) => void;
    error?: string;
    tipo?: string;
    detalle?: boolean;
    autoFocus?: boolean;
}) {
    const [texto, setTexto] = useState('');
    const { resultados, buscando, buscado } = useBusquedaDispositivos(texto, null, { tipo, detalle });

    if (valor) {
        return (
            <div className="flex items-center justify-between gap-3 rounded-xl border border-brand-200 bg-brand-50/40 p-3">
                <div className="min-w-0 text-sm">
                    <p className="font-semibold text-gray-800">
                        {nombreEquipo(valor.marca, valor.etiqueta ?? valor.modelo)}
                        {detalle && <Variante variante={valor.variante} />}
                    </p>
                    {valor.codigo && <p className="text-xs text-gray-500">Código técnico: {valor.codigo}</p>}
                </div>
                <button type="button" onClick={() => onChange(null)} className={botonSecundario}>
                    Cambiar
                </button>
            </div>
        );
    }

    return (
        <div>
            <input
                type="search"
                value={texto}
                onChange={(e) => setTexto(e.target.value)}
                placeholder="Buscar modelo o código (ej.: A13, SM-A135F, iPhone 11)…"
                aria-label="Buscar modelo"
                autoFocus={autoFocus}
                className={inputClase}
            />
            {buscando && <p className="mt-2 text-xs text-gray-500">Buscando…</p>}
            {resultados.length > 0 && (
                <ul className="mt-2 max-h-64 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                    {resultados.map((d) => (
                        <li key={d.id}>
                            <button
                                type="button"
                                onClick={() => {
                                    onChange(d);
                                    setTexto('');
                                }}
                                className="w-full px-3 py-2 text-left text-sm hover:bg-gray-50"
                            >
                                {!marcaEnModelo(d.marca, d.etiqueta ?? d.modelo) && <span className="text-gray-500">{d.marca} </span>}
                                <span className="font-medium text-gray-800">{d.etiqueta ?? d.modelo}</span>
                                {detalle && d.variante && <Variante variante={d.variante} />}
                                {d.codigo && <span className="ml-2 font-mono text-xs text-gray-500">{d.codigo}</span>}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {buscado && !buscando && resultados.length === 0 && (
                <p className="mt-2 text-sm text-gray-600">
                    {tipo ? 'No hay modelos de ese tipo con ese nombre o código.' : 'No está en el catálogo.'}
                </p>
            )}
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
        </div>
    );
}

/** 4G/5G confirmado por el catálogo; si no se puede saber, se dice (nunca se adivina). */
function Variante({ variante }: { variante?: string | null }) {
    return variante ? (
        <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 align-middle text-[11px] font-semibold text-gray-700">{variante}</span>
    ) : (
        <span className="ml-2 align-middle text-[11px] font-normal text-gray-500">(4G/5G sin confirmar en el catálogo)</span>
    );
}
