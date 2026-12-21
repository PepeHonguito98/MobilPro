/**
 * P01c — Flujo operativo del taller en la ficha, en tres pasos cortos:
 *
 * 1. «Diagnóstico y precio»: un texto (diagnóstico / trabajo a realizar) y un importe. El texto es
 *    también la descripción del presupuesto: no se escribe dos veces. Procedimiento, repuestos,
 *    mediciones y causas siguen disponibles en «Datos completos» (opcionales).
 * 2. Aprobación del cliente: «REPARACIÓN APROBADA» (bloqueada sin precio: lleva al precio),
 *    «Presupuesto pendiente de aprobación» o «CLIENTE ACEPTÓ EL PRESUPUESTO». Un solo botón.
 * 3. «ORDEN LISTA»: repuestos del inventario, trabajo realizado, resultado (OK / No reparado) y
 *    control de calidad opcional. OK deja la orden «Lista para retirar»; la entrega va aparte.
 *
 * Las reglas las valida el servidor (TrabajoTecnico); si falta algo, devuelve la lista completa
 * y components/Requisitos.tsx lleva a cada solución sin perder lo cargado.
 */
import { router, useForm } from '@inertiajs/react';
import { CheckCircle2, Lock, Minus, PackageCheck, Pencil, Plus, ShieldCheck, Trash2, Undo2, XCircle } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import AvisoMargen, { margenAlEscribir } from '@/components/finanzas/AvisoMargen';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import { ErroresForm, Tarjeta } from '@/components/ordenes/comun';
import { ESTADOS_REPUESTOS } from '@/components/ordenes/Taller';
import MensajeCliente, { mensajeDeReferencia } from '@/components/ordenes/MensajeCliente';
import { irAAncla, sinRequisitos } from '@/components/Requisitos';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import { centavos, importeDesdeEntrada } from '@/types/operaciones';
import type { OrdenDetalle, TrabajoTecnicoOrden } from '@/types/operaciones';

const ABIERTAS = ['borrador', 'enviada', 'pendiente'];
const TERMINADA = ['listo_para_retirar', 'sin_reparacion', 'entregado', 'cancelado', 'abandonada'];

/** «85000.00» → «85000» (lo que se escribe); «85000.50» → «85000,50». */
function paraEscribir(importe: string | null | undefined): string {
    if (!importe) return '';
    const [entero, dec = '00'] = importe.split('.');
    return dec === '00' ? entero : `${entero},${dec}`;
}

function cotizacionesDe(orden: OrdenDetalle) {
    const vigentes = orden.cotizaciones.filter((c) => c.estado !== 'reemplazada');
    const ultima = (lista: typeof vigentes) => [...lista].sort((a, b) => b.id - a.id)[0] ?? null;
    return {
        abierta: ultima(vigentes.filter((c) => ABIERTAS.includes(c.estado))),
        aprobada: ultima(vigentes.filter((c) => c.estado === 'aprobada')),
        rechazada: ultima(vigentes.filter((c) => c.estado === 'rechazada')),
    };
}

/* ------------------------------------------------------------------ */
/* 1. Diagnóstico y precio                                              */
/* ------------------------------------------------------------------ */

