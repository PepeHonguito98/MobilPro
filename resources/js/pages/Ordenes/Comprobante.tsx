/**
 * Comprobante de recepción o de entrega de una orden, listo para imprimir o guardar como
 * PDF desde el navegador (Imprimir → Guardar como PDF). Sin menú ni encabezado del panel.
 *
 * Datos del taller y condiciones: config/taller.php (.env). Si no se cargaron
 * condiciones, no se imprime ninguna: el sistema no inventa textos legales.
 */
import { Head, usePage } from '@inertiajs/react';
import { MarcaDemo } from '@/components/entorno/Entorno';
import { Printer } from 'lucide-react';
import type { ReactNode } from 'react';
import { moneda } from '@/types/clientes';
import type { Entrega, FotoCliente } from '@/types/operaciones';

type Props = {
    tipo: 'recepcion' | 'entrega';
    taller: {
        nombre: string | null;
        direccion: string | null;
        telefono: string | null;
        email: string | null;
        cuit: string | null;
        logo: string | null;
    };
    condiciones: string[];
    /** Etapa 21.7: dirección de los términos y condiciones (Ajustes avanzados); se imprime completa. */
    terminos_url?: string | null;
    orden: {
        numero: string;
        fecha_ingreso: string;
        recibido_por: string | null;
        cliente: FotoCliente | null;
        equipo: string;
        tipo_dispositivo: string;
        color: string | null;
        imei1: string | null;
        imei2: string | null;
        serie: string | null;
        encendido: string | null;
        desbloqueo: string | null;
        /** Etapa 15. */
        elementos: { clave: string; texto: string; recibido: boolean | null }[];
        precio: string | null;
        codigo: string | null;
        falla_declarada: string;
        /** Correcciones funcionales. */
        como_se_dano?: string | null;
        estado_general: string | null;
        danos: string[];
        danos_observaciones: string | null;
        checklist: { texto: string; resultado: string }[];
        accesorios: { nombre: string; cantidad: number; observacion: string | null }[];
        observaciones: string | null;
        fecha_estimada: string | null;
        presupuesto: { version: number; estado: string; total: string } | null;
        pagado: string | null; // etapa 16B: null sin "ordenes.importes"
        entrega: Entrega | null;
    };
};

