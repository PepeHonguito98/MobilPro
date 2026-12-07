/**
 * AccesoDispositivo — cómo se desbloquea el equipo (recepción de la orden, etapa 13).
 *
 * Métodos: Sin bloqueo, PIN, Patrón, Contraseña, No proporcionado.
 * - PIN: solo números, largo configurable (4, 6, 8 o libre hasta 16), mostrar/ocultar.
 *   Correcciones funcionales: teclado numérico tipo teléfono (TecladoPin) con puntos de largo.
 * - Patrón: grilla 3×3 interactiva (PatronDesbloqueo).
 * - Contraseña: mostrar/ocultar; el texto se manda tal cual (sin recortar espacios).
 * Para guardar un PIN, patrón o contraseña hace falta el consentimiento del cliente; se
 * avisa cómo se protege el dato. El backend lo cifra y lo borra al cerrar la orden.
 */
import { CircleQuestionMark, Eye, EyeOff, Grid3x3, Hash, KeyRound, LockOpen, ShieldExclamationPoint } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { inputClase } from '@/components/clientes/ui';
import PatronDesbloqueo from '@/components/ordenes/PatronDesbloqueo';
import TecladoPin from '@/components/ordenes/TecladoPin';

export type MetodoAcceso = 'sin_bloqueo' | 'pin' | 'patron' | 'contrasena' | 'no_informado';

const ICONOS: Record<string, ReactNode> = {
    sin_bloqueo: <LockOpen className="size-4" />,
    pin: <Hash className="size-4" />,
    patron: <Grid3x3 className="size-4" />,
    contrasena: <KeyRound className="size-4" />,
    no_informado: <CircleQuestionMark className="size-4" />,
};

export const metodoConDato = (m: string) => m === 'pin' || m === 'patron' || m === 'contrasena';

/** Validación inmediata (las mismas reglas que el backend). */
export function errorPin(valor: string, largo: number | null): string | null {
    if (valor === '') {
        return null;
    }
    if (!/^\d+$/.test(valor)) {
        return 'El PIN solo lleva números.';
    }
    if (largo !== null && valor.length !== largo) {
        return `El PIN tiene ${largo} números (van ${valor.length}).`;
    }
    if (valor.length < 4 || valor.length > 16) {
        return 'El PIN tiene que tener entre 4 y 16 números.';
    }
    return null;
}

type Props = {
    opciones: { valor: string; texto: string }[];
    metodo: string;
    valor: string;
    consentimiento: boolean;
    onMetodo: (m: string) => void;
    onValor: (v: string) => void;
    onConsentimiento: (c: boolean) => void;
    errores?: { metodo?: string; valor?: string; consentimiento?: string };
    /** Texto del botón de consentimiento (cambia en la ficha de una orden ya creada). */
    compacto?: boolean;
};

