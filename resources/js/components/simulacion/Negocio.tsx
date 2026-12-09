/**
 * Centro de simulación — bloque 3 (R6 + R7 + R8).
 *
 * 9.  Estado actual del negocio: factores combinados de los escenarios, conflictos (y cuál
 *     prevalece), clientes en el local, reclamos y economía simulada de la corrida.
 * 10. Clientes virtuales: lista con filtros, alta y edición, historial de cada cliente y
 *     perfiles configurables (rangos de rasgos y preferencias).
 * 11. Escenarios: crear, editar, activar, desactivar y programar escenarios combinables.
 * 12. Intervenciones y eventos programados: intervención inmediata o programada (con
 *     repetición), cancelación antes de ejecutarse e historial auditado.
 *
 * Nada de esto toca datos reales: todo vive en la base de demostración y avanza con el reloj
 * virtual de la corrida (no con la hora de la computadora).
 */
import { CalendarClock, History, Pencil, Plus, Power, SlidersHorizontal, Trash2, UserPlus, X, Zap } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { route } from "ziggy-js";
import { inputClase } from "@/components/clientes/ui";
import { Panel } from "@/components/graficos/Graficos";
import { Boton } from "@/components/simulacion/RelojSimulacion";
import { fechaHora, moneda, pedirJson } from "@/components/simulacion/tipos";
import { enviarJson } from "@/lib/http";
import { SoloAvanzado, useAvanzado } from "@/lib/modo";

// ------------------------------------------------------------------ Tipos

type Opcion = { valor: string; texto: string };
type Avisar = (tipo: "ok" | "error", texto: string) => void;
type Rasgo = { clave: string; texto: string; min: number; max: number };
type Condicion = { tipo: string; intensidad: number; opcion?: string | null; valor?: number | string | null };
type FilaCondicion = { escenario_id: number; escenario: string; prioridad: number; tipo: string; texto: string; intensidad: number; opcion: string | null; valor: number | null };

type Perfil = { id: number | null; clave?: string; nombre: string; descripcion: string | null; peso: number; activo: boolean; rasgos: Record<string, [number, number] | string> };

type Cliente = {
    id: number;
    codigo: string;
    nombre: string;
    apellido: string;
    nombre_completo: string;
    edad: number | null;
    perfil_id: number | null;
    perfil: string | null;
    origen: string;
    presupuesto: string;
    exigencia: number;
    paciencia_min: number;
    sensibilidad_precio: number;
    sensibilidad_espera: number;
    urgencia: number;
    frecuencia_dias: number;
    fidelidad: number;
    prob_regreso: number;
    prob_abandono: number;
    satisfaccion: number;
    preferencias: { interes?: string; medio?: string; producto?: string } | null;
    estado: string;
    estado_texto: string;
    visitas: number;
    compras: number;
    reparaciones: number;
    cotizaciones_aceptadas: number;
    cotizaciones_rechazadas: number;
    reclamos: number;
    garantias: number;
    abandonos: number;
    regresos: number;
    gasto_total: string;
    notas: string | null;
    ultima_visita: string | null;
    proxima_visita: string | null;
};

type Reclamo = { id: number; tipo: string; motivo: string; estado: string; cliente: string | null; cliente_id: number; creado: string | null; resuelto: string | null; resultado: string | null };

type Escenario = {
    id: number;
    nombre: string;
    descripcion: string | null;
    condiciones: Condicion[];
    prioridad: number;
    activo: boolean;
    origen: string;
    corrida_id: number | null;
    estado: "inactivo" | "programado" | "terminado" | "vigente";
    inicio: string | null;
    fin: string | null;
    duracion_min: number | null;
    texto: string;
};

type Intervencion = {
    id: number;
    tipo: string;
    texto: string;
    parametros: Record<string, unknown> | null;
    descripcion: string;
    motivo: string | null;
    estado: string;
    estado_texto: string;
    usuario: string | null;
    ejecutar_en: string | null;
    ejecutada_en: string | null;
    repeticion: { cada_min: number; veces: number } | null;
    numero: number;
    resultado: string | null;
    efecto: Record<string, unknown> | string | null;
    corrida_id: number | null;
};

type CatalogoCondicion = Opcion & { grupo: string; eje: string; descripcion: string; opciones: Opcion[] | null; campo_valor: string | null };

type DatosNegocio = {
    ahora: string | null;
    corrida_id: number | null;
    negocio: {
        factores: Record<string, number | boolean>;
        resumen: string[];
        condiciones: FilaCondicion[];
        conflictos: { eje: string; prevalece: FilaCondicion; descartadas: FilaCondicion[]; motivo: string }[];
        vigentes: { id: number; nombre: string; prioridad: number; origen: string; fin: string | null }[];
        clientes: { esperando: number; atendiendo: number; por_motivo: Record<string, number>; activos: number; total: number; perdidos: number; satisfaccion: number | null; fidelidad: number | null };
        reclamos: { abiertos: number; recientes: Reclamo[] };
        economia: { compras: string; gastos: string; estimadas: number } | null;
    };
    escenarios: Escenario[];
    programadas: Intervencion[];
    intervenciones: Intervencion[];
    perfiles: Perfil[];
    empleados: { id: number; nombre: string; rol: string }[];
    catalogo: {
        condiciones: { grupos: Opcion[]; condiciones: CatalogoCondicion[] };
        clientes: { rasgos: Rasgo[]; intereses: Opcion[]; medios: Opcion[]; productos: Opcion[]; estados: Opcion[]; hechos: Opcion[] };
        intervenciones: { tipos: (Opcion & { grupo: string })[]; fallas: Opcion[]; economicas: Opcion[]; tareas: Opcion[] };
        estados_intervencion: Opcion[];
    };
    mensaje?: string;
};

const COLOR_ESCENARIO: Record<Escenario["estado"], string> = {
    vigente: "bg-emerald-50 text-emerald-700",
    programado: "bg-sky-50 text-sky-700",
    terminado: "bg-gray-100 text-gray-600",
    inactivo: "bg-gray-100 text-gray-500",
};
const COLOR_INTERVENCION: Record<string, string> = {
    programada: "bg-sky-50 text-sky-700",
    ejecutada: "bg-emerald-50 text-emerald-700",
    cancelada: "bg-gray-100 text-gray-600",
    fallida: "bg-red-50 text-red-700",
};
const TEXTO_RECLAMO: Record<string, string> = { queja: "Queja", reclamo: "Reclamo", garantia: "Garantía" };
const TEXTO_ESTADO_RECLAMO: Record<string, string> = { abierto: "Abierto", atendiendo: "En atención", resuelto: "Resuelto", rechazado: "Rechazado", vencido: "Sin atender" };

async function mandar<T>(url: string, metodo: "POST" | "PUT", cuerpo: unknown): Promise<{ ok: boolean; datos: T & { mensaje?: string }; error: string | null }> {
    try {
        const r = await enviarJson<T & { mensaje?: string; errors?: Record<string, string[]> }>(url, metodo, cuerpo);
        const primero = r.datos.errors ? Object.values(r.datos.errors)[0]?.[0] : undefined;
        return { ok: r.ok, datos: r.datos, error: r.ok ? null : (primero ?? r.datos.message ?? `Error ${r.status}`) };
    } catch {
        return { ok: false, datos: {} as T & { mensaje?: string }, error: "No se pudo conectar con el servidor." };
    }
}

// ------------------------------------------------------------------ Contenedor

export type ParteNegocio = "estado" | "clientes" | "escenarios" | "intervenciones";
const TODAS_LAS_PARTES: ParteNegocio[] = ["estado", "clientes", "escenarios", "intervenciones"];

/**
 * Las cuatro secciones del negocio simulado comparten un mismo estado (se refresca cada 5 s).
 * R11: `partes` elige cuáles se dibujan (cada pestaña del Centro monta solo las suyas).
 */
