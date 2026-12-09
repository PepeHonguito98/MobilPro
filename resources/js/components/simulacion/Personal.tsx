/**
 * Centro de simulación — bloque 2 (R3 + R4 + R5).
 *
 * 7. Empleados virtuales: modo empleados, pausa del comportamiento, plantel, editor por
 *    categorías (datos, capacidades, comportamiento, horario, remuneración) y actividad.
 * 8. Nómina y costos laborales: costo por empleado y total por período virtual, liquidaciones
 *    con objetivos y presentismo, y reglas de liquidación.
 *
 * Los empleados virtuales no son usuarios del sistema: no inician sesión ni tienen permisos
 * reales. Todo vive en la base de demostración y se calcula con el reloj virtual.
 */
import { Pause, Pencil, Play, Plus, UserCheck, Users, X } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { route } from "ziggy-js";
import { inputClase } from "@/components/clientes/ui";
import { Panel } from "@/components/graficos/Graficos";
import { Boton } from "@/components/simulacion/RelojSimulacion";
import { DIAS_SEMANA, fechaHora, moneda, pedirJson } from "@/components/simulacion/tipos";
import { enviarJson } from "@/lib/http";
import { SoloAvanzado, useAvanzado } from "@/lib/modo";

// ------------------------------------------------------------------ Tipos

type Opcion = { valor: string; texto: string };
type Dia = { entrada: string; salida: string } | null;
export type Horario = { dias: Record<string, Dia>; descanso: { inicio: string | null; minutos: number; pago: boolean } };
type Objetivo = { tipo: string; meta: number | string; bono: number | string };
type Comisiones = { ventas_pct?: number | string | null; reparaciones_pct?: number | string | null; por_orden?: number | string | null };

type Catalogo = {
    roles: (Opcion & { admite: string[]; defecto: string[] })[];
    capacidades: Opcion[];
    habilidades: Opcion[];
    especialidades: (Opcion & { trabajos: string[] })[];
    modalidades: Opcion[];
    estados: Opcion[];
    objetivos: Opcion[];
    horario: Horario;
    roles_sistema: { roles: (Opcion & { tareas: string[]; capacidades: string[] })[]; por_defecto: Record<string, string> };
};

type Editable = {
    nombre: string;
    apellido: string;
    rol: string;
    capacidades: string[];
    especialidades: string[];
    habilidades: Record<string, number>;
    experiencia_meses: number;
    autonomia: number;
    productividad: number;
    dificultad_maxima: number;
    max_ordenes: number;
    horario: Horario;
    asistencia_pct: number;
    puntualidad_pct: number;
    permite_extra: boolean;
    max_extra_min: number;
    objetivos: Objetivo[];
    modalidad: string;
    sueldo: string;
    comisiones: Comisiones;
    bono_presentismo: string;
    estado_laboral: string;
    notas: string | null;
    rol_sistema: string | null;
};

type Empleado = Editable & {
    id: number;
    nombre_completo: string;
    rol_texto: string;
    estado_texto: string;
    modalidad_texto: string;
    actor: string | null;
    usuario: { id: number; email: string; rol: string | null; rol_texto: string; activo: boolean; sin_permiso: string[] } | null;
    tarea: { tipo: string; estado: string; referencia: string | null; fin_previsto: string | null } | null;
    hoy: { asistencia: string; clave: string; entrada: string | null; salida: string | null } | null;
    indicadores: { completadas: number; errores: number; intervenciones: number; horas: number; por_hora: number | null };
};

type Config = Record<string, number | string | boolean>;
type Reciente = { id: number; empleado: string; tipo: string; estado: string; referencia: string | null; fin: string | null; minutos: number | null; error: boolean; resultado: string | null };
type DatosPersonal = {
    personal: { activo: boolean; pausado: boolean; config: Config; procesado_hasta: string | null };
    empleados: Empleado[];
    catalogo: Catalogo;
    situacion: { esperando: number; atendiendo: number; intervenciones: number; en_curso: number };
    recientes: Reciente[];
    sin_cobertura: { tarea: string; texto: string; motivo: string }[];
};

type Liquidacion = {
    periodo: string;
    desde: string;
    hasta: string;
    cerrada: boolean;
    base: string;
    descuentos: string;
    extras: string;
    comisiones: string;
    bonificaciones: string;
    cargas: string;
    total: string;
    detalle: {
        jornadas?: number;
        horas?: number;
        horas_extra?: number;
        ausencias?: number;
        tardes?: number;
        objetivos?: { tipo: string; texto: string; meta: number; logrado: number; cumplido: boolean; bono: string }[];
        presentismo?: { cumple: boolean; bono: string; aplicado: boolean };
    };
};
type FilaCosto = {
    empleado_id: number;
    nombre: string;
    rol: string;
    modalidad: string;
    jornadas: number;
    trabajadas: number;
    horas: number;
    horas_extra: number;
    ausencias: number;
    tardes: number;
    base: string;
    descuentos: string;
    extras: string;
    comisiones: string;
    bonificaciones: string;
    cargas: string;
    total: string;
    tareas: number;
    errores: number;
    costo_hora: string | null;
    costo_jornada: string | null;
};
type Costos = { empleados: FilaCosto[]; total: string; horas: number; jornadas: number; costo_hora: string | null; costo_jornada: string | null };
type DatosNomina = {
    corrida: { id: number; codigo: string; nombre: string } | null;
    periodos: string[];
    periodo?: string | null;
    costos: Costos | null;
    liquidaciones: (Liquidacion & { empleado_id: number; nombre: string })[];
};
type Detalle = {
    empleado: Empleado;
    tareas: { id: number; tipo: string; estado: string; referencia: string | null; inicio: string | null; fin: string | null; minutos: number | null; error: boolean; detectado: boolean; intervencion: boolean; resultado: string | null; importe: string | null }[];
    jornadas: { fecha: string; estado: string; asistencia: string; clave: string; entrada: string | null; salida: string | null; minutos_trabajados: number; minutos_extra: number; minutos_tarde: number; tareas: number; errores: number; total: string }[];
    liquidacion: Liquidacion | null;
};

type Avisar = (tipo: "ok" | "error", texto: string) => void;

