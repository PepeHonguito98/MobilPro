/**
 * Modo simulación: aviso fijo "SIMULACIÓN ACTIVA" y botón flotante que abre el panel del
 * simulador.
 *
 * Etapa R0: el panel es VISOR y CONTROL del motor de servidor (php artisan simulacion:motor).
 * - El navegador NO ejecuta pasos: el motor sigue aunque se cierre la pestaña.
 * - El estado que se muestra es el real (el servidor lo contrasta con el proceso y su
 *   latido): «Corriendo» en la base no alcanza si el proceso no responde.
 * - Los eventos llegan de a poco (solo los nuevos) y el historial se pagina hacia atrás;
 *   la lista no salta si estás leyendo más abajo.
 * - Todo ocurre en la base de demostración: el backend responde 409 fuera del modo demo.
 */
import { Link, router } from "@inertiajs/react";
import {
    Activity,
    AlertTriangle,
    Pause,
    Play,
    RefreshCw,
    RotateCcw,
    Square,
    X,
} from "lucide-react";
import type { ReactNode } from "react";
import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from "react";
import { route } from "ziggy-js";
import { enviarJson } from "@/lib/http";
import FilaEvento from "./FilaEvento";
import RelojSimulacion from "./RelojSimulacion";
import type { Evento, EstadoSimulador } from "./tipos";
import { COLOR_SALUD, PROBLEMAS, enviar } from "./tipos";

type Respuesta = EstadoSimulador;

/** Etapa 21: lo que borra «Reiniciar simulación» (se muestra antes de confirmar). */
type ResumenReinicio = {
    base: string;
    tablas: { tabla: string; nombre: string; filas: number }[];
    total: number;
};

/** Eventos que se guardan en memoria como máximo (el resto se vuelve a pedir paginado). */
const MAX_EVENTOS = 300;
/** Cada cuánto se consulta el estado: con el panel abierto y cerrado (sin polling agresivo). */
const CONSULTA_ABIERTO_MS = 4000;
const CONSULTA_CERRADO_MS = 15000;

const fechaCorta = (iso: string | null) =>
    iso
        ? new Date(iso).toLocaleString("es-AR", {
              day: "2-digit",
              month: "2-digit",
              hour: "2-digit",
              minute: "2-digit",
              second: "2-digit",
          })
        : "—";

/** Barra fija arriba de todo. `activa`: este pedido usa la base demo. */
export function AvisoSimulacion({ activa }: { activa: boolean }) {
    return (
        <div
            role="status"
            className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-amber-400 px-4 py-1.5 text-center text-xs font-semibold text-amber-950"
        >
            <span className="tracking-wider">SIMULACIÓN ACTIVA</span>
            <span className="font-normal">
                {activa
                    ? "Estás viendo datos de demostración: nada de lo que hagas acá cambia los datos reales."
                    : "Esta pantalla (Ajustes) siempre muestra la configuración real."}
            </span>
            <Link
                href={route("panel.ajustes.preferencias")}
                className="font-semibold underline"
            >
                Desactivar
            </Link>
        </div>
    );
}

/**
 * Pantallas de listado que se actualizan solas cuando el motor genera eventos. El centro de
 * operaciones no está: trae sus novedades por su cuenta, evento por evento (etapa 21.3).
 */
const LISTADOS =
    /^\/panel(\/(ordenes|ventas|inventario|equipos|clientes|analisis|tablero))?\/?$/;

/** Props que cambian con la simulación en el inicio del panel (el resto no se vuelve a pedir). */
const SOLO: Record<string, string[]> = { "/panel": ["panel"] };

/**
 * Etapa 21.3: actualización discreta. Se piden solo los datos (sin barra de progreso, sin
 * volver arriba y sin perder filtros, que viven en la dirección), y nunca mientras la
 * persona escribe o tiene una ventana abierta: se reintenta en la próxima novedad.
 */
