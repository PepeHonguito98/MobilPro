/**
 * MODO AVATAR (exclusivo del Programador): interruptor, indicador permanente y acceso desde las
 * fichas. Todo lo extraordinario va en azul neón; apagado, nada de esto aparece.
 */
import { Link, useForm, usePage } from '@inertiajs/react';
import { Zap } from 'lucide-react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import type { Intervencion } from '@/types/avatar';

export const NEON = 'border border-cyan-400 bg-slate-950 text-cyan-300 shadow-[0_0_10px_rgba(34,211,238,0.55)]';

export const botonNeon = `inline-flex h-10 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold hover:bg-slate-900 disabled:opacity-50 ${NEON}`;

/** En la barra superior, mientras está encendido. */
export function IndicadorAvatar() {
    const { avatar } = usePage().props;
    if (!avatar?.encendido) return null;
    return avatar.activo ? (
        <Link
            href={route('panel.avatar.index')}
            title="MODO AVATAR encendido: papelera e historial"
            className={`rounded-full px-2.5 py-1 text-xs font-bold ${NEON}`}
        >
            AVATAR
        </Link>
    ) : (
        <span title="Falta actualizar la base de este entorno" className="rounded-full bg-gray-200 px-2.5 py-1 text-xs font-bold text-gray-600">
            AVATAR no disponible
        </span>
    );
}

/** Línea fina en el borde superior de toda la pantalla. */
export function BordeAvatar() {
    if (!usePage().props.avatar?.activo) return null;
    return (
        <div
            aria-hidden
            className="pointer-events-none fixed inset-x-0 top-0 z-[61] h-0.5 bg-cyan-400 shadow-[0_0_12px_2px_rgba(34,211,238,0.8)] print:hidden"
        />
    );
}

/** En la ficha de una orden o una venta. */
export function BotonAvatar({ modulo, id }: { modulo: 'orden' | 'venta'; id: number }) {
    if (!usePage().props.avatar?.activo) return null;
    return (
        <div className="mb-4 flex justify-end print:hidden">
            <Link href={route('panel.avatar.show', [modulo, id])} className={botonNeon}>
                <Zap className="size-4" aria-hidden />
                Intervenir con MODO AVATAR
            </Link>
        </div>
    );
}

export function PanelNeon({ titulo, children }: { titulo: string; children: ReactNode }) {
    return (
        <section className="rounded-2xl border border-cyan-400/60 bg-white p-5 shadow-[0_0_10px_rgba(34,211,238,0.2)]">
            <h3 className="mb-3 font-semibold text-gray-800">{titulo}</h3>
            {children}
        </section>
    );
}

/** Preferencias → MODO AVATAR. */
export function InterruptorAvatar() {
    const { avatar } = usePage().props;
    const { put, processing, transform } = useForm({ activo: false });
    const cambiar = () => {
        transform(() => ({ activo: !avatar.encendido }));
        put(route('panel.preferencias.avatar'), { preserveScroll: true });
    };
    return (
        <div className="space-y-3 text-sm text-gray-700">
            <button
                type="button"
                role="switch"
                aria-checked={avatar.encendido}
                disabled={processing}
                onClick={cambiar}
                className={`flex w-full items-center justify-between gap-4 rounded-xl p-4 text-left font-bold ${
                    avatar.encendido ? NEON : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                }`}
            >
                <span className="flex items-center gap-2">
                    <Zap className="size-5" aria-hidden />
                    {avatar.encendido ? 'MODO AVATAR ENCENDIDO' : 'ACTIVAR MODO AVATAR'}
                </span>
                <span>{avatar.encendido ? 'Apagar' : 'Encender'}</span>
            </button>
            <p>
                Permite intervenir cualquier orden o venta, también las cerradas. Cada cambio pide un motivo y queda en el historial. Lo eliminado va a una
                papelera, y ningún movimiento de dinero se revierte sin tu confirmación.
            </p>
            {avatar.encendido && !avatar.activo && (
                <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
                    Está encendido, pero la base de este entorno todavía no tiene su actualización: las herramientas no aparecen.
                </p>
            )}
        </div>
    );
}

/** Qué se hizo, en qué registro, quién y por qué. */
export function FilaIntervencion({ x, conRegistro = true }: { x: Intervencion; conRegistro?: boolean }) {
    return (
        <>
            <p>
                {conRegistro && (
                    <>
                        <Link href={x.modulo === 'gasto' ? route('panel.finanzas.gastos') : x.modulo === 'caja' ? route('panel.finanzas.caja') : x.modulo === 'cuenta' ? route('panel.finanzas.cuentas') : route('panel.avatar.show', [x.modulo, x.modulo_id])} className="font-mono font-semibold text-brand-700 hover:underline">
                            {x.referencia}
                        </Link>{' '}
                    </>
                )}
                <strong>{x.operacion}</strong>
                {x.campo && <> · {x.campo}</>}
                {(x.anterior !== null || x.nuevo !== null) && (
                    <>
                        : <span className="text-gray-500 line-through">{x.anterior ?? 'vacío'}</span> → <span>{x.nuevo ?? 'vacío'}</span>
                    </>
                )}
            </p>
            <p className="text-xs text-gray-500">
                N.º {x.id}
                {x.recupera_id && ` (deshace la N.º ${x.recupera_id})`} · {x.fecha} · {x.usuario} · {{ demo: 'DEMO', prueba: 'PRUEBA' }[x.entorno as string] ?? 'PRODUCCIÓN'} · MODO
                AVATAR · Motivo: {x.motivo}
            </p>
        </>
    );
}
