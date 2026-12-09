/**
 * Centro de simulación (/panel/simulacion/centro) — bloque 1 (R0 + R1 + R2), bloque 2 (R3–R5),
 * bloque 3 (R6–R8), bloque 4 (R9–R10) y R11 (panel integral con pestañas).
 *
 * R11: nueve pestañas, la elegida viaja en ?pestana= (el servidor la valida y la devuelve como
 * prop, así sobrevive a la recarga). Solo se monta el contenido de la pestaña visible, por lo
 * que las pestañas ocultas no consultan al servidor. La franja de estado (motor, reloj y corrida)
 * se ve en todas y usa el mismo JSON que el panel flotante.
 *
 * Pestañas: Panel general (motor, corrida actual, estado del negocio) · Empleados (empleados
 * virtuales y nómina) · Clientes · Escenarios (escenarios e intervenciones) · Tiempo (reloj,
 * calendario laboral de la corrida y eventos programados) · Espectador · Estadísticas (informes e
 * indicadores) · Historial (corridas y eventos) · Puntos de control. Todo lo que se muestra viene
 * del servidor (base de demostración); las acciones importantes piden confirmación escrita.
 */
import { Link } from "@inertiajs/react";
import {
    BarChart3,
    CheckSquare,
    Clock,
    Eye,
    FlagTriangleRight,
    History,
    Layers,
    LayoutDashboard,
    Pause,
    Play,
    Plus,
    RotateCcw,
    ShieldCheck,
    Square,
    UserRound,
    Users,
    X,
} from "lucide-react";
import type { KeyboardEvent, ReactNode } from "react";
import { useCallback, useEffect, useRef, useState } from "react";
import { route } from "ziggy-js";
import { inputClase } from "@/components/clientes/ui";
import { Panel } from "@/components/graficos/Graficos";
import { SeccionEspectador } from "@/components/simulacion/Espectador";
import FilaEvento from "@/components/simulacion/FilaEvento";
import type { Avanzada } from "@/components/simulacion/Informes";
import { ComparacionAvanzada, SeccionInformes } from "@/components/simulacion/Informes";
import { SeccionesNegocio } from "@/components/simulacion/Negocio";
import { SeccionEmpleados, SeccionNomina } from "@/components/simulacion/Personal";
import RelojSimulacion, { Boton } from "@/components/simulacion/RelojSimulacion";
import type { Calendario, Corrida, EstadoSimulador, Evento, Punto, Resultados } from "@/components/simulacion/tipos";
import { COLOR_CORRIDA, COLOR_SALUD, DIAS_SEMANA, PROBLEMAS, duracion, enviar, fechaHora, kb, moneda, pedirJson } from "@/components/simulacion/tipos";
import AdminLayout from "@/layouts/AdminLayout";

/** Mismo orden y claves que CorridasController::PESTANAS. */
const PESTANAS = [
    { clave: "general", texto: "Panel general", icono: LayoutDashboard, resumen: "Motor, corrida actual y estado del negocio simulado." },
    { clave: "empleados", texto: "Empleados", icono: Users, resumen: "Empleados virtuales, su comportamiento, productividad, rendimiento y nómina." },
    { clave: "clientes", texto: "Clientes", icono: UserRound, resumen: "Clientes virtuales, perfiles de comportamiento, visitas y resultados." },
    { clave: "escenarios", texto: "Escenarios", icono: Layers, resumen: "Escenarios combinables, su configuración e intervenciones manuales." },
    { clave: "tiempo", texto: "Tiempo", icono: Clock, resumen: "Reloj virtual, velocidad, calendario laboral de la corrida y eventos programados." },
    { clave: "espectador", texto: "Espectador", icono: Eye, resumen: "Qué hace cada empleado virtual y la reconstrucción de su actividad." },
    { clave: "estadisticas", texto: "Estadísticas", icono: BarChart3, resumen: "Informes, indicadores, análisis económico y comparaciones." },
    { clave: "historial", texto: "Historial", icono: History, resumen: "Corridas anteriores, su comparación y el registro de eventos." },
    { clave: "puntos", texto: "Puntos de control", icono: ShieldCheck, resumen: "Crear, verificar, comparar y recuperar puntos de control de la corrida." },
] as const;

type ClavePestana = (typeof PESTANAS)[number]["clave"];
type Motivo = "inactiva" | "sin_migracion" | "sin_demo" | null;
type Props = { disponible: boolean; activa: boolean; motivo?: Motivo; pestana?: string };
type Mensaje = { tipo: "ok" | "error"; texto: string } | null;
type Confirmar = { titulo: string; texto: string; palabra: string; boton: string; peligro?: boolean; conMotivo?: boolean; accion: (palabra: string, motivo: string) => Promise<void> } | null;

const esPestana = (v: unknown): v is ClavePestana => PESTANAS.some((p) => p.clave === v);

const AVISO_NO_DISPONIBLE: Record<Exclude<Motivo, null>, { titulo: string; texto: string }> = {
    inactiva: {
        titulo: "La simulación está inactiva",
        texto: "Activá el modo simulación desde Preferencias para usar el Centro. La simulación trabaja solo sobre la base de demostración; la base real no se toca.",
    },
    sin_migracion: {
        titulo: "Falta preparar la base de demostración",
        texto: "La base de demostración existe pero no tiene las tablas del reloj virtual y las corridas. Hay que aplicar sus migraciones antes de usar el Centro.",
    },
    sin_demo: {
        titulo: "No se encontró la base de demostración",
        texto: "El servidor no pudo conectarse con la base de demostración. Sin ella no se puede simular: revisá que exista y que PostgreSQL esté en marcha.",
    },
};

