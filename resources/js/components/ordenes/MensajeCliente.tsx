/**
 * P01 v3 — Mensaje estructurado para el cliente (pestaña Trabajo → Diagnóstico y precio).
 *
 * El texto se arma acá, en el navegador (textoMensajeCliente), a partir de campos cortos: equipo,
 * falla, diagnóstico, trabajo recomendado, precio e información adicional. «Abrir WhatsApp» abre el
 * chat con el texto (wa.me, en el mismo clic para que el navegador no lo bloquee) y lo guarda como
 * «preparado». MobilPro no puede saber si el mensaje salió: solo figura «enviado» cuando alguien lo
 * marca. Un mensaje enviado no se modifica; se puede preparar uno nuevo a partir de él.
 */
import { router, usePage } from '@inertiajs/react';
import { Check, ClipboardCopy, MessageCircle, Pencil, Save, Send } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { enlaceChat } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import type { Negocio } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import { moneda } from '@/types/clientes';
import type { ContenidoMensajeCliente, MensajeClienteOrden, OrdenDetalle } from '@/types/operaciones';

const VACIO: ContenidoMensajeCliente = { equipo: '', falla: '', diagnostico: '', trabajo: '', precio: '', adicional: '' };

/** Arma el texto del mensaje (corto, simple, sin formato especial). Función pura. */
export function textoMensajeCliente(
    contenido: ContenidoMensajeCliente,
    negocio?: Pick<Negocio, 'nombre'> | null,
    extra?: { cliente?: string | null; numero?: string | null },
): string {
    const c = Object.fromEntries(Object.entries(contenido).map(([k, v]) => [k, (v ?? '').trim()])) as ContenidoMensajeCliente;
    const nombre = extra?.cliente?.trim().split(/\s+/)[0] ?? '';
    const saludo = `Hola${nombre ? ` ${nombre}` : ''}${negocio?.nombre ? `, te escribimos de ${negocio.nombre}` : ''}.`;
    const lineas = [
        saludo,
        `Ya revisamos tu equipo${c.equipo ? ` ${c.equipo}` : ''}${extra?.numero ? ` (orden ${extra.numero})` : ''}.`,
        '',
        c.falla ? `Falla detectada: ${c.falla}` : null,
        c.diagnostico ? `Diagnóstico: ${c.diagnostico}` : null,
        c.trabajo ? `Trabajo recomendado: ${c.trabajo}` : null,
        c.precio ? `Precio: ${c.precio}` : null,
        c.adicional ? ['', c.adicional] : null,
        '',
        'Si estás de acuerdo, respondenos este mensaje y seguimos con la reparación. Cualquier duda, consultanos.',
    ];
    return lineas
        .flat()
        .filter((l): l is string => l !== null)
        .join('\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

/** Copia texto; con HTTP en la red local no hay navigator.clipboard, así que usa el método viejo. */
async function copiar(texto: string): Promise<boolean> {
    try {
        if (window.isSecureContext && navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(texto);
            return true;
        }
    } catch {
        // Sigue con el método alternativo.
    }
    const area = document.createElement('textarea');
    area.value = texto;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    let ok = false;
    try {
        ok = document.execCommand('copy');
    } catch {
        ok = false;
    }
    document.body.removeChild(area);
    return ok;
}

const CAMPOS: { clave: keyof ContenidoMensajeCliente; texto: string; opcional?: boolean; filas?: number; ayuda?: string }[] = [
    { clave: 'equipo', texto: 'Equipo' },
    { clave: 'falla', texto: 'Falla detectada', filas: 2 },
    { clave: 'diagnostico', texto: 'Diagnóstico', opcional: true, filas: 2, ayuda: 'Qué encontraste, en palabras simples.' },
    { clave: 'trabajo', texto: 'Trabajo recomendado', filas: 2 },
    { clave: 'precio', texto: 'Precio' },
    { clave: 'adicional', texto: 'Información adicional', opcional: true, filas: 2, ayuda: 'Por ejemplo: demora estimada o garantía.' },
];

export default function MensajeCliente({
    orden,
    precio,
    trabajo,
    puedePreparar,
    sinGuardar = false,
}: {
    orden: OrdenDetalle;
    /** Precio vigente normalizado («85000.00») o null. */
    precio: string | null;
    /** Texto actual del campo «Diagnóstico / trabajo a realizar». */
    trabajo: string;
    /** false = solo historial (orden terminada). */
    puedePreparar: boolean;
    /** El formulario de diagnóstico y precio tiene cambios sin guardar. */
    sinGuardar?: boolean;
}) {
    const props = usePage().props as unknown as { negocio?: Negocio; errors?: Record<string, string | undefined> };
    const negocio = props.negocio ?? null;
    const errores = props.errors ?? {};
    const mensajes = orden.mensajes_cliente ?? [];
    const whatsapp = orden.para_cliente.whatsapp;

    const [abierto, setAbierto] = useState(false);
    const [contenido, setContenido] = useState<ContenidoMensajeCliente>(VACIO);
    const [mensajeId, setMensajeId] = useState<number | null>(null);
    /** Mensaje que se abrió en WhatsApp y falta confirmar si salió. */
    const [porConfirmar, setPorConfirmar] = useState<number | null>(null);
    const [guardando, setGuardando] = useState(false);
    const [copiado, setCopiado] = useState(false);

    const texto = textoMensajeCliente(contenido, negocio, { cliente: orden.para_cliente.cliente ?? orden.cliente, numero: orden.numero });
    const listo = contenido.trabajo.trim().length > 0;

    const precargar = (): ContenidoMensajeCliente => ({
        equipo: orden.dispositivo ? `${orden.dispositivo.marca} ${orden.dispositivo.modelo}`.trim() : orden.equipo,
        falla: orden.recepcion.falla_declarada ?? '',
        diagnostico: '',
        trabajo: trabajo.trim(),
        precio: precio ? moneda(precio) : (orden.recepcion.precio ?? ''),
        adicional: '',
    });

    const empezar = (desde?: MensajeClienteOrden, editar = false) => {
        setContenido(desde ? { ...VACIO, ...desde.contenido } : precargar());
        setMensajeId(editar && desde ? desde.id : null);
        setPorConfirmar(null);
        setCopiado(false);
        setAbierto(true);
    };

    const guardar = (alAbrir: boolean) => {
        if (!listo) return;
        if (alAbrir && whatsapp) {
            // En el mismo clic: si se abre después de una respuesta del servidor, el navegador lo bloquea.
            window.open(enlaceChat(whatsapp, texto), '_blank', 'noopener,noreferrer');
        }
        setGuardando(true);
        const textoGuardado = texto;
        router.post(
            route('panel.ordenes.mensajes-cliente.guardar', orden.id),
            { contenido, texto, mensaje_id: mensajeId },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    const lista = (page.props as unknown as { orden?: OrdenDetalle }).orden?.mensajes_cliente ?? [];
                    const guardado =
                        (mensajeId !== null ? lista.find((m) => m.id === mensajeId && m.estado === 'preparado') : undefined) ??
                        lista.find((m) => m.estado === 'preparado' && m.texto === textoGuardado) ??
                        null;
                    setMensajeId(guardado?.id ?? null);
                    if (alAbrir && whatsapp && guardado) {
                        setPorConfirmar(guardado.id);
                    }
                    if (!alAbrir) setAbierto(false);
                },
                onFinish: () => setGuardando(false),
            },
        );
    };

    const marcarEnviado = (id: number) =>
        router.post(
            route('panel.ordenes.mensajes-cliente.enviado', [orden.id, id]),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setPorConfirmar(null);
                    setAbierto(false);
                    setMensajeId(null);
                },
            },
        );

    const errorLista = Object.entries(errores)
        .filter(([k, v]) => v && (k.startsWith('contenido') || k === 'texto' || k === 'mensaje' || k === 'mensaje_id'))
        .map(([, v]) => v as string);

    return (
        <section aria-labelledby={`mensaje-cliente-${orden.id}`} className="mt-5 border-t border-gray-100 pt-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h4 id={`mensaje-cliente-${orden.id}`} className="text-sm font-semibold text-gray-800">
                    Mensaje para el cliente
                </h4>
                {puedePreparar && !abierto && (
                    <button type="button" onClick={() => empezar()} className={botonSecundario}>
                        <MessageCircle className="size-4" aria-hidden /> Preparar mensaje
                    </button>
                )}
            </div>
            {!abierto && mensajes.length === 0 && (
                <p className="mt-1 text-xs text-gray-500">Armá un mensaje claro con el diagnóstico y el precio para mandarlo por WhatsApp.</p>
            )}

            {abierto && (
                <div className="mt-3 space-y-3">
                    {sinGuardar && (
                        <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                            Tenés cambios sin guardar en el diagnóstico o el precio. Guardalos para que el mensaje coincida con la orden.
                        </p>
                    )}
                    {mensajeId !== null && (
                        <p className="text-xs text-gray-600">Estás editando un mensaje preparado (todavía no figura como enviado).</p>
                    )}
                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                        {CAMPOS.map((c) => (
                            <label key={c.clave} className={`block ${c.filas ? 'md:col-span-2' : ''}`}>
                                <span className="mb-1 block text-sm font-medium text-gray-700">
                                    {c.texto}
                                    {c.opcional && <span className="font-normal text-gray-500"> (opcional)</span>}
                                </span>
                                {c.filas ? (
                                    <textarea
                                        value={contenido[c.clave]}
                                        onChange={(e) => setContenido({ ...contenido, [c.clave]: e.target.value })}
                                        rows={c.filas}
                                        maxLength={2000}
                                        className={`${inputClase} h-auto py-2 text-base`}
                                    />
                                ) : (
                                    <input
                                        value={contenido[c.clave]}
                                        onChange={(e) => setContenido({ ...contenido, [c.clave]: e.target.value })}
                                        maxLength={c.clave === 'precio' ? 200 : 2000}
                                        className={`${inputClase} text-base`}
                                    />
                                )}
                                {c.ayuda && <span className="mt-1 block text-xs text-gray-500">{c.ayuda}</span>}
                                {c.clave === 'trabajo' && !listo && (
                                    <span className="mt-1 block text-xs font-medium text-red-700">Escribí el trabajo recomendado.</span>
                                )}
                            </label>
                        ))}
                    </div>

                    <div>
                        <p className="mb-1 text-sm font-medium text-gray-700">Así lo va a leer el cliente</p>
                        <pre className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 font-sans text-sm whitespace-pre-wrap text-gray-900">
                            {texto}
                        </pre>
                    </div>

                    {errorLista.length > 0 && (
                        <div role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                            {errorLista.map((e) => (
                                <p key={e}>{e}</p>
                            ))}
                        </div>
                    )}

                    {porConfirmar !== null ? (
                        <div role="status" className="space-y-2 rounded-xl border border-emerald-300 bg-emerald-50 p-3">
                            <p className="text-sm font-medium text-emerald-900">Se abrió WhatsApp. Cuando lo hayas enviado, marcalo:</p>
                            <div className="flex flex-wrap gap-2">
                                <button type="button" onClick={() => marcarEnviado(porConfirmar)} className={botonPrimario}>
                                    <Check className="size-4" aria-hidden /> Marcar como enviado
                                </button>
                                <button
                                    type="button"
                                    onClick={() => window.open(enlaceChat(whatsapp, texto), '_blank', 'noopener,noreferrer')}
                                    className={botonSecundario}
                                >
                                    Abrir WhatsApp de nuevo
                                </button>
                                <button type="button" onClick={() => setAbierto(false)} className={botonSecundario}>
                                    Todavía no lo envié
                                </button>
                            </div>
                        </div>
                    ) : (
                        <div className="space-y-2">
                            <div className="flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    onClick={() => guardar(true)}
                                    disabled={!listo || guardando || !whatsapp}
                                    className="inline-flex h-12 items-center gap-2 rounded-lg bg-emerald-600 px-4 text-base font-semibold text-white hover:bg-emerald-600/90 disabled:opacity-50"
                                >
                                    <Send className="size-4" aria-hidden /> Abrir WhatsApp con el mensaje
                                </button>
                                <button type="button" onClick={() => guardar(false)} disabled={!listo || guardando} className={botonSecundario}>
                                    <Save className="size-4" aria-hidden /> {guardando ? 'Guardando…' : 'Guardar sin abrir'}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => copiar(texto).then((ok) => setCopiado(ok))}
                                    disabled={!listo}
                                    className={botonSecundario}
                                >
                                    <ClipboardCopy className="size-4" aria-hidden /> {copiado ? 'Copiado' : 'Copiar texto'}
                                </button>
                                <button type="button" onClick={() => setAbierto(false)} className="px-2 text-sm font-medium text-gray-600 underline">
                                    Cancelar
                                </button>
                            </div>
                            {!whatsapp && (
                                <p className="text-xs text-gray-600">
                                    El cliente no tiene un WhatsApp con código de país: no se puede abrir el chat. Copiá el texto o corregí el número
                                    en la ficha del cliente.
                                </p>
                            )}
                            <p className="text-xs text-gray-500">
                                Mandar el mensaje no aprueba el presupuesto: la respuesta del cliente se registra abajo.
                            </p>
                        </div>
                    )}
                </div>
            )}

            {mensajes.length > 0 && (
                <ul className="mt-3 space-y-2">
                    {mensajes.map((m) => (
                        <li key={m.id} className="rounded-lg border border-gray-200 p-3">
                            <div className="flex flex-wrap items-center gap-2 text-xs text-gray-600">
                                {m.estado === 'enviado' ? (
                                    <span className="rounded-full bg-emerald-600 px-2 py-0.5 font-semibold text-white">Enviado</span>
                                ) : (
                                    <span className="rounded-full bg-amber-100 px-2 py-0.5 font-semibold text-amber-900">
                                        Preparado, sin confirmar envío
                                    </span>
                                )}
                                <span>
                                    {m.fecha}
                                    {m.autor && ` · ${m.autor}`}
                                    {m.estado === 'enviado' &&
                                        m.enviado_at &&
                                        ` · enviado el ${m.enviado_at}${m.enviado_por ? ` por ${m.enviado_por}` : ''}`}
                                </span>
                            </div>
                            <p className="mt-1 text-sm text-gray-800">
                                <span className="font-medium">Trabajo:</span> {m.contenido.trabajo}
                                {m.contenido.precio && <span className="text-gray-600"> · {m.contenido.precio}</span>}
                            </p>
                            <details className="mt-1">
                                <summary className="cursor-pointer text-xs font-medium text-brand-600">Ver el texto completo</summary>
                                <pre className="mt-1 rounded-lg bg-gray-50 p-2 font-sans text-sm whitespace-pre-wrap text-gray-800">{m.texto}</pre>
                            </details>
                            <div className="mt-2 flex flex-wrap gap-2">
                                {m.estado === 'preparado' ? (
                                    <>
                                        <button type="button" onClick={() => marcarEnviado(m.id)} className={botonSecundario}>
                                            <Check className="size-4" aria-hidden /> Marcar como enviado
                                        </button>
                                        {puedePreparar && (
                                            <button type="button" onClick={() => empezar(m, true)} className={botonSecundario}>
                                                <Pencil className="size-4" aria-hidden /> Editar
                                            </button>
                                        )}
                                        {whatsapp && (
                                            <a
                                                href={enlaceChat(whatsapp, m.texto)}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className={botonSecundario}
                                            >
                                                <MessageCircle className="size-4" aria-hidden /> Abrir en WhatsApp
                                            </a>
                                        )}
                                    </>
                                ) : (
                                    puedePreparar && (
                                        <button type="button" onClick={() => empezar(m)} className={botonSecundario}>
                                            Preparar uno nuevo a partir de este
                                        </button>
                                    )
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/** Mensaje de referencia para el trabajo realizado: el último enviado o, si no hay, el último preparado. */
export function mensajeDeReferencia(orden: OrdenDetalle): MensajeClienteOrden | null {
    const lista = orden.mensajes_cliente ?? [];
    return lista.find((m) => m.estado === 'enviado') ?? lista.find((m) => m.estado === 'preparado') ?? null;
}
