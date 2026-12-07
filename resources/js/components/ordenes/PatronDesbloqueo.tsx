/**
 * PatronDesbloqueo — grilla 3×3 interactiva para registrar el patrón de un equipo.
 *
 * - Se dibuja arrastrando con el dedo o con el mouse (Pointer Events: táctil y escritorio).
 * - Línea de conexión que sigue al puntero; al terminar, el trazo se anima.
 * - Igual que en los teléfonos: si el trazo pasa por encima de un punto no usado, ese
 *   punto se une solo.
 * - Rechaza patrones de menos de 4 puntos (demasiado simples).
 * - Botones: Limpiar, Volver a dibujar y Confirmar. El valor que sale es la secuencia
 *   de puntos ("1-5-9-6"); el backend la guarda cifrada (nunca como imagen).
 *
 * Con `soloLectura` muestra un patrón guardado (con su orden numerado) sin permitir cambios.
 */
import { Check, Eraser, RotateCcw } from 'lucide-react';
import type { PointerEvent as ReactPointerEvent } from 'react';
import { useRef, useState } from 'react';

const TAM = 300;
const PASO = 100;
const RADIO_TOQUE = 34;

/** Centro (x, y) del punto 1..9 en el viewBox. */
const centro = (p: number) => ({ x: ((p - 1) % 3) * PASO + PASO / 2, y: Math.floor((p - 1) / 3) * PASO + PASO / 2 });

/** Punto que queda en el medio de dos en línea recta (mismo cálculo que el backend), o null. */
export function puntoIntermedio(a: number, b: number): number | null {
    const [fa, ca, fb, cb] = [Math.floor((a - 1) / 3), (a - 1) % 3, Math.floor((b - 1) / 3), (b - 1) % 3];
    if ((fa + fb) % 2 !== 0 || (ca + cb) % 2 !== 0) {
        return null;
    }
    return ((fa + fb) / 2) * 3 + (ca + cb) / 2 + 1;
}

/** Mismas reglas que CredencialesEquipo::errorDePatron(). */
export function errorDePatron(puntos: number[]): string | null {
    if (puntos.length === 0) {
        return 'Dibujá el patrón.';
    }
    if (puntos.length < 4) {
        return 'El patrón es demasiado simple: tiene que unir al menos 4 puntos.';
    }
    if (new Set(puntos).size !== puntos.length) {
        return 'El patrón no puede repetir puntos.';
    }
    for (let i = 1; i < puntos.length; i++) {
        const medio = puntoIntermedio(puntos[i - 1], puntos[i]);
        if (medio !== null && !puntos.slice(0, i).includes(medio)) {
            return `El patrón no puede pasar por encima del punto ${medio} sin unirlo.`;
        }
    }
    return null;
}

export const patronATexto = (puntos: number[]) => puntos.join('-');
export const textoAPatron = (valor: string) => (/^[1-9](-[1-9]){0,8}$/.test(valor) ? valor.split('-').map(Number) : []);

type Props = {
    /** Patrón confirmado ("1-5-9-6"), o '' si todavía no hay. */
    valor: string;
    onChange?: (valor: string) => void;
    soloLectura?: boolean;
    tamaño?: number;
};

