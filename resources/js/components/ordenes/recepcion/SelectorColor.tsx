/** Recepción: color del equipo. */
import { useState } from 'react';
import { inputClase } from '@/components/clientes/ui';
import { Subtitulo } from '@/components/ordenes/recepcion/piezas';

export function Color({
    colores,
    valor,
    onChange,
    error,
}: {
    colores: { nombre: string; hex: string }[];
    valor: string;
    onChange: (v: string) => void;
    error?: string;
}) {
    const conocido = colores.some((c) => c.nombre === valor);
    const [otro, setOtro] = useState(valor !== '' && !conocido);
    return (
        <div>
            <Subtitulo>Color</Subtitulo>
            <div role="radiogroup" aria-label="Color" className="flex flex-wrap gap-2">
                {colores.map((c) => {
                    const activo = valor === c.nombre;
                    return (
                        <button
                            key={c.nombre}
                            type="button"
                            role="radio"
                            aria-checked={activo}
                            onClick={() => {
                                setOtro(false);
                                onChange(activo ? '' : c.nombre);
                            }}
                            className={`inline-flex items-center gap-1.5 rounded-full border py-1 pr-3 pl-1 text-xs font-medium ${
                                activo ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                            }`}
                        >
                            <span className="size-5 rounded-full border border-gray-300" style={{ backgroundColor: c.hex }} aria-hidden />
                            {c.nombre}
                        </button>
                    );
                })}
                <button
                    type="button"
                    role="radio"
                    aria-checked={otro}
                    onClick={() => {
                        setOtro(true);
                        if (conocido) {
                            onChange('');
                        }
                    }}
                    className={`rounded-full border border-dashed px-3 py-1 text-xs font-medium ${otro ? 'border-brand-500 text-brand-700' : 'border-gray-400 text-gray-700'}`}
                >
                    Otro
                </button>
            </div>
            {otro && (
                <input
                    value={valor}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder="Ej.: Verde menta"
                    aria-label="Otro color"
                    maxLength={60}
                    autoFocus
                    className={`${inputClase} mt-2 max-w-xs`}
                />
            )}
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
        </div>
    );
}