const NIVELES = ["", "Muy bajo", "Bajo", "Medio", "Alto", "Muy alto"];
const COLOR_ESTADO: Record<string, string> = {
    activo: "bg-emerald-50 text-emerald-700",
    licencia: "bg-sky-50 text-sky-700",
    vacaciones: "bg-sky-50 text-sky-700",
    suspendido: "bg-amber-50 text-amber-700",
    inactivo: "bg-gray-100 text-gray-500",
};
const COLOR_ASISTENCIA: Record<string, string> = {
    presente: "text-emerald-700",
    tarde: "text-amber-700",
    ausente: "text-red-700",
    feriado: "text-sky-700",
    franco: "text-gray-500",
};
const TEXTO_CONFIG: Record<string, { texto: string; tipo: "numero" | "booleano" | "ausencia"; unidad?: string; avanzado?: boolean }> = {
    recargo_extra_pct: { texto: "Recargo de horas extra", tipo: "numero", unidad: "%" },
    regla_ausencia: { texto: "Ausencias", tipo: "ausencia" },
    feriado_pago: { texto: "Feriados pagos (sueldo mensual)", tipo: "booleano" },
    tolerancia_tarde_min: { texto: "Tolerancia de llegada tarde", tipo: "numero", unidad: "min" },
    descontar_tarde: { texto: "Descontar los minutos de llegada tarde", tipo: "booleano" },
    cargas_sociales_pct: { texto: "Cargas sociales", tipo: "numero", unidad: "%" },
    max_tardes_presentismo: { texto: "Llegadas tarde permitidas para el presentismo", tipo: "numero", avanzado: true },
    tolerancia_espera_min: { texto: "Espera máxima de un cliente antes de irse", tipo: "numero", unidad: "min", avanzado: true },
    espera_intervencion_min: { texto: "Espera de una intervención antes de resolverla solo", tipo: "numero", unidad: "min", avanzado: true },
    max_decisiones_por_paso: { texto: "Decisiones como máximo por paso del motor", tipo: "numero", avanzado: true },
    umbral_stock: { texto: "Stock mínimo para reponer mercadería", tipo: "numero", avanzado: true },
    dias_conteo: { texto: "Días entre conteos de stock", tipo: "numero", avanzado: true },
    gasto_fijo_diario: { texto: "Gastos fijos por día abierto (alquiler, servicios)", tipo: "numero", unidad: "$" },
    plazo_pago_proveedor_dias: { texto: "Días para pagar una compra al proveedor", tipo: "numero", unidad: "días", avanzado: true },
    tipo_cambio_base: { texto: "Dólar base de la simulación", tipo: "numero", unidad: "$", avanzado: true },
    costo_estimado_pct: { texto: "Costo estimado sin costo de proveedor (% del precio de venta)", tipo: "numero", unidad: "%", avanzado: true },
    costo_dolarizado: { texto: "El costo estimado sigue al dólar de la simulación", tipo: "booleano", avanzado: true },
};

async function mandar<T>(url: string, metodo: "POST" | "PUT", cuerpo: unknown): Promise<{ ok: boolean; datos: T & { mensaje?: string }; error: string | null }> {
    try {
        const r = await enviarJson<T & { mensaje?: string; errors?: Record<string, string[]> }>(url, metodo, cuerpo);
        const primero = r.datos.errors ? Object.values(r.datos.errors)[0]?.[0] : undefined;
        return { ok: r.ok, datos: r.datos, error: r.ok ? null : (primero ?? r.datos.message ?? `Error ${r.status}`) };
    } catch {
        return { ok: false, datos: {} as T & { mensaje?: string }, error: "No se pudo conectar con el servidor." };
    }
}

function nuevoEmpleado(c: Catalogo): Editable {
    const rol = c.roles[0];
    return {
        nombre: "",
        apellido: "",
        rol: rol.valor,
        capacidades: [...rol.defecto],
        especialidades: [],
        habilidades: Object.fromEntries(c.habilidades.map((h) => [h.valor, 3])),
        experiencia_meses: 24,
        autonomia: 3,
        productividad: 100,
        dificultad_maxima: 3,
        max_ordenes: 6,
        horario: JSON.parse(JSON.stringify(c.horario)) as Horario,
        asistencia_pct: 97,
        puntualidad_pct: 90,
        permite_extra: false,
        max_extra_min: 60,
        objetivos: [],
        modalidad: "mensual",
        sueldo: "",
        comisiones: {},
        bono_presentismo: "0",
        estado_laboral: "activo",
        notas: "",
        rol_sistema: c.roles_sistema.por_defecto[rol.valor] ?? null,
    };
}

function editableDe(e: Empleado, c: Catalogo): Editable {
    const dias: Record<string, Dia> = {};
    for (const d of Object.keys(DIAS_SEMANA)) {
        dias[d] = e.horario?.dias?.[d] ?? null;
    }
    return {
        ...nuevoEmpleado(c),
        ...e,
        habilidades: { ...Object.fromEntries(c.habilidades.map((h) => [h.valor, 3])), ...(e.habilidades ?? {}) },
        especialidades: e.especialidades ?? [],
        objetivos: e.objetivos ?? [],
        comisiones: e.comisiones ?? {},
        horario: { dias, descanso: e.horario?.descanso ?? { inicio: null, minutos: 0, pago: false } },
        notas: e.notas ?? "",
        rol_sistema: e.usuario?.rol ?? c.roles_sistema.por_defecto[e.rol] ?? null,
    };
}

// ------------------------------------------------------------------ 7. Empleados virtuales

