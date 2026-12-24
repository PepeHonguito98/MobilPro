/**
 * Página "Inicio" del panel (PanelController::index).
 *
 * Etapa 17C: un panel por rol. El servidor (PanelInicio) decide qué bloques recibe cada
 * persona según su rol y sus capacidades; acá solo se dibujan los bloques que llegan.
 * El asistente nunca recibe importes.
 */
import { Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, FlaskConical, Search } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { Cifra, Tabla } from '@/components/graficos/Graficos';
import MisEstadisticas from '@/components/inicio/MisEstadisticas';
import type { BloqueMisEstadisticas } from '@/components/inicio/MisEstadisticas';
import ParaAvisar from '@/components/inicio/ParaAvisar';
import type { BloqueParaAvisar } from '@/components/inicio/ParaAvisar';
import TarjetaOrden from '@/components/ordenes/TarjetaOrden';
import { AnotarAviso, ListaAvisos } from '@/components/clientes/AvisosIngreso';
import type { AvisoIngreso } from '@/components/clientes/AvisosIngreso';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { duracion } from '@/lib/reloj';
import { moneda } from '@/types/clientes';
import type { BloqueACargo } from '@/types/etapa22';
import type { TarjetaOrden as Tarjeta } from '@/types/tablero';

type Enlace = { ruta: string; texto: string; params?: Record<string, string> };
type Alerta = { nivel: 'mal' | 'alerta'; texto: string; ruta: string; params: Record<string, string> };
type Totales = { ventas: string; cantidad_ventas: number; cobrado: string; ingresadas: number; finalizadas: number; segundos: number; ticket: string };
type Caja = { cobrado: string; devuelto: string; neto: string; por_medio: { medio: string; nombre: string; neto: string }[] };
type RendTecnico = { id: number; nombre: string; tomadas: number; asignadas: number; finalizadas: number; segundos: number; promedio_segundos: number | null; pendientes: number };
type RendVendedor = { id: number; nombre: string; ventas: number; vendido: string; cobrado: string; ordenes: number; aceptados: number; ticket: string };
type Recibidas = { cantidad: number; listas: number; tarjetas: Tarjeta[] };

type Bloques = {
    resumen?: {
        grupos: { clave: string; texto: string; cantidad: number }[];
        atrasadas: number;
        disponibles: number;
        ventas_hoy: { cantidad: number; total: string | null } | null;
    };
    conectados?: { id: number; nombre: string; iniciales: string; rol_texto: string; estado: string; haciendo: string | null }[];
    actividad?: { id: number; titulo: string; actor: string; fecha: string; enlace: string | null; alerta: boolean }[];
    finanzas?: { hoy: Caja; mes: Totales; mes_anterior: Totales };
    rendimiento?: { tecnicos: RendTecnico[]; vendedores: RendVendedor[] } | { hoy: RendTecnico | null; semana: RendTecnico | null } | RendVendedor | null;
    inventario?: { sin_stock: number; bajo: number };
    alertas?: Alerta[];
    accesos?: Enlace[];
    mis_ventas?: { cantidad: number; total: string; cobrado: string; ultimas: { id: number; numero: string; fecha: string; total: string; estado: string; abrible?: boolean }[] };
    mis_ordenes?: Recibidas | { asignadas: number; tomadas: number; en_proceso: number; pendientes: number; finalizadas: number; tarjetas: Tarjeta[] };
    tareas?: { texto: string; ruta: string; params: Record<string, string> }[];
    disponibles?: { cantidad: number; tarjetas: Tarjeta[] };
    para_entregar?: Tarjeta[];
    hoy?: { recibidas: number; entregas: number; listas: number };
    /** Etapa 22: lo que está a cargo del usuario, antes de los paneles de su rol. */
    a_cargo?: BloqueACargo;
    /** Órdenes listas o con presupuesto sin avisarle al cliente (null sin la migración). */
    para_avisar?: BloqueParaAvisar | null;
    /** Estadísticas propias: hoy, semana y mes. */
    mis_estadisticas?: BloqueMisEstadisticas;
};