export function SeccionesNegocio({
    version,
    avisar,
    onCambio,
    partes = TODAS_LAS_PARTES,
}: {
    version: number;
    avisar: Avisar;
    onCambio: () => void;
    partes?: ParteNegocio[];
}) {
    const [d, setD] = useState<DatosNegocio | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [ocupado, setOcupado] = useState(false);
    const [refresco, setRefresco] = useState(0);

    const cargar = useCallback(async () => {
        const r = await pedirJson<DatosNegocio>(route("panel.simulacion.negocio"));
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

    /** Envía una acción; si la respuesta trae el estado completo lo usa, si no, recarga. */
    const accion = async (url: string, metodo: "POST" | "PUT", cuerpo: unknown): Promise<boolean> => {
        setOcupado(true);
        const r = await mandar<Partial<DatosNegocio>>(url, metodo, cuerpo);
        setOcupado(false);
        if (!r.ok) {
            avisar("error", r.error ?? "La acción no se pudo completar.");
            return false;
        }
        avisar("ok", r.datos.mensaje ?? "Listo.");
        if (r.datos.negocio) {
            setD(r.datos as DatosNegocio);
        } else {
            cargar();
        }
        setRefresco((x) => x + 1);
        onCambio();
        return true;
    };

    if (!d) {
        return (
            <Panel titulo="Negocio simulado">
                {error ? <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{error}</p> : <p className="text-sm text-gray-500">Cargando…</p>}
            </Panel>
        );
    }

    return (
        <>
            {error && (
                <p role="alert" className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    No se pudo actualizar el negocio simulado: {error}. Se muestran los últimos datos recibidos.
                </p>
            )}
            {partes.includes("estado") && <SeccionEstado d={d} />}
            {partes.includes("clientes") && <SeccionClientes d={d} ocupado={ocupado} accion={accion} refresco={refresco + version} />}
            {partes.includes("escenarios") && <SeccionEscenarios d={d} ocupado={ocupado} accion={accion} />}
            {partes.includes("intervenciones") && <SeccionIntervenciones d={d} ocupado={ocupado} accion={accion} />}
        </>
    );
}

type Accion = (url: string, metodo: "POST" | "PUT", cuerpo: unknown) => Promise<boolean>;

// ------------------------------------------------------------------ 9. Estado del negocio

function SeccionEstado({ d }: { d: DatosNegocio }) {
    const n = d.negocio;
    const avanzado = useAvanzado();
    const pausa = n.factores.sistema_caido === true;

    return (
        <Panel
            titulo="Estado actual del negocio"
            ayuda="Cómo está el negocio simulado en la hora virtual de la corrida: qué escenarios rigen, cómo se combinan sus efectos, cuántos clientes hay en el local y qué reclamos quedan abiertos."
        >
            {d.ahora === null && <p className="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">No hay una corrida con reloj virtual: creá o reanudá una corrida para ver el negocio en marcha.</p>}
            {pausa && (
                <p role="alert" className="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                    Sistema caído: los empleados no pueden atender hasta que se resuelva la falla.
                </p>
            )}

            <dl className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-4 lg:grid-cols-8">
                <Dato titulo="Hora virtual" valor={d.ahora ? d.ahora.replace("T", " ") : "—"} />
                <Dato titulo="Esperando" valor={n.clientes.esperando} />
                <Dato titulo="Atendiendo" valor={n.clientes.atendiendo} />
                <Dato titulo="Clientes activos" valor={`${n.clientes.activos} de ${n.clientes.total}`} />
                <Dato titulo="Dejaron de venir" valor={n.clientes.perdidos} />
                <Dato titulo="Satisfacción" valor={n.clientes.satisfaccion ?? "—"} />
                <Dato titulo="Fidelidad" valor={n.clientes.fidelidad ?? "—"} />
                <Dato titulo="Reclamos abiertos" valor={n.reclamos.abiertos} />
            </dl>

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                <div>
                    <h4 className="mb-1 text-sm font-semibold text-gray-700">Efecto combinado de los escenarios</h4>
                    {n.resumen.length === 0 ? (
                        <p className="text-sm text-gray-500">Sin escenarios vigentes: condiciones normales.</p>
                    ) : (
                        <ul className="list-inside list-disc space-y-0.5 text-sm text-gray-700">
                            {n.resumen.map((r) => (
                                <li key={r}>{r}</li>
                            ))}
                        </ul>
                    )}
                    {n.vigentes.length > 0 && (
                        <p className="mt-2 text-xs text-gray-500">
                            Vigentes: {n.vigentes.map((v) => `${v.nombre} (prioridad ${v.prioridad}${v.fin ? `, hasta ${fechaHora(v.fin)}` : ""})`).join(" · ")}
                        </p>
                    )}
                </div>
                <div>
                    <h4 className="mb-1 text-sm font-semibold text-gray-700">Conflictos entre escenarios</h4>
                    {n.conflictos.length === 0 ? (
                        <p className="text-sm text-gray-500">No hay condiciones incompatibles.</p>
                    ) : (
                        <ul className="space-y-2 text-sm">
                            {n.conflictos.map((c) => (
                                <li key={c.eje} className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2">
                                    <p className="text-amber-900">
                                        Prevalece <strong>{c.prevalece.texto}</strong> de «{c.prevalece.escenario}» (prioridad {c.prevalece.prioridad}).
                                    </p>
                                    <p className="text-xs text-amber-800">
                                        Queda sin efecto: {c.descartadas.map((x) => `${x.texto} de «${x.escenario}» (prioridad ${x.prioridad})`).join(" · ")}. {c.motivo}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                <div>
                    <h4 className="mb-1 text-sm font-semibold text-gray-700">Reclamos recientes</h4>
                    {n.reclamos.recientes.length === 0 ? (
                        <p className="text-sm text-gray-500">Sin reclamos.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100 text-sm">
                            {n.reclamos.recientes.map((r) => (
                                <li key={r.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                                    <span>
                                        <span className="font-medium text-gray-800">{TEXTO_RECLAMO[r.tipo] ?? r.tipo}</span>
                                        <span className="text-gray-600"> · {r.cliente ?? "—"}</span>
                                        <span className="text-gray-500"> · {r.motivo}</span>
                                        {r.resultado && <span className="text-gray-500"> — {r.resultado}</span>}
                                    </span>
                                    <span className="text-xs text-gray-500">
                                        {TEXTO_ESTADO_RECLAMO[r.estado] ?? r.estado} · {r.creado}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
                <div>
                    <h4 className="mb-1 text-sm font-semibold text-gray-700">Economía simulada de la corrida</h4>
                    {n.economia ? (
                        <dl className="grid grid-cols-2 gap-2 text-sm">
                            <Dato titulo="Compras a proveedores" valor={moneda(n.economia.compras)} />
                            <Dato titulo="Gastos operativos" valor={moneda(n.economia.gastos)} />
                        </dl>
                    ) : (
                        <p className="text-sm text-gray-500">Sin corrida activa.</p>
                    )}
                    <p className="mt-2 text-xs text-gray-500">
                        Son movimientos de la simulación: no pasan por la contabilidad real ni modifican el tipo de cambio del sistema. Los ingresos salen de las ventas y reparaciones realmente
                        hechas en la demo.
                    </p>
                    {avanzado && n.economia && n.economia.estimadas > 0 && (
                        <p className="mt-1 text-xs text-gray-500">{n.economia.estimadas} compras con costo estimado (el artículo no tenía costo cargado).</p>
                    )}
                </div>
            </div>
        </Panel>
    );
}

// ------------------------------------------------------------------ 10. Clientes virtuales

type ListaClientes = { clientes: Cliente[]; total: number; pagina: number; paginas: number };
type EditableCliente = {
    nombre: string;
    apellido: string;
    perfil_id: number | null;
    preferencias: { interes: string; medio: string; producto: string };
    notas: string | null;
} & Record<string, unknown>;

function nuevoCliente(d: DatosNegocio): EditableCliente {
    const base: EditableCliente = { nombre: "", apellido: "", perfil_id: null, preferencias: { interes: "ambos", medio: "cualquiera", producto: "cualquiera" }, notas: null };
    const iniciales: Record<string, number | null> = {
        presupuesto: 50000,
        exigencia: 3,
        paciencia_min: 30,
        sensibilidad_precio: 3,
        sensibilidad_espera: 3,
        urgencia: 3,
        frecuencia_dias: 60,
        fidelidad: 40,
        prob_regreso: 40,
        prob_abandono: 15,
        edad: null,
    };
    for (const r of d.catalogo.clientes.rasgos) {
        base[r.clave] = iniciales[r.clave] ?? r.min;
    }
    return base;
}

function editableDeCliente(c: Cliente, d: DatosNegocio): EditableCliente {
    const e: EditableCliente = {
        nombre: c.nombre,
        apellido: c.apellido,
        perfil_id: c.perfil_id,
        preferencias: { interes: c.preferencias?.interes ?? "ambos", medio: c.preferencias?.medio ?? "cualquiera", producto: c.preferencias?.producto ?? "cualquiera" },
        notas: c.notas,
    };
    for (const r of d.catalogo.clientes.rasgos) {
        const v = (c as unknown as Record<string, unknown>)[r.clave];
        e[r.clave] = r.clave === "presupuesto" ? Number(v) : v;
    }
    return e;
}

function SeccionClientes({ d, ocupado, accion, refresco }: { d: DatosNegocio; ocupado: boolean; accion: Accion; refresco: number }) {
    const [filtros, setFiltros] = useState({ buscar: "", estado: "", perfil: "", origen: "" });
    const [pagina, setPagina] = useState(1);
    const [lista, setLista] = useState<ListaClientes | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [editando, setEditando] = useState<{ id: number | null; valores: EditableCliente } | null>(null);
    const [detalle, setDetalle] = useState<number | null>(null);
    const [perfiles, setPerfiles] = useState(false);
    const avanzado = useAvanzado();

    const cargar = useCallback(async () => {
        const q: Record<string, string | number> = { pagina };
        for (const [k, v] of Object.entries(filtros)) {
            if (v !== "") {
                q[k] = v;
            }
        }
        const r = await pedirJson<ListaClientes>(route("panel.simulacion.clientes", q));
        if (r.ok) {
            setLista(r.datos);
            setError(null);
        } else {
            setError(r.error);
        }
    }, [filtros, pagina]);

    useEffect(() => {
        const t = window.setTimeout(cargar, 250);
        return () => window.clearTimeout(t);
    }, [cargar, refresco]);

    useEffect(() => {
        const t = window.setInterval(() => {
            if (document.visibilityState === "visible") {
                cargar();
            }
        }, 10000);
        return () => window.clearInterval(t);
    }, [cargar]);

    const filtrar = (k: keyof typeof filtros, v: string) => {
        setFiltros((f) => ({ ...f, [k]: v }));
        setPagina(1);
    };

    return (
        <Panel
            titulo="Clientes virtuales"
            ayuda="Clientes ficticios de la simulación (no son clientes reales). Llegan según su perfil y los escenarios; esperan, evalúan cotizaciones, compran o dejan equipos, pagan, reclaman y vuelven o dejan de venir según su experiencia. Con la misma semilla de corrida, los clientes y sus decisiones se repiten."
            acciones={
                <div className="flex flex-wrap gap-2">
                    <Boton icono={<UserPlus className="size-4" />} texto="Nuevo cliente" deshabilitado={ocupado} onClick={() => setEditando({ id: null, valores: nuevoCliente(d) })} />
                    <Boton icono={<SlidersHorizontal className="size-4" />} texto="Perfiles" deshabilitado={ocupado} onClick={() => setPerfiles(true)} />
                </div>
            }
        >
            <div className="mb-3 grid gap-2 sm:grid-cols-4">
                <input aria-label="Buscar cliente" placeholder="Buscar por nombre o código" value={filtros.buscar} onChange={(e) => filtrar("buscar", e.target.value)} maxLength={60} className={inputClase} />
                <select aria-label="Estado" value={filtros.estado} onChange={(e) => filtrar("estado", e.target.value)} className={inputClase}>
                    <option value="">Todos los estados</option>
                    {d.catalogo.clientes.estados.map((s) => (
                        <option key={s.valor} value={s.valor}>
                            {s.texto}
                        </option>
                    ))}
                </select>
                <select aria-label="Perfil" value={filtros.perfil} onChange={(e) => filtrar("perfil", e.target.value)} className={inputClase}>
                    <option value="">Todos los perfiles</option>
                    {d.perfiles.map((p) => (
                        <option key={p.id ?? p.nombre} value={String(p.id)}>
                            {p.nombre}
                        </option>
                    ))}
                </select>
                <select aria-label="Origen" value={filtros.origen} onChange={(e) => filtrar("origen", e.target.value)} className={inputClase}>
                    <option value="">Generados y manuales</option>
                    <option value="generado">Generados por la simulación</option>
                    <option value="manual">Creados a mano</option>
                </select>
            </div>

            {error && <p className="mb-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{error}</p>}
            {!lista ? (
                <p className="text-sm text-gray-500">Cargando…</p>
            ) : lista.clientes.length === 0 ? (
                <p className="text-sm text-gray-500">No hay clientes virtuales con esos filtros. Aparecen solos cuando la corrida está en marcha y el negocio abierto.</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="min-w-full text-sm">
                        <thead>
                            <tr className="border-b border-gray-200 text-left text-xs uppercase text-gray-500">
                                <th className="py-2 pr-3">Cliente</th>
                                <th className="py-2 pr-3">Perfil</th>
                                <th className="py-2 pr-3">Estado</th>
                                <th className="py-2 pr-3 text-right">Presupuesto</th>
                                <th className="py-2 pr-3 text-right">Satisfacción</th>
                                <th className="py-2 pr-3 text-right">Fidelidad</th>
                                <th className="py-2 pr-3 text-right">Visitas</th>
                                <SoloAvanzado>
                                    <th className="py-2 pr-3 text-right">Compras / reparaciones</th>
                                    <th className="py-2 pr-3 text-right">Reclamos</th>
                                    <th className="py-2 pr-3 text-right">Gastó</th>
                                </SoloAvanzado>
                                <th className="py-2" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {lista.clientes.map((c) => (
                                <tr key={c.id}>
                                    <td className="py-2 pr-3">
                                        <button type="button" onClick={() => setDetalle(c.id)} className="text-left font-medium text-brand-600 hover:underline">
                                            {c.nombre_completo}
                                        </button>
                                        <span className="block text-xs text-gray-500">
                                            {c.codigo}
                                            {c.origen === "manual" ? " · creado a mano" : ""}
                                        </span>
                                    </td>
                                    <td className="py-2 pr-3 text-gray-600">{c.perfil ?? "—"}</td>
                                    <td className="py-2 pr-3">
                                        <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${c.estado === "en_local" ? "bg-emerald-50 text-emerald-700" : c.estado === "activo" ? "bg-gray-100 text-gray-700" : "bg-red-50 text-red-700"}`}>
                                            {c.estado_texto}
                                        </span>
                                    </td>
                                    <td className="py-2 pr-3 text-right tabular-nums">{moneda(c.presupuesto)}</td>
                                    <td className="py-2 pr-3 text-right tabular-nums">{c.satisfaccion}</td>
                                    <td className="py-2 pr-3 text-right tabular-nums">{c.fidelidad}</td>
                                    <td className="py-2 pr-3 text-right tabular-nums">{c.visitas}</td>
                                    <SoloAvanzado>
                                        <td className="py-2 pr-3 text-right tabular-nums">
                                            {c.compras} / {c.reparaciones}
                                        </td>
                                        <td className="py-2 pr-3 text-right tabular-nums">{c.reclamos}</td>
                                        <td className="py-2 pr-3 text-right tabular-nums">{moneda(c.gasto_total)}</td>
                                    </SoloAvanzado>
                                    <td className="py-2 text-right">
                                        <div className="flex justify-end gap-1">
                                            <button type="button" onClick={() => setDetalle(c.id)} className="rounded p-1 text-gray-500 hover:bg-gray-100" aria-label={`Historial de ${c.nombre_completo}`} title="Historial">
                                                <History className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setEditando({ id: c.id, valores: editableDeCliente(c, d) })}
                                                className="rounded p-1 text-gray-500 hover:bg-gray-100"
                                                aria-label={`Editar a ${c.nombre_completo}`}
                                                title="Editar"
                                            >
                                                <Pencil className="size-4" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <div className="mt-2 flex items-center justify-between text-xs text-gray-500">
                        <span>
                            {lista.total} clientes{avanzado ? ` · página ${lista.pagina} de ${lista.paginas}` : ""}
                        </span>
                        {lista.paginas > 1 && (
                            <span className="flex gap-2">
                                <Boton texto="Anterior" deshabilitado={pagina <= 1} onClick={() => setPagina((p) => p - 1)} />
                                <Boton texto="Siguiente" deshabilitado={pagina >= lista.paginas} onClick={() => setPagina((p) => p + 1)} />
                            </span>
                        )}
                    </div>
                </div>
            )}

            {editando && (
                <EditorCliente
                    d={d}
                    inicial={editando.valores}
                    esNuevo={editando.id === null}
                    onCerrar={() => setEditando(null)}
                    onGuardar={(v) =>
                        editando.id === null
                            ? accion(route("panel.simulacion.clientes.store"), "POST", v)
                            : accion(route("panel.simulacion.clientes.update", { cliente: editando.id }), "PUT", v)
                    }
                />
            )}
            {detalle !== null && <DetalleCliente id={detalle} onCerrar={() => setDetalle(null)} />}
            {perfiles && <EditorPerfiles d={d} onCerrar={() => setPerfiles(false)} onGuardar={(lista) => accion(route("panel.simulacion.perfiles"), "PUT", { perfiles: lista })} />}
        </Panel>
    );
}

function EditorCliente({
    d,
    inicial,
    esNuevo,
    onCerrar,
    onGuardar,
}: {
    d: DatosNegocio;
    inicial: EditableCliente;
    esNuevo: boolean;
    onCerrar: () => void;
    onGuardar: (v: EditableCliente) => Promise<boolean>;
}) {
    const [v, setV] = useState<EditableCliente>(inicial);
    const [guardando, setGuardando] = useState(false);
    const c = d.catalogo.clientes;
    const poner = (k: string, valor: unknown) => setV((x) => ({ ...x, [k]: valor }));
    const ponerPref = (k: "interes" | "medio" | "producto", valor: string) => setV((x) => ({ ...x, preferencias: { ...x.preferencias, [k]: valor } }));

    const guardar = async () => {
        setGuardando(true);
        const ok = await onGuardar({ ...v, notas: v.notas || null });
        setGuardando(false);
        if (ok) {
            onCerrar();
        }
    };

    return (
        <Modal titulo={esNuevo ? "Nuevo cliente virtual" : `Editar a ${inicial.nombre} ${inicial.apellido}`} subtitulo="Identidad ficticia: no crea un cliente real ni envía mensajes." onCerrar={onCerrar}>
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo etiqueta="Nombre">
                    <input value={v.nombre} onChange={(e) => poner("nombre", e.target.value)} maxLength={60} className={inputClase} autoFocus />
                </Campo>
                <Campo etiqueta="Apellido">
                    <input value={v.apellido} onChange={(e) => poner("apellido", e.target.value)} maxLength={60} className={inputClase} />
                </Campo>
                <Campo etiqueta="Perfil">
                    <select value={v.perfil_id ?? ""} onChange={(e) => poner("perfil_id", e.target.value === "" ? null : Number(e.target.value))} className={inputClase}>
                        <option value="">Sin perfil</option>
                        {d.perfiles.map((p) => (
                            <option key={p.id ?? p.nombre} value={p.id ?? ""}>
                                {p.nombre}
                            </option>
                        ))}
                    </select>
                </Campo>
                {c.rasgos.map((r) => (
                    <Campo key={r.clave} etiqueta={r.clave === "edad" ? `${r.texto} (opcional)` : r.texto}>
                        <input
                            type="number"
                            min={r.min}
                            max={r.max}
                            value={v[r.clave] === null || v[r.clave] === undefined ? "" : String(v[r.clave])}
                            onChange={(e) => poner(r.clave, e.target.value === "" ? null : Number(e.target.value))}
                            className={inputClase}
                        />
                    </Campo>
                ))}
                <Campo etiqueta="Le interesa">
                    <Selector opciones={c.intereses} valor={v.preferencias.interes} onCambio={(x) => ponerPref("interes", x)} />
                </Campo>
                <Campo etiqueta="Medio de pago preferido">
                    <Selector opciones={c.medios} valor={v.preferencias.medio} onCambio={(x) => ponerPref("medio", x)} />
                </Campo>
                <Campo etiqueta="Productos que busca">
                    <Selector opciones={c.productos} valor={v.preferencias.producto} onCambio={(x) => ponerPref("producto", x)} />
                </Campo>
                <Campo etiqueta="Notas" ancho>
                    <textarea value={v.notas ?? ""} onChange={(e) => poner("notas", e.target.value)} maxLength={500} rows={2} className={`${inputClase} h-auto py-2`} />
                </Campo>
            </div>
            <PieModal guardando={guardando} onCerrar={onCerrar} onGuardar={guardar} />
        </Modal>
    );
}

type DetalleDatos = {
    cliente: Cliente;
    historial: { id: number; instante: string | null; tipo: string; texto: string; detalle: string | null; importe: string | null; delta: number | null; satisfaccion: number | null; corrida_id: number | null }[];
    reclamos: Reclamo[];
};

function DetalleCliente({ id, onCerrar }: { id: number; onCerrar: () => void }) {
    const [d, setD] = useState<DetalleDatos | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        pedirJson<DetalleDatos>(route("panel.simulacion.clientes.show", { cliente: id })).then((r) => (r.ok ? setD(r.datos) : setError(r.error)));
    }, [id]);

    const c = d?.cliente;
    return (
        <Modal titulo={c ? `${c.nombre_completo} (${c.codigo})` : "Cliente virtual"} subtitulo="Historial del cliente en la simulación." onCerrar={onCerrar}>
            {error && <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{error}</p>}
            {!d || !c ? (
                !error && <p className="text-sm text-gray-500">Cargando…</p>
            ) : (
                <>
                    <dl className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                        <Dato titulo="Estado" valor={c.estado_texto} />
                        <Dato titulo="Perfil" valor={c.perfil ?? "—"} />
                        <Dato titulo="Satisfacción" valor={c.satisfaccion} />
                        <Dato titulo="Fidelidad" valor={c.fidelidad} />
                        <Dato titulo="Presupuesto" valor={moneda(c.presupuesto)} />
                        <Dato titulo="Paciencia" valor={`${c.paciencia_min} min`} />
                        <Dato titulo="Visitas / regresos" valor={`${c.visitas} / ${c.regresos}`} />
                        <Dato titulo="Abandonos" valor={c.abandonos} />
                        <Dato titulo="Compras" valor={c.compras} />
                        <Dato titulo="Reparaciones" valor={c.reparaciones} />
                        <Dato titulo="Cotizaciones (sí / no)" valor={`${c.cotizaciones_aceptadas} / ${c.cotizaciones_rechazadas}`} />
                        <Dato titulo="Gastó" valor={moneda(c.gasto_total)} />
                        <Dato titulo="Reclamos / garantías" valor={`${c.reclamos} / ${c.garantias}`} />
                        <Dato titulo="Última visita" valor={c.ultima_visita ? fechaHora(c.ultima_visita) : "—"} />
                        <Dato titulo="Próxima visita prevista" valor={c.proxima_visita ? fechaHora(c.proxima_visita) : "—"} />
                        <Dato titulo="Edad" valor={c.edad ?? "—"} />
                    </dl>

                    {d.reclamos.length > 0 && (
                        <div className="mt-4">
                            <h4 className="mb-1 text-sm font-semibold text-gray-700">Reclamos</h4>
                            <ul className="divide-y divide-gray-100 text-sm">
                                {d.reclamos.map((r) => (
                                    <li key={r.id} className="py-1.5">
                                        <span className="font-medium text-gray-800">{TEXTO_RECLAMO[r.tipo] ?? r.tipo}</span> · {r.motivo} · {TEXTO_ESTADO_RECLAMO[r.estado] ?? r.estado}
                                        {r.resultado && <span className="text-gray-500"> — {r.resultado}</span>}
                                        <span className="block text-xs text-gray-500">
                                            {r.creado}
                                            {r.resuelto ? ` → ${r.resuelto}` : ""}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <div className="mt-4">
                        <h4 className="mb-1 text-sm font-semibold text-gray-700">Historial</h4>
                        {d.historial.length === 0 ? (
                            <p className="text-sm text-gray-500">Todavía no tiene historial.</p>
                        ) : (
                            <ul className="max-h-80 divide-y divide-gray-100 overflow-y-auto text-sm">
                                {d.historial.map((h) => (
                                    <li key={h.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                                        <span>
                                            <span className="font-medium text-gray-800">{h.texto}</span>
                                            {h.detalle && <span className="text-gray-600"> · {h.detalle}</span>}
                                            {h.importe && <span className="text-gray-600"> · {moneda(h.importe)}</span>}
                                            {h.delta !== null && h.delta !== 0 && (
                                                <span className={h.delta > 0 ? "text-emerald-700" : "text-red-700"}>
                                                    {" "}
                                                    ({h.delta > 0 ? "+" : ""}
                                                    {h.delta} satisfacción)
                                                </span>
                                            )}
                                        </span>
                                        <span className="text-xs tabular-nums text-gray-500">{h.instante}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </>
            )}
        </Modal>
    );
}

function EditorPerfiles({ d, onCerrar, onGuardar }: { d: DatosNegocio; onCerrar: () => void; onGuardar: (lista: Perfil[]) => Promise<boolean> }) {
    const [lista, setLista] = useState<Perfil[]>(() => d.perfiles.map((p) => ({ ...p, rasgos: { ...p.rasgos } })));
    const [sel, setSel] = useState(0);
    const [guardando, setGuardando] = useState(false);
    const c = d.catalogo.clientes;
    const p = lista[sel];

    const cambiar = (cambios: Partial<Perfil>) => setLista((l) => l.map((x, i) => (i === sel ? { ...x, ...cambios } : x)));
    const rango = (k: string, i: 0 | 1, valor: number) => {
        const actual = (p.rasgos[k] as [number, number] | undefined) ?? [0, 0];
        const nuevo: [number, number] = i === 0 ? [valor, actual[1]] : [actual[0], valor];
        cambiar({ rasgos: { ...p.rasgos, [k]: nuevo } });
    };
    const agregar = () => {
        const base = lista[sel] ?? lista[0];
        setLista((l) => [...l, { id: null, nombre: "Nuevo perfil", descripcion: null, peso: 10, activo: true, rasgos: base ? { ...base.rasgos } : {} }]);
        setSel(lista.length);
    };
    const quitar = () => {
        if (lista.length <= 1) {
            return;
        }
        setLista((l) => l.filter((_, i) => i !== sel));
        setSel(0);
    };
    const guardar = async () => {
        setGuardando(true);
        const ok = await onGuardar(lista);
        setGuardando(false);
        if (ok) {
            onCerrar();
        }
    };

    return (
        <Modal titulo="Perfiles de clientes" subtitulo="Rangos con los que la simulación genera clientes nuevos (según el peso de cada perfil). Los clientes ya creados conservan sus rasgos." onCerrar={onCerrar} ancho>
            <div className="grid gap-4 md:grid-cols-[14rem_1fr]">
                <div>
                    <ul className="space-y-1">
                        {lista.map((x, i) => (
                            <li key={`${x.id ?? "n"}-${i}`}>
                                <button
                                    type="button"
                                    onClick={() => setSel(i)}
                                    className={`w-full rounded-lg px-3 py-1.5 text-left text-sm ${i === sel ? "bg-brand-50 font-medium text-brand-700" : "text-gray-700 hover:bg-gray-50"} ${x.activo ? "" : "opacity-60"}`}
                                >
                                    {x.nombre} <span className="text-xs text-gray-500">· peso {x.peso}</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                    <div className="mt-2 flex gap-2">
                        <Boton icono={<Plus className="size-4" />} texto="Agregar" deshabilitado={lista.length >= 20} onClick={agregar} />
                        <Boton icono={<Trash2 className="size-4" />} texto="Quitar" deshabilitado={lista.length <= 1} onClick={quitar} titulo="Quita el perfil de la lista; se elimina al guardar" />
                    </div>
                </div>
                {p && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Campo etiqueta="Nombre">
                            <input value={p.nombre} onChange={(e) => cambiar({ nombre: e.target.value })} maxLength={60} className={inputClase} />
                        </Campo>
                        <Campo etiqueta="Peso (frecuencia relativa)">
                            <input type="number" min={0} max={100} value={p.peso} onChange={(e) => cambiar({ peso: Number(e.target.value) })} className={inputClase} />
                        </Campo>
                        <Campo etiqueta="Descripción" ancho>
                            <input value={p.descripcion ?? ""} onChange={(e) => cambiar({ descripcion: e.target.value || null })} maxLength={255} className={inputClase} />
                        </Campo>
                        <label className="flex items-center gap-2 text-sm text-gray-700 sm:col-span-2">
                            <input type="checkbox" checked={p.activo} onChange={(e) => cambiar({ activo: e.target.checked })} className="size-4 rounded border-gray-300" />
                            Activo (genera clientes)
                        </label>
                        {c.rasgos.map((r) => {
                            const v = (p.rasgos[r.clave] as [number, number] | undefined) ?? [r.min, r.max];
                            return (
                                <fieldset key={r.clave} className="text-sm">
                                    <legend className="mb-1 text-gray-600">{r.texto}</legend>
                                    <div className="flex items-center gap-2">
                                        <input type="number" aria-label={`${r.texto}: mínimo`} min={r.min} max={r.max} value={v[0]} onChange={(e) => rango(r.clave, 0, Number(e.target.value))} className={inputClase} />
                                        <span className="text-gray-400">a</span>
                                        <input type="number" aria-label={`${r.texto}: máximo`} min={r.min} max={r.max} value={v[1]} onChange={(e) => rango(r.clave, 1, Number(e.target.value))} className={inputClase} />
                                    </div>
                                </fieldset>
                            );
                        })}
                        <Campo etiqueta="Le interesa">
                            <Selector opciones={c.intereses} valor={String(p.rasgos.interes ?? "ambos")} onCambio={(x) => cambiar({ rasgos: { ...p.rasgos, interes: x } })} />
                        </Campo>
                        <Campo etiqueta="Medio de pago">
                            <Selector opciones={c.medios} valor={String(p.rasgos.medio ?? "cualquiera")} onCambio={(x) => cambiar({ rasgos: { ...p.rasgos, medio: x } })} />
                        </Campo>
                        <Campo etiqueta="Productos">
                            <Selector opciones={c.productos} valor={String(p.rasgos.producto ?? "cualquiera")} onCambio={(x) => cambiar({ rasgos: { ...p.rasgos, producto: x } })} />
                        </Campo>
                    </div>
                )}
            </div>
            <PieModal guardando={guardando} onCerrar={onCerrar} onGuardar={guardar} texto="Guardar perfiles" />
        </Modal>
    );
}

// ------------------------------------------------------------------ 11. Escenarios

type EditableEscenario = { nombre: string; descripcion: string | null; condiciones: Condicion[]; prioridad: number; inicio: string; fin: string; duracion_min: string; activo?: boolean };

function SeccionEscenarios({ d, ocupado, accion }: { d: DatosNegocio; ocupado: boolean; accion: Accion }) {
    const [editando, setEditando] = useState<{ id: number | null; valores: EditableEscenario } | null>(null);
    const avanzado = useAvanzado();
    const condiciones = d.catalogo.condiciones.condiciones;
    const visibles = avanzado ? d.escenarios : d.escenarios.filter((e) => e.estado !== "terminado" || e.origen !== "intervencion");

    const nuevo = (): EditableEscenario => ({
        nombre: "",
        descripcion: null,
        condiciones: [{ tipo: condiciones[0]?.valor ?? "", intensidad: 3, opcion: condiciones[0]?.opciones?.[0]?.valor ?? null }],
        prioridad: 50,
        inicio: "",
        fin: "",
        duracion_min: "",
        activo: false,
    });
    const editable = (e: Escenario): EditableEscenario => ({
        nombre: e.nombre,
        descripcion: e.descripcion,
        condiciones: e.condiciones.map((c) => ({ ...c })),
        prioridad: e.prioridad,
        inicio: e.inicio ?? "",
        fin: e.fin ?? "",
        duracion_min: "",
    });

    return (
        <Panel
            titulo="Escenarios"
            ayuda="Condiciones comerciales, económicas y operativas que cambian cómo se comporta el negocio simulado. Se pueden combinar: los efectos se suman con topes y, si dos condiciones son incompatibles, prevalece la del escenario de mayor prioridad. No cambian el tipo de cambio ni la contabilidad reales."
            acciones={<Boton icono={<Plus className="size-4" />} texto="Nuevo escenario" deshabilitado={ocupado} onClick={() => setEditando({ id: null, valores: nuevo() })} />}
        >
            {visibles.length === 0 ? (
                <p className="text-sm text-gray-500">No hay escenarios configurados: el negocio funciona en condiciones normales.</p>
            ) : (
                <ul className="divide-y divide-gray-100">
                    {visibles.map((e) => (
                        <li key={e.id} className="flex flex-wrap items-start justify-between gap-3 py-2.5">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm">
                                    <span className="font-medium text-gray-800">{e.nombre}</span>{" "}
                                    <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${COLOR_ESCENARIO[e.estado]}`}>{e.estado.charAt(0).toUpperCase() + e.estado.slice(1)}</span>
                                    {e.origen === "intervencion" && <span className="ml-1 rounded-full bg-violet-50 px-2 py-0.5 text-xs font-medium text-violet-700">De una intervención</span>}
                                </p>
                                <p className="text-xs text-gray-600">{e.texto}</p>
                                {(e.inicio || e.fin) && (
                                    <p className="text-xs text-gray-500">
                                        {e.inicio ? `Desde ${e.inicio.replace("T", " ")}` : "Desde que se activa"}
                                        {e.fin ? ` hasta ${e.fin.replace("T", " ")}` : " sin fecha de fin"}
                                    </p>
                                )}
                                {e.descripcion && <p className="text-xs text-gray-500">{e.descripcion}</p>}
                            </div>
                            <div className="flex gap-2">
                                {e.origen !== "intervencion" && <Boton icono={<Pencil className="size-4" />} texto="Editar" deshabilitado={ocupado} onClick={() => setEditando({ id: e.id, valores: editable(e) })} />}
                                <Boton
                                    icono={<Power className="size-4" />}
                                    texto={e.activo ? "Desactivar" : "Activar"}
                                    primario={!e.activo}
                                    deshabilitado={ocupado}
                                    onClick={() => accion(route("panel.simulacion.escenarios.estado", { escenario: e.id }), "POST", { activo: !e.activo })}
                                />
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            {editando && (
                <EditorEscenario
                    d={d}
                    inicial={editando.valores}
                    esNuevo={editando.id === null}
                    onCerrar={() => setEditando(null)}
                    onGuardar={(v) =>
                        editando.id === null
                            ? accion(route("panel.simulacion.escenarios.store"), "POST", v)
                            : accion(route("panel.simulacion.escenarios.update", { escenario: editando.id }), "PUT", v)
                    }
                />
            )}
        </Panel>
    );
}

function EditorEscenario({
    d,
    inicial,
    esNuevo,
    onCerrar,
    onGuardar,
}: {
    d: DatosNegocio;
    inicial: EditableEscenario;
    esNuevo: boolean;
    onCerrar: () => void;
    onGuardar: (v: Record<string, unknown>) => Promise<boolean>;
}) {
    const [v, setV] = useState<EditableEscenario>(inicial);
    const [guardando, setGuardando] = useState(false);
    const cat = d.catalogo.condiciones;
    const def = (tipo: string) => cat.condiciones.find((c) => c.valor === tipo);
    const ponerCond = (i: number, c: Partial<Condicion>) => setV((x) => ({ ...x, condiciones: x.condiciones.map((y, j) => (j === i ? { ...y, ...c } : y)) }));

    // Ejes repetidos dentro del mismo escenario: se avisa antes de guardar.
    const ejes = v.condiciones.map((c) => def(c.tipo)?.eje ?? c.tipo);
    const repetidos = ejes.filter((e, i) => ejes.indexOf(e) !== i);

    const guardar = async () => {
        setGuardando(true);
        const ok = await onGuardar({
            nombre: v.nombre,
            descripcion: v.descripcion || null,
            condiciones: v.condiciones.map((c) => ({ tipo: c.tipo, intensidad: c.intensidad, opcion: c.opcion || null, valor: c.valor === "" || c.valor === undefined ? null : c.valor })),
            prioridad: v.prioridad,
            inicio: v.inicio || null,
            fin: v.fin || null,
            duracion_min: v.duracion_min === "" ? null : Number(v.duracion_min),
            ...(esNuevo ? { activo: v.activo ?? false } : {}),
        });
        setGuardando(false);
        if (ok) {
            onCerrar();
        }
    };

    return (
        <Modal titulo={esNuevo ? "Nuevo escenario" : `Editar «${inicial.nombre}»`} subtitulo="Las fechas son de la hora virtual de la simulación." onCerrar={onCerrar} ancho>
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo etiqueta="Nombre">
                    <input value={v.nombre} onChange={(e) => setV({ ...v, nombre: e.target.value })} maxLength={80} className={inputClase} autoFocus />
                </Campo>
                <Campo etiqueta="Prioridad (0–100: gana la mayor ante un conflicto)">
                    <input type="number" min={0} max={100} value={v.prioridad} onChange={(e) => setV({ ...v, prioridad: Number(e.target.value) })} className={inputClase} />
                </Campo>
                <Campo etiqueta="Descripción" ancho>
                    <input value={v.descripcion ?? ""} onChange={(e) => setV({ ...v, descripcion: e.target.value })} maxLength={255} className={inputClase} />
                </Campo>
                <Campo etiqueta="Inicio (vacío: al activarlo)">
                    <input type="datetime-local" value={v.inicio} onChange={(e) => setV({ ...v, inicio: e.target.value })} className={inputClase} />
                </Campo>
                <Campo etiqueta="Fin (vacío: sin fin, o usar la duración)">
                    <input type="datetime-local" value={v.fin} onChange={(e) => setV({ ...v, fin: e.target.value, duracion_min: e.target.value ? "" : v.duracion_min })} className={inputClase} />
                </Campo>
                <Campo etiqueta="Duración en minutos virtuales (en lugar del fin)">
                    <input type="number" min={1} max={525600} value={v.duracion_min} disabled={v.fin !== ""} onChange={(e) => setV({ ...v, duracion_min: e.target.value })} className={inputClase} />
                </Campo>
                {esNuevo && (
                    <label className="flex items-center gap-2 self-end pb-2 text-sm text-gray-700">
                        <input type="checkbox" checked={v.activo ?? false} onChange={(e) => setV({ ...v, activo: e.target.checked })} className="size-4 rounded border-gray-300" />
                        Activarlo al guardar
                    </label>
                )}
            </div>

            <fieldset className="mt-4">
                <legend className="mb-2 text-sm font-semibold text-gray-700">Condiciones</legend>
                <div className="space-y-2">
                    {v.condiciones.map((c, i) => {
                        const dc = def(c.tipo);
                        return (
                            <div key={i} className="grid gap-2 rounded-lg border border-gray-200 p-2 sm:grid-cols-[1fr_9rem_10rem_auto]">
                                <div>
                                    <select
                                        aria-label="Condición"
                                        value={c.tipo}
                                        onChange={(e) => {
                                            const n = def(e.target.value);
                                            ponerCond(i, { tipo: e.target.value, opcion: n?.opciones?.[0]?.valor ?? null, valor: null });
                                        }}
                                        className={inputClase}
                                    >
                                        {cat.grupos.map((g) => (
                                            <optgroup key={g.valor} label={g.texto}>
                                                {cat.condiciones
                                                    .filter((x) => x.grupo === g.valor)
                                                    .map((x) => (
                                                        <option key={x.valor} value={x.valor}>
                                                            {x.texto}
                                                        </option>
                                                    ))}
                                            </optgroup>
                                        ))}
                                    </select>
                                    {dc && <p className="mt-1 text-xs text-gray-500">{dc.descripcion}</p>}
                                </div>
                                <label className="text-xs text-gray-600">
                                    Intensidad: {c.intensidad}/5
                                    <input type="range" min={1} max={5} value={c.intensidad} onChange={(e) => ponerCond(i, { intensidad: Number(e.target.value) })} className="w-full" />
                                </label>
                                <div>
                                    {dc?.opciones ? (
                                        <select aria-label="Opción" value={c.opcion ?? ""} onChange={(e) => ponerCond(i, { opcion: e.target.value })} className={inputClase}>
                                            {dc.opciones.map((o) => (
                                                <option key={o.valor} value={o.valor}>
                                                    {o.texto}
                                                </option>
                                            ))}
                                        </select>
                                    ) : dc?.campo_valor ? (
                                        <input
                                            type="number"
                                            min={0}
                                            max={40}
                                            step="0.5"
                                            aria-label={dc.campo_valor}
                                            placeholder={`${dc.campo_valor} (opcional)`}
                                            value={c.valor ?? ""}
                                            onChange={(e) => ponerCond(i, { valor: e.target.value })}
                                            className={inputClase}
                                        />
                                    ) : null}
                                </div>
                                <button
                                    type="button"
                                    disabled={v.condiciones.length <= 1}
                                    onClick={() => setV((x) => ({ ...x, condiciones: x.condiciones.filter((_, j) => j !== i) }))}
                                    className="self-start rounded p-2 text-gray-500 hover:bg-gray-100 disabled:opacity-40"
                                    aria-label="Quitar condición"
                                >
                                    <X className="size-4" />
                                </button>
                            </div>
                        );
                    })}
                </div>
                <div className="mt-2">
                    <Boton
                        icono={<Plus className="size-4" />}
                        texto="Agregar condición"
                        deshabilitado={v.condiciones.length >= 12}
                        onClick={() => setV((x) => ({ ...x, condiciones: [...x.condiciones, { tipo: cat.condiciones[0]?.valor ?? "", intensidad: 3, opcion: cat.condiciones[0]?.opciones?.[0]?.valor ?? null }] }))}
                    />
                </div>
                {repetidos.length > 0 && (
                    <p className="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        Hay condiciones que actúan sobre lo mismo dentro de este escenario: se aplica solo la primera de cada tipo.
                    </p>
                )}
            </fieldset>
            <PieModal guardando={guardando} onCerrar={onCerrar} onGuardar={guardar} />
        </Modal>
    );
}

// ------------------------------------------------------------------ 12. Intervenciones

type FormIntervencion = { tipo: string; parametros: Record<string, string | number | boolean | null>; motivo: string; cuando: "ahora" | "programar"; ejecutar_en: string; repetir: boolean; cada_min: string; veces: string };

/** Parámetros iniciales de cada tipo (los campos que muestra el formulario). */
function parametrosIniciales(tipo: string, d: DatosNegocio): FormIntervencion["parametros"] {
    const i = d.catalogo.intervenciones;
    switch (tipo) {
        case "cliente_agregar":
            return { motivo: "compra", perfil_id: null, nombre: "", apellido: "", presupuesto: "" };
        case "cliente_retirar":
            return { cliente_id: "" };
        case "cliente_presupuesto":
            return { cliente_id: "", presupuesto: 50000 };
        case "cliente_paciencia":
            return { cliente_id: "", paciencia_min: 30 };
        case "cliente_preferencia":
            return { cliente_id: "", interes: "", medio: "", producto: "" };
        case "demanda_extra":
            return { clientes: 5, motivo: "mixto", minutos: 60 };
        case "queja":
            return { cliente_id: "", motivo: "" };
        case "reclamo":
            return { cliente_id: "", motivo: "", orden_id: "", garantia: false };
        case "falla_operativa":
            return { condicion: i.fallas[0]?.valor ?? "", intensidad: 3, duracion_min: 120 };
        case "empleado_ausente":
        case "empleado_reincorporar":
            return { empleado_id: d.empleados[0]?.id ?? "" };
        case "repuestos":
            return { accion: "agotar", articulo_id: "", cantidad: "", duracion_min: "" };
        case "demora_proveedor":
            return { dias: 3, duracion_min: "" };
        case "prioridad":
            return { tarea: i.tareas[0]?.valor ?? "", puntos: 20 };
        case "condicion_economica":
            return { condicion: i.economicas[0]?.valor ?? "", intensidad: 3, duracion_min: "" };
        case "promocion":
            return { descuento_pct: 10, duracion_min: 480 };
        case "precios":
            return { alcance: "articulo", articulo_id: "", porcentaje: 10 };
        case "stock":
            return { articulo_id: "", cantidad: 10, motivo: "" };
        case "devolucion":
            return { venta_id: "", motivo: "", destino: "stock" };
        default:
            return {};
    }
}

/** Saca los campos vacíos (los opcionales no se mandan) y convierte números. */
function limpiar(p: FormIntervencion["parametros"]): Record<string, unknown> {
    const out: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(p)) {
        if (v === "" || v === null) {
            continue;
        }
        out[k] = typeof v === "string" && /^-?\d+(\.\d+)?$/.test(v) && !["motivo", "nombre", "apellido"].includes(k) ? Number(v) : v;
    }
    return out;
}

function SeccionIntervenciones({ d, ocupado, accion }: { d: DatosNegocio; ocupado: boolean; accion: Accion }) {
    const tipos = d.catalogo.intervenciones.tipos;
    const inicial = (tipo: string): FormIntervencion => ({ tipo, parametros: parametrosIniciales(tipo, d), motivo: "", cuando: "ahora", ejecutar_en: "", repetir: false, cada_min: "60", veces: "3" });
    const [f, setF] = useState<FormIntervencion>(() => inicial(tipos[0]?.valor ?? "demanda_extra"));
    const [filtro, setFiltro] = useState("");
    const avanzado = useAvanzado();
    const sinCorrida = d.corrida_id === null || d.ahora === null;

    const poner = (k: string, v: string | number | boolean | null) => setF((x) => ({ ...x, parametros: { ...x.parametros, [k]: v } }));

    const enviarForm = async () => {
        const ok = await accion(route("panel.simulacion.intervenciones.store"), "POST", {
            tipo: f.tipo,
            parametros: limpiar(f.parametros),
            motivo: f.motivo || null,
            cuando: f.cuando,
            ejecutar_en: f.cuando === "programar" ? f.ejecutar_en : null,
            repeticion: f.cuando === "programar" && f.repetir ? { cada_min: Number(f.cada_min), veces: Number(f.veces) } : null,
        });
        if (ok) {
            setF(inicial(f.tipo));
        }
    };

    const historial = filtro ? d.intervenciones.filter((i) => i.estado === filtro) : d.intervenciones;

    return (
        <Panel
            titulo="Intervenciones y eventos programados"
            ayuda="Cambios manuales durante una corrida en marcha, sin detener el motor. Se ejecutan ya o en una hora virtual (también repetidos), las procesa el reloj virtual aunque el navegador esté cerrado y quedan auditadas con usuario, motivo, resultado y efecto. Las pendientes sobreviven a la pausa y viajan en los puntos de control."
        >
            {sinCorrida && <p className="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">Para intervenir tiene que haber una corrida activa con reloj virtual.</p>}

            <div className="rounded-xl border border-gray-200 bg-gray-50 p-3">
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <Campo etiqueta="Intervención">
                        <select value={f.tipo} onChange={(e) => setF(inicial(e.target.value))} className={inputClase}>
                            {[...new Set(tipos.map((t) => t.grupo))].map((g) => (
                                <optgroup key={g} label={g}>
                                    {tipos
                                        .filter((t) => t.grupo === g)
                                        .map((t) => (
                                            <option key={t.valor} value={t.valor}>
                                                {t.texto}
                                            </option>
                                        ))}
                                </optgroup>
                            ))}
                        </select>
                    </Campo>
                    <ParametrosIntervencion f={f} d={d} poner={poner} />
                    <Campo etiqueta="Motivo (queda en la auditoría)" ancho>
                        <input value={f.motivo} onChange={(e) => setF({ ...f, motivo: e.target.value })} maxLength={255} className={inputClase} placeholder="Por qué se hace este cambio" />
                    </Campo>
                </div>

                <div className="mt-3 flex flex-wrap items-end gap-3">
                    <fieldset className="flex gap-3 text-sm text-gray-700">
                        <legend className="sr-only">Cuándo</legend>
                        <label className="flex items-center gap-1.5">
                            <input type="radio" name="cuando" checked={f.cuando === "ahora"} onChange={() => setF({ ...f, cuando: "ahora" })} />
                            Ahora
                        </label>
                        <label className="flex items-center gap-1.5">
                            <input type="radio" name="cuando" checked={f.cuando === "programar"} onChange={() => setF({ ...f, cuando: "programar", ejecutar_en: f.ejecutar_en || (d.ahora ?? "") })} />
                            Programar
                        </label>
                    </fieldset>
                    {f.cuando === "programar" && (
                        <>
                            <label className="text-sm">
                                <span className="mb-1 block text-gray-600">Hora virtual</span>
                                <input type="datetime-local" value={f.ejecutar_en} onChange={(e) => setF({ ...f, ejecutar_en: e.target.value })} className={inputClase} />
                            </label>
                            <label className="flex items-center gap-1.5 pb-2 text-sm text-gray-700">
                                <input type="checkbox" checked={f.repetir} onChange={(e) => setF({ ...f, repetir: e.target.checked })} className="size-4 rounded border-gray-300" />
                                Repetir
                            </label>
                            {f.repetir && (
                                <>
                                    <label className="text-sm">
                                        <span className="mb-1 block text-gray-600">Cada (min virtuales)</span>
                                        <input type="number" min={1} max={43200} value={f.cada_min} onChange={(e) => setF({ ...f, cada_min: e.target.value })} className={`${inputClase} w-32`} />
                                    </label>
                                    <label className="text-sm">
                                        <span className="mb-1 block text-gray-600">Veces en total</span>
                                        <input type="number" min={2} max={100} value={f.veces} onChange={(e) => setF({ ...f, veces: e.target.value })} className={`${inputClase} w-24`} />
                                    </label>
                                </>
                            )}
                        </>
                    )}
                    <div className="ml-auto">
                        <Boton
                            icono={f.cuando === "ahora" ? <Zap className="size-4" /> : <CalendarClock className="size-4" />}
                            texto={f.cuando === "ahora" ? "Ejecutar ahora" : "Programar"}
                            primario
                            deshabilitado={ocupado || sinCorrida}
                            onClick={enviarForm}
                        />
                    </div>
                </div>
            </div>

            <div className="mt-4">
                <h4 className="mb-1 text-sm font-semibold text-gray-700">Eventos programados pendientes</h4>
                {d.programadas.length === 0 ? (
                    <p className="text-sm text-gray-500">No hay intervenciones programadas en esta corrida.</p>
                ) : (
                    <ul className="divide-y divide-gray-100 text-sm">
                        {d.programadas.map((i) => (
                            <li key={i.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                                <span className="min-w-0 flex-1">
                                    <span className="font-medium text-gray-800">{i.texto}</span>
                                    <span className="text-gray-600"> · {i.descripcion}</span>
                                    {i.repeticion && (
                                        <span className="text-gray-500">
                                            {" "}
                                            · {i.numero}/{i.repeticion.veces}, cada {i.repeticion.cada_min} min
                                        </span>
                                    )}
                                    <span className="block text-xs text-gray-500">
                                        {i.ejecutar_en} · {i.usuario}
                                        {i.motivo ? ` · ${i.motivo}` : ""}
                                    </span>
                                </span>
                                <Boton
                                    icono={<X className="size-4" />}
                                    texto="Cancelar"
                                    deshabilitado={ocupado}
                                    onClick={() => accion(route("panel.simulacion.intervenciones.cancelar", { intervencion: i.id }), "POST", {})}
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <div className="mt-4">
                <div className="mb-1 flex flex-wrap items-center justify-between gap-2">
                    <h4 className="text-sm font-semibold text-gray-700">Historial de intervenciones</h4>
                    <select aria-label="Filtrar por estado" value={filtro} onChange={(e) => setFiltro(e.target.value)} className={`${inputClase} w-auto`}>
                        <option value="">Todas</option>
                        {d.catalogo.estados_intervencion
                            .filter((e) => e.valor !== "programada")
                            .map((e) => (
                                <option key={e.valor} value={e.valor}>
                                    {e.texto}
                                </option>
                            ))}
                    </select>
                </div>
                {historial.length === 0 ? (
                    <p className="text-sm text-gray-500">Sin intervenciones registradas en esta corrida.</p>
                ) : (
                    <ul className="divide-y divide-gray-100 text-sm">
                        {historial.slice(0, avanzado ? 60 : 15).map((i) => (
                            <li key={i.id} className="py-1.5">
                                <div className="flex flex-wrap justify-between gap-2">
                                    <span>
                                        <span className={`mr-1 rounded-full px-2 py-0.5 text-xs font-medium ${COLOR_INTERVENCION[i.estado] ?? "bg-gray-100 text-gray-600"}`}>{i.estado_texto}</span>
                                        <span className="font-medium text-gray-800">{i.texto}</span>
                                        <span className="text-gray-600"> · {i.descripcion}</span>
                                    </span>
                                    <span className="text-xs tabular-nums text-gray-500">{i.ejecutada_en ?? i.ejecutar_en}</span>
                                </div>
                                <p className="text-xs text-gray-500">
                                    {i.usuario}
                                    {i.motivo ? ` · motivo: ${i.motivo}` : ""}
                                    {i.resultado ? ` · ${i.resultado}` : ""}
                                </p>
                                {avanzado && i.efecto && <p className="break-words text-xs text-gray-400">Efecto: {typeof i.efecto === "string" ? i.efecto : JSON.stringify(i.efecto)}</p>}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Panel>
    );
}

/** Campos del tipo de intervención elegido. */
function ParametrosIntervencion({ f, d, poner }: { f: FormIntervencion; d: DatosNegocio; poner: (k: string, v: string | number | boolean | null) => void }) {
    const p = f.parametros;
    const i = d.catalogo.intervenciones;
    const c = d.catalogo.clientes;
    const num = (k: string, etiqueta: string, min: number, max: number, opcional = false) => (
        <Campo etiqueta={opcional ? `${etiqueta} (opcional)` : etiqueta}>
            <input type="number" min={min} max={max} value={p[k] === null || p[k] === undefined ? "" : String(p[k])} onChange={(e) => poner(k, e.target.value)} className={inputClase} />
        </Campo>
    );
    const texto = (k: string, etiqueta: string, max = 200) => (
        <Campo etiqueta={etiqueta}>
            <input value={String(p[k] ?? "")} onChange={(e) => poner(k, e.target.value)} maxLength={max} className={inputClase} />
        </Campo>
    );
    const lista = (k: string, etiqueta: string, opciones: Opcion[], vacio?: string) => (
        <Campo etiqueta={etiqueta}>
            <select value={String(p[k] ?? "")} onChange={(e) => poner(k, e.target.value)} className={inputClase}>
                {vacio !== undefined && <option value="">{vacio}</option>}
                {opciones.map((o) => (
                    <option key={o.valor} value={o.valor}>
                        {o.texto}
                    </option>
                ))}
            </select>
        </Campo>
    );
    const cliente = "cliente_id" in p ? <SelectorCliente valor={String(p.cliente_id ?? "")} onCambio={(v) => poner("cliente_id", v)} /> : null;
    const duracion = (opcional: boolean) => num("duracion_min", "Duración (min virtuales)", 1, 43200, opcional);
    const intensidad = (
        <Campo etiqueta={`Intensidad: ${p.intensidad}/5`}>
            <input type="range" min={1} max={5} value={Number(p.intensidad ?? 3)} onChange={(e) => poner("intensidad", Number(e.target.value))} className="w-full" />
        </Campo>
    );

    switch (f.tipo) {
        case "cliente_agregar":
            return (
                <>
                    {lista("motivo", "Viene a", [
                        { valor: "compra", texto: "Comprar" },
                        { valor: "reparacion", texto: "Reparar un equipo" },
                    ])}
                    {lista(
                        "perfil_id",
                        "Perfil",
                        d.perfiles.map((x) => ({ valor: String(x.id), texto: x.nombre })),
                        "Según los pesos",
                    )}
                    {texto("nombre", "Nombre (opcional)", 60)}
                    {texto("apellido", "Apellido (opcional)", 60)}
                    {num("presupuesto", "Presupuesto", 1000, 5000000, true)}
                </>
            );
        case "cliente_retirar":
            return cliente;
        case "cliente_presupuesto":
            return (
                <>
                    {cliente}
                    {num("presupuesto", "Nuevo presupuesto", 1000, 5000000)}
                </>
            );
        case "cliente_paciencia":
            return (
                <>
                    {cliente}
                    {num("paciencia_min", "Paciencia (min)", 3, 240)}
                </>
            );
        case "cliente_preferencia":
            return (
                <>
                    {cliente}
                    {lista("interes", "Le interesa", c.intereses, "Sin cambio")}
                    {lista("medio", "Medio de pago", c.medios, "Sin cambio")}
                    {lista("producto", "Productos", c.productos, "Sin cambio")}
                </>
            );
        case "demanda_extra":
            return (
                <>
                    {num("clientes", "Clientes que llegan", 1, 50)}
                    {lista("motivo", "Vienen a", [
                        { valor: "mixto", texto: "Comprar o reparar" },
                        { valor: "compra", texto: "Comprar" },
                        { valor: "reparacion", texto: "Reparar" },
                    ])}
                    {num("minutos", "Repartidos en (min)", 0, 480)}
                </>
            );
        case "queja":
            return (
                <>
                    {cliente}
                    {texto("motivo", "Motivo de la queja")}
                </>
            );
        case "reclamo":
            return (
                <>
                    {cliente}
                    {texto("motivo", "Motivo del reclamo")}
                    {num("orden_id", "Número interno de la orden", 1, 2147483647, true)}
                    <label className="flex items-center gap-2 self-end pb-2 text-sm text-gray-700">
                        <input type="checkbox" checked={p.garantia === true} onChange={(e) => poner("garantia", e.target.checked)} className="size-4 rounded border-gray-300" />
                        Es un pedido de garantía
                    </label>
                </>
            );
        case "falla_operativa":
            return (
                <>
                    {lista("condicion", "Falla", i.fallas)}
                    {intensidad}
                    {duracion(false)}
                </>
            );
        case "empleado_ausente":
        case "empleado_reincorporar":
            return d.empleados.length === 0 ? (
                <p className="self-end pb-2 text-sm text-gray-500">No hay empleados virtuales.</p>
            ) : (
                lista(
                    "empleado_id",
                    "Empleado",
                    d.empleados.map((e) => ({ valor: String(e.id), texto: e.nombre })),
                )
            );
        case "repuestos":
            return (
                <>
                    {lista("accion", "Acción", [
                        { valor: "agotar", texto: "Faltan repuestos" },
                        { valor: "reponer", texto: "Vuelven a conseguirse / ingresan" },
                    ])}
                    {num("articulo_id", "Número interno del artículo", 1, 2147483647, true)}
                    {p.articulo_id !== "" && num("cantidad", "Cantidad", 1, 100, true)}
                    {p.articulo_id === "" && p.accion === "agotar" && duracion(true)}
                </>
            );
        case "demora_proveedor":
            return (
                <>
                    {num("dias", "Días de demora", 1, 30)}
                    {duracion(true)}
                </>
            );
        case "resolver_emergencia":
            return <p className="self-end pb-2 text-sm text-gray-500">Termina las fallas vigentes y retoma las tareas interrumpidas.</p>;
        case "prioridad":
            return (
                <>
                    {lista("tarea", "Tarea", i.tareas)}
                    {num("puntos", "Puntos de prioridad (−50 a 50)", -50, 50)}
                </>
            );
        case "condicion_economica":
            return (
                <>
                    {lista("condicion", "Condición", i.economicas)}
                    {intensidad}
                    {duracion(true)}
                </>
            );
        case "promocion":
            return (
                <>
                    {num("descuento_pct", "Descuento (%)", 1, 40)}
                    {duracion(false)}
                </>
            );
        case "precios":
            return (
                <>
                    {lista("alcance", "Artículos", [
                        { valor: "articulo", texto: "Un artículo" },
                        { valor: "todos", texto: "Todos los artículos activos" },
                    ])}
                    {p.alcance === "articulo" && num("articulo_id", "Número interno del artículo", 1, 2147483647)}
                    {num("porcentaje", "Cambio de precio (%, −50 a 300)", -50, 300)}
                </>
            );
        case "stock":
            return (
                <>
                    {num("articulo_id", "Número interno del artículo", 1, 2147483647)}
                    {num("cantidad", "Unidades (negativo para dar de baja)", -500, 500)}
                    {texto("motivo", "Motivo (opcional)")}
                </>
            );
        case "devolucion":
            return (
                <>
                    {num("venta_id", "Número interno de la venta", 1, 2147483647, true)}
                    {texto("motivo", "Motivo de la devolución")}
                    {lista("destino", "El producto vuelve a", [
                        { valor: "stock", texto: "Stock para la venta" },
                        { valor: "revision", texto: "Revisión" },
                    ])}
                </>
            );
        default:
            return null;
    }
}

/** Elige un cliente virtual buscándolo por nombre o código. */
function SelectorCliente({ valor, onCambio }: { valor: string; onCambio: (id: string) => void }) {
    const [buscar, setBuscar] = useState("");
    const [opciones, setOpciones] = useState<Cliente[]>([]);

    useEffect(() => {
        const t = window.setTimeout(async () => {
            const r = await pedirJson<ListaClientes>(route("panel.simulacion.clientes", buscar ? { buscar } : {}));
            if (r.ok) {
                setOpciones(r.datos.clientes);
            }
        }, 250);
        return () => window.clearTimeout(t);
    }, [buscar]);

    return (
        <Campo etiqueta="Cliente virtual">
            <div className="flex gap-1">
                <input aria-label="Buscar cliente virtual" placeholder="Buscar" value={buscar} onChange={(e) => setBuscar(e.target.value)} maxLength={60} className={`${inputClase} w-24`} />
                <select value={valor} onChange={(e) => onCambio(e.target.value)} className={inputClase}>
                    <option value="">Elegí un cliente</option>
                    {opciones.map((c) => (
                        <option key={c.id} value={String(c.id)}>
                            {c.nombre_completo} ({c.codigo}) · {c.estado_texto}
                        </option>
                    ))}
                </select>
            </div>
        </Campo>
    );
}

// ------------------------------------------------------------------ Comunes

function Modal({ titulo, subtitulo, onCerrar, children, ancho = false }: { titulo: string; subtitulo?: string; onCerrar: () => void; children: React.ReactNode; ancho?: boolean }) {
    useEffect(() => {
        const tecla = (e: KeyboardEvent) => e.key === "Escape" && onCerrar();
        window.addEventListener("keydown", tecla);
        return () => window.removeEventListener("keydown", tecla);
    }, [onCerrar]);

    return (
        <div className="fixed inset-0 z-[100] flex items-start justify-center overflow-y-auto bg-gray-900/50 p-4">
            <div role="dialog" aria-modal="true" aria-label={titulo} className={`my-6 w-full ${ancho ? "max-w-4xl" : "max-w-3xl"} rounded-2xl bg-white p-5 shadow-theme-lg`}>
                <div className="mb-3 flex items-start justify-between gap-3">
                    <div>
                        <h2 className="text-lg font-semibold text-gray-800">{titulo}</h2>
                        {subtitulo && <p className="text-xs text-gray-500">{subtitulo}</p>}
                    </div>
                    <button type="button" onClick={onCerrar} aria-label="Cerrar">
                        <X className="size-5 text-gray-500" />
                    </button>
                </div>
                {children}
            </div>
        </div>
    );
}

function PieModal({ guardando, onCerrar, onGuardar, texto = "Guardar" }: { guardando: boolean; onCerrar: () => void; onGuardar: () => void; texto?: string }) {
    return (
        <div className="mt-5 flex justify-end gap-2">
            <Boton texto="Cancelar" onClick={onCerrar} />
            <Boton texto={guardando ? "Guardando…" : texto} primario deshabilitado={guardando} onClick={onGuardar} />
        </div>
    );
}

function Selector({ opciones, valor, onCambio }: { opciones: Opcion[]; valor: string; onCambio: (v: string) => void }) {
    return (
        <select value={valor} onChange={(e) => onCambio(e.target.value)} className={inputClase}>
            {opciones.map((o) => (
                <option key={o.valor} value={o.valor}>
                    {o.texto}
                </option>
            ))}
        </select>
    );
}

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
