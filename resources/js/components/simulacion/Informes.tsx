/**
 * Centro de simulación — bloque 4 (R9): informes, indicadores, análisis económico y
 * comparación avanzada de corridas.
 *
 * 13. Informes e indicadores: resumen, ventas, taller, empleados, clientes, análisis
 *     económico y escenarios de una corrida, para un período y con filtros. Las conclusiones
 *     vienen del servidor y siempre muestran los indicadores que las respaldan; si un dato no
 *     alcanza, se dice y no se concluye.
 *
 * La comparación avanzada (ComparacionAvanzada) amplía la comparación del historial de
 * corridas (sección 4): no es un panel aparte.
 *
 * Todo es de solo lectura sobre la base de demostración. Los gráficos reutilizan las piezas de
 * Análisis (una serie por gráfico).
 */
import { AlertTriangle, ArrowDownRight, ArrowUpRight, CheckCircle2, Info, Minus, RefreshCw } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { route } from "ziggy-js";
import { BarrasConSigno, BarrasHorizontales, BarrasSerie, Cifra, Panel, Tabla, etiquetaFecha } from "@/components/graficos/Graficos";
import type { Punto as PuntoGrafico } from "@/components/graficos/Graficos";
import { Boton } from "@/components/simulacion/RelojSimulacion";
import { moneda, pedirJson } from "@/components/simulacion/tipos";

// ------------------------------------------------------------------ Tipos

type Opcion = { valor: string; texto: string };
type Serie = { clave: string; valor: number }[];
type Dinero = string | number | null;

type FilaEmpleado = {
    id: number;
    nombre: string;
    rol: string;
    rol_texto: string;
    especialidades: string;
    tareas: number;
    pendientes: number;
    rechazadas: number;
    horas: number;
    horas_productivas: number;
    horas_improductivas: number;
    utilizacion_pct: number | null;
    productividad: number | null;
    dificultad_media: number | null;
    errores: number;
    intervenciones: number;
    objetivos: { definidos: number; cumplidos: number; detalle: { texto: string; meta_mensual: number; meta_periodo: number; logrado: number; cumplido: boolean }[] };
    comisiones: number;
    bonificaciones: number;
    costo_laboral: number;
    ingreso_atribuible: number | null;
    resultado_atribuible: number | null;
    nota_atribuible: string;
};

type Rentable = { clave: string; texto: string; cantidad: number; ingresos: string; costo: string; sin_costo?: number; margen: string | null; margen_pct: number | null };
type Evidencia = { texto: string; valor: Dinero; unidad: string | null };
type Conclusion = { nivel: "bien" | "alerta" | "mal" | "info"; clave: string; texto: string; evidencia: Evidencia[] };
type Efecto = { texto: string; dentro: number | null; fuera: number | null; variacion_pct: number | null; efecto: string | null };
type EscenarioInforme = {
    id: number;
    nombre: string;
    origen: string;
    condiciones: { tipo: string; texto: string; intensidad: number }[];
    intensidad_max: number;
    desde: string;
    hasta: string;
    duracion_horas: number;
    horas_abiertas: number;
    efectos: Record<string, Efecto>;
    suficiente: boolean;
    veredicto: string;
    clasificacion: string;
};

export type Informe = {
    corrida: { id: number; codigo: string; nombre: string; estado: string; cerrada: boolean; escenario: string };
    periodo: { desde: string; hasta: string; dias: number; completo: boolean };
    resumen: Record<string, Dinero>;
    ventas: {
        cantidad: number;
        importe: number;
        ticket_promedio: number | null;
        unidades: number;
        perdidas: number;
        no_concretadas: number;
        abandonos_mostrador: number;
        consultas: number;
        conversion_pct: number | null;
        por_dia: Serie;
        por_semana: Serie;
        por_mes: Serie;
        por_empleado: { clave: string; texto: string; cantidad: number; importe: number; comisiones: number }[];
        por_tipo_cliente: { clave: string; texto: string; cantidad: number; importe: number }[];
    };
    taller: Record<string, number | null> & {
        pendientes_por_estado: Record<string, number>;
        por_tecnico: { clave: string; texto: string; ordenes: number; reparaciones: number; tareas: number; minutos: number; por_hora: number | null; especialidades: string }[];
        carga: Serie;
    };
    empleados: { filas: FilaEmpleado[]; grupos: { rol: string; texto: string; empleados: number[]; productividad_media: number | null; comparable: boolean; advertencia: string | null }[] };
    clientes: Record<string, number | null> & { por_dia: Serie; abandonos_por_dia: Serie };
    economia: {
        ingresos: string;
        ingresos_ventas: string;
        ingresos_servicios: string;
        costo_vendido: string;
        costo_mercaderia: string;
        costo_repuestos: string;
        margen_bruto: string;
        margen_bruto_pct: number | null;
        costo_laboral: string;
        gastos_operativos: string;
        gastos: string;
        costos_totales: string;
        resultado_neto: string;
        rentabilidad_pct: number | null;
        lineas_sin_costo: number;
        caja: { cobrado: string; por_cobrar: string; compras: string; gastos: string; sueldos_pagados: string; pagado: string; neto: string; nota: string };
        productos: Rentable[];
        servicios: Rentable[];
        liquidez: { dias_en_rojo: number; primer_dia_en_rojo: string | null; minimo: number; serie: Serie; escenario_liquidez: boolean };
    };
    escenarios: { lista: EscenarioInforme[]; nota: string };
    series: { ingresos: Serie; costos: Serie; resultado: Serie; costo_laboral: Serie; productividad: Serie };
    avisos: string[];
    conclusiones: { lista: Conclusion[]; sin_datos: string[]; nota: string };
};

