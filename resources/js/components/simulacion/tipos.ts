/**
 * Simulador (bloque 1: R0–R2): tipos y utilidades compartidas entre el panel flotante y el
 * Centro de simulación. Todo lo que muestran viene del servidor (estado real).
 */
import { enviarJson } from "@/lib/http";

export type Evento = {
    id: number;
    hora: string;
    dia: string;
    actor: string;
    rol: string;
    rol_texto: string;
    categoria: string;
    accion: string;
    entidad: string | null;
    referencia: string | null;
    resultado: string | null;
    tipo: string;
    codigo: string | null;
    corrida_id: number | null;
    ciclo_id: number | null;
    duracion_ms: number | null;
    error: string | null;
    registrado: string | null;
    enlace: string | null;
};

export type Salud =
    | "detenido"
    | "iniciando"
    | "no_arranco"
    | "funcionando"
    | "pausado"
    | "deteniendo"
    | "sin_respuesta"
    | "detenido_inesperadamente"
    | "error_lanzamiento"
    | "error";

export type Motor = {
    estado: string;
    salud: Salud;
    salud_texto: string;
    aviso: string | null;
    proceso_activo: boolean | null;
    pid: number | null;
    version: string | null;
    intervalo_ms: number;
    latido: string | null;
    latido_hace_s: number | null;
    ultimo_ciclo: { numero: number; fecha: string | null; resultado: string | null } | null;
    ciclos: number;
    exitosas: number;
    fallidas: number;
    sin_operacion: number;
    ultimo_error: string | null;
    ultimo_error_fecha: string | null;
    memoria_mb: number | null;
    motivo_detencion: string | null;
    lanzamiento: { pid: number | null; fecha: string | null; error: string | null } | null;
    arranque_espera_s: number | null;
    arranque_limite_s: number;
};

export type EstadoLocal = {
    abierto: boolean;
    texto: string;
    motivo: string | null;
    franja_hoy: string | null;
    proximo_cambio: string | null;
    proximo_cambio_texto: string | null;
};

export type Reloj = {
    estado: "detenido" | "corriendo" | "pausado";
    estado_texto: string;
    avanza: boolean;
    espera: string | null;
    velocidad: number;
    velocidades: number[];
    zona: string;
    instante: string | null;
    fecha: string | null;
    hora: string | null;
    dia_semana: string | null;
    mes: string | null;
    anio: number | null;
    inicio: string | null;
    actualizado: string | null;
    medido: string;
    real_ms: number;
    virtual_ms: number;
    virtual_normal_ms: number;
    avance_manual_ms: number;
    local: EstadoLocal | null;
    unidades: { valor: string; texto: string; max: number }[];
    corrida_id: number | null;
};

export type Indicador = { texto: string; valor: number | string | null; unidad?: string | null; nota?: string | null };

export type Resultados = {
    calculado: string;
    operaciones: { exitosas: number; rechazadas: number; fallidas: number; sin_operacion: number; total: number };
    eventos: number;
    errores: number;
    tiempo: { real_ms: number; virtual_ms: number };
    grupos: Record<string, Record<string, Indicador>>;
    pendientes: { clave: string; texto: string; motivo: string }[];
};

export type Calendario = {
    semana: Record<string, { apertura: string; cierre: string } | null>;
    feriados: { fecha: string; motivo: string | null }[];
    especiales: { fecha: string; apertura: string; cierre: string; motivo: string | null; tipo: "especial" | "extraordinaria" }[];
    origen?: string;
};

export type Corrida = {
    id: number;
    uuid: string;
    codigo: string;
    nombre: string;
    descripcion: string | null;
    estado: "preparada" | "en_curso" | "pausada" | "finalizada" | "cancelada";
    estado_texto: string;
    activa: boolean;
    automatica: boolean;
    escenario: string;
    escenario_texto: string;
    velocidad: number;
    operaciones_por_hora: number;
    ritmo: "tiempo" | "ciclo";
    fuera_de_horario: boolean;
    calendario: Calendario;
    creada: string | null;
    iniciada: string | null;
    finalizada: string | null;
    inicio_virtual: string | null;
    fin_previsto_virtual: string | null;
    fin_virtual: string | null;
    duracion_prevista_min: number | null;
    real_ms: number;
    virtual_ms: number;
    motivo_fin: string | null;
    eventos: number;
    operaciones: number;
    errores: number;
    puntos: number;
    origen: string | null;
    resultados?: Resultados;
    principales?: { ventas: number; importe: string; entregas: number } | null;
};