export default function AccesoDispositivo({
    opciones,
    metodo,
    valor,
    consentimiento,
    onMetodo,
    onValor,
    onConsentimiento,
    errores = {},
    compacto = false,
}: Props) {
    const [ver, setVer] = useState(false);
    const [largo, setLargo] = useState<number | null>(null);

    const cambiarMetodo = (m: string) => {
        if (m !== metodo) {
            onValor(''); // el dato de un método no sirve para otro
            setVer(false);
        }
        onMetodo(m);
    };

    const errorLocalPin = metodo === 'pin' ? errorPin(valor, largo) : null;

    return (
        <div className="space-y-4">
            <div role="radiogroup" aria-label="Método de desbloqueo" className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                {opciones.map((o) => {
                    const activo = metodo === o.valor;
                    return (
                        <button
                            key={o.valor}
                            type="button"
                            role="radio"
                            aria-checked={activo}
                            onClick={() => cambiarMetodo(o.valor)}
                            className={`flex items-center justify-center gap-1.5 rounded-lg border px-2 py-2 text-sm font-medium transition-colors ${
                                activo ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                            }`}
                        >
                            {ICONOS[o.valor]}
                            {o.texto}
                        </button>
                    );
                })}
            </div>
            {errores.metodo && <p className="text-xs text-red-500">{errores.metodo}</p>}

            {metodo === 'pin' && (
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-[10rem_1fr]">
                    <label className="block">
                        <span className="mb-1.5 block text-sm font-medium text-gray-700">Largo del PIN</span>
                        <select
                            value={largo ?? ''}
                            onChange={(e) => setLargo(e.target.value === '' ? null : Number(e.target.value))}
                            className={inputClase}
                        >
                            <option value="">Libre (4 a 16)</option>
                            <option value="4">4 números</option>
                            <option value="6">6 números</option>
                            <option value="8">8 números</option>
                        </select>
                    </label>
                    <label className="block">
                        <span className="mb-1.5 block text-sm font-medium text-gray-700">PIN</span>
                        <Oculto ver={ver} onVer={() => setVer(!ver)}>
                            <input
                                type={ver ? 'text' : 'password'}
                                inputMode="numeric"
                                autoComplete="off"
                                data-1p-ignore
                                data-lpignore="true"
                                maxLength={largo ?? 16}
                                value={valor}
                                onChange={(e) => onValor(e.target.value.replace(/\D/g, ''))}
                                aria-invalid={Boolean(errorLocalPin ?? errores.valor)}
                                className={`${inputClase} pr-11 font-mono tracking-widest`}
                            />
                        </Oculto>
                        <span className={`mt-1 block text-xs ${(errorLocalPin ?? errores.valor) ? 'text-red-500' : 'text-gray-500'}`}>
                            {errorLocalPin ?? errores.valor ?? `${valor.length}${largo ? ` / ${largo}` : ''} números`}
                        </span>
                    </label>
                    <div className="flex justify-center sm:col-span-2">
                        <TecladoPin valor={valor} onChange={onValor} largo={largo} ver={ver} />
                    </div>
                </div>
            )}

            {metodo === 'patron' && (
                <div className="flex flex-col items-center gap-1 sm:items-start">
                    <PatronDesbloqueo valor={valor} onChange={onValor} />
                    {errores.valor && <p className="text-xs text-red-500">{errores.valor}</p>}
                </div>
            )}

            {metodo === 'contrasena' && (
                <label className="block">
                    <span className="mb-1.5 block text-sm font-medium text-gray-700">Contraseña del equipo</span>
                    <Oculto ver={ver} onVer={() => setVer(!ver)}>
                        <input
                            type={ver ? 'text' : 'password'}
                            autoComplete="off"
                            autoCapitalize="off"
                            autoCorrect="off"
                            spellCheck={false}
                            data-1p-ignore
                            data-lpignore="true"
                            maxLength={128}
                            value={valor}
                            onChange={(e) => onValor(e.target.value)}
                            className={`${inputClase} pr-11`}
                        />
                    </Oculto>
                    <span className={`mt-1 block text-xs ${errores.valor ? 'text-red-500' : 'text-gray-500'}`}>
                        {errores.valor ?? 'Se guarda exactamente como se escribe (mayúsculas y espacios incluidos).'}
                    </span>
                </label>
            )}

            {metodoConDato(metodo) && (
                <div className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <p className="flex gap-2">
                        <ShieldExclamationPoint className="mt-0.5 size-4 shrink-0" />
                        <span>
                            Dato sensible: se guarda <strong>cifrado</strong>, solo lo pueden ver usuarios autorizados confirmando su contraseña, cada
                            consulta queda registrada, no sale en comprobantes y se <strong>borra solo</strong> al entregar o cerrar la orden.
                        </span>
                    </p>
                    <label className="flex items-start gap-2">
                        <input
                            type="checkbox"
                            checked={consentimiento}
                            onChange={(e) => onConsentimiento(e.target.checked)}
                            className="mt-0.5 size-4 rounded border-amber-400"
                        />
                        <span>
                            {compacto
                                ? 'El cliente autorizó registrar el desbloqueo.'
                                : 'El cliente autoriza a registrar el método de desbloqueo para la reparación.'}
                        </span>
                    </label>
                    {errores.consentimiento && <p className="text-xs text-red-600">{errores.consentimiento}</p>}
                </div>
            )}
        </div>
    );
}

function Oculto({ ver, onVer, children }: { ver: boolean; onVer: () => void; children: ReactNode }) {
    return (
        <div className="relative">
            {children}
            <button
                type="button"
                onClick={onVer}
                aria-label={ver ? 'Ocultar' : 'Mostrar'}
                title={ver ? 'Ocultar' : 'Mostrar'}
                className="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-gray-500 hover:text-gray-700"
            >
                {ver ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
            </button>
        </div>
    );
}
