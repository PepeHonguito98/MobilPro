/**
 * Gastos (/panel/finanzas/gastos) — etapa 19B.
 *
 * Alta de gastos (categoría, proveedor opcional, medio de pago, comprobante opcional), total
 * por categoría del período, anulación con motivo (el dinero vuelve a la caja con una
 * reversión) y administración de categorías (cada una tiene su cuenta contable).
 */
import { router, useForm, usePage } from '@inertiajs/react';
import { Paperclip, Plus, Settings2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, ModalMotivo, Opciones, Paginacion, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import DesgloseImpuesto, { eleccionIncompleta } from '@/components/finanzas/DesgloseImpuesto';
import type { AlicuotaOpcion, ModoImporte } from '@/components/finanzas/DesgloseImpuesto';
import { BarrasHorizontales, Panel } from '@/components/graficos/Graficos';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { CategoriaGasto, GastoFila, Opcion } from '@/types/finanzas';
import type { Paginado } from '@/types/inventario';
import { centavos, importeDesdeEntrada } from '@/types/operaciones';
import { soloImporte } from '@/lib/importe';
import CuentaPago, { divisaDePago } from '@/components/finanzas/CuentaPago';
import type { CuentaPagoOpcion } from '@/components/finanzas/CuentaPago';
import { enMoneda } from '@/components/finanzas/Divisa';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';

type Filtro = { desde: string; hasta: string; categoria: string };
type Props = {
    filtros: Filtro;
    gastos: Paginado<GastoFila>;
    total: string;
    por_categoria: { clave: string; texto: string; valor: number }[];
    categorias: CategoriaGasto[];
    proveedores: Opcion[];
    medios: Opcion[];
    ahora: string;
    /** Etapa 3A: alícuotas activas (vacío = sin la función). */
    alicuotas?: AlicuotaOpcion[];
    /** Divisas: cuentas activas (vacío = sin la función) y divisas con su valor cargado. */
    cuentas?: CuentaPagoOpcion[];
    divisas?: DivisaOpcion[];
    demo: boolean;
};

export default function Gastos({
    filtros,
    gastos,
    total,
    por_categoria,
    categorias,
    proveedores,
    medios,
    ahora,
    alicuotas = [],
    cuentas = [],
    divisas = [],
    demo,
}: Props) {
    const puede = usePuede();
    const [alta, setAlta] = useState(false);
    const [verCategorias, setVerCategorias] = useState(false);
    const [anular, setAnular] = useState<GastoFila | null>(null);
    const avatarActivo = Boolean(usePage().props.avatar?.activo);
    const [intervenir, setIntervenir] = useState<{ gasto: GastoFila; accion: AccionAvatar } | null>(null);
    const aplicar = (c: Partial<Filtro> & { page?: number }) =>
        router.get(route('panel.finanzas.gastos'), { ...filtros, ...c }, { preserveScroll: true, replace: true });
    const activas = categorias.filter((c) => c.activo).map((c) => ({ valor: String(c.id), texto: c.nombre }));

    return (
        <AdminLayout title="Gastos">
            <PestanasFinanzas actual="panel.finanzas.gastos" />
            <AvisoDemo demo={demo} />
            <AvisoExito />
            <SelectorPeriodo ruta="panel.finanzas.gastos" filtros={filtros}>
                <label className="col-span-2 text-xs text-gray-600 sm:col-span-1">
                    Categoría
                    <select value={filtros.categoria} onChange={(e) => aplicar({ categoria: e.target.value })} className={inputClase}>
                        <Opciones opciones={categorias.map((c) => ({ valor: String(c.id), texto: c.nombre }))} vacia="Todas" />
                    </select>
                </label>
            </SelectorPeriodo>

            <div className="mb-4 grid gap-4 lg:grid-cols-3">
                <Panel
                    titulo={`Gastos del período: ${moneda(total)}`}
                    ayuda="Sin los gastos anulados."
                    acciones={
                        <div className="flex flex-wrap gap-2">
                            {puede('finanzas.registrar') && (
                                <button type="button" className={botonPrimario} onClick={() => setAlta(true)}>
                                    <Plus className="size-4" aria-hidden /> Registrar gasto
                                </button>
                            )}
                            {puede('contabilidad.administrar') && (
                                <button type="button" className={botonSecundario} onClick={() => setVerCategorias(true)}>
                                    <Settings2 className="size-4" aria-hidden /> Categorías
                                </button>
                            )}
                        </div>
                    }
                >
                    {por_categoria.length === 0 ? (
                        <p className="text-sm text-gray-500">No hay gastos en el período.</p>
                    ) : (
                        <BarrasHorizontales filas={por_categoria} formato={(n) => moneda(n.toFixed(2))} />
                    )}
                </Panel>

                <div className="rounded-2xl border border-gray-200 bg-white lg:col-span-2">
                    {gastos.data.length === 0 ? (
                        <p className="p-6 text-center text-sm text-gray-500">No hay gastos con estos filtros.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {gastos.data.map((g) => (
                                <li
                                    key={g.id}
                                    className={`flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:justify-between ${g.anulado ? 'opacity-70' : ''}`}
                                >
                                    <div className="min-w-0">
                                        <p className={`text-sm font-medium text-gray-800 ${g.anulado ? 'line-through' : ''}`}>{g.descripcion}</p>
                                        <p className="text-xs text-gray-500">
                                            {g.fecha} · {g.categoria} · {g.medio}
                                            {g.proveedor && ` · ${g.proveedor}`}
                                            {g.comprobante_numero && ` · Comp. ${g.comprobante_numero}`}
                                            {g.usuario && ` · ${g.usuario}`}
                                        </p>
                                        {g.anulado && <p className="text-xs text-red-700">Anulado — {g.anulacion}</p>}
                                    </div>
                                    <div className="flex shrink-0 items-center gap-3">
                                        {g.comprobante && (
                                            <a
                                                href={route('panel.finanzas.gastos.comprobante', g.id)}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline"
                                            >
                                                <Paperclip className="size-3.5" aria-hidden /> Comprobante
                                            </a>
                                        )}
                                        <span className="text-right">
                                            <span className="block text-sm font-semibold text-red-700 tabular-nums">−{moneda(g.importe)}</span>
                                            {g.divisa && (
                                                <span className="block text-[11px] text-gray-500 tabular-nums">
                                                    {enMoneda(g.divisa.moneda, g.divisa.cantidad)} · cot. {moneda(g.divisa.cotizacion)}
                                                </span>
                                            )}
                                        </span>
                                        {avatarActivo && g.avatar && <AccionesAvatar gasto={g} onAccion={(accion) => setIntervenir({ gasto: g, accion })} />}
                                        {!avatarActivo && !g.anulado && puede('finanzas.anular') && (
                                            <button
                                                type="button"
                                                onClick={() => setAnular(g)}
                                                className="text-xs font-medium text-red-700 hover:underline"
                                            >
                                                Anular
                                            </button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    <Paginacion datos={gastos} onPagina={(page) => aplicar({ page })} />
                </div>
            </div>

            {alta && (
                <ModalGasto
                    categorias={activas}
                    proveedores={proveedores}
                    medios={medios}
                    cuentas={cuentas}
                    divisas={divisas}
                    ahora={ahora}
                    alicuotas={alicuotas}
                    onClose={() => setAlta(false)}
                />
            )}
            {verCategorias && <ModalCategorias categorias={categorias} onClose={() => setVerCategorias(false)} />}
            {intervenir && (
                <ModalAvatarGasto
                    {...intervenir}
                    categorias={activas}
                    proveedores={proveedores}
                    medios={medios}
                    ahora={ahora}
                    onClose={() => setIntervenir(null)}
                />
            )}
            {anular && (
                <ModalMotivo
                    abierto
                    titulo="Anular gasto"
                    url={route('panel.finanzas.gastos.anular', anular.id)}
                    boton="Anular gasto"
                    onClose={() => setAnular(null)}
                    texto={
                        <p>
                            «{anular.descripcion}» por {moneda(anular.importe)}. El gasto queda registrado como anulado y el dinero vuelve a la caja
                            con una reversión.
                        </p>
                    }
                />
            )}
        </AdminLayout>
    );
}

type AccionAvatar = 'editar' | 'anular' | 'recuperar' | 'historial';

/** MODO AVATAR: corregir, anular, recuperar y ver el historial de un gasto. */
function AccionesAvatar({ gasto, onAccion }: { gasto: GastoFila; onAccion: (a: AccionAvatar) => void }) {
    const av = gasto.avatar;
    if (!av) return null;
    const enlace = 'text-xs font-medium text-sky-700 hover:underline';
    return (
        <span className="flex items-center gap-2" title={av.bloqueo ?? undefined}>
            {!gasto.anulado && !av.bloqueo && (
                <button type="button" className={enlace} onClick={() => onAccion('editar')}>
                    Corregir
                </button>
            )}
            {!gasto.anulado && (
                <button type="button" className="text-xs font-medium text-red-700 hover:underline" onClick={() => onAccion('anular')}>
                    Anular (Avatar)
                </button>
            )}
            {gasto.anulado && av.recuperable && (
                <button type="button" className={enlace} onClick={() => onAccion('recuperar')}>
                    Recuperar
                </button>
            )}
            <button type="button" className={enlace} onClick={() => onAccion('historial')}>
                Historial
            </button>
        </span>
    );
}

type FilaHistorial = { id: number; gasto: number; fecha: string; usuario: string; operacion: string; campo: string | null; anterior: string | null; nuevo: string | null; motivo: string };

function ModalAvatarGasto({
    gasto,
    accion,
    categorias,
    proveedores,
    medios,
    ahora,
    onClose,
}: {
    gasto: GastoFila;
    accion: AccionAvatar;
    categorias: Opcion[];
    proveedores: Opcion[];
    medios: Opcion[];
    ahora: string;
    onClose: () => void;
}) {
    const av = gasto.avatar;
    const form = useForm({
        motivo: '',
        fecha: av?.fecha_edicion ?? ahora,
        categoria_id: av?.categoria_id ?? '',
        proveedor_id: av?.proveedor_id ?? '',
        descripcion: gasto.descripcion,
        importe: gasto.importe,
        medio: av?.medio_clave ?? '',
        comprobante_numero: gasto.comprobante_numero ?? '',
    });
    const [historial, setHistorial] = useState<FilaHistorial[] | null>(null);
    useEffect(() => {
        if (accion !== 'historial') return;
        fetch(route('panel.avatar.gasto.historial', gasto.id), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((r) => (r.ok ? r.json() : { historial: [] }))
            .then((r: { historial: FilaHistorial[] }) => setHistorial(r.historial));
    }, [accion, gasto.id]);

    const errores = Object.entries(form.errors).filter(([campo]) => campo !== 'motivo');
    const enviar = () => {
        const opciones = { preserveScroll: true, onSuccess: onClose };
        if (accion === 'editar') form.put(route('panel.avatar.gasto.editar', gasto.id), opciones);
        else form.post(route(accion === 'anular' ? 'panel.avatar.gasto.anular' : 'panel.avatar.gasto.recuperar', gasto.id), opciones);
    };
    const titulos = { editar: 'Corregir gasto', anular: 'Anular gasto', recuperar: 'Recuperar gasto', historial: 'Historial del gasto' };

    return (
        <Modal abierto titulo={`MODO AVATAR · ${titulos[accion]}`} onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p>
                    «{gasto.descripcion}» por {moneda(gasto.importe)}
                    {gasto.anulado && ' (anulado)'}.
                </p>
                {accion === 'historial' ? (
                    historial === null ? (
                        <p className="text-gray-500">Cargando…</p>
                    ) : historial.length === 0 ? (
                        <p className="text-gray-500">Este gasto no tiene intervenciones del MODO AVATAR.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {historial.map((h) => (
                                <li key={h.id} className="py-2">
                                    <p>
                                        <strong>{h.operacion}</strong> · gasto #{h.gasto}
                                        {h.campo && <> · {h.campo}</>}
                                        {(h.anterior !== null || h.nuevo !== null) && (
                                            <>
                                                : <span className="text-gray-500 line-through">{h.anterior ?? 'vacío'}</span> → {h.nuevo ?? 'vacío'}
                                            </>
                                        )}
                                    </p>
                                    <p className="text-xs text-gray-500">
                                        N.º {h.id} · {h.fecha} · {h.usuario} · Motivo: {h.motivo}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )
                ) : (
                    <>
                        {accion === 'editar' && (
                            <>
                                <p className="text-xs text-gray-600">
                                    El gasto original se anula (su salida de caja se revierte) y se registra otro con estos datos: no se borra ni se pierde nada.
                                </p>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Campo label="Categoría">
                                        <select value={form.data.categoria_id} onChange={(e) => form.setData('categoria_id', e.target.value)} className={inputClase}>
                                            <Opciones opciones={categorias.some((c) => c.valor === form.data.categoria_id) ? categorias : [{ valor: form.data.categoria_id, texto: gasto.categoria ?? '—' }, ...categorias]} />
                                        </select>
                                    </Campo>
                                    <Campo label="Importe">
                                        <input inputMode="decimal" value={form.data.importe} onChange={(e) => form.setData('importe', soloImporte(e.target.value))} className={inputClase} />
                                    </Campo>
                                </div>
                                <Campo label="Descripción">
                                    <input value={form.data.descripcion} onChange={(e) => form.setData('descripcion', e.target.value)} className={inputClase} maxLength={255} />
                                </Campo>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Campo label="Pagado con">
                                        <select value={form.data.medio} onChange={(e) => form.setData('medio', e.target.value)} className={inputClase}>
                                            <Opciones opciones={medios} />
                                        </select>
                                    </Campo>
                                    <Campo label="Fecha y hora">
                                        <input type="datetime-local" value={form.data.fecha} max={ahora} onChange={(e) => form.setData('fecha', e.target.value)} className={inputClase} />
                                    </Campo>
                                    <Campo label="Proveedor (opcional)">
                                        <select value={form.data.proveedor_id} onChange={(e) => form.setData('proveedor_id', e.target.value)} className={inputClase}>
                                            <Opciones opciones={proveedores} vacia="Ninguno" />
                                        </select>
                                    </Campo>
                                    <Campo label="N.º de comprobante (opcional)">
                                        <input value={form.data.comprobante_numero} onChange={(e) => form.setData('comprobante_numero', e.target.value)} className={inputClase} maxLength={60} />
                                    </Campo>
                                </div>
                            </>
                        )}
                        {accion === 'anular' && <p>El gasto queda anulado y el dinero vuelve a la caja con una reversión. Se puede recuperar.</p>}
                        {accion === 'recuperar' && <p>Se registra un gasto igual al anulado y el dinero vuelve a salir de la caja. El anulado queda como está, enlazado al nuevo.</p>}
                        <Campo label="Motivo (obligatorio)" error={form.errors.motivo}>
                            <textarea value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} rows={3} className={inputClase} />
                        </Campo>
                        {errores.map(([campo, mensaje]) => (
                            <p key={campo} className="text-xs text-red-600">
                                {mensaje}
                            </p>
                        ))}
                    </>
                )}
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        {accion === 'historial' ? 'Cerrar' : 'Cancelar'}
                    </button>
                    {accion !== 'historial' && (
                        <button type="button" onClick={enviar} disabled={form.processing || form.data.motivo.trim().length < 5} className={botonPrimario}>
                            {form.processing ? 'Guardando…' : titulos[accion]}
                        </button>
                    )}
                </div>
            </div>
        </Modal>
    );
}

function ModalGasto({
    categorias,
    proveedores,
    medios,
    cuentas,
    divisas,
    ahora,
    alicuotas,
    onClose,
}: {
    alicuotas: AlicuotaOpcion[];
    categorias: Opcion[];
    proveedores: Opcion[];
    medios: Opcion[];
    cuentas: CuentaPagoOpcion[];
    divisas: DivisaOpcion[];
    ahora: string;
    onClose: () => void;
}) {
    const form = useForm<{
        fecha: string;
        categoria_id: string;
        proveedor_id: string;
        descripcion: string;
        importe: string;
        medio: string;
        cuenta_financiera_id: string;
        importe_moneda: string;
        cotizacion: string;
        comprobante_numero: string;
        comprobante: File | null;
        alicuota_id: string;
        importe_modo: ModoImporte;
    }>({
        fecha: ahora,
        categoria_id: categorias[0]?.valor ?? '',
        proveedor_id: '',
        descripcion: '',
        importe: '',
        medio: medios[0]?.valor ?? '',
        cuenta_financiera_id: '',
        importe_moneda: '',
        cotizacion: '',
        comprobante_numero: '',
        comprobante: null,
        alicuota_id: '',
        importe_modo: '',
    });
    const enviar = () => form.post(route('panel.finanzas.gastos.store'), { preserveScroll: true, forceFormData: true, onSuccess: onClose });
    const divisa = divisaDePago(cuentas, form.data.cuenta_financiera_id);
    return (
        <Modal abierto titulo="Registrar gasto" onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Categoría" error={form.errors.categoria_id}>
                        <select value={form.data.categoria_id} onChange={(e) => form.setData('categoria_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={categorias} />
                        </select>
                    </Campo>
                    <CuentaPago
                        cuentas={cuentas}
                        medios={medios}
                        divisas={divisas}
                        valor={form.data}
                        errores={form.errors}
                        onChange={(v) =>
                            form.setData((d) => ({
                                ...d,
                                ...v,
                                // En divisa el gasto va sin desglose de impuestos.
                                ...(divisaDePago(cuentas, v.cuenta_financiera_id ?? d.cuenta_financiera_id) ? { alicuota_id: '', importe_modo: '' as ModoImporte } : {}),
                            }))
                        }
                    />
                </div>
                {!divisa && (
                    <DesgloseImpuesto
                        alicuotas={alicuotas}
                        valor={{ alicuota_id: form.data.alicuota_id, importe_modo: form.data.importe_modo }}
                        onChange={(v) => form.setData((d) => ({ ...d, ...v }))}
                        base={centavos(importeDesdeEntrada(form.data.importe) ?? '0')}
                        errores={{ alicuota_id: form.errors.alicuota_id, importe_modo: form.errors.importe_modo }}
                        nombreImporte="el importe del gasto"
                    />
                )}
                <Campo label="Descripción" error={form.errors.descripcion}>
                    <input
                        value={form.data.descripcion}
                        onChange={(e) => form.setData('descripcion', e.target.value)}
                        className={inputClase}
                        maxLength={255}
                    />
                </Campo>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Fecha y hora" error={form.errors.fecha}>
                        <input
                            type="datetime-local"
                            value={form.data.fecha}
                            max={ahora}
                            onChange={(e) => form.setData('fecha', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Proveedor (opcional)" error={form.errors.proveedor_id}>
                        <select value={form.data.proveedor_id} onChange={(e) => form.setData('proveedor_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={proveedores} vacia="Ninguno" />
                        </select>
                    </Campo>
                    <Campo label="N.º de comprobante (opcional)" error={form.errors.comprobante_numero}>
                        <input
                            value={form.data.comprobante_numero}
                            onChange={(e) => form.setData('comprobante_numero', e.target.value)}
                            className={inputClase}
                            maxLength={60}
                        />
                    </Campo>
                </div>
                <Campo label="Comprobante (opcional)" ayuda="PDF o foto, hasta 5 MB." error={form.errors.comprobante}>
                    <input
                        type="file"
                        accept=".pdf,image/jpeg,image/png,image/webp"
                        onChange={(e) => form.setData('comprobante', e.target.files?.[0] ?? null)}
                        className="block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-sm file:font-medium"
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={enviar} disabled={form.processing || eleccionIncompleta({ alicuota_id: form.data.alicuota_id, importe_modo: form.data.importe_modo })} className={botonPrimario}>
                        {form.processing ? 'Guardando…' : 'Registrar gasto'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalCategorias({ categorias, onClose }: { categorias: CategoriaGasto[]; onClose: () => void }) {
    const nueva = useForm({ nombre: '' });
    return (
        <Modal abierto titulo="Categorías de gasto" onClose={onClose}>
            <div className="space-y-4">
                <p className="text-xs text-gray-600">
                    Cada categoría tiene su cuenta de gastos en la contabilidad. Las desactivadas no se ofrecen al cargar un gasto.
                </p>
                <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                    {categorias.map((c) => (
                        <FilaCategoria key={c.id} categoria={c} />
                    ))}
                </ul>
                <div className="flex items-end gap-2">
                    <Campo label="Nueva categoría" error={nueva.errors.nombre} className="flex-1">
                        <input
                            value={nueva.data.nombre}
                            onChange={(e) => nueva.setData('nombre', e.target.value)}
                            className={inputClase}
                            maxLength={60}
                        />
                    </Campo>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={nueva.processing || nueva.data.nombre.trim().length < 3}
                        onClick={() => nueva.post(route('panel.finanzas.categorias.store'), { preserveScroll: true, onSuccess: () => nueva.reset() })}
                    >
                        Agregar
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function FilaCategoria({ categoria }: { categoria: CategoriaGasto }) {
    const form = useForm({ nombre: categoria.nombre, activo: categoria.activo });
    const guardar = (activo: boolean) => {
        form.transform((d) => ({ ...d, activo }));
        form.put(route('panel.finanzas.categorias.update', categoria.id), { preserveScroll: true });
    };
    return (
        <li className="flex flex-wrap items-center gap-2 px-3 py-2">
            <input
                value={form.data.nombre}
                onChange={(e) => form.setData('nombre', e.target.value)}
                className={`${inputClase} h-9 flex-1`}
                aria-label="Nombre"
            />
            {form.data.nombre !== categoria.nombre && (
                <button type="button" className={botonSecundario} onClick={() => guardar(form.data.activo)} disabled={form.processing}>
                    Guardar
                </button>
            )}
            <button
                type="button"
                onClick={() => guardar(!categoria.activo)}
                disabled={form.processing}
                className={`rounded-full px-2.5 py-1 text-xs font-medium ${categoria.activo ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-600'}`}
                aria-pressed={categoria.activo}
            >
                {categoria.activo ? 'Activa' : 'Inactiva'}
            </button>
            {form.errors.nombre && <span className="w-full text-xs text-red-600">{form.errors.nombre}</span>}
        </li>
    );
}
