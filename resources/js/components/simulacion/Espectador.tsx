/**
 * Centro de simulación — bloque 4 (R10): espectador del personal virtual.
 *
 * 14. Espectador: vista general del personal (quién trabaja, espera, falta o necesita ayuda;
 *     sectores sobrecargados), actividad individual de un empleado (ficha, tarea actual,
 *     historial filtrable) y la reconstrucción paso a paso de cada actividad sobre una réplica
 *     de la pantalla de MobilPro que usa esa tarea, con un cursor simulado.
 *
 * Todo sigue al reloj virtual: «en vivo» se actualiza solo; con un momento elegido se ve el
 * estado en esa hora virtual. Es de solo lectura: el espectador nunca modifica datos (para
 * intervenir está la sección de Intervenciones). La reconstrucción es una simulación visual
 * armada con los registros del motor, no una grabación de pantalla.
 */
import { ChevronLeft, ChevronRight, Eye, HelpCircle, MousePointer2, Pause, Play, Radio, SkipBack, SkipForward } from "lucide-react";
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from "react";
import { route } from "ziggy-js";
import { Panel } from "@/components/graficos/Graficos";
import { Boton } from "@/components/simulacion/RelojSimulacion";
import { moneda, pedirJson } from "@/components/simulacion/tipos";

// ------------------------------------------------------------------ Tipos

type Opcion = { valor: string; texto: string };

type FilaTarea = {
    id: number;
    tipo: string;
    texto: string;
    verbo: string;
    pantalla: string;
    estado: string;
    estado_texto: string;
    referencia: string | null;
    inicio: string;
    fin: string | null;
    fin_previsto: string | null;
    minutos: number | null;
    minutos_estimados: number | null;
    con_error: boolean;
    ayuda: boolean;
    resultado: string | null;
    importe: string | null;
    progreso: number | null;
    empleado_id: number;
    empleado?: string;
};

type EmpleadoVista = {
    id: number;
    nombre: string;
    rol: string;
    rol_texto: string;
    especialidades: string;
    estado: "trabajando" | "ayuda" | "libre" | "ausente" | "fuera" | "licencia";
    estado_texto: string;
    actividad: string;
    sector: string;
    tarea: FilaTarea | null;
    minutos_hoy: number;
    minutos_corrida: number;
    tareas_hechas: number;
    productividad: number | null;
    pendientes: number;
    ultima: FilaTarea | null;
    empleados_pausados: boolean;
    asistencia: string | null;
};

type RelojVista = { ahora: string; momento: string; en_vivo: boolean; estado: string; velocidad: number; inicio: string; corrida: { id: number; codigo: string; nombre: string } | null };
type General = {
    reloj: RelojVista;
    empleados: EmpleadoVista[];
    conteo: { clave: string; texto: string; cantidad: number }[];
    sectores: { clave: string; texto: string; personas: number; ocupadas: number; ayuda: number; cola: number; espera_max_min: number | null; sobrecargado: boolean; motivo: string | null }[];
    aviso: string;
    tipos: Opcion[];
};
type Ficha = EmpleadoVista & { capacidades: string[]; estado_laboral: string; horario_hoy: string | null; experiencia_meses: number };
type DetalleEmpleado = { reloj: RelojVista; empleado: Ficha; actual: FilaTarea | null; recientes: FilaTarea[]; siguiente: FilaTarea | null; aviso: string };

type Campo = { clave: string; etiqueta: string; valor: string };
type Paso = { tipo: string; titulo: string; texto: string; hora: string; objetivo: string; campos: string[]; codigo: string | null; numero: number };
type Escena = {
    tipo: string;
    verbo: string;
    pantalla: string;
    titulo: string;
    sector: string;
    campos: Campo[];
    tabla: { titulo: string; columnas: string[]; filas: (string | number)[][] } | null;
    enlace: { texto: string; url: string } | null;
    suficiente: boolean;
};
type Actividad = { reloj: RelojVista; empleado: { id: number; nombre: string; rol: string }; tarea: FilaTarea; escena: Escena; pasos: Paso[]; anterior: FilaTarea | null; siguiente: FilaTarea | null; aviso: string };
type Historial = { filas: FilaTarea[]; total: number; pagina: number; paginas: number; minutos: number };

