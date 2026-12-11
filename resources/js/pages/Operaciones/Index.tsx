/**
 * Centro de operaciones (/panel/operaciones) — etapa 14.
 *
 * - Usuarios conectados (presencia real por latido) y, con la simulación activa, los
 *   actores de la demo, siempre marcados como demostración.
 * - Actividad y alertas en vivo: se piden las novedades cada 5 s sin recargar la página.
 *   Con filtros aplicados, lo nuevo se avisa con un contador y se trae al tocarlo.
 * - Historial: «Ver más» trae eventos anteriores con los mismos filtros.
 * - Las alertas (atención, advertencia, error) se pueden marcar como leídas.
 */
import { Link, usePage } from '@inertiajs/react';
import { CheckCheck, CircleAlert, CircleCheck, CircleDollarSign, CircleX, FlaskConical, Info, TriangleAlert, Users } from 'lucide-react';
import type { ReactNode } from 'react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import Filtros, { contarFiltros } from '@/components/ui/Filtros';
import { enviarJson } from '@/lib/http';
import type { Contadores } from '@/lib/presencia';
import { publicarContadores } from '@/lib/presencia';
import AdminLayout from '@/layouts/AdminLayout';

type Nivel = 'info' | 'comercial' | 'atencion' | 'advertencia' | 'error';

export type Evento = {
    id: number;
    fecha: string;
    actor: string;
    modulo: string;
    modulo_texto: string;
    accion: string;
    nivel: Nivel;
    titulo: string;
    descripcion: string | null;
    simulada: boolean;
    alerta: boolean;
    leida: boolean;
    enlace: string | null;
};

type Persona = {
    id: number;
    nombre: string;
    iniciales: string;
    rol: string | null;
    rol_texto: string;
    estado: 'conectado' | 'inactivo' | 'desconectado';
    ultima_actividad: string;
    pestanas: number;
    modulo: string | null;
    haciendo: string | null;
    en_simulacion: boolean;
    accion_reciente: { titulo: string; hace: string } | null;
    soy_yo: boolean;
};

type Actor = {
    nombre: string;
    iniciales: string;
    rol_texto: string;
    estado: 'conectado' | 'inactivo';
    haciendo: string;
    detalle: string | null;
    hora: string;
};

type Opcion = { valor: string; texto: string };

type Props = {
    eventos: Evento[];
    presencia: Persona[];
    actores: Actor[];
    contadores: Contadores;
    demo: boolean;
    niveles: Opcion[];
    modulos: Opcion[];
};

type FiltrosEventos = { nivel: string; modulo: string; origen: string; alertas: boolean; no_leidas: boolean; desde: string; hasta: string };

const SIN_FILTROS: FiltrosEventos = { nivel: '', modulo: '', origen: '', alertas: false, no_leidas: false, desde: '', hasta: '' };
const NOVEDADES_MS = 5000;

const NIVEL: Record<Nivel, { texto: string; clase: string; icono: ReactNode }> = {
    info: { texto: 'Información', clase: 'bg-sky-50 text-sky-700', icono: <Info className="size-4" aria-hidden /> },
    comercial: { texto: 'Comercial', clase: 'bg-emerald-50 text-emerald-700', icono: <CircleDollarSign className="size-4" aria-hidden /> },
    atencion: { texto: 'Atención', clase: 'bg-amber-50 text-amber-800', icono: <CircleAlert className="size-4" aria-hidden /> },
    advertencia: { texto: 'Advertencia', clase: 'bg-orange-50 text-orange-700', icono: <TriangleAlert className="size-4" aria-hidden /> },
    error: { texto: 'Error', clase: 'bg-red-50 text-red-700', icono: <CircleX className="size-4" aria-hidden /> },
};

const ESTADO_PERSONA = {
    conectado: { texto: 'Conectado', punto: 'bg-emerald-500' },
    inactivo: { texto: 'Inactivo', punto: 'bg-amber-400' },
    desconectado: { texto: 'Desconectado', punto: 'bg-gray-300' },
};