export function DiagnosticoPrecio({ orden, p01 }: { orden: OrdenDetalle; p01: TrabajoTecnicoOrden }) {
    const puede = usePuede();
    const trabaja = puede('ordenes.trabajar');
    const cotiza = puede('cotizaciones.crear') && puede('ordenes.importes');
    const ultimo = [...orden.diagnosticos].sort((a, b) => b.id - a.id)[0] ?? null;
    const { abierta, aprobada } = cotizacionesDe(orden);
    const precioActual = abierta?.total ?? aprobada?.total ?? p01.precio_fijo ?? null;
    const confirmable = trabaja && !p01.equipo_verificado && !p01.modelo_a_confirmar;
    const cerrada = TERMINADA.includes(orden.estado);

    const { data, setData, post, processing, errors, transform, isDirty } = useForm(`diagnostico-precio-${orden.id}`, {
        // P01d: con «Otro», lo detallado en la recepción ya es el trabajo: no se vuelve a escribir.
        diagnostico: ultimo?.diagnostico ?? p01.trabajo_detallado ?? '',
        precio: paraEscribir(precioActual),
        confirmar_equipo: confirmable,
    });
    transform((d) => ({ ...d, precio: cotiza ? d.precio : '', confirmar_equipo: confirmable && d.confirmar_equipo }));
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.diagnostico-precio', orden.id), { preserveScroll: true });
    };
    const err = sinRequisitos(errors as Record<string, string | undefined>);

    if (!trabaja && !cotiza) return null;
    return (
        <Tarjeta id="diagnostico-precio" titulo="Diagnóstico y precio">
            {cerrada ? (
                <div className="space-y-1 text-sm">
                    <p className="whitespace-pre-line text-gray-800">{ultimo?.diagnostico ?? 'Sin diagnóstico.'}</p>
                    {precioActual && <p className="font-semibold text-gray-900">{moneda(precioActual)}</p>}
                    {(orden.mensajes_cliente?.length ?? 0) > 0 && (
                        <MensajeCliente orden={orden} precio={precioActual} trabajo={ultimo?.diagnostico ?? ''} puedePreparar={false} />
                    )}
                </div>
            ) : (
                <>
                    <form onSubmit={enviar} className="space-y-3">
                        <label className="block">
                            <span className="mb-1 block text-sm font-medium text-gray-700">Diagnóstico / trabajo a realizar</span>
                            <textarea
                                value={data.diagnostico}
                                onChange={(e) => setData('diagnostico', e.target.value)}
                                rows={3}
                                maxLength={5000}
                                readOnly={!trabaja}
                                placeholder="Ej.: módulo roto, se cambia el módulo completo"
                                className={`${inputClase} h-auto py-2 text-base`}
                            />
                            <span className="mt-1 block text-xs text-gray-500">Es también lo que ve el cliente en el presupuesto.</span>
                        </label>
                        {cotiza && (
                            <label className="block">
                                <span className="mb-1 block text-sm font-medium text-gray-700">Precio</span>
                                <span className="flex items-center gap-2">
                                    <span className="text-lg text-gray-500">$</span>
                                    <input
                                        value={data.precio}
                                        onChange={(e) => setData('precio', e.target.value.replace(/[^\d.,]/g, ''))}
                                        inputMode="decimal"
                                        placeholder="0"
                                        className={`${inputClase} h-12 max-w-48 text-lg font-semibold`}
                                    />
                                </span>
                                <span className="mt-1 block text-xs text-gray-500">
                                    {precioActual ? 'Si lo cambiás, el cliente lo vuelve a aprobar.' : 'Vacío: sigue a cotizar.'}
                                </span>
                            </label>
                        )}
                        {cotiza && <AvisoMargen margen={margenAlEscribir(centavos(importeDesdeEntrada(importeNumerico(data.precio)) ?? '0'), orden.margen)} />}
                        {confirmable && (
                            <label className="flex items-start gap-2 text-sm text-gray-700">
                                <input
                                    type="checkbox"
                                    checked={data.confirmar_equipo}
                                    onChange={(e) => setData('confirmar_equipo', e.target.checked)}
                                    className="mt-0.5 size-5"
                                />
                                Confirmo que el equipo es {orden.equipo}
                            </label>
                        )}
                        <ErroresForm errores={err} />
                        <div className="flex flex-wrap items-center gap-3">
                            <button type="submit" disabled={processing || !isDirty} className={`${botonPrimario} h-12 px-6 text-base`}>
                                {processing ? 'Guardando…' : 'Guardar'}
                            </button>
                            <button type="button" onClick={() => irAAncla('diagnostico')} className="text-sm font-medium text-brand-600 underline">
                                Procedimiento, mediciones y más (opcional)
                            </button>
                        </div>
                    </form>
                    {/* P01 v3: mensaje estructurado para el cliente, armado con lo de arriba. */}
                    <MensajeCliente orden={orden} precio={precioActual} trabajo={data.diagnostico} puedePreparar sinGuardar={isDirty} />
                </>
            )}
        </Tarjeta>
    );
}

/* ------------------------------------------------------------------ */
/* 2. Aprobación del cliente                                            */
/* ------------------------------------------------------------------ */