export default function Centro({ disponible, activa, motivo = null, pestana: pestanaInicial }: Props) {
    const [estado, setEstado] = useState<EstadoSimulador | null>(null);
    const [mensaje, setMensaje] = useState<Mensaje>(null);
    const [errorConexion, setErrorConexion] = useState<string | null>(null);
    const [ocupado, setOcupado] = useState(false);
    const [confirmar, setConfirmar] = useState<Confirmar>(null);
    const [version, setVersion] = useState(0); // fuerza la recarga de historial, puntos y eventos
    const [vista, setVista] = useState<number | null>(null); // corrida abierta en solo lectura
    const [pestana, setPestana] = useState<ClavePestana>(esPestana(pestanaInicial) ? pestanaInicial : "general");

    const cargar = useCallback(async () => {
        const r = await pedirJson<EstadoSimulador>(route("panel.simulacion.estado"));
        if (r.ok) {
            setEstado(r.datos);
            setErrorConexion(null);
        } else {
            setErrorConexion(r.error ?? "No se pudo leer el estado del simulador.");
        }
    }, []);

    useEffect(() => {
        if (!disponible) {
            return;
        }
        cargar();
        const t = window.setInterval(() => {
            if (document.visibilityState === "visible") {
                cargar();
            }
        }, 3000);
        return () => window.clearInterval(t);
    }, [disponible, cargar]);

    /** Cambia de pestaña y la deja en la URL (?pestana=) sin pedir la página de nuevo. */
    const elegir = (clave: ClavePestana) => {
        setPestana(clave);
        const url = new URL(window.location.href);
        url.searchParams.set("pestana", clave);
        window.history.replaceState(window.history.state, "", url.toString());
    };

    /** Envía una acción; muestra el mensaje real del servidor y recarga lo afectado. */
    const ejecutar = async (url: string, cuerpo: Record<string, unknown>): Promise<true | string> => {
        setOcupado(true);
        setMensaje(null);
        const r = await enviar<EstadoSimulador & { error?: boolean }>(url, cuerpo);
        setOcupado(false);
        if (!r.ok) {
            const texto = r.error ?? "La acción no se pudo completar.";
            setMensaje({ tipo: "error", texto });
            return texto;
        }
        setMensaje({ tipo: r.datos.error ? "error" : "ok", texto: r.datos.mensaje ?? "Listo." });
        await cargar();
        setVersion((v) => v + 1);
        return r.datos.error ? (r.datos.mensaje ?? "Error") : true;
    };

    if (!disponible) {
        const aviso = AVISO_NO_DISPONIBLE[motivo ?? (activa ? "sin_migracion" : "inactiva")];
        return (
            <AdminLayout title="Centro de simulación">
                <div className="mx-auto max-w-2xl rounded-2xl border border-amber-200 bg-amber-50 p-6 text-amber-900" role="alert">
                    <h1 className="text-lg font-semibold">{aviso.titulo}</h1>
                    <p className="mt-2 text-sm">{aviso.texto}</p>
                    {!activa && (
                        <Link href={route("panel.ajustes")} className="mt-3 inline-block text-sm font-medium text-brand-600 hover:underline">
                            Ir a Preferencias
                        </Link>
                    )}
                </div>
            </AdminLayout>
        );
    }

    const corrida = estado?.corrida ?? null;
    const avisar = (tipo: "ok" | "error", texto: string) => setMensaje({ tipo, texto });
    const alCambiar = () => setVersion((v) => v + 1);
    const actual = PESTANAS.find((p) => p.clave === pestana) ?? PESTANAS[0];

    let contenido: ReactNode;
    switch (pestana) {
        case "general":
            contenido = (
                <>
                    <SeccionMotor estado={estado} ocupado={ocupado} ejecutar={ejecutar} setConfirmar={setConfirmar} />
                    <SeccionCorrida corrida={corrida} version={version} ocupado={ocupado} ejecutar={ejecutar} setConfirmar={setConfirmar} />
                    <SeccionesNegocio partes={["estado"]} version={version} avisar={avisar} onCambio={alCambiar} />
                </>
            );
            break;
        case "empleados":
            contenido = (
                <>
                    <SeccionEmpleados version={version} avisar={avisar} onCambio={alCambiar} />
                    <SeccionNomina version={version} avisar={avisar} />
                </>
            );
            break;
        case "clientes":
            contenido = <SeccionesNegocio partes={["clientes"]} version={version} avisar={avisar} onCambio={alCambiar} />;
            break;
        case "escenarios":
            contenido = <SeccionesNegocio partes={["escenarios", "intervenciones"]} version={version} avisar={avisar} onCambio={alCambiar} />;
            break;
        case "tiempo":
            contenido = (
                <>
                    <Panel titulo="Reloj virtual" ayuda="Hora de negocio de la simulación. No depende del reloj de Windows; la velocidad es independiente del intervalo técnico del motor.">
                        {estado?.reloj ? (
                            <RelojSimulacion reloj={estado.reloj} ocupado={ocupado} onAccion={(accion, extra) => ejecutar(route("panel.simulacion.reloj"), { accion, ...extra })} />
                        ) : (
                            <p className="text-sm text-gray-500">Cargando…</p>
                        )}
                    </Panel>
                    <SeccionCalendario corrida={corrida} />
                    <SeccionesNegocio partes={["intervenciones"]} version={version} avisar={avisar} onCambio={alCambiar} />
                </>
            );
            break;
        case "espectador":
            contenido = <SeccionEspectador version={version} />;
            break;
        case "estadisticas":
            contenido = <SeccionInformes version={version} />;
            break;
        case "historial":
            contenido = (
                <>
                    <SeccionHistorial version={version} activaId={corrida?.id ?? null} onVer={setVista} />
                    <SeccionEventos corridaId={corrida?.id ?? null} version={version} eventosVivos={estado?.eventos ?? []} />
                </>
            );
            break;
        case "puntos":
            contenido = <SeccionPuntos corrida={corrida} version={version} ocupado={ocupado} ejecutar={ejecutar} setConfirmar={setConfirmar} setMensaje={setMensaje} />;
            break;
    }

    return (
        <AdminLayout title="Centro de simulación">
            <div className="space-y-4">
                <div>
                    <h1 className="text-xl font-semibold text-gray-800">Centro de simulación</h1>
                    <p className="text-sm text-gray-500">Todo ocurre en la base de demostración; la base real no se toca.</p>
                </div>

                <FranjaEstado estado={estado} irA={elegir} />

                {errorConexion && (
                    <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800">
                        <span className="break-words">
                            Sin comunicación con el simulador: {errorConexion} Los datos en pantalla pueden estar desactualizados; se reintenta cada 3 segundos.
                        </span>
                        <button type="button" onClick={() => cargar()} className="rounded-lg border border-red-200 bg-white px-3 py-1.5 font-medium hover:bg-red-100">
                            Reintentar ahora
                        </button>
                    </div>
                )}

                {mensaje && (
                    <div
                        role={mensaje.tipo === "error" ? "alert" : "status"}
                        className={`flex items-start justify-between gap-3 rounded-xl px-4 py-3 text-sm ${mensaje.tipo === "error" ? "bg-red-50 text-red-800" : "bg-emerald-50 text-emerald-800"}`}
                    >
                        <span className="break-words">{mensaje.texto}</span>
                        <button type="button" onClick={() => setMensaje(null)} aria-label="Cerrar mensaje">
                            <X className="size-4" />
                        </button>
                    </div>
                )}

                <BarraPestanas actual={pestana} onElegir={elegir} />

                <div role="tabpanel" id={`panel-${actual.clave}`} aria-labelledby={`pestana-${actual.clave}`} className="space-y-5">
                    <p className="text-sm text-gray-500">{actual.resumen}</p>
                    {contenido}
                </div>
            </div>

            {vista !== null && <DetalleCorrida id={vista} onCerrar={() => setVista(null)} />}
            {confirmar && <DialogoConfirmar datos={confirmar} onCerrar={() => setConfirmar(null)} />}
        </AdminLayout>
    );
}

// ------------------------------------------------------------------ R11: pestañas y franja de estado

