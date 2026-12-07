/**
 * Reloj virtual (etapa R1): fecha y hora de negocio, día, estado, velocidad, tiempos real y
 * virtual transcurridos y estado del local. Entre consultas al servidor la hora se
 * interpola en pantalla (solo visual: la hora verdadera la lleva el motor).
 */
import { Clock, FastForward, Pause, Play, RotateCcw, Square } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { Reloj } from "./tipos";
import { duracion, fechaHora } from "./tipos";

type Props = {
    reloj: Reloj;
    compacto?: boolean;
    ocupado?: boolean;
    onAccion: (accion: string, extra?: Record<string, unknown>) => void;
};

export default function RelojSimulacion({ reloj, compacto = false, ocupado = false, onAccion }: Props) {
    const recibido = useRef(performance.now());
    const [, setPulso] = useState(0);
    const [unidad, setUnidad] = useState("horas");
    const [cantidad, setCantidad] = useState(1);
    const [confirmarReinicio, setConfirmarReinicio] = useState(false);
    const [textoReinicio, setTextoReinicio] = useState("");

    useEffect(() => {
        recibido.current = performance.now();
    }, [reloj.instante, reloj.medido]);

    useEffect(() => {
        if (!reloj.avanza) {
            return;
        }
        const t = window.setInterval(() => setPulso((n) => n + 1), 1000);
        return () => window.clearInterval(t);
    }, [reloj.avanza]);

    const extraMs = reloj.avanza ? (performance.now() - recibido.current) * reloj.velocidad : 0;
    const instante = reloj.instante ? new Date(new Date(reloj.instante).getTime() + extraMs) : null;
    const hora = instante
        ? instante.toLocaleTimeString("es-AR", { hour: "2-digit", minute: "2-digit", second: "2-digit", timeZone: reloj.zona })
        : "--:--:--";
    const fecha = instante
        ? instante.toLocaleDateString("es-AR", { weekday: "long", day: "numeric", month: "long", year: "numeric", timeZone: reloj.zona })
        : "Sin corrida activa";
    const maxUnidad = reloj.unidades.find((u) => u.valor === unidad)?.max ?? 1;
    const sinCorrida = reloj.corrida_id === null;
    const local = reloj.local;

    const estadoColor =
        reloj.avanza ? "bg-emerald-100 text-emerald-800" : reloj.estado === "pausado" ? "bg-amber-100 text-amber-800" : "bg-gray-100 text-gray-700";

    return (
        <div className={compacto ? "space-y-2" : "space-y-4"}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p className={`font-semibold tabular-nums text-gray-800 ${compacto ? "text-2xl" : "text-4xl"}`} aria-live="off">
                        <Clock className={`mr-1 inline align-baseline text-gray-400 ${compacto ? "size-5" : "size-7"}`} aria-hidden="true" />
                        {hora}
                    </p>
                    <p className="text-sm text-gray-600 first-letter:uppercase">{fecha}</p>
                </div>
                <div className="flex flex-col items-end gap-1 text-xs">
                    <span className={`rounded-full px-2 py-0.5 font-semibold ${estadoColor}`} role="status">
                        {reloj.avanza ? `Avanzando ×${reloj.velocidad}` : reloj.estado_texto}
                    </span>
                    {local && (
                        <span
                            className={`rounded-full px-2 py-0.5 font-semibold ${local.abierto ? "bg-emerald-50 text-emerald-700" : "bg-gray-100 text-gray-600"}`}
                            title={local.franja_hoy ? `Horario de hoy: ${local.franja_hoy}` : (local.motivo ?? undefined)}
                        >
                            Local {local.texto.toLowerCase()}
                            {local.proximo_cambio_texto ? ` · ${local.proximo_cambio_texto}` : ""}
                        </span>
                    )}
                </div>
            </div>
            {reloj.espera && <p className="rounded-lg bg-amber-50 px-3 py-1.5 text-xs text-amber-800">{reloj.espera}.</p>}
            {local && !local.abierto && local.motivo && !compacto && (
                <p className="text-xs text-gray-500">Motivo: {local.motivo}. Con el local cerrado no se generan operaciones.</p>
            )}

            <dl className={`grid gap-2 text-xs ${compacto ? "grid-cols-2" : "grid-cols-2 sm:grid-cols-4"}`}>
                <Dato titulo="Tiempo real transcurrido" valor={duracion(reloj.real_ms)} ayuda="Tiempo real con el reloj en marcha (reloj monótono del motor)." />
                <Dato
                    titulo="Tiempo virtual transcurrido"
                    valor={duracion(reloj.virtual_ms)}
                    ayuda={`Avance normal ${duracion(reloj.virtual_normal_ms)} + avances manuales ${duracion(reloj.avance_manual_ms)}.`}
                />
                {!compacto && <Dato titulo="Inicio de la corrida" valor={fechaHora(reloj.inicio, reloj.zona)} />}
                {!compacto && <Dato titulo="Zona horaria" valor={reloj.zona.replace("America/Argentina/", "")} ayuda={reloj.zona} />}
            </dl>

            {!sinCorrida && (
                <div className="flex flex-wrap items-center gap-2">
                    {reloj.estado === "corriendo" && (
                        <Boton onClick={() => onAccion("pausar")} deshabilitado={ocupado} icono={<Pause className="size-4" />} texto="Pausar" />
                    )}
                    {reloj.estado === "pausado" && (
                        <Boton onClick={() => onAccion("reanudar")} deshabilitado={ocupado} icono={<Play className="size-4" />} texto="Reanudar" primario />
                    )}
                    {reloj.estado === "detenido" && (
                        <Boton onClick={() => onAccion("iniciar")} deshabilitado={ocupado} icono={<Play className="size-4" />} texto="Iniciar" primario />
                    )}
                    {!compacto && reloj.estado !== "detenido" && (
                        <Boton onClick={() => onAccion("detener")} deshabilitado={ocupado} icono={<Square className="size-4" />} texto="Detener" />
                    )}
                    {!compacto && (
                        <Boton
                            onClick={() => setConfirmarReinicio(true)}
                            deshabilitado={ocupado}
                            icono={<RotateCcw className="size-4" />}
                            texto="Reiniciar"
                            titulo="Vuelve a la fecha inicial de la corrida (solo si todavía no tiene operaciones)."
                        />
                    )}
                    <label className="ml-auto flex items-center gap-1.5 text-sm text-gray-600">
                        Velocidad
                        <select
                            value={reloj.velocidad}
                            onChange={(e) => onAccion("velocidad", { valor: Number(e.target.value) })}
                            disabled={ocupado}
                            className="h-9 rounded-lg border border-gray-300 px-2 text-sm"
                            title="Segundos virtuales por segundo real (no cambia el intervalo técnico del motor)"
                        >
                            {reloj.velocidades.map((v) => (
                                <option key={v} value={v}>
                                    ×{v}
                                </option>
                            ))}
                        </select>
                    </label>
                </div>
            )}

            {!sinCorrida && (
                <form
                    className="flex flex-wrap items-center gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        onAccion("avanzar", { unidad, cantidad });
                    }}
                >
                    <span className="text-sm text-gray-600">Avanzar</span>
                    <input
                        type="number"
                        min={1}
                        max={maxUnidad}
                        value={cantidad}
                        onChange={(e) => setCantidad(Math.max(1, Math.min(maxUnidad, Number(e.target.value) || 1)))}
                        className="h-9 w-20 rounded-lg border border-gray-300 px-2 text-sm tabular-nums"
                        aria-label="Cantidad a avanzar"
                    />
                    <select value={unidad} onChange={(e) => setUnidad(e.target.value)} className="h-9 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Unidad">
                        {reloj.unidades.map((u) => (
                            <option key={u.valor} value={u.valor}>
                                {u.texto}
                            </option>
                        ))}
                    </select>
                    <Boton tipo="submit" deshabilitado={ocupado} icono={<FastForward className="size-4" />} texto="Avanzar" />
                    {!compacto && (
                        <p className="w-full text-xs text-gray-500">
                            Salta el período, procesa en orden los vencimientos y deja un resumen. No genera las operaciones del período salteado.
                        </p>
                    )}
                </form>
            )}

            {confirmarReinicio && (
                <div className="fixed inset-0 z-[100] flex items-center justify-center bg-gray-900/50 p-4">
                    <div role="dialog" aria-modal="true" aria-labelledby="titulo-reinicio-reloj" className="w-full max-w-sm rounded-2xl bg-white p-5 shadow-theme-lg">
                        <h2 id="titulo-reinicio-reloj" className="text-lg font-semibold text-gray-800">
                            Reiniciar el reloj
                        </h2>
                        <p className="mt-1 text-sm text-gray-600">
                            El reloj vuelve a la fecha inicial de la corrida y queda en pausa. Solo es posible si la corrida todavía no tiene operaciones.
                        </p>
                        <input
                            value={textoReinicio}
                            onChange={(e) => setTextoReinicio(e.target.value)}
                            placeholder="Escribí REINICIAR"
                            className="mt-3 h-10 w-full rounded-lg border border-gray-300 px-3 font-mono"
                            aria-label="Confirmación"
                            autoFocus
                        />
                        <div className="mt-4 flex justify-end gap-2">
                            <button type="button" onClick={() => setConfirmarReinicio(false)} className="rounded-lg border border-gray-300 px-4 py-2 text-sm">
                                Cancelar
                            </button>
                            <button
                                type="button"
                                disabled={textoReinicio !== "REINICIAR"}
                                onClick={() => {
                                    onAccion("reiniciar", { confirmacion: textoReinicio });
                                    setConfirmarReinicio(false);
                                    setTextoReinicio("");
                                }}
                                className="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                            >
                                Reiniciar reloj
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

function Dato({ titulo, valor, ayuda }: { titulo: string; valor: string; ayuda?: string }) {
    return (
        <div className="rounded-lg bg-gray-50 px-2 py-1.5" title={ayuda}>
            <dt className="text-gray-500">{titulo}</dt>
            <dd className="font-semibold tabular-nums text-gray-800">{valor}</dd>
        </div>
    );
}

export function Boton({
    onClick,
    icono,
    texto,
    primario = false,
    peligro = false,
    deshabilitado = false,
    titulo,
    tipo = "button",
}: {
    onClick?: () => void;
    icono?: React.ReactNode;
    texto: string;
    primario?: boolean;
    peligro?: boolean;
    deshabilitado?: boolean;
    titulo?: string;
    tipo?: "button" | "submit";
}) {
    return (
        <button
            type={tipo}
            onClick={onClick}
            title={titulo}
            disabled={deshabilitado}
            className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-50 ${
                primario
                    ? "bg-brand-500 text-white hover:bg-brand-600"
                    : peligro
                      ? "bg-red-600 text-white hover:bg-red-700"
                      : "border border-gray-300 bg-white text-gray-700 hover:bg-gray-50"
            }`}
        >
            {icono}
            {texto}
        </button>
    );
}