export function Autorizacion({ orden, p01 }: { orden: OrdenDetalle; p01: TrabajoTecnicoOrden }) {
    const puede = usePuede();
    const aprueba = puede('cotizaciones.aprobar');
    const verImportes = puede('ordenes.importes');
    const { abierta, aprobada, rechazada } = cotizacionesDe(orden);
    // P01d: después de un rechazo, el precio de la recepción ya no vale como aceptación.
    const precio = abierta?.total ?? (rechazada ? null : p01.precio_fijo) ?? null;
    const { data, setData, post, processing } = useForm({ medio: 'presencial' });
    const aprobar = () => post(route('panel.ordenes.aprobar', orden.id), { preserveScroll: true });
    const rechazo = useForm({ decision: 'rechazada', fecha: '', medio: 'presencial' });
    const rechazar = () => {
        if (!abierta) return;
        const ahora = new Date();
        const dos = (n: number) => String(n).padStart(2, '0');
        rechazo.transform((d) => ({
            ...d,
            medio: data.medio,
            fecha: `${ahora.getFullYear()}-${dos(ahora.getMonth() + 1)}-${dos(ahora.getDate())}T${dos(ahora.getHours())}:${dos(ahora.getMinutes())}`,
        }));
        rechazo.post(route('panel.ordenes.cotizaciones.decidir', [orden.id, abierta.id]), { preserveScroll: true });
    };

    // P01d: con precio, la orden ya está aceptada. No hay botón ni segunda autorización:
    // solo una línea que lo confirma (la tarjeta aparece únicamente cuando hay que decidir).
    if (aprobada && !abierta) {
        const a = aprobada.autorizacion;
        return (
            <div id="autorizacion" className="flex scroll-mt-28 items-start gap-3 rounded-xl bg-emerald-50 p-3 text-emerald-900">
                <ShieldCheck className="mt-0.5 size-5 shrink-0" aria-hidden />
                <div>
                    <p className="text-sm font-bold">CLIENTE ACEPTÓ EL PRESUPUESTO</p>
                    <p className="text-xs">
                        {verImportes && (a?.importe ?? aprobada.total) ? `${moneda(a?.importe ?? aprobada.total ?? '0')} · ` : ''}
                        {a ? `${a.usuario ?? 'Sistema'} · ${a.fecha} · ${a.medio}` : aprobada.fecha}
                    </p>
                </div>
            </div>
        );
    }
    if (p01.autorizada && !abierta) {
        return (
            <div id="autorizacion" className="flex scroll-mt-28 items-start gap-3 rounded-xl bg-emerald-50 p-3 text-emerald-900">
                <ShieldCheck className="mt-0.5 size-5 shrink-0" aria-hidden />
                <div>
                    <p className="text-sm font-bold">CLIENTE ACEPTÓ EL PRECIO</p>
                    <p className="text-xs">
                        {verImportes && p01.precio_fijo ? `${moneda(p01.precio_fijo)} · ` : ''}Informado al recibir el equipo: sigue la reparación.
                    </p>
                </div>
            </div>
        );
    }

    const pendiente = Boolean(abierta) || Boolean(precio);
    const contenido = (
        <div className="space-y-3">
            <p className={`text-sm font-semibold ${pendiente ? 'text-amber-800' : 'text-gray-700'}`}>
                {pendiente
                    ? `Presupuesto pendiente de aprobación${verImportes && precio ? `: ${moneda(precio)}` : ''}`
                    : rechazada
                      ? 'El cliente rechazó el presupuesto. Cargá un precio nuevo para volver a ofrecerlo.'
                      : 'Sin precio todavía.'}
            </p>
            {aprueba && !TERMINADA.includes(orden.estado) && (
                <div className="flex flex-wrap items-center gap-2">
                    {pendiente ? (
                        <>
                            <button
                                type="button"
                                onClick={aprobar}
                                disabled={processing}
                                className={`${botonPrimario} h-14 w-full justify-center text-base font-bold sm:w-auto sm:px-8`}
                            >
                                <CheckCircle2 className="size-5" aria-hidden /> {processing ? 'Registrando…' : 'REPARACIÓN APROBADA'}
                            </button>
                            <select
                                value={data.medio}
                                onChange={(e) => setData('medio', e.target.value)}
                                aria-label="Cómo respondió el cliente"
                                className={`${inputClase} h-11 w-auto`}
                            >
                                <option value="presencial">En persona</option>
                                <option value="whatsapp">WhatsApp</option>
                                <option value="telefono">Llamada</option>
                                <option value="email">Correo</option>
                                <option value="otro">Otro</option>
                            </select>
                            {abierta && (
                                <button
                                    type="button"
                                    onClick={rechazar}
                                    disabled={rechazo.processing}
                                    className={`${botonSecundario} h-11 text-red-700`}
                                >
                                    <XCircle className="size-4" aria-hidden /> El cliente no aceptó
                                </button>
                            )}
                        </>
                    ) : (
                        // Bloqueada sin precio: tocarla lleva directo al precio.
                        <button
                            type="button"
                            aria-disabled="true"
                            onClick={() => irAAncla('diagnostico-precio')}
                            className="inline-flex h-14 w-full items-center justify-center gap-2 rounded-lg border-2 border-dashed border-gray-300 bg-gray-50 px-8 text-base font-bold text-gray-500 sm:w-auto"
                        >
                            <Lock className="size-5" aria-hidden /> REPARACIÓN APROBADA
                            <span className="text-xs font-medium">· falta el precio</span>
                        </button>
                    )}
                </div>
            )}
        </div>
    );

    return (
        <Tarjeta id="autorizacion" titulo="Aprobación del cliente">
            {contenido}
        </Tarjeta>
    );
}

/* ------------------------------------------------------------------ */
/* 3. ORDEN LISTA                                                       */
/* ------------------------------------------------------------------ */

type Usado = { articulo_inventario_id: number; cantidad: number; nombre: string; stock: number | null; proveedor?: ProveedorElegido | null };
type RespuestaCC = { resultado: '' | 'verificado' | 'no_verificado' | 'no_corresponde'; observacion: string };
/** P01 v3: repuesto comprado afuera (no está en el inventario). */
type Externo = { clave: number; descripcion: string; costo: string; cantidad: number; proveedor?: ProveedorElegido | null };

