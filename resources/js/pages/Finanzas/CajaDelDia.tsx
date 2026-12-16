/**
 * Caja del día (/panel/caja-del-dia) — caja, etapa B.
 *
 * Una sola caja física (el efectivo) y un único cierre por jornada:
 * - Apertura: conteo inicial de cada cuenta de efectivo; si no coincide con el sistema pide motivo y la diferencia se
 *   registra como ajuste. No bloquea.
 * - Cierre: lo inicia vendedor, socio o Programador y bloquea el dinero para los demás hasta terminarlo.
 *   Solo socio o Programador lo desbloquean. Efectivo obligatorio; los demás medios los informa quien supervisa o quedan en borrador.
 * - Retiros del personal con motivo y comprobante opcional, a nombre de quien se lleva el dinero. Si compró algo, lo
 *   carga («Cargar lo comprado»): entra al inventario y, si va en una orden, se usa ahí. Un socio rinde el resto
 *   (devolución o gasto) o lo anula.
 * - Lo hecho por error se cancela: quien abrió, inició o cerró la caja, el mismo día (o un socio, siempre).
 * Quien no abre ni cierra la caja entra solo para cargar lo comprado con sus retiros.
 * Todo queda en el historial de la jornada.
 */
import { Lock, LockOpen, Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario } from '@/components/clientes/ui';
import { FormApertura, FormCierre, IniciarCierre, ModalConciliar } from '@/components/finanzas/caja/AperturaCierre';
import { ResumenConteo } from '@/components/finanzas/caja/Conteo';
import { botonAccion, botonAccionPeligro, ListaRetiros, ModalRendir, ModalRetiro } from '@/components/finanzas/caja/Retiros';
import type { Compra, Devolucion, MedioCierre, Props, Retiro } from '@/components/finanzas/caja/tipos';
import ModalCompraRetiro from '@/components/finanzas/CompraRetiro';
import { AvisoDemo, ModalMotivo } from '@/components/finanzas/Comun';
import { ListaTransferencias } from '@/components/finanzas/LlegadaTransferencia';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