export function SeccionEmpleados({ version, avisar, onCambio }: { version: number; avisar: Avisar; onCambio: () => void }) {
    const [d, setD] = useState<DatosPersonal | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [ocupado, setOcupado] = useState(false);
    const [editando, setEditando] = useState<{ id: number | null; valores: Editable } | null>(null);
    const [detalle, setDetalle] = useState<number | null>(null);
    const avanzado = useAvanzado();

    const cargar = useCallback(async () => {
        const r = await pedirJson<DatosPersonal>(route("panel.simulacion.personal"));
        if (r.ok) {
            setD(r.datos);
            setError(null);
        } else {
            setError(r.error);
        }
    }, []);

    useEffect(() => {
        cargar();
        const t = window.setInterval(() => {
            if (document.visibilityState === "visible") {
                cargar();
            }
        }, 5000);
        return () => window.clearInterval(t);
    }, [cargar, version]);

    const accion = async (url: string, metodo: "POST" | "PUT", cuerpo: unknown): Promise<boolean> => {
        setOcupado(true);
        const r = await mandar<DatosPersonal>(url, metodo, cuerpo);
        setOcupado(false);
        if (!r.ok) {
            avisar("error", r.error ?? "La acción no se pudo completar.");
            return false;
        }
        avisar("ok", r.datos.mensaje ?? "Listo.");
        setD(r.datos);
        onCambio();
        return true;
    };

    if (error && !d) {
        return (
            <Panel titulo="Empleados virtuales">
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{error}</p>
            </Panel>
        );
    }
    if (!d) {
        return (
            <Panel titulo="Empleados virtuales">
                <p className="text-sm text-gray-500">Cargando…</p>
            </Panel>
        );
    }

    const p = d.personal;
    const activos = d.empleados.filter((e) => e.estado_laboral === "activo").length;

    return (
        <Panel
            titulo="Empleados virtuales"
            ayuda="Personal ficticio de la simulación. Cada empleado tiene su propio usuario en la base de demostración (no puede iniciar sesión) con un rol de MobilPro: el sistema le permite solo lo que ese rol permite. Trabajan según su horario y su comportamiento; la base real no se toca."
            acciones={
                <div className="flex flex-wrap gap-2">
                    <Boton icono={<Plus className="size-4" />} texto="Nuevo empleado" deshabilitado={ocupado} onClick={() => setEditando({ id: null, valores: nuevoEmpleado(d.catalogo) })} />
                    {d.empleados.length === 0 && (
                        <Boton icono={<Users className="size-4" />} texto="Cargar plantel de ejemplo" deshabilitado={ocupado} onClick={() => accion(route("panel.simulacion.personal.accion"), "POST", { accion: "ejemplo" })} />
                    )}
                </div>
            }
        >
            <div className="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-sm">
                <label className="flex items-center gap-2 font-medium text-gray-700">
                    <input
                        type="checkbox"
                        checked={p.activo}
                        disabled={ocupado}
                        onChange={(e) => accion(route("panel.simulacion.personal.configurar"), "PUT", { activo: e.target.checked })}
                        className="size-4 rounded border-gray-300"
                    />
                    Modo empleados
                </label>
                <span className="text-gray-500">{p.activo ? "Las operaciones las hacen los empleados virtuales." : "Apagado: el simulador opera por escenario, como antes."}</span>
                {p.activo && (
                    <span className="ml-auto flex items-center gap-2">
                        {p.pausado && <span className="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700">En pausa</span>}
                        <Boton
                            icono={p.pausado ? <Play className="size-4" /> : <Pause className="size-4" />}
                            texto={p.pausado ? "Reanudar empleados" : "Pausar empleados"}
                            deshabilitado={ocupado}
                            titulo="Detiene solo a los empleados; el motor y el reloj siguen. Las tareas en curso conservan su avance."
                            onClick={() => accion(route("panel.simulacion.personal.accion"), "POST", { accion: p.pausado ? "reanudar" : "pausar" })}
                        />
                    </span>
                )}
            </div>

            {p.activo && d.sin_cobertura.length > 0 && (
                <div role="status" className="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                    <p className="font-medium">Nadie puede atender estas tareas: quedarían esperando.</p>
                    <ul className="mt-1 list-disc pl-5">
                        {d.sin_cobertura.map((s) => (
                            <li key={s.tarea}>
                                {s.texto}: {s.motivo}.
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <dl className="mb-4 grid grid-cols-2 gap-2 text-sm sm:grid-cols-5">
                <Dato titulo="Empleados activos" valor={`${activos} de ${d.empleados.length}`} />
                <Dato titulo="Tareas en curso" valor={d.situacion.en_curso} />
                <Dato titulo="Clientes esperando" valor={d.situacion.esperando} />
                <Dato titulo="Clientes en atención" valor={d.situacion.atendiendo} />
                <Dato titulo="Intervenciones pendientes" valor={d.situacion.intervenciones} />
            </dl>

            {d.empleados.length === 0 ? (
                <p className="text-sm text-gray-500">Todavía no hay empleados virtuales. Creá uno o cargá el plantel de ejemplo (nombres ficticios, editables).</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[720px] text-sm">
                        <thead>
                            <tr className="border-b border-gray-200 text-left text-xs uppercase text-gray-500">
                                <th className="py-2 pr-3 font-medium">Empleado</th>
                                <th className="py-2 pr-3 font-medium">Estado</th>
                                <th className="py-2 pr-3 font-medium">Hoy</th>
                                <th className="py-2 pr-3 font-medium">Ahora</th>
                                <th className="py-2 pr-3 text-right font-medium">Tareas</th>
                                {avanzado && <th className="py-2 pr-3 text-right font-medium">Errores</th>}
                                {avanzado && <th className="py-2 pr-3 text-right font-medium">Por hora</th>}
                                <th className="py-2 font-medium" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {d.empleados.map((e) => (
                                <tr key={e.id} className={e.estado_laboral === "inactivo" ? "opacity-60" : ""}>
                                    <td className="py-2 pr-3">
                                        <p className="font-medium text-gray-800">{e.nombre_completo}</p>
                                        <p className="text-xs text-gray-500">
                                            {e.rol_texto}
                                            {e.usuario && ` · rol en MobilPro: ${e.usuario.rol_texto}`}
                                            {e.especialidades.length > 0 && ` · ${e.especialidades.map((s) => d.catalogo.especialidades.find((x) => x.valor === s)?.texto ?? s).join(", ")}`}
                                        </p>
                                        {e.usuario && e.usuario.sin_permiso.length > 0 && (
                                            <p className="text-xs text-amber-700">Su rol no le permite: {e.usuario.sin_permiso.join(", ").toLowerCase()}</p>
                                        )}
                                    </td>
                                    <td className="py-2 pr-3">
                                        <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${COLOR_ESTADO[e.estado_laboral] ?? "bg-gray-100 text-gray-600"}`}>{e.estado_texto}</span>
                                    </td>
                                    <td className="py-2 pr-3">
                                        {e.hoy ? (
                                            <span className={COLOR_ASISTENCIA[e.hoy.clave] ?? "text-gray-600"}>
                                                {e.hoy.asistencia}
                                                {e.hoy.entrada && ` · ${e.hoy.entrada}–${e.hoy.salida ?? ""}`}
                                            </span>
                                        ) : (
                                            <span className="text-gray-400">Sin jornada</span>
                                        )}
                                    </td>
                                    <td className="py-2 pr-3">
                                        {e.tarea ? (
                                            <span>
                                                {e.tarea.tipo}
                                                {e.tarea.referencia && <span className="text-gray-500"> · {e.tarea.referencia}</span>}
                                                {e.tarea.estado === "intervencion" && <span className="ml-1 rounded bg-amber-50 px-1 text-xs text-amber-700">pide ayuda</span>}
                                            </span>
                                        ) : (
                                            <span className="text-gray-400">Libre</span>
                                        )}
                                    </td>
                                    <td className="py-2 pr-3 text-right tabular-nums">{e.indicadores.completadas}</td>
                                    {avanzado && <td className="py-2 pr-3 text-right tabular-nums">{e.indicadores.errores}</td>}
                                    {avanzado && <td className="py-2 pr-3 text-right tabular-nums">{e.indicadores.por_hora ?? "—"}</td>}
                                    <td className="py-2 text-right">
                                        <div className="flex justify-end gap-1">
                                            <button type="button" onClick={() => setDetalle(e.id)} className="rounded-lg px-2 py-1 text-xs font-medium text-brand-600 hover:bg-brand-50">
                                                Ver
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setEditando({ id: e.id, valores: editableDe(e, d.catalogo) })}
                                                className="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-medium text-gray-700 hover:bg-gray-100"
                                                aria-label={`Editar a ${e.nombre_completo}`}
                                            >
                                                <Pencil className="size-3.5" /> Editar
                                            </button>
                                            <select
                                                value={e.estado_laboral}
                                                disabled={ocupado}
                                                onChange={(ev) => accion(route("panel.simulacion.empleados.estado", { empleado: e.id }), "POST", { estado: ev.target.value })}
                                                className="h-7 rounded-lg border border-gray-300 px-1 text-xs"
                                                aria-label={`Estado laboral de ${e.nombre_completo}`}
                                            >
                                                {d.catalogo.estados.map((s) => (
                                                    <option key={s.valor} value={s.valor}>
                                                        {s.texto}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {d.recientes.length > 0 && (
                <div className="mt-4">
                    <h4 className="mb-1 text-sm font-semibold text-gray-700">Actividad reciente de los empleados</h4>
                    <ul className="divide-y divide-gray-100 text-sm">
                        {d.recientes.slice(0, avanzado ? 12 : 5).map((t) => (
                            <li key={t.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                                <span>
                                    <span className="font-medium text-gray-800">{t.empleado}</span> <span className="text-gray-600">· {t.tipo}</span>
                                    {t.referencia && <span className="text-gray-500"> · {t.referencia}</span>}
                                    {t.resultado && <span className={t.estado === "fallida" ? "text-red-700" : "text-gray-500"}> — {t.resultado}</span>}
                                </span>
                                <span className="text-xs tabular-nums text-gray-500">{fechaHora(t.fin)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {editando && (
                <EditorEmpleado
                    catalogo={d.catalogo}
                    inicial={editando.valores}
                    esNuevo={editando.id === null}
                    onCerrar={() => setEditando(null)}
                    onGuardar={(v) =>
                        editando.id === null
                            ? accion(route("panel.simulacion.empleados.store"), "POST", v)
                            : accion(route("panel.simulacion.empleados.update", { empleado: editando.id }), "PUT", v)
                    }
                />
            )}
            {detalle !== null && <DetalleEmpleado id={detalle} onCerrar={() => setDetalle(null)} />}
        </Panel>
    );
}

// ------------------------------------------------------------------ Editor por categorías

const PESTANAS = [
    { clave: "datos", texto: "Datos" },
    { clave: "capacidades", texto: "Capacidades" },
    { clave: "comportamiento", texto: "Comportamiento" },
    { clave: "horario", texto: "Horario" },
    { clave: "remuneracion", texto: "Remuneración" },
] as const;

function EditorEmpleado({
    catalogo,
    inicial,
    esNuevo,
    onCerrar,
    onGuardar,
}: {
    catalogo: Catalogo;
    inicial: Editable;
    esNuevo: boolean;
    onCerrar: () => void;
    onGuardar: (v: Editable) => Promise<boolean>;
}) {
    const [v, setV] = useState<Editable>(inicial);
    const [pestana, setPestana] = useState<(typeof PESTANAS)[number]["clave"]>("datos");
    const [guardando, setGuardando] = useState(false);
    const avanzado = useAvanzado();
    const rol = catalogo.roles.find((r) => r.valor === v.rol);
    const rolSistema = catalogo.roles_sistema.roles.find((r) => r.valor === v.rol_sistema);
    const poner = <K extends keyof Editable>(k: K, valor: Editable[K]) => setV((x) => ({ ...x, [k]: valor }));
    const alternar = (k: "capacidades" | "especialidades", valor: string) =>
        setV((x) => ({ ...x, [k]: x[k].includes(valor) ? x[k].filter((c) => c !== valor) : [...x[k], valor] }));
    const ponerDia = (dia: string, valor: Dia) => setV((x) => ({ ...x, horario: { ...x.horario, dias: { ...x.horario.dias, [dia]: valor } } }));

    const guardar = async () => {
        setGuardando(true);
        const ok = await onGuardar({ ...v, notas: v.notas || null });
        setGuardando(false);
        if (ok) {
            onCerrar();
        }
    };

    return (
        <div className="fixed inset-0 z-[100] flex items-start justify-center overflow-y-auto bg-gray-900/50 p-4">
            <div role="dialog" aria-modal="true" aria-labelledby="titulo-empleado" className="my-6 w-full max-w-3xl rounded-2xl bg-white p-5 shadow-theme-lg">
                <div className="mb-3 flex items-start justify-between gap-3">
                    <div>
                        <h2 id="titulo-empleado" className="text-lg font-semibold text-gray-800">
                            {esNuevo ? "Nuevo empleado virtual" : `Editar a ${inicial.nombre} ${inicial.apellido}`}
                        </h2>
                        <p className="text-xs text-gray-500">Personal ficticio de la simulación: su usuario y su rol existen solo en la base de demostración; la base real no se toca.</p>
                    </div>
                    <button type="button" onClick={onCerrar} aria-label="Cerrar">
                        <X className="size-5 text-gray-500" />
                    </button>
                </div>

                <div role="tablist" className="mb-4 flex flex-wrap gap-1 border-b border-gray-200">
                    {PESTANAS.map((t) => (
                        <button
                            key={t.clave}
                            type="button"
                            role="tab"
                            aria-selected={pestana === t.clave}
                            onClick={() => setPestana(t.clave)}
                            className={`-mb-px border-b-2 px-3 py-2 text-sm font-medium ${pestana === t.clave ? "border-brand-500 text-brand-600" : "border-transparent text-gray-500 hover:text-gray-700"}`}
                        >
                            {t.texto}
                        </button>
                    ))}
                </div>

                {pestana === "datos" && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Campo etiqueta="Nombre">
                            <input value={v.nombre} onChange={(e) => poner("nombre", e.target.value)} maxLength={60} className={inputClase} autoFocus />
                        </Campo>
                        <Campo etiqueta="Apellido">
                            <input value={v.apellido} onChange={(e) => poner("apellido", e.target.value)} maxLength={60} className={inputClase} />
                        </Campo>
                        <Campo etiqueta="Rol en la simulación">
                            <select
                                value={v.rol}
                                onChange={(e) => {
                                    const r = catalogo.roles.find((x) => x.valor === e.target.value);
                                    setV((x) => ({
                                        ...x,
                                        rol: e.target.value,
                                        capacidades: r ? [...r.defecto] : x.capacidades,
                                        rol_sistema: catalogo.roles_sistema.por_defecto[e.target.value] ?? x.rol_sistema,
                                    }));
                                }}
                                className={inputClase}
                            >
                                {catalogo.roles.map((r) => (
                                    <option key={r.valor} value={r.valor}>
                                        {r.texto}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                        <Campo etiqueta="Rol en MobilPro (su usuario de la demo)">
                            <select value={v.rol_sistema ?? ""} onChange={(e) => poner("rol_sistema", e.target.value)} className={inputClase}>
                                {catalogo.roles_sistema.roles.map((r) => (
                                    <option key={r.valor} value={r.valor}>
                                        {r.texto}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                        <Campo etiqueta="Estado laboral">
                            <select value={v.estado_laboral} onChange={(e) => poner("estado_laboral", e.target.value)} className={inputClase}>
                                {catalogo.estados.map((s) => (
                                    <option key={s.valor} value={s.valor}>
                                        {s.texto}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                        <Campo etiqueta="Notas" ancho>
                            <textarea value={v.notas ?? ""} onChange={(e) => poner("notas", e.target.value)} maxLength={500} rows={2} className={`${inputClase} h-auto py-2`} />
                        </Campo>
                    </div>
                )}

                {pestana === "capacidades" && (
                    <div className="space-y-4">
                        <fieldset>
                            <legend className="mb-1 text-sm font-medium text-gray-700">Qué puede hacer (según su rol)</legend>
                            <div className="grid gap-1 sm:grid-cols-2">
                                {catalogo.capacidades
                                    .filter((c) => rol?.admite.includes(c.valor))
                                    .map((c) => (
                                        <label key={c.valor} className="flex items-center gap-2 text-sm text-gray-700">
                                            <input type="checkbox" checked={v.capacidades.includes(c.valor)} onChange={() => alternar("capacidades", c.valor)} className="size-4 rounded border-gray-300" />
                                            {c.texto}
                                            {rolSistema && !rolSistema.capacidades.includes(c.valor) && <span className="text-xs text-amber-700">(su rol en MobilPro no lo permite)</span>}
                                        </label>
                                    ))}
                            </div>
                        </fieldset>
                        {(v.capacidades.includes("diagnostico") || v.capacidades.includes("reparacion")) && (
                            <fieldset>
                                <legend className="mb-1 text-sm font-medium text-gray-700">Especialidades técnicas</legend>
                                <p className="mb-1 text-xs text-gray-500">Sin especialidades es generalista: toma cualquier trabajo. Con especialidades, solo los suyos.</p>
                                <div className="grid gap-1 sm:grid-cols-2">
                                    {catalogo.especialidades.map((s) => (
                                        <label key={s.valor} className="flex items-start gap-2 text-sm text-gray-700" title={s.trabajos.join(", ")}>
                                            <input type="checkbox" checked={v.especialidades.includes(s.valor)} onChange={() => alternar("especialidades", s.valor)} className="mt-0.5 size-4 rounded border-gray-300" />
                                            <span>
                                                {s.texto}
                                                <span className="block text-xs text-gray-500">{s.trabajos.join(", ")}</span>
                                            </span>
                                        </label>
                                    ))}
                                </div>
                            </fieldset>
                        )}
                    </div>
                )}

                {pestana === "comportamiento" && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Campo etiqueta="Experiencia (meses)">
                            <input type="number" min={0} max={600} value={v.experiencia_meses} onChange={(e) => poner("experiencia_meses", Number(e.target.value))} className={inputClase} />
                        </Campo>
                        <Campo etiqueta={`Productividad (${v.productividad} %)`}>
                            <input type="range" min={50} max={150} step={5} value={v.productividad} onChange={(e) => poner("productividad", Number(e.target.value))} className="w-full" />
                        </Campo>
                        <Campo etiqueta={`Autonomía: ${NIVELES[v.autonomia]}`}>
                            <input type="range" min={1} max={5} value={v.autonomia} onChange={(e) => poner("autonomia", Number(e.target.value))} className="w-full" />
                            <span className="text-xs text-gray-500">Con poca autonomía pide ayuda a un supervisor ante trabajos que lo superan.</span>
                        </Campo>
                        <Campo etiqueta={`Dificultad máxima que encara: ${NIVELES[v.dificultad_maxima]}`}>
                            <input type="range" min={1} max={5} value={v.dificultad_maxima} onChange={(e) => poner("dificultad_maxima", Number(e.target.value))} className="w-full" />
                        </Campo>
                        <SoloAvanzado aviso="Habilidades por área, órdenes simultáneas, asistencia y puntualidad: en modo avanzado.">
                            <Campo etiqueta="Órdenes a cargo como máximo">
                                <input type="number" min={1} max={30} value={v.max_ordenes} onChange={(e) => poner("max_ordenes", Number(e.target.value))} className={inputClase} />
                            </Campo>
                            <Campo etiqueta={`Asistencia (${v.asistencia_pct} %)`}>
                                <input type="range" min={50} max={100} value={v.asistencia_pct} onChange={(e) => poner("asistencia_pct", Number(e.target.value))} className="w-full" />
                            </Campo>
                            <Campo etiqueta={`Puntualidad (${v.puntualidad_pct} %)`}>
                                <input type="range" min={50} max={100} value={v.puntualidad_pct} onChange={(e) => poner("puntualidad_pct", Number(e.target.value))} className="w-full" />
                            </Campo>
                            <fieldset className="sm:col-span-2">
                                <legend className="mb-1 text-sm font-medium text-gray-700">Habilidades (1 a 5)</legend>
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {catalogo.habilidades.map((h) => (
                                        <label key={h.valor} className="flex items-center justify-between gap-2 text-sm text-gray-700">
                                            <span>{h.texto}</span>
                                            <select
                                                value={v.habilidades[h.valor] ?? 3}
                                                onChange={(e) => setV((x) => ({ ...x, habilidades: { ...x.habilidades, [h.valor]: Number(e.target.value) } }))}
                                                className="h-8 rounded-lg border border-gray-300 px-2"
                                            >
                                                {[1, 2, 3, 4, 5].map((n) => (
                                                    <option key={n} value={n}>
                                                        {n} · {NIVELES[n]}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>
                                    ))}
                                </div>
                            </fieldset>
                        </SoloAvanzado>
                    </div>
                )}

                {pestana === "horario" && (
                    <div className="space-y-4">
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[420px] text-sm">
                                <thead>
                                    <tr className="text-left text-xs uppercase text-gray-500">
                                        <th className="py-1 pr-2 font-medium">Día</th>
                                        <th className="py-1 pr-2 font-medium">Trabaja</th>
                                        <th className="py-1 pr-2 font-medium">Entrada</th>
                                        <th className="py-1 font-medium">Salida</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {Object.entries(DIAS_SEMANA).map(([dia, nombre]) => {
                                        const h = v.horario.dias[dia] ?? null;
                                        return (
                                            <tr key={dia}>
                                                <td className="py-1 pr-2 text-gray-700">{nombre}</td>
                                                <td className="py-1 pr-2">
                                                    <input
                                                        type="checkbox"
                                                        checked={h !== null}
                                                        onChange={(e) => ponerDia(dia, e.target.checked ? { entrada: "09:00", salida: "18:00" } : null)}
                                                        className="size-4 rounded border-gray-300"
                                                        aria-label={`Trabaja el ${nombre}`}
                                                    />
                                                </td>
                                                <td className="py-1 pr-2">
                                                    <input type="time" disabled={h === null} value={h?.entrada ?? ""} onChange={(e) => h && ponerDia(dia, { ...h, entrada: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2 disabled:bg-gray-50" aria-label={`Entrada del ${nombre}`} />
                                                </td>
                                                <td className="py-1">
                                                    <input type="time" disabled={h === null} value={h?.salida ?? ""} onChange={(e) => h && ponerDia(dia, { ...h, salida: e.target.value })} className="h-8 rounded-lg border border-gray-300 px-2 disabled:bg-gray-50" aria-label={`Salida del ${nombre}`} />
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Campo etiqueta="Descanso desde">
                                <input
                                    type="time"
                                    value={v.horario.descanso.inicio ?? ""}
                                    onChange={(e) => setV((x) => ({ ...x, horario: { ...x.horario, descanso: { ...x.horario.descanso, inicio: e.target.value || null } } }))}
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo etiqueta="Minutos de descanso">
                                <input
                                    type="number"
                                    min={0}
                                    max={180}
                                    value={v.horario.descanso.minutos}
                                    onChange={(e) => setV((x) => ({ ...x, horario: { ...x.horario, descanso: { ...x.horario.descanso, minutos: Number(e.target.value) } } }))}
                                    className={inputClase}
                                />
                            </Campo>
                            <label className="flex items-center gap-2 self-end pb-2 text-sm text-gray-700">
                                <input
                                    type="checkbox"
                                    checked={v.horario.descanso.pago}
                                    onChange={(e) => setV((x) => ({ ...x, horario: { ...x.horario, descanso: { ...x.horario.descanso, pago: e.target.checked } } }))}
                                    className="size-4 rounded border-gray-300"
                                />
                                Descanso pago
                            </label>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <label className="flex items-center gap-2 text-sm text-gray-700">
                                <input type="checkbox" checked={v.permite_extra} onChange={(e) => poner("permite_extra", e.target.checked)} className="size-4 rounded border-gray-300" />
                                Puede quedarse después de hora para terminar una tarea (horas extra)
                            </label>
                            {v.permite_extra && (
                                <Campo etiqueta="Horas extra como máximo por día (minutos)">
                                    <input type="number" min={0} max={240} value={v.max_extra_min} onChange={(e) => poner("max_extra_min", Number(e.target.value))} className={inputClase} />
                                </Campo>
                            )}
                        </div>
                    </div>
                )}

                {pestana === "remuneracion" && (
                    <div className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Campo etiqueta="Modalidad de pago">
                                <select value={v.modalidad} onChange={(e) => poner("modalidad", e.target.value)} className={inputClase}>
                                    {catalogo.modalidades.map((m) => (
                                        <option key={m.valor} value={m.valor}>
                                            {m.texto}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                            <Campo etiqueta={v.modalidad === "mensual" ? "Sueldo mensual ($)" : v.modalidad === "jornal" ? "Valor de la jornada ($)" : "Valor de la hora ($)"}>
                                <input type="number" min={0} step="0.01" value={v.sueldo} onChange={(e) => poner("sueldo", e.target.value)} className={inputClase} />
                            </Campo>
                            <Campo etiqueta="Comisión sobre ventas (%)">
                                <input type="number" min={0} max={50} step="0.1" value={v.comisiones.ventas_pct ?? ""} onChange={(e) => poner("comisiones", { ...v.comisiones, ventas_pct: e.target.value === "" ? null : e.target.value })} className={inputClase} />
                            </Campo>
                            <Campo etiqueta="Comisión sobre reparaciones (%)">
                                <input type="number" min={0} max={50} step="0.1" value={v.comisiones.reparaciones_pct ?? ""} onChange={(e) => poner("comisiones", { ...v.comisiones, reparaciones_pct: e.target.value === "" ? null : e.target.value })} className={inputClase} />
                            </Campo>
                        </div>
                        <SoloAvanzado aviso="Comisión fija por orden, presentismo y objetivos con bonificación: en modo avanzado.">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Campo etiqueta="Comisión fija por orden entregada ($)">
                                    <input type="number" min={0} step="0.01" value={v.comisiones.por_orden ?? ""} onChange={(e) => poner("comisiones", { ...v.comisiones, por_orden: e.target.value === "" ? null : e.target.value })} className={inputClase} />
                                </Campo>
                                <Campo etiqueta="Bono por presentismo mensual ($)">
                                    <input type="number" min={0} step="0.01" value={v.bono_presentismo} onChange={(e) => poner("bono_presentismo", e.target.value)} className={inputClase} />
                                </Campo>
                            </div>
                            <fieldset className="mt-3">
                                <legend className="mb-1 text-sm font-medium text-gray-700">Objetivos del mes</legend>
                                {v.objetivos.length === 0 && <p className="text-xs text-gray-500">Sin objetivos.</p>}
                                <div className="space-y-2">
                                    {v.objetivos.map((o, i) => (
                                        <div key={i} className="flex flex-wrap items-center gap-2 text-sm">
                                            <select
                                                value={o.tipo}
                                                onChange={(e) => poner("objetivos", v.objetivos.map((x, j) => (j === i ? { ...x, tipo: e.target.value } : x)))}
                                                className="h-9 rounded-lg border border-gray-300 px-2"
                                                aria-label="Objetivo"
                                            >
                                                {catalogo.objetivos.map((ob) => (
                                                    <option key={ob.valor} value={ob.valor}>
                                                        {ob.texto}
                                                    </option>
                                                ))}
                                            </select>
                                            <input type="number" min={0} value={o.meta} onChange={(e) => poner("objetivos", v.objetivos.map((x, j) => (j === i ? { ...x, meta: e.target.value } : x)))} className="h-9 w-28 rounded-lg border border-gray-300 px-2" aria-label="Meta" placeholder="Meta" />
                                            <input type="number" min={0} value={o.bono} onChange={(e) => poner("objetivos", v.objetivos.map((x, j) => (j === i ? { ...x, bono: e.target.value } : x)))} className="h-9 w-32 rounded-lg border border-gray-300 px-2" aria-label="Bonificación" placeholder="Bono $" />
                                            <button type="button" onClick={() => poner("objetivos", v.objetivos.filter((_, j) => j !== i))} className="text-xs text-red-600 hover:underline">
                                                Quitar
                                            </button>
                                        </div>
                                    ))}
                                </div>
                                {v.objetivos.length < 6 && (
                                    <button type="button" onClick={() => poner("objetivos", [...v.objetivos, { tipo: catalogo.objetivos[0].valor, meta: 10, bono: 0 }])} className="mt-2 text-sm font-medium text-brand-600 hover:underline">
                                        Agregar objetivo
                                    </button>
                                )}
                            </fieldset>
                        </SoloAvanzado>
                    </div>
                )}

                <div className="mt-5 flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-4">
                    <p className="text-xs text-gray-500">{avanzado ? "Modo avanzado: se muestran todas las opciones." : "Modo simple: lo esencial. Los valores avanzados se conservan."}</p>
                    <div className="flex gap-2">
                        <button type="button" onClick={onCerrar} className="rounded-lg border border-gray-300 px-4 py-2 text-sm">
                            Cancelar
                        </button>
                        <button type="button" disabled={guardando} onClick={guardar} className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-50">
                            <UserCheck className="size-4" /> {esNuevo ? "Crear empleado" : "Guardar cambios"}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Detalle de un empleado

function DetalleEmpleado({ id, onCerrar }: { id: number; onCerrar: () => void }) {
    const [d, setD] = useState<Detalle | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        pedirJson<Detalle>(route("panel.simulacion.empleados.show", { empleado: id })).then((r) => (r.ok ? setD(r.datos) : setError(r.error)));
    }, [id]);

    return (
        <div className="fixed inset-0 z-[100] flex items-start justify-center overflow-y-auto bg-gray-900/50 p-4">
            <div role="dialog" aria-modal="true" aria-labelledby="titulo-detalle-empleado" className="my-6 w-full max-w-4xl rounded-2xl bg-white p-5 shadow-theme-lg">
                <div className="mb-3 flex items-start justify-between gap-3">
                    <h2 id="titulo-detalle-empleado" className="text-lg font-semibold text-gray-800">
                        {d ? `${d.empleado.nombre_completo} · ${d.empleado.rol_texto}` : "Empleado virtual"}
                    </h2>
                    <button type="button" onClick={onCerrar} aria-label="Cerrar">
                        <X className="size-5 text-gray-500" />
                    </button>
                </div>
                {error && <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{error}</p>}
                {!d && !error && <p className="text-sm text-gray-500">Cargando…</p>}
                {d && (
                    <div className="space-y-4">
                        <dl className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-5">
                            <Dato titulo="Tareas completadas" valor={d.empleado.indicadores.completadas} />
                            <Dato titulo="Errores" valor={d.empleado.indicadores.errores} />
                            <Dato titulo="Intervenciones" valor={d.empleado.indicadores.intervenciones} />
                            <Dato titulo="Horas trabajadas" valor={d.empleado.indicadores.horas} />
                            <Dato titulo="Rol en MobilPro" valor={d.empleado.usuario ? d.empleado.usuario.rol_texto : (d.empleado.actor ?? "—")} />
                        </dl>
                        {d.liquidacion && <TarjetaLiquidacion l={d.liquidacion} />}
                        <div>
                            <h3 className="mb-1 text-sm font-semibold text-gray-700">Tareas</h3>
                            {d.tareas.length === 0 ? (
                                <p className="text-sm text-gray-500">Sin tareas en esta corrida.</p>
                            ) : (
                                <ul className="max-h-64 divide-y divide-gray-100 overflow-y-auto text-sm">
                                    {d.tareas.map((t) => (
                                        <li key={t.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                                            <span>
                                                <span className="font-medium text-gray-800">{t.tipo}</span>
                                                {t.referencia && <span className="text-gray-500"> · {t.referencia}</span>}
                                                {t.resultado && <span className={t.estado === "fallida" ? "text-red-700" : "text-gray-500"}> — {t.resultado}</span>}
                                                {t.error && <span className="ml-1 rounded bg-amber-50 px-1 text-xs text-amber-700">{t.detectado ? "error detectado" : "con error"}</span>}
                                                {t.intervencion && <span className="ml-1 rounded bg-sky-50 px-1 text-xs text-sky-700">pidió ayuda</span>}
                                            </span>
                                            <span className="text-xs tabular-nums text-gray-500">
                                                {fechaHora(t.inicio)} · {t.minutos ?? "—"} min
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                        <div>
                            <h3 className="mb-1 text-sm font-semibold text-gray-700">Jornadas</h3>
                            {d.jornadas.length === 0 ? (
                                <p className="text-sm text-gray-500">Sin jornadas en esta corrida.</p>
                            ) : (
                                <div className="max-h-64 overflow-auto">
                                    <table className="w-full min-w-[620px] text-sm">
                                        <thead>
                                            <tr className="text-left text-xs uppercase text-gray-500">
                                                <th className="py-1 pr-2 font-medium">Fecha</th>
                                                <th className="py-1 pr-2 font-medium">Asistencia</th>
                                                <th className="py-1 pr-2 font-medium">Horario</th>
                                                <th className="py-1 pr-2 text-right font-medium">Trabajado</th>
                                                <th className="py-1 pr-2 text-right font-medium">Extra</th>
                                                <th className="py-1 pr-2 text-right font-medium">Tarde</th>
                                                <th className="py-1 text-right font-medium">Costo</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-gray-100">
                                            {d.jornadas.map((j) => (
                                                <tr key={j.fecha}>
                                                    <td className="py-1 pr-2 tabular-nums">{j.fecha.split("-").reverse().join("/")}</td>
                                                    <td className={`py-1 pr-2 ${COLOR_ASISTENCIA[j.clave] ?? ""}`}>
                                                        {j.asistencia}
                                                        {j.estado === "abierta" && <span className="ml-1 text-xs text-gray-400">(en curso)</span>}
                                                    </td>
                                                    <td className="py-1 pr-2 tabular-nums">{j.entrada ? `${j.entrada}–${j.salida ?? ""}` : "—"}</td>
                                                    <td className="py-1 pr-2 text-right tabular-nums">{horas(j.minutos_trabajados)}</td>
                                                    <td className="py-1 pr-2 text-right tabular-nums">{j.minutos_extra ? horas(j.minutos_extra) : "—"}</td>
                                                    <td className="py-1 pr-2 text-right tabular-nums">{j.minutos_tarde ? `${j.minutos_tarde} min` : "—"}</td>
                                                    <td className="py-1 text-right tabular-nums">{j.estado === "cerrada" ? moneda(j.total) : "—"}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ 8. Nómina y costos laborales

export function SeccionNomina({ version, avisar }: { version: number; avisar: Avisar }) {
    const [periodo, setPeriodo] = useState<string>("");
    const [empleado, setEmpleado] = useState<string>("");
    const [d, setD] = useState<DatosNomina | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [reglas, setReglas] = useState(false);

    const cargar = useCallback(async () => {
        const params: Record<string, string> = {};
        if (periodo) {
            params.periodo = periodo;
        }
        if (empleado) {
            params.empleado = empleado;
        }
        const r = await pedirJson<DatosNomina>(route("panel.simulacion.nomina", params));
        if (r.ok) {
            setD(r.datos);
            setError(null);
        } else {
            setError(r.error);
        }
    }, [periodo, empleado]);

    useEffect(() => {
        cargar();
    }, [cargar, version]);

    const c = d?.costos ?? null;

    return (
        <Panel
            titulo="Nómina y costos laborales"
            ayuda="Calculada con el reloj virtual: jornadas, horas extra, ausencias, llegadas tarde, comisiones y bonificaciones de la corrida. Es un indicador de la simulación; no se registra en la contabilidad."
            acciones={<Boton texto={reglas ? "Ocultar reglas" : "Reglas de liquidación"} onClick={() => setReglas((x) => !x)} />}
        >
            {reglas && <ReglasNomina avisar={avisar} />}
            {error && <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{error}</p>}
            {d && !d.corrida && <p className="text-sm text-gray-500">Todavía no hay corridas.</p>}
            {d?.corrida && (
                <>
                    <div className="mb-3 flex flex-wrap items-center gap-3 text-sm">
                        <span className="text-gray-500">
                            Corrida <span className="font-medium text-gray-700">{d.corrida.codigo}</span>
                        </span>
                        <select value={periodo} onChange={(e) => setPeriodo(e.target.value)} className="h-9 rounded-lg border border-gray-300 px-2" aria-label="Período">
                            <option value="">Toda la corrida</option>
                            {d.periodos.map((p) => (
                                <option key={p} value={p}>
                                    {nombreMes(p)}
                                </option>
                            ))}
                        </select>
                        {c && c.empleados.length > 1 && (
                            <select value={empleado} onChange={(e) => setEmpleado(e.target.value)} className="h-9 rounded-lg border border-gray-300 px-2" aria-label="Empleado">
                                <option value="">Todos los empleados</option>
                                {c.empleados.map((e) => (
                                    <option key={e.empleado_id} value={e.empleado_id}>
                                        {e.nombre}
                                    </option>
                                ))}
                            </select>
                        )}
                        {empleado && (
                            <button type="button" onClick={() => setEmpleado("")} className="text-xs text-brand-600 hover:underline">
                                Ver todos
                            </button>
                        )}
                    </div>

                    {!c || c.empleados.length === 0 ? (
                        <p className="text-sm text-gray-500">Sin jornadas cerradas en el período. La nómina se genera a medida que avanza el reloj virtual con empleados activos.</p>
                    ) : (
                        <>
                            <dl className="mb-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                                <Dato titulo={empleado ? "Costo del empleado" : "Nómina total"} valor={moneda(c.total)} />
                                <Dato titulo="Costo por hora trabajada" valor={c.costo_hora ? moneda(c.costo_hora) : "—"} />
                                <Dato titulo="Costo por jornada trabajada" valor={c.costo_jornada ? moneda(c.costo_jornada) : "—"} />
                                <Dato titulo="Horas / jornadas" valor={`${c.horas} h · ${c.jornadas}`} />
                            </dl>
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[760px] text-sm">
                                    <thead>
                                        <tr className="border-b border-gray-200 text-left text-xs uppercase text-gray-500">
                                            <th className="py-2 pr-3 font-medium">Empleado</th>
                                            <th className="py-2 pr-3 text-right font-medium">Horas</th>
                                            <SoloAvanzadoCelda>Extra</SoloAvanzadoCelda>
                                            <SoloAvanzadoCelda>Aus./tardes</SoloAvanzadoCelda>
                                            <th className="py-2 pr-3 text-right font-medium">Base</th>
                                            <SoloAvanzadoCelda>Descuentos</SoloAvanzadoCelda>
                                            <SoloAvanzadoCelda>Extras</SoloAvanzadoCelda>
                                            <th className="py-2 pr-3 text-right font-medium">Comisiones</th>
                                            <SoloAvanzadoCelda>Bonos</SoloAvanzadoCelda>
                                            <SoloAvanzadoCelda>Cargas</SoloAvanzadoCelda>
                                            <th className="py-2 pr-3 text-right font-medium">Total</th>
                                            <th className="py-2 text-right font-medium">$/hora</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {c.empleados.map((e) => (
                                            <tr key={e.empleado_id}>
                                                <td className="py-2 pr-3">
                                                    <p className="font-medium text-gray-800">{e.nombre}</p>
                                                    <p className="text-xs text-gray-500">
                                                        {e.rol} · {e.modalidad}
                                                    </p>
                                                </td>
                                                <td className="py-2 pr-3 text-right tabular-nums">{e.horas}</td>
                                                <SoloAvanzadoCelda dato>{e.horas_extra}</SoloAvanzadoCelda>
                                                <SoloAvanzadoCelda dato>
                                                    {e.ausencias} / {e.tardes}
                                                </SoloAvanzadoCelda>
                                                <td className="py-2 pr-3 text-right tabular-nums">{moneda(e.base)}</td>
                                                <SoloAvanzadoCelda dato>{moneda(e.descuentos)}</SoloAvanzadoCelda>
                                                <SoloAvanzadoCelda dato>{moneda(e.extras)}</SoloAvanzadoCelda>
                                                <td className="py-2 pr-3 text-right tabular-nums">{moneda(e.comisiones)}</td>
                                                <SoloAvanzadoCelda dato>{moneda(e.bonificaciones)}</SoloAvanzadoCelda>
                                                <SoloAvanzadoCelda dato>{moneda(e.cargas)}</SoloAvanzadoCelda>
                                                <td className="py-2 pr-3 text-right font-semibold tabular-nums">{moneda(e.total)}</td>
                                                <td className="py-2 text-right tabular-nums">{e.costo_hora ? moneda(e.costo_hora) : "—"}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}

                    {d.liquidaciones.length > 0 && (
                        <SoloAvanzado aviso="Liquidaciones del mes con objetivos y presentismo: en modo avanzado.">
                            <div className="mt-4">
                                <h4 className="mb-2 text-sm font-semibold text-gray-700">Liquidaciones de {nombreMes(d.periodo ?? "")}</h4>
                                <div className="grid gap-3 md:grid-cols-2">
                                    {d.liquidaciones.map((l) => (
                                        <div key={l.empleado_id} className="rounded-xl border border-gray-200 p-3">
                                            <p className="mb-1 font-medium text-gray-800">{l.nombre}</p>
                                            <TarjetaLiquidacion l={l} />
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </SoloAvanzado>
                    )}
                </>
            )}
        </Panel>
    );
}

function SoloAvanzadoCelda({ children, dato = false }: { children: React.ReactNode; dato?: boolean }) {
    if (!useAvanzado()) {
        return null;
    }
    return dato ? <td className="py-2 pr-3 text-right tabular-nums">{children}</td> : <th className="py-2 pr-3 text-right font-medium">{children}</th>;
}

function TarjetaLiquidacion({ l }: { l: Liquidacion }) {
    const filas: [string, string][] = [
        ["Básico", l.base],
        ["Descuentos (ausencias y tardes)", `-${l.descuentos}`],
        ["Horas extra", l.extras],
        ["Comisiones", l.comisiones],
        ["Bonificaciones", l.bonificaciones],
        ["Cargas sociales", l.cargas],
    ];
    const dt = l.detalle ?? {};
    return (
        <div className="text-sm">
            <p className="mb-1 text-xs text-gray-500">
                {nombreMes(l.periodo)} · {l.cerrada ? "liquidación cerrada" : "parcial (el mes virtual sigue en curso)"}
                {dt.jornadas !== undefined && ` · ${dt.jornadas} jornadas, ${dt.horas ?? 0} h, ${dt.ausencias ?? 0} ausencias, ${dt.tardes ?? 0} tardes`}
            </p>
            <ul className="space-y-0.5">
                {filas.map(([t, v]) => (
                    <li key={t} className="flex justify-between gap-2">
                        <span className="text-gray-600">{t}</span>
                        <span className="tabular-nums text-gray-800">{v.startsWith("-") ? `- ${moneda(v.slice(1))}` : moneda(v)}</span>
                    </li>
                ))}
                <li className="flex justify-between gap-2 border-t border-gray-100 pt-1 font-semibold">
                    <span>Total</span>
                    <span className="tabular-nums">{moneda(l.total)}</span>
                </li>
            </ul>
            {(dt.objetivos?.length ?? 0) > 0 && (
                <ul className="mt-2 space-y-0.5 text-xs">
                    {dt.objetivos!.map((o) => (
                        <li key={o.tipo} className={o.cumplido ? "text-emerald-700" : "text-gray-500"}>
                            {o.cumplido ? "✓" : "○"} {o.texto}: {o.logrado} de {o.meta} · bono {moneda(o.bono)}
                        </li>
                    ))}
                </ul>
            )}
            {dt.presentismo && Number(dt.presentismo.bono) > 0 && (
                <p className={`mt-1 text-xs ${dt.presentismo.cumple ? "text-emerald-700" : "text-gray-500"}`}>
                    Presentismo: {dt.presentismo.cumple ? "cumple" : "no cumple"} · {moneda(dt.presentismo.bono)}
                    {dt.presentismo.aplicado ? " (aplicado)" : ""}
                </p>
            )}
        </div>
    );
}

function ReglasNomina({ avisar }: { avisar: Avisar }) {
    const [config, setConfig] = useState<Config | null>(null);
    const [guardando, setGuardando] = useState(false);
    const avanzado = useAvanzado();

    useEffect(() => {
        pedirJson<DatosPersonal>(route("panel.simulacion.personal")).then((r) => r.ok && setConfig(r.datos.personal.config));
    }, []);

    if (!config) {
        return <p className="mb-3 text-sm text-gray-500">Cargando reglas…</p>;
    }

    const guardar = async () => {
        setGuardando(true);
        const r = await mandar<DatosPersonal>(route("panel.simulacion.personal.configurar"), "PUT", { config });
        setGuardando(false);
        avisar(r.ok ? "ok" : "error", r.ok ? (r.datos.mensaje ?? "Reglas guardadas.") : (r.error ?? "No se pudieron guardar las reglas."));
        if (r.ok) {
            setConfig(r.datos.personal.config);
        }
    };

    return (
        <div className="mb-4 rounded-xl border border-gray-200 bg-gray-50 p-3">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {Object.entries(TEXTO_CONFIG)
                    .filter(([, m]) => avanzado || !m.avanzado)
                    .map(([k, m]) =>
                        m.tipo === "booleano" ? (
                            <label key={k} className="flex items-center gap-2 text-sm text-gray-700">
                                <input type="checkbox" checked={Boolean(config[k])} onChange={(e) => setConfig({ ...config, [k]: e.target.checked })} className="size-4 rounded border-gray-300" />
                                {m.texto}
                            </label>
                        ) : m.tipo === "ausencia" ? (
                            <Campo key={k} etiqueta={m.texto}>
                                <select value={String(config[k])} onChange={(e) => setConfig({ ...config, [k]: e.target.value })} className={inputClase}>
                                    <option value="descontar">Se descuentan</option>
                                    <option value="pagar">Se pagan</option>
                                </select>
                            </Campo>
                        ) : (
                            <Campo key={k} etiqueta={`${m.texto}${m.unidad ? ` (${m.unidad})` : ""}`}>
                                <input type="number" min={0} value={String(config[k] ?? "")} onChange={(e) => setConfig({ ...config, [k]: e.target.value === "" ? "" : Number(e.target.value) })} className={inputClase} />
                            </Campo>
                        ),
                    )}
            </div>
            <div className="mt-3 flex justify-end">
                <Boton primario texto="Guardar reglas" deshabilitado={guardando} onClick={guardar} />
            </div>
            <p className="mt-1 text-xs text-gray-500">Los cambios se aplican a las jornadas que se cierren desde ahora; las ya liquidadas no se recalculan.</p>
        </div>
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

function horas(min: number): string {
    return `${Math.floor(min / 60)}:${String(min % 60).padStart(2, "0")} h`;
}

const MESES = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "septiembre", "octubre", "noviembre", "diciembre"];

function nombreMes(periodo: string): string {
    const [a, m] = periodo.split("-");
    return a && m ? `${MESES[Number(m) - 1] ?? m} ${a}` : periodo;
}