type Props = {
    fecha: string;
    panel: { tipo: 'admin' | 'socio' | 'vendedor' | 'tecnico' | 'asistente' | 'sin_rol'; bloques: Bloques };
    demo: boolean;
    /** Retiros de caja a nombre del usuario que todavía no se rindieron. */
    retiros_por_rendir?: number;
    /** Cargas de stock de Clini que la persona todavía no confirmó (ids). */
    clini_sin_confirmar?: number[];
    /** K1: entró lo que un cliente esperaba y falta avisarle (null sin «clientes.ver» o sin la migración). */
    avisos_ingreso?: AvisoIngreso[] | null;
    puede_anotar_aviso?: boolean;
};

export default function Inicio({
    fecha,
    panel,
    demo,
    retiros_por_rendir = 0,
    clini_sin_confirmar = [],
    avisos_ingreso = null,
    puede_anotar_aviso = false,
}: Props) {
    const { user, rol } = usePage().props;
    const b = panel.bloques;

    return (
        <AdminLayout title="Inicio">
            <div className="mb-4 rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                <h2 className="text-xl font-semibold text-gray-800">Hola, {user?.user.name}</h2>
                <p className="mt-1 text-sm text-gray-500">
                    {fecha}
                    {rol && ` · ${rol.nombre}`}
                </p>
                {demo && (
                    <p className="mt-3 flex items-center gap-2 text-sm text-amber-800">
                        <FlaskConical className="size-4" aria-hidden /> Estás en una base de prueba: lo que cargues acá no queda en el sistema real.
                    </p>
                )}
                {/* Etapa 16A: una cuenta sin rol no tiene acceso a nada. */}
                {!rol && (
                    <p role="status" className="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        Tu cuenta todavía no tiene un rol asignado, así que no tenés acceso a ninguna sección. Pedile al administrador que te asigne uno.
                    </p>
                )}
                {b.accesos && b.accesos.length > 0 && (
                    <div className="mt-4 flex flex-wrap gap-2">
                        {b.accesos.map((a, i) => (
                            <Link key={a.ruta} href={route(a.ruta, a.params ?? {})} className={i < 2 && panel.tipo !== 'admin' && panel.tipo !== 'socio' ? botonPrimario : botonSecundario}>
                                {a.texto}
                            </Link>
                        ))}
                    </div>
                )}
            </div>

            {retiros_por_rendir > 0 && (
                <div role="status" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <p>
                        Tenés {retiros_por_rendir === 1 ? 'un retiro de caja' : `${retiros_por_rendir} retiros de caja`} por rendir. Si compraste algo,
                        cargalo para que entre al inventario (o a la orden).
                    </p>
                    <Link href={route('panel.caja_dia.index')} className={botonSecundario}>
                        Cargar compra y vuelto
                    </Link>
                </div>
            )}

            {clini_sin_confirmar.length > 0 && (
                <div role="status" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <p>
                        Tenés {clini_sin_confirmar.length === 1 ? 'una carga de stock' : `${clini_sin_confirmar.length} cargas de stock`} de Clini sin confirmar: todavía no
                        entró al inventario.
                    </p>
                    <Link
                        href={clini_sin_confirmar.length === 1 ? route('panel.clini.show', clini_sin_confirmar[0]) : route('panel.clini.index')}
                        className={botonSecundario}
                    >
                        Revisar
                    </Link>
                </div>
            )}

            {avisos_ingreso && (avisos_ingreso.length > 0 || puede_anotar_aviso) && (
                <section id="avisar" className="mb-4 rounded-2xl border border-emerald-200 bg-white p-5">
                    <h3 className="mb-1 text-base font-semibold text-gray-800">
                        Clientes para avisar{avisos_ingreso.length > 0 && ` (${avisos_ingreso.length})`}
                    </h3>
                    <p className="mb-2 text-sm text-gray-500">Entró lo que esperaban. Avisales por WhatsApp y marcalo como avisado.</p>
                    {avisos_ingreso.length > 0 && <ListaAvisos avisos={avisos_ingreso} conCliente puedeCancelar={puede_anotar_aviso} />}
                    {puede_anotar_aviso && (
                        <div className="mt-3">
                            <AnotarAviso />
                        </div>
                    )}
                </section>
            )}

            {b.a_cargo && <ACargo bloque={b.a_cargo} />}
            {b.para_avisar && b.para_avisar.cantidad > 0 && <ParaAvisar bloque={b.para_avisar} />}
            {b.mis_estadisticas && <MisEstadisticas bloque={b.mis_estadisticas} />}
            {b.alertas && b.alertas.length > 0 && <Alertas alertas={b.alertas} />}
            {(panel.tipo === 'vendedor' || panel.tipo === 'asistente') && <Busqueda />}

            {(panel.tipo === 'admin' || panel.tipo === 'socio') && <PanelGestion b={b} />}
            {panel.tipo === 'vendedor' && <PanelVendedor b={b} />}
            {panel.tipo === 'tecnico' && <PanelTecnico b={b} />}
            {panel.tipo === 'asistente' && <PanelAsistente b={b} />}
        </AdminLayout>
    );
}

