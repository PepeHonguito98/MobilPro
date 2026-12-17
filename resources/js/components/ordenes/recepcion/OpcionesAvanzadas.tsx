/** Recepción: contenido de «Opciones avanzadas». Todo opcional. */
import { botonSecundario, Campo, inputClase } from '@/components/clientes/ui';
import AccesoDispositivo from '@/components/ordenes/AccesoDispositivo';
import type { CamposRecepcion, Datos } from '@/components/ordenes/recepcion/datos';
import { Bloque, Opcion, Select, Subtitulo } from '@/components/ordenes/recepcion/piezas';
import { Color } from '@/components/ordenes/recepcion/SelectorColor';
import { Entrega } from '@/components/ordenes/recepcion/SelectorEntrega';

type Props = {
    campos: CamposRecepcion;
    /** El tipo de equipo se identifica por número de serie (no por IMEI). */
    porSerie: boolean;
    errorAcceso: string | null;
};

export function OpcionesAvanzadas({ campos, porSerie, errorAcceso }: Props) {
    const { opciones, data, cambiar, poner, err, marca } = campos;
    /** Cambia un campo sin tocar su error. */
    const setData = <K extends keyof Datos>(campo: K, valor: Datos[K]) => cambiar((d) => ({ ...d, [campo]: valor }));

    const setChecklist = (i: number, campo: 'resultado' | 'observacion', valor: string) =>
        setData(
            'checklist',
            data.checklist.map((c, j) => (j === i ? { ...c, [campo]: valor } : c)),
        );

    const agregarAccesorio = (nombre = '') => {
        if (nombre && data.accesorios.some((a) => a.nombre === nombre)) {
            return;
        }
        setData('accesorios', [...data.accesorios, { nombre, cantidad: 1, observacion: '' }]);
    };

    return (
        <div className="space-y-5 border-t border-gray-100 px-4 py-4 sm:px-5">
            <Bloque plano titulo="Recepción">
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <p className="mb-2 text-sm font-medium text-gray-700">Elementos recibidos</p>
                        <div className="space-y-2">
                            {opciones.elementos.map((el) => {
                                const campo = el.valor as 'porta_sim' | 'chip_memoria' | 'funda';
                                return (
                                    <div key={el.valor} data-campo={campo} className={marca(campo, 'px-1 py-0.5')}>
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="text-sm text-gray-700">¿Con {el.texto.toLowerCase()}?</span>
                                            <div
                                                role="radiogroup"
                                                aria-label={`¿Con ${el.texto.toLowerCase()}?`}
                                                className="flex gap-1.5"
                                            >
                                                {(['si', 'no'] as const).map((v) => (
                                                    <Opcion key={v} activo={data[campo] === v} onClick={() => poner(campo, v)} chico>
                                                        {v === 'si' ? 'Sí' : 'No'}
                                                    </Opcion>
                                                ))}
                                            </div>
                                        </div>
                                        {err[campo] && <p className="text-right text-xs text-red-500">{err[campo]}</p>}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                    <div data-campo="estado_encendido" className={marca('estado_encendido', 'px-1 py-0.5')}>
                        <p className="mb-2 text-sm font-medium text-gray-700">¿Enciende?</p>
                        <div role="radiogroup" aria-label="¿Enciende?" className="flex gap-1.5">
                            {opciones.encendido_recepcion.map((o) => (
                                <Opcion
                                    key={o.valor}
                                    activo={data.estado_encendido === o.valor}
                                    onClick={() => poner('estado_encendido', o.valor)}
                                >
                                    {o.texto}
                                </Opcion>
                            ))}
                        </div>
                        <p className="mt-2 text-xs font-medium text-amber-700">⚠ Esta acción implica responsabilidades.</p>
                        {err.estado_encendido && <p className="mt-1 text-xs text-red-500">{err.estado_encendido}</p>}
                        {opciones.riesgo_apagado && (
                            <label className="mt-3 flex cursor-pointer items-center gap-2 text-sm font-medium text-gray-700">
                                <input
                                    type="checkbox"
                                    checked={data.acepta_riesgo_apagado}
                                    onChange={(e) => poner('acepta_riesgo_apagado', e.target.checked)}
                                    className="size-4 accent-amber-600"
                                />
                                Acepta riesgos de apagado
                            </label>
                        )}
                    </div>
                </div>
            </Bloque>
            <Bloque plano titulo="Entrega estimada" ayuda="Opcional.">
                <div data-campo="fecha_estimada" className={marca('fecha_estimada')}>
                    <Entrega
                        valor={data.fecha_estimada}
                        onChange={(v) => poner('fecha_estimada', v)}
                        horarios={opciones.horarios}
                        error={err.fecha_estimada}
                    />
                </div>
            </Bloque>
            <Bloque
                plano
                titulo="Acceso al dispositivo"
                ayuda="Cómo se desbloquea para probarlo. Si el cliente no lo da, elegí «No proporcionado»."
            >
                <div data-campo="desbloqueo" className={marca('desbloqueo')}>
                    <AccesoDispositivo
                        opciones={opciones.desbloqueo}
                        metodo={data.desbloqueo}
                        valor={data.credencial_valor}
                        consentimiento={data.credencial_consentimiento}
                        onMetodo={(m) => setData('desbloqueo', m)}
                        onValor={(v) => setData('credencial_valor', v)}
                        onConsentimiento={(c) => setData('credencial_consentimiento', c)}
                        errores={{
                            metodo: err.desbloqueo,
                            valor: errorAcceso ?? err.credencial_valor,
                            consentimiento: err.credencial_consentimiento,
                        }}
                    />
                </div>
            </Bloque>
            <div data-campo="avanzados_generales" className={marca('avanzados_generales', 'grid grid-cols-1 gap-3 sm:grid-cols-3')}>
                <Campo label="Técnico asignado" error={err.tecnico_id}>
                    <Select
                        valor={data.tecnico_id}
                        onChange={(v) => poner('tecnico_id', v)}
                        opciones={[{ valor: '', texto: 'Sin asignar' }, ...opciones.tecnicos]}
                    />
                </Campo>
                <Campo label="Avisarle por" error={err.medio_comunicacion}>
                    <Select
                        valor={data.medio_comunicacion}
                        onChange={(v) => poner('medio_comunicacion', v)}
                        opciones={[{ valor: '', texto: 'Sin preferencia' }, ...opciones.medios_comunicacion]}
                    />
                </Campo>
                <Campo label="Ingreso" ayuda="Ahora, salvo que lo cambies." error={err.fecha_ingreso}>
                    <input
                        type="datetime-local"
                        value={data.fecha_ingreso}
                        onChange={(e) => poner('fecha_ingreso', e.target.value)}
                        className={inputClase}
                    />
                </Campo>
            </div>
            <div data-campo="observaciones_recepcion" className={marca('observaciones_recepcion')}>
                <Campo
                    label="Observaciones de recepción"
                    ayuda="Lo que ves al recibirlo (marcas, faltantes…). No es el diagnóstico."
                    error={err.observaciones_recepcion}
                >
                    <textarea
                        value={data.observaciones_recepcion}
                        onChange={(e) => poner('observaciones_recepcion', e.target.value)}
                        rows={2}
                        className={`${inputClase} h-auto py-2`}
                    />
                </Campo>
            </div>
            <div data-campo="color" className={marca('color')}>
                <Color colores={opciones.colores} valor={data.color} onChange={(v) => poner('color', v)} error={err.color} />
            </div>
            <div data-campo="identificacion" className={marca('identificacion')}>
                <Subtitulo>Identificación de la unidad</Subtitulo>
                {porSerie && <p className="mb-2 text-xs text-gray-500">Este tipo de equipo se identifica por número de serie.</p>}
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    {porSerie && (
                        <Campo label="Número de serie" error={err.serie}>
                            <input value={data.serie} onChange={(e) => poner('serie', e.target.value)} className={inputClase} />
                        </Campo>
                    )}
                    {(!porSerie || data.imei1 !== '' || data.imei2 !== '') && (
                        <>
                            <Campo label="IMEI 1" error={err.imei1}>
                                <input
                                    value={data.imei1}
                                    onChange={(e) => poner('imei1', e.target.value)}
                                    inputMode="numeric"
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="IMEI 2" error={err.imei2}>
                                <input
                                    value={data.imei2}
                                    onChange={(e) => poner('imei2', e.target.value)}
                                    inputMode="numeric"
                                    className={inputClase}
                                />
                            </Campo>
                        </>
                    )}
                    {!porSerie && (
                        <Campo label="Número de serie" error={err.serie}>
                            <input value={data.serie} onChange={(e) => poner('serie', e.target.value)} className={inputClase} />
                        </Campo>
                    )}
                    <Campo
                        label="Otra identificación"
                        ayuda="Etiqueta, marca física…"
                        error={err.identificacion_adicional}
                        className="sm:col-span-3"
                    >
                        <input
                            value={data.identificacion_adicional}
                            onChange={(e) => poner('identificacion_adicional', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Observaciones de identificación" error={err.observaciones_identificacion} className="sm:col-span-3">
                        <input
                            value={data.observaciones_identificacion}
                            onChange={(e) => poner('observaciones_identificacion', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                </div>
            </div>
            <div data-campo="detalles_falla" className={marca('detalles_falla')}>
                <Subtitulo>Detalles de la falla</Subtitulo>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <Campo label="¿Desde cuándo?" error={err.falla_desde}>
                        <input
                            value={data.falla_desde}
                            onChange={(e) => poner('falla_desde', e.target.value)}
                            placeholder="Ej.: desde ayer"
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Antecedentes" ayuda="Golpes, humedad, reparaciones anteriores." error={err.antecedentes}>
                        <input value={data.antecedentes} onChange={(e) => poner('antecedentes', e.target.value)} className={inputClase} />
                    </Campo>
                    <Campo label="Estado general" error={err.estado_general}>
                        <input
                            value={data.estado_general}
                            onChange={(e) => poner('estado_general', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                </div>
            </div>
            <div data-campo="checklist" className={marca('checklist')}>
                <Subtitulo>Checklist de ingreso</Subtitulo>
                <div className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                    {data.checklist.map((c, i) => (
                        <div key={c.item} className="grid grid-cols-1 gap-2 px-3 py-2 sm:grid-cols-[1fr_11rem_1fr] sm:items-center">
                            <span className="text-sm text-gray-700">{opciones.checklist[i]?.texto}</span>
                            <select
                                value={c.resultado}
                                onChange={(e) => setChecklist(i, 'resultado', e.target.value)}
                                aria-label={`Resultado: ${opciones.checklist[i]?.texto}`}
                                className={`${inputClase} h-9`}
                            >
                                {opciones.resultados_checklist.map((r) => (
                                    <option key={r.valor} value={r.valor}>
                                        {r.texto}
                                    </option>
                                ))}
                            </select>
                            <input
                                value={c.observacion}
                                onChange={(e) => setChecklist(i, 'observacion', e.target.value)}
                                placeholder="Observación"
                                aria-label={`Observación: ${opciones.checklist[i]?.texto}`}
                                className={`${inputClase} h-9`}
                            />
                        </div>
                    ))}
                </div>
                <Campo label="Observaciones del checklist" error={err.checklist_observaciones} className="mt-3">
                    <input
                        value={data.checklist_observaciones}
                        onChange={(e) => poner('checklist_observaciones', e.target.value)}
                        className={inputClase}
                    />
                </Campo>
            </div>
            <div data-campo="danos" className={marca('danos')}>
                <Subtitulo>Daños visibles</Subtitulo>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    {opciones.danos.map((d) => (
                        <label key={d.valor} className="flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={data.danos.includes(d.valor)}
                                onChange={(e) =>
                                    setData(
                                        'danos',
                                        e.target.checked ? [...data.danos, d.valor] : data.danos.filter((x) => x !== d.valor),
                                    )
                                }
                                className="size-4 rounded border-gray-300"
                            />
                            {d.texto}
                        </label>
                    ))}
                </div>
                <Campo label="Detalle de los daños" error={err.danos_observaciones} className="mt-3">
                    <input
                        value={data.danos_observaciones}
                        onChange={(e) => poner('danos_observaciones', e.target.value)}
                        className={inputClase}
                    />
                </Campo>
                <p className="mt-1 text-xs text-gray-500">Las fotos se agregan desde la ficha de la orden, una vez creada.</p>
            </div>
            <div data-campo="accesorios" className={marca('accesorios')}>
                <Subtitulo>Otros accesorios</Subtitulo>
                <div className="flex flex-wrap gap-2">
                    {opciones.accesorios.map((a) => (
                        <button
                            key={a}
                            type="button"
                            onClick={() => agregarAccesorio(a)}
                            disabled={data.accesorios.some((x) => x.nombre === a)}
                            className="rounded-full border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                        >
                            + {a}
                        </button>
                    ))}
                    <button
                        type="button"
                        onClick={() => agregarAccesorio()}
                        className="rounded-full border border-dashed border-gray-400 px-3 py-1 text-xs font-medium text-gray-700"
                    >
                        + Otro
                    </button>
                </div>
                {err.accesorios && <p className="mt-1 text-xs text-red-500">{err.accesorios}</p>}
                {data.accesorios.length > 0 && (
                    <div className="mt-3 space-y-2">
                        {data.accesorios.map((a, i) => (
                            <div key={i} className="grid grid-cols-[1fr_5rem_auto] gap-2 sm:grid-cols-[1fr_5rem_1fr_auto]">
                                <input
                                    value={a.nombre}
                                    onChange={(e) =>
                                        setData(
                                            'accesorios',
                                            data.accesorios.map((x, j) => (j === i ? { ...x, nombre: e.target.value } : x)),
                                        )
                                    }
                                    placeholder="Accesorio"
                                    aria-label="Accesorio"
                                    className={inputClase}
                                />
                                <input
                                    type="number"
                                    min={1}
                                    value={a.cantidad}
                                    onChange={(e) =>
                                        setData(
                                            'accesorios',
                                            data.accesorios.map((x, j) =>
                                                j === i ? { ...x, cantidad: Number(e.target.value) || 1 } : x,
                                            ),
                                        )
                                    }
                                    aria-label="Cantidad"
                                    className={inputClase}
                                />
                                <input
                                    value={a.observacion}
                                    onChange={(e) =>
                                        setData(
                                            'accesorios',
                                            data.accesorios.map((x, j) => (j === i ? { ...x, observacion: e.target.value } : x)),
                                        )
                                    }
                                    placeholder="Observación"
                                    aria-label="Observación del accesorio"
                                    className={`${inputClase} hidden sm:block`}
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        setData(
                                            'accesorios',
                                            data.accesorios.filter((_, j) => j !== i),
                                        )
                                    }
                                    className={botonSecundario}
                                    aria-label={`Quitar ${a.nombre || 'accesorio'}`}
                                >
                                    ✕
                                </button>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
}
