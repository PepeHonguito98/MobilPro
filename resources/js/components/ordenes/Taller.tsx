/**
 * Trabajo técnico de una orden: diagnóstico (versiones), reparación, repuestos (del
 * inventario: el stock se descuenta al confirmar el uso; se devuelven una sola vez),
 * control de calidad y fotos privadas.
 */
import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AvisoMargen from '@/components/finanzas/AvisoMargen';
import { Dato, ErroresForm, Select, Tarjeta, areaClase } from '@/components/ordenes/comun';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { OpcionesOrden, OrdenDetalle, ProductoOpcion } from '@/types/operaciones';

type Props = { orden: OrdenDetalle; opciones: OpcionesOrden; cerrada: boolean };

/** Órdenes abiertas (TallerOrden::ESTADOS_REPUESTOS). */
export const ESTADOS_REPUESTOS = [
    'recibido',
    'pendiente_diagnostico',
    'en_diagnostico',
    'esperando_aprobacion',
    'esperando_repuesto',
    'pendiente_reparacion',
    'en_reparacion',
    'en_control_calidad',
];

export function Diagnostico({ orden, opciones, cerrada }: Props) {
    const [abierto, setAbierto] = useState(false);
    const ultimo = orden.diagnosticos[0];
    const anteriores = orden.diagnosticos.slice(1);

    return (
        <Tarjeta
            id="diagnostico"
            titulo="Diagnóstico técnico"
            acciones={
                !cerrada && (
                    <button type="button" onClick={() => setAbierto(true)} className={ultimo ? botonSecundario : botonPrimario}>
                        {ultimo ? 'Actualizar diagnóstico' : 'Cargar diagnóstico'}
                    </button>
                )
            }
        >
            <p className="mb-3 text-xs text-gray-500">La falla declarada por el cliente está en Recepción; acá va lo que encontró el técnico.</p>
            {!ultimo ? (
                <p className="text-sm text-gray-500">Sin diagnóstico todavía.</p>
            ) : (
                <>
                    <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        {(
                            [
                                ['Diagnóstico', ultimo.diagnostico],
                                ['Procedimiento propuesto', ultimo.procedimiento],
                                ['Repuestos necesarios', ultimo.repuestos_necesarios],
                                ['Falla encontrada', ultimo.falla_encontrada],
                                ['Causa probable', ultimo.causa_probable],
                                ['Mediciones', ultimo.mediciones],
                                ['Observaciones', ultimo.observaciones],
                            ] as [string, string | null][]
                        )
                            // P01b: solo lo que se completó (el diagnóstico siempre).
                            .filter(([l, v]) => l === 'Diagnóstico' || (v ?? '').trim() !== '')
                            .map(([l, v]) => (
                                <Dato key={l} label={l}>
                                    {v}
                                </Dato>
                            ))}
                    </dl>
                    <p className="mt-2 text-xs text-gray-500">
                        {ultimo.tecnico ?? 'Sin técnico'} · {ultimo.fecha}
                    </p>
                    {anteriores.length > 0 && (
                        <details className="mt-3 text-sm">
                            <summary className="cursor-pointer text-gray-600">Diagnósticos anteriores ({anteriores.length})</summary>
                            <ul className="mt-2 space-y-2">
                                {anteriores.map((d) => (
                                    <li key={d.id} className="rounded-lg bg-gray-50 px-3 py-2">
                                        <p className="whitespace-pre-line text-gray-700">{d.diagnostico}</p>
                                        <p className="text-xs text-gray-500">
                                            {d.tecnico} · {d.fecha}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                </>
            )}
            {abierto && <FormDiagnostico orden={orden} opciones={opciones} onClose={() => setAbierto(false)} />}
        </Tarjeta>
    );
}

function FormDiagnostico({ orden, opciones, onClose }: { orden: OrdenDetalle; opciones: OpcionesOrden; onClose: () => void }) {
    const previo = orden.diagnosticos[0];
    const { data, setData, post, processing, errors, transform } = useForm({
        diagnostico: previo?.diagnostico ?? '',
        falla_encontrada: previo?.falla_encontrada ?? '',
        causa_probable: previo?.causa_probable ?? '',
        mediciones: previo?.mediciones ?? '',
        procedimiento: previo?.procedimiento ?? '',
        repuestos_necesarios: previo?.repuestos_necesarios ?? '',
        observaciones: previo?.observaciones ?? '',
        tecnico_id: orden.tecnico_id ? String(orden.tecnico_id) : '',
    });
    // P01b: lo esencial primero (diagnóstico; procedimiento y repuestos opcionales). El resto, en «Más datos».
    const principales: [keyof typeof data, string][] = [
        ['procedimiento', 'Procedimiento propuesto (opcional)'],
        ['repuestos_necesarios', 'Repuestos necesarios (opcional)'],
    ];
    const extra: [keyof typeof data, string][] = [
        ['falla_encontrada', 'Falla encontrada (detalle)'],
        ['causa_probable', 'Causa probable'],
        ['mediciones', 'Mediciones o pruebas realizadas'],
        ['observaciones', 'Observaciones'],
    ];
    const err = errors as Record<string, string | undefined>;
    const conExtra = extra.some(([c]) => (previo?.[c as keyof typeof previo] ?? '') !== '' || err[c]) || Boolean(err.tecnico_id);
    const area = (c: keyof typeof data, t: string, filas: number) => (
        <Campo key={c} label={t} error={err[c]}>
            <textarea value={data[c]} onChange={(e) => setData(c, e.target.value)} rows={filas} className={areaClase} />
        </Campo>
    );
    // P01b: confirmar los datos del equipo en el mismo paso (requisito para enviar la cotización).
    const necesitaVerificar =
        !!orden.verificacion_equipo?.disponible && orden.verificacion_equipo.estado === 'pendiente' && !orden.p01?.modelo_a_confirmar;
    const [confirmarEquipo, setConfirmarEquipo] = useState(true);
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => ({ ...d, confirmar_equipo: necesitaVerificar && confirmarEquipo }));
        post(route('panel.ordenes.diagnostico', orden.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo="Diagnóstico técnico" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-3">
                {area('diagnostico', 'Diagnóstico / falla encontrada', 3)}
                {principales.map(([c, t]) => area(c, t, 2))}
                <details open={conExtra} className="rounded-lg border border-gray-200 px-3 py-2">
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Más datos (opcional)</summary>
                    <div className="mt-3 space-y-3">
                        {extra.map(([c, t]) => area(c, t, 2))}
                        <Campo label="Lo diagnosticó" ayuda="Vacío: vos." error={err.tecnico_id}>
                            <Select
                                valor={data.tecnico_id}
                                onChange={(v) => setData('tecnico_id', v)}
                                opciones={[{ valor: '', texto: 'Yo' }, ...opciones.tecnicos]}
                            />
                        </Campo>
                    </div>
                </details>
                {necesitaVerificar && (
                    <label className="flex items-start gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                        <input
                            type="checkbox"
                            checked={confirmarEquipo}
                            onChange={(e) => setConfirmarEquipo(e.target.checked)}
                            className="mt-0.5 size-4"
                        />
                        <span>
                            Confirmo que el equipo es <strong>{orden.equipo}</strong>
                            <span className="block text-xs text-gray-500">Verificación técnica: hace falta para enviar la cotización.</span>
                        </span>
                    </label>
                )}
                <p className="text-xs text-gray-500">Se guarda como una versión nueva: los diagnósticos anteriores se conservan.</p>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Guardar diagnóstico'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

export function Reparacion({ orden, opciones, cerrada }: Props) {
    const r = orden.reparacion;
    const { data, setData, put, processing, errors, isDirty, transform } = useForm({
        reparacion_trabajo: r.trabajo ?? '',
        reparacion_inicio: r.inicio ?? '',
        reparacion_fin: r.fin ?? '',
        reparacion_minutos: r.minutos !== null ? String(r.minutos) : '',
        reparacion_observaciones: r.observaciones ?? '',
        reparacion_tecnico_id: r.tecnico_id ? String(r.tecnico_id) : '',
    });
    // Correcciones funcionales: con el reloj automático los minutos se calculan (no se escriben).
    const automatico = Boolean(orden.control_calidad?.disponible);
    // P01b: inicio, fin y técnico los registra el sistema; solo se tocan para corregirlos.
    const [corrigiendo, setCorrigiendo] = useState(false);
    const err = errors as Record<string, string | undefined>;
    const conErrorExtra = ['reparacion_inicio', 'reparacion_fin', 'reparacion_tecnico_id', 'reparacion_minutos', 'reparacion_observaciones'].some(
        (c) => err[c],
    );
    const minutos = automatico ? Math.floor((orden.reloj?.trabajado ?? 0) / 60) : r.minutos;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => {
            const salida: Record<string, string | null> = {
                reparacion_trabajo: d.reparacion_trabajo,
                reparacion_observaciones: d.reparacion_observaciones,
            };
            if (corrigiendo || conErrorExtra) {
                salida.reparacion_inicio = d.reparacion_inicio;
                salida.reparacion_fin = d.reparacion_fin;
                salida.reparacion_tecnico_id = d.reparacion_tecnico_id;
                if (!automatico) salida.reparacion_minutos = d.reparacion_minutos;
            }
            return salida;
        });
        put(route('panel.ordenes.reparacion', orden.id), { preserveScroll: true });
    };

    return (
        <Tarjeta id="reparacion" titulo="Reparación">
            <form onSubmit={enviar} className="space-y-3">
                <Campo label="Trabajo realizado" error={err.reparacion_trabajo}>
                    <textarea
                        value={data.reparacion_trabajo}
                        onChange={(e) => setData('reparacion_trabajo', e.target.value)}
                        rows={3}
                        disabled={cerrada}
                        placeholder="Qué se hizo en el equipo"
                        className={areaClase}
                    />
                </Campo>
                {/* P01b: lo que ya registró el sistema, sin pedirlo de nuevo. */}
                <p className="text-xs text-gray-500">
                    {[
                        r.inicio_texto ? `Inicio ${r.inicio_texto}` : 'Inicio: al guardar (o cuando se tomó la orden)',
                        r.fin_texto ? `Fin ${r.fin_texto}` : null,
                        minutos !== null && minutos !== undefined ? `${minutos} min trabajados` : null,
                        r.tecnico ? `Técnico: ${r.tecnico}` : orden.tecnico ? `Técnico: ${orden.tecnico}` : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
                <details
                    open={corrigiendo || conErrorExtra}
                    onToggle={(e) => setCorrigiendo((e.target as HTMLDetailsElement).open)}
                    className="rounded-lg border border-gray-200 px-3 py-2"
                >
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Observaciones y corregir datos (opcional)</summary>
                    <div className="mt-3 space-y-3">
                        <Campo label="Observaciones técnicas" error={err.reparacion_observaciones}>
                            <textarea
                                value={data.reparacion_observaciones}
                                onChange={(e) => setData('reparacion_observaciones', e.target.value)}
                                rows={2}
                                disabled={cerrada}
                                className={areaClase}
                            />
                        </Campo>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <Campo label="Inicio" error={err.reparacion_inicio}>
                                <input
                                    type="datetime-local"
                                    value={data.reparacion_inicio}
                                    onChange={(e) => setData('reparacion_inicio', e.target.value)}
                                    disabled={cerrada}
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="Fin" error={err.reparacion_fin}>
                                <input
                                    type="datetime-local"
                                    value={data.reparacion_fin}
                                    onChange={(e) => setData('reparacion_fin', e.target.value)}
                                    disabled={cerrada}
                                    className={inputClase}
                                />
                            </Campo>
                            {!automatico && (
                                <Campo label="Minutos trabajados" error={err.reparacion_minutos}>
                                    <input
                                        type="number"
                                        min={0}
                                        value={data.reparacion_minutos}
                                        onChange={(e) => setData('reparacion_minutos', e.target.value)}
                                        disabled={cerrada}
                                        className={inputClase}
                                    />
                                </Campo>
                            )}
                            <Campo label="Técnico" error={err.reparacion_tecnico_id}>
                                <select
                                    value={data.reparacion_tecnico_id}
                                    onChange={(e) => setData('reparacion_tecnico_id', e.target.value)}
                                    disabled={cerrada}
                                    className={inputClase}
                                >
                                    <option value="">Sin indicar</option>
                                    {opciones.tecnicos.map((t) => (
                                        <option key={t.valor} value={t.valor}>
                                            {t.texto}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                        </div>
                    </div>
                </details>
                {!cerrada && (
                    <div className="flex justify-end">
                        <button type="submit" disabled={processing || !isDirty} className={botonPrimario}>
                            {processing ? 'Guardando…' : 'Guardar reparación'}
                        </button>
                    </div>
                )}
            </form>
        </Tarjeta>
    );
}

export function Repuestos({ orden }: { orden: OrdenDetalle }) {
    const [abierto, setAbierto] = useState(false);
    const [devolviendo, setDevolviendo] = useState<number | null>(null);
    const [dandoBaja, setDandoBaja] = useState<number | null>(null);
    const [confirmando, setConfirmando] = useState<number | null>(null);
    const [pidiendo, setPidiendo] = useState(false);
    const confirmar = (id: number) => {
        setConfirmando(id);
        router.post(route('panel.ordenes.repuestos.confirmar', [orden.id, id]), {}, { preserveScroll: true, onFinish: () => setConfirmando(null) });
    };
    // Etapa 16A: usar y devolver repuestos exige "ordenes.trabajar".
    const trabaja = usePuede()('ordenes.trabajar');
    const habilitado = trabaja && ESTADOS_REPUESTOS.includes(orden.estado);
    // Repuesto comprado que quedó en el inventario: lo carga a la orden quien hace de cajero (por ahora, los socios).
    const puedeCargarCompra = usePuede()('compras.registrar') && ESTADOS_REPUESTOS.includes(orden.estado);

    return (
        <Tarjeta
            id="repuestos"
            titulo="Repuestos utilizados"
            acciones={
                habilitado && (
                    <span className="flex flex-wrap gap-2">
                        <button type="button" onClick={() => setPidiendo(true)} className={botonSecundario}>
                            Pedir repuesto
                        </button>
                        <button type="button" onClick={() => setAbierto(true)} className={botonPrimario}>
                            + Usar repuesto
                        </button>
                    </span>
                )
            }
        >
            {!habilitado && orden.repuestos.length === 0 && (
                <p className="text-sm text-gray-500">Solo se cargan repuestos en una orden abierta (sin terminar, cancelar ni abandonar).</p>
            )}
            {orden.repuestos.length > 0 && (
                <ul className="divide-y divide-gray-100">
                    {orden.repuestos.map((r) => (
                        <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                            <span>
                                <span className={r.estado === 'devuelto' || r.estado === 'baja' ? 'text-gray-400 line-through' : 'font-medium text-gray-800'}>
                                    {r.cantidad} × {r.descripcion}
                                </span>
                                {r.estado === 'prueba' && (
                                    <span className="ml-2 inline-flex rounded-full bg-sky-100 px-2 py-0.5 align-middle text-xs font-semibold text-sky-800">
                                        En prueba · todavía no cuenta en el costo
                                    </span>
                                )}
                                {!r.externo && r.costo_unitario !== null && r.costo_unitario !== undefined && (
                                    <span className="ml-2 text-xs text-gray-500">{moneda(r.costo_unitario)} c/u</span>
                                )}
                                {r.fondo && r.fondo !== 'repuesto' && (
                                    <span
                                        className={`ml-2 inline-flex rounded-full px-2 py-0.5 align-middle text-xs font-semibold ${r.fondo === 'apartado' ? 'bg-emerald-100 text-emerald-900' : 'bg-violet-100 text-violet-900'}`}
                                    >
                                        {{ por_apartar: 'Falta apartar la plata', apartado: 'Plata apartada', revisar: 'Revisar la plata apartada' }[r.fondo]}
                                    </span>
                                )}
                                {/* P01 v3: repuesto comprado afuera: no descontó stock, su costo queda en la orden. */}
                                {r.externo && (
                                    <span className="ml-2 inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 align-middle text-xs font-semibold text-amber-900">
                                        Fuera de inventario
                                        {r.costo_unitario !== null && r.costo_unitario !== undefined && (
                                            <span className="font-normal">· costo {moneda(r.costo_unitario)} c/u</span>
                                        )}
                                    </span>
                                )}
                                <span className="block text-xs text-gray-500">
                                    {r.inventario
                                        ? 'Del inventario (stock descontado)'
                                        : r.externo
                                          ? 'No descontó stock'
                                          : 'Registrado sin inventario'}{' '}
                                    {r.proveedor && ` · Proveedor: ${r.proveedor}`} · {r.usuario} · {r.fecha}
                                </span>
                                {r.estado === 'devuelto' && (
                                    <span className="block text-xs font-medium text-gray-600">
                                        Devuelto{r.inventario && ' al stock'}: {r.motivo_devolucion}
                                    </span>
                                )}
                                {r.estado === 'baja' && (
                                    <span className="block text-xs font-medium text-red-700">Dado de baja (no volvió al stock): {r.motivo_devolucion}</span>
                                )}
                            </span>
                            {trabaja && (r.estado === 'usado' || r.estado === 'prueba') && orden.estado !== 'entregado' && (
                                <span className="flex flex-wrap gap-2">
                                    {r.estado === 'prueba' && (
                                        <button type="button" onClick={() => confirmar(r.id)} disabled={confirmando === r.id} className={botonPrimario}>
                                            {confirmando === r.id ? 'Guardando…' : 'Funciona: registrar'}
                                        </button>
                                    )}
                                    <button type="button" onClick={() => setDevolviendo(r.id)} className={botonSecundario}>
                                        {r.estado === 'prueba' && r.inventario ? 'Devolver al stock' : 'Devolver'}
                                    </button>
                                    <button type="button" onClick={() => setDandoBaja(r.id)} className={botonSecundario}>
                                        Dar de baja
                                    </button>
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {orden.costo_repuestos && orden.repuestos.some((r) => r.estado === 'usado') && (
                <p className="mt-2 flex justify-between border-t border-gray-100 pt-2 text-sm">
                    <span className="text-gray-600">
                        Valor de repuestos (precio de venta){!orden.costo_repuestos.completo && ' · hay repuestos sin importe'}
                    </span>
                    <span className="font-semibold tabular-nums">{moneda(orden.costo_repuestos.total)}</span>
                </p>
            )}
            {orden.repuestos.some((r) => r.estado === 'usado') && <AvisoMargen margen={orden.margen?.vigente} className="mt-2" />}
            {(orden.pedidos_compra ?? []).length > 0 && (
                <div className="mt-3 border-t border-gray-100 pt-3">
                    <p className="mb-1 text-xs font-semibold text-gray-600 uppercase">Pedidos para comprar</p>
                    <ul className="space-y-1 text-sm">
                        {(orden.pedidos_compra ?? []).map((p) => (
                            <li key={p.id} className="flex flex-wrap justify-between gap-x-3">
                                <span className="text-gray-800">
                                    {p.cantidad} × {p.descripcion}
                                </span>
                                <span className={`text-xs ${p.estado === 'recibido' && !p.falta_cargar ? 'text-green-700' : 'text-amber-700'}`}>{p.texto}</span>
                                {p.falta_cargar && puedeCargarCompra && (
                                    <button
                                        type="button"
                                        onClick={() => router.post(route('panel.compras.ordenes.a_la_orden', p.falta_cargar!), {}, { preserveScroll: true })}
                                        className={`${botonSecundario} px-2.5 py-1 text-xs`}
                                    >
                                        Cargar a la orden
                                    </button>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {abierto && <UsarRepuesto orden={orden} onClose={() => setAbierto(false)} />}
            {pidiendo && <PedirRepuesto orden={orden} onClose={() => setPidiendo(false)} />}
            {devolviendo !== null && <DevolverRepuesto orden={orden} repuestoId={devolviendo} onClose={() => setDevolviendo(null)} />}
            {dandoBaja !== null && (
                <BajaRepuesto
                    orden={orden}
                    repuestoId={dandoBaja}
                    delInventario={Boolean(orden.repuestos.find((r) => r.id === dandoBaja)?.inventario)}
                    onClose={() => setDandoBaja(null)}
                />
            )}
        </Tarjeta>
    );
}

/**
 * Pide un repuesto para salir a comprar: del inventario (aunque no tenga stock) o escrito a mano. Queda en la lista de
 * compras (Lista de compras) asociado a esta orden; no la pausa.
 */
function PedirRepuesto({ orden, onClose }: { orden: OrdenDetalle; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm<{
        articulo_inventario_id: number | null;
        descripcion: string;
        cantidad: string;
        nota: string;
        orden_compra_id: string;
    }>({ articulo_inventario_id: null, descripcion: '', cantidad: '1', nota: '', orden_compra_id: '' });
    const enCurso = orden.compras_en_curso ?? [];
    const [elegido, setElegido] = useState<string | null>(null);
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.pedir_repuesto', orden.id), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo="Pedir repuesto para comprar" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-3 text-sm">
                <p className="text-gray-600">Queda en la lista de compras para esta orden, aunque no haya stock ni esté en el inventario.</p>
                {elegido ? (
                    <p className="flex flex-wrap items-center gap-2">
                        <span className="font-medium text-gray-800">{elegido}</span>
                        <button
                            type="button"
                            onClick={() => {
                                setElegido(null);
                                setData('articulo_inventario_id', null);
                            }}
                            className="text-xs text-brand-600 hover:underline"
                        >
                            Cambiar
                        </button>
                    </p>
                ) : (
                    <>
                        <BuscadorProducto
                            tipo="articulo"
                            permitirSinStock
                            placeholder="Buscar en el inventario (opcional)…"
                            onElegir={(p) => {
                                setElegido(p.nombre);
                                setData('articulo_inventario_id', p.id);
                            }}
                        />
                        <Campo label="O escribí qué repuesto hace falta" error={errors.descripcion}>
                            <input value={data.descripcion} onChange={(e) => setData('descripcion', e.target.value)} className={inputClase} maxLength={200} />
                        </Campo>
                    </>
                )}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Cantidad" error={errors.cantidad}>
                        <input
                            inputMode="numeric"
                            value={data.cantidad}
                            onChange={(e) => setData('cantidad', e.target.value.replace(/\D/g, ''))}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Nota (opcional)" error={errors.nota}>
                        <input value={data.nota} onChange={(e) => setData('nota', e.target.value)} className={inputClase} maxLength={500} placeholder="Ej.: el original" />
                    </Campo>
                </div>
                {enCurso.length > 0 && (
                    <Campo label="¿A qué lista?" error={(errors as Record<string, string | undefined>).orden_compra_id}>
                        <select value={data.orden_compra_id} onChange={(e) => setData('orden_compra_id', e.target.value)} className={inputClase}>
                            <option value="">La lista abierta (la próxima que se tome)</option>
                            {enCurso.map((oc) => (
                                <option key={oc.id} value={oc.id}>
                                    {oc.numero} en curso{oc.tiene ? ` (la tiene ${oc.tiene})` : ''}
                                </option>
                            ))}
                        </select>
                    </Campo>
                )}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || (!data.articulo_inventario_id && data.descripcion.trim().length < 2)} className={botonPrimario}>
                        Pedir
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function UsarRepuesto({ orden, onClose }: { orden: OrdenDetalle; onClose: () => void }) {
    const [producto, setProducto] = useState<ProductoOpcion | null>(null);
    const [libre, setLibre] = useState(false);
    // Complemento P01: proveedor opcional del repuesto.
    const [proveedor, setProveedor] = useState<ProveedorElegido | null>(null);
    const veCostos = Boolean(orden.costo_repuestos);
    const { data, setData, post, processing, errors, transform } = useForm({ articulo_inventario_id: '', descripcion: '', cantidad: '1', prueba: false, costo: '' });
    transform((d) => ({
        ...(libre ? { ...d, articulo_inventario_id: '' } : { ...d, descripcion: '', costo: '' }),
        ...(orden.proveedor_repuesto ? { proveedor_id: proveedor?.id ?? null } : {}),
    }));

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.repuestos.store', orden.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo="Usar repuesto" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                {!libre ? (
                    producto ? (
                        <div className="flex items-start justify-between gap-2 rounded-lg border border-brand-200 bg-brand-50/40 p-3 text-sm">
                            <span>
                                <span className="font-medium text-gray-800">{producto.nombre}</span>
                                <span className="block text-xs text-gray-500">Stock actual: {producto.stock}</span>
                            </span>
                            <button
                                type="button"
                                onClick={() => {
                                    setProducto(null);
                                    setData('articulo_inventario_id', '');
                                }}
                                className={botonSecundario}
                            >
                                Cambiar
                            </button>
                        </div>
                    ) : (
                        <BuscadorProducto
                            tipo="articulo"
                            placeholder="Buscar módulo del inventario…"
                            onElegir={(p) => {
                                setProducto(p);
                                setData('articulo_inventario_id', String(p.id));
                            }}
                        />
                    )
                ) : (
                    <Campo
                        label="Descripción del repuesto"
                        ayuda="Para repuestos que no están en el inventario: no mueve stock."
                        error={errors.descripcion}
                    >
                        <input value={data.descripcion} onChange={(e) => setData('descripcion', e.target.value)} className={inputClase} />
                    </Campo>
                )}
                <button type="button" onClick={() => setLibre(!libre)} className="text-sm font-medium text-brand-600 underline">
                    {libre ? 'Elegir del inventario' : 'No está en el inventario'}
                </button>
                <Campo label="Cantidad" error={errors.cantidad}>
                    <input type="number" min={1} value={data.cantidad} onChange={(e) => setData('cantidad', e.target.value)} className={inputClase} />
                </Campo>
                {libre && veCostos && (
                    <Campo label="Costo unitario (opcional)" ayuda="Cuenta en el costo de la orden." error={(errors as Record<string, string | undefined>).costo}>
                        <input value={data.costo} onChange={(e) => setData('costo', e.target.value)} inputMode="decimal" className={inputClase} placeholder="Ej.: 15000" />
                    </Campo>
                )}
                <label className="flex items-start gap-2 text-sm text-gray-700">
                    <input type="checkbox" checked={data.prueba} onChange={(e) => setData('prueba', e.target.checked)} className="mt-0.5" />
                    <span>
                        Pedido para pruebas
                        <span className="block text-xs text-gray-500">
                            {libre ? 'Queda' : 'Sale del stock y queda'} en la orden como «en prueba». Si funciona, lo confirmás desde la orden y recién ahí cuenta en el costo.
                        </span>
                    </span>
                </label>
                {orden.proveedor_repuesto && (
                    <SelectorProveedor
                        valor={proveedor}
                        onChange={setProveedor}
                        error={(errors as Record<string, string | undefined>).proveedor_id}
                    />
                )}
                {!libre && !data.prueba && <p className="text-xs text-gray-600">Al confirmar se descuenta del stock y queda el movimiento asociado a esta orden.</p>}
                <ErroresForm errores={{ a: errors.articulo_inventario_id }} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || (!libre && !producto)} className={botonPrimario}>
                        {processing ? 'Guardando…' : data.prueba ? 'Pedir para pruebas' : 'Confirmar uso'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function DevolverRepuesto({ orden, repuestoId, onClose }: { orden: OrdenDetalle; repuestoId: number; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ motivo: '' });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.repuestos.devolver', [orden.id, repuestoId]), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo="Devolver repuesto no utilizado" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <Campo label="Motivo (opcional)" error={errors.motivo}>
                    <input
                        value={data.motivo}
                        onChange={(e) => setData('motivo', e.target.value)}
                        className={inputClase}
                        placeholder="Ej.: no hizo falta, era otra pieza"
                    />
                </Campo>
                <p className="text-xs text-gray-600">Si es del inventario, el stock se reintegra con un movimiento inverso.</p>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Devolver'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

/** Repuesto que falló o quedó dañado: se da de baja con motivo (no vuelve al stock ni cuenta en el costo de la orden). */
function BajaRepuesto({ orden, repuestoId, delInventario, onClose }: { orden: OrdenDetalle; repuestoId: number; delInventario: boolean; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ motivo: '', al_proveedor: false });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.repuestos.baja', [orden.id, repuestoId]), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo="Dar de baja el repuesto" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <Campo label="Motivo" error={errors.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} className={inputClase} placeholder="Ej.: no funcionó, se dañó al probarlo" autoFocus />
                </Campo>
                {delInventario && (
                    <label className="flex items-start gap-2 text-sm text-gray-700">
                        <input type="checkbox" checked={data.al_proveedor} onChange={(e) => setData('al_proveedor', e.target.checked)} className="mt-0.5" />
                        <span>
                            Devolverlo al proveedor por garantía
                            <span className="block text-xs text-gray-500">Queda apartado en Faltantes hasta que el proveedor lo reponga, dé una nota de crédito o lo rechace.</span>
                        </span>
                    </label>
                )}
                <p className="text-xs text-gray-600">No vuelve al stock y no cuenta en el costo de la orden: queda como pérdida del taller. Si está sano, usá «Devolver».</p>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Dar de baja'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

const PRUEBAS_SUGERIDAS = [
    'Enciende y carga',
    'Pantalla y táctil',
    'Audio (parlante y micrófono)',
    'Cámaras',
    'Señal y Wi-Fi',
    'Botones',
    'Reparación realizada',
];

export function ControlCalidad({ orden, opciones }: { orden: OrdenDetalle; opciones: OpcionesOrden }) {
    // Etapa 16A: cargar pruebas exige "ordenes.trabajar".
    const trabaja = usePuede()('ordenes.trabajar');
    const enControl = trabaja && orden.estado === 'en_control_calidad';
    const { data, setData, post, processing, errors } = useForm({
        pruebas: PRUEBAS_SUGERIDAS.map((p) => ({ prueba: p, resultado: 'ok', observacion: '' })),
    });
    const err = errors as Record<string, string | undefined>;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.pruebas', orden.id), { preserveScroll: true });
    };
    const cambiar = (i: number, campo: 'prueba' | 'resultado' | 'observacion', v: string) =>
        setData(
            'pruebas',
            data.pruebas.map((p, j) => (j === i ? { ...p, [campo]: v } : p)),
        );

    return (
        <Tarjeta id="calidad" titulo="Control de calidad">
            {orden.pruebas.length > 0 && (
                <ul className="mb-4 divide-y divide-gray-100 text-sm">
                    {orden.pruebas.map((p) => (
                        <li key={p.id} className="flex justify-between gap-2 py-1.5">
                            <span>
                                {p.prueba}
                                {p.observacion && <span className="block text-xs text-gray-500">{p.observacion}</span>}
                            </span>
                            <span
                                className={`shrink-0 text-xs font-medium ${p.resultado === 'ok' ? 'text-green-700' : p.resultado === 'falla' ? 'text-red-700' : 'text-gray-500'}`}
                            >
                                {p.resultado === 'ok' ? '✓ ' : p.resultado === 'falla' ? '✕ ' : ''}
                                {p.resultado_texto} · {p.fecha}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {!enControl ? (
                <p className="text-sm text-gray-500">
                    Las pruebas se registran con la orden «En control de calidad». Para pasar a «Listo para retirar» hace falta al menos una prueba OK
                    y ninguna con falla.
                </p>
            ) : (
                <form onSubmit={enviar} className="space-y-2">
                    {data.pruebas.map((p, i) => (
                        <div key={i} className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_10rem_1fr_auto]">
                            <input
                                value={p.prueba}
                                onChange={(e) => cambiar(i, 'prueba', e.target.value)}
                                aria-label="Prueba"
                                className={inputClase}
                            />
                            <Select
                                valor={p.resultado}
                                onChange={(v) => cambiar(i, 'resultado', v)}
                                opciones={opciones.resultados_prueba}
                                etiqueta={`Resultado: ${p.prueba}`}
                            />
                            <input
                                value={p.observacion}
                                onChange={(e) => cambiar(i, 'observacion', e.target.value)}
                                placeholder="Observación"
                                aria-label="Observación"
                                className={inputClase}
                            />
                            <button
                                type="button"
                                onClick={() =>
                                    setData(
                                        'pruebas',
                                        data.pruebas.filter((_, j) => j !== i),
                                    )
                                }
                                className={botonSecundario}
                                aria-label="Quitar prueba"
                            >
                                ✕
                            </button>
                        </div>
                    ))}
                    <div className="flex flex-wrap justify-between gap-2 pt-2">
                        <button
                            type="button"
                            onClick={() => setData('pruebas', [...data.pruebas, { prueba: '', resultado: 'ok', observacion: '' }])}
                            className={botonSecundario}
                        >
                            + Prueba
                        </button>
                        <button type="submit" disabled={processing || data.pruebas.length === 0} className={botonPrimario}>
                            {processing ? 'Guardando…' : 'Registrar control'}
                        </button>
                    </div>
                    <ErroresForm errores={{ p: err.pruebas, a: Object.entries(err).find(([k]) => k.startsWith('pruebas.'))?.[1] }} />
                </form>
            )}
        </Tarjeta>
    );
}

export function Fotos({ orden, cerrada }: { orden: OrdenDetalle; cerrada: boolean }) {
    const [error, setError] = useState<string | null>(null);
    const [etapa, setEtapa] = useState(orden.estado === 'recibido' ? 'ingreso' : 'reparacion');
    const [subiendo, setSubiendo] = useState(false);

    const subir = (archivos: FileList | null) => {
        if (!archivos || archivos.length === 0) {
            return;
        }
        router.post(
            route('panel.ordenes.adjuntos.store', orden.id),
            { fotos: Array.from(archivos), etapa },
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setSubiendo(true),
                onFinish: () => setSubiendo(false),
                onError: (e) => setError(Object.values(e)[0] ?? 'No se pudieron subir las fotos.'),
                onSuccess: () => setError(null),
            },
        );
    };

    return (
        <Tarjeta id="fotos" titulo="Fotografías (privadas)">
            {orden.adjuntos.length === 0 ? (
                <p className="text-sm text-gray-500">Sin fotos.</p>
            ) : (
                <ul className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    {orden.adjuntos.map((a) => (
                        <li key={a.id}>
                            <a href={a.url} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-lg border border-gray-200">
                                {a.imagen ? (
                                    <img src={a.url} alt={a.nombre} loading="lazy" className="aspect-square w-full object-cover" />
                                ) : (
                                    <span className="block p-3 text-xs">{a.nombre}</span>
                                )}
                            </a>
                            <span className="text-xs text-gray-500">
                                {a.etapa === 'ingreso' ? 'Ingreso' : a.etapa === 'entrega' ? 'Entrega' : 'Reparación'}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {!cerrada && (
                <div className="mt-4 flex flex-wrap items-center gap-2">
                    <select
                        value={etapa}
                        onChange={(e) => setEtapa(e.target.value)}
                        aria-label="Etapa de las fotos"
                        className={`${inputClase} w-auto`}
                    >
                        <option value="ingreso">Ingreso</option>
                        <option value="reparacion">Reparación</option>
                        <option value="entrega">Entrega</option>
                    </select>
                    <label className={`${botonSecundario} cursor-pointer`}>
                        {subiendo ? 'Subiendo…' : 'Agregar fotos'}
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            multiple
                            className="sr-only"
                            disabled={subiendo}
                            onChange={(e) => subir(e.target.files)}
                        />
                    </label>
                    <span className="text-xs text-gray-500">Hasta 10 por vez, 8 MB cada una. Solo se ven con sesión iniciada.</span>
                </div>
            )}
            {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
        </Tarjeta>
    );
}
