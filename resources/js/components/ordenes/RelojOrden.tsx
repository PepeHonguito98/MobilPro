/**
 * Reloj automático de la orden (correcciones funcionales). Muestra el tiempo transcurrido
 * desde que un técnico tomó la orden y el tiempo trabajado (sin las esperas por el cliente
 * o por repuestos). No tiene botones: arranca solo al tomar la orden y se detiene solo.
 *
 * Con la hora real avanza en pantalla cada segundo; con el reloj virtual de una corrida de
 * simulación muestra lo que calculó el servidor (no lo adelanta con la hora real).
 */
import { Timer } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { RelojOrden as Reloj } from '@/types/tablero';

export function duracion(segundos: number): string {
    const s = Math.max(0, Math.floor(segundos));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    if (d > 0) return `${d} d ${h} h ${m} min`;
    if (h > 0) return `${h} h ${String(m).padStart(2, '0')} min`;
    return `${m} min ${String(s % 60).padStart(2, '0')} s`;
}

/** Segundos que pasaron desde que se calculó en el servidor (solo si avanza en vivo). */
function useDesfase(activo: boolean): number {
    const [inicio] = useState(() => Date.now());
    const [ahora, setAhora] = useState(() => Date.now());
    useEffect(() => {
        if (!activo) return;
        const id = window.setInterval(() => setAhora(Date.now()), 1000);
        return () => window.clearInterval(id);
    }, [activo]);
    return activo ? (ahora - inicio) / 1000 : 0;
}

export default function RelojOrden({ reloj, compacto = false }: { reloj?: Reloj | null; compacto?: boolean }) {
    const vivo = Boolean(reloj?.automatico && reloj.en_vivo);
    const extra = useDesfase(vivo);
    if (!reloj?.automatico || !reloj.toma) {
        return compacto ? null : <p className="text-sm text-gray-500">El reloj arranca cuando un técnico toma la orden.</p>;
    }
    // Lo transcurrido avanza mientras la orden sigue en el taller (trabajando o en espera).
    const transcurrido = reloj.transcurrido + (vivo && (reloj.corriendo || reloj.en_espera) ? extra : 0);
    const trabajado = reloj.trabajado + (vivo && reloj.corriendo ? extra : 0);

    if (compacto) {
        return (
            <div className="flex items-center gap-1 font-medium text-gray-800" title={`Tomada el ${reloj.toma}`}>
                <Timer className={`size-3 ${reloj.corriendo ? 'text-emerald-600' : 'text-gray-500'}`} aria-hidden />
                <span className="tabular-nums">{duracion(transcurrido)}</span>
                <span className="text-gray-500">· trabajado</span>
                <span className="tabular-nums">{duracion(trabajado)}</span>
                {reloj.en_espera && <span className="text-violet-700">(en espera)</span>}
            </div>
        );
    }
    return (
        <div className="rounded-xl border border-gray-200 bg-white p-4">
            <div className="flex flex-wrap items-center gap-2">
                <Timer className={`size-5 ${reloj.corriendo ? 'text-emerald-600' : 'text-gray-500'}`} aria-hidden />
                <h3 className="text-sm font-semibold text-gray-800">Tiempo de la orden</h3>
                <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${reloj.corriendo ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-600'}`}>
                    {reloj.corriendo ? 'En curso' : reloj.en_espera ? 'Detenido: esperando al cliente o un repuesto' : 'Detenido'}
                </span>
                {!reloj.en_vivo && <span className="text-xs text-indigo-700">Reloj virtual de la simulación</span>}
            </div>
            <dl className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <dt className="text-xs text-gray-500">Desde la toma</dt>
                    <dd className="text-2xl font-semibold text-gray-900 tabular-nums">{duracion(transcurrido)}</dd>
                </div>
                <div>
                    <dt className="text-xs text-gray-500">Trabajado (sin esperas)</dt>
                    <dd className="text-2xl font-semibold text-gray-900 tabular-nums">{duracion(trabajado)}</dd>
                    <dd className="text-xs text-gray-500">{Math.floor(trabajado / 60)} minutos</dd>
                </div>
                <div>
                    <dt className="text-xs text-gray-500">Tomada</dt>
                    <dd className="text-sm text-gray-800">{reloj.toma}</dd>
                    <dd className="text-xs text-gray-500">Responsable: {reloj.responsable ?? 'sin asignar'}</dd>
                </div>
            </dl>
            {(reloj.por_persona?.length ?? 0) > 1 && (
                <ul className="mt-3 text-xs text-gray-600">
                    {reloj.por_persona!.map((p) => (
                        <li key={p.nombre}>
                            {p.nombre}: {duracion(p.segundos)}
                        </li>
                    ))}
                </ul>
            )}
            {(reloj.responsables?.length ?? 0) > 0 && (
                <details className="mt-3 text-xs text-gray-600">
                    <summary className="cursor-pointer">Historial de responsables</summary>
                    <ul className="mt-1 space-y-0.5">
                        {reloj.responsables!.map((r, i) => (
                            <li key={i}>
                                {r.fecha} · {r.accion}
                                {r.tecnico ? ` → ${r.tecnico}` : ''}
                                {r.anterior ? ` (antes: ${r.anterior})` : ''}
                                {r.usuario ? ` · por ${r.usuario}` : ''}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            <p className="mt-2 text-xs text-gray-500">
                Automático: arranca al tomar la orden, se detiene en las esperas y al terminar. Cambiar de técnico no lo reinicia.
            </p>
        </div>
    );
}