type Opciones = { periodo: { desde: string; hasta: string; dias: number }; empleados: Opcion[]; clientes: Opcion[]; productos: Opcion[]; servicios: Opcion[]; escenarios: Opcion[] };
type Respuesta = { corridas: { id: number; codigo: string; nombre: string; estado: string }[]; informe: Informe | null; opciones: Opciones | null };

type Filtros = { corrida_id: string; desde: string; hasta: string; empleado_id: string; cliente_virtual_id: string; producto: string; servicio: string; escenario_id: string };
const SIN_FILTROS: Filtros = { corrida_id: "", desde: "", hasta: "", empleado_id: "", cliente_virtual_id: "", producto: "", servicio: "", escenario_id: "" };

const PESTANAS = [
    { clave: "resumen", texto: "Resumen e indicadores" },
    { clave: "ventas", texto: "Ventas" },
    { clave: "taller", texto: "Taller" },
    { clave: "empleados", texto: "Empleados" },
    { clave: "clientes", texto: "Clientes" },
    { clave: "economia", texto: "Análisis económico" },
    { clave: "escenarios", texto: "Escenarios" },
] as const;
type Pestana = (typeof PESTANAS)[number]["clave"];

// ------------------------------------------------------------------ Formatos

const num = (v: Dinero | undefined, dec = 0) => (v === null || v === undefined ? "—" : Number(v).toLocaleString("es-AR", { maximumFractionDigits: dec }));
const pct = (v: Dinero | undefined) => (v === null || v === undefined ? "—" : `${Number(v).toLocaleString("es-AR", { maximumFractionDigits: 1 })} %`);
const din = (v: Dinero | undefined) => (v === null || v === undefined ? "—" : moneda(v));
const horas = (v: Dinero | undefined) => (v === null || v === undefined ? "—" : `${num(v, 1)} h`);

export function valorConUnidad(v: Dinero | undefined, unidad: string | null | undefined): string {
    if (unidad === "dinero") return din(v);
    if (unidad === "pct") return pct(v);
    if (unidad === "horas") return horas(v);
    if (unidad === "min") return v === null || v === undefined ? "—" : `${num(v)} min`;
    return num(v, 2);
}

const puntos = (s: Serie, detalle?: (n: number) => string): PuntoGrafico[] =>
    s.map((p) => ({ clave: p.clave, etiqueta: etiquetaFecha(p.clave), valor: p.valor, detalle: detalle ? detalle(p.valor) : undefined }));

// ------------------------------------------------------------------ 13. Informes

export function SeccionInformes({ version }: { version: number }) {
    const [filtros, setFiltros] = useState<Filtros>(SIN_FILTROS);
    const [datos, setDatos] = useState<Respuesta | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [cargando, setCargando] = useState(false);
    const [pestana, setPestana] = useState<Pestana>("resumen");

    const cargar = useCallback(async (f: Filtros) => {
        setCargando(true);
        const params = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ""));
        const r = await pedirJson<Respuesta>(route("panel.simulacion.informes", params));
        setCargando(false);
        if (r.ok) {
            setDatos(r.datos);
            setError(null);
        } else {
            setError(r.error);
        }
    }, []);

    useEffect(() => {
        cargar(filtros);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cargar, version]);

    const poner = (k: keyof Filtros, v: string) => {
        const f = { ...filtros, [k]: v };
        // Al cambiar de corrida, los filtros propios de la anterior ya no valen.
        const nuevo = k === "corrida_id" ? { ...SIN_FILTROS, corrida_id: v } : f;
        setFiltros(nuevo);
        cargar(nuevo);
    };

    const i = datos?.informe ?? null;
    const o = datos?.opciones ?? null;

    return (
        <Panel
            titulo="Informes e indicadores"
            ayuda="Resultados de una corrida calculados con las operaciones confirmadas en la base de demostración (no con eventos sueltos). Elegí corrida, período y filtros."
            acciones={<Boton onClick={() => cargar(filtros)} deshabilitado={cargando} icono={<RefreshCw className={`size-4 ${cargando ? "animate-spin" : ""}`} />} texto="Actualizar" />}
        >
            {error && <p className="mb-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{error}</p>}
            {!datos ? (
                <p className="text-sm text-gray-500">Cargando…</p>
            ) : !i || !o ? (
                <p className="text-sm text-gray-500">Todavía no hay corridas iniciadas para informar.</p>
            ) : (
                <div className="space-y-4">
                    <BarraFiltros filtros={filtros} poner={poner} corridas={datos.corridas} actual={i.corrida.id} o={o} limpiar={() => poner("corrida_id", String(i.corrida.id))} />
                    <p className="text-xs text-gray-500">
                        {i.corrida.codigo} · {i.corrida.nombre} · período {etiquetaFecha(i.periodo.desde)} a {etiquetaFecha(i.periodo.hasta)} ({i.periodo.dias} día{i.periodo.dias === 1 ? "" : "s"})
                        {!i.corrida.cerrada && " · corrida en curso (resultados parciales)"}
                    </p>
                    {i.avisos.length > 0 && (
                        <ul className="space-y-1 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            {i.avisos.map((a) => (
                                <li key={a} className="flex gap-1.5">
                                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" /> {a}
                                </li>
                            ))}
                        </ul>
                    )}
                    <div role="tablist" className="flex flex-wrap gap-1 border-b border-gray-200">
                        {PESTANAS.map((p) => (
                            <button
                                key={p.clave}
                                type="button"
                                role="tab"
                                aria-selected={pestana === p.clave}
                                onClick={() => setPestana(p.clave)}
                                className={`-mb-px border-b-2 px-3 py-1.5 text-sm ${pestana === p.clave ? "border-brand-500 font-medium text-brand-600" : "border-transparent text-gray-600 hover:text-gray-800"}`}
                            >
                                {p.texto}
                            </button>
                        ))}
                    </div>
                    {pestana === "resumen" && <Resumen i={i} />}
                    {pestana === "ventas" && <Ventas i={i} />}
                    {pestana === "taller" && <Taller i={i} />}
                    {pestana === "empleados" && <Empleados i={i} />}
                    {pestana === "clientes" && <Clientes i={i} />}
                    {pestana === "economia" && <Economia i={i} />}
                    {pestana === "escenarios" && <Escenarios i={i} />}
                </div>
            )}
        </Panel>
    );
}

