/** Un evento del simulador (panel flotante y Centro de simulación). */
import { Link } from "@inertiajs/react";
import type { Evento } from "./tipos";

/** Identidad visual de cada actor (color e iniciales). */
const ACTORES: Record<string, string> = {
    Administración: "bg-gray-700 text-white",
    "Técnico 1": "bg-sky-600 text-white",
    "Técnico 2": "bg-violet-600 text-white",
    "Vendedor 1": "bg-emerald-600 text-white",
    Recepción: "bg-amber-500 text-white",
    Motor: "bg-slate-500 text-white",
    Sistema: "bg-slate-400 text-white",
};

const CATEGORIAS: Record<string, string> = {
    recepcion: "Recepción",
    reparacion: "Reparación",
    venta: "Venta",
    mercaderia: "Mercadería",
    correccion: "Corrección",
    sistema: "Sistema",
    vencimiento: "Vencimiento",
};

const TIPOS: Record<string, string> = {
    reloj: "Reloj",
    calendario: "Calendario",
    corrida: "Corrida",
    punto: "Punto de control",
    vencimiento: "Vencimiento",
};

const iniciales = (n: string) =>
    n
        .split(" ")
        .map((p) => p[0])
        .join("")
        .slice(0, 2)
        .toUpperCase();

export default function FilaEvento({ ev, onNavegar }: { ev: Evento; onNavegar?: () => void }) {
    const fallo = ev.tipo === "error" || ev.tipo === "rechazo";
    return (
        <li
            className={`flex gap-3 rounded-xl border p-3 ${fallo ? "border-red-100 bg-red-50/40" : "border-gray-100"}`}
        >
            <span
                className={`flex size-9 shrink-0 items-center justify-center rounded-full text-xs font-bold ${ACTORES[ev.actor] ?? "bg-gray-400 text-white"}`}
                aria-hidden="true"
            >
                {iniciales(ev.actor)}
            </span>
            <div className="min-w-0 flex-1 text-sm">
                <p className="flex flex-wrap items-baseline justify-between gap-x-2">
                    <span className="font-semibold text-gray-800">
                        {ev.actor}{" "}
                        <span className="text-xs font-normal text-gray-500">
                            · {ev.rol_texto}
                        </span>
                    </span>
                    <span
                        className="text-xs text-gray-500"
                        title={
                            ev.registrado
                                ? `Registrado: ${ev.registrado}`
                                : undefined
                        }
                    >
                        {ev.tipo === "motor" || (ev.tipo === "error" && !ev.ciclo_id)
                            ? ev.registrado
                            : `${ev.dia} ${ev.hora}`}
                    </span>
                </p>
                <p className={fallo ? "text-red-800" : "text-gray-700"}>
                    {ev.accion}
                </p>
                <p className="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-gray-500">
                    <span className="rounded bg-gray-100 px-1.5 py-0.5 font-medium text-gray-600">
                        {TIPOS[ev.tipo] ?? CATEGORIAS[ev.categoria] ?? ev.categoria}
                    </span>
                    {ev.entidad}
                    {ev.referencia &&
                        (ev.enlace ? (
                            <Link
                                href={ev.enlace}
                                className="font-mono font-medium text-brand-600 hover:underline"
                                onClick={onNavegar}
                            >
                                {ev.referencia}
                            </Link>
                        ) : (
                            <span className="font-mono">{ev.referencia}</span>
                        ))}
                    {ev.duracion_ms !== null && ev.tipo === "operacion" && (
                        <span>· {ev.duracion_ms} ms</span>
                    )}
                </p>
                {ev.resultado && (
                    <p className="mt-1 rounded-md bg-gray-50 px-2 py-1 text-xs text-gray-700">
                        {ev.resultado}
                    </p>
                )}
                {ev.error && ev.error !== ev.resultado && (
                    <p className="mt-1 break-words rounded-md bg-red-50 px-2 py-1 text-xs text-red-700">
                        {ev.error}
                    </p>
                )}
            </div>
        </li>
    );
}