async function pedirJson<T>(url: string): Promise<T | null> {
    try {
        const r = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (r.status === 401 || r.status === 419) {
            window.location.href = '/auth/login';
            return null;
        }
        return r.ok ? ((await r.json()) as T) : null;
    } catch {
        return null;
    }
}

function hace(iso: string, ahora: number): string {
    const s = Math.max(0, Math.round((ahora - new Date(iso).getTime()) / 1000));
    if (s < 45) return 'recién';
    if (s < 90) return 'hace 1 min';
    if (s < 3600) return `hace ${Math.round(s / 60)} min`;
    if (s < 86400) return `hace ${Math.round(s / 3600)} h`;
    return `hace ${Math.round(s / 86400)} d`;
}

function hora(iso: string): string {
    return new Date(iso).toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' });
}

function dia(iso: string): string {
    return new Date(iso).toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit' });
}

export default function Index(props: Props) {
    const { simulador } = usePage().props;
    const { demo, niveles, modulos } = props;
    const [eventos, setEventos] = useState<Evento[]>(props.eventos);
    const [presencia, setPresencia] = useState<Persona[]>(props.presencia);
    const [actores, setActores] = useState<Actor[]>(props.actores);
    const [contadores, setContadores] = useState<Contadores>(props.contadores);
    const [filtros, setFiltros] = useState<FiltrosEventos>(SIN_FILTROS);
    const [pendientes, setPendientes] = useState(0);
    const [hayMas, setHayMas] = useState(props.eventos.length >= 40);
    const [cargando, setCargando] = useState(false);
    const [ahora, setAhora] = useState(() => Date.now());
    const [enLinea, setEnLinea] = useState(true);
    const [recien, setRecien] = useState<Set<number>>(new Set());
    const ultimoId = useRef<number>(Math.max(0, ...props.eventos.map((e) => e.id), props.contadores.ultimo_id));
    const activos = contarFiltros(filtros);
    const filtrosRef = useRef(filtros);
    filtrosRef.current = filtros;

    const consulta = useCallback((f: FiltrosEventos, antes?: number) => {
        const p = new URLSearchParams();
        Object.entries(f).forEach(([k, v]) => {
            if (v !== '' && v !== false) p.set(k, v === true ? '1' : String(v));
        });
        if (antes) p.set('antes', String(antes));
        return `${route('panel.operaciones.historial')}?${p.toString()}`;
    }, []);

    // Novedades cada 5 s (sin recargar la página).
    useEffect(() => {
        let vivo = true;
        const pedir = async () => {
            const r = await pedirJson<{ eventos: Evento[]; presencia: Persona[]; actores: Actor[]; contadores: Contadores }>(
                `${route('panel.operaciones.novedades')}?desde=${ultimoId.current}`,
            );
            if (!vivo) return;
            setEnLinea(r !== null);
            if (r === null) return;
            setPresencia(r.presencia);
            setActores(r.actores);
            setContadores(r.contadores);
            publicarContadores(r.contadores);
            if (r.eventos.length > 0) {
                ultimoId.current = Math.max(ultimoId.current, ...r.eventos.map((e) => e.id));
                if (contarFiltros(filtrosRef.current) === 0) {
                    setEventos((actual) => {
                        const ids = new Set(actual.map((e) => e.id));
                        return [...r.eventos.filter((e) => !ids.has(e.id)), ...actual].slice(0, 300);
                    });
                    setRecien(new Set(r.eventos.map((e) => e.id)));
                } else {
                    setPendientes((n) => n + r.eventos.length);
                }
            }
            setAhora(Date.now());
        };
        const t = setInterval(pedir, NOVEDADES_MS);
        return () => {
            vivo = false;
            clearInterval(t);
        };
    }, []);

    const aplicar = async (nuevos: FiltrosEventos) => {
        setFiltros(nuevos);
        setPendientes(0);
        setCargando(true);
        const r = await pedirJson<{ eventos: Evento[]; hay_mas: boolean }>(consulta(nuevos));
        setCargando(false);
        if (r) {
            setEventos(r.eventos);
            setHayMas(r.hay_mas);
            setRecien(new Set());
        }
    };

    const verMas = async () => {
        const menor = eventos.length > 0 ? Math.min(...eventos.map((e) => e.id)) : undefined;
        setCargando(true);
        const r = await pedirJson<{ eventos: Evento[]; hay_mas: boolean }>(consulta(filtros, menor));
        setCargando(false);
        if (r) {
            setEventos((actual) => [...actual, ...r.eventos]);
            setHayMas(r.hay_mas);
        }
    };

    const marcarLeidas = async (ids: number[] | null) => {
        const r = await enviarJson<{ marcadas: number; contadores: Contadores }>(
            route('panel.operaciones.leidas'),
            'POST',
            ids === null ? { todas: true } : { ids },
        );
        if (r.ok) {
            setEventos((actual) => actual.map((e) => (e.alerta && (ids === null || ids.includes(e.id)) ? { ...e, leida: true } : e)));
            setContadores(r.datos.contadores);
            publicarContadores(r.datos.contadores);
        }
    };

    const conectados = presencia.filter((p) => p.estado !== 'desconectado');
    const desconectados = presencia.filter((p) => p.estado === 'desconectado');
    const alertasSinLeer = contadores.alertas_sin_leer;
    const grupos = useMemo(() => {
        const porDia: { dia: string; eventos: Evento[] }[] = [];
        for (const e of eventos) {
            const d = dia(e.fecha);
            if (porDia.length === 0 || porDia[porDia.length - 1].dia !== d) porDia.push({ dia: d, eventos: [] });
            porDia[porDia.length - 1].eventos.push(e);
        }
        return porDia;
    }, [eventos]);
    const hoy = dia(new Date(ahora).toISOString());

    return (
        <AdminLayout title="Centro de operaciones">
            {demo && (
                <div
                    className="mb-4 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900"
                    role="note"
                >
                    <FlaskConical className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <p>
                        Estás viendo la <strong>actividad de demostración</strong> (entorno DEMO). Nada de esto pasó en el negocio real. Las
                        personas conectadas sí son reales.
                    </p>
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[20rem_1fr] xl:grid-cols-[22rem_1fr]">
                {/* Quiénes están trabajando: en pantallas grandes la columna queda fija al desplazar los eventos (etapa 21.2); si es más alta que la ventana, se desplaza por dentro. En el celular sigue el flujo normal. */}
                <aside
                    className={`space-y-4 lg:sticky lg:self-start lg:overflow-y-auto ${demo ? 'lg:top-36 lg:max-h-[calc(100vh-10rem)]' : 'lg:top-24 lg:max-h-[calc(100vh-7rem)]'}`}
                >
                    <section className="rounded-2xl border border-gray-200 bg-white" aria-labelledby="titulo-conectados">
                        <header className="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                            <h2 id="titulo-conectados" className="flex items-center gap-2 text-sm font-semibold text-gray-800">
                                <Users className="size-4 text-gray-500" aria-hidden />
                                Usuarios conectados
                            </h2>
                            <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">{conectados.length}</span>
                        </header>
                        {conectados.length === 0 ? (
                            <p className="px-4 py-5 text-sm text-gray-500">No hay nadie conectado en este momento.</p>
                        ) : (
                            <ul className="divide-y divide-gray-100">
                                {conectados.map((p) => (
                                    <FilaPersona key={p.id} p={p} ahora={ahora} />
                                ))}
                            </ul>
                        )}
                        {desconectados.length > 0 && (
                            <details className="group border-t border-gray-100">
                                <summary className="cursor-pointer list-none px-4 py-2.5 text-xs font-medium text-gray-500 hover:bg-gray-50">
                                    Desconectados en las últimas 24 h ({desconectados.length})
                                </summary>
                                <ul className="divide-y divide-gray-100">
                                    {desconectados.map((p) => (
                                        <FilaPersona key={p.id} p={p} ahora={ahora} />
                                    ))}
                                </ul>
                            </details>
                        )}
                    </section>

                    {demo && simulador && (
                        <section className="rounded-2xl border border-amber-200 bg-white" aria-labelledby="titulo-actores">
                            <header className="flex items-center justify-between gap-2 border-b border-amber-100 px-4 py-3">
                                <h2 id="titulo-actores" className="text-sm font-semibold text-gray-800">
                                    Actores de la simulación
                                </h2>
                                <EtiquetaDemo />
                            </header>
                            {actores.length === 0 ? (
                                <p className="px-4 py-5 text-sm text-gray-500">
                                    Iniciá la simulación desde «Eventos de simulación» para verlos trabajar.
                                </p>
                            ) : (
                                <ul className="divide-y divide-gray-100">
                                    {actores.map((a) => (
                                        <li key={a.nombre} className="flex items-start gap-3 px-4 py-2.5">
                                            <Avatar iniciales={a.iniciales} estado={a.estado} demo />
                                            <div className="min-w-0 flex-1 text-sm">
                                                <p className="flex items-center justify-between gap-2">
                                                    <span className="truncate font-medium text-gray-800">{a.nombre}</span>
                                                    <span className="shrink-0 text-xs text-gray-400">{a.hora}</span>
                                                </p>
                                                <p className="truncate text-xs text-gray-600" title={a.haciendo}>
                                                    {a.haciendo}
                                                    {a.detalle && <span className="text-gray-400"> · {a.detalle}</span>}
                                                </p>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>
                    )}
                </aside>

                {/* Actividad en vivo */}
                <section className="min-w-0 rounded-2xl border border-gray-200 bg-white" aria-labelledby="titulo-actividad">
                    <header className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-4 py-3 md:px-5">
                        <div className="flex items-center gap-2">
                            <h2 id="titulo-actividad" className="text-sm font-semibold text-gray-800">
                                Actividad
                            </h2>
                            <span
                                className={`inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium ${enLinea ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500'}`}
                                role="status"
                            >
                                <span className={`size-1.5 rounded-full ${enLinea ? 'animate-pulse bg-emerald-500' : 'bg-gray-400'}`} aria-hidden />
                                {enLinea ? 'En vivo' : 'Sin conexión'}
                            </span>
                        </div>
                        {alertasSinLeer > 0 && (
                            <button
                                type="button"
                                onClick={() => marcarLeidas(null)}
                                className="inline-flex items-center gap-1.5 rounded-lg px-2 py-1 text-xs font-medium text-gray-600 hover:bg-gray-100"
                            >
                                <CheckCheck className="size-4" aria-hidden />
                                Marcar {alertasSinLeer === 1 ? 'la alerta' : `las ${alertasSinLeer} alertas`} como leída
                                {alertasSinLeer === 1 ? '' : 's'}
                            </button>
                        )}
                    </header>

                    <div className="border-b border-gray-100 px-4 py-3 md:px-5">
                        <Filtros activos={activos} onLimpiar={() => aplicar(SIN_FILTROS)}>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                <select
                                    value={filtros.nivel}
                                    onChange={(e) => aplicar({ ...filtros, nivel: e.target.value })}
                                    aria-label="Importancia"
                                    className={inputClase}
                                >
                                    <option value="">Toda importancia</option>
                                    {niveles.map((n) => (
                                        <option key={n.valor} value={n.valor}>
                                            {n.texto}
                                        </option>
                                    ))}
                                </select>
                                <select
                                    value={filtros.modulo}
                                    onChange={(e) => aplicar({ ...filtros, modulo: e.target.value })}
                                    aria-label="Módulo"
                                    className={inputClase}
                                >
                                    <option value="">Todos los módulos</option>
                                    {modulos.map((m) => (
                                        <option key={m.valor} value={m.valor}>
                                            {m.texto}
                                        </option>
                                    ))}
                                </select>
                                {demo && (
                                    <select
                                        value={filtros.origen}
                                        onChange={(e) => aplicar({ ...filtros, origen: e.target.value })}
                                        aria-label="Origen"
                                        className={inputClase}
                                    >
                                        <option value="">Simulador y personas</option>
                                        <option value="simulador">Solo el simulador</option>
                                        <option value="personas">Solo lo que hicieron personas</option>
                                    </select>
                                )}
                                <label className="flex items-center gap-2 text-xs text-gray-500">
                                    Desde
                                    <input
                                        type="date"
                                        value={filtros.desde}
                                        onChange={(e) => aplicar({ ...filtros, desde: e.target.value })}
                                        className={inputClase}
                                    />
                                </label>
                                <label className="flex items-center gap-2 text-xs text-gray-500">
                                    Hasta
                                    <input
                                        type="date"
                                        value={filtros.hasta}
                                        onChange={(e) => aplicar({ ...filtros, hasta: e.target.value })}
                                        className={inputClase}
                                    />
                                </label>
                                <div className="flex flex-wrap items-center gap-4 text-sm text-gray-700">
                                    <label className="inline-flex items-center gap-2">
                                        <input
                                            type="checkbox"
                                            checked={filtros.alertas}
                                            onChange={(e) => aplicar({ ...filtros, alertas: e.target.checked })}
                                            className="size-4 rounded border-gray-300"
                                        />
                                        Solo alertas
                                    </label>
                                    <label className="inline-flex items-center gap-2">
                                        <input
                                            type="checkbox"
                                            checked={filtros.no_leidas}
                                            onChange={(e) => aplicar({ ...filtros, no_leidas: e.target.checked })}
                                            className="size-4 rounded border-gray-300"
                                        />
                                        Sin leer
                                    </label>
                                </div>
                            </div>
                        </Filtros>
                        {pendientes > 0 && (
                            <button
                                type="button"
                                onClick={() => aplicar(filtros)}
                                className="mt-3 w-full rounded-lg bg-brand-50 px-3 py-2 text-sm font-medium text-brand-700 hover:bg-brand-100"
                            >
                                {pendientes === 1 ? 'Hay 1 evento nuevo' : `Hay ${pendientes} eventos nuevos`}: actualizar la lista
                            </button>
                        )}
                    </div>

                    {eventos.length === 0 ? (
                        <p className="px-5 py-10 text-center text-sm text-gray-500">
                            {activos > 0
                                ? 'No hay eventos con estos filtros.'
                                : 'Todavía no hay actividad registrada. Aparece sola cuando alguien trabaja.'}
                        </p>
                    ) : (
                        <div aria-live="polite" aria-busy={cargando}>
                            {grupos.map((g) => (
                                <div key={g.dia}>
                                    <p className="bg-gray-50 px-4 py-1 text-[11px] font-medium tracking-wide text-gray-500 uppercase md:px-5">
                                        {g.dia === hoy ? 'Hoy' : g.dia}
                                    </p>
                                    <ul className="divide-y divide-gray-100">
                                        {g.eventos.map((e) => (
                                            <FilaEvento key={e.id} e={e} demo={demo} nuevo={recien.has(e.id)} onLeida={() => marcarLeidas([e.id])} />
                                        ))}
                                    </ul>
                                </div>
                            ))}
                        </div>
                    )}

                    {hayMas && (
                        <div className="border-t border-gray-100 p-3 text-center">
                            <button
                                type="button"
                                onClick={verMas}
                                disabled={cargando}
                                className="rounded-lg px-3 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-100 disabled:opacity-50"
                            >
                                {cargando ? 'Cargando…' : 'Ver eventos anteriores'}
                            </button>
                        </div>
                    )}
                </section>
            </div>
        </AdminLayout>
    );
}

function EtiquetaDemo() {
    return <span className="rounded bg-amber-400 px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-amber-950">DEMO</span>;
}

function Avatar({ iniciales, estado, demo = false }: { iniciales: string; estado: keyof typeof ESTADO_PERSONA; demo?: boolean }) {
    return (
        <span
            className={`relative flex size-9 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${demo ? 'bg-amber-100 text-amber-800' : 'bg-brand-50 text-brand-700'}`}
        >
            {iniciales}
            <span className={`absolute -right-0.5 -bottom-0.5 size-3 rounded-full ring-2 ring-white ${ESTADO_PERSONA[estado].punto}`} aria-hidden />
        </span>
    );
}

function FilaPersona({ p, ahora }: { p: Persona; ahora: number }) {
    return (
        <li className="flex items-start gap-3 px-4 py-2.5">
            <Avatar iniciales={p.iniciales} estado={p.estado} />
            <div className="min-w-0 flex-1 text-sm">
                <p className="flex items-center justify-between gap-2">
                    <span className="truncate font-medium text-gray-800">
                        {p.nombre}
                        {p.soy_yo && <span className="font-normal text-gray-400"> (vos)</span>}
                    </span>
                    <span className="shrink-0 text-xs text-gray-400" title={new Date(p.ultima_actividad).toLocaleString('es-AR')}>
                        {p.estado === 'conectado' ? ESTADO_PERSONA.conectado.texto : hace(p.ultima_actividad, ahora)}
                    </span>
                </p>
                <p className="text-xs text-gray-500">
                    {p.rol_texto}
                    {p.estado === 'inactivo' && ' · Inactivo'}
                    {p.pestanas > 1 && ` · ${p.pestanas} pestañas`}
                </p>
                {p.haciendo && (
                    <p className="mt-0.5 truncate text-xs text-gray-700" title={`${p.modulo} — ${p.haciendo}`}>
                        <span className="font-medium">{p.modulo}</span> — {p.haciendo}
                        {p.en_simulacion && (
                            <span className="ml-1 rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-800">en DEMO</span>
                        )}
                    </p>
                )}
                {p.accion_reciente && p.estado !== 'desconectado' && (
                    <p className="mt-0.5 flex items-center gap-1 truncate text-xs text-gray-500">
                        <CircleCheck className="size-3 shrink-0" aria-hidden />
                        {p.accion_reciente.titulo} · {hace(p.accion_reciente.hace, ahora)}
                    </p>
                )}
            </div>
        </li>
    );
}

function FilaEvento({ e, demo, nuevo, onLeida }: { e: Evento; demo: boolean; nuevo: boolean; onLeida: () => void }) {
    const n = NIVEL[e.nivel] ?? NIVEL.info;
    const sinLeer = e.alerta && !e.leida;
    return (
        <li
            className={`flex items-start gap-3 px-4 py-3 md:px-5 ${nuevo ? 'animate-entrar-derecha bg-brand-50/40' : ''} ${sinLeer ? 'bg-amber-50/30' : ''}`}
        >
            <span className="w-11 shrink-0 pt-0.5 text-xs text-gray-500 tabular-nums">{hora(e.fecha)}</span>
            <span className={`mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full ${n.clase}`} title={n.texto}>
                {n.icono}
                <span className="sr-only">{n.texto}</span>
            </span>
            <div className="min-w-0 flex-1">
                <p className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm">
                    <span className="font-medium text-gray-800">{e.titulo}</span>
                    {(demo || e.simulada) && <EtiquetaDemo />}
                    {sinLeer && <span className="size-2 rounded-full bg-red-500" title="Sin leer" aria-label="Sin leer" />}
                </p>
                {e.descripcion && <p className="mt-0.5 text-sm break-words text-gray-600">{e.descripcion}</p>}
                <p className="mt-0.5 text-xs text-gray-400">
                    {e.actor} · {e.modulo_texto}
                    {e.simulada && ' · simulador'}
                </p>
            </div>
            <div className="flex shrink-0 flex-col items-end gap-1">
                {e.enlace && (
                    <Link href={e.enlace} className="rounded-md px-2 py-1 text-xs font-medium text-brand-600 hover:bg-brand-50">
                        Ver
                    </Link>
                )}
                {sinLeer && (
                    <button type="button" onClick={onLeida} className="rounded-md px-2 py-1 text-xs text-gray-500 hover:bg-gray-100">
                        Leída
                    </button>
                )}
            </div>
        </li>
    );
}