function BarraFiltros({
    filtros,
    poner,
    corridas,
    actual,
    o,
    limpiar,
}: {
    filtros: Filtros;
    poner: (k: keyof Filtros, v: string) => void;
    corridas: Respuesta["corridas"];
    actual: number;
    o: Opciones;
    limpiar: () => void;
}) {
    const sel = "h-9 w-full max-w-full min-w-0 rounded-lg border border-gray-300 bg-white px-2 text-sm";
    const lista = (k: keyof Filtros, texto: string, opciones: Opcion[]) =>
        opciones.length > 0 && (
            <label className="flex min-w-0 max-w-full flex-col text-xs text-gray-600">
                {texto}
                <select value={filtros[k]} onChange={(e) => poner(k, e.target.value)} className={sel}>
                    <option value="">Todos</option>
                    {opciones.map((x) => (
                        <option key={x.valor} value={x.valor}>
                            {x.texto}
                        </option>
                    ))}
                </select>
            </label>
        );
    const hayFiltros = filtros.empleado_id || filtros.cliente_virtual_id || filtros.producto || filtros.servicio || filtros.escenario_id || filtros.desde || filtros.hasta;

    return (
        <div className="flex flex-wrap items-end gap-2">
            <label className="flex min-w-0 max-w-full flex-col text-xs text-gray-600">
                Corrida
                <select value={filtros.corrida_id || String(actual)} onChange={(e) => poner("corrida_id", e.target.value)} className={sel}>
                    {corridas.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.codigo} · {c.nombre}
                        </option>
                    ))}
                </select>
            </label>
            <label className="flex min-w-0 max-w-full flex-col text-xs text-gray-600">
                Desde
                <input type="date" min={o.periodo.desde} max={o.periodo.hasta} value={filtros.desde} onChange={(e) => poner("desde", e.target.value)} className={sel} />
            </label>
            <label className="flex min-w-0 max-w-full flex-col text-xs text-gray-600">
                Hasta
                <input type="date" min={o.periodo.desde} max={o.periodo.hasta} value={filtros.hasta} onChange={(e) => poner("hasta", e.target.value)} className={sel} />
            </label>
            {lista("empleado_id", "Empleado", o.empleados)}
            {lista("cliente_virtual_id", "Cliente", o.clientes)}
            {lista("producto", "Producto", o.productos)}
            {lista("servicio", "Servicio", o.servicios)}
            {lista("escenario_id", "Escenario", o.escenarios)}
            {hayFiltros && <Boton onClick={limpiar} texto="Quitar filtros" />}
        </div>
    );
}

// ------------------------------------------------------------------ Resumen

function Resumen({ i }: { i: Informe }) {
    const r = i.resumen;
    const e = i.economia;
    return (
        <div className="space-y-4">
            <Conclusiones c={i.conclusiones} />
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Cifra titulo="Ingresos" valor={din(r.ingresos)} detalle={`Ventas ${din(e.ingresos_ventas)} · servicios ${din(e.ingresos_servicios)}`} />
                <Cifra titulo="Costos y gastos" valor={din(e.costos_totales)} detalle={`Lo vendido ${din(e.costo_vendido)} · laborales ${din(r.costo_laboral)} · operativos ${din(r.costo_operativo)}`} />
                <Cifra titulo="Resultado" valor={din(r.resultado)} tono={Number(r.resultado) < 0 ? "mal" : "bien"} detalle="Ingresos − costo de lo vendido − gastos" />
                <Cifra titulo="Rentabilidad" valor={pct(r.rentabilidad_pct)} detalle="Resultado sobre ingresos" />
            </div>
            <div className="grid gap-x-6 gap-y-1 rounded-xl border border-gray-200 p-3 text-sm sm:grid-cols-2 xl:grid-cols-3">
                <Linea texto="Ventas" valor={`${num(r.ventas)} · ${din(r.ventas_importe)}`} />
                <Linea texto="Reparaciones entregadas" valor={`${num(r.reparaciones)} · ${din(r.reparaciones_importe)}`} />
                <Linea texto="Órdenes recibidas" valor={num(r.ordenes_recibidas)} />
                <Linea texto="Órdenes terminadas" valor={num(r.ordenes_terminadas)} />
                <Linea texto="Órdenes pendientes" valor={num(r.ordenes_pendientes)} />
                <Linea texto="Órdenes canceladas" valor={num(r.ordenes_canceladas)} />
                <Linea texto="Clientes atendidos" valor={num(r.clientes_atendidos)} />
                <Linea texto="Clientes perdidos" valor={num(r.clientes_perdidos)} />
                <Linea texto="Clientes recurrentes" valor={num(r.clientes_recurrentes)} />
                <Linea texto="Reclamos" valor={num(r.reclamos)} />
                <Linea texto="Garantías" valor={num(r.garantias)} />
                <Linea texto="Costo laboral" valor={din(r.costo_laboral)} />
                <Linea texto="Costo de inventario (lo vendido)" valor={din(r.costo_inventario)} />
                <Linea texto="Gastos operativos" valor={din(r.costo_operativo)} />
            </div>
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Ingresos por día">
                    <BarrasSerie puntos={puntos(i.series.ingresos)} formato={din} vacio="Sin ingresos en el período." nombre="Ingresos" />
                </Panel>
                <Panel titulo="Resultado por día" ayuda="Ingresos − costo de lo vendido − costo laboral − gastos operativos de cada día.">
                    <BarrasConSigno puntos={puntos(i.series.resultado)} formato={din} vacio="Sin movimientos en el período." nombre="Resultado" />
                </Panel>
            </div>
        </div>
    );
}