/** Etapa 22: primero lo que está a cargo del usuario (repara o supervisa) y lo que requiere intervención. */
function ACargo({ bloque }: { bloque: BloqueACargo }) {
    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4 md:p-5" aria-labelledby="a-cargo-titulo">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h3 id="a-cargo-titulo" className="text-sm font-semibold text-gray-800">
                    {bloque.mis ? 'Mis órdenes' : 'A tu cargo'} <span className="font-normal text-gray-500">({bloque.cantidad})</span>
                </h3>
                <div className="flex flex-wrap gap-3 text-xs font-medium">
                    {bloque.intervencion > 0 && (
                        <Link href={route('panel.tablero', { vista: 'intervencion' })} className="text-amber-700 hover:underline">
                            {bloque.intervencion} {bloque.intervencion === 1 ? 'requiere' : 'requieren'} intervención
                        </Link>
                    )}
                    <Link href={route('panel.tablero', { vista: 'mias' })} className="text-brand-600 hover:underline">
                        Ver todas
                    </Link>
                </div>
            </div>
            {bloque.mis ? (
                <MisOrdenes mis={bloque.mis} />
            ) : (
                <Tarjetas tarjetas={bloque.tarjetas} vacio="No tenés órdenes a tu cargo: ni para reparar ni para supervisar." />
            )}
        </section>
    );
}

type FiltroMias = 'tomadas' | 'asignadas' | 'todas';
const FILTROS_MIAS: { valor: FiltroMias; texto: string }[] = [
    { valor: 'tomadas', texto: 'Tomadas por mí' },
    { valor: 'asignadas', texto: 'Asignadas a mí' },
    { valor: 'todas', texto: 'Todas a mi cargo' },
];
const CLAVE_FILTRO_MIAS = 'mobilpro.inicio.mis_ordenes';