export default function CajaDelDia(props: Props) {
    const { migrada, jornada, efectivo_esperado, retiros_hoy, pendientes, recientes, demo } = props;
    const puede = usePuede();
    const [motivo, setMotivo] = useState<null | {
        titulo: string;
        url: string;
        boton: string;
        texto: string;
    }>(null);
    const [rendir, setRendir] = useState<Retiro | null>(null);
    const [conciliar, setConciliar] = useState<MedioCierre | null>(null);
    const [retirar, setRetirar] = useState(false);
    const [comprar, setComprar] = useState<Retiro | null>(null);
    const estado = jornada?.estado ?? 'abierta';
    const bloqueada = estado === 'cerrando' && !jornada?.cierre_iniciado?.soy_yo;
    const supervisa = puede('caja.supervisar');

    // Acciones de cada retiro: cargar lo comprado (quien se llevó el dinero o socio) y revertir una compra (socio).
    const accionesCompra = (r: Retiro) =>
        props.compras &&
        r.puede_cargar_compra && (
            <button type="button" onClick={() => setComprar(r)} className={botonAccion}>
                Cargar compra y vuelto
            </button>
        );
    const revertirCompra = (c: Compra | { vuelto: Devolucion }) =>
        'vuelto' in c
            ? setMotivo({
                  titulo: 'Revertir el vuelto',
                  url: route('panel.caja_dia.devoluciones.revertir', c.vuelto.id),
                  boton: 'Revertir',
                  texto: `Vuelto de ${moneda(c.vuelto.importe)}. Sale otra vez de la caja (con una reversión) y el retiro queda con eso por rendir.`,
              })
            : setMotivo({
            titulo: 'Revertir compra',
            url: route('panel.caja_dia.compras.revertir', c.id),
            boton: 'Revertir',
            texto: `${c.cantidad} × ${c.articulo} por ${moneda(c.importe)}. Sale del inventario${c.en_orden ? ' (antes vuelve de la orden)' : ''} y el importe queda otra vez sin rendir.`,
        });
    const modales = (
        <>
            {comprar && (
                <ModalCompraRetiro
                    retiro={comprar}
                    ordenes={props.ordenes_taller}
                    marcas={props.marcas}
                    categorias={props.categorias_articulo}
                    conProveedor={props.compras_proveedor}
                    onClose={() => setComprar(null)}
                />
            )}
            {motivo && (
                <ModalMotivo
                    abierto
                    titulo={motivo.titulo}
                    url={motivo.url}
                    boton={motivo.boton}
                    texto={<p>{motivo.texto}</p>}
                    onClose={() => setMotivo(null)}
                />
            )}
        </>
    );
    const misRetiros = props.mis_retiros.length > 0 && (
        <section className="mb-4 rounded-2xl border border-amber-200 bg-white p-4">
            <h2 className="mb-1 text-sm font-semibold text-gray-800">Mis retiros por rendir</h2>
            <p className="mb-3 text-xs text-gray-500">
                Si compraste algo con el dinero, cargalo: entra al inventario (y a la orden, si es para una). Lo que sobró se lo devolvés a un socio.
            </p>
            <ListaRetiros retiros={props.mis_retiros} acciones={accionesCompra} onRevertir={supervisa ? revertirCompra : undefined} />
        </section>
    );

    if (!migrada) {
        return (
            <AdminLayout title="Caja del día">
                <p className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
                    Esta base todavía no tiene las jornadas de caja: falta aplicar la migración.
                </p>
            </AdminLayout>
        );
    }

    if (props.solo_mis_retiros) {
        return (
            <AdminLayout title="Caja del día">
                <AvisoDemo demo={demo} />
                <AvisoExito />
                {misRetiros}
                {modales}
            </AdminLayout>
        );
    }

    return (
        <AdminLayout title="Caja del día">
            <AvisoDemo demo={demo} />
            <AvisoExito />
            {misRetiros}

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="text-sm font-semibold text-gray-800">{jornada && !jornada.de_hoy ? `Cierre de la caja del ${jornada.fecha}` : 'Caja de hoy'}</h2>
                        <p className="text-xs text-gray-500">Una sola caja física (efectivo) y un único cierre por día.</p>
                    </div>
                    <span
                        className={`rounded-full px-3 py-1 text-sm font-medium ${
                            estado === 'cerrada'
                                ? 'bg-gray-100 text-gray-700'
                                : estado === 'cerrando'
                                  ? 'bg-amber-100 text-amber-800'
                                  : 'bg-emerald-50 text-emerald-800'
                        }`}
                    >
                        {jornada?.estado_texto ?? 'Abierta'}
                    </span>
                </div>
                <dl className="mt-3 grid gap-3 sm:grid-cols-3">
                    <div className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                        <dt className="text-xs text-gray-600">Efectivo esperado (sistema)</dt>
                        <dd className="text-lg font-semibold text-gray-800 tabular-nums">{moneda(efectivo_esperado)}</dd>
                        <dd className="text-xs text-gray-600">
                            {props.cuentas_efectivo.map((c) => (
                                <span key={c.id} className="flex justify-between gap-2">
                                    <span className="truncate">{c.nombre}</span>
                                    {props.cuentas_efectivo.length > 1 && <span className="tabular-nums">{moneda(c.saldo)}</span>}
                                </span>
                            ))}
                        </dd>
                    </div>
                    <div className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                        <dt className="text-xs text-gray-600">Apertura</dt>
                        <dd className="text-sm text-gray-800">
                            {jornada?.apertura ? `${jornada.apertura.hora} · ${jornada.apertura.por ?? ''}` : 'Todavía no se abrió (se puede operar igual)'}
                        </dd>
                    </div>
                    <div className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                        <dt className="text-xs text-gray-600">Cierre</dt>
                        <dd className="text-sm text-gray-800">
                            {jornada?.cierre
                                ? `${jornada.cierre.hora} · ${jornada.cierre.por ?? ''}`
                                : jornada?.cierre_iniciado
                                  ? `Iniciado ${jornada.cierre_iniciado.hora} por ${jornada.cierre_iniciado.por ?? ''}`
                                  : 'Sin iniciar'}
                        </dd>
                    </div>
                </dl>

                {Number(efectivo_esperado) < 0 && (
                    <p className="mt-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                        El sistema dice que hay menos de $ 0 en efectivo. No puede ser: salió dinero que nunca se registró como entrada. Cargá el cobro o el
                        ingreso que falta antes de cerrar.
                    </p>
                )}

                {bloqueada && (
                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        <span className="inline-flex items-center gap-2">
                            <Lock className="size-4" aria-hidden /> {jornada?.cierre_iniciado?.por} está haciendo el cierre: no se puede registrar dinero hasta
                            que termine.
                        </span>
                        {jornada?.puede_cancelar_cierre && (
                            <button
                                type="button"
                                className={botonSecundario}
                                onClick={() =>
                                    setMotivo({
                                        titulo: 'Desbloquear la caja',
                                        url: route('panel.caja_dia.desbloquear', jornada.id),
                                        boton: 'Desbloquear',
                                        texto: `Se cancela el cierre que inició ${jornada.cierre_iniciado?.por ?? ''} y todos pueden volver a operar. Queda registrado quién desbloqueó y por qué.`,
                                    })
                                }
                            >
                                <LockOpen className="size-4" aria-hidden /> Desbloquear
                            </button>
                        )}
                    </div>
                )}
                {estado === 'cerrando' && jornada?.cierre_iniciado?.soy_yo && jornada.puede_cancelar_cierre && (
                    <div className="mt-3 flex justify-end">
                        <button
                            type="button"
                            className={botonSecundario}
                            onClick={() =>
                                setMotivo({
                                    titulo: 'Cancelar el cierre',
                                    url: route('panel.caja_dia.desbloquear', jornada.id),
                                    boton: 'Cancelar cierre',
                                    texto: 'La caja vuelve a operar para todos, como antes de iniciar el cierre. Queda registrado en el historial con el motivo.',
                                })
                            }
                        >
                            <LockOpen className="size-4" aria-hidden /> Cancelar cierre
                        </button>
                    </div>
                )}
                {estado === 'cerrada' && jornada?.puede_reabrir && (
                    <div className="mt-3 flex justify-end">
                        <button
                            type="button"
                            className={botonSecundario}
                            onClick={() =>
                                setMotivo({
                                    titulo: jornada.cierre_propio && !supervisa ? 'Cancelar el cierre' : 'Reabrir el día',
                                    url: route('panel.caja_dia.reabrir', jornada.id),
                                    boton: jornada.cierre_propio && !supervisa ? 'Cancelar cierre' : 'Reabrir',
                                    texto:
                                        'Vuelve a permitir dinero con fecha de hoy. El cierre actual queda en el historial; después hay que cerrar de nuevo.' +
                                        (jornada.con_ajuste ? ' El ajuste de caja que hizo el cierre se revierte.' : ''),
                                })
                            }
                        >
                            {jornada.cierre_propio && !supervisa ? 'Cancelar cierre' : 'Reabrir el día'}
                        </button>
                    </div>
                )}
            </section>

            <div className="grid gap-4 lg:grid-cols-2">
                {!jornada?.apertura && estado === 'abierta' && puede('caja.cerrar') && <FormApertura cuentas={props.cuentas_efectivo} />}
                {jornada?.apertura && (
                    <ResumenConteo
                        titulo="Apertura"
                        c={jornada.apertura}
                        accion={
                            jornada.puede_anular_apertura && (
                                <button
                                    type="button"
                                    className="text-xs font-medium text-red-700 hover:underline"
                                    onClick={() =>
                                        setMotivo({
                                            titulo: 'Cancelar la apertura',
                                            url: route('panel.caja_dia.apertura.anular', jornada.id),
                                            boton: 'Cancelar apertura',
                                            texto: jornada.apertura?.ajustado
                                                ? 'Se borra el conteo de apertura, se revierte el ajuste de caja que hizo y podés volver a abrir. Queda en el historial con el motivo.'
                                                : 'Se borra el conteo de apertura (no mueve dinero) y podés volver a abrir la caja. Queda en el historial con el motivo.',
                                        })
                                    }
                                >
                                    Cancelar apertura
                                </button>
                            )
                        }
                    />
                )}

                {estado === 'abierta' && puede('caja.cerrar') && <IniciarCierre />}
                {estado === 'cerrando' && jornada?.cierre_iniciado?.soy_yo && <FormCierre {...props} />}
                {jornada?.cierre && <ResumenConteo titulo="Cierre del efectivo" c={jornada.cierre} />}
            </div>

            {(props.transferencias_pendientes ?? []).length > 0 && (
                <section className="mt-4 rounded-2xl border border-amber-200 bg-white">
                    <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">
                        Transferencias sin confirmar ({(props.transferencias_pendientes ?? []).length})
                    </h2>
                    <p className="px-4 pt-2 text-xs text-gray-500">
                        Se cobraron como «llega más tarde». Confirmá las que ya se ven en la cuenta; si una no llegó, se revierte su pago.
                    </p>
                    <ListaTransferencias filas={props.transferencias_pendientes ?? []} conEnlace />
                </section>
            )}

            <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-sm font-semibold text-gray-800">Retiros de hoy</h2>
                    {puede('caja.retirar') && estado !== 'cerrada' && !bloqueada && (
                        <button type="button" className={botonPrimario} onClick={() => setRetirar(true)}>
                            <Plus className="size-4" aria-hidden /> Retirar efectivo
                        </button>
                    )}
                </div>
                <ListaRetiros retiros={retiros_hoy} onRevertir={supervisa ? revertirCompra : undefined} />
            </section>

            {puede('caja.supervisar') && (
                <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                    <h2 className="mb-1 text-sm font-semibold text-gray-800">Retiros a rendir</h2>
                    <p className="mb-3 text-xs text-gray-500">
                        Lo comprado ya entró al inventario; del resto, lo devuelto vuelve a la caja y lo gastado se imputa a una categoría de gasto (sin otra
                        salida de caja).
                    </p>
                    <ListaRetiros
                        retiros={pendientes}
                        onRevertir={revertirCompra}
                        acciones={(r) => (
                            <>
                                {accionesCompra(r)}
                                <button type="button" onClick={() => setRendir(r)} className={botonAccion}>
                                    Rendir
                                </button>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setMotivo({
                                            titulo: 'Anular retiro',
                                            url: route('panel.caja_dia.retiros.anular', r.id),
                                            boton: 'Anular',
                                            texto: `Retiro de ${r.responsable ?? ''} por ${moneda(r.importe)}. El dinero vuelve a la caja con una reversión.`,
                                        })
                                    }
                                    className={botonAccionPeligro}
                                >
                                    Anular
                                </button>
                            </>
                        )}
                    />
                </section>
            )}

            <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                <h2 className="mb-3 text-sm font-semibold text-gray-800">Últimas jornadas</h2>
                {recientes.length === 0 ? (
                    <p className="text-sm text-gray-500">Todavía no hay jornadas.</p>
                ) : (
                    <ul className="divide-y divide-gray-100 text-sm">
                        {recientes.map((j) => (
                            <li key={j.id} className="py-2">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="font-medium text-gray-800">
                                        {j.fecha} · {j.estado_texto}
                                        {j.cerrada_por && <span className="font-normal text-gray-500"> · cerró {j.cerrada_por}</span>}
                                    </span>
                                    {j.efectivo_diferencia !== null && (
                                        <span className={`tabular-nums ${Number(j.efectivo_diferencia) === 0 ? 'text-gray-600' : 'text-red-700'}`}>
                                            Diferencia en efectivo: {moneda(j.efectivo_diferencia)}
                                        </span>
                                    )}
                                </div>
                                {j.medios.length > 0 && (
                                    <ul className="mt-1 space-y-0.5 pl-4 text-xs text-gray-600">
                                        {j.medios.map((m) => (
                                            <li key={m.id} className="flex flex-wrap items-center justify-between gap-2">
                                                <span>
                                                    {m.nombre}: esperado {moneda(m.esperado ?? '0')}
                                                    {m.contado !== null && ` · contado ${moneda(m.contado)} · diferencia ${moneda(m.diferencia ?? '0')}`}
                                                </span>
                                                {m.estado === 'borrador' ? (
                                                    puede('caja.supervisar') ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => setConciliar(m)}
                                                            className="font-medium text-brand-700 hover:underline"
                                                        >
                                                            Conciliar
                                                        </button>
                                                    ) : (
                                                        <span className="text-amber-700">Borrador</span>
                                                    )
                                                ) : (
                                                    <span className="text-emerald-700">Conciliado</span>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {jornada && jornada.eventos.length > 0 && (
                <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                    <h2 className="mb-3 text-sm font-semibold text-gray-800">Historial de hoy</h2>
                    <ul className="space-y-1 text-sm text-gray-700">
                        {jornada.eventos.map((e) => (
                            <li key={e.id}>
                                <span className="text-gray-500">{e.hora}</span> · <strong>{e.accion}</strong> · {e.usuario}
                                {e.motivo && <span className="text-gray-600"> · {e.motivo}</span>}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {retirar && <ModalRetiro ahora={props.ahora} personal={props.personal} onClose={() => setRetirar(false)} />}
            {rendir && <ModalRendir retiro={rendir} categorias={props.categorias} onClose={() => setRendir(null)} />}
            {conciliar && <ModalConciliar medio={conciliar} onClose={() => setConciliar(null)} />}
            {modales}
        </AdminLayout>
    );
}
