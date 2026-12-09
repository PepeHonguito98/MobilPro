/**
 * Tipos de trabajo agrupados (etapa 15): Mojado / Daño por humedad primero y destacado
 * (nunca se marca solo), después Hardware, Software y Generales. Hasta 6 por orden.
 * Los tipos se siguen administrando en Ajustes; los que piden una aclaración (backup,
 * paso de información, virus) muestran su campo al elegirlos.
 */
import { Check, Droplets, Stethoscope } from 'lucide-react';
import { inputClase } from '@/components/clientes/ui';
import { MAX_TIPOS } from '@/components/ordenes/TiposTrabajo';
import type { DetalleTrabajo, Opcion, TipoTrabajoOpcion } from '@/types/operaciones';

type Props = {
    tipos: TipoTrabajoOpcion[];
    grupos: Opcion[];
    detalles: Record<string, DetalleTrabajo>;
    valor: string[];
    onChange: (v: string[]) => void;
    detalle: Record<string, string>;
    onDetalle: (id: string, texto: string) => void;
    error?: string;
    erroresDetalle?: Record<string, string | undefined>;
};

const esDiagnostico = (t: TipoTrabajoOpcion) => t.texto.trim().toLowerCase() === 'diagnóstico';

export default function TiposTrabajoAgrupados({ tipos, grupos, detalles, valor, onChange, detalle, onDetalle, error, erroresDetalle = {} }: Props) {
    const alternar = (id: string) =>
        onChange(valor.includes(id) ? valor.filter((x) => x !== id) : valor.length >= MAX_TIPOS ? valor : [...valor, id]);
    const lleno = valor.length >= MAX_TIPOS;
    const elegidosConDetalle = tipos.filter((t) => t.detalle && valor.includes(t.valor) && detalles[t.detalle]);

    return (
        <div className="space-y-3">
            {grupos.map((g) => {
                const humedad = g.valor === 'humedad';
                // «Diagnóstico» (grupo Generales en Ajustes) se muestra destacado junto a «Mojado / Daño por humedad».
                const delGrupo = humedad
                    ? [...tipos.filter((t) => t.grupo === 'humedad' && !esDiagnostico(t)), ...tipos.filter(esDiagnostico)]
                    : tipos.filter((t) => (t.grupo ?? 'generales') === g.valor && !esDiagnostico(t));
                if (delGrupo.length === 0) {
                    return null;
                }
                return (
                    <div key={g.valor} className={humedad ? '' : 'sm:grid sm:grid-cols-[6.5rem_1fr] sm:items-start sm:gap-2'}>
                        {!humedad && <p className="mb-1 pt-1.5 text-xs font-semibold tracking-wide text-gray-500 uppercase sm:mb-0">{g.texto}</p>}
                        <div className="flex flex-wrap gap-2" role="group" aria-label={g.texto}>
                            {delGrupo.map((t) => {
                                const activo = valor.includes(t.valor);
                                const agua = humedad && !esDiagnostico(t);
                                return (
                                    <button
                                        key={t.valor}
                                        type="button"
                                        aria-pressed={activo}
                                        onClick={() => alternar(t.valor)}
                                        disabled={!activo && lleno}
                                        className={`inline-flex items-center gap-1 rounded-full border font-medium transition-colors disabled:opacity-40 ${
                                            humedad ? 'px-4 py-2 text-sm' : 'px-3 py-1.5 text-xs'
                                        } ${
                                            activo
                                                ? agua
                                                    ? 'border-sky-600 bg-sky-600 text-white'
                                                    : 'border-brand-500 bg-brand-500 text-white'
                                                : agua
                                                  ? 'border-sky-300 bg-sky-50 text-sky-800 hover:bg-sky-100'
                                                  : humedad
                                                    ? 'border-brand-300 bg-brand-50 text-brand-700 hover:bg-brand-100'
                                                    : 'border-gray-300 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50'
                                        }`}
                                    >
                                        {activo ? (
                                            <Check className="size-3.5" />
                                        ) : agua ? (
                                            <Droplets className="size-4" />
                                        ) : humedad ? (
                                            <Stethoscope className="size-4" />
                                        ) : null}
                                        {t.texto}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                );
            })}

            {elegidosConDetalle.map((t) => {
                const d = detalles[t.detalle as string];
                const err = erroresDetalle[t.valor];
                return (
                    <div key={t.valor} className="rounded-lg bg-gray-50 px-3 py-2">
                        <p className="mb-1.5 text-sm font-medium text-gray-700">
                            {t.texto}: {d.texto.toLowerCase()}
                        </p>
                        {d.opciones ? (
                            <div className="flex flex-wrap gap-2" role="radiogroup" aria-label={`${t.texto}: ${d.texto}`}>
                                {Object.entries(d.opciones).map(([v, texto]) => (
                                    <button
                                        key={v}
                                        type="button"
                                        role="radio"
                                        aria-checked={detalle[t.valor] === v}
                                        onClick={() => onDetalle(t.valor, v)}
                                        className={`h-9 rounded-lg border px-3 text-sm font-medium ${
                                            detalle[t.valor] === v
                                                ? 'border-brand-500 bg-brand-50 text-brand-700'
                                                : 'border-gray-300 bg-white text-gray-700'
                                        }`}
                                    >
                                        {texto}
                                    </button>
                                ))}
                            </div>
                        ) : (
                            <input
                                value={detalle[t.valor] ?? ''}
                                onChange={(e) => onDetalle(t.valor, e.target.value)}
                                maxLength={t.detalle === 'otro' ? 255 : 120}
                                placeholder={
                                    t.detalle === 'otro'
                                        ? 'Ej.: Cambio de FPC'
                                        : t.detalle === 'paso'
                                          ? 'Ej.: contactos y WhatsApp a un iPhone 15'
                                          : 'Ej.: publicidades al desbloquear'
                                }
                                aria-label={`${t.texto}: ${d.texto}`}
                                className={inputClase}
                            />
                        )}
                        {err && <p className="mt-1 text-xs text-red-500">{err}</p>}
                    </div>
                );
            })}

            <p className={`text-xs ${error ? 'text-red-500' : 'text-gray-500'}`}>
                {error ?? (lleno ? `Máximo ${MAX_TIPOS}: quitá uno para elegir otro.` : `Opcional, hasta ${MAX_TIPOS}. Se cambian en Ajustes.`)}
            </p>
        </div>
    );
}