/** «Mis órdenes»: las pendientes filtradas (por defecto, las que tomé) y dos desplegables: en pausa, y listas y entregadas. */
function MisOrdenes({ mis }: { mis: NonNullable<BloqueACargo['mis']> }) {
    const [filtro, setFiltro] = useState<FiltroMias>(() => {
        const guardado = typeof window !== 'undefined' ? window.localStorage.getItem(CLAVE_FILTRO_MIAS) : null;
        return FILTROS_MIAS.some((f) => f.valor === guardado) ? (guardado as FiltroMias) : 'tomadas';
    });
    const elegir = (f: FiltroMias) => {
        setFiltro(f);
        window.localStorage.setItem(CLAVE_FILTRO_MIAS, f);
    };
    const pendientes = mis.pendientes.filter((t) => filtro === 'todas' || t.origen === (filtro === 'tomadas' ? 'tomar' : 'asignar'));
    const finalizadas = [...mis.listas, ...mis.entregadas];

    return (
        <div className="space-y-3">
            <div role="group" aria-label="Qué órdenes ver" className="flex flex-wrap gap-1.5">
                {FILTROS_MIAS.map((f) => (
                    <button
                        key={f.valor}
                        type="button"
                        aria-pressed={filtro === f.valor}
                        onClick={() => elegir(f.valor)}
                        className={`rounded-full px-3 py-1 text-xs font-medium ${filtro === f.valor ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'}`}
                    >
                        {f.texto} ({mis.cantidades[f.valor]})
                    </button>
                ))}
            </div>
            <Tarjetas
                tarjetas={pendientes}
                vacio={filtro === 'tomadas' ? 'No tenés órdenes pendientes que hayas tomado.' : filtro === 'asignadas' ? 'No tenés órdenes asignadas pendientes.' : 'No tenés órdenes pendientes a tu cargo.'}
            />
            <Desplegable titulo="En pausa" cantidad={mis.cantidades.en_pausa} vacio="No tenés órdenes en pausa.">
                <Tarjetas tarjetas={mis.en_pausa} vacio="" />
            </Desplegable>
            <Desplegable
                titulo="Listas y entregadas"
                cantidad={mis.cantidades.listas + mis.cantidades.entregadas}
                vacio="No hay órdenes listas ni entregadas en los últimos 30 días."
                ayuda="Listas para retirar y entregadas en los últimos 30 días."
            >
                <Tarjetas tarjetas={finalizadas} vacio="" />
            </Desplegable>
        </div>
    );
}

function Desplegable({ titulo, cantidad, vacio, ayuda, children }: { titulo: string; cantidad: number; vacio: string; ayuda?: string; children: ReactNode }) {
    return (
        <details className="group rounded-xl border border-gray-200">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-2 px-3 py-2 text-sm font-medium text-gray-800">
                <span>
                    {titulo} <span className="font-normal text-gray-500">({cantidad})</span>
                </span>
                <span className="text-xs text-gray-500 group-open:hidden">Ver</span>
                <span className="hidden text-xs text-gray-500 group-open:inline">Ocultar</span>
            </summary>
            <div className="border-t border-gray-100 p-3">
                {ayuda && <p className="mb-2 text-xs text-gray-500">{ayuda}</p>}
                {cantidad === 0 ? <p className="text-sm text-gray-500">{vacio}</p> : children}
            </div>
        </details>
    );
}

function Bloque({ titulo, enlace, children }: { titulo: string; enlace?: Enlace; children: ReactNode }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4 md:p-5">
            <div className="mb-3 flex items-center justify-between gap-2">
                <h3 className="text-sm font-semibold text-gray-800">{titulo}</h3>
                {enlace && (
                    <Link href={route(enlace.ruta, enlace.params ?? {})} className="text-xs font-medium text-brand-600 hover:underline">
                        {enlace.texto}
                    </Link>
                )}
            </div>
            {children}
        </section>
    );
}

function Alertas({ alertas }: { alertas: Alerta[] }) {
    return (
        <ul className="mb-4 space-y-2" aria-label="Alertas">
            {alertas.map((a) => (
                <li key={a.texto}>
                    <Link
                        href={route(a.ruta, a.params)}
                        className={`flex items-center gap-2 rounded-xl border px-4 py-2 text-sm ${a.nivel === 'mal' ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-900'}`}
                    >
                        <AlertTriangle className="size-4 shrink-0" aria-hidden />
                        {a.texto}
                    </Link>
                </li>
            ))}
        </ul>
    );
}

