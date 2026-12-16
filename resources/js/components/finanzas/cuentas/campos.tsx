/** Finanzas › Cuentas: campos y pie que comparten las ventanas. */
import type { ReactNode } from 'react';
import { botonPrimario, botonSecundario, Campo, inputClase } from '@/components/clientes/ui';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import { soloImporte } from '@/lib/importe';

export function Importe({ valor, onChange, error, label }: { valor: string; onChange: (v: string) => void; error?: string; label: string }) {
    return (
        <Campo label={label} error={error}>
            <input inputMode="decimal" value={valor} onChange={(e) => onChange(soloImporte(e.target.value))} className={inputClase} placeholder="0,00" />
        </Campo>
    );
}

export function Pie({ enviando, onClose, texto, onEnviar }: { enviando: boolean; onClose: () => void; texto: ReactNode; onEnviar: () => void }) {
    return (
        <div className="flex justify-end gap-2 pt-2">
            <button type="button" className={botonSecundario} onClick={onClose}>
                Cancelar
            </button>
            <button type="button" className={botonPrimario} disabled={enviando} onClick={onEnviar}>
                {texto}
            </button>
        </div>
    );
}

/** Moneda en que se lleva la cuenta: pesos o una divisa activa. Con movimientos ya no se cambia. */
export function CampoMoneda({
    valor,
    divisas,
    fija = false,
    error,
    onChange,
}: {
    valor: string;
    divisas: DivisaOpcion[];
    fija?: boolean;
    error?: string;
    onChange: (v: string) => void;
}) {
    if (divisas.length === 0 && valor === 'ARS') return null;
    return (
        <Campo
            label="Moneda"
            ayuda={fija ? 'La cuenta ya tiene movimientos: su moneda no se cambia. Para otra moneda, creá una cuenta nueva.' : undefined}
            error={error}
        >
            <select value={valor} disabled={fija} onChange={(e) => onChange(e.target.value)} className={inputClase}>
                <option value="ARS">Pesos</option>
                {divisas.map((d) => (
                    <option key={d.codigo} value={d.codigo}>
                        {d.nombre} ({d.codigo})
                    </option>
                ))}
                {/* Divisa desactivada después de crear la cuenta. */}
                {valor !== 'ARS' && !divisas.some((d) => d.codigo === valor) && <option value={valor}>{valor}</option>}
            </select>
            {valor !== 'ARS' && !fija && (
                <span className="mt-1 block text-xs text-gray-500">
                    Su saldo se ve en {valor}, sin convertir. El dinero entra y sale con transferencias (comprar o vender divisa), ingresos, ajustes y
                    pagos. No puede ser la cuenta por defecto de un medio de pago.
                </span>
            )}
        </Campo>
    );
}

/** Color de la cuenta para tarjetas y gráficos: la paleta o uno a elección. Vacío = el de la paleta según el orden. */
export function CampoColor({ valor, paleta, porDefecto, error, onChange }: { valor: string; paleta: string[]; porDefecto?: string; error?: string; onChange: (v: string) => void }) {
    const actual = valor || porDefecto || '';
    return (
        <Campo label="Color (opcional)" error={error}>
            <div className="flex flex-wrap items-center gap-1.5">
                {paleta.map((c) => (
                    <button
                        key={c}
                        type="button"
                        onClick={() => onChange(c)}
                        aria-label={`Color ${c}`}
                        aria-pressed={actual.toLowerCase() === c}
                        className={`size-7 rounded-full border-2 ${actual.toLowerCase() === c ? 'border-gray-900 ring-2 ring-white ring-inset' : 'border-transparent'}`}
                        style={{ backgroundColor: c }}
                    />
                ))}
                <label className="flex items-center gap-1 text-xs text-gray-600" title="Otro color">
                    <input type="color" value={actual || '#64748b'} onChange={(e) => onChange(e.target.value)} className="size-7 cursor-pointer rounded border border-gray-300 bg-white p-0.5" />
                    Otro
                </label>
                {valor && (
                    <button type="button" onClick={() => onChange('')} className="text-xs text-gray-500 hover:underline">
                        Automático
                    </button>
                )}
            </div>
        </Campo>
    );
}

/** Alias, CBU/CVU y otro identificador (todos opcionales), para el alta y la edición. */
export function CamposAliasCbu({
    f,
}: {
    f: {
        data: {
            alias: string;
            cbu: string;
            titular: string;
            identificador: string;
        };
        setData: (
            campo: 'alias' | 'cbu' | 'titular' | 'identificador',
            valor: string,
        ) => void;
        errors: Partial<Record<string, string>>;
    };
}) {
    return (
        <>
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo label="Alias (opcional)" error={f.errors.alias}>
                    <input
                        value={f.data.alias}
                        onChange={(e) => f.setData('alias', e.target.value)}
                        className={inputClase}
                        maxLength={20}
                        placeholder="mi.alias.mp"
                    />
                </Campo>
                <Campo label="CBU / CVU (opcional)" error={f.errors.cbu}>
                    <input
                        value={f.data.cbu}
                        onChange={(e) =>
                            f.setData(
                                'cbu',
                                e.target.value.replace(/[^\d\s-]/g, ''),
                            )
                        }
                        inputMode="numeric"
                        className={inputClase}
                        maxLength={30}
                        placeholder="22 números"
                    />
                </Campo>
            </div>
            <Campo
                label="A nombre de (opcional)"
                ayuda="Titular con el que figura la cuenta: lo ve el cliente al transferir."
                error={f.errors.titular}
            >
                <input
                    value={f.data.titular}
                    onChange={(e) => f.setData('titular', e.target.value)}
                    className={inputClase}
                    maxLength={120}
                />
            </Campo>
            <Campo
                label="Otro identificador (opcional)"
                ayuda="Número de cuenta, últimos dígitos, etc."
                error={f.errors.identificador}
            >
                <input
                    value={f.data.identificador}
                    onChange={(e) => f.setData('identificador', e.target.value)}
                    className={inputClase}
                    maxLength={80}
                />
            </Campo>
        </>
    );
}