/** «1.500,50» / «1500,5» / «1.500» / «1500.50» → «1500.50» (lo que espera el servidor). */
function importeNumerico(valor: string): string {
    const v = valor.trim().replace(/\s|\$/g, '');
    if (v === '') return '';
    if (v.includes(',')) return v.replace(/\./g, '').replace(',', '.');
    if (/^\d{1,3}(\.\d{3})+$/.test(v)) return v.replace(/\./g, '');
    return v;
}

/** ¿La orden ya se puede terminar? (si no, los repuestos se cargan desde «Repuestos utilizados»). */
export function seVeOrdenLista(orden: OrdenDetalle, p01: TrabajoTecnicoOrden): boolean {
    return !TERMINADA.includes(orden.estado) && (p01.puede_cerrar_ok || p01.puede_cerrar_no);
}

/** Repuestos elegidos, como los espera el servidor. */
function repuestosElegidos(d: { repuestos: Usado[]; externos: Externo[] }) {
    return {
        repuestos: d.repuestos.map((r) => ({
            articulo_inventario_id: r.articulo_inventario_id,
            cantidad: r.cantidad,
            proveedor_id: r.proveedor?.id ?? null,
        })),
        externos: d.externos.map((x) => ({
            descripcion: x.descripcion.trim(),
            costo: importeNumerico(x.costo),
            cantidad: x.cantidad,
            proveedor_id: x.proveedor?.id ?? null,
        })),
    };
}

