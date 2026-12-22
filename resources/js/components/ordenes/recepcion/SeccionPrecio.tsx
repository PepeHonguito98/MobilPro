/** Recepción: recuadro «Precio», con modalidad, autorización y seña. */
import { Campo, inputClase } from '@/components/clientes/ui';
import type { CamposRecepcion } from '@/components/ordenes/recepcion/datos';
import { Bloque, Desplegable, Importe, Opcion } from '@/components/ordenes/recepcion/piezas';
import { importe } from '@/components/ordenes/recepcion/precio';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

type Props = {
    campos: CamposRecepcion;
    puedeCobrar: boolean;
    tipoOrden: 'cotizar' | 'autorizada';
    onTipoOrden: (tipo: 'cotizar' | 'autorizada') => void;
    /** Precio informado, en palabras. */
    texto: string;
    abierto: boolean;
    onAbrir: (abierto: boolean) => void;
    onIrA: (ancla: string) => void;
    /** O4: precio de la lista de reparaciones para los tipos de trabajo elegidos (null = sin precio de lista). */
    sugerido?: PrecioSugerido | null;
};

export type PrecioSugerido = { total: string; detalle: { tipo: string; precio: string; del_modelo: boolean }[]; sin_precio: string[] };

export function SeccionPrecio({ campos, puedeCobrar, tipoOrden, onTipoOrden, texto, abierto, onAbrir, onIrA, sugerido = null }: Props) {
    const { opciones, data, cambiar, poner, clearErrors, err, marca } = campos;

    return (
        <Bloque titulo="Precio" ayuda="Vacío: a cotizar con el diagnóstico. Con precio fijo, el cliente ya aceptó.">
            <div data-campo="precio_desde" className={marca('precio_desde')}>
                {data.precio_modalidad === 'rango' || data.precio_modalidad === 'maximo' ? (
                    <p className="text-sm text-gray-700">
                        <span className="font-semibold">{texto}</span>{' '}
                        <button type="button" onClick={() => onIrA('precio_avanzado')} className="font-medium text-brand-600 underline">
                            Cambiar
                        </button>
                    </p>
                ) : (
                    <Importe
                        valor={data.precio_modalidad === 'fijo' ? data.precio_desde : ''}
                        onChange={(v) => {
                            cambiar((d) => ({ ...d, precio_desde: v, precio_modalidad: v.trim() === '' ? 'cotizar' : 'fijo' }));
                            clearErrors('precio_desde');
                        }}
                        error={err.precio_desde}
                        etiqueta="Precio"
                    />
                )}
            </div>
            {sugerido && (
                <div className="mt-2 rounded-lg border border-brand-200 bg-brand-50/40 px-3 py-2 text-sm">
                    <p className="text-gray-800">
                        Precio de lista: <span className="font-semibold">{moneda(sugerido.total)}</span>
                        {sugerido.detalle.length > 1 && (
                            <span className="text-gray-600"> ({sugerido.detalle.map((d) => `${d.tipo} ${moneda(d.precio)}`).join(' + ')})</span>
                        )}
                        {sugerido.detalle.some((d) => d.del_modelo) && <span className="text-gray-500"> · precio de este modelo</span>}
                        {(data.precio_modalidad !== 'fijo' || data.precio_desde !== sugerido.total.replace('.', ',').replace(/,00$/, '')) && (
                            <button
                                type="button"
                                onClick={() => {
                                    cambiar((d) => ({ ...d, precio_desde: sugerido.total.replace('.', ',').replace(/,00$/, ''), precio_modalidad: 'fijo' }));
                                    clearErrors('precio_desde');
                                }}
                                className="ml-2 font-medium text-brand-700 underline"
                            >
                                Usar
                            </button>
                        )}
                    </p>
                    {sugerido.sin_precio.length > 0 && (
                        <p className="text-xs text-amber-800">Sin precio de lista: {sugerido.sin_precio.join(', ')} (no está sumado).</p>
                    )}
                </div>
            )}
            <p className="mt-2 text-sm font-semibold text-gray-800">
                {tipoOrden === 'autorizada' || data.precio_modalidad === 'fijo' ? 'Reparación autorizada' : 'Diagnóstico y cotización'}
                <span className="ml-1 font-normal text-gray-500">
                    {tipoOrden === 'autorizada' || data.precio_modalidad === 'fijo'
                        ? '· el técnico repara sin esperar otra aprobación.'
                        : '· el técnico diagnostica y cotiza; no repara sin aprobación.'}
                </span>
            </p>
            <Desplegable
                abierto={abierto}
                onToggle={() => onAbrir(!abierto)}
                titulo={puedeCobrar ? 'Aproximado, máximo, autorización y seña (opcional)' : 'Aproximado, máximo y autorización (opcional)'}
                resumen={[
                    data.precio_modalidad === 'rango' || data.precio_modalidad === 'maximo' ? texto : '',
                    tipoOrden === 'autorizada' ? 'Autorizada' : '',
                    (importe(data.pago_inicial_importe) ?? 0) > 0 ? `Seña $ ${data.pago_inicial_importe}` : '',
                ]
                    .filter(Boolean)
                    .join(' · ')}
                conError={Boolean(
                    err.precio_hasta ||
                    err.autorizacion_previa_importe ||
                    err.autorizacion_previa_detalle ||
                    err.pago_inicial_importe ||
                    err.pago_inicial_medio,
                )}
            >
                <div data-campo="precio_avanzado" className={marca('precio_avanzado')}>
                    <p className="mb-1.5 text-sm font-medium text-gray-700">Cómo se informa el precio</p>
                    <div role="radiogroup" aria-label="Modalidad del precio" className="flex flex-wrap gap-2">
                        {opciones.precio_modalidades.map((m) => (
                            <Opcion
                                key={m.valor}
                                activo={data.precio_modalidad === m.valor}
                                onClick={() => cambiar((d) => ({ ...d, precio_modalidad: m.valor }))}
                            >
                                {m.valor === 'cotizar'
                                    ? 'A cotizar'
                                    : m.valor === 'fijo'
                                      ? 'Fijo'
                                      : m.valor === 'rango'
                                        ? 'Aproximado'
                                        : 'Máximo'}
                            </Opcion>
                        ))}
                    </div>
                    {data.precio_modalidad === 'fijo' && <p className="mt-2 text-xs text-gray-500">Cargá el importe arriba, en «Precio».</p>}
                    {(data.precio_modalidad === 'rango' || data.precio_modalidad === 'maximo') && (
                        <div className="mt-3 flex flex-wrap items-start gap-2 text-sm text-gray-700">
                            {data.precio_modalidad === 'rango' && <span className="pt-2.5">Entre</span>}
                            {data.precio_modalidad === 'maximo' && <span className="pt-2.5">Hasta</span>}
                            {data.precio_modalidad !== 'maximo' && (
                                <div>
                                    <Importe
                                        valor={data.precio_desde}
                                        onChange={(v) => poner('precio_desde', v)}
                                        error={err.precio_desde}
                                        etiqueta="Importe"
                                    />
                                </div>
                            )}
                            {data.precio_modalidad === 'rango' && <span className="pt-2.5">y</span>}
                            <div>
                                <Importe
                                    valor={data.precio_hasta}
                                    onChange={(v) => poner('precio_hasta', v)}
                                    error={err.precio_hasta}
                                    etiqueta={data.precio_modalidad === 'rango' ? 'Hasta' : 'Importe máximo'}
                                />
                            </div>
                        </div>
                    )}
                    {texto && data.precio_modalidad !== 'fijo' && (
                        <p className="mt-2 text-sm font-semibold text-brand-700">{texto}</p>
                    )}
                </div>
                {data.precio_modalidad !== 'fijo' && (
                    <div data-campo="autorizacion" className={marca('autorizacion', 'mt-4 border-t border-gray-100 pt-3')}>
                        <p className="mb-1.5 text-sm font-medium text-gray-700">Tipo de orden</p>
                        <div role="radiogroup" aria-label="Tipo de orden" className="flex flex-wrap gap-2">
                            <Opcion activo={tipoOrden === 'cotizar'} onClick={() => onTipoOrden('cotizar')}>
                                Diagnóstico y cotización
                            </Opcion>
                            <Opcion activo={tipoOrden === 'autorizada'} onClick={() => onTipoOrden('autorizada')}>
                                Reparación autorizada
                            </Opcion>
                        </div>
                        {tipoOrden === 'autorizada' && (
                            <div className="mt-3">
                                <p className="mb-2 text-xs text-gray-500">
                                    El cliente autoriza reparar hasta un importe sin esperar el presupuesto.
                                </p>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-[12rem_1fr]">
                                    <Campo label="Hasta $" error={err.autorizacion_previa_importe}>
                                        <input
                                            value={data.autorizacion_previa_importe}
                                            onChange={(e) => poner('autorizacion_previa_importe', soloImporte(e.target.value))}
                                            inputMode="decimal"
                                            placeholder="0"
                                            className={inputClase}
                                        />
                                    </Campo>
                                    <Campo label="Qué autoriza" error={err.autorizacion_previa_detalle}>
                                        <input
                                            value={data.autorizacion_previa_detalle}
                                            onChange={(e) => poner('autorizacion_previa_detalle', e.target.value)}
                                            placeholder="Ej.: cambio de módulo"
                                            className={inputClase}
                                        />
                                    </Campo>
                                </div>
                            </div>
                        )}
                    </div>
                )}
                {puedeCobrar && (
                    <div className="mt-4 border-t border-gray-100 pt-3">
                        <p className="text-sm font-medium text-gray-700">Seña o pago al recibir</p>
                        <p className="mb-2 text-xs text-gray-500">
                            Dinero que deja el cliente ahora. No es el precio. Vacío o 0: no paga al recibir; el resto queda pendiente en la
                            orden.
                        </p>
                        <div className="flex flex-wrap items-start gap-2">
                            <div data-campo="pago_inicial_importe" className={marca('pago_inicial_importe')}>
                                <Importe
                                    valor={data.pago_inicial_importe}
                                    onChange={(v) => poner('pago_inicial_importe', v)}
                                    error={err.pago_inicial_importe}
                                    etiqueta="Seña"
                                />
                            </div>
                            {(importe(data.pago_inicial_importe) ?? 0) > 0 && (
                                <div data-campo="pago_inicial_medio" className={marca('pago_inicial_medio')}>
                                    <select
                                        value={data.pago_inicial_medio}
                                        onChange={(e) => poner('pago_inicial_medio', e.target.value)}
                                        aria-label="Medio de pago de la seña"
                                        className={`${inputClase} w-48`}
                                    >
                                        <option value="">Medio de pago…</option>
                                        {(opciones.medios_pago ?? []).map((m) => (
                                            <option key={m.valor} value={m.valor}>
                                                {m.texto}
                                            </option>
                                        ))}
                                    </select>
                                    {err.pago_inicial_medio && <p className="mt-1 text-xs text-red-500">{err.pago_inicial_medio}</p>}
                                </div>
                            )}
                        </div>
                        {(() => {
                            const ref = importe(data.precio_modalidad === 'fijo' ? data.precio_desde : data.precio_hasta);
                            const sena = importe(data.pago_inicial_importe) ?? 0;
                            return ref && ref > 0 ? (
                                <p className="mt-2 text-sm text-gray-700">
                                    {sena >= ref ? 'Paga el total.' : sena > 0 ? 'Saldo restante' : 'Sin seña: saldo'}
                                    {sena < ref && (
                                        <span className="font-semibold">
                                            {' '}
                                            {(ref - sena).toLocaleString('es-AR', { style: 'currency', currency: 'ARS' })}
                                        </span>
                                    )}
                                    {data.precio_modalidad !== 'fijo' && (
                                        <span className="text-xs text-gray-500"> (sobre el máximo informado)</span>
                                    )}
                                </p>
                            ) : null;
                        })()}
                    </div>
                )}
            </Desplegable>
        </Bloque>
    );
}
