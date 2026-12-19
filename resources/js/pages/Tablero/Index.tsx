/**
 * Tablero del taller (/panel/tablero) — etapa 17B.
 *
 * Vistas: el tablero en columnas (notas adhesivas), «Sin asignar» (trabajos para tomar),
 * «A mi cargo» (repara o supervisa), «Asignadas a otros» y, etapa 22, «Requieren intervención». En el celular las columnas se deslizan de costado. Sin importes.
 * Los datos y las reglas (quién toma, quién libera) vienen del servidor.
 */
import { Link, router, usePage } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, inputClase } from '@/components/clientes/ui';
import BuscadorOrdenes from '@/components/ordenes/BuscadorOrdenes';
import type { CampoBusqueda } from '@/components/ordenes/BuscadorOrdenes';
import type { FallasElegidas, OpcionesFallas } from '@/components/ordenes/FiltroFallas';
import TableroUnico from '@/components/ordenes/TableroUnico';
import TarjetaOrden from '@/components/ordenes/TarjetaOrden';
import AdminLayout from '@/layouts/AdminLayout';
import type { MisEstrellas, MisOrdenes, SectoresTaller, TarjetaOrden as Tarjeta } from '@/types/tablero';

type Props = {
    vista: 'taller' | 'tablero' | 'disponibles' | 'mias' | 'otros' | 'intervencion';
    filtros: { tecnico: string; prioridad: string; filtro?: string } & Partial<FallasElegidas>;
    opciones_fallas?: OpcionesFallas;
    /** P01: tablero único por sectores (vista «taller», la predeterminada). */
    sectores?: SectoresTaller;
    /** Órdenes con estrella (franja de arriba del taller). */
    estrellas?: Tarjeta[];
    mis_estrellas?: MisEstrellas | null;
    puede_pactar?: boolean;
    columnas: { clave: Tarjeta['columna']; texto: string }[];
    tarjetas: Tarjeta[];
    recortado: boolean;
    mias: MisOrdenes | null;
    es_tecnico: boolean;
    puede_tomar?: boolean;
    disponibles: number;
    de_otros: number;
    /** Etapa 22. */
    a_cargo?: number;
    intervencion?: number;
    supervisa?: boolean;
    tecnicos: { valor: string; texto: string }[];
    prioridades: Record<string, string>;
    demo: boolean;
};

const SECCIONES_TECNICO: [string, string, string][] = [
    ['pendientes', 'Pendientes de acción', 'Esperan que las empieces: diagnóstico o reparación ya aprobada.'],
    ['en_proceso', 'En proceso', 'En diagnóstico, en reparación o en control de calidad.'],
    ['asignadas', 'Asignadas', 'Te las asignó otra persona.'],
    ['tomadas', 'Tomadas', 'Las tomaste vos de las disponibles.'],
    ['finalizadas', 'Finalizadas', 'Terminadas en los últimos 30 días.'],
    ['supervisadas', 'Supervisadas', 'Sos responsable y las repara otra persona.'],
];