export function OrdenLista({ orden, p01 }: { orden: OrdenDetalle; p01: TrabajoTecnicoOrden }) {
    const trabaja = usePuede()('ordenes.trabajar');
    const items = orden.control_calidad?.disponible ? orden.control_calidad.items : [];
    const confirmable = !p01.equipo_verificado && !p01.modelo_a_confirmar;
    // P01 v3: el trabajo realizado parte de lo informado al cliente (último enviado; si no, último preparado).
    const referencia = mensajeDeReferencia(orden);
    const [modificando, setModificando] = useState(false);
    const [guardando, setGuardando] = useState<'orden' | 'prueba' | null>(null);
    const [errorGuardar, setErrorGuardar] = useState<Record<string, string | undefined>>({});
    const { data, setData, post, processing, errors, setError, clearErrors, transform } = useForm(`orden-lista-${orden.id}`, {
        // OK siempre de entrada: si falta algo (p. ej. la aprobación), el servidor lo lista con su acceso.
        resultado: 'ok' as 'ok' | 'no_reparada',
        // P01d: el trabajo realizado parte de lo ya escrito (Otro detallado o el diagnóstico): no se escribe dos veces.
        trabajo: orden.reparacion?.trabajo || p01.trabajo_detallado || [...orden.diagnosticos].sort((a, b) => b.id - a.id)[0]?.diagnostico || '',
        observacion: '',
        repuestos: [] as Usado[],
        externos: [] as Externo[],
        control: {} as Record<string, RespuestaCC>,
        control_observaciones: '',
        confirmar_equipo: true,
        reparacion_mia: false,
    });
    transform((d) => ({
        ...d,
        ...repuestosElegidos(d),
        trabajo: referencia && !modificando ? referencia.contenido.trabajo : d.trabajo,
        mensaje_cliente_id: referencia?.id ?? null,
        control: Object.fromEntries(Object.entries(d.control).filter(([, r]) => r.resultado !== '')),
        confirmar_equipo: confirmable ? d.confirmar_equipo : true,
    }));
    // La tomó otro técnico: quien cierra firma el control de calidad y la reparación queda de ese técnico.
    const conControl = p01.cierre_con_control ?? null;
    if ((!trabaja && !conControl) || !seVeOrdenLista(orden, p01)) return null;

    const err = sinRequisitos(errors as Record<string, string | undefined>);
    const ok = data.resultado === 'ok';
    const firmaControl = conControl !== null && ok;
    const agregar = (p: { id: number; nombre: string; stock: number | null }) => {
        const ya = data.repuestos.find((r) => r.articulo_inventario_id === p.id);
        setData(
            'repuestos',
            ya
                ? data.repuestos.map((r) => (r.articulo_inventario_id === p.id ? { ...r, cantidad: r.cantidad + 1 } : r))
                : [...data.repuestos, { articulo_inventario_id: p.id, cantidad: 1, nombre: p.nombre, stock: p.stock }],
        );
    };
    const cantidad = (id: number, delta: number) =>
        setData(
            'repuestos',
            data.repuestos.map((r) => (r.articulo_inventario_id === id ? { ...r, cantidad: Math.max(1, Math.min(100, r.cantidad + delta)) } : r)),
        );
    // Complemento P01: proveedor opcional de un repuesto del inventario.
    const ponerProveedor = (id: number, proveedor: ProveedorElegido | null) =>
        setData(
            'repuestos',
            data.repuestos.map((r) => (r.articulo_inventario_id === id ? { ...r, proveedor } : r)),
        );
    const conProveedor = Boolean(p01.proveedor_repuesto);
    const ponerExterno = (clave: number, cambio: Partial<Externo>) =>
        setData(
            'externos',
            data.externos.map((x) => (x.clave === clave ? { ...x, ...cambio } : x)),
        );
    const agregarExterno = () => setData('externos', [...data.externos, { clave: Date.now(), descripcion: '', costo: '', cantidad: 1 }]);
    const modificado = Boolean(referencia) && modificando && data.trabajo.trim() !== referencia!.contenido.trabajo.trim();
    const poner = (item: string, cambio: Partial<RespuestaCC>) =>
        setData('control', { ...data.control, [item]: { ...{ resultado: '' as const, observacion: '' }, ...data.control[item], ...cambio } });
    const elegidos = data.repuestos.length + data.externos.length;
    const enPrueba = orden.repuestos.filter((r) => r.estado === 'prueba').length;
    // Los deja asignados a la orden sin terminarla. Al guardar salen de esta lista: terminar no los descuenta otra vez.
    const guardar = (modo: 'orden' | 'prueba') => {
        if (guardando || processing) return;
        router.post(
            route('panel.ordenes.repuestos.guardar', orden.id),
            { ...repuestosElegidos(data), prueba: modo === 'prueba' },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setGuardando(modo);
                    setErrorGuardar({});
                    clearErrors();
                },
                onSuccess: () => setData((d) => ({ ...d, repuestos: [], externos: [] })),
                onError: (e) => {
                    const deFila = (k: string) => k.startsWith('repuestos.') || k.startsWith('externos.');
                    const entradas = Object.entries(e);
                    setError(Object.fromEntries(entradas.filter(([k]) => deFila(k))) as Parameters<typeof setError>[0]);
                    setErrorGuardar(sinRequisitos(Object.fromEntries(entradas.filter(([k]) => !deFila(k)))));
                },
                onFinish: () => setGuardando(null),
            },
        );
    };
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (guardando) return;
        post(route(firmaControl ? 'panel.ordenes.cerrar_con_control' : 'panel.ordenes.cerrar', orden.id), { preserveScroll: true });
    };

    return (
        <Tarjeta id="orden-lista" titulo="ORDEN LISTA">
            <form onSubmit={enviar} className="space-y-5">
                {conControl && (
                    <div className="rounded-lg border border-sky-200 bg-sky-50 px-3 py-3 text-sm text-sky-900">
                        <p>
                            La tomó <strong>{conControl.tecnico ?? 'otro técnico'}</strong>. Para cerrarla como lista completá el control de calidad: es
                            tu firma. La reparación queda de {data.reparacion_mia ? 'vos' : (conControl.tecnico ?? 'ese técnico')}.
                        </p>
                        {conControl.puede_quedarsela && (
                            <label className="mt-2 flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={data.reparacion_mia}
                                    onChange={(e) => setData('reparacion_mia', e.target.checked)}
                                    className="size-4"
                                />
                                Me quedo con la reparación
                            </label>
                        )}
                        {errors.reparacion_mia && <p className="mt-1 text-xs text-red-600">{errors.reparacion_mia}</p>}
                    </div>
                )}

                {trabaja && (
                    <>
                        {/* A. Repuestos */}
                        <section data-campo="orden-lista-repuestos" className="scroll-mt-28">
                            <h4 className="mb-1 text-sm font-semibold text-gray-800">Repuestos usados</h4>
                            <p className="mb-2 text-xs text-gray-500">Guardalos para que queden asignados a la orden, o terminala y se guardan solos. Los del inventario se descuentan del stock en ese momento.</p>
                            {data.repuestos.length > 0 && (
                                <ul className="mb-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                                    {data.repuestos.map((r, i) => (
                                        <li key={r.articulo_inventario_id} className="flex flex-wrap items-center gap-2 px-3 py-2">
                                            <span className="min-w-0 flex-1 text-sm">
                                                <span className="block truncate font-medium text-gray-800">{r.nombre}</span>
                                                {r.stock !== null && (
                                                    <span className={`text-xs ${r.stock < r.cantidad ? 'font-semibold text-red-700' : 'text-gray-500'}`}>
                                                        Stock: {r.stock}
                                                    </span>
                                                )}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => cantidad(r.articulo_inventario_id, -1)}
                                                aria-label="Uno menos"
                                                className="flex size-10 items-center justify-center rounded-lg border border-gray-200"
                                            >
                                                <Minus className="size-4" aria-hidden />
                                            </button>
                                            <span className="w-6 text-center text-base font-semibold" aria-live="polite">
                                                {r.cantidad}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => cantidad(r.articulo_inventario_id, 1)}
                                                aria-label="Uno más"
                                                className="flex size-10 items-center justify-center rounded-lg border border-gray-200"
                                            >
                                                <Plus className="size-4" aria-hidden />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setData(
                                                        'repuestos',
                                                        data.repuestos.filter((x) => x.articulo_inventario_id !== r.articulo_inventario_id),
                                                    )
                                                }
                                                aria-label={`Quitar ${r.nombre}`}
                                                className="flex size-10 items-center justify-center rounded-lg text-red-600 hover:bg-red-50"
                                            >
                                                <Trash2 className="size-4" aria-hidden />
                                            </button>
                                            {conProveedor && (
                                                <div className="w-full sm:max-w-xs">
                                                    <SelectorProveedor
                                                        valor={r.proveedor ?? null}
                                                        onChange={(p) => ponerProveedor(r.articulo_inventario_id, p)}
                                                        error={err[`repuestos.${i}.proveedor_id`]}
                                                    />
                                                </div>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <BuscadorProducto
                                tipo="articulo"
                                placeholder="Buscar repuesto en el inventario…"
                                onElegir={(p) => agregar({ id: p.id, nombre: p.nombre, stock: p.stock ?? null })}
                            />
                            {/* P01 v3: repuestos comprados afuera: no tocan el stock, el costo queda en la orden. */}
                            {data.externos.length > 0 && (
                                <ul className="mt-2 space-y-2" aria-label="Repuestos que no están en el inventario">
                                    {data.externos.map((x, i) => (
                                        <li key={x.clave} className="rounded-lg border border-amber-200 bg-amber-50 p-2">
                                            <div className="mb-1 flex items-center justify-between gap-2">
                                                <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">
                                                    Fuera de inventario
                                                </span>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setData(
                                                            'externos',
                                                            data.externos.filter((y) => y.clave !== x.clave),
                                                        )
                                                    }
                                                    aria-label={`Quitar ${x.descripcion || 'repuesto'}`}
                                                    className="flex size-10 items-center justify-center rounded-lg text-red-600 hover:bg-red-50"
                                                >
                                                    <Trash2 className="size-4" aria-hidden />
                                                </button>
                                            </div>
                                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-[1fr_9rem_6rem]">
                                                <label className="col-span-2 block sm:col-span-1">
                                                    <span className="mb-0.5 block text-xs font-medium text-gray-700">Nombre</span>
                                                    <input
                                                        value={x.descripcion}
                                                        onChange={(e) => ponerExterno(x.clave, { descripcion: e.target.value })}
                                                        maxLength={150}
                                                        placeholder="Ej.: módulo comprado en otro proveedor"
                                                        className={inputClase}
                                                    />
                                                    {err[`externos.${i}.descripcion`] && (
                                                        <span className="mt-0.5 block text-xs text-red-700">{err[`externos.${i}.descripcion`]}</span>
                                                    )}
                                                </label>
                                                <label className="block">
                                                    <span className="mb-0.5 block text-xs font-medium text-gray-700">Costo unitario $</span>
                                                    <input
                                                        value={x.costo}
                                                        onChange={(e) => ponerExterno(x.clave, { costo: e.target.value.replace(/[^\d.,]/g, '') })}
                                                        inputMode="decimal"
                                                        placeholder="0"
                                                        className={inputClase}
                                                    />
                                                    {err[`externos.${i}.costo`] && (
                                                        <span className="mt-0.5 block text-xs text-red-700">{err[`externos.${i}.costo`]}</span>
                                                    )}
                                                </label>
                                                <label className="block">
                                                    <span className="mb-0.5 block text-xs font-medium text-gray-700">Cantidad</span>
                                                    <input
                                                        type="number"
                                                        min={1}
                                                        max={100}
                                                        value={x.cantidad}
                                                        onChange={(e) =>
                                                            ponerExterno(x.clave, { cantidad: Math.max(1, Math.min(100, Number(e.target.value) || 1)) })
                                                        }
                                                        className={inputClase}
                                                    />
                                                </label>
                                                {conProveedor && (
                                                    <div className="col-span-2 sm:col-span-3 sm:max-w-xs">
                                                        <SelectorProveedor
                                                            valor={x.proveedor ?? null}
                                                            onChange={(p) => ponerExterno(x.clave, { proveedor: p })}
                                                            error={err[`externos.${i}.proveedor_id`]}
                                                        />
                                                    </div>
                                                )}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <button type="button" onClick={agregarExterno} className="mt-2 text-sm font-medium text-brand-600 underline">
                                + Repuesto que no está en el inventario
                            </button>
                            {data.externos.length > 0 && (
                                <p className="mt-1 text-xs text-gray-500">No descuenta stock. El costo queda registrado en la orden.</p>
                            )}
                            {elegidos > 0 && ESTADOS_REPUESTOS.includes(orden.estado) && (
                                <div className="mt-3">
                                    <div className="flex flex-wrap gap-2">
                                        <button type="button" onClick={() => guardar('orden')} disabled={guardando !== null || processing} className={botonPrimario}>
                                            {guardando === 'orden' ? 'Guardando…' : 'Guardar en la orden'}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => guardar('prueba')}
                                            disabled={guardando !== null || processing}
                                            className={botonSecundario}
                                        >
                                            {guardando === 'prueba' ? 'Guardando…' : 'Guardar como prueba'}
                                        </button>
                                    </div>
                                    <p className="mt-1 text-xs text-gray-500">
                                        Todavía sin guardar. Como prueba no cuenta en el costo hasta que confirmes que funciona.
                                    </p>
                                    <ErroresForm errores={errorGuardar} />
                                </div>
                            )}
                            {enPrueba > 0 && (
                                <p className="mt-2 rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-900">
                                    {enPrueba === 1 ? 'Hay 1 repuesto en prueba' : `Hay ${enPrueba} repuestos en prueba`}: antes de terminar, confirmá en «Repuestos utilizados»
                                    si funciona o devolvelo al stock.
                                </p>
                            )}
                        </section>
                    </>
                )}

                {/* B. Trabajo realizado (P01 v3: el mismo texto que se informó al cliente, salvo que se modifique) */}
                <div data-campo="orden-lista-trabajo" className="scroll-mt-28">
                    <label htmlFor={`trabajo-realizado-${orden.id}`} className="mb-1 block text-sm font-semibold text-gray-800">
                        Trabajo realizado
                    </label>
                    {referencia && !modificando ? (
                        <>
                            <p
                                id={`trabajo-realizado-${orden.id}`}
                                className="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-base whitespace-pre-line text-gray-900"
                            >
                                {referencia.contenido.trabajo}
                            </p>
                            <div className="mt-1 flex flex-wrap items-center justify-between gap-2">
                                <span className="text-xs text-gray-600">
                                    {referencia.estado === 'enviado'
                                        ? `Mismo texto que se informó al cliente (enviado el ${referencia.enviado_at ?? referencia.fecha}).`
                                        : `Mismo texto del mensaje preparado para el cliente el ${referencia.fecha} (no figura como enviado).`}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setData('trabajo', referencia.contenido.trabajo);
                                        setModificando(true);
                                    }}
                                    className={botonSecundario}
                                >
                                    <Pencil className="size-4" aria-hidden /> Modificar
                                </button>
                            </div>
                        </>
                    ) : (
                        <>
                            <textarea
                                id={`trabajo-realizado-${orden.id}`}
                                value={data.trabajo}
                                onChange={(e) => setData('trabajo', e.target.value)}
                                rows={3}
                                maxLength={5000}
                                placeholder="Ej.: cambio de módulo, prueba de táctil y cámara"
                                className={`${inputClase} h-auto py-2 text-base`}
                            />
                            {referencia && (
                                <div className="mt-1 flex flex-wrap items-center justify-between gap-2">
                                    <span className={`text-xs ${modificado ? 'font-medium text-amber-900' : 'text-gray-600'}`}>
                                        {modificado
                                            ? 'Queda registrado que cambió respecto de lo informado.'
                                            : 'Si lo cambiás, queda registrado que cambió respecto de lo informado.'}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setModificando(false)}
                                        className="text-xs font-medium text-brand-600 underline"
                                    >
                                        <Undo2 className="mr-1 inline size-3.5" aria-hidden />
                                        Volver al texto informado
                                    </button>
                                </div>
                            )}
                        </>
                    )}
                </div>

                {/* C. Resultado */}
                <fieldset>
                    <legend className="mb-2 text-sm font-semibold text-gray-800">Resultado</legend>
                    <div className="grid grid-cols-2 gap-2">
                        <button
                            type="button"
                            onClick={() => setData('resultado', 'ok')}
                            aria-pressed={ok}
                            className={`flex h-14 items-center justify-center gap-2 rounded-xl border-2 text-base font-bold ${ok ? 'border-emerald-600 bg-emerald-50 text-emerald-800' : 'border-gray-200 text-gray-600'}`}
                        >
                            <CheckCircle2 className="size-5" aria-hidden /> OK
                        </button>
                        <button
                            type="button"
                            disabled={!p01.puede_cerrar_no || !trabaja}
                            onClick={() => setData('resultado', 'no_reparada')}
                            aria-pressed={!ok}
                            className={`flex h-14 items-center justify-center gap-2 rounded-xl border-2 text-base font-bold disabled:opacity-40 ${!ok ? 'border-red-600 bg-red-50 text-red-800' : 'border-gray-200 text-gray-600'}`}
                        >
                            <XCircle className="size-5" aria-hidden /> NO REPARADO
                        </button>
                    </div>
                    {!ok && (
                        <label data-campo="orden-lista-motivo" className="mt-3 block scroll-mt-28">
                            <span className="mb-1 block text-sm font-medium text-gray-700">Motivo (opcional: por qué no se reparó)</span>
                            <textarea
                                value={data.observacion}
                                onChange={(e) => setData('observacion', e.target.value)}
                                rows={2}
                                maxLength={2000}
                                className={`${inputClase} h-auto py-2 text-base`}
                            />
                        </label>
                    )}
                </fieldset>

                {ok && confirmable && (
                    <label data-campo="orden-lista-equipo" className="flex scroll-mt-28 items-start gap-2 text-sm text-gray-700">
                        <input
                            type="checkbox"
                            checked={data.confirmar_equipo}
                            onChange={(e) => setData('confirmar_equipo', e.target.checked)}
                            className="mt-0.5 size-5"
                        />
                        Confirmo que el equipo es {orden.equipo}
                    </label>
                )}

                {/* D. Control de calidad: opcional; obligatorio (es la firma) al cerrar la orden de otro técnico */}
                {ok && items.length > 0 && (
                    <details open={firmaControl || undefined} data-campo="orden-lista-control" className="scroll-mt-28 rounded-lg border border-gray-200">
                        <summary className="cursor-pointer px-3 py-3 text-sm font-semibold text-gray-800">
                            {firmaControl ? 'Control de calidad (obligatorio: es tu firma)' : 'Control de calidad (opcional)'}
                        </summary>
                        <div className="space-y-2 border-t border-gray-100 px-3 py-3">
                            <p className="text-xs text-gray-500">
                                {firmaControl ? 'Respondé al menos un punto. Queda registrado a tu nombre.' : 'Queda registrado si lo completás. No frena la orden.'}
                            </p>
                            <button
                                type="button"
                                onClick={() =>
                                    setData(
                                        'control',
                                        Object.fromEntries(
                                            items.map((i) => [
                                                i.item,
                                                { ...{ observacion: '' }, ...data.control[i.item], resultado: 'verificado' } as RespuestaCC,
                                            ]),
                                        ),
                                    )
                                }
                                className={botonSecundario}
                            >
                                <CheckCircle2 className="size-4" aria-hidden /> Marcar todo verificado
                            </button>
                            <ul className="divide-y divide-gray-100">
                                {items.map((i) => {
                                    const r = data.control[i.item]?.resultado ?? '';
                                    return (
                                        <li key={i.item} className="py-2">
                                            <p className="text-sm text-gray-800">{i.texto}</p>
                                            <div className="mt-1 flex flex-wrap gap-1.5">
                                                {(
                                                    [
                                                        ['verificado', 'Verificado'],
                                                        ['no_verificado', 'No verificado'],
                                                        ...(i.no_corresponde ? [['no_corresponde', 'No corresponde']] : []),
                                                    ] as [RespuestaCC['resultado'], string][]
                                                ).map(([v, t]) => (
                                                    <button
                                                        key={v}
                                                        type="button"
                                                        onClick={() => poner(i.item, { resultado: r === v ? '' : v })}
                                                        aria-pressed={r === v}
                                                        className={`rounded-full border px-3 py-1.5 text-xs font-medium ${r === v ? 'border-brand-500 bg-brand-500 text-white' : 'border-gray-200 text-gray-700'}`}
                                                    >
                                                        {t}
                                                    </button>
                                                ))}
                                            </div>
                                            {r === 'no_verificado' && (
                                                <input
                                                    value={data.control[i.item]?.observacion ?? ''}
                                                    onChange={(e) => poner(i.item, { observacion: e.target.value })}
                                                    placeholder="Por qué no se pudo verificar"
                                                    maxLength={250}
                                                    className={`${inputClase} mt-1`}
                                                />
                                            )}
                                            {err[`control.${i.item}`] || err[`items.${i.item}`] ? (
                                                <p className="mt-1 text-xs text-red-600">{err[`control.${i.item}`] ?? err[`items.${i.item}`]}</p>
                                            ) : null}
                                        </li>
                                    );
                                })}
                            </ul>
                            <input
                                value={data.control_observaciones}
                                onChange={(e) => setData('control_observaciones', e.target.value)}
                                placeholder="Observaciones del control (opcional)"
                                maxLength={2000}
                                className={inputClase}
                            />
                        </div>
                    </details>
                )}

                <ErroresForm
                    errores={Object.fromEntries(Object.entries(err).filter(([k]) => !k.startsWith('items.') && !k.startsWith('control.')))}
                />
                <button
                    type="submit"
                    disabled={processing || guardando !== null}
                    className={`flex h-14 w-full items-center justify-center gap-2 rounded-xl text-lg font-bold text-white disabled:opacity-60 ${ok ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-red-600 hover:bg-red-700'}`}
                >
                    <PackageCheck className="size-6" aria-hidden />
                    {processing ? 'Guardando…' : ok ? 'ORDEN LISTA' : 'CERRAR COMO NO REPARADO'}
                </button>
                <p className="text-center text-xs text-gray-500">
                    {ok ? 'Queda «Lista para retirar».' : 'Queda «Sin reparación», lista para devolver.'} La entrega se registra aparte.
                </p>
            </form>
        </Tarjeta>
    );
}
