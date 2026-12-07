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
import { Dato, ErroresForm, Select, Tarjeta, areaClase } from '@/components/ordenes/comun';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import { usePuede } from '@/lib/permisos';
import type { OpcionesOrden, OrdenDetalle, ProductoOpcion } from '@/types/operaciones';

type Props = { orden: OrdenDetalle; opciones: OpcionesOrden; cerrada: boolean };

const ESTADOS_REPUESTOS = ['en_diagnostico', 'esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'en_control_calidad'];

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
                        <Dato label="Diagnóstico">{ultimo.diagnostico}</Dato>
                        <Dato label="Falla encontrada">{ultimo.falla_encontrada}</Dato>
                        <Dato label="Causa probable">{ultimo.causa_probable}</Dato>
                        <Dato label="Mediciones">{ultimo.mediciones}</Dato>
                        <Dato label="Procedimiento propuesto">{ultimo.procedimiento}</Dato>
                        <Dato label="Repuestos necesarios">{ultimo.repuestos_necesarios}</Dato>
                        <Dato label="Observaciones">{ultimo.observaciones}</Dato>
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
    const { data, setData, post, processing, errors } = useForm({
        diagnostico: previo?.diagnostico ?? '',
        falla_encontrada: previo?.falla_encontrada ?? '',
        causa_probable: previo?.causa_probable ?? '',
        mediciones: previo?.mediciones ?? '',
        procedimiento: previo?.procedimiento ?? '',
        repuestos_necesarios: previo?.repuestos_necesarios ?? '',
        observaciones: previo?.observaciones ?? '',
        tecnico_id: orden.tecnico_id ? String(orden.tecnico_id) : '',
    });
    const campos: [keyof typeof data, string][] = [
        ['diagnostico', 'Diagnóstico'],
        ['falla_encontrada', 'Falla encontrada'],
        ['causa_probable', 'Causa probable'],
        ['mediciones', 'Mediciones o pruebas realizadas'],
        ['procedimiento', 'Procedimiento propuesto'],
        ['repuestos_necesarios', 'Repuestos necesarios'],
        ['observaciones', 'Observaciones'],
    ];
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.diagnostico', orden.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo="Diagnóstico técnico" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-3">
                {campos.map(([c, t]) => (
                    <Campo key={c} label={t} error={(errors as Record<string, string>)[c]}>
                        <textarea
                            value={data[c]}
                            onChange={(e) => setData(c, e.target.value)}
                            rows={c === 'diagnostico' ? 3 : 2}
                            className={areaClase}
                        />
                    </Campo>
                ))}
                <Campo label="Técnico" error={errors.tecnico_id}>
                    <Select
                        valor={data.tecnico_id}
                        onChange={(v) => setData('tecnico_id', v)}
                        opciones={[{ valor: '', texto: 'Yo' }, ...opciones.tecnicos]}
                    />
                </Campo>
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
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (automatico) transform((d) => ({ ...d, reparacion_minutos: null }));
        put(route('panel.ordenes.reparacion', orden.id), { preserveScroll: true });
    };

    return (
        <Tarjeta id="reparacion" titulo="Reparación">
            <form onSubmit={enviar} className="space-y-3">
                <Campo label="Trabajo realizado" error={errors.reparacion_trabajo}>
                    <textarea
                        value={data.reparacion_trabajo}
                        onChange={(e) => setData('reparacion_trabajo', e.target.value)}
                        rows={3}
                        disabled={cerrada}
                        className={areaClase}
                    />
                </Campo>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
                    <Campo label="Inicio" error={errors.reparacion_inicio}>
                        <input
                            type="datetime-local"
                            value={data.reparacion_inicio}
                            onChange={(e) => setData('reparacion_inicio', e.target.value)}
                            disabled={cerrada}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Fin" error={errors.reparacion_fin}>
                        <input
                            type="datetime-local"
                            value={data.reparacion_fin}
                            onChange={(e) => setData('reparacion_fin', e.target.value)}
                            disabled={cerrada}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo
                        label="Minutos trabajados"
                        ayuda={automatico ? 'Se calculan solos con el reloj de la orden.' : undefined}
                        error={errors.reparacion_minutos}
                    >
                        <input
                            type="number"
                            min={0}
                            value={automatico ? String(Math.floor((orden.reloj?.trabajado ?? 0) / 60)) : data.reparacion_minutos}
                            onChange={(e) => setData('reparacion_minutos', e.target.value)}
                            disabled={cerrada || automatico}
                            readOnly={automatico}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Técnico" error={errors.reparacion_tecnico_id}>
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
                <Campo label="Observaciones técnicas" error={errors.reparacion_observaciones}>
                    <textarea
                        value={data.reparacion_observaciones}
                        onChange={(e) => setData('reparacion_observaciones', e.target.value)}
                        rows={2}
                        disabled={cerrada}
                        className={areaClase}
                    />
                </Campo>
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
    // Etapa 16A: usar y devolver repuestos exige "ordenes.trabajar".
    const trabaja = usePuede()('ordenes.trabajar');
    const habilitado = trabaja && ESTADOS_REPUESTOS.includes(orden.estado);

    return (
        <Tarjeta
            id="repuestos"
            titulo="Repuestos utilizados"
            acciones={
                habilitado && (
                    <button type="button" onClick={() => setAbierto(true)} className={botonPrimario}>
                        + Usar repuesto
                    </button>
                )
            }
        >
            {!habilitado && orden.repuestos.length === 0 && (
                <p className="text-sm text-gray-500">Los repuestos se registran durante el diagnóstico o la reparación.</p>
            )}
            {orden.repuestos.length > 0 && (
                <ul className="divide-y divide-gray-100">
                    {orden.repuestos.map((r) => (
                        <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                            <span>
                                <span className={r.estado === 'devuelto' ? 'text-gray-400 line-through' : 'font-medium text-gray-800'}>
                                    {r.cantidad} × {r.descripcion}
                                </span>
                                <span className="block text-xs text-gray-500">
                                    {r.inventario ? 'Del inventario (stock descontado)' : 'Registrado sin inventario'} · {r.usuario} · {r.fecha}
                                </span>
                                {r.estado === 'devuelto' && (
                                    <span className="block text-xs font-medium text-gray-600">
                                        Devuelto{r.inventario && ' al stock'}: {r.motivo_devolucion}
                                    </span>
                                )}
                            </span>
                            {trabaja && r.estado === 'usado' && orden.estado !== 'entregado' && (
                                <button type="button" onClick={() => setDevolviendo(r.id)} className={botonSecundario}>
                                    Devolver
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {abierto && <UsarRepuesto orden={orden} onClose={() => setAbierto(false)} />}
            {devolviendo !== null && <DevolverRepuesto orden={orden} repuestoId={devolviendo} onClose={() => setDevolviendo(null)} />}
        </Tarjeta>
    );
}

function UsarRepuesto({ orden, onClose }: { orden: OrdenDetalle; onClose: () => void }) {
    const [producto, setProducto] = useState<ProductoOpcion | null>(null);
    const [libre, setLibre] = useState(false);
    const { data, setData, post, processing, errors, transform } = useForm({ articulo_inventario_id: '', descripcion: '', cantidad: '1' });
    transform((d) => (libre ? { ...d, articulo_inventario_id: '' } : { ...d, descripcion: '' }));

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
                {!libre && <p className="text-xs text-gray-600">Al confirmar se descuenta del stock y queda el movimiento asociado a esta orden.</p>}
                <ErroresForm errores={{ a: errors.articulo_inventario_id }} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || (!libre && !producto)} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Confirmar uso'}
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
                <Campo label="Motivo" error={errors.motivo}>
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
        <Tarjeta id="fotos" titulo="Fotos (privadas)">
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