function Conclusiones({ c }: { c: Informe["conclusiones"] }) {
    const icono = (n: Conclusion["nivel"]) =>
        n === "mal" ? <AlertTriangle className="size-4 text-red-600" /> : n === "alerta" ? <AlertTriangle className="size-4 text-amber-600" /> : n === "bien" ? <CheckCircle2 className="size-4 text-emerald-600" /> : <Info className="size-4 text-gray-500" />;
    return (
        <div className="rounded-xl border border-gray-200 p-3">
            <h4 className="text-sm font-semibold text-gray-800">Conclusiones</h4>
            <p className="mb-2 text-xs text-gray-500">{c.nota}</p>
            {c.lista.length === 0 ? (
                <p className="text-sm text-gray-500">No hay datos suficientes para sacar conclusiones.</p>
            ) : (
                <ul className="space-y-2">
                    {c.lista.map((x) => (
                        <li key={x.clave} className="text-sm">
                            <span className="flex items-start gap-1.5 text-gray-800">
                                <span className="mt-0.5 shrink-0">{icono(x.nivel)}</span>
                                {x.texto}
                            </span>
                            <span className="mt-0.5 block pl-6 text-xs text-gray-500">
                                Respaldo: {x.evidencia.map((ev) => `${ev.texto} ${valorConUnidad(ev.valor, ev.unidad)}`).join(" · ")}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {c.sin_datos.length > 0 && (
                <details className="mt-2 text-xs text-gray-500">
                    <summary className="cursor-pointer">Qué no se evaluó por falta de datos ({c.sin_datos.length})</summary>
                    <ul className="mt-1 list-disc pl-5">
                        {c.sin_datos.map((s) => (
                            <li key={s}>{s}</li>
                        ))}
                    </ul>
                </details>
            )}
        </div>
    );
}

function Linea({ texto, valor }: { texto: string; valor: string }) {
    return (
        <div className="flex justify-between gap-2 border-b border-gray-50 py-0.5">
            <span className="text-gray-600">{texto}</span>
            <span className="font-medium text-gray-800 tabular-nums">{valor}</span>
        </div>
    );
}

// ------------------------------------------------------------------ Ventas

function Ventas({ i }: { i: Informe }) {
    const v = i.ventas;
    const [escala, setEscala] = useState<"dia" | "semana" | "mes">("dia");
    const serie = escala === "dia" ? v.por_dia : escala === "semana" ? v.por_semana : v.por_mes;
    return (
        <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Cifra titulo="Operaciones de venta" valor={num(v.cantidad)} detalle={`${num(v.unidades)} unidades · ${din(v.importe)}`} />
                <Cifra titulo="Ticket promedio" valor={din(v.ticket_promedio)} />
                <Cifra titulo="Conversión de consultas" valor={pct(v.conversion_pct)} detalle={`${num(v.consultas)} consultas de venta`} />
                <Cifra titulo="Ventas perdidas" valor={num(v.perdidas)} tono={v.perdidas > 0 ? "alerta" : undefined} detalle={`${num(v.no_concretadas)} no concretadas · ${num(v.abandonos_mostrador)} se fueron sin atención`} />
            </div>
            <Panel
                titulo="Ventas por período"
                acciones={
                    <select value={escala} onChange={(e) => setEscala(e.target.value as typeof escala)} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Agrupar por">
                        <option value="dia">Por día</option>
                        <option value="semana">Por semana</option>
                        <option value="mes">Por mes</option>
                    </select>
                }
            >
                <BarrasSerie puntos={puntos(serie)} formato={din} vacio="Sin ventas en el período." nombre="Ventas" />
            </Panel>
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Productos más vendidos" ayuda="Por importe (con el descuento de cada venta repartido entre sus líneas).">
                    <BarrasHorizontales filas={i.economia.productos.slice(0, 8).map((p) => ({ clave: p.clave, texto: `${p.texto} (${p.cantidad})`, valor: Number(p.ingresos) }))} formato={din} />
                    {i.economia.productos.length === 0 && <p className="text-sm text-gray-500">Sin productos vendidos.</p>}
                </Panel>
                <Panel titulo="Servicios más vendidos" ayuda="Reparaciones entregadas (el ingreso del servicio se reconoce al entregar).">
                    <BarrasHorizontales filas={i.economia.servicios.slice(0, 8).map((p) => ({ clave: p.clave, texto: `${p.texto} (${p.cantidad})`, valor: Number(p.ingresos) }))} formato={din} />
                    {i.economia.servicios.length === 0 && <p className="text-sm text-gray-500">Sin reparaciones entregadas.</p>}
                </Panel>
            </div>
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Ventas por empleado">
                    <Tabla columnas={["Empleado", "Ventas", "Importe", "Comisiones"]} filas={v.por_empleado.map((x) => [x.texto, x.cantidad, din(x.importe), din(x.comisiones)])} vacio="Sin ventas atribuidas a empleados." />
                </Panel>
                <Panel titulo="Ventas por tipo de cliente">
                    <Tabla columnas={["Tipo", "Ventas", "Importe"]} filas={v.por_tipo_cliente.map((x) => [x.texto, x.cantidad, din(x.importe)])} vacio="Sin ventas." />
                </Panel>
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Taller

function Taller({ i }: { i: Informe }) {
    const t = i.taller;
    return (
        <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Cifra titulo="Órdenes recibidas" valor={num(t.recibidas)} detalle={`${num(t.finalizadas)} finalizadas · ${num(t.entregadas)} entregadas · ${num(t.canceladas)} canceladas`} />
                <Cifra titulo="Tiempo promedio de reparación" valor={horas(t.tiempo_reparacion_horas)} detalle="De la recepción a la entrega" />
                <Cifra titulo="Espera antes de empezar" valor={t.tiempo_espera_min === null ? "—" : `${num(t.tiempo_espera_min)} min`} detalle={`Tiempo efectivo de trabajo ${horas(t.tiempo_efectivo_horas)} por orden`} />
                <Cifra titulo="Órdenes pendientes" valor={num(t.pendientes)} tono={Number(t.entregas_atrasadas) > 0 ? "alerta" : undefined} detalle={`${num(t.entregas_atrasadas)} pasadas de la fecha estimada`} />
            </div>
            <div className="grid gap-x-6 gap-y-1 rounded-xl border border-gray-200 p-3 text-sm sm:grid-cols-2 xl:grid-cols-3">
                <Linea texto="Reparaciones exitosas" valor={num(t.reparaciones_exito)} />
                <Linea texto="Reparaciones fallidas" valor={num(t.reparaciones_fallidas)} />
                <Linea texto="Reingresos por garantía" valor={num(t.reingresos_garantia)} />
                <Linea texto="Errores detectados en control de calidad" valor={num(t.errores_control)} />
                <Linea texto="Defectos que pasaron el control" valor={num(t.defectos_no_detectados)} />
                <Linea texto="Cotizaciones enviadas" valor={num(t.cotizaciones_enviadas)} />
                <Linea texto="Cotizaciones aceptadas" valor={num(t.cotizaciones_aceptadas)} />
                <Linea texto="Cotizaciones rechazadas" valor={num(t.cotizaciones_rechazadas)} />
                <Linea texto="Aceptación" valor={pct(t.aceptacion_pct)} />
            </div>
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Carga del taller" ayuda="Órdenes abiertas al terminar cada día.">
                    <BarrasSerie puntos={puntos(t.carga)} formato={(n) => num(n)} vacio="Sin órdenes en el período." nombre="Órdenes abiertas" />
                </Panel>
                <Panel titulo="Órdenes por técnico" ayuda="Las especialidades se indican: no compares directamente trabajos de distinta dificultad.">
                    <Tabla
                        columnas={["Técnico", "Órdenes", "Reparaciones", "Tareas", "Horas", "Tareas/h"]}
                        filas={t.por_tecnico.map((x) => [`${x.texto} · ${x.especialidades}`, x.ordenes, x.reparaciones, x.tareas, num(x.minutos / 60, 1), num(x.por_hora, 2)])}
                        vacio="Sin trabajo de técnicos en el período."
                    />
                </Panel>
            </div>
            {Object.keys(t.pendientes_por_estado).length > 0 && (
                <p className="text-xs text-gray-500">
                    Pendientes por estado: {Object.entries(t.pendientes_por_estado).map(([k, n]) => `${k.replaceAll("_", " ")} ${n}`).join(" · ")}
                </p>
            )}
        </div>
    );
}

// ------------------------------------------------------------------ Empleados

function Empleados({ i }: { i: Informe }) {
    const { filas, grupos } = i.empleados;
    return (
        <div className="space-y-4">
            <p className="text-xs text-gray-500">Se compara a cada empleado con los de su mismo rol. Si un grupo mezcla especialidades o dificultades distintas, se indica.</p>
            {grupos.map((g) => {
                const del = filas.filter((f) => g.empleados.includes(f.id));
                return (
                    <Panel key={g.rol} titulo={`${g.texto} (${del.length})`} ayuda={g.advertencia ?? `Productividad media del grupo: ${num(g.productividad_media, 2)} tareas por hora trabajada.`}>
                        <div className="-mx-4 overflow-x-auto px-4">
                            <table className="w-full min-w-[60rem] text-sm">
                                <thead className="text-left text-xs text-gray-500">
                                    <tr>
                                        <th className="py-1.5">Empleado</th>
                                        <th className="py-1.5 text-right">Tareas (pend.)</th>
                                        <th className="py-1.5 text-right">Horas · productivas</th>
                                        <th className="py-1.5 text-right">Improductivas</th>
                                        <th className="py-1.5 text-right">Tareas/h</th>
                                        <th className="py-1.5 text-right">Errores · ayudas</th>
                                        <th className="py-1.5 text-right">Objetivos</th>
                                        <th className="py-1.5 text-right">Comisiones · bonos</th>
                                        <th className="py-1.5 text-right">Costo laboral</th>
                                        <th className="py-1.5 text-right">Resultado atribuible</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {del.map((f) => (
                                        <tr key={f.id}>
                                            <td className="py-1.5">
                                                <span className="font-medium text-gray-800">{f.nombre}</span>
                                                <span className="block text-xs text-gray-500">
                                                    {f.especialidades}
                                                    {f.dificultad_media !== null && ` · dificultad media ${num(f.dificultad_media, 1)}`}
                                                </span>
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">
                                                {f.tareas} ({f.pendientes})
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">
                                                {num(f.horas, 1)} · {num(f.horas_productivas, 1)}
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">
                                                {num(f.horas_improductivas, 1)} h{f.utilizacion_pct !== null && <span className="block text-xs text-gray-500">uso {pct(f.utilizacion_pct)}</span>}
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">{num(f.productividad, 2)}</td>
                                            <td className="py-1.5 text-right tabular-nums">
                                                {f.errores} · {f.intervenciones}
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums" title={f.objetivos.detalle.map((o) => `${o.texto}: ${o.logrado} de ${o.meta_periodo} en el período`).join("\n")}>
                                                {f.objetivos.definidos === 0 ? "—" : `${f.objetivos.cumplidos}/${f.objetivos.definidos}`}
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">
                                                {din(f.comisiones)} · {din(f.bonificaciones)}
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">{din(f.costo_laboral)}</td>
                                            <td className="py-1.5 text-right tabular-nums" title={f.nota_atribuible}>
                                                {f.resultado_atribuible === null ? <span className="text-xs text-gray-400">no aplica</span> : din(f.resultado_atribuible)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </Panel>
                );
            })}
            {filas.length === 0 && <p className="text-sm text-gray-500">No hubo empleados virtuales trabajando en el período.</p>}
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Productividad por día" ayuda="Tareas completadas por hora trabajada (todo el personal).">
                    <BarrasSerie puntos={puntos(i.series.productividad)} formato={(n) => num(n, 2)} vacio="Sin trabajo registrado." nombre="Tareas por hora" />
                </Panel>
                <Panel titulo="Costo laboral por día">
                    <BarrasSerie puntos={puntos(i.series.costo_laboral)} formato={din} vacio="Sin costo laboral en el período." nombre="Costo laboral" />
                </Panel>
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Clientes

function Clientes({ i }: { i: Informe }) {
    const c = i.clientes;
    return (
        <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Cifra titulo="Clientes que participaron" valor={num(c.participantes)} detalle={`${num(c.nuevos)} nuevos · ${num(c.recurrentes)} recurrentes`} />
                <Cifra titulo="Clientes perdidos" valor={num(c.perdidos)} tono={Number(c.perdidos) > 0 ? "alerta" : undefined} detalle={`${num(c.abandonos)} se fueron sin atención (${pct(c.abandono_pct)})`} />
                <Cifra titulo="Satisfacción promedio" valor={num(c.satisfaccion_media, 1)} detalle={`${num(c.satisfechos)} satisfechos · ${num(c.insatisfechos)} insatisfechos`} />
                <Cifra titulo="Gasto promedio" valor={din(c.gasto_promedio)} detalle={c.frecuencia_regreso_dias === null ? "Sin regresos para medir la frecuencia" : `Regresan cada ${num(c.frecuencia_regreso_dias, 1)} días`} />
            </div>
            <div className="grid gap-x-6 gap-y-1 rounded-xl border border-gray-200 p-3 text-sm sm:grid-cols-2 xl:grid-cols-3">
                <Linea texto="Atendidos" valor={num(c.atendidos)} />
                <Linea texto="Llegadas al local" valor={num(c.llegadas)} />
                <Linea texto="Espera media" valor={c.espera_media_min === null ? "—" : `${num(c.espera_media_min, 1)} min`} />
                <Linea texto="Presupuestos aceptados" valor={num(c.presupuestos_aceptados)} />
                <Linea texto="Presupuestos rechazados" valor={num(c.presupuestos_rechazados)} />
                <Linea texto="Fidelización media" valor={num(c.fidelidad_media, 1)} />
                <Linea texto="Reclamos" valor={num(c.reclamos)} />
                <Linea texto="Reclamos resueltos" valor={num(c.reclamos_resueltos)} />
                <Linea texto="Garantías" valor={num(c.garantias)} />
            </div>
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Clientes por día">
                    <BarrasSerie puntos={puntos(c.por_dia)} formato={(n) => num(n)} vacio="Sin clientes en el período." nombre="Clientes" />
                </Panel>
                <Panel titulo="Clientes que se fueron sin atención, por día">
                    <BarrasSerie puntos={puntos(c.abandonos_por_dia)} formato={(n) => num(n)} vacio="Nadie se fue sin atención." nombre="Abandonos" />
                </Panel>
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Análisis económico

function Economia({ i }: { i: Informe }) {
    const e = i.economia;
    const rentables = (lista: Rentable[]) =>
        lista.map((x) => [`${x.texto} (${x.cantidad})`, din(x.ingresos), x.sin_costo ? `${din(x.costo)} + ${x.sin_costo} sin costo` : din(x.costo), x.margen === null ? "sin datos" : din(x.margen), pct(x.margen_pct)]);
    return (
        <div className="space-y-4">
            <p className="text-xs text-gray-500">Resultado (devengado) y caja van por separado: cobrar no es ganar, y comprar mercadería no es un costo hasta que se vende.</p>
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Estado de resultados">
                    <div className="text-sm">
                        <Linea texto="Ingresos por ventas" valor={din(e.ingresos_ventas)} />
                        <Linea texto="Ingresos por servicios" valor={din(e.ingresos_servicios)} />
                        <Linea texto="Ingresos totales" valor={din(e.ingresos)} />
                        <Linea texto="− Costo de mercadería vendida" valor={din(e.costo_mercaderia)} />
                        <Linea texto="− Costo de repuestos usados" valor={din(e.costo_repuestos)} />
                        <Linea texto={`Margen bruto (${pct(e.margen_bruto_pct)})`} valor={din(e.margen_bruto)} />
                        <Linea texto="− Costo laboral" valor={din(e.costo_laboral)} />
                        <Linea texto="− Gastos operativos" valor={din(e.gastos_operativos)} />
                        <Linea texto={`Resultado neto (${pct(e.rentabilidad_pct)})`} valor={din(e.resultado_neto)} />
                    </div>
                    {e.lineas_sin_costo > 0 && <p className="mt-2 text-xs text-amber-700">{e.lineas_sin_costo} línea(s) vendidas sin costo cargado: el margen y el resultado están sobrestimados.</p>}
                </Panel>
                <Panel titulo="Movimientos de caja (simulados)" ayuda={e.caja.nota}>
                    <div className="text-sm">
                        <Linea texto="Cobrado" valor={din(e.caja.cobrado)} />
                        <Linea texto="Por cobrar" valor={din(e.caja.por_cobrar)} />
                        <Linea texto="− Compras a proveedores (reposición)" valor={din(e.caja.compras)} />
                        <Linea texto="− Gastos pagados" valor={din(e.caja.gastos)} />
                        <Linea texto="− Sueldos liquidados" valor={din(e.caja.sueldos_pagados)} />
                        <Linea texto="Flujo neto de caja" valor={din(e.caja.neto)} />
                    </div>
                    {e.liquidez.dias_en_rojo > 0 ? (
                        <p className="mt-2 text-xs text-red-700">
                            Problema de liquidez: {e.liquidez.dias_en_rojo} día(s) con la caja acumulada en negativo (desde {etiquetaFecha(e.liquidez.primer_dia_en_rojo ?? "")}; mínimo {din(e.liquidez.minimo)}).
                        </p>
                    ) : (
                        <p className="mt-2 text-xs text-gray-500">La caja acumulada no quedó en negativo en el período.</p>
                    )}
                </Panel>
            </div>
            <div className="grid gap-4 xl:grid-cols-2">
                <Panel titulo="Costos y gastos por día">
                    <BarrasSerie puntos={puntos(i.series.costos)} formato={din} vacio="Sin costos en el período." nombre="Costos y gastos" />
                </Panel>
                <Panel titulo="Caja acumulada" ayuda="Cobros menos pagos acumulados de la simulación.">
                    <BarrasConSigno puntos={puntos(e.liquidez.serie)} formato={din} vacio="Sin movimientos de caja." nombre="Caja" />
                </Panel>
            </div>
            <Panel titulo="Rentabilidad por producto">
                <Tabla columnas={["Producto", "Ingresos", "Costo", "Margen", "Margen %"]} filas={rentables(e.productos)} vacio="Sin productos vendidos." />
            </Panel>
            <Panel titulo="Rentabilidad por servicio" ayuda="Servicio entregado menos los repuestos usados (sin mano de obra, que va en el costo laboral).">
                <Tabla columnas={["Servicio", "Ingresos", "Repuestos", "Margen", "Margen %"]} filas={rentables(e.servicios)} vacio="Sin reparaciones entregadas." />
            </Panel>
        </div>
    );
}

// ------------------------------------------------------------------ Escenarios

function Escenarios({ i }: { i: Informe }) {
    const { lista, nota } = i.escenarios;
    const color: Record<string, string> = { favorable: "bg-emerald-50 text-emerald-700", desfavorable: "bg-red-50 text-red-700", neutro: "bg-gray-100 text-gray-700", insuficiente: "bg-amber-50 text-amber-800" };
    return (
        <div className="space-y-4">
            <p className="text-xs text-gray-500">{nota}</p>
            {lista.map((e) => (
                <Panel
                    key={e.id}
                    titulo={e.nombre}
                    ayuda={`${e.desde} → ${e.hasta} · ${num(e.duracion_horas, 1)} h (${num(e.horas_abiertas, 1)} h de local abierto) · intensidad máxima ${e.intensidad_max}/5`}
                    acciones={<span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${color[e.clasificacion] ?? color.neutro}`}>{e.clasificacion}</span>}
                >
                    <p className="mb-2 text-xs text-gray-600">Condiciones: {e.condiciones.map((c) => `${c.texto} (${c.intensidad})`).join(" · ") || "—"}</p>
                    <p className="mb-2 text-sm text-gray-800">{e.veredicto}</p>
                    {e.suficiente && (
                        <Tabla
                            columnas={["Efecto observado", "Mientras rigió", "Resto del período", "Variación"]}
                            filas={Object.values(e.efectos).map((x) => [x.texto, num(x.dentro, 2), num(x.fuera, 2), x.variacion_pct === null ? "—" : `${x.variacion_pct > 0 ? "+" : ""}${pct(x.variacion_pct)}`])}
                            vacio="Sin datos."
                        />
                    )}
                </Panel>
            ))}
        </div>
    );
}

// ------------------------------------------------------------------ Comparación avanzada (amplía la sección 4)

type ColumnaComparacion = {
    id: number;
    codigo: string;
    nombre: string;
    estado: string;
    origen: "calculado" | "foto";
    periodo: { desde: string; hasta: string; dias: number };
    dias_totales: number;
    valida: boolean;
    motivo_invalida: string | null;
    escenarios: string[];
    serie: { dia: number; clave: string; ingresos: number }[];
    serie_resultado: { dia: number; valor: number }[];
};
type Diferencia = { absoluta: number | null; porcentual: number | null; tendencia: "mejoro" | "empeoro" | "igual" | "cambio" | "sin_datos" };
export type Avanzada = {
    equivalente: boolean;
    dias_comparados: number | null;
    columnas: ColumnaComparacion[];
    filas: { clave: string; texto: string; grupo: string; unidad: string | null; sentido: string | null; valores: (number | null)[]; diferencias: Record<string, Diferencia> }[];
    resumen: { corrida: string; mejoraron: string[]; empeoraron: string[] }[];
    advertencias: string[];
};

export function ComparacionAvanzada({ ids, inicial }: { ids: number[]; inicial: Avanzada }) {
    const [a, setA] = useState<Avanzada>(inicial);
    const [cargando, setCargando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [indicador, setIndicador] = useState<"ingresos" | "resultado">("resultado");

    useEffect(() => setA(inicial), [inicial]);

    const cambiarPeriodo = async (equivalente: boolean) => {
        setCargando(true);
        const r = await pedirJson<{ avanzada: Avanzada }>(route("panel.simulacion.corridas.comparar", { ids, equivalente: equivalente ? 1 : 0 }));
        setCargando(false);
        if (r.ok) {
            setA(r.datos.avanzada);
            setError(null);
        } else {
            setError(r.error);
        }
    };

    const tendencia = (d: Diferencia, unidad: string | null) => {
        if (d.tendencia === "sin_datos") return <span className="text-xs text-gray-400">sin comparación</span>;
        const ico = d.tendencia === "mejoro" ? <ArrowUpRight className="size-3.5" /> : d.tendencia === "empeoro" ? <ArrowDownRight className="size-3.5" /> : <Minus className="size-3.5" />;
        const color = d.tendencia === "mejoro" ? "text-emerald-700" : d.tendencia === "empeoro" ? "text-red-700" : "text-gray-500";
        const abs = d.absoluta === null ? "" : `${d.absoluta > 0 ? "+" : ""}${valorConUnidad(d.absoluta, unidad)}`;
        return (
            <span className={`inline-flex items-center gap-0.5 text-xs ${color}`}>
                {ico} {abs}
                {d.porcentual !== null && ` (${d.porcentual > 0 ? "+" : ""}${num(d.porcentual, 1)} %)`}
            </span>
        );
    };

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-3 text-sm">
                <label className="inline-flex items-center gap-1.5">
                    <input type="radio" checked={a.equivalente} disabled={cargando} onChange={() => cambiarPeriodo(true)} /> Períodos equivalentes{a.dias_comparados !== null && ` (primeros ${a.dias_comparados} días)`}
                </label>
                <label className="inline-flex items-center gap-1.5">
                    <input type="radio" checked={!a.equivalente} disabled={cargando} onChange={() => cambiarPeriodo(false)} /> Corridas completas
                </label>
                {cargando && <span className="text-xs text-gray-500">Calculando…</span>}
            </div>
            {error && <p className="text-sm text-red-700">{error}</p>}
            {a.advertencias.length > 0 && (
                <ul className="space-y-1 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    {a.advertencias.map((x) => (
                        <li key={x} className="flex gap-1.5">
                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" /> {x}
                        </li>
                    ))}
                </ul>
            )}
            <div className="overflow-x-auto">
                <table className="w-full min-w-[48rem] text-sm">
                    <thead className="text-left text-xs text-gray-500">
                        <tr>
                            <th className="p-1.5">Indicador</th>
                            {a.columnas.map((c, k) => (
                                <th key={c.id} className="p-1.5 text-right">
                                    {c.codigo} {k === 0 && <span className="rounded bg-gray-100 px-1 font-normal">base</span>}
                                    <span className="block font-normal">{c.nombre}</span>
                                    <span className="block font-normal">
                                        {etiquetaFecha(c.periodo.desde)}–{etiquetaFecha(c.periodo.hasta)} · {c.periodo.dias} d{c.origen === "foto" && " · guardado"}
                                    </span>
                                    {!c.valida && <span className="block font-normal text-red-700">datos incompletos</span>}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {a.filas.map((f) => (
                            <tr key={f.clave} className="border-t border-gray-100 align-top">
                                <td className="p-1.5">
                                    <span className="text-xs text-gray-400">{f.grupo} · </span>
                                    {f.texto}
                                </td>
                                {f.valores.map((v, k) => (
                                    <td key={k} className="p-1.5 text-right tabular-nums">
                                        {valorConUnidad(v, f.unidad)}
                                        {k > 0 && f.diferencias[k] && <span className="block">{tendencia(f.diferencias[k], f.unidad)}</span>}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {a.resumen.length > 0 && (
                <div className="grid gap-2 text-xs md:grid-cols-2">
                    {a.resumen.map((r) => (
                        <div key={r.corrida} className="rounded-lg border border-gray-200 p-2">
                            <p className="font-semibold text-gray-700">{r.corrida} contra la base</p>
                            <p className="text-emerald-700">Mejoraron: {r.mejoraron.join(", ") || "ninguno"}</p>
                            <p className="text-red-700">Empeoraron: {r.empeoraron.join(", ") || "ninguno"}</p>
                        </div>
                    ))}
                </div>
            )}
            <Panel
                titulo="Evolución diaria por corrida"
                ayuda="Día 1, 2, 3… desde el inicio de cada corrida, para compararlas en el mismo tramo. Un gráfico por corrida (una sola serie cada uno)."
                acciones={
                    <select value={indicador} onChange={(e) => setIndicador(e.target.value as typeof indicador)} className="h-8 rounded-lg border border-gray-300 px-2 text-sm" aria-label="Indicador">
                        <option value="resultado">Resultado</option>
                        <option value="ingresos">Ingresos</option>
                    </select>
                }
            >
                <div className="grid gap-4 lg:grid-cols-2">
                    {a.columnas.map((c) => (
                        <div key={c.id}>
                            <p className="mb-1 text-xs font-medium text-gray-600">
                                {c.codigo} · {c.nombre}
                            </p>
                            {c.origen === "foto" ? (
                                <p className="text-xs text-gray-500">Sin evolución: solo quedan los totales guardados al cerrarla.</p>
                            ) : indicador === "resultado" ? (
                                <BarrasConSigno puntos={c.serie_resultado.map((p) => ({ clave: String(p.dia), etiqueta: `D${p.dia}`, valor: p.valor }))} formato={din} vacio="Sin datos." nombre="Resultado" />
                            ) : (
                                <BarrasSerie puntos={c.serie.map((p) => ({ clave: String(p.dia), etiqueta: `D${p.dia}`, valor: p.ingresos }))} formato={din} vacio="Sin ingresos." nombre="Ingresos" />
                            )}
                        </div>
                    ))}
                </div>
            </Panel>
        </div>
    );
}