export type Punto = {
    id: number;
    uuid: string;
    corrida_id: number;
    nombre: string;
    descripcion: string | null;
    tipo: string;
    tipo_texto: string;
    estado: string;
    instante_virtual: string;
    creado: string | null;
    bytes: number;
    sha256: string;
    filas: number;
    operaciones: number;
    restauraciones: number;
    ultima_restauracion: string | null;
};

export type EstadoSimulador = {
    motor: Motor;
    reloj: Reloj;
    corrida: Corrida | null;
    simulacion: { escenario: string; reloj: string | null; pasos: number };
    escenarios: { valor: string; texto: string; descripcion: string }[];
    intervalos: number[];
    completo: boolean;
    eventos: Evento[];
    mensaje?: string;
    error?: boolean;
};

export const COLOR_SALUD: Record<Salud, string> = {
    funcionando: "bg-emerald-100 text-emerald-800",
    pausado: "bg-amber-100 text-amber-800",
    iniciando: "bg-sky-100 text-sky-800",
    deteniendo: "bg-sky-100 text-sky-800",
    detenido: "bg-gray-100 text-gray-700",
    no_arranco: "bg-red-100 text-red-800",
    sin_respuesta: "bg-red-100 text-red-800",
    detenido_inesperadamente: "bg-red-100 text-red-800",
    error_lanzamiento: "bg-red-100 text-red-800",
    error: "bg-red-100 text-red-800",
};

export const PROBLEMAS: Salud[] = ["no_arranco", "sin_respuesta", "detenido_inesperadamente", "error_lanzamiento", "error"];

export const COLOR_CORRIDA: Record<Corrida["estado"], string> = {
    preparada: "bg-gray-100 text-gray-700",
    en_curso: "bg-emerald-100 text-emerald-800",
    pausada: "bg-amber-100 text-amber-800",
    finalizada: "bg-sky-100 text-sky-800",
    cancelada: "bg-red-100 text-red-700",
};

export const DIAS_SEMANA: Record<string, string> = { "1": "Lunes", "2": "Martes", "3": "Miércoles", "4": "Jueves", "5": "Viernes", "6": "Sábado", "7": "Domingo" };

/** «3 d 4 h», «2 h 05 min», «45 s». */
export function duracion(ms: number): string {
    const s = Math.floor(ms / 1000);
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    if (d > 0) {
        return `${d} d ${h} h`;
    }
    if (h > 0) {
        return `${h} h ${String(m).padStart(2, "0")} min`;
    }
    if (m > 0) {
        return `${m} min ${String(s % 60).padStart(2, "0")} s`;
    }
    return `${s} s`;
}

/** Fecha y hora en la zona del reloj (o local si no se indica). */
export function fechaHora(iso: string | null, zona?: string, conSegundos = false): string {
    if (!iso) {
        return "—";
    }
    return new Date(iso).toLocaleString("es-AR", {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
        ...(conSegundos ? { second: "2-digit" } : {}),
        ...(zona ? { timeZone: zona } : {}),
    });
}

export function moneda(valor: string | number | null): string {
    const n = typeof valor === "string" ? Number(valor) : (valor ?? 0);
    return n.toLocaleString("es-AR", { style: "currency", currency: "ARS", maximumFractionDigits: 0 });
}

export function kb(bytes: number): string {
    return bytes > 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.round(bytes / 1024)} KB`;
}

/** GET JSON con el mensaje de error del servidor (nunca un aviso genérico si hay uno real). */
export async function pedirJson<T>(url: string): Promise<{ ok: boolean; datos: T; error: string | null }> {
    try {
        const r = await fetch(url, { headers: { Accept: "application/json" }, credentials: "same-origin", cache: "no-store" });
        const cuerpo = await r.json().catch(() => ({}));
        return { ok: r.ok, datos: cuerpo as T, error: r.ok ? null : ((cuerpo as { message?: string }).message ?? `Error ${r.status}`) };
    } catch {
        return { ok: false, datos: {} as T, error: "No se pudo conectar con el servidor." };
    }
}

/** POST JSON; devuelve el primer error de validación o el mensaje del servidor. */
export async function enviar<T>(url: string, cuerpo: unknown): Promise<{ ok: boolean; datos: T & { mensaje?: string }; error: string | null }> {
    try {
        const r = await enviarJson<T & { mensaje?: string; errors?: Record<string, string[]> }>(url, "POST", cuerpo);
        const primero = r.datos.errors ? Object.values(r.datos.errors)[0]?.[0] : undefined;
        return { ok: r.ok, datos: r.datos, error: r.ok ? null : (primero ?? r.datos.message ?? `Error ${r.status}`) };
    } catch {
        return { ok: false, datos: {} as T & { mensaje?: string }, error: "No se pudo conectar con el servidor." };
    }
}