function recargarDatos(): boolean {
    const activo = document.activeElement;
    if (
        activo instanceof HTMLInputElement ||
        activo instanceof HTMLTextAreaElement ||
        activo instanceof HTMLSelectElement
    ) {
        return false;
    }
    if (document.querySelector('[role="dialog"], dialog[open]')) {
        return false;
    }
    const ruta = window.location.pathname.replace(/\/$/, "") || "/panel";
    router.reload({
        preserveUrl: true,
        showProgress: false,
        async: true,
        ...(SOLO[ruta] ? { only: SOLO[ruta] } : {}),
    });
    return true;
}

export default function PanelSimulacion() {
    const [abierto, setAbierto] = useState(false);
    const [datos, setDatos] = useState<Omit<
        Respuesta,
        "eventos" | "completo"
    > | null>(null);
    const [eventos, setEventos] = useState<Evento[]>([]);
    const [hayAnteriores, setHayAnteriores] = useState(true);
    const [cargandoAnteriores, setCargandoAnteriores] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [aviso, setAviso] = useState<string | null>(null);
    const [nuevos, setNuevos] = useState(0);
    const [enviando, setEnviando] = useState(false);
    const [reiniciando, setReiniciando] = useState(false);
    const [reinicio, setReinicio] = useState<ResumenReinicio | null>(null);
    const ultimoId = useRef<number | null>(null);
    const ultimaRecarga = useRef(0);
    const lista = useRef<HTMLOListElement>(null);
    const ajusteScroll = useRef<number | null>(null);

    const aplicar = useCallback((r: Respuesta) => {
        setDatos({
            motor: r.motor,
            reloj: r.reloj,
            corrida: r.corrida,
            simulacion: r.simulacion,
            escenarios: r.escenarios,
            intervalos: r.intervalos,
        });
        if (r.completo) {
            setEventos(r.eventos);
            setHayAnteriores(r.eventos.length > 0);
            ultimoId.current = r.eventos[0]?.id ?? ultimoId.current;
            return;
        }
        if (r.eventos.length === 0) {
            return;
        }
        // Nuevos arriba sin mover lo que se está leyendo: se compensa el alto agregado.
        const el = lista.current;
        if (el && el.scrollTop > 0) {
            ajusteScroll.current = el.scrollHeight;
        }
        setEventos((anteriores) => {
            const vistos = new Set(anteriores.map((e) => e.id));
            return [
                ...r.eventos.filter((e) => !vistos.has(e.id)),
                ...anteriores,
            ].slice(0, MAX_EVENTOS);
        });
        ultimoId.current = Math.max(ultimoId.current ?? 0, r.eventos[0].id);
        setNuevos((n) => n + r.eventos.length);
        // Etapa 14: en los listados, lo que hace la simulación se ve solo (como mucho una
        // recarga de datos cada 8 s; los formularios no se tocan).
        if (
            LISTADOS.test(window.location.pathname) &&
            Date.now() - ultimaRecarga.current > 8000 &&
            recargarDatos()
        ) {
            ultimaRecarga.current = Date.now();
        }
    }, []);

    useLayoutEffect(() => {
        const el = lista.current;
        if (el && ajusteScroll.current !== null) {
            el.scrollTop += el.scrollHeight - ajusteScroll.current;
            ajusteScroll.current = null;
        }
    }, [eventos]);

    const consultar = useCallback(async () => {
        const url =
            route("panel.simulacion.estado") +
            (ultimoId.current ? `?despues_id=${ultimoId.current}` : "");
        try {
            const r = await fetch(url, {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                cache: "no-store",
            });
            const cuerpo = await r.json().catch(() => ({}));
            if (r.ok) {
                aplicar(cuerpo as Respuesta);
                setError(null);
            } else {
                setError(
                    (cuerpo as { message?: string }).message ??
                        "El simulador no está disponible en esta pantalla.",
                );
            }
        } catch {
            setError("No se pudo conectar con el servidor.");
        }
    }, [aplicar]);

    // Observación del motor: consulta periódica moderada (más espaciada con el panel cerrado
    // y en pausa si la pestaña no está visible). El motor no depende de esto.
    useEffect(() => {
        let vivo = true;
        let t: number | undefined;
        const ciclo = async () => {
            if (!document.hidden) {
                await consultar();
            }
            if (vivo) {
                t = window.setTimeout(
                    ciclo,
                    abierto ? CONSULTA_ABIERTO_MS : CONSULTA_CERRADO_MS,
                );
            }
        };
        ciclo();
        const alVolver = () => {
            if (!document.hidden) {
                consultar();
            }
        };
        document.addEventListener("visibilitychange", alVolver);
        return () => {
            vivo = false;
            window.clearTimeout(t);
            document.removeEventListener("visibilitychange", alVolver);
        };
    }, [abierto, consultar]);

    const cargarAnteriores = async () => {
        const masViejo = eventos[eventos.length - 1]?.id;
        if (!masViejo || cargandoAnteriores) {
            return;
        }
        setCargandoAnteriores(true);
        try {
            const r = await fetch(
                `${route("panel.simulacion.eventos")}?antes_id=${masViejo}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                    cache: "no-store",
                },
            );
            const cuerpo = (await r.json().catch(() => ({}))) as {
                eventos?: Evento[];
                hay_mas?: boolean;
                message?: string;
            };
            if (r.ok && cuerpo.eventos) {
                const viejos = cuerpo.eventos;
                setEventos((actuales) => [...actuales, ...viejos]);
                setHayAnteriores(Boolean(cuerpo.hay_mas));
            } else {
                setError(cuerpo.message ?? "No se pudo cargar el historial.");
            }
        } finally {
            setCargandoAnteriores(false);
        }
    };

    /** Etapa 21: primero se muestra qué se borra; el reinicio se confirma escribiendo REINICIAR. */
    const pedirReinicio = async () => {
        setError(null);
        const r = await fetch(route("panel.simulacion.reinicio"), {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
            cache: "no-store",
        });
        const datosReinicio = await r.json().catch(() => ({}));
        if (r.ok) {
            setReinicio(datosReinicio as ResumenReinicio);
        } else {
            setError(
                (datosReinicio as { message?: string }).message ??
                    "No se pudo verificar la base de demostración.",
            );
        }
    };

    const controlar = async (
        accion: string,
        valor?: string,
        confirmacion?: string,
    ) => {
        setError(null);
        setAviso(null);
        setEnviando(true);
        if (accion === "reiniciar") {
            setReiniciando(true);
        }
        const r = await enviarJson<
            Respuesta & { errors?: Record<string, string[]> }
        >(route("panel.simulacion.control"), "POST", {
            accion,
            valor,
            confirmacion,
        });
        setEnviando(false);
        setReiniciando(false);
        if (r.ok) {
            aplicar(r.datos);
            // Estabilización R0: un lanzamiento fallido se informa como error, con el motivo real.
            if (r.datos.error) {
                setError(r.datos.mensaje ?? "No se pudo iniciar el motor.");
            } else {
                setAviso(r.datos.mensaje ?? null);
            }
            if (accion === "reiniciar") {
                setReinicio(null);
                router.reload();
            }
        } else {
            const primero = r.datos.errors
                ? Object.values(r.datos.errors)[0]?.[0]
                : undefined;
            setError(
                primero ?? r.datos.message ?? "No se pudo aplicar el cambio.",
            );
        }
    };

    /** Etapa R1: controles del reloj virtual. */
    const controlarReloj = async (accion: string, extra?: Record<string, unknown>) => {
        setError(null);
        setAviso(null);
        setEnviando(true);
        const r = await enviar<Respuesta>(route("panel.simulacion.reloj"), { accion, ...extra });
        setEnviando(false);
        if (r.ok) {
            aplicar(r.datos);
            setAviso(r.datos.mensaje ?? null);
        } else {
            setError(r.error);
        }
    };

    const m = datos?.motor;
    const s = datos?.simulacion;
    const salud = m?.salud;
    const problema = salud ? PROBLEMAS.includes(salud) : false;
    const puedeIniciar =
        salud === "detenido" ||
        salud === "detenido_inesperadamente" ||
        salud === "no_arranco" ||
        salud === "error_lanzamiento" ||
        salud === "error";
    const puedeDetener =
        salud === "funcionando" ||
        salud === "pausado" ||
        salud === "iniciando" ||
        salud === "sin_respuesta" ||
        salud === "no_arranco";

    return (
        <>
            <button
                type="button"
                onClick={() => {
                    setAbierto(true);
                    setNuevos(0);
                }}
                className="fixed right-4 bottom-4 z-40 inline-flex items-center gap-2 rounded-full bg-secundario px-4 py-3 text-sm font-semibold text-white shadow-theme-lg hover:opacity-90"
            >
                {problema ? (
                    <AlertTriangle
                        className="size-4 text-red-300"
                        aria-hidden="true"
                    />
                ) : (
                    <Activity
                        className={`size-4 ${salud === "funcionando" ? "animate-pulse text-amber-300" : ""}`}
                        aria-hidden="true"
                    />
                )}
                Simulador{m ? ` · ${m.salud_texto}` : ""}
                {nuevos > 0 && !abierto && (
                    <span className="rounded-full bg-amber-400 px-1.5 text-xs text-amber-950">
                        {nuevos}
                    </span>
                )}
            </button>

            {abierto && (
                <div className="fixed inset-0 z-[55]">
                    <div
                        className="absolute inset-0 bg-gray-900/30"
                        onClick={() => setAbierto(false)}
                        aria-hidden="true"
                    />
                    <aside
                        role="dialog"
                        aria-label="Simulador"
                        className="absolute inset-y-0 right-0 flex w-full max-w-md animate-entrar-derecha flex-col bg-white shadow-theme-lg"
                    >
                        <div className="flex items-center justify-between gap-2 border-b border-gray-200 px-4 py-3">
                            <div className="min-w-0">
                                <h2 className="flex items-center gap-2 text-base font-semibold text-gray-800">
                                    Motor de simulación
                                    {m && (
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-xs font-semibold ${COLOR_SALUD[m.salud]}`}
                                            role="status"
                                        >
                                            {m.salud_texto}
                                        </span>
                                    )}
                                </h2>
                                <p className="truncate text-xs text-gray-500">
                                    {datos
                                        ? datos.corrida
                                            ? `Corrida ${datos.corrida.codigo} · ${datos.corrida.nombre} · ${datos.corrida.estado_texto}`
                                            : "Sin corrida activa (al iniciar el motor se crea una corrida libre)"
                                        : "Cargando…"}
                                </p>
                                <Link
                                    href={route("panel.simulacion.centro")}
                                    onClick={() => setAbierto(false)}
                                    className="text-xs font-medium text-brand-600 hover:underline"
                                >
                                    Abrir el Centro de simulación (corridas, calendario y puntos de control)
                                </Link>
                            </div>
                            <button
                                type="button"
                                onClick={() => setAbierto(false)}
                                aria-label="Cerrar"
                                className="rounded-full p-2 text-gray-500 hover:bg-gray-100"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        {m && datos && (
                            <div className="space-y-3 border-b border-gray-200 px-4 py-3">
                                {m.aviso && (
                                    <p
                                        className="flex gap-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800"
                                        role="alert"
                                    >
                                        <AlertTriangle
                                            className="mt-0.5 size-4 shrink-0"
                                            aria-hidden="true"
                                        />
                                        <span>
                                            {m.aviso}
                                            {m.lanzamiento?.error && (
                                                <span className="mt-1 block break-words font-mono text-xs">
                                                    {m.lanzamiento.error}
                                                </span>
                                            )}
                                        </span>
                                    </p>
                                )}
                                {salud === "iniciando" && (
                                    <p className="rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800" role="status">
                                        Esperando que el proceso confirme su arranque
                                        {m.lanzamiento?.pid ? ` (PID ${m.lanzamiento.pid})` : ""}…{" "}
                                        {m.arranque_espera_s ?? 0} s de {m.arranque_limite_s} s.
                                    </p>
                                )}
                                <div className="flex flex-wrap gap-2">
                                    {puedeIniciar && (
                                        <BotonControl
                                            onClick={() => controlar("iniciar")}
                                            icono={<Play className="size-4" />}
                                            texto="Iniciar"
                                            primario
                                            deshabilitado={enviando}
                                        />
                                    )}
                                    {salud === "funcionando" && (
                                        <BotonControl
                                            onClick={() => controlar("pausar")}
                                            icono={<Pause className="size-4" />}
                                            texto="Pausar"
                                            deshabilitado={enviando}
                                        />
                                    )}
                                    {salud === "pausado" && (
                                        <BotonControl
                                            onClick={() =>
                                                controlar("reanudar")
                                            }
                                            icono={<Play className="size-4" />}
                                            texto="Reanudar"
                                            primario
                                            deshabilitado={enviando}
                                        />
                                    )}
                                    {puedeDetener && (
                                        <BotonControl
                                            onClick={() => controlar("detener")}
                                            icono={
                                                <Square className="size-4" />
                                            }
                                            texto="Detener"
                                            deshabilitado={enviando}
                                            titulo="Termina el proceso del motor. Los datos generados se conservan."
                                        />
                                    )}
                                    <BotonControl
                                        onClick={pedirReinicio}
                                        icono={
                                            <RotateCcw
                                                className={`size-4 ${reiniciando ? "animate-spin" : ""}`}
                                            />
                                        }
                                        texto={
                                            reiniciando
                                                ? "Reiniciando…"
                                                : "Reiniciar datos"
                                        }
                                        deshabilitado={
                                            m.proceso_activo === true ||
                                            enviando
                                        }
                                        titulo={
                                            m.proceso_activo === true
                                                ? "Detené el motor antes de reiniciar."
                                                : "Borra los datos de la demo y la deja en su estado inicial. Pide confirmación."
                                        }
                                    />
                                    <BotonControl
                                        onClick={() => router.reload()}
                                        icono={<RefreshCw className="size-4" />}
                                        texto="Actualizar pantalla"
                                        titulo="Vuelve a cargar los datos de la pantalla actual para ver lo que hizo la simulación."
                                    />
                                </div>

                                {datos.reloj && (
                                    <div className="rounded-xl border border-gray-200 p-3">
                                        <RelojSimulacion
                                            reloj={datos.reloj}
                                            compacto
                                            ocupado={enviando}
                                            onAccion={controlarReloj}
                                        />
                                    </div>
                                )}

                                <dl className="grid grid-cols-3 gap-2 text-center text-xs">
                                    <Dato titulo="Ciclos" valor={m.ciclos} />
                                    <Dato
                                        titulo="Exitosas"
                                        valor={m.exitosas}
                                        color="text-emerald-700"
                                    />
                                    <Dato
                                        titulo="Fallidas"
                                        valor={m.fallidas}
                                        color={
                                            m.fallidas > 0
                                                ? "text-red-700"
                                                : undefined
                                        }
                                    />
                                </dl>
                                <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs text-gray-600">
                                    <dt className="text-gray-500">
                                        Último ciclo
                                    </dt>
                                    <dd>
                                        {m.ultimo_ciclo
                                            ? `#${m.ultimo_ciclo.numero} · ${m.ultimo_ciclo.resultado ?? "—"} · ${fechaCorta(m.ultimo_ciclo.fecha)}`
                                            : "Todavía ninguno"}
                                    </dd>
                                    <dt className="text-gray-500">
                                        Último latido
                                    </dt>
                                    <dd>
                                        {m.latido
                                            ? `${fechaCorta(m.latido)} (hace ${m.latido_hace_s ?? 0} s)`
                                            : "—"}
                                    </dd>
                                    <dt className="text-gray-500">Proceso</dt>
                                    <dd>
                                        {m.proceso_activo === null
                                            ? "no se puede verificar"
                                            : m.proceso_activo
                                              ? `activo${m.pid ? ` (PID ${m.pid})` : ""}`
                                              : "sin proceso"}
                                        {m.memoria_mb !== null &&
                                        m.proceso_activo
                                            ? ` · ${m.memoria_mb} MB`
                                            : ""}
                                        {m.version ? ` · ${m.version}` : ""}
                                    </dd>
                                    {m.motivo_detencion &&
                                        salud !== "funcionando" &&
                                        salud !== "pausado" && (
                                            <>
                                                <dt className="text-gray-500">
                                                    Detención
                                                </dt>
                                                <dd>{m.motivo_detencion}</dd>
                                            </>
                                        )}
                                    {m.ultimo_error && (
                                        <>
                                            <dt className="text-gray-500">
                                                Último error
                                            </dt>
                                            <dd className="break-words text-red-700">
                                                {m.ultimo_error}
                                                {m.ultimo_error_fecha
                                                    ? ` (${fechaCorta(m.ultimo_error_fecha)})`
                                                    : ""}
                                            </dd>
                                        </>
                                    )}
                                </dl>

                                <div className="grid grid-cols-[1fr_auto] gap-2">
                                    <select
                                        value={s?.escenario}
                                        onChange={(ev) =>
                                            controlar(
                                                "escenario",
                                                ev.target.value,
                                            )
                                        }
                                        aria-label="Escenario"
                                        className="h-9 rounded-lg border border-gray-300 px-2 text-sm"
                                    >
                                        {datos.escenarios.map((x) => (
                                            <option
                                                key={x.valor}
                                                value={x.valor}
                                            >
                                                {x.texto}
                                            </option>
                                        ))}
                                    </select>
                                    <select
                                        value={m.intervalo_ms}
                                        onChange={(ev) =>
                                            controlar(
                                                "intervalo",
                                                ev.target.value,
                                            )
                                        }
                                        aria-label="Intervalo técnico entre ciclos"
                                        title="Intervalo técnico: tiempo real entre un ciclo del motor y el siguiente (no es la velocidad del reloj)"
                                        className="h-9 rounded-lg border border-gray-300 px-2 text-sm"
                                    >
                                        {(datos.intervalos.includes(
                                            m.intervalo_ms,
                                        )
                                            ? datos.intervalos
                                            : [
                                                  m.intervalo_ms,
                                                  ...datos.intervalos,
                                              ]
                                        ).map((ms) => (
                                            <option key={ms} value={ms}>
                                                cada {ms / 1000} s
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <p className="text-xs text-gray-500">
                                    {
                                        datos.escenarios.find(
                                            (x) => x.valor === s?.escenario,
                                        )?.descripcion
                                    }
                                </p>
                            </div>
                        )}

                        {aviso && (
                            <p className="mx-4 mt-3 rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800">
                                {aviso}
                            </p>
                        )}
                        {error && (
                            <p className="mx-4 mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
                                {error}
                            </p>
                        )}

                        <ol
                            ref={lista}
                            className="flex-1 space-y-2 overflow-y-auto px-4 py-3"
                            aria-live="polite"
                        >
                            {eventos.length === 0 && (
                                <li className="py-8 text-center text-sm text-gray-500">
                                    Sin eventos todavía. Tocá «Iniciar» para
                                    poner en marcha el motor.
                                </li>
                            )}
                            {eventos.map((ev) => (
                                <FilaEvento
                                    key={ev.id}
                                    ev={ev}
                                    onNavegar={() => setAbierto(false)}
                                />
                            ))}
                            {eventos.length > 0 && hayAnteriores && (
                                <li className="pt-1 text-center">
                                    <button
                                        type="button"
                                        onClick={cargarAnteriores}
                                        disabled={cargandoAnteriores}
                                        className="text-sm font-medium text-brand-600 hover:underline disabled:opacity-50"
                                    >
                                        {cargandoAnteriores
                                            ? "Cargando…"
                                            : "Ver eventos anteriores"}
                                    </button>
                                </li>
                            )}
                        </ol>
                    </aside>
                </div>
            )}
            {reinicio && (
                <DialogoReinicio
                    resumen={reinicio}
                    procesando={reiniciando}
                    error={error}
                    onCancelar={() => setReinicio(null)}
                    onConfirmar={(texto) =>
                        controlar("reiniciar", undefined, texto)
                    }
                />
            )}
        </>
    );
}

