/**
 * P01 — Tablero único del taller: cinco sectores (disponibles, en trabajo, en espera, listos y
 * entregados hoy), cada uno ordenado por la fecha prometida al cliente (la más próxima primero, vencidas
 * arriba, sin fecha al final). Los datos, los sectores y el orden vienen del servidor
 * (App\Support\Ordenes\SectoresTaller). Sin importes.
 */
import { Link, router } from '@inertiajs/react';
import { CheckCircle2, Clock3, Hammer, PackageCheck, Star, Wrench } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import FiltroFallas from '@/components/ordenes/FiltroFallas';
import type { FallasElegidas, OpcionesFallas } from '@/components/ordenes/FiltroFallas';
import TarjetaOrden from '@/components/ordenes/TarjetaOrden';
import type { MisEstrellas, SectoresTaller, TarjetaOrden as Tarjeta } from '@/types/tablero';

type Sector = keyof SectoresTaller;

const SECTORES: {
    clave: Sector;
    titulo: string;
    corto: string;
    ayuda: string;
    icono: ReactNode;
}[] = [
    {
        clave: 'disponibles',
        titulo: 'Disponibles para trabajar',
        corto: 'Disponibles',
        ayuda: 'Órdenes sin técnico: diagnósticos para cotizar y reparaciones aceptadas o directas. Primero lo que vence antes.',
        icono: <Wrench className="size-4" aria-hidden />,
    },
    {
        clave: 'en_trabajo',
        titulo: 'En trabajo',
        corto: 'En trabajo',
        ayuda: 'Órdenes que ya tomó un técnico: en diagnóstico, presupuesto o reparación.',
        icono: <Hammer className="size-4" aria-hidden />,
    },
    {
        clave: 'espera',
        titulo: 'En espera',
        corto: 'En espera',
        ayuda: 'Órdenes en pausa (con su motivo), presupuestos sin respuesta del cliente y reparaciones autorizadas que esperan un repuesto.',
        icono: <Clock3 className="size-4" aria-hidden />,
    },
    {
        clave: 'listos',
        titulo: 'Listos',
        corto: 'Listos',
        ayuda: 'Reparaciones finalizadas (falta el control de calidad), equipos listos para retirar y equipos para devolver sin reparar.',
        icono: <PackageCheck className="size-4" aria-hidden />,
    },
    {
        clave: 'entregados',
        titulo: 'Entregados hoy',
        corto: 'Entregados hoy',
        ayuda: 'Equipos que se entregaron hoy, con quién y a qué hora.',
        icono: <CheckCircle2 className="size-4" aria-hidden />,
    },
];

const FILTROS: { valor: string; texto: string }[] = [
    { valor: 'todas', texto: 'Todas' },
    { valor: 'sin_asignar', texto: 'Sin asignar' },
    { valor: 'mias', texto: 'A mi cargo' },
    { valor: 'otros', texto: 'De otros' },
    {
        valor: 'intervencion',
        texto: 'Requieren intervención',
    },
];

type Props = {
    sectores: SectoresTaller;
    estrellas?: Tarjeta[];
    misEstrellas?: MisEstrellas | null;
    filtros: { tecnico: string; prioridad: string; filtro?: string } & Partial<FallasElegidas>;
    opcionesFallas?: OpcionesFallas;
    puedeTomar: boolean;
    supervisa: boolean;
    tecnicos: { valor: string; texto: string }[];
    recortado: boolean;
    puedePactar: boolean;
};