function Busqueda() {
    const puede = usePuede();
    const [texto, setTexto] = useState('');
    const buscar = (e: FormEvent, ruta: string) => {
        e.preventDefault();
        if (texto.trim()) router.get(route(ruta), { buscar: texto.trim() });
    };
    return (
        <form onSubmit={(e) => buscar(e, puede('ordenes.ver') ? 'panel.ordenes.index' : 'panel.clientes.index')} className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
            <label className="mb-1.5 block text-sm font-medium text-gray-700" htmlFor="busqueda-inicio">
                Buscar
            </label>
            <div className="flex flex-col gap-2 sm:flex-row">
                <div className="relative flex-1">
                    <Search className="pointer-events-none absolute top-2.5 left-3 size-5 text-gray-400" aria-hidden />
                    <input
                        id="busqueda-inicio"
                        value={texto}
                        onChange={(e) => setTexto(e.target.value)}
                        placeholder="Número de orden, cliente, teléfono, IMEI…"
                        className={`${inputClase} pl-10`}
                    />
                </div>
                {puede('ordenes.ver') && (
                    <button type="submit" className={botonPrimario}>
                        Buscar órdenes
                    </button>
                )}
                {puede('clientes.ver') && (
                    <button type="button" onClick={(e) => buscar(e, 'panel.clientes.index')} className={botonSecundario}>
                        Buscar clientes
                    </button>
                )}
            </div>
        </form>
    );
}

function Tarjetas({ tarjetas, vacio, puedeTomar = false }: { tarjetas: Tarjeta[]; vacio: string; puedeTomar?: boolean }) {
    if (tarjetas.length === 0) return <p className="text-sm text-gray-500">{vacio}</p>;
    return (
        <div className="grid gap-3 sm:grid-cols-2">
            {tarjetas.map((t) => (
                <TarjetaOrden key={t.id} t={t} puedeTomar={puedeTomar} />
            ))}
        </div>
    );
}

// ------------------------------------------------------------------ Admin y socio

