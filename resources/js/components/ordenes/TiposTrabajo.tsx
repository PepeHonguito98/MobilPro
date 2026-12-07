/**
 * Selección múltiple de "Tipo de trabajo / falla principal" (etapa 13).
 * Los tipos se configuran en Ajustes (sin tocar código). Es una clasificación
 * estructurada: la falla declarada por el cliente y el diagnóstico siguen aparte.
 */
import { Check } from 'lucide-react';

type Opcion = { valor: string; texto: string };

export const MAX_TIPOS = 6;

export default function TiposTrabajo({
    opciones,
    valor,
    onChange,
    error,
}: {
    opciones: Opcion[];
    valor: string[];
    onChange: (v: string[]) => void;
    error?: string;
}) {
    const alternar = (id: string) =>
        onChange(valor.includes(id) ? valor.filter((x) => x !== id) : valor.length >= MAX_TIPOS ? valor : [...valor, id]);

    return (
        <div>
            <div className="flex flex-wrap gap-2" role="group" aria-label="Tipos de trabajo">
                {opciones.map((o) => {
                    const activo = valor.includes(o.valor);
                    return (
                        <button
                            key={o.valor}
                            type="button"
                            aria-pressed={activo}
                            onClick={() => alternar(o.valor)}
                            disabled={!activo && valor.length >= MAX_TIPOS}
                            className={`inline-flex items-center gap-1 rounded-full border px-3 py-1.5 text-xs font-medium transition-colors disabled:opacity-40 ${
                                activo
                                    ? 'border-brand-500 bg-brand-500 text-white'
                                    : 'border-gray-300 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50'
                            }`}
                        >
                            {activo && <Check className="size-3.5" />}
                            {o.texto}
                        </button>
                    );
                })}
            </div>
            <p className={`mt-1.5 text-xs ${error ? 'text-red-500' : 'text-gray-500'}`}>
                {error ??
                    `Opcional. Hasta ${MAX_TIPOS}. Clasifica la orden para el panel y los filtros; no reemplaza la falla declarada ni el diagnóstico.`}
            </p>
        </div>
    );
}
