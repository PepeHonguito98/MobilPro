/** Recepción: fecha y hora de entrega estimada. */
import { useMemo, useState } from 'react';
import { inputClase } from '@/components/clientes/ui';
import {
    avisoHorario,
    fechaHoraIso,
    franja,
    horaPersonalizada,
    sumarDiasHabiles,
    sumarHoras,
    textoEntrega,
} from '@/components/ordenes/recepcion/entrega';
import { Opcion } from '@/components/ordenes/recepcion/piezas';
import type { OpcionesRecepcion } from '@/types/operaciones';

export function Entrega({
    valor,
    onChange,
    horarios,
    error,
}: {
    valor: string;
    onChange: (v: string) => void;
    horarios: OpcionesRecepcion['horarios'];
    error?: string;
}) {
    const [modo, setModo] = useState<'' | 'hora' | 'fecha'>('');
    const [hora, setHora] = useState('');
    const ahora = new Date();
    const rapidas = useMemo(() => {
        const base = new Date();
        const opciones: { clave: string; texto: string; valor: string | null }[] = [];
        for (const h of [1, 2]) {
            const d = sumarHoras(base, h, horarios);
            opciones.push({ clave: `h${h}`, texto: `+${h} h`, valor: d ? fechaHoraIso(d) : null });
        }
        for (const n of [1, 2, 3]) {
            opciones.push({ clave: `d${n}`, texto: n === 1 ? '1 día hábil' : `${n} días hábiles`, valor: sumarDiasHabiles(base, n, horarios).valor });
        }
        return opciones;
        // se recalculan al abrir la página y al cambiar de valor (la hora avanza)
    }, [horarios, valor]);

    const aviso = avisoHorario(valor, horarios);

    return (
        <div>
            <div className="flex flex-wrap gap-2">
                {rapidas.map((o) => (
                    <Opcion
                        key={o.clave}
                        activo={!modo && o.valor !== null && valor === o.valor}
                        onClick={() => {
                            if (o.valor) {
                                setModo('');
                                onChange(o.valor);
                            }
                        }}
                    >
                        <span title={o.valor ? textoEntrega(o.valor, ahora) : 'Sin días de atención configurados'}>{o.texto}</span>
                    </Opcion>
                ))}
                <Opcion activo={modo === 'hora'} onClick={() => setModo('hora')}>
                    Hora…
                </Opcion>
                <Opcion activo={modo === 'fecha'} onClick={() => setModo('fecha')}>
                    Calendario
                </Opcion>
                {valor && (
                    <button
                        type="button"
                        onClick={() => {
                            setModo('');
                            onChange('');
                        }}
                        className="h-10 px-2 text-sm text-gray-500 underline"
                    >
                        Quitar
                    </button>
                )}
            </div>
            {modo === 'hora' && (
                <input
                    type="time"
                    value={hora}
                    step={300}
                    onChange={(e) => {
                        setHora(e.target.value);
                        if (e.target.value) {
                            onChange(fechaHoraIso(horaPersonalizada(new Date(), e.target.value, horarios)));
                        }
                    }}
                    aria-label="Hora de entrega"
                    className={`${inputClase} mt-2 w-40`}
                />
            )}
            {modo === 'fecha' && (
                <input
                    type="datetime-local"
                    value={
                        valor.includes('T')
                            ? valor
                            : valor
                              ? `${valor}T${franja(new Date(`${valor}T12:00`), horarios)?.cierre || horarios.cierre || '18:00'}`
                              : ''
                    }
                    min={fechaHoraIso(ahora)}
                    onChange={(e) => onChange(e.target.value)}
                    aria-label="Fecha y hora de entrega"
                    className={`${inputClase} mt-2 max-w-xs`}
                />
            )}
            {valor && (
                <p className="mt-2 text-sm text-gray-700">
                    Entrega: <strong>{textoEntrega(valor, ahora)}</strong>
                </p>
            )}
            {aviso && <p className="mt-1 text-xs text-amber-700">{aviso}</p>}
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
            {!horarios.configurado && (
                <p className="mt-1 text-xs text-gray-500">
                    Sin horario del negocio: los días hábiles se cuentan de lunes a viernes. Configuralo en Ajustes → Ajustes avanzados.
                </p>
            )}
        </div>
    );
}
