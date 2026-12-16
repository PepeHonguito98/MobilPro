/** Recepción: recuadro «Falla». Los tipos de trabajo la completan; el resto, opcional y plegado. */
import { useState } from 'react';
import { Campo, inputClase } from '@/components/clientes/ui';
import type { CamposRecepcion, Datos } from '@/components/ordenes/recepcion/datos';
import { Bloque, Desplegable, Opcion } from '@/components/ordenes/recepcion/piezas';
import { cambiarSegmento, COMO_SE_DANO, esOtroDe, fallaConTiposDe } from '@/components/ordenes/recepcion/textoFalla';
import TiposTrabajoAgrupados from '@/components/ordenes/recepcion/TiposTrabajoAgrupados';

type Props = {
    campos: CamposRecepcion;
    /** Fallas frecuentes del tipo de equipo elegido. */
    fallas: { valor: string; texto: string }[];
    tipo?: string;
    abierto: boolean;
    onAbrir: (abierto: boolean) => void;
};

export function SeccionFalla({ campos, fallas, tipo, abierto, onAbrir }: Props) {
    const { opciones, data, cambiar, poner, err, marca } = campos;
    // P01b: «¿Cómo se dañó?» con texto libre solo si no es una de las opciones.
    const [danoOtro, setDanoOtro] = useState(false);
    /** Cambia un campo sin tocar su error. */
    const setData = <K extends keyof Datos>(campo: K, valor: Datos[K]) => cambiar((d) => ({ ...d, [campo]: valor }));
    const alternarFalla = (v: string) => setData('fallas', data.fallas.includes(v) ? data.fallas.filter((x) => x !== v) : [...data.fallas, v]);
    const esOtroId = (id: string) => esOtroDe(opciones.tipos_trabajo, id);
    const fallaConTipos = (falla: string, antes: string[], despues: string[], detalle: Record<string, string>) =>
        fallaConTiposDe(opciones.tipos_trabajo, falla, antes, despues, detalle);
    const erroresDetalle = Object.fromEntries(
        Object.entries(err)
            .filter(([k]) => k.startsWith('tipos_detalle.'))
            .map(([k, v]) => [k.slice('tipos_detalle.'.length), v]),
    );

    return (
        <Bloque titulo="Falla" obligatorio>
            <div data-campo="falla_declarada" className={marca('falla_declarada')}>
                <Campo
                    label="Descripción de la falla"
                    ayuda="Lo que cuenta el cliente, con sus palabras. Los tipos de trabajo de abajo la completan."
                    error={err.falla_declarada}
                >
                    <textarea
                        value={data.falla_declarada}
                        onChange={(e) => poner('falla_declarada', e.target.value)}
                        rows={3}
                        aria-invalid={Boolean(err.falla_declarada)}
                        className={`${inputClase} h-auto py-2 text-base`}
                    />
                </Campo>
            </div>
            <div data-campo="tipos_trabajo" className={marca('tipos_trabajo', 'mt-3')}>
                <p className="mb-2 text-xs font-medium text-gray-500">Tipo de trabajo (opcional, hasta 6)</p>
                <TiposTrabajoAgrupados
                    tipos={opciones.tipos_trabajo}
                    grupos={opciones.grupos_trabajo}
                    detalles={opciones.detalles_trabajo}
                    valor={data.tipos_trabajo}
                    onChange={(v) =>
                        cambiar((x) => ({
                            ...x,
                            tipos_trabajo: v,
                            tipos_detalle: Object.fromEntries(Object.entries(x.tipos_detalle).filter(([k]) => v.includes(k))),
                            falla_declarada: fallaConTipos(x.falla_declarada, x.tipos_trabajo, v, x.tipos_detalle),
                        }))
                    }
                    detalle={data.tipos_detalle}
                    onDetalle={(id, texto) =>
                        cambiar((x) => ({
                            ...x,
                            tipos_detalle: { ...x.tipos_detalle, [id]: texto },
                            falla_declarada: esOtroId(id)
                                ? cambiarSegmento(x.falla_declarada, x.tipos_detalle[id] ?? '', texto)
                                : x.falla_declarada,
                        }))
                    }
                    error={err.tipos_trabajo ?? Object.entries(err).find(([k]) => k.startsWith('tipos_trabajo.'))?.[1]}
                    erroresDetalle={erroresDetalle}
                />
            </div>
            <Desplegable
                abierto={abierto}
                onToggle={() => onAbrir(!abierto)}
                titulo="Más sobre la falla (opcional)"
                resumen={[data.como_se_dano, ...data.fallas.map((f) => fallas.find((x) => x.valor === f)?.texto ?? '')]
                    .filter(Boolean)
                    .join(' · ')}
                conError={Boolean(err.como_se_dano || err.fallas)}
            >
                <div data-campo="como_se_dano" className={marca('como_se_dano')}>
                    <Campo label="¿Cómo se dañó?" ayuda="Lo que pasó (caída, líquido…), no la falla." error={err.como_se_dano}>
                        <div className="flex flex-wrap gap-2">
                            {COMO_SE_DANO.map((t) => (
                                <Opcion
                                    key={t}
                                    activo={!danoOtro && data.como_se_dano === t}
                                    onClick={() => {
                                        setDanoOtro(false);
                                        poner('como_se_dano', data.como_se_dano === t ? '' : t);
                                    }}
                                >
                                    {t}
                                </Opcion>
                            ))}
                            <Opcion
                                activo={danoOtro}
                                onClick={() => {
                                    setDanoOtro(true);
                                    if (COMO_SE_DANO.includes(data.como_se_dano)) poner('como_se_dano', '');
                                }}
                            >
                                Otro
                            </Opcion>
                        </div>
                        {danoOtro && (
                            <textarea
                                value={data.como_se_dano}
                                onChange={(e) => poner('como_se_dano', e.target.value)}
                                rows={2}
                                maxLength={2000}
                                placeholder="Contá qué le pasó al equipo"
                                aria-label="Cómo se dañó"
                                aria-invalid={Boolean(err.como_se_dano)}
                                className={`${inputClase} mt-2 h-auto py-2`}
                            />
                        )}
                    </Campo>
                </div>
                {fallas.length > 0 && (
                    <div data-campo="fallas" className="mt-3">
                        <p className="mb-1.5 text-sm font-medium text-gray-700">Fallas frecuentes de {tipo?.toLowerCase()}</p>
                        <div className="flex flex-wrap gap-2" role="group" aria-label="Fallas frecuentes">
                            {fallas.map((f) => (
                                <Opcion key={f.valor} activo={data.fallas.includes(f.valor)} onClick={() => alternarFalla(f.valor)} multiple>
                                    {f.texto}
                                </Opcion>
                            ))}
                        </div>
                        {err.fallas && <p className="mt-1 text-xs text-red-500">{err.fallas}</p>}
                    </div>
                )}
            </Desplegable>
        </Bloque>
    );
}
