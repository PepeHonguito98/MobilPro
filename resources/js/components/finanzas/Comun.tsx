/**
 * Piezas comunes de Finanzas y Contabilidad (etapa 19): pestañas entre los módulos (solo
 * las que el usuario puede ver), selector de período, aviso de que son informes de gestión,
 * paginación, importe con signo y el modal que pide un motivo antes de anular o revertir.
 */
import { Link, router, useForm } from '@inertiajs/react';
import { BookOpen, Calculator, CalendarClock, FileCheck2, FlaskConical, Landmark, Percent, PieChart, Receipt, Rocket, Scale, TrendingUp, Users, Wallet, WalletCards } from 'lucide-react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { fechaIso } from '@/lib/fecha';
import { botonPeligro, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { areaClase } from '@/components/ordenes/comun';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

/** Secciones agrupadas como el menú lateral: «Cuentas» (dinero, proveedores y contabilidad) y «Gastos» (gastos y costos). */
const PESTANAS = [
    { ruta: 'panel.finanzas.cuentas', texto: 'Cuentas', icono: WalletCards, capacidad: 'finanzas.ver', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.caja', texto: 'Caja', icono: Wallet, capacidad: 'finanzas.ver', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.proveedores', texto: 'Proveedores', icono: Landmark, capacidad: 'finanzas.ver', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.por_pagar', texto: 'Por pagar', icono: CalendarClock, capacidad: 'finanzas.ver', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.conciliacion', texto: 'Conciliación', icono: FileCheck2, capacidad: 'tesoreria.conciliar', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.informes', texto: 'Informes', icono: PieChart, capacidad: 'finanzas.ver', grupo: 'Cuentas' },
    { ruta: 'panel.contabilidad', texto: 'Contabilidad', icono: BookOpen, capacidad: 'contabilidad.ver', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.balances', texto: 'Balances', icono: Scale, capacidad: 'contabilidad.ver', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.apertura', texto: 'Puesta en marcha', icono: Rocket, capacidad: 'contabilidad.administrar', grupo: 'Cuentas' },
    { ruta: 'panel.finanzas.gastos', texto: 'Gastos', icono: Receipt, capacidad: 'finanzas.ver', grupo: 'Gastos' },
    { ruta: 'panel.finanzas.costos', texto: 'Costos y márgenes', icono: Calculator, capacidad: 'finanzas.ver', grupo: 'Gastos' },
    { ruta: 'panel.finanzas.rentabilidad', texto: 'Situación', icono: TrendingUp, capacidad: 'finanzas.costos', grupo: 'Gastos' },
    { ruta: 'panel.finanzas.nomina', texto: 'Personal', icono: Users, capacidad: 'finanzas.costos', grupo: 'Gastos' },
    { ruta: 'panel.finanzas.impuestos', texto: 'Impuestos', icono: Percent, capacidad: 'finanzas.ver', grupo: 'Gastos' },
] as const;

export function PestanasFinanzas({ actual }: { actual: (typeof PESTANAS)[number]['ruta'] }) {
    const puede = usePuede();
    const grupos = (['Cuentas', 'Gastos'] as const)
        .map((grupo) => ({ grupo, pestanas: PESTANAS.filter((p) => p.grupo === grupo && puede(p.capacidad)) }))
        .filter((g) => g.pestanas.length > 0);
    return (
        <nav aria-label="Secciones de finanzas" className="-mx-1 mb-4 space-y-1 overflow-x-auto px-1">
            {grupos.map(({ grupo, pestanas }) => (
                <div key={grupo} className="flex min-w-max items-center gap-2">
                    <span className="w-16 shrink-0 text-xs font-semibold tracking-wide text-gray-500 uppercase">{grupo}</span>
                    <ul className="flex gap-1 rounded-xl border border-gray-200 bg-white p-1">
                        {pestanas.map((p) => {
                            const Icono = p.icono;
                            const activa = p.ruta === actual;
                            return (
                                <li key={p.ruta}>
                                    <Link
                                        href={route(p.ruta)}
                                        aria-current={activa ? 'page' : undefined}
                                        className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap ${
                                            activa ? 'bg-brand-50 text-brand-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-800'
                                        }`}
                                    >
                                        <Icono className="size-4" aria-hidden />
                                        {p.texto}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            ))}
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