export default function Comprobante({ tipo, taller, condiciones, terminos_url, orden, logo }: Props & { logo?: string | null }) {
    const estiloLogo = useEstiloLogo();
    const titulo = tipo === 'recepcion' ? 'Comprobante de recepción' : 'Comprobante de entrega';
    const principal = orden.cliente?.contactos.find((c) => c.principal) ?? orden.cliente?.contactos[0];
    const e = orden.entrega;

    return (
        <div className="min-h-screen bg-gray-100 py-6 print:bg-white print:py-0">
            <MarcaDemo />
            <Head title={`${titulo} ${orden.numero}`} />
            <div className="mx-auto mb-4 flex max-w-3xl justify-end gap-2 px-4 print:hidden">
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600"
                >
                    <Printer className="size-4" aria-hidden="true" />
                    Imprimir o guardar PDF
                </button>
            </div>

            <article className="mx-auto max-w-3xl bg-white p-8 text-[13px] leading-snug text-gray-900 shadow print:max-w-none print:p-0 print:shadow-none">
                <header className="flex items-start justify-between gap-6 border-b-2 border-gray-800 pb-3">
                    <div>
                        {/* Etapa 13: logo de comprobantes de Ajustes > Apariencia (si no hay, el de config/taller.php). */}
                        {(logo ?? taller.logo) && (
                            <img src={(logo ?? taller.logo)!} alt="" style={estiloLogo} className="mb-1 w-auto object-contain" />
                        )}
                        <p className="text-lg font-bold">{taller.nombre || 'Taller'}</p>
                        {taller.direccion && <p>{taller.direccion}</p>}
                        {(taller.telefono || taller.email) && <p>{[taller.telefono, taller.email].filter(Boolean).join(' · ')}</p>}
                        {taller.cuit && <p>CUIT {taller.cuit}</p>}
                    </div>
                    <div className="text-right">
                        <p className="text-xs tracking-wide uppercase">{titulo}</p>
                        <p className="font-mono text-xl font-bold">{orden.numero}</p>
                        <p>Ingreso: {orden.fecha_ingreso}</p>
                        {tipo === 'entrega' && e && <p>Entrega: {e.fecha}</p>}
                    </div>
                </header>

                <Bloque titulo="Cliente">
                    <p className="font-semibold">{orden.cliente?.nombre}</p>
                    {principal && (
                        <p>
                            {principal.tipo}: {principal.valor}
                        </p>
                    )}
                    {orden.cliente?.identificacion && <p>{orden.cliente.identificacion}</p>}
                </Bloque>

                <Bloque titulo="Equipo">
                    <Fila
                        datos={[
                            ['Equipo', orden.equipo],
                            ['Tipo', orden.tipo_dispositivo],
                            ['Color', orden.color],
                        ]}
                    />
                    {orden.codigo && <Fila datos={[['Código técnico', orden.codigo]]} />}
                    <Fila
                        datos={[
                            ['IMEI 1', orden.imei1],
                            ['IMEI 2', orden.imei2],
                            ['Serie', orden.serie],
                        ]}
                    />
                    <Fila
                        datos={[
                            ['Al recibirlo', orden.encendido],
                            ['Acceso', orden.desbloqueo],
                        ]}
                    />
                    {orden.elementos.some((x) => x.recibido !== null) && (
                        <Fila datos={orden.elementos.map((x) => [x.texto, x.recibido ? 'Sí' : 'No'] as [string, string])} />
                    )}
                </Bloque>

                {tipo === 'recepcion' ? (
                    <>
                        <Bloque titulo="Falla declarada por el cliente">
                            <p className="whitespace-pre-line">{orden.falla_declarada}</p>
                            {orden.como_se_dano && <p className="mt-1">¿Cómo se dañó?: {orden.como_se_dano}</p>}
                        </Bloque>
                        <Bloque titulo="Estado al recibirlo">
                            {orden.estado_general && <p className="whitespace-pre-line">{orden.estado_general}</p>}
                            <p>Daños visibles: {orden.danos.length ? orden.danos.join(', ') : 'ninguno registrado'}</p>
                            {orden.danos_observaciones && <p className="whitespace-pre-line">{orden.danos_observaciones}</p>}
                            <ul className="mt-1 grid grid-cols-2 gap-x-6">
                                {orden.checklist.map((c) => (
                                    <li key={c.texto} className="flex justify-between border-b border-dotted border-gray-300">
                                        <span>{c.texto}</span>
                                        <span>{c.resultado}</span>
                                    </li>
                                ))}
                            </ul>
                        </Bloque>
                        <Bloque titulo="Accesorios recibidos">
                            <p>
                                {orden.accesorios.length
                                    ? orden.accesorios
                                          .map(
                                              (a) =>
                                                  `${a.cantidad > 1 ? `${a.cantidad} × ` : ''}${a.nombre}${a.observacion ? ` (${a.observacion})` : ''}`,
                                          )
                                          .join(', ')
                                    : 'Ninguno (solo el equipo).'}
                            </p>
                        </Bloque>
                        {(orden.observaciones || orden.fecha_estimada || orden.presupuesto || orden.precio) && (
                            <Bloque titulo="Otros datos">
                                {orden.precio && (
                                    <p>
                                        Precio informado: <strong>{orden.precio}</strong> (no es un pago)
                                    </p>
                                )}
                                {orden.observaciones && <p className="whitespace-pre-line">{orden.observaciones}</p>}
                                {orden.fecha_estimada && <p>Fecha estimada: {orden.fecha_estimada}</p>}
                                {orden.presupuesto && (
                                    <p>
                                        Presupuesto v{orden.presupuesto.version} ({orden.presupuesto.estado}): {moneda(orden.presupuesto.total)}
                                    </p>
                                )}
                                {orden.pagado !== null && Number(orden.pagado) > 0 && <p>Pagado / seña: {moneda(orden.pagado)}</p>}
                            </Bloque>
                        )}
                        <p className="mt-3 text-xs">Recibió: {orden.recibido_por ?? '—'}. Presentá este comprobante para retirar el equipo.</p>
                    </>
                ) : (
                    e && (
                        <>
                            <Bloque titulo="Trabajos realizados">
                                <p className="whitespace-pre-line">{e.trabajos_realizados || '—'}</p>
                            </Bloque>
                            <Bloque titulo="Estado al entregar">
                                <p className="whitespace-pre-line">{e.estado_final}</p>
                            </Bloque>
                            {/* Etapa 16B: sin "ordenes.importes" los importes no llegan y el bloque no se imprime. */}
                            {e.importe_final !== null && (
                                <Bloque titulo="Importes">
                                    <Fila
                                        datos={[
                                            ['Total', moneda(e.importe_final)],
                                            ['Pagado', moneda(e.importe_pagado ?? '0')],
                                            ['Saldo pendiente', moneda(e.saldo_pendiente ?? '0')],
                                        ]}
                                    />
                                </Bloque>
                            )}
                            <Bloque titulo="Garantía">
                                <p>{e.garantia_dias ? `${e.garantia_dias} días.` : 'Sin garantía indicada.'}</p>
                                {e.garantia_alcance && <p className="whitespace-pre-line">{e.garantia_alcance}</p>}
                            </Bloque>
                            {e.observaciones && (
                                <Bloque titulo="Observaciones">
                                    <p className="whitespace-pre-line">{e.observaciones}</p>
                                </Bloque>
                            )}
                            <p className="mt-3 text-xs">
                                Entregó: {e.entregado_por ?? '—'} · Retiró: {e.retirado_por}
                                {e.retirado_documento && ` (doc. ${e.retirado_documento})`}
                                {e.conformidad && ' · El cliente revisó el equipo y manifestó conformidad.'}
                            </p>
                        </>
                    )
                )}

                {tipo === 'recepcion' && condiciones.length > 0 && (
                    <Bloque titulo="Condiciones">
                        <ol className="list-decimal space-y-0.5 pl-4 text-xs">
                            {condiciones.map((c, i) => (
                                <li key={i}>{c}</li>
                            ))}
                        </ol>
                    </Bloque>
                )}

                {terminos_url && (
                    <Bloque titulo="Términos y condiciones">
                        <p className="text-xs">
                            Consultá los términos y condiciones en{' '}
                            <a href={terminos_url} target="_blank" rel="noreferrer" className="break-all underline">
                                {terminos_url}
                            </a>
                        </p>
                    </Bloque>
                )}

                <div className="mt-12 grid grid-cols-2 gap-12 text-center text-xs">
                    <div className="border-t border-gray-800 pt-1">Firma del cliente</div>
                    <div className="border-t border-gray-800 pt-1">Firma del taller</div>
                </div>
            </article>
        </div>
    );
}

function Bloque({ titulo, children }: { titulo: string; children: ReactNode }) {
    return (
        <section className="mt-3 break-inside-avoid">
            <h2 className="mb-1 border-b border-gray-300 text-xs font-bold tracking-wide uppercase">{titulo}</h2>
            {children}
        </section>
    );
}

function Fila({ datos }: { datos: [string, string | null][] }) {
    const visibles = datos.filter(([, v]) => v);
    if (visibles.length === 0) {
        return null;
    }
    return (
        <p>
            {visibles.map(([k, v], i) => (
                <span key={k}>
                    {i > 0 && ' · '}
                    <span className="text-gray-600">{k}:</span> {v}
                </span>
            ))}
        </p>
    );
}

/** P02: tamaño del logo de comprobantes elegido en Ajustes → Apariencia (base 48 px de alto). */
function useEstiloLogo() {
    const escala = (usePage().props.apariencia?.logos?.comprobante?.tamano ?? 100) / 100;
    return { height: Math.round(48 * escala), maxWidth: Math.min(Math.round(220 * escala), 300) };
}
