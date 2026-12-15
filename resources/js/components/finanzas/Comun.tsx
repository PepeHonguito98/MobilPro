/**
 * Piezas comunes de Finanzas y Contabilidad (etapa 19): pestañas entre los módulos (solo
 * las que el usuario puede ver), selector de período, aviso de que son informes de gestión,
 * paginación, importe con signo y el modal que pide un motivo antes de anular o revertir.
 */
import { Link, router, useForm } from '@inertiajs/react';
import { BarChart3, BookOpen, Calculator, CalendarClock, FileCheck2, FlaskConical, LineChart, Percent, PieChart, Receipt, Rocket, Scale, TrendingUp, Users, Wallet, WalletCards } from 'lucide-react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { fechaIso } from '@/lib/fecha';
import { botonPeligro, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { areaClase } from '@/components/ordenes/comun';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

/**
 * Secciones de cada opción del menú lateral. `capacidad` es la de la página. Una sección vive en el primer menú que el
 * usuario puede ver: Informes y Situación están en «Análisis e informes» y «Rendimiento», y quien no tiene esos menús las
 * encuentra en «Cuentas». Es solo navegación: cada ruta se controla en el servidor.
 */
const INFORMES = { ruta: 'panel.finanzas.informes', texto: 'Informes', icono: PieChart, capacidad: 'finanzas.ver' } as const;
const SITUACION = { ruta: 'panel.finanzas.rentabilidad', texto: 'Situación', icono: LineChart, capacidad: 'finanzas.costos' } as const;
const SECCIONES = [
    {
        menu: 'Análisis e informes',
        capacidad: 'analisis.ver',
        pestanas: [{ ruta: 'panel.analisis', texto: 'Análisis', icono: BarChart3, capacidad: 'analisis.ver' }, INFORMES],
    },
    {
        menu: 'Rendimiento',
        capacidad: 'analisis.ver',
        pestanas: [{ ruta: 'panel.rendimiento', texto: 'Rendimiento', icono: TrendingUp, capacidad: 'analisis.ver' }, SITUACION],
    },
    {
        menu: 'Por pagar',
        capacidad: 'finanzas.ver',
        pestanas: [
            { ruta: 'panel.finanzas.por_pagar', texto: 'Pagos', icono: CalendarClock, capacidad: 'finanzas.ver' },
            { ruta: 'panel.finanzas.nomina', texto: 'Personal', icono: Users, capacidad: 'finanzas.costos' },
            { ruta: 'panel.finanzas.gastos', texto: 'Gastos', icono: Receipt, capacidad: 'finanzas.ver' },
            { ruta: 'panel.finanzas.costos', texto: 'Costos y márgenes', icono: Calculator, capacidad: 'finanzas.ver' },
        ],
    },
    {
        menu: 'Cuentas',
        capacidad: 'finanzas.ver',
        pestanas: [
            { ruta: 'panel.finanzas.cuentas', texto: 'Cuentas', icono: WalletCards, capacidad: 'finanzas.ver' },
            { ruta: 'panel.finanzas.caja', texto: 'Caja', icono: Wallet, capacidad: 'finanzas.ver' },
            { ruta: 'panel.finanzas.conciliacion', texto: 'Conciliación', icono: FileCheck2, capacidad: 'tesoreria.conciliar' },
            { ruta: 'panel.contabilidad', texto: 'Contabilidad', icono: BookOpen, capacidad: 'contabilidad.ver' },
            { ruta: 'panel.finanzas.balances', texto: 'Balances', icono: Scale, capacidad: 'contabilidad.ver' },
            { ruta: 'panel.finanzas.apertura', texto: 'Puesta en marcha', icono: Rocket, capacidad: 'contabilidad.administrar' },
            { ruta: 'panel.finanzas.impuestos', texto: 'Impuestos', icono: Percent, capacidad: 'finanzas.ver' },
            INFORMES,
            SITUACION,
        ],
    },
] as const;
type RutaSeccion = (typeof SECCIONES)[number]['pestanas'][number]['ruta'];

/** Pestañas del menú al que pertenece la página. Sin `actual` (Proveedores, que tiene su propio menú), las de Cuentas. */
export function PestanasFinanzas({ actual }: { actual?: RutaSeccion }) {
    const puede = usePuede();
    const visibles = SECCIONES.filter((s) => puede(s.capacidad));
    const seccion = visibles.find((s) => (actual ? s.pestanas.some((p) => p.ruta === actual) : s.menu === 'Cuentas'));
    if (!seccion) {
        return null;
    }
    const enOtroMenu = (ruta: RutaSeccion) => visibles.find((s) => s.pestanas.some((p) => p.ruta === ruta)) !== seccion;
    const pestanas = seccion.pestanas.filter((p) => puede(p.capacidad) && !enOtroMenu(p.ruta));
    if (pestanas.length < 2) {
        return null;
    }
    return (
        <nav aria-label={`Secciones de ${seccion.menu}`} className="-mx-1 mb-4 overflow-x-auto px-1">
            <ul className="inline-flex min-w-max gap-1 rounded-xl border border-gray-200 bg-white p-1">
                {pestanas.map((p) => (
                    <li key={p.ruta}>
                        <Link
                            href={route(p.ruta)}
                            aria-current={p.ruta === actual ? 'page' : undefined}
                            className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap ${
                                p.ruta === actual ? 'bg-brand-50 text-brand-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-800'
                            }`}
                        >
                            <p.icono className="size-4" aria-hidden />
                            {p.texto}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

/** Atajos de período y fechas desde/hasta; aplica con la ruta y los filtros actuales. */
export function SelectorPeriodo({
    ruta,
    filtros,
    children,
}: {
    ruta: string;
    filtros: Record<string, string> & { desde: string; hasta: string };
    children?: ReactNode;
}) {
    const aplicar = (c: Record<string, string>) => router.get(route(ruta), { ...filtros, ...c }, { preserveScroll: true, replace: true });
    const hoy = new Date();
    const atajos: [string, Date, Date][] = [
        ['Hoy', hoy, hoy],
        ['Este mes', new Date(hoy.getFullYear(), hoy.getMonth(), 1), hoy],
        ['Mes anterior', new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1), new Date(hoy.getFullYear(), hoy.getMonth(), 0)],
        ['Este año', new Date(hoy.getFullYear(), 0, 1), hoy],
    ];
    return (
        <div className="mb-4 flex flex-col gap-3 rounded-2xl border border-gray-200 bg-white p-4 lg:flex-row lg:items-end lg:justify-between">
            <div className="flex flex-wrap gap-2">
                {atajos.map(([t, d, h]) => {
                    const activo = filtros.desde === fechaIso(d) && filtros.hasta === fechaIso(h);
                    return (
                        <button
                            key={t}
                            type="button"
                            onClick={() => aplicar({ desde: fechaIso(d), hasta: fechaIso(h) })}
                            aria-pressed={activo}
                            className={`rounded-full border px-3 py-1 text-sm ${
                                activo ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'
                            }`}
                        >
                            {t}
                        </button>
                    );
                })}
            </div>
            <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-end">
                <label className="text-xs text-gray-600">
                    Desde
                    <input
                        type="date"
                        value={filtros.desde}
                        max={filtros.hasta}
                        onChange={(e) => e.target.value && aplicar({ desde: e.target.value })}
                        className={inputClase}
                    />
                </label>
                <label className="text-xs text-gray-600">
                    Hasta
                    <input
                        type="date"
                        value={filtros.hasta}
                        min={filtros.desde}
                        onChange={(e) => e.target.value && aplicar({ hasta: e.target.value })}
                        className={inputClase}
                    />
                </label>
                {children}
            </div>
        </div>
    );
}

/** Etapa 19G: aclaración permanente en los módulos contables. */
export function AvisoGestion() {
    return (
        <p className="mb-4 rounded-xl border border-gray-200 bg-gray-50 px-4 py-2 text-xs text-gray-600" role="note">
            Información de <strong>gestión interna</strong>: ayuda a ordenar el negocio, pero no es un sistema contable certificado, no reemplaza a tu
            contador ni aplica criterios fiscales (IVA, ingresos brutos, ganancias, facturación electrónica).
        </p>
    );
}

export function AvisoDemo({ demo }: { demo: boolean }) {
    if (!demo) return null;
    return (
        <p className="mb-3 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900" role="note">
            <FlaskConical className="size-4" aria-hidden /> Datos de la base de demostración, no del negocio real.
        </p>
    );
}

/** Importe con signo: verde si entra (o suma), rojo si sale (o resta). */
export function Importe({ valor, signo, fuerte = false }: { valor: string; signo?: 1 | -1; fuerte?: boolean }) {
    const s = signo ?? (Number(valor) < 0 ? -1 : 1);
    const abs = Math.abs(Number(valor)).toFixed(2);
    return (
        <span className={`tabular-nums ${fuerte ? 'font-semibold' : ''} ${s < 0 ? 'text-red-700' : 'text-emerald-700'}`}>
            {s < 0 ? '−' : '+'}
            {moneda(abs)}
        </span>
    );
}

export function Paginacion<T>({ datos, onPagina }: { datos: Paginado<T>; onPagina: (p: number) => void }) {
    if (datos.last_page <= 1) return null;
    return (
        <div className="flex items-center justify-between border-t border-gray-200 px-4 py-3 text-sm">
            <button type="button" disabled={datos.current_page <= 1} onClick={() => onPagina(datos.current_page - 1)} className={botonSecundario}>
                Anterior
            </button>
            <span className="text-gray-600">
                Página {datos.current_page} de {datos.last_page}
            </span>
            <button
                type="button"
                disabled={datos.current_page >= datos.last_page}
                onClick={() => onPagina(datos.current_page + 1)}
                className={botonSecundario}
            >
                Siguiente
            </button>
        </div>
    );
}

/** Pide un motivo y envía (anular, revertir). Nada se borra: queda la reversión. */
export function ModalMotivo({
    abierto,
    titulo,
    url,
    texto,
    boton,
    minimo = 5,
    onClose,
}: {
    abierto: boolean;
    titulo: string;
    url: string;
    texto: ReactNode;
    boton: string;
    minimo?: number;
    onClose: () => void;
}) {
    const form = useForm({ motivo: '' });
    const enviar = () =>
        form.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onClose();
            },
        });
    return (
        <Modal abierto={abierto} titulo={titulo} onClose={onClose}>
            <div className="space-y-4 text-sm text-gray-700">
                <div>{texto}</div>
                <Campo label="Motivo" error={form.errors.motivo}>
                    <textarea value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} rows={3} className={areaClase} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={enviar}
                        disabled={form.processing || form.data.motivo.trim().length < minimo}
                        className={botonPeligro}
                    >
                        {form.processing ? 'Procesando…' : boton}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Opciones de un select con una primera opción vacía. */
export function Opciones({ opciones, vacia }: { opciones: { valor: string; texto: string }[]; vacia?: string }) {
    return (
        <>
            {vacia !== undefined && <option value="">{vacia}</option>}
            {opciones.map((o) => (
                <option key={o.valor} value={o.valor}>
                    {o.texto}
                </option>
            ))}
        </>
    );
}