function Dato({
    titulo,
    valor,
    color,
}: {
    titulo: string;
    valor: number;
    color?: string;
}) {
    return (
        <div className="rounded-lg bg-gray-50 px-2 py-1.5">
            <dt className="text-gray-500">{titulo}</dt>
            <dd
                className={`text-base font-semibold tabular-nums ${color ?? "text-gray-800"}`}
            >
                {valor.toLocaleString("es-AR")}
            </dd>
        </div>
    );
}

function DialogoReinicio({
    resumen,
    procesando,
    error,
    onCancelar,
    onConfirmar,
}: {
    resumen: ResumenReinicio;
    procesando: boolean;
    error: string | null;
    onCancelar: () => void;
    onConfirmar: (texto: string) => void;
}) {
    const [texto, setTexto] = useState("");
    const principales = resumen.tablas.slice(0, 8);
    const resto = resumen.tablas.slice(8);
    return (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-gray-900/50 p-4">
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="titulo-reinicio"
                className="w-full max-w-md rounded-2xl bg-white p-5 shadow-theme-lg"
            >
                <h2
                    id="titulo-reinicio"
                    className="text-lg font-semibold text-gray-800"
                >
                    Reiniciar simulación
                </h2>
                <p className="mt-1 text-sm text-gray-600">
                    Se borran todos los datos de la base de demostración{" "}
                    <span className="font-mono">{resumen.base}</span> y vuelve a
                    su estado inicial (datos de ejemplo, numeradores, reloj,
                    eventos, ciclos y escenario). La base real, sus usuarios,
                    roles, ajustes y credenciales no se tocan.
                </p>
                <ul className="mt-3 max-h-56 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200 text-sm">
                    {principales.map((t) => (
                        <li
                            key={t.tabla}
                            className="flex justify-between px-3 py-1.5"
                        >
                            <span>{t.nombre}</span>
                            <span className="tabular-nums text-gray-600">
                                {t.filas.toLocaleString("es-AR")}
                            </span>
                        </li>
                    ))}
                    {resto.length > 0 && (
                        <li className="flex justify-between px-3 py-1.5 text-gray-500">
                            <span>Otras {resto.length} tablas</span>
                            <span className="tabular-nums">
                                {resto
                                    .reduce((a, t) => a + t.filas, 0)
                                    .toLocaleString("es-AR")}
                            </span>
                        </li>
                    )}
                </ul>
                <p className="mt-2 text-xs text-gray-500">
                    Total: {resumen.total.toLocaleString("es-AR")} filas. No se
                    puede deshacer.
                </p>
                <label className="mt-3 block text-sm">
                    <span className="mb-1 block font-medium text-gray-700">
                        Para confirmar, escribí REINICIAR
                    </span>
                    <input
                        value={texto}
                        onChange={(e) => setTexto(e.target.value)}
                        autoFocus
                        className="h-10 w-full rounded-lg border border-gray-300 px-3 font-mono"
                        aria-label="Confirmación"
                    />
                </label>
                {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
                <div className="mt-4 flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onCancelar}
                        disabled={procesando}
                        className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => onConfirmar(texto)}
                        disabled={texto !== "REINICIAR" || procesando}
                        className="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                    >
                        {procesando ? "Reiniciando…" : "Reiniciar simulación"}
                    </button>
                </div>
            </div>
        </div>
    );
}

function BotonControl({
    onClick,
    icono,
    texto,
    primario = false,
    titulo,
    deshabilitado = false,
}: {
    onClick: () => void;
    icono: ReactNode;
    texto: string;
    primario?: boolean;
    titulo?: string;
    deshabilitado?: boolean;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            title={titulo}
            disabled={deshabilitado}
            className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-50 ${
                primario
                    ? "bg-brand-500 text-white hover:bg-brand-600"
                    : "border border-gray-300 bg-white text-gray-700 hover:bg-gray-50"
            }`}
        >
            {icono}
            {texto}
        </button>
    );
}
