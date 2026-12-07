/**
 * Seccion — bloque de formulario plegable (etapa 13), compartido por todos los módulos.
 *
 * - Título, ícono de flecha e indicador de estado (resumen corto: "3 cargados", "Completo"…).
 * - Animación breve con grid-rows (sin dependencias).
 * - El contenido NUNCA se desmonta: al plegar, los datos cargados se conservan.
 * - Lo obligatorio va en secciones con `obligatoria` (abiertas, no se pueden plegar);
 *   lo opcional puede empezar plegado con `abierta={false}`.
 * - Si dentro hay un error de validación (`conError`), la sección se abre sola.
 */
import { ChevronDown } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useId, useState } from 'react';

type Props = {
    titulo: string;
    ayuda?: string;
    /** Texto corto a la derecha del título: estado de lo cargado en la sección. */
    resumen?: ReactNode;
    /** Abierta al inicio (por defecto sí). */
    abierta?: boolean;
    /** Contiene datos obligatorios: siempre visible, sin botón para plegar. */
    obligatoria?: boolean;
    /** Hay errores de validación adentro: se abre y se marca en rojo. */
    conError?: boolean;
    acciones?: ReactNode;
    className?: string;
    children: ReactNode;
};

export default function Seccion({
    titulo,
    ayuda,
    resumen,
    abierta = true,
    obligatoria = false,
    conError = false,
    acciones,
    className = '',
    children,
}: Props) {
    const [abiertaEstado, setAbierta] = useState(abierta || obligatoria);
    const id = useId();
    const visible = obligatoria || abiertaEstado;

    useEffect(() => {
        if (conError) {
            setAbierta(true);
        }
    }, [conError]);

    const encabezado = (
        <>
            <span className="min-w-0 flex-1">
                <span className="flex flex-wrap items-center gap-2">
                    <span className="text-base font-semibold text-gray-800">{titulo}</span>
                    {obligatoria && <span className="rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-medium text-brand-600">Obligatorio</span>}
                    {conError && <span className="rounded-full bg-red-50 px-2 py-0.5 text-[11px] font-medium text-red-600">Revisar</span>}
                </span>
                {ayuda && <span className="mt-0.5 block text-sm text-gray-500">{ayuda}</span>}
            </span>
            {resumen !== undefined && resumen !== null && resumen !== '' && (
                <span className="shrink-0 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600">{resumen}</span>
            )}
            {!obligatoria && (
                <ChevronDown
                    aria-hidden
                    className={`size-5 shrink-0 text-gray-400 transition-transform duration-200 ${visible ? 'rotate-180' : ''}`}
                />
            )}
        </>
    );

    return (
        <section className={`rounded-2xl border bg-white ${conError ? 'border-red-200' : 'border-gray-200'} ${className}`}>
            <div className="flex items-start gap-2 px-5 py-4 md:px-6">
                {obligatoria ? (
                    <div className="flex min-w-0 flex-1 items-start gap-3">{encabezado}</div>
                ) : (
                    <button
                        type="button"
                        onClick={() => setAbierta(!abiertaEstado)}
                        aria-expanded={visible}
                        aria-controls={id}
                        className="flex min-w-0 flex-1 items-start gap-3 text-left"
                    >
                        {encabezado}
                    </button>
                )}
                {acciones && <div className="flex shrink-0 flex-wrap gap-2">{acciones}</div>}
            </div>
            <div id={id} className={`grid transition-[grid-template-rows] duration-200 ease-out ${visible ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'}`}>
                {/* inert: plegada, no se puede tabular hacia campos ocultos. */}
                <div className="min-h-0 overflow-hidden" inert={!visible}>
                    <div className="border-t border-gray-100 px-5 pt-4 pb-5 md:px-6">{children}</div>
                </div>
            </div>
        </section>
    );
}

/** Cuenta cuántos valores tienen contenido (para el resumen de una sección). */
export function cargados(...valores: unknown[]): number {
    return valores.filter((v) => (Array.isArray(v) ? v.length > 0 : v !== null && v !== undefined && String(v).trim() !== '')).length;
}

/** ¿Alguno de estos campos tiene error? (acepta prefijos: "checklist." cubre "checklist.0.item"). */
export function hayError(errores: Record<string, string | undefined>, ...campos: string[]): boolean {
    return Object.keys(errores).some((k) => errores[k] && campos.some((c) => (c.endsWith('.') ? k.startsWith(c) : k === c)));
}