const COLOR_ESTADO: Record<EmpleadoVista["estado"], string> = {
    trabajando: "bg-emerald-50 text-emerald-700 border-emerald-200",
    ayuda: "bg-red-50 text-red-700 border-red-200",
    libre: "bg-sky-50 text-sky-700 border-sky-200",
    ausente: "bg-amber-50 text-amber-800 border-amber-200",
    fuera: "bg-gray-50 text-gray-600 border-gray-200",
    licencia: "bg-gray-50 text-gray-500 border-gray-200",
};

const horasMin = (m: number) => (m >= 60 ? `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, "0")} min` : `${m} min`);
const corta = (s: string | null) => (s ? s.slice(5).replace("-", "/").replace(" ", " · ") : "—");

/** «2026-12-07T10:30» ± minutos, en hora local del reloj (sin zonas: es solo aritmética de texto). */
function mover(momento: string, minutos: number): string {
    const [f, h] = momento.split("T");
    const [a, m, d] = f.split("-").map(Number);
    const [hh, mm] = h.split(":").map(Number);
    const t = new Date(Date.UTC(a, m - 1, d, hh, mm) + minutos * 60000);
    return t.toISOString().slice(0, 16);
}

// ------------------------------------------------------------------ 14. Espectador

export function SeccionEspectador({ version }: { version: number }) {
    const [momento, setMomento] = useState<string>(""); // "" = en vivo
    const [general, setGeneral] = useState<General | null>(null);
    const [elegido, setElegido] = useState<number | null>(null);
    const [tareaElegida, setTareaElegida] = useState<number | null>(null); // desde el historial
    const [error, setError] = useState<string | null>(null);

    const cargar = useCallback(async () => {
        const r = await pedirJson<General>(route("panel.simulacion.espectador", momento ? { momento } : {}));
        if (r.ok) {
            setGeneral(r.datos);
            setError(null);
        } else {
            setError(r.error);
        }
    }, [momento]);

    useEffect(() => {
        cargar();
        if (momento) return;
        const t = window.setInterval(() => document.visibilityState === "visible" && cargar(), 3000);
        return () => window.clearInterval(t);
    }, [cargar, momento, version]);

    const r = general?.reloj;
    const irA = (m: string) => {
        if (!r) return;
        if (m >= r.ahora) {
            setMomento("");
        } else {
            setMomento(m < r.inicio ? r.inicio : m);
        }
    };

    return (
        <Panel
            titulo="14. Espectador del personal"
            ayuda="Qué hace cada empleado virtual según el reloj de la simulación. Solo observa: para cambiar algo usá «Intervenciones»."
        >
            {error && <p className="mb-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{error}</p>}
            {!general || !r ? (
                <p className="text-sm text-gray-500">{error ? "" : "Cargando…"}</p>
            ) : (
                <div className="space-y-4">
                    {/* Seguimiento temporal sincronizado con el reloj virtual */}
                    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 p-2 text-sm">
                        {r.en_vivo ? (
                            <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">
                                <Radio className="size-3.5" /> En vivo
                            </span>
                        ) : (
                            <span className="rounded-full bg-violet-50 px-2 py-0.5 text-xs font-semibold text-violet-700">Momento anterior</span>
                        )}
                        <span className="tabular-nums text-gray-700">Hora virtual {r.momento.replace("T", " ")}</span>
                        <span className="text-xs text-gray-500">({r.corrida ? `${r.corrida.codigo} · ` : ""}reloj {r.estado}, ×{r.velocidad})</span>
                        <span className="ml-auto flex flex-wrap items-center gap-1">
                            <button type="button" className="rounded border border-gray-300 bg-white px-2 py-0.5 text-xs" onClick={() => irA(mover(r.momento, -60))}>
                                −1 h
                            </button>
                            <button type="button" className="rounded border border-gray-300 bg-white px-2 py-0.5 text-xs" onClick={() => irA(mover(r.momento, -15))}>
                                −15 min
                            </button>
                            <input
                                type="datetime-local"
                                aria-label="Ver el momento"
                                min={r.inicio}
                                max={r.ahora}
                                value={r.momento}
                                onChange={(e) => e.target.value && irA(e.target.value)}
                                className="h-7 rounded border border-gray-300 bg-white px-1 text-xs"
                            />
                            <button type="button" className="rounded border border-gray-300 bg-white px-2 py-0.5 text-xs disabled:opacity-40" disabled={r.en_vivo} onClick={() => irA(mover(r.momento, 15))}>
                                +15 min
                            </button>
                            <button type="button" className="rounded border border-gray-300 bg-white px-2 py-0.5 text-xs disabled:opacity-40" disabled={r.en_vivo} onClick={() => irA(mover(r.momento, 60))}>
                                +1 h
                            </button>
                            <Boton onClick={() => setMomento("")} deshabilitado={r.en_vivo} texto="Volver a en vivo" />
                        </span>
                    </div>

                    <VistaGeneral
                        g={general}
                        elegido={elegido}
                        elegir={(id) => {
                            setElegido(id);
                            setTareaElegida(null);
                        }}
                    />
                    {elegido !== null && (
                        <ActividadIndividual
                            key={`${elegido}-${tareaElegida ?? ""}`}
                            id={elegido}
                            tareaInicial={tareaElegida}
                            momento={momento}
                            refresco={general.reloj.momento}
                            empleados={general.empleados}
                            elegir={(id) => {
                                setElegido(id);
                                setTareaElegida(null);
                            }}
                            irA={irA}
                        />
                    )}
                    <HistorialActividades empleados={general.empleados} tipos={general.tipos} version={version} momento={momento} onVer={(t) => {
                            setElegido(t.empleado_id);
                            setTareaElegida(t.id);
                        }}
                    />
                    <p className="text-xs text-gray-500">{general.aviso}</p>
                </div>
            )}
        </Panel>
    );
}

// ------------------------------------------------------------------ Vista general

function VistaGeneral({ g, elegido, elegir }: { g: General; elegido: number | null; elegir: (id: number) => void }) {
    if (g.empleados.length === 0) {
        return <p className="text-sm text-gray-500">No hay empleados virtuales. Crealos en «Empleados virtuales».</p>;
    }
    return (
        <div className="space-y-3">
            <div className="flex flex-wrap gap-2">
                {g.conteo
                    .filter((c) => c.cantidad > 0 || ["trabajando", "libre", "ayuda"].includes(c.clave))
                    .map((c) => (
                        <span key={c.clave} className={`rounded-full border px-2.5 py-0.5 text-xs font-medium ${COLOR_ESTADO[c.clave as EmpleadoVista["estado"]] ?? ""}`}>
                            {c.texto}: {c.cantidad}
                        </span>
                    ))}
            </div>
            <div className="grid gap-2 md:grid-cols-3">
                {g.sectores.map((s) => (
                    <div key={s.clave} className={`rounded-xl border p-2.5 text-xs ${s.sobrecargado ? "border-red-200 bg-red-50" : "border-gray-200"}`}>
                        <p className="font-semibold text-gray-700">{s.texto}</p>
                        <p className="text-gray-600">
                            {s.ocupadas}/{s.personas} ocupados · {s.cola} en espera{s.espera_max_min !== null && ` (máx. ${s.espera_max_min} min)`}
                            {s.ayuda > 0 && ` · ${s.ayuda} pide ayuda`}
                        </p>
                        {s.sobrecargado && <p className="mt-0.5 font-medium text-red-700">Sobrecargado: {s.motivo}</p>}
                    </div>
                ))}
            </div>
            <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                {g.empleados.map((e) => (
                    <li key={e.id}>
                        <button
                            type="button"
                            onClick={() => elegir(e.id)}
                            aria-pressed={elegido === e.id}
                            className={`w-full rounded-xl border p-3 text-left transition hover:border-brand-300 ${elegido === e.id ? "border-brand-500 ring-2 ring-brand-100" : "border-gray-200"}`}
                        >
                            <span className="flex items-start justify-between gap-2">
                                <span>
                                    <span className="block text-sm font-semibold text-gray-800">{e.nombre}</span>
                                    <span className="block text-xs text-gray-500">
                                        {e.rol_texto} · {e.especialidades}
                                    </span>
                                </span>
                                <span className={`shrink-0 rounded-full border px-2 py-0.5 text-xs font-medium ${COLOR_ESTADO[e.estado]}`}>{e.estado_texto}</span>
                            </span>
                            <span className="mt-2 block text-sm text-gray-700">{e.actividad}</span>
                            {e.tarea?.progreso !== null && e.tarea?.progreso !== undefined && (
                                <span className="mt-1 block h-1.5 rounded-full bg-gray-100">
                                    <span className="block h-1.5 rounded-full bg-brand-500" style={{ width: `${Math.min(100, e.tarea.progreso)}%` }} />
                                </span>
                            )}
                            <span className="mt-1.5 block text-xs text-gray-500">
                                Hoy {horasMin(e.minutos_hoy)} · {e.tareas_hechas} tareas · {e.productividad === null ? "—" : `${e.productividad.toLocaleString("es-AR")} tareas/h`}
                                {e.pendientes > 0 && ` · ${e.pendientes} pendientes`}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

// ------------------------------------------------------------------ Actividad individual

function ActividadIndividual({
    id,
    tareaInicial,
    momento,
    refresco,
    empleados,
    elegir,
    irA,
}: {
    id: number;
    tareaInicial: number | null;
    momento: string;
    refresco: string;
    empleados: EmpleadoVista[];
    elegir: (id: number) => void;
    irA: (m: string) => void;
}) {
    const [d, setD] = useState<DetalleEmpleado | null>(null);
    const [tareaId, setTareaId] = useState<number | null>(tareaInicial);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        pedirJson<DetalleEmpleado>(route("panel.simulacion.espectador.empleado", { empleado: id, ...(momento ? { momento } : {}) })).then((r) => {
            if (r.ok) {
                setD(r.datos);
                setError(null);
            } else {
                setError(r.error);
            }
        });
    }, [id, momento, refresco]);

    // Por defecto se reconstruye la tarea actual (o la última hecha).
    const porDefecto = d?.actual?.id ?? d?.recientes[0]?.id ?? null;
    const mostrada = tareaId ?? porDefecto;
    const pos = empleados.findIndex((e) => e.id === id);

    if (error) return <p className="text-sm text-red-700">{error}</p>;
    if (!d) return <p className="text-sm text-gray-500">Cargando la actividad…</p>;
    const e = d.empleado;

    return (
        <div className="space-y-3 rounded-xl border border-brand-200 p-3">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h4 className="text-base font-semibold text-gray-800">
                        {e.nombre} <span className={`ml-1 rounded-full border px-2 py-0.5 align-middle text-xs font-medium ${COLOR_ESTADO[e.estado]}`}>{e.estado_texto}</span>
                    </h4>
                    <p className="text-xs text-gray-500">
                        {e.rol_texto} · {e.especialidades} · {Math.round(e.experiencia_meses / 12)} años de experiencia · horario de hoy {e.horario_hoy ?? "no trabaja"}
                    </p>
                    <p className="text-xs text-gray-500">Puede: {e.capacidades.join(", ")}</p>
                </div>
                <div className="flex items-center gap-1">
                    <button type="button" aria-label="Empleado anterior" disabled={pos <= 0} onClick={() => elegir(empleados[pos - 1].id)} className="rounded border border-gray-300 p-1 disabled:opacity-40">
                        <ChevronLeft className="size-4" />
                    </button>
                    <select value={id} onChange={(x) => elegir(Number(x.target.value))} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Cambiar de empleado">
                        {empleados.map((x) => (
                            <option key={x.id} value={x.id}>
                                {x.nombre}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        aria-label="Empleado siguiente"
                        disabled={pos < 0 || pos >= empleados.length - 1}
                        onClick={() => elegir(empleados[pos + 1].id)}
                        className="rounded border border-gray-300 p-1 disabled:opacity-40"
                    >
                        <ChevronRight className="size-4" />
                    </button>
                </div>
            </div>
            <div className="grid gap-2 text-sm sm:grid-cols-4">
                <Dato titulo="Ahora" valor={e.actividad} />
                <Dato titulo="Trabajado hoy" valor={horasMin(e.minutos_hoy)} />
                <Dato titulo="Trabajado en la corrida" valor={horasMin(e.minutos_corrida)} />
                <Dato titulo="Productividad" valor={e.productividad === null ? "—" : `${e.productividad.toLocaleString("es-AR")} tareas/h · ${e.tareas_hechas} hechas`} />
            </div>

            {mostrada !== null ? (
                <Reconstruccion tareaId={mostrada} momento={momento} refresco={refresco} onCambiar={setTareaId} irA={irA} />
            ) : (
                <p className="text-sm text-gray-500">Todavía no hizo ninguna tarea en esta corrida.</p>
            )}

            <div>
                <p className="mb-1 text-xs font-semibold text-gray-600">Actividades recientes (elegí una para reconstruirla)</p>
                <ListaTareas filas={d.recientes} activa={mostrada} onElegir={(t) => setTareaId(t.id)} />
            </div>
            <p className="text-xs text-gray-500">{d.aviso}</p>
        </div>
    );
}

function Dato({ titulo, valor }: { titulo: string; valor: string }) {
    return (
        <div className="rounded-lg bg-gray-50 px-2.5 py-1.5">
            <p className="text-xs text-gray-500">{titulo}</p>
            <p className="font-medium text-gray-800">{valor}</p>
        </div>
    );
}

function ListaTareas({ filas, activa, onElegir, conEmpleado = false }: { filas: FilaTarea[]; activa?: number | null; onElegir: (t: FilaTarea) => void; conEmpleado?: boolean }) {
    if (filas.length === 0) return <p className="text-sm text-gray-500">Sin actividades.</p>;
    return (
        <div className="overflow-x-auto">
            <table className="w-full min-w-[44rem] text-sm">
                <thead className="text-left text-xs text-gray-500">
                    <tr>
                        <th className="p-1.5">Inicio</th>
                        {conEmpleado && <th className="p-1.5">Empleado</th>}
                        <th className="p-1.5">Actividad</th>
                        <th className="p-1.5">Referencia</th>
                        <th className="p-1.5">Resultado</th>
                        <th className="p-1.5 text-right">Duración</th>
                        <th className="p-1.5" />
                    </tr>
                </thead>
                <tbody>
                    {filas.map((t) => (
                        <tr key={t.id} className={`border-t border-gray-100 ${activa === t.id ? "bg-brand-50/40" : ""}`}>
                            <td className="p-1.5 tabular-nums text-xs text-gray-600">{corta(t.inicio)}</td>
                            {conEmpleado && <td className="p-1.5">{t.empleado ?? "—"}</td>}
                            <td className="p-1.5">
                                {t.texto}
                                {t.con_error && <span className="ml-1 rounded bg-red-50 px-1 text-xs text-red-700">error</span>}
                                {t.ayuda && <span className="ml-1 rounded bg-amber-50 px-1 text-xs text-amber-800">pidió ayuda</span>}
                            </td>
                            <td className="p-1.5 font-mono text-xs">{t.referencia ?? "—"}</td>
                            <td className="p-1.5 text-xs text-gray-700">
                                <span className="text-gray-400">{t.estado_texto} · </span>
                                {t.resultado ?? "—"}
                                {t.importe && ` · ${moneda(t.importe)}`}
                            </td>
                            <td className="p-1.5 text-right tabular-nums text-xs">{t.minutos !== null ? `${t.minutos} min` : t.progreso !== null ? `${t.progreso} %` : "—"}</td>
                            <td className="p-1.5">
                                <button type="button" onClick={() => onElegir(t)} className="inline-flex items-center gap-1 text-xs text-brand-600 hover:underline">
                                    <Eye className="size-3.5" /> Ver
                                </button>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

// ------------------------------------------------------------------ Reconstrucción paso a paso

function Reconstruccion({ tareaId, momento, refresco, onCambiar, irA }: { tareaId: number; momento: string; refresco: string; onCambiar: (id: number) => void; irA: (m: string) => void }) {
    const [a, setA] = useState<Actividad | null>(null);
    const [paso, setPaso] = useState(0);
    const [reproduciendo, setReproduciendo] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const ultimaTarea = useRef<number | null>(null);

    useEffect(() => {
        pedirJson<Actividad>(route("panel.simulacion.espectador.actividad", { tarea: tareaId, ...(momento ? { momento } : {}) })).then((r) => {
            if (r.ok) {
                setA(r.datos);
                setError(null);
                // Otra tarea: empieza desde el primer paso. La misma (refresco en vivo): se queda en el último si se estaba siguiendo.
                if (ultimaTarea.current !== tareaId) {
                    setPaso(0);
                    ultimaTarea.current = tareaId;
                }
            } else {
                setError(r.error);
            }
        });
    }, [tareaId, momento, refresco]);

    useEffect(() => {
        if (!reproduciendo || !a) return;
        if (paso >= a.pasos.length - 1) {
            setReproduciendo(false);
            return;
        }
        const t = window.setTimeout(() => setPaso((p) => Math.min(p + 1, a.pasos.length - 1)), 1600);
        return () => window.clearTimeout(t);
    }, [reproduciendo, paso, a]);

    if (error) return <p className="text-sm text-red-700">{error}</p>;
    if (!a) return <p className="text-sm text-gray-500">Armando la reconstrucción…</p>;
    const actual = a.pasos[Math.min(paso, a.pasos.length - 1)];

    return (
        <div className="space-y-2">
            <p className="flex items-center gap-1.5 rounded-lg bg-violet-50 px-2.5 py-1.5 text-xs text-violet-800">
                <MousePointer2 className="size-3.5 shrink-0" /> {a.aviso}
            </p>
            <div className="grid gap-3 lg:grid-cols-5">
                <div className="lg:col-span-3">
                    <PantallaReplica escena={a.escena} paso={actual} />
                </div>
                <div className="space-y-2 lg:col-span-2">
                    <div className="flex flex-wrap items-center gap-1">
                        <button type="button" aria-label="Paso anterior" onClick={() => setPaso((p) => Math.max(0, p - 1))} disabled={paso === 0} className="rounded border border-gray-300 p-1 disabled:opacity-40">
                            <ChevronLeft className="size-4" />
                        </button>
                        <Boton
                            onClick={() => {
                                if (paso >= a.pasos.length - 1) setPaso(0);
                                setReproduciendo((x) => !x);
                            }}
                            icono={reproduciendo ? <Pause className="size-4" /> : <Play className="size-4" />}
                            texto={reproduciendo ? "Pausar" : "Reproducir"}
                        />
                        <button
                            type="button"
                            aria-label="Paso siguiente"
                            onClick={() => setPaso((p) => Math.min(a.pasos.length - 1, p + 1))}
                            disabled={paso >= a.pasos.length - 1}
                            className="rounded border border-gray-300 p-1 disabled:opacity-40"
                        >
                            <ChevronRight className="size-4" />
                        </button>
                        <span className="text-xs text-gray-500">
                            Paso {paso + 1} de {a.pasos.length}
                        </span>
                    </div>
                    <ol className="max-h-80 space-y-1 overflow-y-auto pr-1">
                        {a.pasos.map((p, k) => (
                            <li key={k}>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setReproduciendo(false);
                                        setPaso(k);
                                    }}
                                    className={`w-full rounded-lg border px-2 py-1 text-left text-xs ${k === paso ? "border-brand-400 bg-brand-50/50" : k < paso ? "border-gray-100 text-gray-500" : "border-gray-100"}`}
                                >
                                    <span className="flex justify-between gap-2">
                                        <span className="font-semibold text-gray-700">
                                            {p.numero}. {p.titulo}
                                        </span>
                                        <span className="tabular-nums text-gray-400">{p.hora.slice(11)}</span>
                                    </span>
                                    <span className="block text-gray-700">{p.texto}</span>
                                </button>
                            </li>
                        ))}
                    </ol>
                    <div className="flex flex-wrap gap-1">
                        <Boton deshabilitado={!a.anterior} onClick={() => a.anterior && onCambiar(a.anterior.id)} icono={<SkipBack className="size-4" />} texto="Actividad anterior" />
                        <Boton deshabilitado={!a.siguiente} onClick={() => a.siguiente && onCambiar(a.siguiente.id)} icono={<SkipForward className="size-4" />} texto="Actividad siguiente" />
                        <Boton onClick={() => irA(a.tarea.inicio.replace(" ", "T"))} titulo="Lleva la vista general a la hora en que empezó esta actividad" texto="Ver el local en ese momento" />
                    </div>
                </div>
            </div>
        </div>
    );
}

/** Réplica de la pantalla de MobilPro que usa la tarea, con el cursor simulado sobre el paso actual. */
function PantallaReplica({ escena, paso }: { escena: Escena; paso: Paso }) {
    const caja = useRef<HTMLDivElement>(null);
    const objetivos = useRef<Record<string, HTMLElement | null>>({});
    const [cursor, setCursor] = useState<{ x: number; y: number } | null>(null);
    const resaltados = new Set(paso.campos.length > 0 ? paso.campos : [paso.objetivo]);

    useLayoutEffect(() => {
        const c = caja.current;
        const destino = objetivos.current[paso.objetivo] ?? objetivos.current[paso.campos[0] ?? ""] ?? objetivos.current.pantalla;
        if (!c || !destino) return;
        const a = c.getBoundingClientRect();
        const b = destino.getBoundingClientRect();
        setCursor({ x: b.left - a.left + Math.min(b.width - 8, 24), y: b.top - a.top + b.height / 2 });
    }, [paso, escena]);

    const ref = (k: string) => (el: HTMLElement | null) => {
        objetivos.current[k] = el;
    };

    return (
        <div ref={caja} className="relative overflow-hidden rounded-xl border border-gray-300 bg-white shadow-sm">
            <div ref={ref("pantalla")} className="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-3 py-1.5">
                <span className="flex gap-1">
                    <span className="size-2 rounded-full bg-gray-300" />
                    <span className="size-2 rounded-full bg-gray-300" />
                    <span className="size-2 rounded-full bg-gray-300" />
                </span>
                <span className="truncate text-xs text-gray-600">MobilPro (demo) · {escena.pantalla}</span>
                <span className="ml-auto rounded bg-violet-100 px-1.5 text-[10px] font-semibold uppercase text-violet-700">simulación visual</span>
            </div>
            <div className="space-y-3 p-3">
                <p className="text-sm font-semibold text-gray-800">{escena.titulo}</p>
                {!escena.suficiente && <p className="rounded bg-amber-50 px-2 py-1 text-xs text-amber-800">No hay datos suficientes para mostrar la pantalla completa de esta tarea: se muestra lo registrado.</p>}
                <div className="grid gap-2 sm:grid-cols-2">
                    {escena.campos.map((c) => (
                        <div
                            key={c.clave}
                            ref={ref(c.clave)}
                            className={`rounded-lg border px-2 py-1 transition ${resaltados.has(c.clave) ? "border-brand-400 bg-brand-50/50" : "border-gray-200"} ${c.clave === "resultado" ? "sm:col-span-2" : ""}`}
                        >
                            <p className="text-[11px] text-gray-500">{c.etiqueta}</p>
                            <p className="text-sm text-gray-800">{c.valor}</p>
                        </div>
                    ))}
                </div>
                {escena.tabla && (
                    <div className={`rounded-lg border ${resaltados.has("tabla") ? "border-brand-400" : "border-gray-200"}`} ref={ref("tabla")}>
                        <p className="border-b border-gray-100 px-2 py-1 text-xs font-medium text-gray-600">{escena.tabla.titulo}</p>
                        <table className="w-full text-xs">
                            <thead className="text-left text-gray-500">
                                <tr>
                                    {escena.tabla.columnas.map((c, k) => (
                                        <th key={k} className={`px-2 py-1 font-medium ${k > 0 ? "text-right" : ""}`}>
                                            {c}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {escena.tabla.filas.map((f, k) => (
                                    <tr key={k} className="border-t border-gray-50">
                                        {f.map((v, j) => (
                                            <td key={j} className={`px-2 py-1 ${j > 0 ? "text-right tabular-nums" : ""}`}>
                                                {v}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <div className="flex items-center justify-between gap-2">
                    <span ref={ref("resultado")} className={`rounded px-2 py-1 text-xs ${paso.objetivo === "resultado" ? "bg-emerald-50 text-emerald-700" : "text-gray-500"}`}>
                        {paso.tipo === "en_curso" ? "En curso…" : paso.tipo === "ayuda" ? "Esperando ayuda" : paso.titulo}
                    </span>
                    <span ref={ref("boton")} className={`rounded-lg px-3 py-1 text-xs font-medium ${paso.objetivo === "boton" ? "bg-brand-500 text-white" : "bg-gray-100 text-gray-500"}`}>
                        {paso.tipo === "ayuda" ? (
                            <span className="inline-flex items-center gap-1">
                                <HelpCircle className="size-3.5" /> Pedir ayuda
                            </span>
                        ) : (
                            "Guardar"
                        )}
                    </span>
                </div>
                {escena.enlace && (
                    <a href={escena.enlace.url} target="_blank" rel="noreferrer" className="block text-xs text-brand-600 hover:underline">
                        {escena.enlace.texto}
                    </a>
                )}
            </div>
            {cursor && (
                <MousePointer2
                    aria-hidden
                    className="pointer-events-none absolute size-5 fill-gray-900 text-white drop-shadow transition-all duration-700 ease-out"
                    style={{ left: cursor.x, top: cursor.y }}
                />
            )}
        </div>
    );
}

// ------------------------------------------------------------------ Historial

function HistorialActividades({ empleados, tipos, version, momento, onVer }: { empleados: EmpleadoVista[]; tipos: Opcion[]; version: number; momento: string; onVer: (t: FilaTarea) => void }) {
    const [f, setF] = useState({ empleado_id: "", tipo: "", resultado: "", desde: "", hasta: "" });
    const [pagina, setPagina] = useState(1);
    const [d, setD] = useState<Historial | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const params = { ...Object.fromEntries(Object.entries(f).filter(([, v]) => v !== "")), pagina };
        pedirJson<Historial>(route("panel.simulacion.espectador.historial", params)).then((r) => (r.ok ? (setD(r.datos), setError(null)) : setError(r.error)));
    }, [f, pagina, version, momento]);

    const poner = (k: keyof typeof f, v: string) => {
        setF({ ...f, [k]: v });
        setPagina(1);
    };
    const sel = "h-8 rounded-lg border border-gray-300 bg-white px-2 text-sm";
    const nombres = Object.fromEntries(empleados.map((e) => [e.id, e.nombre]));

    return (
        <details className="rounded-xl border border-gray-200 p-3">
            <summary className="cursor-pointer text-sm font-semibold text-gray-700">Historial de actividades{d ? ` (${d.total})` : ""}</summary>
            <div className="mt-2 space-y-2">
                <div className="flex flex-wrap items-end gap-2 text-xs text-gray-600">
                    <select value={f.empleado_id} onChange={(e) => poner("empleado_id", e.target.value)} className={sel} aria-label="Empleado">
                        <option value="">Todos los empleados</option>
                        {empleados.map((e) => (
                            <option key={e.id} value={e.id}>
                                {e.nombre}
                            </option>
                        ))}
                    </select>
                    <select value={f.tipo} onChange={(e) => poner("tipo", e.target.value)} className={sel} aria-label="Tipo de actividad">
                        <option value="">Todas las actividades</option>
                        {tipos.map((t) => (
                            <option key={t.valor} value={t.valor}>
                                {t.texto}
                            </option>
                        ))}
                    </select>
                    <select value={f.resultado} onChange={(e) => poner("resultado", e.target.value)} className={sel} aria-label="Resultado">
                        <option value="">Cualquier resultado</option>
                        <option value="completada">Completadas</option>
                        <option value="rechazada">Rechazadas o fallidas</option>
                        <option value="error">Con error</option>
                        <option value="ayuda">Pidió ayuda</option>
                        <option value="en_curso">En curso</option>
                    </select>
                    <label className="flex items-center gap-1">
                        Desde <input type="date" value={f.desde} onChange={(e) => poner("desde", e.target.value)} className={sel} />
                    </label>
                    <label className="flex items-center gap-1">
                        Hasta <input type="date" value={f.hasta} onChange={(e) => poner("hasta", e.target.value)} className={sel} />
                    </label>
                </div>
                {error && <p className="text-sm text-red-700">{error}</p>}
                {d && (
                    <>
                        <p className="text-xs text-gray-500">
                            {d.total} actividades · {horasMin(d.minutos)} de trabajo registrado
                        </p>
                        <ListaTareas filas={d.filas.map((t) => ({ ...t, empleado: t.empleado ?? nombres[t.empleado_id] }))} onElegir={onVer} conEmpleado />
                        {d.paginas > 1 && (
                            <div className="flex items-center gap-2 text-sm">
                                <button type="button" disabled={pagina <= 1} onClick={() => setPagina(pagina - 1)} className="rounded border px-2 disabled:opacity-40">
                                    Anterior
                                </button>
                                Página {d.pagina} de {d.paginas}
                                <button type="button" disabled={pagina >= d.paginas} onClick={() => setPagina(pagina + 1)} className="rounded border px-2 disabled:opacity-40">
                                    Siguiente
                                </button>
                            </div>
                        )}
                    </>
                )}
            </div>
        </details>
    );
}