function PanelGestion({ b }: { b: Bloques }) {
    const r = b.rendimiento as { tecnicos: RendTecnico[]; vendedores: RendVendedor[] } | undefined;
    return (
        <div className="space-y-4">
            {b.resumen && (
                <div className="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-7">
                    {b.resumen.grupos.map((g) => (
                        <Link key={g.clave} href={route('panel.ordenes.index', { grupo: g.clave })} className="block">
                            <Cifra titulo={g.texto} valor={String(g.cantidad)} />
                        </Link>
                    ))}
                    <Cifra titulo="Atrasadas" valor={String(b.resumen.atrasadas)} tono={b.resumen.atrasadas > 0 ? 'mal' : undefined} />
                    <Cifra titulo="Sin técnico" valor={String(b.resumen.disponibles)} tono={b.resumen.disponibles > 0 ? 'alerta' : undefined} />
                    {b.resumen.ventas_hoy && (
                        <Cifra
                            titulo="Ventas de hoy"
                            valor={b.resumen.ventas_hoy.total !== null ? moneda(b.resumen.ventas_hoy.total) : String(b.resumen.ventas_hoy.cantidad)}
                            detalle={`${b.resumen.ventas_hoy.cantidad} ventas`}
                        />
                    )}
                </div>
            )}
            {b.finanzas && (
                <div className="grid gap-4 lg:grid-cols-2">
                    <Bloque titulo="Caja de hoy" enlace={{ ruta: 'panel.analisis', texto: 'Ver análisis' }}>
                        <p className="text-2xl font-semibold text-gray-800 tabular-nums">{moneda(b.finanzas.hoy.neto)}</p>
                        <p className="text-xs text-gray-500">
                            Cobrado {moneda(b.finanzas.hoy.cobrado)} · devuelto {moneda(b.finanzas.hoy.devuelto)}
                        </p>
                        {b.finanzas.hoy.por_medio.length > 0 && (
                            <ul className="mt-2 space-y-1 text-sm">
                                {b.finanzas.hoy.por_medio.map((m) => (
                                    <li key={m.medio} className="flex justify-between">
                                        <span className="text-gray-600">{m.nombre}</span>
                                        <span className="tabular-nums">{moneda(m.neto)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Bloque>
                    <Bloque titulo="Este mes (vs. mismo tramo del mes anterior)" enlace={{ ruta: 'panel.rendimiento', texto: 'Ver rendimiento' }}>
                        <div className="grid grid-cols-2 gap-3">
                            <Cifra titulo="Ventas" valor={moneda(b.finanzas.mes.ventas)} actual={Number(b.finanzas.mes.ventas)} anterior={Number(b.finanzas.mes_anterior.ventas)} />
                            <Cifra titulo="Cobrado neto" valor={moneda(b.finanzas.mes.cobrado)} actual={Number(b.finanzas.mes.cobrado)} anterior={Number(b.finanzas.mes_anterior.cobrado)} />
                            <Cifra titulo="Órdenes ingresadas" valor={String(b.finanzas.mes.ingresadas)} actual={b.finanzas.mes.ingresadas} anterior={b.finanzas.mes_anterior.ingresadas} />
                            <Cifra titulo="Órdenes finalizadas" valor={String(b.finanzas.mes.finalizadas)} actual={b.finanzas.mes.finalizadas} anterior={b.finanzas.mes_anterior.finalizadas} />
                        </div>
                    </Bloque>
                </div>
            )}
            {r && (
                <div className="grid gap-4 lg:grid-cols-2">
                    <Bloque titulo="Técnicos este mes">
                        <Tabla
                            columnas={['Técnico', 'Finalizadas', 'Tiempo efectivo', 'Pendientes']}
                            filas={r.tecnicos.map((t) => [t.nombre, t.finalizadas, duracion(t.segundos), t.pendientes])}
                            vacio="Sin actividad de técnicos."
                        />
                    </Bloque>
                    <Bloque titulo="Ventas por usuario este mes">
                        <Tabla
                            columnas={['Usuario', 'Ventas', 'Vendido', 'Cobrado']}
                            filas={r.vendedores.map((v) => [v.nombre, v.ventas, moneda(v.vendido), moneda(v.cobrado)])}
                            vacio="Sin ventas este mes."
                        />
                    </Bloque>
                </div>
            )}
            <div className="grid gap-4 lg:grid-cols-3">
                {b.conectados && (
                    <Bloque titulo="Equipo conectado" enlace={{ ruta: 'panel.operaciones', texto: 'Centro de operaciones' }}>
                        {b.conectados.length === 0 ? (
                            <p className="text-sm text-gray-500">Nadie usó el sistema en las últimas 24 horas.</p>
                        ) : (
                            <ul className="space-y-2">
                                {b.conectados.map((p) => (
                                    <li key={p.id} className="flex items-center gap-2 text-sm">
                                        <span
                                            className={`size-2.5 rounded-full ${p.estado === 'conectado' ? 'bg-emerald-500' : p.estado === 'inactivo' ? 'bg-amber-400' : 'bg-gray-300'}`}
                                            aria-hidden
                                        />
                                        <span className="font-medium text-gray-800">{p.nombre}</span>
                                        <span className="truncate text-xs text-gray-500">
                                            {p.estado === 'conectado' ? 'Conectado' : p.estado === 'inactivo' ? 'Inactivo' : 'Desconectado'}
                                            {p.haciendo && ` · ${p.haciendo}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Bloque>
                )}
                {b.actividad && (
                    <Bloque titulo="Actividad reciente" enlace={{ ruta: 'panel.operaciones', texto: 'Ver todo' }}>
                        <ul className="space-y-2 text-sm">
                            {b.actividad.map((e) => (
                                <li key={e.id} className={e.alerta ? 'text-amber-900' : 'text-gray-700'}>
                                    {e.enlace ? (
                                        <Link href={e.enlace} className="hover:underline">
                                            {e.titulo}
                                        </Link>
                                    ) : (
                                        e.titulo
                                    )}
                                    <span className="block text-xs text-gray-500">
                                        {e.actor} · {new Date(e.fecha).toLocaleString('es-AR', { dateStyle: 'short', timeStyle: 'short' })}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Bloque>
                )}
                {b.inventario && (
                    <Bloque titulo="Inventario" enlace={{ ruta: 'panel.inventario', texto: 'Ver módulos' }}>
                        <div className="grid grid-cols-2 gap-3">
                            <Cifra titulo="Sin stock" valor={String(b.inventario.sin_stock)} tono={b.inventario.sin_stock > 0 ? 'alerta' : undefined} />
                            <Cifra titulo="Stock bajo" valor={String(b.inventario.bajo)} />
                        </div>
                    </Bloque>
                )}
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Vendedor

function PanelVendedor({ b }: { b: Bloques }) {
    const r = b.rendimiento as RendVendedor | null | undefined;
    const mias = b.mis_ordenes as Recibidas | undefined;
    return (
        <div className="space-y-4">
            {b.mis_ventas && (
                <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                    <Cifra titulo="Mis ventas de hoy" valor={String(b.mis_ventas.cantidad)} />
                    <Cifra titulo="Vendido hoy" valor={moneda(b.mis_ventas.total)} />
                    <Cifra titulo="Cobrado hoy (neto)" valor={moneda(b.mis_ventas.cobrado)} />
                    {r && <Cifra titulo="Mi mes" valor={moneda(r.vendido)} detalle={`${r.ventas} ventas · ticket ${moneda(r.ticket)} · ${r.aceptados} presupuestos aceptados`} />}
                </div>
            )}
            {b.tareas && b.tareas.length > 0 && (
                <Bloque titulo="Tareas">
                    <ul className="space-y-1.5 text-sm">
                        {b.tareas.map((t) => (
                            <li key={t.texto}>
                                <Link href={route(t.ruta, t.params)} className="text-gray-700 hover:text-brand-600 hover:underline">
                                    • {t.texto}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Bloque>
            )}
            <div className="grid gap-4 lg:grid-cols-2">
                {b.para_entregar && (
                    <Bloque titulo="Para entregar" enlace={{ ruta: 'panel.ordenes.index', texto: 'Ver listado', params: { estado: 'listo_para_retirar' } }}>
                        <Tarjetas tarjetas={b.para_entregar} vacio="No hay equipos esperando retiro." />
                    </Bloque>
                )}
                {b.mis_ventas && (
                    <Bloque titulo="Mis últimas ventas" enlace={{ ruta: 'panel.ventas.index', texto: 'Ver ventas' }}>
                        {b.mis_ventas.ultimas.length === 0 ? (
                            <p className="text-sm text-gray-500">Todavía no registraste ventas.</p>
                        ) : (
                            <ul className="divide-y divide-gray-100 text-sm">
                                {b.mis_ventas.ultimas.map((v) => (
                                    <li key={v.id} className="flex justify-between py-1.5">
                                        {v.abrible === false ? (
                                            <span className="font-mono">{v.numero}</span>
                                        ) : (
                                            <Link href={route('panel.ventas.show', v.id)} className="font-mono hover:underline">
                                                {v.numero}
                                            </Link>
                                        )}
                                        <span className="text-gray-500">{v.fecha}</span>
                                        <span className={`tabular-nums ${v.estado === 'anulada' ? 'text-gray-400 line-through' : ''}`}>{moneda(v.total)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Bloque>
                )}
                {mias && (
                    <Bloque titulo={`Órdenes que recibí (${mias.cantidad})`} enlace={{ ruta: 'panel.tablero', texto: 'Ver todas', params: { vista: 'mias' } }}>
                        <Tarjetas tarjetas={mias.tarjetas} vacio="No tenés órdenes recibidas sin entregar." />
                    </Bloque>
                )}
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Técnico

function PanelTecnico({ b }: { b: Bloques }) {
    const r = b.rendimiento as { hoy: RendTecnico | null; semana: RendTecnico | null } | undefined;
    const m = b.mis_ordenes as { asignadas: number; tomadas: number; en_proceso: number; pendientes: number; finalizadas: number; tarjetas: Tarjeta[] } | undefined;
    return (
        <div className="space-y-4">
            {m && (
                <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
                    <Cifra titulo="Pendientes de acción" valor={String(m.pendientes)} tono={m.pendientes > 0 ? 'alerta' : undefined} />
                    <Cifra titulo="En proceso" valor={String(m.en_proceso)} />
                    <Cifra titulo="Asignadas" valor={String(m.asignadas)} />
                    <Cifra titulo="Tomadas" valor={String(m.tomadas)} />
                    <Cifra titulo="Finalizadas (30 días)" valor={String(m.finalizadas)} tono="bien" />
                </div>
            )}
            {r && (
                <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                    <Cifra titulo="Finalizadas hoy" valor={String(r.hoy?.finalizadas ?? 0)} />
                    <Cifra titulo="Tiempo efectivo hoy" valor={duracion(r.hoy?.segundos ?? 0)} />
                    <Cifra titulo="Finalizadas esta semana" valor={String(r.semana?.finalizadas ?? 0)} />
                    <Cifra titulo="Tiempo efectivo semana" valor={duracion(r.semana?.segundos ?? 0)} />
                </div>
            )}
            <div className="grid gap-4 lg:grid-cols-2">
                {m && (
                    <Bloque titulo="Mis órdenes en curso" enlace={{ ruta: 'panel.tablero', texto: 'Mis órdenes', params: { vista: 'mias' } }}>
                        <Tarjetas tarjetas={m.tarjetas} vacio="No tenés órdenes en curso." puedeTomar />
                    </Bloque>
                )}
                {b.disponibles && (
                    <Bloque titulo={`Disponibles para tomar (${b.disponibles.cantidad})`} enlace={{ ruta: 'panel.tablero', texto: 'Ver todas', params: { vista: 'disponibles' } }}>
                        <Tarjetas tarjetas={b.disponibles.tarjetas} vacio="No hay trabajos disponibles." puedeTomar />
                    </Bloque>
                )}
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Asistente

function PanelAsistente({ b }: { b: Bloques }) {
    const mias = b.mis_ordenes as Recibidas | undefined;
    return (
        <div className="space-y-4">
            {b.hoy && (
                <div className="grid grid-cols-3 gap-3">
                    <Cifra titulo="Recibí hoy" valor={String(b.hoy.recibidas)} />
                    <Cifra titulo="Entregué hoy" valor={String(b.hoy.entregas)} />
                    <Cifra titulo="Listos para retirar" valor={String(b.hoy.listas)} tono={b.hoy.listas > 0 ? 'bien' : undefined} />
                </div>
            )}
            <div className="grid gap-4 lg:grid-cols-2">
                {b.para_entregar && (
                    <Bloque titulo="Para entregar" enlace={{ ruta: 'panel.ordenes.index', texto: 'Ver listado', params: { estado: 'listo_para_retirar' } }}>
                        <Tarjetas tarjetas={b.para_entregar} vacio="No hay equipos esperando retiro." />
                    </Bloque>
                )}
                {mias && (
                    <Bloque titulo={`Órdenes que recibí (${mias.cantidad})`} enlace={{ ruta: 'panel.tablero', texto: 'Ver todas', params: { vista: 'mias' } }}>
                        <Tarjetas tarjetas={mias.tarjetas} vacio="No tenés órdenes recibidas sin entregar." />
                    </Bloque>
                )}
            </div>
        </div>
    );
}
