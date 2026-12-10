/**
 * Correcciones funcionales — piezas de la ficha de la orden:
 * - ResumenConfirmacion: resumen de lo relevante antes de confirmar un cambio importante
 *   (Volver a editar / Confirmar / Cancelar). Nada se guarda hasta confirmar; un segundo
 *   clic no vuelve a enviar (bloqueo inmediato + token que el servidor reconoce).
 * - VerificacionEquipoPanel: confirmación técnica o corrección de los datos del equipo.
 * - ChecklistCalidad: control de calidad ítem por ítem, con segundo control.
 * - AccionesFinales: «Orden lista», «Sin reparación» y lo que falta para cotizar.
 * - ResumenPagosPanel: total, señado, pagado, saldo, recargos, detalle por medio e historial.
 * - BotonTomar: tomar la orden desde la ficha.
 * Todas las reglas las vuelve a validar Laravel.
 */
import { router, useForm } from '@inertiajs/react';
import { CheckCircle2, ClipboardCheck, Hand, ShieldCheck, XCircle } from 'lucide-react';
import type { ReactNode } from 'react';
import { useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { duracion } from '@/components/ordenes/RelojOrden';
import { Tarjeta } from '@/components/ordenes/comun';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import { moneda } from '@/types/clientes';
import type { DispositivoOpcion } from '@/types/inventario';
import type { OrdenDetalle, ResumenPagos } from '@/types/operaciones';
import { nombreEquipo } from '@/lib/nombreEquipo';

/** Token de un envío (40 caracteres): el servidor no registra dos veces el mismo. */
export function nuevoToken(): string {
    const bytes = new Uint8Array(20);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

/** Bloqueo inmediato contra doble clic (el estado de React tarda un render). */
export function useEnvioUnico() {
    const enviando = useRef(false);
    return {
        intentar(): boolean {
            if (enviando.current) return false;
            enviando.current = true;
            return true;
        },
        liberar() {
            enviando.current = false;
        },
    };
}

/** Filas relevantes de la orden para el resumen previo a una confirmación importante. */
export function filasOrden(orden: OrdenDetalle): [string, ReactNode][] {
    const ultimoDiag = orden.diagnosticos[0];
    const cot = orden.cotizaciones.find((c) => !['reemplazada'].includes(c.estado));
    const p = orden.pagos_resumen;
    const filas: [string, ReactNode][] = [
        ['Cliente', orden.cliente],
        ['Clasificación', orden.categoria ?? '—'],
        ['Equipo', orden.equipo],
        ['Marca y modelo', orden.dispositivo ? nombreEquipo(orden.dispositivo.marca, orden.dispositivo.modelo) : (orden.equipo_no_catalogado ?? '—')],
        ['Versión', orden.verificacion_equipo?.valores.variante ?? orden.dispositivo?.variante ?? '—'],
        ['Datos del equipo', orden.verificacion_equipo?.estado_texto ?? '—'],
        ['Falla declarada', orden.recepcion.falla_declarada],
        ['¿Cómo se dañó?', orden.recepcion.como_se_dano ?? '—'],
        ['Diagnóstico', ultimoDiag?.diagnostico ?? '—'],
        ['Servicios', orden.tipos_trabajo_asignados.map((t) => t.texto).join(', ') || '—'],
    ];
    if (cot && cot.total !== null) filas.push(['Cotización', `v${cot.version} · ${cot.estado_texto} · ${moneda(cot.total)}`]);
    if (p) {
        filas.push(
            ['Señado', moneda(p.senado)],
            ['Pagado', moneda(p.pagado)],
            ['Saldo', p.saldo === null ? 'Sin importe de referencia' : moneda(p.saldo)],
        );
    }
    filas.push(
        ['Técnico', orden.tecnico ?? 'Sin asignar'],
        ['Tiempo trabajado', orden.reloj?.automatico && orden.reloj.toma ? duracion(orden.reloj.trabajado) : '—'],
        ['Estado actual', orden.estado_texto],
    );
    return filas;
}

export function ResumenConfirmacion({
    abierto,
    titulo,
    cambios,
    filas,
    procesando,
    textoConfirmar = 'Confirmar',
    onConfirmar,
    onEditar,
    onCancelar,
}: {
    abierto: boolean;
    titulo: string;
    /** Lo que se va a registrar con esta acción (se muestra destacado). */
    cambios: [string, ReactNode][];
    filas: [string, ReactNode][];
    procesando: boolean;
    textoConfirmar?: string;
    onConfirmar: () => void;
    onEditar: () => void;
    onCancelar: () => void;
}) {
    return (
        <Modal abierto={abierto} titulo={titulo} onClose={onEditar}>
            <div className="space-y-4">
                <section>
                    <h3 className="mb-1 text-sm font-semibold text-gray-800">Vas a registrar</h3>
                    <dl className="divide-y divide-gray-100 rounded-lg border border-brand-200 bg-brand-50/40 text-sm">
                        {cambios.map(([k, v]) => (
                            <div key={k} className="grid grid-cols-[9rem_1fr] gap-2 px-3 py-1.5">
                                <dt className="text-gray-600">{k}</dt>
                                <dd className="font-medium break-words whitespace-pre-line text-gray-900">{v}</dd>
                            </div>
                        ))}
                    </dl>
                </section>
                <details>
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Revisar el resto de la orden</summary>
                    <dl className="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200 text-sm">
                        {filas.map(([k, v]) => (
                            <div key={k} className="grid grid-cols-[9rem_1fr] gap-2 px-3 py-1.5">
                                <dt className="text-gray-500">{k}</dt>
                                <dd className="break-words text-gray-800">{v}</dd>
                            </div>
                        ))}
                    </dl>
                </details>
                <p className="text-xs text-gray-500">Todavía no se guardó nada. Al confirmar se registra todo junto, con tu usuario y la hora.</p>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onCancelar} disabled={procesando} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={onEditar} disabled={procesando} className={botonSecundario}>
                        Volver a editar
                    </button>
                    <button type="button" onClick={onConfirmar} disabled={procesando} className={botonPrimario}>
                        {procesando ? 'Guardando…' : textoConfirmar}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

// ------------------------------------------------------------------ Tomar la orden

export function BotonTomar({ orden }: { orden: OrdenDetalle }) {
    const [tomando, setTomando] = useState(false);
    const envio = useEnvioUnico();
    if (!orden.puede_tomar) return null;
    return (
        <button
            type="button"
            disabled={tomando}
            onClick={() => {
                if (!envio.intentar()) return;
                router.post(
                    route('panel.ordenes.tomar', orden.id),
                    {},
                    {
                        preserveScroll: true,
                        onStart: () => setTomando(true),
                        onFinish: () => {
                            setTomando(false);
                            envio.liberar();
                        },
                    },
                );
            }}
            className={botonPrimario}
        >
            <Hand className="size-4" aria-hidden /> {tomando ? 'Tomando…' : 'Tomar orden'}
        </button>
    );
}

// ------------------------------------------------------------------ Verificación técnica del equipo

const CLASE_VERIFICACION = {
    pendiente: 'bg-amber-50 text-amber-800 ring-amber-200',
    verificado: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
    modificado: 'bg-sky-50 text-sky-800 ring-sky-200',
} as const;

export function VerificacionEquipoPanel({ orden, puede }: { orden: OrdenDetalle; puede: boolean }) {
    const v = orden.verificacion_equipo;
    const [editando, setEditando] = useState(false);
    const [confirmando, setConfirmando] = useState<'confirmar' | 'modificar' | null>(null);
    const [elegido, setElegido] = useState<DispositivoOpcion | null>(null);
    const envio = useEnvioUnico();
    const form = useForm({
        dispositivo_id: v?.valores.dispositivo_id ? String(v.valores.dispositivo_id) : '',
        equipo_no_catalogado: v?.valores.equipo_no_catalogado ?? '',
        variante: v?.valores.variante ?? '',
        codigo_tecnico: v?.valores.codigo_tecnico ?? '',
        imei1: v?.valores.imei1 ?? '',
        imei2: v?.valores.imei2 ?? '',
        serie: v?.valores.serie ?? '',
        identificacion_adicional: v?.valores.identificacion_adicional ?? '',
        // Etapa 22: si un dato lo fijó alguien con más autoridad, el cambio queda como solicitud con este motivo.
        motivo: '',
    });
    if (!v?.disponible) return null;
    const cerrada = ['entregado', 'cancelado'].includes(orden.estado);
    const err = form.errors as Record<string, string | undefined>;
    const etiquetas: Record<string, string> = {
        dispositivo_id: 'Marca y modelo',
        equipo_no_catalogado: 'Equipo (no catalogado)',
        variante: 'Versión',
        codigo_tecnico: 'Código técnico',
        imei1: 'IMEI 1',
        imei2: 'IMEI 2',
        serie: 'Número de serie',
        identificacion_adicional: 'Identificación adicional',
    };
    const cambiados = (Object.keys(etiquetas) as (keyof typeof form.data)[]).filter(
        (k) => String(form.data[k] ?? '') !== String((v.valores as Record<string, unknown>)[k] ?? ''),
    );
    const enviar = () => {
        if (!envio.intentar()) return;
        const fin = { preserveScroll: true, onFinish: () => envio.liberar(), onSuccess: () => (setConfirmando(null), setEditando(false)) };
        if (confirmando === 'confirmar') {
            router.post(route('panel.ordenes.equipo.confirmar', orden.id), {}, fin);
        } else {
            form.transform((d) => ({ ...Object.fromEntries(cambiados.map((k) => [k, d[k] === '' ? null : d[k]])), motivo: d.motivo }));
            form.put(route('panel.ordenes.equipo.modificar', orden.id), { ...fin, onError: () => (setConfirmando(null), envio.liberar()) });
        }
    };

    return (
        <div className="mt-4 rounded-lg border border-gray-200 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="flex items-center gap-2 text-sm">
                    <ShieldCheck className="size-4 text-gray-500" aria-hidden />
                    <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ${CLASE_VERIFICACION[v.estado]}`}>
                        {v.estado !== 'pendiente' && '✓ '}
                        {v.estado_texto}
                    </span>
                    {v.estado !== 'pendiente' && v.por && (
                        <span className="text-xs text-gray-600">
                            Verificado por Técnico: {v.por} · {v.fecha}
                        </span>
                    )}
                </p>
                {puede && !cerrada && !editando && (
                    <div className="flex gap-2">
                        <button type="button" onClick={() => setConfirmando('confirmar')} className={`${botonPrimario} px-3 py-1 text-xs`}>
                            Confirmar datos
                        </button>
                        <button type="button" onClick={() => setEditando(true)} className={`${botonSecundario} px-3 py-1 text-xs`}>
                            Completar o corregir
                        </button>
                    </div>
                )}
            </div>
            {v.revalidar && (
                <p className="mt-2 rounded bg-amber-50 px-2 py-1 text-xs text-amber-800">
                    Algún dato del equipo cambió después de verificarlo: hay que volver a verificar.
                </p>
            )}
            {editando && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (cambiados.length) setConfirmando('modificar');
                    }}
                    className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2"
                >
                    <div className="sm:col-span-2">
                        <Campo label="Marca y modelo (catálogo)" error={err.dispositivo_id}>
                            <SelectorDispositivo
                                valor={elegido}
                                onChange={(d) => {
                                    setElegido(d);
                                    form.setData('dispositivo_id', d ? String(d.id) : String(v.valores.dispositivo_id ?? ''));
                                }}
                            />
                            <span className="text-xs text-gray-500">
                                Actual: {v.datos.dispositivo_id ?? v.datos.equipo_no_catalogado ?? 'sin dato'}
                            </span>
                        </Campo>
                    </div>
                    <Campo label="Versión" error={err.variante}>
                        <select value={form.data.variante} onChange={(e) => form.setData('variante', e.target.value)} className={inputClase}>
                            <option value="">Sin confirmar</option>
                            <option value="4G">4G</option>
                            <option value="5G">5G</option>
                        </select>
                    </Campo>
                    {(['codigo_tecnico', 'imei1', 'imei2', 'serie', 'identificacion_adicional'] as const).map((k) => (
                        <Campo key={k} label={etiquetas[k]} error={err[k]}>
                            <input value={form.data[k]} onChange={(e) => form.setData(k, e.target.value)} className={inputClase} />
                        </Campo>
                    ))}
                    <Campo
                        label="Motivo del cambio"
                        ayuda="Obligatorio si algún dato lo fijó alguien con más autoridad: en ese caso tu cambio queda como solicitud."
                        error={err.motivo}
                        className="sm:col-span-2"
                    >
                        <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} />
                    </Campo>
                    {err.equipo && <p className="text-xs text-red-600 sm:col-span-2">{err.equipo}</p>}
                    <div className="flex justify-end gap-2 sm:col-span-2">
                        <button
                            type="button"
                            onClick={() => {
                                form.reset();
                                setElegido(null);
                                setEditando(false);
                            }}
                            className={botonSecundario}
                        >
                            Cancelar
                        </button>
                        <button type="submit" disabled={cambiados.length === 0} className={botonPrimario}>
                            Revisar cambios
                        </button>
                    </div>
                </form>
            )}
            {v.cambios.length > 0 && (
                <details className="mt-2 text-xs text-gray-600">
                    <summary className="cursor-pointer">Historial de verificación</summary>
                    <ul className="mt-1 space-y-0.5">
                        {v.cambios.map((c, i) => (
                            <li key={i}>
                                {c.fecha} · {c.usuario ?? '—'} · {c.accion}
                                {c.campo && ` ${c.campo}: «${c.anterior ?? 'vacío'}» → «${c.nuevo ?? 'vacío'}»`}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            <ResumenConfirmacion
                abierto={confirmando !== null}
                titulo={confirmando === 'confirmar' ? 'Confirmar los datos del equipo' : 'Corregir y verificar los datos del equipo'}
                cambios={
                    confirmando === 'confirmar'
                        ? [
                              ['Acción', 'Verificado (sin cambios)'],
                              ...Object.entries(v.datos)
                                  .filter(([, val]) => val)
                                  .map(([k, val]) => [etiquetas[k] ?? k, val] as [string, ReactNode]),
                          ]
                        : cambiados.map((k) => [
                              etiquetas[k],
                              `${(k === 'dispositivo_id' ? v.datos.dispositivo_id : (v.valores as Record<string, unknown>)[k]) ?? 'vacío'} → ${
                                  k === 'dispositivo_id' ? (elegido ? nombreEquipo(elegido.marca, elegido.modelo) : '—') : form.data[k] || 'vacío'
                              }`,
                          ])
                }
                filas={filasOrden(orden)}
                procesando={form.processing}
                onConfirmar={enviar}
                onEditar={() => setConfirmando(null)}
                onCancelar={() => {
                    setConfirmando(null);
                    form.reset();
                    setElegido(null);
                    setEditando(false);
                }}
            />
        </div>
    );
}

// ------------------------------------------------------------------ Control de calidad (checklist)

type Respuesta = { resultado: '' | 'verificado' | 'no_verificado' | 'no_corresponde'; observacion: string };

export function ChecklistCalidad({ orden, puede }: { orden: OrdenDetalle; puede: boolean }) {
    const cc = orden.control_calidad;
    const [abierto, setAbierto] = useState(false);
    const [resumen, setResumen] = useState(false);
    const [token, setToken] = useState(nuevoToken);
    const envio = useEnvioUnico();
    const inicial = () => Object.fromEntries((cc?.items ?? []).map((i) => [i.item, { resultado: '', observacion: '' } as Respuesta]));
    const form = useForm<{ items: Record<string, Respuesta>; observaciones: string; token: string }>({ items: inicial(), observaciones: '', token });
    if (!cc?.disponible) return null;
    const habilitado = puede && ['en_reparacion', 'en_control_calidad'].includes(orden.estado);
    const faltan = cc.items.filter((i) => i.obligatorio && !form.data.items[i.item]?.resultado);
    const aprueba = cc.items.every((i) => !i.obligatorio || ['verificado', 'no_corresponde'].includes(form.data.items[i.item]?.resultado ?? ''));
    const err = form.errors as Record<string, string | undefined>;
    const poner = (item: string, cambio: Partial<Respuesta>) =>
        form.setData('items', { ...form.data.items, [item]: { ...form.data.items[item], ...cambio } });
    const vigentes = cc.controles.filter((c) => c.vigente);

    return (
        <Tarjeta
            id="calidad"
            titulo="Control de calidad"
            acciones={
                habilitado && !abierto ? (
                    <button type="button" onClick={() => setAbierto(true)} className={botonPrimario}>
                        <ClipboardCheck className="size-4" aria-hidden />{' '}
                        {vigentes.some((c) => c.resultado === 'aprobado') ? 'Segundo control' : 'Hacer el checklist'}
                    </button>
                ) : null
            }
        >
            {vigentes.length === 0 && !abierto && (
                <p className="text-sm text-gray-600">
                    {['en_reparacion', 'en_control_calidad'].includes(orden.estado)
                        ? 'Sin control en esta vuelta. Hacer el checklist pasa la orden a control de calidad.'
                        : 'El checklist se hace cuando la orden está en reparación o en control de calidad.'}
                </p>
            )}
            {abierto && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (faltan.length === 0) setResumen(true);
                    }}
                    className="space-y-2"
                >
                    {/* P01b: en el celular, un toque marca todo; después se cambia lo que no se pudo verificar. */}
                    <button
                        type="button"
                        onClick={() =>
                            form.setData(
                                'items',
                                Object.fromEntries(
                                    cc.items.map((i) => [i.item, { ...form.data.items[i.item], resultado: 'verificado' } as Respuesta]),
                                ),
                            )
                        }
                        className={botonSecundario}
                    >
                        <CheckCircle2 className="size-4" aria-hidden /> Marcar todo verificado
                    </button>
                    <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {cc.items.map((i) => {
                            const r = form.data.items[i.item];
                            return (
                                <li key={i.item} className="px-3 py-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="text-sm text-gray-800">
                                            {i.texto}
                                            {i.obligatorio && <span className="ml-1 text-xs font-semibold text-red-600">*</span>}
                                        </span>
                                        <div role="radiogroup" aria-label={i.texto} className="flex flex-wrap gap-1">
                                            {(
                                                [
                                                    ['verificado', 'Verificado'],
                                                    ['no_verificado', 'No verificado'],
                                                    ...(i.no_corresponde ? [['no_corresponde', 'No corresponde']] : []),
                                                ] as [Respuesta['resultado'], string][]
                                            ).map(([valor, texto]) => (
                                                <button
                                                    key={valor}
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={r?.resultado === valor}
                                                    onClick={() => poner(i.item, { resultado: valor })}
                                                    className={`min-h-9 rounded-lg border px-2.5 text-xs font-medium ${
                                                        r?.resultado === valor
                                                            ? valor === 'verificado'
                                                                ? 'border-emerald-500 bg-emerald-50 text-emerald-800'
                                                                : valor === 'no_verificado'
                                                                  ? 'border-red-400 bg-red-50 text-red-800'
                                                                  : 'border-gray-400 bg-gray-100 text-gray-700'
                                                            : 'border-gray-200 bg-white text-gray-600'
                                                    }`}
                                                >
                                                    {texto}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                    {r?.resultado && r.resultado !== 'verificado' && (
                                        <input
                                            value={r.observacion}
                                            onChange={(e) => poner(i.item, { observacion: e.target.value })}
                                            maxLength={250}
                                            placeholder={
                                                r.resultado === 'no_verificado' && i.obligatorio
                                                    ? 'Por qué no se pudo verificar (obligatorio)'
                                                    : 'Observación (opcional)'
                                            }
                                            className={`${inputClase} mt-1.5 h-9`}
                                        />
                                    )}
                                    {err[`items.${i.item}`] && <p className="text-xs text-red-600">{err[`items.${i.item}`]}</p>}
                                </li>
                            );
                        })}
                    </ul>
                    <Campo
                        label={aprueba ? 'Observaciones (opcional)' : 'Qué falta o qué falla (obligatorio si no aprueba)'}
                        error={err.observaciones ?? err.control}
                    >
                        <textarea
                            value={form.data.observaciones}
                            onChange={(e) => form.setData('observaciones', e.target.value)}
                            rows={2}
                            maxLength={2000}
                            className={`${inputClase} h-auto py-2`}
                        />
                    </Campo>
                    {faltan.length > 0 && <p className="text-xs text-amber-700">Faltan {faltan.length} ítems obligatorios (marcados con *).</p>}
                    <div className="flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={() => {
                                form.setData({ items: inicial(), observaciones: '', token });
                                setAbierto(false);
                            }}
                            className={botonSecundario}
                        >
                            Cancelar
                        </button>
                        <button type="submit" disabled={faltan.length > 0} className={botonPrimario}>
                            Revisar control
                        </button>
                    </div>
                </form>
            )}
            {cc.controles.length > 0 && (
                <ul className="mt-3 space-y-2">
                    {cc.controles.map((c) => (
                        <li key={c.id} className={`rounded-lg border p-2 text-sm ${c.vigente ? 'border-gray-200' : 'border-gray-100 opacity-70'}`}>
                            <p className="flex flex-wrap items-center gap-2">
                                {c.resultado === 'aprobado' ? (
                                    <CheckCircle2 className="size-4 text-emerald-600" aria-hidden />
                                ) : (
                                    <XCircle className="size-4 text-red-600" aria-hidden />
                                )}
                                <strong>{c.numero > 1 ? `Control ${c.numero}` : 'Primer control'}</strong>
                                <span>{c.resultado_texto}</span>
                                <span className="text-xs text-gray-500">
                                    {c.usuario ?? '—'}
                                    {c.rol && ` (${c.rol})`} · {c.fecha}
                                    {!c.vigente && ' · vuelta anterior'}
                                </span>
                            </p>
                            {c.observaciones && <p className="text-xs whitespace-pre-line text-gray-700">{c.observaciones}</p>}
                            <details className="text-xs text-gray-600">
                                <summary className="cursor-pointer">Ítems</summary>
                                <ul className="mt-1 grid grid-cols-1 gap-x-4 sm:grid-cols-2">
                                    {c.items.map((i) => (
                                        <li key={i.item}>
                                            {i.texto}: <strong>{i.resultado_texto}</strong>
                                            {i.observacion && ` · ${i.observacion}`}
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        </li>
                    ))}
                </ul>
            )}
            {orden.pruebas.length > 0 && (
                <details className="mt-3 text-xs text-gray-600">
                    <summary className="cursor-pointer">Pruebas registradas antes del checklist</summary>
                    <ul className="mt-1">
                        {orden.pruebas.map((p) => (
                            <li key={p.id}>
                                {p.fecha} · {p.prueba}: {p.resultado_texto} · {p.usuario ?? '—'}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            <ResumenConfirmacion
                abierto={resumen}
                titulo="Confirmar el control de calidad"
                cambios={[
                    ['Resultado', aprueba ? 'Aprobado' : 'No aprobado (con observaciones)'],
                    ['Verificados', String(cc.items.filter((i) => form.data.items[i.item]?.resultado === 'verificado').length)],
                    [
                        'No verificados',
                        cc.items
                            .filter((i) => form.data.items[i.item]?.resultado === 'no_verificado')
                            .map((i) => i.texto)
                            .join(', ') || 'Ninguno',
                    ],
                    [
                        'No corresponde',
                        cc.items
                            .filter((i) => form.data.items[i.item]?.resultado === 'no_corresponde')
                            .map((i) => i.texto)
                            .join(', ') || 'Ninguno',
                    ],
                    ['Observaciones', form.data.observaciones || '—'],
                ]}
                filas={filasOrden(orden)}
                procesando={form.processing}
                onConfirmar={() => {
                    if (!envio.intentar()) return;
                    form.transform((d) => ({
                        ...d,
                        items: Object.fromEntries(Object.entries(d.items).filter(([, r]) => r.resultado !== '')),
                    }));
                    form.post(route('panel.ordenes.control-calidad', orden.id), {
                        preserveScroll: true,
                        onSuccess: () => {
                            setResumen(false);
                            setAbierto(false);
                            const t = nuevoToken();
                            setToken(t);
                            form.setData({ items: inicial(), observaciones: '', token: t });
                        },
                        onError: () => setResumen(false),
                        onFinish: () => envio.liberar(),
                    });
                }}
                onEditar={() => setResumen(false)}
                onCancelar={() => {
                    setResumen(false);
                    setAbierto(false);
                    form.setData({ items: inicial(), observaciones: '', token });
                }}
            />
        </Tarjeta>
    );
}

// ------------------------------------------------------------------ Orden lista / Sin reparación / Cotizar

export function AccionesFinales({ orden, trabaja }: { orden: OrdenDetalle; trabaja: boolean }) {
    const req = orden.requisitos;
    const [accion, setAccion] = useState<'lista' | 'sin_reparacion' | null>(null);
    const [editandoMotivo, setEditandoMotivo] = useState(false);
    const envio = useEnvioUnico();
    const form = useForm({ motivo: '', observacion: '' });
    if (
        !req ||
        !orden.control_calidad?.disponible ||
        !trabaja ||
        ['entregado', 'cancelado', 'sin_reparacion', 'listo_para_retirar', 'abandonada'].includes(orden.estado)
    ) {
        return null;
    }
    const enTaller = ['en_reparacion', 'en_control_calidad'].includes(orden.estado);
    const err = form.errors as Record<string, string | undefined>;
    const confirmar = () => {
        if (!envio.intentar()) return;
        const opciones = { preserveScroll: true, onSuccess: () => setAccion(null), onError: () => setAccion(null), onFinish: () => envio.liberar() };
        if (accion === 'lista') form.post(route('panel.ordenes.lista', orden.id), opciones);
        else form.post(route('panel.ordenes.sin-reparacion', orden.id), opciones);
    };

    return (
        <div className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
            <h3 className="mb-2 text-sm font-semibold text-gray-800">Terminar la orden</h3>
            <div className="grid gap-3 md:grid-cols-3">
                <div className="rounded-lg border border-gray-200 p-3">
                    <p className="text-sm font-medium text-gray-800">Orden lista</p>
                    {req.lista.length === 0 ? (
                        <p className="text-xs text-emerald-700">Checklist aprobado y equipo verificado.</p>
                    ) : (
                        <ul className="mt-1 list-disc pl-4 text-xs text-amber-800">
                            {req.lista.map((t) => (
                                <li key={t}>{t}</li>
                            ))}
                        </ul>
                    )}
                    <button
                        type="button"
                        disabled={!enTaller || req.lista.length > 0}
                        onClick={() => setAccion('lista')}
                        className={`${botonPrimario} mt-2 w-full`}
                    >
                        Orden lista
                    </button>
                </div>
                <div className="rounded-lg border border-gray-200 p-3">
                    <p className="text-sm font-medium text-gray-800">Sin reparación</p>
                    <p className="text-xs text-gray-600">El motivo es opcional. Queda en el historial con tu usuario y la fecha.</p>
                    <button
                        type="button"
                        disabled={!req.sin_reparacion_posible}
                        onClick={() => {
                            setEditandoMotivo(true);
                        }}
                        className={`${botonSecundario} mt-2 w-full`}
                    >
                        Sin reparación
                    </button>
                </div>
                <div className="rounded-lg border border-gray-200 p-3">
                    <p className="text-sm font-medium text-gray-800">Cotizar</p>
                    {req.cotizar.length === 0 ? (
                        <p className="text-xs text-emerald-700">Listo para cotizar: marcá la cotización como enviada en «Cotizaciones».</p>
                    ) : (
                        <ul className="mt-1 list-disc pl-4 text-xs text-amber-800">
                            {req.cotizar.map((t) => (
                                <li key={t}>{t}</li>
                            ))}
                        </ul>
                    )}
                    <a href="#cotizaciones" className={`${botonSecundario} mt-2 w-full`}>
                        Ir a cotizaciones
                    </a>
                </div>
            </div>
            {err.estado && <p className="mt-2 text-sm text-red-600">{err.estado}</p>}
            <Modal abierto={editandoMotivo} titulo={`Sin reparación · ${orden.numero}`} onClose={() => setEditandoMotivo(false)}>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        setEditandoMotivo(false);
                        setAccion('sin_reparacion');
                    }}
                    className="space-y-3"
                >
                    <Campo label="Motivo (opcional)" ayuda="Por qué el equipo no se repara." error={err.motivo ?? err.observacion}>
                        <textarea
                            value={form.data.motivo}
                            onChange={(e) => form.setData('motivo', e.target.value)}
                            rows={3}
                            maxLength={2000}
                            className={`${inputClase} h-auto py-2`}
                            autoFocus
                        />
                    </Campo>
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => (setEditandoMotivo(false), form.reset())} className={botonSecundario}>
                            Cancelar
                        </button>
                        <button type="submit" className={botonPrimario}>
                            Revisar
                        </button>
                    </div>
                </form>
            </Modal>
            <ResumenConfirmacion
                abierto={accion !== null}
                titulo={accion === 'lista' ? 'Marcar la orden como lista' : 'Marcar la orden sin reparación'}
                cambios={
                    accion === 'lista'
                        ? [
                              ['Nuevo estado', 'Listo para retirar'],
                              ['Control de calidad', 'Aprobado'],
                              ['Datos del equipo', orden.verificacion_equipo?.estado_texto ?? '—'],
                          ]
                        : [
                              ['Nuevo estado', 'Sin reparación'],
                              ['Motivo', form.data.motivo],
                          ]
                }
                filas={filasOrden(orden)}
                procesando={form.processing}
                onConfirmar={confirmar}
                onEditar={() => {
                    if (accion === 'sin_reparacion') setEditandoMotivo(true);
                    setAccion(null);
                }}
                onCancelar={() => {
                    setAccion(null);
                    form.reset();
                }}
            />
        </div>
    );
}

// ------------------------------------------------------------------ Resumen de pagos

export function ResumenPagosPanel({ resumen }: { resumen: ResumenPagos }) {
    const dato = (label: string, valor: string | null, clase = '') => (
        <div className="rounded-lg bg-gray-50 px-3 py-2">
            <dt className="text-xs text-gray-500">{label}</dt>
            <dd className={`text-base font-semibold text-gray-800 ${clase}`}>{valor === null ? '—' : moneda(valor)}</dd>
        </div>
    );
    return (
        <div className="mb-4">
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                {dato('Importe total', resumen.total)}
                {dato('Señado', resumen.senado)}
                {dato('Total pagado', resumen.pagado, 'text-green-700')}
                {dato('Saldo', resumen.saldo, resumen.saldo !== null && Number(resumen.saldo) > 0 ? 'text-red-600' : '')}
                {dato('Recargos', resumen.recargos)}
                {dato('Total cobrado', resumen.total_cobrado)}
            </dl>
            {resumen.total_origen && <p className="mt-1 text-xs text-gray-500">Importe total según: {resumen.total_origen}.</p>}
            {resumen.total === null && (
                <p className="mt-1 text-xs text-amber-700">
                    Sin importe de referencia (precio informado, cotización o autorización): no se pueden registrar señas ni pagos.
                </p>
            )}
            {Number(resumen.anteriores_sin_detalle) > 0 && (
                <p className="mt-1 text-xs text-gray-500">
                    Incluye {moneda(resumen.anteriores_sin_detalle)} cobrados antes del detalle por medio de pago.
                </p>
            )}
            {resumen.por_medio.length > 0 && (
                <div className="mt-3">
                    <p className="text-xs font-semibold text-gray-600">Por medio de pago</p>
                    <ul className="mt-1 text-sm">
                        {resumen.por_medio.map((m) => (
                            <li key={m.medio} className="flex justify-between gap-2 border-b border-gray-100 py-1">
                                <span>
                                    {m.texto} ({m.cantidad})
                                </span>
                                <span className="tabular-nums">
                                    {moneda(m.importe)}
                                    {Number(m.recargo) > 0 && <span className="text-xs text-gray-500"> + recargo {moneda(m.recargo)}</span>}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {resumen.historial.length > 0 && (
                <div className="mt-3">
                    <p className="text-xs font-semibold text-gray-600">Historial de pagos</p>
                    <ul className="mt-1 divide-y divide-gray-100 text-sm">
                        {resumen.historial.map((p) => (
                            <li key={p.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                                <span>
                                    <strong>{p.tipo_texto}</strong> · {p.medio}
                                    <span className="block text-xs text-gray-500">
                                        {p.fecha} · recibió {p.recibio ?? '—'}
                                        {p.observaciones && ` · ${p.observaciones}`}
                                    </span>
                                </span>
                                <span className="text-right tabular-nums">
                                    {moneda(p.importe)}
                                    {Number(p.recargo) > 0 && (
                                        <span className="block text-xs text-gray-500">
                                            + {Number(p.recargo_porcentaje).toLocaleString('es-AR')}% = {moneda(p.total)}
                                        </span>
                                    )}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
