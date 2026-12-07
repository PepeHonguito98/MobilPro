/**
 * Teclado numérico para el PIN (correcciones funcionales), al estilo del teléfono:
 * 0–9, borrar el último dígito y limpiar todo; puntos que muestran cuántos dígitos se
 * cargaron. Botones grandes para usar con el dedo; se adapta a pantallas chicas.
 *
 * Privacidad: no escribe el PIN en la consola ni lo guarda en el navegador. Se puede seguir
 * escribiendo con el teclado físico (campo al lado), con la misma validación.
 */
import { Delete, Eraser } from 'lucide-react';

const TECLAS = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];

export default function TecladoPin({
    valor,
    onChange,
    maximo = 16,
    largo = null,
    ver = false,
}: {
    valor: string;
    onChange: (v: string) => void;
    maximo?: number;
    /** Largo esperado (4, 6, 8) o null si es libre. */
    largo?: number | null;
    /** Mostrar los dígitos en lugar de puntos. */
    ver?: boolean;
}) {
    const tope = largo ?? maximo;
    const agregar = (d: string) => {
        if (valor.length < tope) onChange(valor + d);
    };
    const puntos = Math.max(largo ?? 0, valor.length, 4);
    const boton =
        'flex h-14 items-center justify-center rounded-xl border border-gray-200 bg-white text-xl font-semibold text-gray-800 shadow-theme-xs select-none active:bg-gray-100 disabled:opacity-40 sm:h-12';

    return (
        <div className="w-full max-w-xs">
            <div className="mb-3 flex min-h-6 flex-wrap items-center justify-center gap-2" aria-live="polite" aria-label={`${valor.length} dígitos cargados`}>
                {ver
                    ? <span className="font-mono text-lg tracking-[0.4em] text-gray-900">{valor || '—'}</span>
                    : Array.from({ length: puntos }, (_, i) => (
                          <span
                              key={i}
                              className={`size-3 rounded-full ${i < valor.length ? 'bg-gray-900' : 'border border-gray-300 bg-white'}`}
                              aria-hidden
                          />
                      ))}
            </div>
            <div className="grid grid-cols-3 gap-2" role="group" aria-label="Teclado del PIN">
                {TECLAS.map((d) => (
                    <button key={d} type="button" onClick={() => agregar(d)} disabled={valor.length >= tope} className={boton} aria-label={`Dígito ${d}`}>
                        {d}
                    </button>
                ))}
                <button type="button" onClick={() => onChange('')} disabled={valor === ''} className={`${boton} text-sm`} aria-label="Limpiar el PIN">
                    <Eraser className="size-5" aria-hidden />
                </button>
                <button type="button" onClick={() => agregar('0')} disabled={valor.length >= tope} className={boton} aria-label="Dígito 0">
                    0
                </button>
                <button type="button" onClick={() => onChange(valor.slice(0, -1))} disabled={valor === ''} className={`${boton} text-sm`} aria-label="Borrar el último dígito">
                    <Delete className="size-5" aria-hidden />
                </button>
            </div>
        </div>
    );
}