export default function TableroUnico({
    sectores,
    estrellas = [],
    misEstrellas = null,
    filtros,
    opcionesFallas,
    puedeTomar,
    supervisa,
    tecnicos,
    recortado,
    puedePactar,
}: Props) {
    const filtro = filtros.filtro ?? 'todas';
    const elegidas: FallasElegidas = { fallas: filtros.fallas ?? '', trabajos: filtros.trabajos ?? '' };
    const ir = (cambios: Partial<{ filtro: string; tecnico: string } & FallasElegidas>) =>
        router.get(
            route('panel.tablero'),
            { vista: 'taller', filtro, tecnico: filtros.tecnico, ...elegidas, ...cambios },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    const vencidas =
        sectores.disponibles.filter((t) => t.urgencia === 'vencida').length + sectores.espera.filter((t) => t.urgencia === 'vencida').length;

    return (
        <div className="space-y-5">
            <div className="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
                <nav aria-label="Qué órdenes ver" className="flex max-w-full gap-1 self-start overflow-x-auto rounded-xl bg-gray-100 p-1">
                    {FILTROS.map((f) => (
                        <button
                            key={f.valor}
                            type="button"
                            onClick={() => ir({ filtro: f.valor })}
                            aria-pressed={filtro === f.valor}
                            className={`rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap ${filtro === f.valor ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-600 hover:text-gray-800'}`}
                        >
                            {f.texto}
                        </button>
                    ))}
                </nav>
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    {supervisa && (
                        <select
                            value={filtros.tecnico}
                            onChange={(e) => ir({ tecnico: e.target.value })}
                            aria-label="Técnico"
                            className={`${inputClase} h-9 sm:w-48`}
                        >
                            <option value="">Todos los técnicos</option>
                            {tecnicos.map((t) => (
                                <option key={t.valor} value={t.valor}>
                                    {t.texto}
                                </option>
                            ))}
                        </select>
                    )}
                    <Link href={route('panel.ordenes.index', { vista: 'todas' })} className="text-sm font-medium text-brand-600 hover:underline">
                        Historial de órdenes
                    </Link>
                    {puedePactar && (
                        <Link href={route('panel.pactadas')} className="text-sm font-medium text-brand-600 hover:underline">
                            Fechas pactadas
                        </Link>
                    )}
                </div>
            </div>

            {opcionesFallas && (
                <div className="flex flex-wrap items-center gap-2">
                    <FiltroFallas elegidas={elegidas} opciones={opcionesFallas} onCambiar={ir} />
                </div>
            )}

            {/* Estrellas: las órdenes que alguien marcó para priorizar, la fecha más próxima primero. */}
            {(estrellas.length > 0 || misEstrellas) && (
                <section aria-labelledby="sector-estrellas-titulo" className="rounded-2xl border border-amber-300 bg-amber-50/60 p-4">
                    <header className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 id="sector-estrellas-titulo" className="flex items-center gap-2 text-base font-semibold text-gray-800">
                                <Star className="size-4 fill-amber-400 text-amber-500" aria-hidden />
                                Estrellas <span className="font-normal text-gray-500">({estrellas.length})</span>
                            </h2>
                            <p className="text-xs text-gray-600">
                                Prioridades marcadas por socios y vendedores. También van primeras en su sector.
                            </p>
                        </div>
                        {misEstrellas && (
                            <p className="text-sm text-gray-700">
                                Usaste <strong>{misEstrellas.usadas}</strong> de <strong>{misEstrellas.limite}</strong>
                            </p>
                        )}
                    </header>
                    {estrellas.length === 0 ? (
                        <p className="mt-3 text-sm text-gray-500">Ninguna orden con estrella. Marcalas con la estrella de cada tarjeta.</p>
                    ) : (
                        <div className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                            {estrellas.map((t) => (
                                <TarjetaOrden key={t.id} t={t} puedeTomar={puedeTomar} />
                            ))}
                        </div>
                    )}
                </section>
            )}

            {/* Saltos rápidos entre sectores (útil en el celular). */}
            <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5" aria-label="Sectores">
                {SECTORES.map((s) => (
                    <li key={s.clave}>
                        <a
                            href={`#sector-${s.clave}`}
                            className="flex items-center justify-between gap-2 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm hover:border-brand-300"
                        >
                            <span className="flex items-center gap-2 font-medium text-gray-700">
                                {s.icono}
                                {s.corto}
                            </span>
                            <span className="text-lg font-semibold text-gray-900">{sectores[s.clave].length}</span>
                        </a>
                    </li>
                ))}
            </ul>
            {vencidas > 0 && (
                <p role="status" className="rounded-xl border border-red-200 bg-red-50 px-4 py-2 text-sm font-medium text-red-800">
                    {vencidas === 1 ? 'Hay 1 orden vencida' : `Hay ${vencidas} órdenes vencidas`}: están primeras en su sector.
                </p>
            )}

            {SECTORES.map((s) => (
                <SectorLista key={s.clave} sector={s} tarjetas={sectores[s.clave]} puedeTomar={puedeTomar} />
            ))}

            {recortado && (
                <p className="text-xs text-gray-500">
                    Se muestran las primeras 400 órdenes del taller. Usá los filtros o la búsqueda para ver el resto.
                </p>
            )}
        </div>
    );
}

function SectorLista({ sector, tarjetas, puedeTomar }: { sector: (typeof SECTORES)[number]; tarjetas: Tarjeta[]; puedeTomar: boolean }) {
    // Entregados se pliega por defecto: el foco del técnico está en lo que falta hacer.
    const [abierto, setAbierto] = useState(sector.clave !== 'entregados');
    const id = `sector-${sector.clave}`;
    // Lo aprobado se repara; lo demás hay que diagnosticarlo y cotizarlo: dos trabajos distintos, en dos grupos.
    const grupos: { titulo: string | null; clase?: string; tarjetas: Tarjeta[] }[] = ['disponibles', 'en_trabajo'].includes(sector.clave)
        ? [
              { titulo: 'Reparaciones aprobadas', clase: 'bg-emerald-100 text-emerald-900', tarjetas: tarjetas.filter((t) => t.autorizada) },
              { titulo: 'Para diagnosticar', clase: 'bg-sky-100 text-sky-900', tarjetas: tarjetas.filter((t) => !t.autorizada) },
          ]
        : sector.clave === 'espera'
          ? [
                {
                    titulo: 'Cotizados: esperan respuesta del cliente',
                    clase: 'bg-amber-100 text-amber-900',
                    tarjetas: tarjetas.filter((t) => t.cotizada),
                },
                { titulo: 'Otras en espera', clase: 'bg-gray-100 text-gray-800', tarjetas: tarjetas.filter((t) => !t.cotizada) },
            ]
          : [{ titulo: null, tarjetas }];
    return (
        <section id={id} aria-labelledby={`${id}-titulo`} className="scroll-mt-20 rounded-2xl border border-gray-200 bg-white p-4">
            <header className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 id={`${id}-titulo`} className="flex items-center gap-2 text-base font-semibold text-gray-800">
                        {sector.icono}
                        {sector.titulo} <span className="font-normal text-gray-500">({tarjetas.length})</span>
                    </h2>
                    <p className="text-xs text-gray-500">{sector.ayuda}</p>
                </div>
                {sector.clave === 'entregados' && (
                    <div className="flex items-center gap-3">
                        <Link
                            href={route('panel.ordenes.index', {
                                estado: 'entregado',
                            })}
                            className="text-sm font-medium text-brand-600 hover:underline"
                        >
                            Historial de entregas
                        </Link>
                        <button
                            type="button"
                            onClick={() => setAbierto(!abierto)}
                            aria-expanded={abierto}
                            className="text-sm font-medium text-gray-700 underline"
                        >
                            {abierto ? 'Ocultar' : 'Mostrar'}
                        </button>
                    </div>
                )}
            </header>
            {abierto &&
                (tarjetas.length === 0 ? (
                    <p className="mt-3 rounded-xl border border-dashed border-gray-300 px-4 py-5 text-center text-sm text-gray-500">
                        {sector.clave === 'disponibles' ? 'No hay equipos para trabajar con este filtro.' : 'Nada por acá.'}
                    </p>
                ) : (
                    grupos.map((g) => (
                        <div key={g.titulo ?? 'todas'} className="mt-3">
                            {g.titulo && (
                                <h3 className={`mb-2 rounded-lg px-3 py-1.5 text-sm font-bold ${g.clase}`}>
                                    {g.titulo} <span className="font-normal">({g.tarjetas.length})</span>
                                </h3>
                            )}
                            {g.tarjetas.length === 0 ? (
                                <p className="px-1 text-sm text-gray-500">Ninguna.</p>
                            ) : (
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                                    {g.tarjetas.map((t) => (
                                        <TarjetaOrden key={t.id} t={t} puedeTomar={puedeTomar} />
                                    ))}
                                </div>
                            )}
                        </div>
                    ))
                ))}
        </section>
    );
}
