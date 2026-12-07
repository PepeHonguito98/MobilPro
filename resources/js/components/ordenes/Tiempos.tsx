/**
 * Tiempos de la orden (etapa 17D): cronómetro de quien mira (iniciar, pausar, reanudar,
 * finalizar) y, por etapa, el tiempo calendario (desde el historial de estados) separado
 * del tiempo efectivo de trabajo (tramos del cronómetro). El servidor controla las reglas.
 */
import { router, usePage } from '@inertiajs/react';
import { Flag, Pause, Play } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario } from '@/components/clientes/ui';
import { Tarjeta } from '@/components/ordenes/comun';
import { SoloAvanzado } from '@/lib/modo';
import { cronometro, duracion, useAhora } from '@/lib/reloj';
import type { OrdenDetalle } from '@/types/operaciones';

const EN_TALLER = [
    'recibido',
    'pendiente_diagnostico',
    'en_diagnostico',
    'esperando_aprobacion',
    'esperando_repuesto',
    'pendiente_reparacion',
    'en_reparacion',
    'en_control_calidad',
];

const TEXTO_ESTADO = { sin_iniciar: 'Sin iniciar', en_curso: 'En curso', pausado: 'En pausa', finalizado: 'Finalizado' } as const;

export default function Tiempos({ orden, puedeCronometrar }: { orden: OrdenDetalle; puedeCronometrar: boolean }) {
    const t = orden.tiempos;
    const ahora = useAhora();
    const [enviando, setEnviando] = useState(false);
    const error = (usePage().props.errors as Record<string, string | undefined>).cronometro;
    const corriendo = t.estado === 'en_curso' && t.desde ? (ahora - Date.parse(t.desde)) / 1000 : 0;
    const mio = t.mis_segundos_cerrados + corriendo;
    const enTaller = EN_TALLER.includes(orden.estado);

    const accion = (a: 'iniciar' | 'pausar' | 'reanudar' | 'finalizar') =>
        router.post(
            route('panel.ordenes.cronometro', { orden: orden.id, accion: a }),
            {},
            {
                preserveScroll: true,
                onStart: () => setEnviando(true),
                onFinish: () => setEnviando(false),
            },
        );

    return (
        <Tarjeta id="tiempos" titulo="Tiempos">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p className="text-xs text-gray-500">Tu cronómetro · {TEXTO_ESTADO[t.estado]}</p>
                    <p className={`text-2xl font-semibold tabular-nums ${t.estado === 'en_curso' ? 'text-emerald-700' : 'text-gray-800'}`}>
                        {cronometro(mio)}
                    </p>
                </div>
                {puedeCronometrar && enTaller && (
                    <div className="flex flex-wrap gap-2">
                        {t.estado === 'en_curso' ? (
                            <button type="button" disabled={enviando} onClick={() => accion('pausar')} className={botonSecundario}>
                                <Pause className="size-4" aria-hidden /> Pausar
                            </button>
                        ) : (
                            <button
                                type="button"
                                disabled={enviando}
                                onClick={() => accion(t.estado === 'sin_iniciar' ? 'iniciar' : 'reanudar')}
                                className={botonPrimario}
                            >
                                <Play className="size-4" aria-hidden /> {t.estado === 'sin_iniciar' ? 'Iniciar' : 'Reanudar'}
                            </button>
                        )}
                        {(t.estado === 'en_curso' || t.estado === 'pausado') && (
                            <button type="button" disabled={enviando} onClick={() => accion('finalizar')} className={botonSecundario}>
                                <Flag className="size-4" aria-hidden /> Finalizar
                            </button>
                        )}
                    </div>
                )}
            </div>
            {error && (
                <p role="alert" className="mt-2 text-sm text-red-600">
                    {error}
                </p>
            )}
            {t.por_persona.length > 0 && (
                <p className="mt-2 text-xs text-gray-600">
                    Trabajo registrado:{' '}
                    {t.por_persona.map((p) => `${p.nombre} ${duracion(p.segundos)}${p.corriendo ? ' (corriendo)' : ''}`).join(' · ')}
                </p>
            )}
            {t.etapas.length > 0 && (
                <SoloAvanzado>
                    <table className="mt-3 w-full text-sm">
                        <caption className="sr-only">Tiempo por etapa</caption>
                        <thead>
                            <tr className="text-left text-xs text-gray-500">
                                <th className="py-1 font-medium">Etapa</th>
                                <th className="py-1 text-right font-medium" title="Desde que entró a la etapa hasta que salió">
                                    Calendario
                                </th>
                                <th className="py-1 text-right font-medium" title="Tiempo con el cronómetro corriendo dentro de la etapa">
                                    Efectivo
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {t.etapas.map((e) => (
                                <tr key={e.estado}>
                                    <td className="py-1 text-gray-700">{e.texto}</td>
                                    <td className="py-1 text-right text-gray-700 tabular-nums">{duracion(e.calendario)}</td>
                                    <td className="py-1 text-right text-gray-800 tabular-nums">{e.efectivo > 0 ? duracion(e.efectivo) : '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </SoloAvanzado>
            )}
            <p className="mt-2 text-xs text-gray-500">
                El tiempo calendario incluye esperas (aprobación, repuestos). El efectivo es solo el tiempo con el cronómetro corriendo.
            </p>
        </Tarjeta>
    );
}