export default function PatronDesbloqueo({ valor, onChange, soloLectura = false, tamaño = 240 }: Props) {
    const confirmado = textoAPatron(valor);
    const [trazo, setTrazo] = useState<number[]>(confirmado);
    const [puntero, setPuntero] = useState<{ x: number; y: number } | null>(null);
    const [dibujando, setDibujando] = useState(false);
    const [aviso, setAviso] = useState<string | null>(null);
    const [animacion, setAnimacion] = useState(0);
    const svg = useRef<SVGSVGElement>(null);

    const enViewBox = (e: ReactPointerEvent) => {
        const r = svg.current!.getBoundingClientRect();
        return { x: ((e.clientX - r.left) / r.width) * TAM, y: ((e.clientY - r.top) / r.height) * TAM };
    };

    const puntoBajo = ({ x, y }: { x: number; y: number }) => {
        for (let p = 1; p <= 9; p++) {
            const c = centro(p);
            if (Math.hypot(c.x - x, c.y - y) <= RADIO_TOQUE) {
                return p;
            }
        }
        return null;
    };

    /** Agrega un punto (y el intermedio no usado, como hacen los teléfonos). */
    const sumar = (lista: number[], p: number) => {
        if (lista.includes(p)) {
            return lista;
        }
        const ultimo = lista[lista.length - 1];
        const medio = ultimo ? puntoIntermedio(ultimo, p) : null;
        return medio !== null && !lista.includes(medio) ? [...lista, medio, p] : [...lista, p];
    };

    const empezar = (e: ReactPointerEvent<SVGSVGElement>) => {
        if (soloLectura) {
            return;
        }
        e.preventDefault();
        svg.current?.setPointerCapture(e.pointerId);
        const pos = enViewBox(e);
        const p = puntoBajo(pos);
        setTrazo(p ? [p] : []);
        setPuntero(pos);
        setDibujando(true);
        setAviso(null);
        if (valor !== '') {
            onChange?.(''); // un trazo nuevo reemplaza al confirmado
        }
    };

    const mover = (e: ReactPointerEvent<SVGSVGElement>) => {
        if (!dibujando) {
            return;
        }
        const pos = enViewBox(e);
        setPuntero(pos);
        const p = puntoBajo(pos);
        if (p) {
            setTrazo((t) => sumar(t, p));
        }
    };

    const terminar = () => {
        if (!dibujando) {
            return;
        }
        setDibujando(false);
        setPuntero(null);
        setAviso(trazo.length > 0 ? errorDePatron(trazo) : null);
        setAnimacion((n) => n + 1);
    };

    const limpiar = () => {
        setTrazo([]);
        setAviso(null);
        onChange?.('');
    };

    const confirmar = () => {
        const error = errorDePatron(trazo);
        setAviso(error);
        if (!error) {
            onChange?.(patronATexto(trazo));
        }
    };

    const puntos = soloLectura ? confirmado : trazo;
    const linea = puntos
        .map((p) => centro(p))
        .map((c) => `${c.x},${c.y}`)
        .join(' ');
    const ultimo = puntos.length > 0 ? centro(puntos[puntos.length - 1]) : null;
    const esConfirmado = !soloLectura && valor !== '' && patronATexto(trazo) === valor;
    const valido = trazo.length > 0 && errorDePatron(trazo) === null;

    return (
        <div className="inline-flex flex-col items-center gap-3">
            <svg
                ref={svg}
                viewBox={`0 0 ${TAM} ${TAM}`}
                width={tamaño}
                height={tamaño}
                role={soloLectura ? 'img' : 'application'}
                aria-label={soloLectura ? `Patrón: ${puntos.join(', ')}` : 'Grilla de 3 por 3 para dibujar el patrón'}
                className={`rounded-2xl bg-secundario select-none ${soloLectura ? '' : 'cursor-crosshair'}`}
                style={{ touchAction: 'none' }}
                onPointerDown={empezar}
                onPointerMove={mover}
                onPointerUp={terminar}
                onPointerCancel={terminar}
            >
                {puntos.length > 1 && (
                    <polyline
                        key={dibujando ? 'vivo' : `fijo-${animacion}`}
                        points={linea}
                        fill="none"
                        stroke="var(--color-brand-400)"
                        strokeWidth={10}
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        pathLength={1}
                        strokeDasharray={dibujando ? undefined : 1}
                        className={dibujando ? '' : 'animate-trazo'}
                        opacity={0.9}
                    />
                )}
                {dibujando && ultimo && puntero && (
                    <line
                        x1={ultimo.x}
                        y1={ultimo.y}
                        x2={puntero.x}
                        y2={puntero.y}
                        stroke="var(--color-brand-300)"
                        strokeWidth={6}
                        strokeLinecap="round"
                        opacity={0.7}
                    />
                )}
                {Array.from({ length: 9 }, (_, i) => i + 1).map((p) => {
                    const c = centro(p);
                    const orden = puntos.indexOf(p);
                    const activo = orden >= 0;
                    return (
                        <g key={p}>
                            {activo && <circle cx={c.x} cy={c.y} r={24} fill="var(--color-brand-500)" opacity={0.25} />}
                            <circle
                                cx={c.x}
                                cy={c.y}
                                r={activo ? 13 : 9}
                                fill={activo ? 'var(--color-brand-400)' : '#d0d5dd'}
                                className="transition-all duration-150"
                            />
                            {activo && (
                                <text x={c.x + 20} y={c.y - 16} fontSize={18} fontWeight={600} fill="#ffffff" textAnchor="middle">
                                    {orden + 1}
                                </text>
                            )}
                        </g>
                    );
                })}
            </svg>

            {!soloLectura && (
                <>
                    <p
                        className={`min-h-5 text-center text-xs ${aviso ? 'text-red-600' : esConfirmado ? 'text-green-700' : 'text-gray-500'}`}
                        aria-live="polite"
                    >
                        {aviso ??
                            (esConfirmado
                                ? `Patrón confirmado (${trazo.length} puntos).`
                                : valido
                                  ? 'Revisá el trazo y tocá «Confirmar».'
                                  : 'Uní al menos 4 puntos sin levantar el dedo.')}
                    </p>
                    <div className="flex flex-wrap justify-center gap-2">
                        <button
                            type="button"
                            onClick={limpiar}
                            className="inline-flex items-center gap-1 rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50"
                        >
                            <Eraser className="size-3.5" /> Limpiar
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                setTrazo([]);
                                setAviso('Dibujá el patrón nuevo y confirmalo.');
                                onChange?.('');
                            }}
                            className="inline-flex items-center gap-1 rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50"
                        >
                            <RotateCcw className="size-3.5" /> Volver a dibujar
                        </button>
                        <button
                            type="button"
                            onClick={confirmar}
                            disabled={!valido || esConfirmado}
                            className="inline-flex items-center gap-1 rounded-lg bg-brand-500 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-600 disabled:opacity-40"
                        >
                            <Check className="size-3.5" /> Confirmar
                        </button>
                    </div>
                </>
            )}
        </div>
    );
}