/** Pestañas accesibles: flechas izquierda/derecha, Inicio y Fin mueven la selección. */
function BarraPestanas({ actual, onElegir }: { actual: ClavePestana; onElegir: (c: ClavePestana) => void }) {
    const refs = useRef<Record<string, HTMLButtonElement | null>>({});

    const teclado = (e: KeyboardEvent<HTMLDivElement>) => {
        const i = PESTANAS.findIndex((p) => p.clave === actual);
        const destino: Record<string, number> = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: PESTANAS.length - 1 };
        if (!(e.key in destino)) {
            return;
        }
        e.preventDefault();
        const clave = PESTANAS[(destino[e.key] + PESTANAS.length) % PESTANAS.length].clave;
        onElegir(clave);
        refs.current[clave]?.focus();
    };

    useEffect(() => {
        refs.current[actual]?.scrollIntoView({ block: "nearest", inline: "nearest" });
    }, [actual]);

    return (
        <div className="-mx-1 overflow-x-auto border-b border-gray-200 px-1">
            <div role="tablist" aria-label="Secciones del Centro de simulación" className="flex min-w-max gap-1" onKeyDown={teclado}>
                {PESTANAS.map((p) => {
                    const sel = p.clave === actual;
                    const Icono = p.icono;
                    return (
                        <button
                            key={p.clave}
                            ref={(el) => {
                                refs.current[p.clave] = el;
                            }}
                            type="button"
                            role="tab"
                            id={`pestana-${p.clave}`}
                            aria-selected={sel}
                            aria-controls={`panel-${p.clave}`}
                            tabIndex={sel ? 0 : -1}
                            onClick={() => onElegir(p.clave)}
                            className={`-mb-px flex items-center gap-1.5 border-b-2 px-3 py-2.5 text-sm whitespace-nowrap focus-visible:rounded-t-lg focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-500 ${
                                sel ? "border-brand-500 font-semibold text-brand-600" : "border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700"
                            }`}
                        >
                            <Icono className="size-4" aria-hidden />
                            {p.texto}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}

/** Lo esencial a la vista en todas las pestañas: motor, hora virtual y corrida. Cada dato lleva a su pestaña. */
function FranjaEstado({ estado, irA }: { estado: EstadoSimulador | null; irA: (c: ClavePestana) => void }) {
    if (!estado) {
        return <p className="text-sm text-gray-500">Leyendo el estado del simulador…</p>;
    }
    const { motor, reloj, corrida } = estado;
    const p = corrida?.principales ?? null;
    const celda = "flex min-w-0 flex-col items-start rounded-xl px-3 py-2 text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-brand-500";
    return (
        <div className="grid grid-cols-2 gap-1 rounded-2xl border border-gray-200 bg-white p-1 sm:grid-cols-4">
            <button type="button" className={celda} onClick={() => irA("general")}>
                <span className="text-xs text-gray-500">Motor</span>
                <span className={`mt-0.5 rounded-full px-2 py-0.5 text-xs font-semibold ${COLOR_SALUD[motor.salud]}`}>{motor.salud_texto}</span>
            </button>
            <button type="button" className={celda} onClick={() => irA("tiempo")}>
                <span className="text-xs text-gray-500">Hora virtual · {reloj.estado_texto.toLowerCase()}</span>
                <span className="block max-w-full truncate text-sm font-semibold text-gray-800">
                    {reloj.fecha ?`${reloj.dia_semana ?? ""} ${reloj.fecha} ${reloj.hora ?? ""}`.trim() : "Sin reloj"}
                    {reloj.fecha && <span className="ml-1 font-normal text-gray-500">×{reloj.velocidad}</span>}
                </span>
            </button>
            <button type="button" className={celda} onClick={() => irA("general")}>
                <span className="text-xs text-gray-500">Corrida</span>
                {corrida ? (
                    <span className="flex max-w-full items-center gap-1.5">
                        <span className="truncate text-sm font-semibold text-gray-800">{corrida.codigo}</span>
                        <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${COLOR_CORRIDA[corrida.estado]}`}>{corrida.estado_texto}</span>
                    </span>
                ) : (
                    <span className="text-sm text-gray-500">Ninguna activa</span>
                )}
            </button>
            <button type="button" className={celda} onClick={() => irA("estadisticas")}>
                <span className="text-xs text-gray-500">Resultado de la corrida</span>
                <span className="text-sm font-semibold text-gray-800">
                    {corrida ? `${corrida.operaciones} operaciones · ${corrida.errores} errores` : "—"}
                </span>
                {p && (
                    <span className="text-xs text-gray-500">
                        {p.ventas} ventas ({moneda(p.importe)}) · {p.entregas} entregas
                    </span>
                )}
            </button>
        </div>
    );
}

/** Calendario laboral con el que corre la corrida actual (se define al crearla). Solo lectura. */
function SeccionCalendario({ corrida }: { corrida: Corrida | null }) {
    const cal: Calendario | null = corrida?.calendario ?? null;
    return (
        <Panel
            titulo="Calendario laboral de la corrida"
            ayuda="Días y horarios en que el local simulado atiende. Se fija al crear la corrida (botón «Nueva corrida» en el Panel general)."
        >
            {!corrida ? (
                <p className="text-sm text-gray-500">No hay corrida activa. Creá una desde el Panel general para fijar su calendario.</p>
            ) : !cal ? (
                <p className="text-sm text-gray-500">La corrida no informa calendario.</p>
            ) : (
                <div className="grid gap-4 lg:grid-cols-3">
                    <div>
                        <h4 className="mb-1 text-sm font-semibold text-gray-700">Semana</h4>
                        <ul className="space-y-0.5 text-sm">
                            {Object.entries(DIAS_SEMANA).map(([d, nombre]) => {
                                const h = cal.semana?.[d] ?? null;
                                return (
                                    <li key={d} className="flex justify-between gap-3">
                                        <span className="text-gray-600">{nombre}</span>
                                        <span className={h ? "text-gray-800 tabular-nums" : "text-gray-400"}>{h ? `${h.apertura} a ${h.cierre}` : "Cerrado"}</span>
                                    </li>
                                );
                            })}
                        </ul>
                        {corrida.fuera_de_horario && <p className="mt-2 text-xs text-gray-500">La corrida también simula actividad fuera del horario de atención.</p>}
                    </div>
                    <div>
                        <h4 className="mb-1 text-sm font-semibold text-gray-700">Feriados</h4>
                        {cal.feriados.length === 0 ? (
                            <p className="text-sm text-gray-500">Ninguno cargado.</p>
                        ) : (
                            <ul className="space-y-0.5 text-sm">
                                {cal.feriados.map((f) => (
                                    <li key={f.fecha} className="text-gray-700">
                                        <span className="tabular-nums">{f.fecha}</span>
                                        {f.motivo && <span className="text-gray-500"> — {f.motivo}</span>}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <div>
                        <h4 className="mb-1 text-sm font-semibold text-gray-700">Días con horario especial</h4>
                        {cal.especiales.length === 0 ? (
                            <p className="text-sm text-gray-500">Ninguno cargado.</p>
                        ) : (
                            <ul className="space-y-0.5 text-sm">
                                {cal.especiales.map((e) => (
                                    <li key={`${e.fecha}-${e.apertura}`} className="text-gray-700">
                                        <span className="tabular-nums">
                                            {e.fecha}: {e.apertura} a {e.cierre}
                                        </span>
                                        <span className="text-gray-500"> ({e.tipo === "extraordinaria" ? "apertura extraordinaria" : "horario especial"}{e.motivo ? `, ${e.motivo}` : ""})</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            )}
        </Panel>
    );
}

// ------------------------------------------------------------------ 1. Motor

function SeccionMotor({
    estado,
    ocupado,
    ejecutar,
    setConfirmar,
}: {
    estado: EstadoSimulador | null;
    ocupado: boolean;
    ejecutar: (url: string, cuerpo: Record<string, unknown>) => Promise<true | string>;
    setConfirmar: (c: Confirmar) => void;
}) {
    const m = estado?.motor;
    const control = (accion: string, extra?: Record<string, unknown>) => ejecutar(route("panel.simulacion.control"), { accion, ...extra });
    if (!m || !estado) {
        return (
            <Panel titulo="Motor">
                <p className="text-sm text-gray-500">Cargando…</p>
            </Panel>
        );
    }
    const salud = m.salud;
    const puedeIniciar = ["detenido", "no_arranco", "error_lanzamiento", "error", "detenido_inesperadamente"].includes(salud);
    const puedeDetener = ["funcionando", "pausado", "sin_respuesta", "iniciando"].includes(salud);

    return (
        <Panel titulo="Motor" ayuda="Proceso del servidor que ejecuta la simulación aunque el navegador esté cerrado.">
            <div className="space-y-3">
                <div className="flex flex-wrap items-center gap-2">
                    <span className={`rounded-full px-2.5 py-1 text-sm font-semibold ${COLOR_SALUD[salud]}`} role="status">
                        {m.salud_texto}
                    </span>
                    {m.pid && <span className="text-xs text-gray-500">PID {m.pid}</span>}
                    {m.version && <span className="text-xs text-gray-500">versión {m.version}</span>}
                    {m.latido_hace_s !== null && <span className="text-xs text-gray-500">último latido hace {m.latido_hace_s} s</span>}
                </div>
                {m.aviso && (
                    <p className={`rounded-lg px-3 py-2 text-sm ${PROBLEMAS.includes(salud) ? "bg-red-50 text-red-800" : "bg-amber-50 text-amber-800"}`} role="alert">
                        {m.aviso}
                        {m.lanzamiento?.error && <span className="mt-1 block break-words font-mono text-xs">{m.lanzamiento.error}</span>}
                    </p>
                )}
                {salud === "iniciando" && (
                    <p className="rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800" role="status">
                        Esperando que el proceso confirme su arranque{m.lanzamiento?.pid ? ` (PID ${m.lanzamiento.pid})` : ""}… {m.arranque_espera_s ?? 0} s de{" "}
                        {m.arranque_limite_s} s.
                    </p>
                )}
                <div className="flex flex-wrap gap-2">
                    {puedeIniciar && <Boton primario deshabilitado={ocupado} onClick={() => control("iniciar")} icono={<Play className="size-4" />} texto="Iniciar" />}
                    {salud === "funcionando" && <Boton deshabilitado={ocupado} onClick={() => control("pausar")} icono={<Pause className="size-4" />} texto="Pausar" />}
                    {salud === "pausado" && <Boton primario deshabilitado={ocupado} onClick={() => control("reanudar")} icono={<Play className="size-4" />} texto="Reanudar" />}
                    {puedeDetener && (
                        <Boton
                            deshabilitado={ocupado}
                            onClick={() =>
                                setConfirmar({
                                    titulo: "Detener el motor",
                                    texto: "El motor termina el ciclo en curso y se detiene. La corrida y el reloj quedan en pausa.",
                                    palabra: "",
                                    boton: "Detener",
                                    accion: async () => {
                                        await control("detener");
                                    },
                                })
                            }
                            icono={<Square className="size-4" />}
                            texto="Detener"
                        />
                    )}
                </div>
                <dl className="grid grid-cols-2 gap-2 text-xs sm:grid-cols-4">
                    <Dato titulo="Ciclos" valor={m.ciclos} />
                    <Dato titulo="Exitosas" valor={m.exitosas} />
                    <Dato titulo="Fallidas" valor={m.fallidas} />
                    <Dato titulo="Sin operación" valor={m.sin_operacion} />
                </dl>
                {m.ultimo_error && (
                    <p className="text-xs text-red-700">
                        Último error ({fechaHora(m.ultimo_error_fecha)}): {m.ultimo_error}
                    </p>
                )}
                <div className="flex flex-wrap gap-3 text-sm">
                    <label className="flex items-center gap-1.5 text-gray-600">
                        Intervalo técnico
                        <select
                            className="h-9 min-w-0 max-w-full rounded-lg border border-gray-300 px-2"
                            value={m.intervalo_ms}
                            disabled={ocupado}
                            onChange={(e) => control("intervalo", { valor: e.target.value })}
                            title="Tiempo real entre un ciclo del motor y el siguiente (no es la velocidad del reloj)"
                        >
                            {estado.intervalos.map((i) => (
                                <option key={i} value={i}>
                                    {i / 1000} s
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="flex items-center gap-1.5 text-gray-600">
                        Escenario
                        <select
                            className="h-9 min-w-0 max-w-full rounded-lg border border-gray-300 px-2"
                            value={estado.simulacion.escenario}
                            disabled={ocupado}
                            onChange={(e) => control("escenario", { valor: e.target.value })}
                        >
                            {estado.escenarios.map((e) => (
                                <option key={e.valor} value={e.valor} title={e.descripcion}>
                                    {e.texto}
                                </option>
                            ))}
                        </select>
                    </label>
                </div>
            </div>
        </Panel>
    );
}

// ------------------------------------------------------------------ 3. Corrida actual

function SeccionCorrida({
    corrida,
    version,
    ocupado,
    ejecutar,
    setConfirmar,
}: {
    corrida: Corrida | null;
    version: number;
    ocupado: boolean;
    ejecutar: (url: string, cuerpo: Record<string, unknown>) => Promise<true | string>;
    setConfirmar: (c: Confirmar) => void;
}) {
    const [detalle, setDetalle] = useState<Corrida | null>(null);
    const [nueva, setNueva] = useState(false);
    const id = corrida?.id ?? null;

    useEffect(() => {
        if (id === null) {
            setDetalle(null);
            return;
        }
        let vivo = true;
        const leer = async () => {
            const r = await pedirJson<{ corrida: Corrida }>(route("panel.simulacion.corridas.show", id));
            if (vivo && r.ok) {
                setDetalle(r.datos.corrida);
            }
        };
        leer();
        const t = window.setInterval(leer, 15000);
        return () => {
            vivo = false;
            window.clearInterval(t);
        };
    }, [id, version]);

    const accion = (a: string, extra?: Record<string, unknown>) => (id ? ejecutar(route("panel.simulacion.corridas.accion", id), { accion: a, ...extra }) : Promise.resolve("Sin corrida."));
    const cerrar = (tipo: "finalizar" | "cancelar") =>
        setConfirmar({
            titulo: tipo === "finalizar" ? "Finalizar la corrida" : "Cancelar la corrida",
            texto:
                tipo === "finalizar"
                    ? "La corrida se cierra, sus resultados quedan guardados y se crea un punto de control final. El motor se detiene."
                    : "La corrida se cierra como cancelada; sus eventos y resultados se conservan. El motor se detiene.",
            palabra: "CONFIRMAR",
            boton: tipo === "finalizar" ? "Finalizar" : "Cancelar corrida",
            peligro: tipo === "cancelar",
            conMotivo: true,
            accion: async (palabra, motivo) => {
                await accion(tipo, { confirmacion: palabra, motivo: motivo || null });
            },
        });

    const c = detalle ?? corrida;

    return (
        <Panel
            titulo="Corrida actual"
            ayuda="Una corrida es una ejecución identificada de la simulación: sus eventos nunca se mezclan con los de otra."
            acciones={<Boton primario deshabilitado={ocupado} onClick={() => setNueva(true)} icono={<Plus className="size-4" />} texto="Nueva corrida" />}
        >
            {!c ? (
                <p className="text-sm text-gray-500">No hay corrida activa. Creá una corrida nueva o iniciá el motor (se crea una corrida libre automáticamente).</p>
            ) : (
                <div className="space-y-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-sm text-gray-500">{c.codigo}</span>
                        <span className="text-base font-semibold text-gray-800">{c.nombre}</span>
                        <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${COLOR_CORRIDA[c.estado]}`}>{c.estado_texto}</span>
                        {c.automatica && <span className="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">automática</span>}
                        {c.origen && <span className="rounded-full bg-violet-50 px-2 py-0.5 text-xs text-violet-700">continúa {c.origen}</span>}
                    </div>
                    {c.descripcion && <p className="text-sm text-gray-600">{c.descripcion}</p>}
                    <dl className="grid grid-cols-2 gap-2 text-xs sm:grid-cols-3 lg:grid-cols-6">
                        <Dato titulo="Escenario" valor={c.escenario_texto} />
                        <Dato titulo="Ritmo" valor={c.ritmo === "ciclo" ? "1 operación por ciclo" : `${c.operaciones_por_hora} op./hora virtual`} />
                        <Dato titulo="Inicio virtual" valor={fechaHora(c.inicio_virtual)} />
                        <Dato titulo="Fin previsto" valor={c.fin_previsto_virtual ? fechaHora(c.fin_previsto_virtual) : "Sin límite"} />
                        <Dato titulo="Tiempo real" valor={duracion(c.real_ms)} />
                        <Dato titulo="Tiempo virtual" valor={duracion(c.virtual_ms)} />
                        <Dato titulo="Eventos" valor={c.eventos} />
                        <Dato titulo="Operaciones" valor={c.operaciones} />
                        <Dato titulo="Errores" valor={c.errores} />
                        <Dato titulo="Puntos de control" valor={c.puntos} />
                        <Dato titulo="Creada" valor={fechaHora(c.creada)} />
                        <Dato titulo="Iniciada" valor={fechaHora(c.iniciada)} />
                    </dl>
                    <div className="flex flex-wrap gap-2">
                        {c.estado === "preparada" && <Boton primario deshabilitado={ocupado} onClick={() => accion("iniciar", { iniciar_motor: true })} icono={<Play className="size-4" />} texto="Iniciar corrida" />}
                        {c.estado === "en_curso" && <Boton deshabilitado={ocupado} onClick={() => accion("pausar")} icono={<Pause className="size-4" />} texto="Pausar" />}
                        {c.estado === "pausada" && <Boton primario deshabilitado={ocupado} onClick={() => accion("reanudar")} icono={<Play className="size-4" />} texto="Reanudar" />}
                        {(c.estado === "en_curso" || c.estado === "pausada") && (
                            <Boton deshabilitado={ocupado} onClick={() => cerrar("finalizar")} icono={<FlagTriangleRight className="size-4" />} texto="Finalizar" />
                        )}
                        {c.estado !== "finalizada" && c.estado !== "cancelada" && (
                            <Boton peligro deshabilitado={ocupado} onClick={() => cerrar("cancelar")} icono={<X className="size-4" />} texto="Cancelar" />
                        )}
                    </div>
                    {c.resultados && <VistaResultados r={c.resultados} />}
                </div>
            )}
            {nueva && <FormularioCorrida ocupado={ocupado} ejecutar={ejecutar} onCerrar={() => setNueva(false)} />}
        </Panel>
    );
}

function VistaResultados({ r }: { r: Resultados }) {
    const nombres: Record<string, string> = {
        ventas: "Ventas",
        reparaciones: "Reparaciones",
        inventario: "Inventario",
        incidencias: "Incidencias",
        personal: "Personal",
        clientes: "Clientes virtuales",
        economia: "Economía de la simulación",
    };
    return (
        <div className="space-y-2">
            <h4 className="text-sm font-semibold text-gray-700">Resultados (calculados {fechaHora(r.calculado)})</h4>
            <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                {Object.entries(r.grupos).map(([g, inds]) => (
                    <div key={g} className="rounded-lg border border-gray-200 p-2">
                        <p className="mb-1 text-xs font-semibold uppercase text-gray-500">{nombres[g] ?? g}</p>
                        <ul className="space-y-0.5 text-sm">
                            {Object.entries(inds).map(([k, ind]) => (
                                <li key={k} className="flex justify-between gap-2" title={ind.nota ?? undefined}>
                                    <span className="text-gray-600">{ind.texto}</span>
                                    <span className="font-semibold tabular-nums text-gray-800">{valorIndicador(ind.valor, ind.unidad)}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ))}
            </div>
            {r.pendientes.length > 0 && (
                <p className="text-xs text-gray-500">
                    Indicadores pendientes (no se muestran cifras inventadas): {r.pendientes.map((p) => `${p.texto} — ${p.motivo}`).join(" · ")}
                </p>
            )}
        </div>
    );
}

function valorIndicador(v: number | string | null, unidad?: string | null): string {
    if (v === null || v === undefined) {
        return "—";
    }
    if (unidad === "ARS" || unidad === "$") {
        return moneda(v);
    }
    if (unidad === "ms") {
        return duracion(Number(v));
    }
    return `${v}${unidad && unidad !== "ARS" ? ` ${unidad}` : ""}`;
}

// ------------------------------------------------------------------ Formulario de corrida nueva

type Valores = {
    nombre: string;
    descripcion: string;
    inicio: string;
    duracion_cantidad: number | null;
    duracion_unidad: string;
    escenario: string;
    velocidad: number;
    operaciones_por_hora: number;
    ritmo: "tiempo" | "ciclo";
    fuera_de_horario: boolean;
    calendario: Calendario;
};
type Formulario = { valores: Valores; escenarios: { valor: string; texto: string; descripcion: string }[]; velocidades: number[]; duraciones: string[]; zona: string };

const UNIDADES_DURACION: Record<string, string> = { minutos: "minutos", horas: "horas", dias: "días", semanas: "semanas" };

function FormularioCorrida({ ocupado, ejecutar, onCerrar }: { ocupado: boolean; ejecutar: (url: string, cuerpo: Record<string, unknown>) => Promise<true | string>; onCerrar: () => void }) {
    const [f, setF] = useState<Formulario | null>(null);
    const [v, setV] = useState<Valores | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [iniciar, setIniciar] = useState(true);

    useEffect(() => {
        pedirJson<Formulario>(route("panel.simulacion.corridas.formulario")).then((r) => {
            if (r.ok) {
                setF(r.datos);
                setV({ ...r.datos.valores, nombre: "", descripcion: r.datos.valores.descripcion ?? "" });
            } else {
                setError(r.error);
            }
        });
    }, []);

    const cambiar = <K extends keyof Valores>(k: K, valor: Valores[K]) => setV((x) => (x ? { ...x, [k]: valor } : x));
    const cal = v?.calendario;
    const cambiarCal = (c: Calendario) => cambiar("calendario", c);

    const guardar = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!v) {
            return;
        }
        setError(null);
        const r = await ejecutar(route("panel.simulacion.corridas.store"), { ...v, iniciar, iniciar_motor: iniciar });
        if (r === true) {
            onCerrar();
        } else {
            setError(r);
        }
    };

    return (
        <div className="fixed inset-0 z-[100] flex items-start justify-center overflow-y-auto bg-gray-900/50 p-4">
            <form onSubmit={guardar} role="dialog" aria-modal="true" aria-labelledby="titulo-nueva-corrida" className="my-8 w-full max-w-3xl space-y-4 rounded-2xl bg-white p-5 shadow-theme-lg">
                <div className="flex items-center justify-between">
                    <h2 id="titulo-nueva-corrida" className="text-lg font-semibold text-gray-800">
                        Nueva corrida
                    </h2>
                    <button type="button" onClick={onCerrar} aria-label="Cerrar">
                        <X className="size-5" />
                    </button>
                </div>
                {error && (
                    <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">
                        {error}
                    </p>
                )}
                {!v || !f || !cal ? (
                    <p className="text-sm text-gray-500">Cargando…</p>
                ) : (
                    <>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Campo etiqueta="Nombre">
                                <input required maxLength={120} value={v.nombre} onChange={(e) => cambiar("nombre", e.target.value)} className={inputClase} />
                            </Campo>
                            <Campo etiqueta={`Fecha y hora inicial (${f.zona.replace("America/Argentina/", "")})`}>
                                <input type="datetime-local" required value={v.inicio} onChange={(e) => cambiar("inicio", e.target.value)} className={inputClase} />
                            </Campo>
                            <Campo etiqueta="Descripción" ancho>
                                <textarea maxLength={2000} rows={2} value={v.descripcion} onChange={(e) => cambiar("descripcion", e.target.value)} className={inputClase} />
                            </Campo>
                            <Campo etiqueta="Duración prevista (vacío = sin límite)">
                                <div className="flex gap-2">
                                    <input
                                        type="number"
                                        min={1}
                                        value={v.duracion_cantidad ?? ""}
                                        onChange={(e) => cambiar("duracion_cantidad", e.target.value ? Number(e.target.value) : null)}
                                        className={inputClase}
                                    />
                                    <select value={v.duracion_unidad} onChange={(e) => cambiar("duracion_unidad", e.target.value)} className={inputClase}>
                                        {f.duraciones.map((d) => (
                                            <option key={d} value={d}>
                                                {UNIDADES_DURACION[d] ?? d}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </Campo>
                            <Campo etiqueta="Escenario">
                                <select value={v.escenario} onChange={(e) => cambiar("escenario", e.target.value)} className={inputClase}>
                                    {f.escenarios.map((e) => (
                                        <option key={e.valor} value={e.valor}>
                                            {e.texto}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                            <Campo etiqueta="Velocidad del reloj">
                                <select value={v.velocidad} onChange={(e) => cambiar("velocidad", Number(e.target.value))} className={inputClase}>
                                    {f.velocidades.map((x) => (
                                        <option key={x} value={x}>
                                            ×{x}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                            <Campo etiqueta="Ritmo de operaciones">
                                <div className="flex gap-2">
                                    <select value={v.ritmo} onChange={(e) => cambiar("ritmo", e.target.value as Valores["ritmo"])} className={inputClase}>
                                        <option value="tiempo">Por hora virtual</option>
                                        <option value="ciclo">Una por ciclo técnico</option>
                                    </select>
                                    {v.ritmo === "tiempo" && (
                                        <input
                                            type="number"
                                            min={1}
                                            max={240}
                                            value={v.operaciones_por_hora}
                                            onChange={(e) => cambiar("operaciones_por_hora", Number(e.target.value) || 1)}
                                            className={`${inputClase} w-24`}
                                            aria-label="Operaciones por hora virtual"
                                        />
                                    )}
                                </div>
                            </Campo>
                        </div>
                        <label className="flex items-center gap-2 text-sm text-gray-700">
                            <input type="checkbox" checked={v.fuera_de_horario} onChange={(e) => cambiar("fuera_de_horario", e.target.checked)} />
                            Permitir operaciones con el local cerrado
                        </label>

                        <EditorCalendario cal={cal} onCambiar={cambiarCal} />

                        <label className="flex items-center gap-2 text-sm text-gray-700">
                            <input type="checkbox" checked={iniciar} onChange={(e) => setIniciar(e.target.checked)} />
                            Iniciar la corrida y el motor al crearla
                        </label>
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={onCerrar} className="rounded-lg border border-gray-300 px-4 py-2 text-sm">
                                Cancelar
                            </button>
                            <button type="submit" disabled={ocupado} className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-50">
                                Crear corrida
                            </button>
                        </div>
                    </>
                )}
            </form>
        </div>
    );
}

/** Calendario laboral de la corrida: copia del horario del negocio, editable solo para esta corrida. */
function EditorCalendario({ cal, onCambiar }: { cal: Calendario; onCambiar: (c: Calendario) => void }) {
    const dia = (d: string, valor: { apertura: string; cierre: string } | null) => onCambiar({ ...cal, semana: { ...cal.semana, [d]: valor } });
    const [fer, setFer] = useState({ fecha: "", motivo: "" });
    const [esp, setEsp] = useState({ fecha: "", apertura: "10:00", cierre: "14:00", motivo: "", tipo: "especial" as "especial" | "extraordinaria" });

    return (
        <fieldset className="space-y-3 rounded-xl border border-gray-200 p-3">
            <legend className="px-1 text-sm font-semibold text-gray-700">Calendario laboral de la corrida</legend>
            <p className="text-xs text-gray-500">Se copia del horario del negocio. Los cambios valen solo para esta corrida: el horario real no se modifica.</p>
            <div className="grid gap-1.5">
                {Object.entries(DIAS_SEMANA).map(([d, nombre]) => {
                    const f = cal.semana[d] ?? null;
                    return (
                        <div key={d} className="flex flex-wrap items-center gap-2 text-sm">
                            <label className="flex w-32 items-center gap-2">
                                <input type="checkbox" checked={f !== null} onChange={(e) => dia(d, e.target.checked ? { apertura: "09:00", cierre: "18:00" } : null)} />
                                {nombre}
                            </label>
                            {f ? (
                                <>
                                    <input type="time" value={f.apertura} onChange={(e) => dia(d, { ...f, apertura: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2" aria-label={`Apertura ${nombre}`} />
                                    <span>a</span>
                                    <input type="time" value={f.cierre} onChange={(e) => dia(d, { ...f, cierre: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2" aria-label={`Cierre ${nombre}`} />
                                </>
                            ) : (
                                <span className="text-gray-400">Cerrado</span>
                            )}
                        </div>
                    );
                })}
            </div>

            <div>
                <p className="text-sm font-medium text-gray-700">Feriados</p>
                <ul className="text-sm">
                    {cal.feriados.map((x, i) => (
                        <li key={x.fecha} className="flex items-center gap-2">
                            {x.fecha} {x.motivo && <span className="text-gray-500">— {x.motivo}</span>}
                            <button type="button" className="text-red-600" aria-label={`Quitar feriado ${x.fecha}`} onClick={() => onCambiar({ ...cal, feriados: cal.feriados.filter((_, j) => j !== i) })}>
                                <X className="size-3.5" />
                            </button>
                        </li>
                    ))}
                </ul>
                <div className="mt-1 flex flex-wrap gap-2">
                    <input type="date" value={fer.fecha} onChange={(e) => setFer({ ...fer, fecha: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Fecha del feriado" />
                    <input value={fer.motivo} onChange={(e) => setFer({ ...fer, motivo: e.target.value })} placeholder="Motivo" maxLength={100} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" />
                    <button
                        type="button"
                        disabled={!fer.fecha || cal.feriados.some((x) => x.fecha === fer.fecha)}
                        onClick={() => {
                            onCambiar({ ...cal, feriados: [...cal.feriados, { fecha: fer.fecha, motivo: fer.motivo || null }].sort((a, b) => a.fecha.localeCompare(b.fecha)) });
                            setFer({ fecha: "", motivo: "" });
                        }}
                        className="rounded-lg border border-gray-300 px-2 text-sm disabled:opacity-50"
                    >
                        Agregar feriado
                    </button>
                </div>
            </div>

            <div>
                <p className="text-sm font-medium text-gray-700">Días especiales y jornadas extraordinarias</p>
                <ul className="text-sm">
                    {cal.especiales.map((x, i) => (
                        <li key={x.fecha} className="flex items-center gap-2">
                            {x.fecha} {x.apertura}–{x.cierre} ({x.tipo === "extraordinaria" ? "jornada extraordinaria" : "horario especial"}){x.motivo && <span className="text-gray-500">— {x.motivo}</span>}
                            <button type="button" className="text-red-600" aria-label={`Quitar día ${x.fecha}`} onClick={() => onCambiar({ ...cal, especiales: cal.especiales.filter((_, j) => j !== i) })}>
                                <X className="size-3.5" />
                            </button>
                        </li>
                    ))}
                </ul>
                <div className="mt-1 flex flex-wrap gap-2">
                    <input type="date" value={esp.fecha} onChange={(e) => setEsp({ ...esp, fecha: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Fecha" />
                    <input type="time" value={esp.apertura} onChange={(e) => setEsp({ ...esp, apertura: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Apertura" />
                    <input type="time" value={esp.cierre} onChange={(e) => setEsp({ ...esp, cierre: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Cierre" />
                    <select value={esp.tipo} onChange={(e) => setEsp({ ...esp, tipo: e.target.value as "especial" | "extraordinaria" })} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Tipo">
                        <option value="especial">Horario especial</option>
                        <option value="extraordinaria">Jornada extraordinaria</option>
                    </select>
                    <input value={esp.motivo} onChange={(e) => setEsp({ ...esp, motivo: e.target.value })} placeholder="Motivo" maxLength={100} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" />
                    <button
                        type="button"
                        disabled={!esp.fecha || esp.cierre <= esp.apertura || cal.especiales.some((x) => x.fecha === esp.fecha)}
                        onClick={() => {
                            onCambiar({ ...cal, especiales: [...cal.especiales, { ...esp, motivo: esp.motivo || null }].sort((a, b) => a.fecha.localeCompare(b.fecha)) });
                            setEsp({ ...esp, fecha: "", motivo: "" });
                        }}
                        className="rounded-lg border border-gray-300 px-2 text-sm disabled:opacity-50"
                    >
                        Agregar día
                    </button>
                </div>
            </div>
        </fieldset>
    );
}

// ------------------------------------------------------------------ 4. Historial

type Comparacion = {
    corridas: { id: number; codigo: string; nombre: string; estado: string }[];
    filas: { grupo: string; texto: string; unidad?: string | null; valores: (number | string | null)[] }[];
    pendientes: { texto: string; motivo: string }[];
    avanzada?: Avanzada; // bloque 4 (R9)
};

function SeccionHistorial({ version, activaId, onVer }: { version: number; activaId: number | null; onVer: (id: number) => void }) {
    const [pagina, setPagina] = useState(1);
    const [datos, setDatos] = useState<{ corridas: Corrida[]; paginas: number; total: number } | null>(null);
    const [elegidas, setElegidas] = useState<number[]>([]);
    const [comparacion, setComparacion] = useState<Comparacion | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        pedirJson<{ corridas: Corrida[]; paginas: number; total: number }>(route("panel.simulacion.corridas", { pagina })).then((r) => (r.ok ? setDatos(r.datos) : setError(r.error)));
    }, [pagina, version]);

    const alternar = (id: number) => setElegidas((x) => (x.includes(id) ? x.filter((y) => y !== id) : x.length >= 6 ? x : [...x, id]));
    const comparar = async () => {
        setError(null);
        const r = await pedirJson<Comparacion>(route("panel.simulacion.corridas.comparar", { ids: elegidas }));
        if (r.ok) {
            setComparacion(r.datos);
        } else {
            setError(r.error);
        }
    };

    return (
        <Panel
            titulo="Historial de corridas"
            ayuda="Las corridas anteriores se consultan en solo lectura. Elegí de 2 a 6 para compararlas (la primera elegida es la base)."
            acciones={<Boton deshabilitado={elegidas.length < 2} onClick={comparar} icono={<CheckSquare className="size-4" />} texto={`Comparar (${elegidas.length})`} />}
        >
            {error && <p className="mb-2 text-sm text-red-700">{error}</p>}
            {!datos ? (
                <p className="text-sm text-gray-500">Cargando…</p>
            ) : datos.corridas.length === 0 ? (
                <p className="text-sm text-gray-500">Todavía no hay corridas.</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[900px] text-sm">
                        <thead className="text-left text-xs text-gray-500">
                            <tr>
                                <th className="p-2" />
                                <th className="p-2">Corrida</th>
                                <th className="p-2">Estado</th>
                                <th className="p-2">Escenario</th>
                                <th className="p-2">Creada / iniciada / finalizada</th>
                                <th className="p-2 text-right">Real</th>
                                <th className="p-2 text-right">Virtual</th>
                                <th className="p-2 text-right">Eventos</th>
                                <th className="p-2 text-right">Operaciones</th>
                                <th className="p-2 text-right">Errores</th>
                                <th className="p-2">Resultados</th>
                                <th className="p-2" />
                            </tr>
                        </thead>
                        <tbody>
                            {datos.corridas.map((c) => (
                                <tr key={c.id} className="border-t border-gray-100">
                                    <td className="p-2">
                                        <input type="checkbox" checked={elegidas.includes(c.id)} onChange={() => alternar(c.id)} aria-label={`Elegir ${c.codigo} para comparar`} />
                                    </td>
                                    <td className="p-2">
                                        <span className="font-mono text-xs text-gray-500">{c.codigo}</span> <span className="font-medium text-gray-800">{c.nombre}</span>
                                        {c.id === activaId && <span className="ml-1 rounded bg-emerald-50 px-1 text-xs text-emerald-700">activa</span>}
                                        {c.origen && <span className="ml-1 text-xs text-violet-700">(continúa {c.origen})</span>}
                                    </td>
                                    <td className="p-2">
                                        <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${COLOR_CORRIDA[c.estado]}`}>{c.estado_texto}</span>
                                    </td>
                                    <td className="p-2">{c.escenario_texto}</td>
                                    <td className="p-2 text-xs text-gray-600">
                                        {fechaHora(c.creada)}
                                        <br />
                                        {fechaHora(c.iniciada)} → {fechaHora(c.finalizada)}
                                    </td>
                                    <td className="p-2 text-right tabular-nums">{duracion(c.real_ms)}</td>
                                    <td className="p-2 text-right tabular-nums">{duracion(c.virtual_ms)}</td>
                                    <td className="p-2 text-right tabular-nums">{c.eventos}</td>
                                    <td className="p-2 text-right tabular-nums">{c.operaciones}</td>
                                    <td className="p-2 text-right tabular-nums">{c.errores}</td>
                                    <td className="p-2 text-xs">{c.principales ? `${c.principales.ventas} ventas · ${moneda(c.principales.importe)} · ${c.principales.entregas} entregas` : "—"}</td>
                                    <td className="p-2">
                                        <button type="button" onClick={() => onVer(c.id)} className="inline-flex items-center gap-1 text-brand-600 hover:underline">
                                            <Eye className="size-4" /> Ver
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {datos && datos.paginas > 1 && (
                <div className="mt-2 flex items-center gap-2 text-sm">
                    <button type="button" disabled={pagina <= 1} onClick={() => setPagina(pagina - 1)} className="rounded border px-2 disabled:opacity-40">
                        Anterior
                    </button>
                    Página {pagina} de {datos.paginas} ({datos.total} corridas)
                    <button type="button" disabled={pagina >= datos.paginas} onClick={() => setPagina(pagina + 1)} className="rounded border px-2 disabled:opacity-40">
                        Siguiente
                    </button>
                </div>
            )}
            {comparacion && <TablaComparacion c={comparacion} ids={comparacion.avanzada?.columnas.map((x) => x.id) ?? elegidas} onCerrar={() => setComparacion(null)} />}
        </Panel>
    );
}

function TablaComparacion({ c, ids, onCerrar }: { c: Comparacion; ids: number[]; onCerrar: () => void }) {
    return (
        <div className="mt-4 rounded-xl border border-gray-200 p-3">
            <div className="mb-2 flex items-center justify-between">
                <h4 className="text-sm font-semibold text-gray-700">Comparación de corridas</h4>
                <button type="button" onClick={onCerrar} aria-label="Cerrar comparación">
                    <X className="size-4" />
                </button>
            </div>
            {/* Bloque 4: comparación avanzada (diferencias, períodos equivalentes, advertencias). La tabla técnica de siempre queda debajo. */}
            {c.avanzada && <ComparacionAvanzada ids={ids} inicial={c.avanzada} />}
            <details className="mt-3" open={!c.avanzada}>
            <summary className="cursor-pointer text-xs font-semibold text-gray-600">Indicadores técnicos de cada corrida (motor, eventos y totales)</summary>
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="text-left text-xs text-gray-500">
                        <tr>
                            <th className="p-1.5">Indicador</th>
                            {c.corridas.map((x) => (
                                <th key={x.id} className="p-1.5 text-right">
                                    {x.codigo}
                                    <span className="block font-normal">{x.nombre}</span>
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {c.filas.map((f, i) => (
                            <tr key={i} className="border-t border-gray-100">
                                <td className="p-1.5">
                                    <span className="text-xs text-gray-400">{f.grupo} · </span>
                                    {f.texto}
                                </td>
                                {f.valores.map((v, j) => (
                                    <td key={j} className="p-1.5 text-right tabular-nums">
                                        {valorIndicador(v, f.unidad)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {c.pendientes.length > 0 && <p className="mt-2 text-xs text-gray-500">Pendientes (sin datos todavía): {c.pendientes.map((p) => `${p.texto} — ${p.motivo}`).join(" · ")}</p>}
            </details>
        </div>
    );
}

/** Corrida anterior en solo lectura. */
function DetalleCorrida({ id, onCerrar }: { id: number; onCerrar: () => void }) {
    const [d, setD] = useState<{ corrida: Corrida; puntos: Punto[] } | null>(null);
    const [error, setError] = useState<string | null>(null);
    useEffect(() => {
        pedirJson<{ corrida: Corrida; puntos: Punto[] }>(route("panel.simulacion.corridas.show", id)).then((r) => (r.ok ? setD(r.datos) : setError(r.error)));
    }, [id]);

    return (
        <div className="fixed inset-0 z-[100] flex items-start justify-center overflow-y-auto bg-gray-900/50 p-4">
            <div role="dialog" aria-modal="true" aria-labelledby="titulo-detalle" className="my-8 w-full max-w-4xl space-y-3 rounded-2xl bg-white p-5 shadow-theme-lg">
                <div className="flex items-center justify-between">
                    <h2 id="titulo-detalle" className="text-lg font-semibold text-gray-800">
                        <History className="mr-1 inline size-5 text-gray-400" />
                        {d ? `${d.corrida.codigo} · ${d.corrida.nombre}` : "Corrida"} <span className="text-sm font-normal text-gray-500">(solo lectura)</span>
                    </h2>
                    <button type="button" onClick={onCerrar} aria-label="Cerrar">
                        <X className="size-5" />
                    </button>
                </div>
                {error && <p className="text-sm text-red-700">{error}</p>}
                {d && (
                    <>
                        <dl className="grid grid-cols-2 gap-2 text-xs sm:grid-cols-4">
                            <Dato titulo="Estado" valor={d.corrida.estado_texto} />
                            <Dato titulo="Escenario" valor={d.corrida.escenario_texto} />
                            <Dato titulo="Velocidad" valor={`×${d.corrida.velocidad}`} />
                            <Dato titulo="UUID" valor={d.corrida.uuid.slice(0, 8)} />
                            <Dato titulo="Creada" valor={fechaHora(d.corrida.creada)} />
                            <Dato titulo="Iniciada" valor={fechaHora(d.corrida.iniciada)} />
                            <Dato titulo="Finalizada" valor={fechaHora(d.corrida.finalizada)} />
                            <Dato titulo="Motivo de cierre" valor={d.corrida.motivo_fin ?? "—"} />
                            <Dato titulo="Inicio virtual" valor={fechaHora(d.corrida.inicio_virtual)} />
                            <Dato titulo="Fin virtual" valor={fechaHora(d.corrida.fin_virtual)} />
                            <Dato titulo="Tiempo real" valor={duracion(d.corrida.real_ms)} />
                            <Dato titulo="Tiempo virtual" valor={duracion(d.corrida.virtual_ms)} />
                        </dl>
                        {d.corrida.resultados && <VistaResultados r={d.corrida.resultados} />}
                        <p className="text-sm font-semibold text-gray-700">Puntos de control ({d.puntos.length})</p>
                        <ul className="text-sm text-gray-700">
                            {d.puntos.map((p) => (
                                <li key={p.id}>
                                    {fechaHora(p.instante_virtual)} · {p.nombre} · {p.tipo_texto} · {p.estado}
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ 5. Puntos de control

type Verificacion = { punto: Punto; integro: boolean; problemas: string[]; motor_detenido: boolean; corrida_activa: string | null; confirmacion: string };
type ComparacionPuntos = { a: Punto; b: Punto; tiempo_virtual_ms: number; tablas: { tabla: string; a: number; b: number; diferencia: number }[]; indicadores: { texto: string; a: number | string | null; b: number | string | null; unidad?: string | null }[] };

function SeccionPuntos({
    corrida,
    version,
    ocupado,
    ejecutar,
    setConfirmar,
    setMensaje,
}: {
    corrida: Corrida | null;
    version: number;
    ocupado: boolean;
    ejecutar: (url: string, cuerpo: Record<string, unknown>) => Promise<true | string>;
    setConfirmar: (c: Confirmar) => void;
    setMensaje: (m: Mensaje) => void;
}) {
    const [corridaId, setCorridaId] = useState<number | null>(corrida?.id ?? null);
    const [puntos, setPuntos] = useState<Punto[]>([]);
    const [opciones, setOpciones] = useState<Corrida[]>([]);
    const [nombre, setNombre] = useState("");
    const [descripcion, setDescripcion] = useState("");
    const [elegidos, setElegidos] = useState<number[]>([]);
    const [comp, setComp] = useState<ComparacionPuntos | null>(null);

    useEffect(() => {
        if (corridaId === null && corrida) {
            setCorridaId(corrida.id);
        }
    }, [corrida, corridaId]);

    useEffect(() => {
        pedirJson<{ corridas: Corrida[] }>(route("panel.simulacion.corridas", { pagina: 1 })).then((r) => r.ok && setOpciones(r.datos.corridas));
    }, [version]);

    useEffect(() => {
        if (corridaId === null) {
            setPuntos([]);
            return;
        }
        pedirJson<{ puntos: Punto[] }>(route("panel.simulacion.corridas.show", corridaId)).then((r) => r.ok && setPuntos(r.datos.puntos));
    }, [corridaId, version]);

    const crear = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!corridaId) {
            return;
        }
        if ((await ejecutar(route("panel.simulacion.puntos.store"), { corrida_id: corridaId, nombre, descripcion: descripcion || null })) === true) {
            setNombre("");
            setDescripcion("");
        }
    };

    const verificarYRecuperar = async (p: Punto) => {
        const r = await pedirJson<Verificacion>(route("panel.simulacion.puntos.verificar", p.id));
        if (!r.ok) {
            setMensaje({ tipo: "error", texto: r.error ?? "No se pudo verificar el punto." });
            return;
        }
        const v = r.datos;
        if (!v.integro) {
            setMensaje({ tipo: "error", texto: `El punto no está íntegro y no puede recuperarse: ${v.problemas.join(" · ")}` });
            return;
        }
        if (!v.motor_detenido) {
            setMensaje({ tipo: "error", texto: "Detené el motor antes de recuperar un punto de control." });
            return;
        }
        setConfirmar({
            titulo: `Recuperar «${p.nombre}»`,
            texto: `Verificado: archivo íntegro (${kb(p.bytes)}, ${p.filas} filas). Antes de recuperar se crea un punto de seguridad del estado actual${
                v.corrida_activa ? ` y la corrida activa ${v.corrida_activa} se cierra conservando sus resultados` : ""
            }. Los datos de la demo vuelven al ${fechaHora(p.instante_virtual)} y se continúa en una corrida nueva derivada. Ninguna corrida se borra.`,
            palabra: v.confirmacion,
            boton: "Recuperar",
            peligro: true,
            accion: async (palabra) => {
                await ejecutar(route("panel.simulacion.puntos.recuperar", p.id), { corrida_id: p.corrida_id, confirmacion: palabra });
            },
        });
    };

    const verificar = async (p: Punto) => {
        const r = await pedirJson<Verificacion>(route("panel.simulacion.puntos.verificar", p.id));
        if (!r.ok) {
            setMensaje({ tipo: "error", texto: r.error ?? "No se pudo verificar el punto." });
        } else {
            setMensaje(r.datos.integro ? { tipo: "ok", texto: `«${p.nombre}» está íntegro (huella ${p.sha256}…).` } : { tipo: "error", texto: `«${p.nombre}» tiene problemas: ${r.datos.problemas.join(" · ")}` });
        }
    };

    const alternar = (id: number) => setElegidos((x) => (x.includes(id) ? x.filter((y) => y !== id) : [...x.slice(-1), id]));
    const comparar = async () => {
        const [a, b] = [...elegidos].sort((x, y) => x - y);
        const r = await pedirJson<ComparacionPuntos>(route("panel.simulacion.puntos.comparar", { a, b }));
        if (r.ok) {
            setComp(r.datos);
        } else {
            setMensaje({ tipo: "error", texto: r.error ?? "No se pudieron comparar." });
        }
    };

    return (
        <Panel
            titulo="Puntos de control"
            ayuda="Copia de los datos de la demo, el reloj y la configuración en un momento dado. Se crean a mano, al iniciar y finalizar una corrida y al cierre de cada jornada."
            acciones={<Boton deshabilitado={elegidos.length !== 2} onClick={comparar} icono={<CheckSquare className="size-4" />} texto="Comparar 2" />}
        >
            <div className="space-y-3">
                <label className="flex items-center gap-2 text-sm text-gray-600">
                    Corrida
                    <select value={corridaId ?? ""} onChange={(e) => setCorridaId(e.target.value ? Number(e.target.value) : null)} className="h-9 min-w-0 max-w-full rounded-lg border border-gray-300 px-2">
                        {corridaId === null && <option value="">—</option>}
                        {opciones.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.codigo} · {c.nombre} ({c.estado_texto})
                            </option>
                        ))}
                    </select>
                </label>
                {corrida && corridaId === corrida.id && (
                    <form onSubmit={crear} className="flex flex-wrap items-end gap-2">
                        <input required maxLength={120} value={nombre} onChange={(e) => setNombre(e.target.value)} placeholder="Nombre del punto" className="h-9 rounded-lg border border-gray-300 px-2 text-sm" />
                        <input maxLength={2000} value={descripcion} onChange={(e) => setDescripcion(e.target.value)} placeholder="Descripción (opcional)" className="h-9 min-w-60 flex-1 rounded-lg border border-gray-300 px-2 text-sm" />
                        <Boton tipo="submit" primario deshabilitado={ocupado || !nombre} icono={<Plus className="size-4" />} texto="Crear punto" />
                    </form>
                )}
                {puntos.length === 0 ? (
                    <p className="text-sm text-gray-500">Esta corrida no tiene puntos de control.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[760px] text-sm">
                            <thead className="text-left text-xs text-gray-500">
                                <tr>
                                    <th className="p-2" />
                                    <th className="p-2">Momento virtual</th>
                                    <th className="p-2">Nombre</th>
                                    <th className="p-2">Tipo</th>
                                    <th className="p-2">Estado</th>
                                    <th className="p-2 text-right">Tamaño</th>
                                    <th className="p-2 text-right">Operaciones</th>
                                    <th className="p-2">Recuperado</th>
                                    <th className="p-2" />
                                </tr>
                            </thead>
                            <tbody>
                                {puntos.map((p) => (
                                    <tr key={p.id} className="border-t border-gray-100">
                                        <td className="p-2">
                                            <input type="checkbox" checked={elegidos.includes(p.id)} onChange={() => alternar(p.id)} aria-label={`Elegir ${p.nombre}`} />
                                        </td>
                                        <td className="p-2 tabular-nums">{fechaHora(p.instante_virtual)}</td>
                                        <td className="p-2" title={p.descripcion ?? undefined}>
                                            {p.nombre}
                                        </td>
                                        <td className="p-2">{p.tipo_texto}</td>
                                        <td className="p-2">{p.estado}</td>
                                        <td className="p-2 text-right">{kb(p.bytes)}</td>
                                        <td className="p-2 text-right">{p.operaciones}</td>
                                        <td className="p-2 text-xs">{p.restauraciones > 0 ? `${p.restauraciones} vez/veces, última ${fechaHora(p.ultima_restauracion)}` : "—"}</td>
                                        <td className="p-2">
                                            {p.estado === "disponible" && (
                                                <div className="flex gap-2">
                                                    <button type="button" onClick={() => verificar(p)} className="inline-flex items-center gap-1 text-gray-600 hover:underline">
                                                        <ShieldCheck className="size-4" /> Verificar
                                                    </button>
                                                    <button type="button" disabled={ocupado} onClick={() => verificarYRecuperar(p)} className="inline-flex items-center gap-1 text-red-600 hover:underline disabled:opacity-50">
                                                        <RotateCcw className="size-4" /> Recuperar
                                                    </button>
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {comp && (
                    <div className="rounded-xl border border-gray-200 p-3 text-sm">
                        <div className="mb-2 flex items-center justify-between">
                            <h4 className="font-semibold text-gray-700">
                                «{comp.a.nombre}» → «{comp.b.nombre}» · {duracion(Math.abs(comp.tiempo_virtual_ms))} virtuales
                            </h4>
                            <button type="button" onClick={() => setComp(null)} aria-label="Cerrar comparación">
                                <X className="size-4" />
                            </button>
                        </div>
                        <ul className="grid gap-1 sm:grid-cols-2">
                            {comp.indicadores.map((i) => (
                                <li key={i.texto} className="flex justify-between gap-2">
                                    <span className="text-gray-600">{i.texto}</span>
                                    <span className="tabular-nums">
                                        {valorIndicador(i.a, i.unidad)} → {valorIndicador(i.b, i.unidad)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                        {comp.tablas.length > 0 && <p className="mt-2 text-xs text-gray-500">Tablas con cambios: {comp.tablas.map((t) => `${t.tabla} (${t.diferencia > 0 ? "+" : ""}${t.diferencia})`).join(", ")}</p>}
                    </div>
                )}
            </div>
        </Panel>
    );
}

// ------------------------------------------------------------------ 6. Eventos

function SeccionEventos({ corridaId, version, eventosVivos }: { corridaId: number | null; version: number; eventosVivos: Evento[] }) {
    const [filtro, setFiltro] = useState<"actual" | "todas">("actual");
    const [tipo, setTipo] = useState("");
    const [eventos, setEventos] = useState<Evento[]>([]);
    const [hayMas, setHayMas] = useState(false);
    const [cargando, setCargando] = useState(false);
    const ultimoVivo = eventosVivos[0]?.id ?? 0;

    const pedir = useCallback(
        async (antes?: number) => {
            setCargando(true);
            const params: Record<string, string | number> = { limite: 30 };
            if (filtro === "actual" && corridaId) {
                params.corrida_id = corridaId;
            }
            if (tipo) {
                params.tipo = tipo;
            }
            if (antes) {
                params.antes_id = antes;
            }
            const r = await pedirJson<{ eventos: Evento[]; hay_mas: boolean }>(route("panel.simulacion.eventos", params));
            setCargando(false);
            if (r.ok) {
                setEventos((x) => (antes ? [...x, ...r.datos.eventos] : r.datos.eventos));
                setHayMas(r.datos.hay_mas);
            }
        },
        [filtro, tipo, corridaId],
    );

    useEffect(() => {
        pedir();
    }, [pedir, version, ultimoVivo]);

    return (
        <Panel titulo="Eventos y actividad" ayuda="Registro de lo que hizo la simulación, con la hora de negocio (virtual) de cada evento.">
            <div className="mb-2 flex flex-wrap gap-3 text-sm">
                <select value={filtro} onChange={(e) => setFiltro(e.target.value as "actual" | "todas")} className="h-9 rounded-lg border border-gray-300 px-2" aria-label="Corrida">
                    <option value="actual">Corrida actual</option>
                    <option value="todas">Todas las corridas</option>
                </select>
                <select value={tipo} onChange={(e) => setTipo(e.target.value)} className="h-9 rounded-lg border border-gray-300 px-2" aria-label="Tipo de evento">
                    <option value="">Todos los tipos</option>
                    <option value="operacion">Operaciones</option>
                    <option value="sistema">Sistema</option>
                    <option value="corrida">Corridas</option>
                    <option value="reloj">Reloj</option>
                    <option value="calendario">Calendario</option>
                    <option value="vencimiento">Vencimientos</option>
                    <option value="punto">Puntos de control</option>
                    <option value="escenario">Escenarios</option>
                    <option value="intervencion">Intervenciones</option>
                    <option value="clientes">Clientes virtuales</option>
                    <option value="error">Errores</option>
                </select>
            </div>
            {eventos.length === 0 ? (
                <p className="text-sm text-gray-500">{cargando ? "Cargando…" : "Sin eventos."}</p>
            ) : (
                <ul className="divide-y divide-gray-100">
                    {eventos.map((ev) => (
                        <FilaEvento key={ev.id} ev={ev} />
                    ))}
                </ul>
            )}
            {hayMas && (
                <button type="button" disabled={cargando} onClick={() => pedir(eventos[eventos.length - 1]?.id)} className="mt-2 text-sm font-medium text-brand-600 hover:underline disabled:opacity-50">
                    Ver eventos anteriores
                </button>
            )}
        </Panel>
    );
}

// ------------------------------------------------------------------ Comunes

function Dato({ titulo, valor }: { titulo: string; valor: string | number }) {
    return (
        <div className="rounded-lg bg-gray-50 px-2 py-1.5">
            <dt className="text-gray-500">{titulo}</dt>
            <dd className="break-words font-semibold tabular-nums text-gray-800">{valor}</dd>
        </div>
    );
}

function Campo({ etiqueta, children, ancho = false }: { etiqueta: string; children: React.ReactNode; ancho?: boolean }) {
    return (
        <label className={`block text-sm ${ancho ? "sm:col-span-2" : ""}`}>
            <span className="mb-1 block text-gray-600">{etiqueta}</span>
            {children}
        </label>
    );
}

function DialogoConfirmar({ datos, onCerrar }: { datos: NonNullable<Confirmar>; onCerrar: () => void }) {
    const [palabra, setPalabra] = useState("");
    const [motivo, setMotivo] = useState("");
    const [enviando, setEnviando] = useState(false);
    const listo = datos.palabra === "" || palabra === datos.palabra;

    return (
        <div className="fixed inset-0 z-[110] flex items-center justify-center bg-gray-900/50 p-4">
            <div role="dialog" aria-modal="true" aria-labelledby="titulo-confirmar" className="w-full max-w-md rounded-2xl bg-white p-5 shadow-theme-lg">
                <h2 id="titulo-confirmar" className="text-lg font-semibold text-gray-800">
                    {datos.titulo}
                </h2>
                <p className="mt-1 text-sm text-gray-600">{datos.texto}</p>
                {datos.conMotivo && <input value={motivo} onChange={(e) => setMotivo(e.target.value)} maxLength={255} placeholder="Motivo (opcional)" className="mt-3 h-10 w-full rounded-lg border border-gray-300 px-3" />}
                {datos.palabra && (
                    <input
                        value={palabra}
                        onChange={(e) => setPalabra(e.target.value)}
                        placeholder={`Escribí ${datos.palabra}`}
                        className="mt-3 h-10 w-full rounded-lg border border-gray-300 px-3 font-mono"
                        aria-label="Confirmación"
                        autoFocus
                    />
                )}
                <div className="mt-4 flex justify-end gap-2">
                    <button type="button" onClick={onCerrar} className="rounded-lg border border-gray-300 px-4 py-2 text-sm">
                        Volver
                    </button>
                    <button
                        type="button"
                        disabled={!listo || enviando}
                        onClick={async () => {
                            setEnviando(true);
                            await datos.accion(palabra, motivo);
                            setEnviando(false);
                            onCerrar();
                        }}
                        className={`rounded-lg px-4 py-2 text-sm font-medium text-white disabled:opacity-50 ${datos.peligro ? "bg-red-600 hover:bg-red-700" : "bg-brand-500 hover:bg-brand-600"}`}
                    >
                        {datos.boton}
                    </button>
                </div>
            </div>
        </div>
    );
}