export default function Index({
    vista,
    filtros,
    columnas,
    tarjetas,
    recortado,
    mias,
    puede_tomar,
    disponibles,
    de_otros,
    a_cargo,
    intervencion,
    supervisa,
    tecnicos,
    prioridades,
    demo,
    sectores,
    estrellas = [],
    mis_estrellas = null,
    puede_pactar,
    opciones_fallas,
}: Props) {
    // P01b: lo decide el servidor (técnicos y administradores; respeta la vista previa de roles).
    const puedeTomar = !!puede_tomar;
    const [buscar, setBuscar] = useState('');
    const [campoBusqueda, setCampoBusqueda] = useState<CampoBusqueda>('todo');
    const errores = usePage().props.errors as Record<string, string | undefined>;
    const ir = (cambios: Partial<{ vista: string; tecnico: string; prioridad: string }>) =>
        router.get(route('panel.tablero'), { vista, ...filtros, ...cambios }, { preserveScroll: true, replace: true });

    const pestañas: [Props['vista'], string][] = [
        ['taller', 'Tablero del taller'],
        ['tablero', 'Columnas'],
        ['disponibles', `Sin asignar (${disponibles})`],
        ['mias', a_cargo !== undefined ? `A mi cargo (${a_cargo})` : 'A mi cargo'],
        ['otros', `Asignadas a otros (${de_otros})`],
    ];
    if (intervencion !== undefined) {
        pestañas.push(['intervencion', `Requieren intervención (${intervencion})`]);
    }

    return (
        <AdminLayout title="Tablero del taller">
            <AvisoExito />
            {/* Busca en el listado de órdenes (la misma búsqueda), en cualquier estado. */}
            <BuscadorOrdenes
                valor={buscar}
                campo={campoBusqueda}
                onCampo={setCampoBusqueda}
                onCambiar={setBuscar}
                onBuscar={() => {
                    if (buscar.trim() !== '') router.get(route('panel.ordenes.index'), { buscar: buscar.trim(), ...(campoBusqueda !== 'todo' ? { campo: campoBusqueda } : {}) });
                }}
            />
            {demo && (
                <p
                    className="mb-3 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900"
                    role="note"
                >
                    <FlaskConical className="size-4" aria-hidden /> Estás viendo la base de demostración.
                </p>
            )}
            {errores.orden && (
                <p role="alert" className="mb-3 rounded-xl border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">
                    {errores.orden}
                </p>
            )}
            {vista === 'taller' && sectores ? (
                <TableroUnico
                    sectores={sectores}
                    estrellas={estrellas}
                    misEstrellas={mis_estrellas}
                    filtros={filtros}
                    opcionesFallas={opciones_fallas}
                    puedeTomar={puedeTomar}
                    supervisa={!!supervisa}
                    tecnicos={tecnicos}
                    recortado={recortado}
                    puedePactar={!!puede_pactar}
                />
            ) : (
                <>
                    <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <nav className="flex gap-1 overflow-x-auto rounded-xl bg-gray-100 p-1" aria-label="Vistas del tablero">
                            {pestañas.map(([v, texto]) => (
                                <button
                                    key={v}
                                    type="button"
                                    onClick={() => ir({ vista: v })}
                                    aria-current={vista === v ? 'page' : undefined}
                                    className={`rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap ${vista === v ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-600 hover:text-gray-800'}`}
                                >
                                    {texto}
                                </button>
                            ))}
                        </nav>
                        {vista !== 'mias' && (
                            <div className="flex gap-2">
                                {vista === 'tablero' && (
                                    <select
                                        value={filtros.tecnico}
                                        onChange={(e) => ir({ tecnico: e.target.value })}
                                        aria-label="Técnico"
                                        className={`${inputClase} h-9 sm:w-44`}
                                    >
                                        <option value="">Todos los técnicos</option>
                                        <option value="-1">Sin técnico</option>
                                        {tecnicos.map((t) => (
                                            <option key={t.valor} value={t.valor}>
                                                {t.texto}
                                            </option>
                                        ))}
                                    </select>
                                )}
                                <select
                                    value={filtros.prioridad}
                                    onChange={(e) => ir({ prioridad: e.target.value })}
                                    aria-label="Prioridad"
                                    className={`${inputClase} h-9 sm:w-40`}
                                >
                                    <option value="">Toda prioridad</option>
                                    {Object.entries(prioridades).map(([v, t]) => (
                                        <option key={v} value={v}>
                                            {t}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}
                    </div>

                    {vista === 'tablero' && <Columnas columnas={columnas} tarjetas={tarjetas} puedeTomar={puedeTomar} />}
                    {vista === 'disponibles' && (
                        <Lista
                            tarjetas={tarjetas}
                            puedeTomar={puedeTomar}
                            vacio="No hay trabajos disponibles: todas las órdenes del taller tienen técnico."
                            ayuda={
                                puedeTomar
                                    ? 'Tomá un trabajo para que quede a tu nombre. Si otro técnico lo toma antes, te avisamos.'
                                    : 'Solo los técnicos toman trabajos; para asignar uno, abrí la orden.'
                            }
                        />
                    )}
                    {vista === 'otros' && (
                        <Lista
                            tarjetas={tarjetas}
                            puedeTomar={false}
                            vacio="Ninguna orden del taller está a cargo de otra persona."
                            ayuda="Órdenes que ya tienen responsable: cada tarjeta muestra quién la tiene y en qué estado está."
                        />
                    )}
                    {vista === 'intervencion' && (
                        <Lista
                            tarjetas={tarjetas}
                            puedeTomar={false}
                            vacio="Nada requiere intervención ahora."
                            ayuda={
                                supervisa
                                    ? 'Solicitudes sin resolver, asignaciones a quien ya no puede recibir órdenes y órdenes atrasadas sin técnico.'
                                    : 'Tus solicitudes que esperan una aclaración y tus órdenes atrasadas.'
                            }
                        />
                    )}
                    {vista === 'mias' && mias && 'recibidas' in mias && (
                        <div className="space-y-6">
                            {mias.a_cargo && mias.a_cargo.length > 0 && (
                                <section>
                                    <h2 className="mb-2 text-sm font-semibold text-gray-800">
                                        Órdenes que tenés vos <span className="font-normal text-gray-500">({mias.a_cargo.length})</span>
                                    </h2>
                                    <Lista tarjetas={mias.a_cargo} puedeTomar={puedeTomar} vacio="Nada por acá." />
                                </section>
                            )}
                            {mias.supervisadas && mias.supervisadas.length > 0 && (
                                <section>
                                    <h2 className="text-sm font-semibold text-gray-800">
                                        Supervisadas <span className="font-normal text-gray-500">({mias.supervisadas.length})</span>
                                    </h2>
                                    <p className="mb-2 text-xs text-gray-500">Sos responsable y las repara otra persona.</p>
                                    <Lista tarjetas={mias.supervisadas} puedeTomar={false} vacio="Nada por acá." />
                                </section>
                            )}
                            <Lista
                                tarjetas={mias.recibidas}
                                puedeTomar={false}
                                vacio="No tenés órdenes recibidas sin entregar."
                                ayuda="Órdenes que recibiste vos y siguen en el taller."
                            />
                        </div>
                    )}
                    {vista === 'mias' && mias && !('recibidas' in mias) && (
                        <div className="space-y-6">
                            {SECCIONES_TECNICO.map(([clave, titulo, ayuda]) => {
                                const lista = (mias as Record<string, Tarjeta[] | undefined>)[clave] ?? [];
                                if (clave === 'supervisadas' && lista.length === 0) return null;
                                return (
                                    <section key={clave}>
                                        <h2 className="text-sm font-semibold text-gray-800">
                                            {titulo} <span className="font-normal text-gray-500">({lista.length})</span>
                                        </h2>
                                        <p className="mb-2 text-xs text-gray-500">{ayuda}</p>
                                        <Lista tarjetas={lista} puedeTomar={puedeTomar} vacio="Nada por acá." />
                                    </section>
                                );
                            })}
                        </div>
                    )}
                    {recortado && (
                        <p className="mt-3 text-xs text-gray-500">
                            Se muestran las primeras 400 órdenes. Usá los filtros o el listado de órdenes para ver el resto.
                        </p>
                    )}
                    <p className="mt-4 text-xs text-gray-500">
                        ¿Buscás una orden puntual? Usá el{' '}
                        <Link href={route('panel.ordenes.index')} className="text-brand-600 hover:underline">
                            listado de órdenes
                        </Link>
                        .
                    </p>
                </>
            )}
        </AdminLayout>
    );
}

function Columnas({ columnas, tarjetas, puedeTomar }: { columnas: Props['columnas']; tarjetas: Tarjeta[]; puedeTomar: boolean }) {
    return (
        <div className="-mx-4 flex snap-x snap-mandatory gap-3 overflow-x-auto px-4 pb-3 md:mx-0 md:px-0">
            {columnas.map((c) => {
                const lista = tarjetas.filter((t) => t.columna === c.clave);
                return (
                    <section
                        key={c.clave}
                        className="flex w-[80vw] max-w-xs shrink-0 snap-start flex-col rounded-2xl bg-gray-100 p-2 sm:w-72"
                        aria-label={c.texto}
                    >
                        <h2 className="mb-2 flex items-center justify-between px-1 text-sm font-semibold text-gray-700">
                            {c.texto}
                            <span className="rounded-full bg-white px-2 text-xs font-medium text-gray-600">{lista.length}</span>
                        </h2>
                        <div className="flex max-h-[70vh] flex-col gap-2 overflow-y-auto">
                            {lista.length === 0 ? (
                                <p className="px-1 py-4 text-center text-xs text-gray-500">Sin órdenes</p>
                            ) : (
                                lista.map((t) => <TarjetaOrden key={t.id} t={t} puedeTomar={puedeTomar} />)
                            )}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}

function Lista({ tarjetas, puedeTomar, vacio, ayuda }: { tarjetas: Tarjeta[]; puedeTomar: boolean; vacio: string; ayuda?: string }) {
    return (
        <div>
            {ayuda && <p className="mb-2 text-sm text-gray-600">{ayuda}</p>}
            {tarjetas.length === 0 ? (
                <p className="rounded-xl border border-dashed border-gray-300 px-4 py-6 text-center text-sm text-gray-500">{vacio}</p>
            ) : (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    {tarjetas.map((t) => (
                        <TarjetaOrden key={t.id} t={t} puedeTomar={puedeTomar} />
                    ))}
                </div>
            )}
        </div>
    );
}
