/**
 * «Enviar orden por WhatsApp» (etapa 15).
 *
 * Arma en el navegador (canvas, sin servicios externos) una imagen con el logo, el nombre
 * comercial y los colores de MobilPro, y los datos que el cliente necesita: número, nombre,
 * equipo, falla, elementos recibidos, entrega estimada y precio. Nunca lleva PIN, patrón,
 * contraseña, datos del técnico ni diagnósticos: los datos llegan ya filtrados desde
 * OrdenController::paraCliente.
 *
 * Para mandarla (P01 v2, un solo botón): Web Share con imagen y texto cuando el navegador lo
 * permite (HTTPS); si no, descarga + copia al portapapeles + chat abierto con el mensaje.
 * Un enlace wa.me no puede adjuntar archivos, así que en ese caso el usuario la adjunta. MobilPro no puede
 * saber si el mensaje se envió, así que nunca lo afirma.
 */
import { useEffect, useState } from 'react';
import { Modal, botonPrimario, botonSecundario } from '@/components/clientes/ui';

export type OrdenParaCliente = {
    id: number;
    numero: string;
    cliente_id: number;
    cliente: string | null;
    telefono: string | null;
    /** Número internacional solo con dígitos (para wa.me), o null si no se puede armar. */
    whatsapp: string | null;
    equipo: string;
    falla: string | null;
    elementos: string[];
    trabajos: string[];
    entrega: string | null;
    precio: string | null;
    ingreso: string;
    estado?: string;
    /** Lista para retirar (reparada o sin reparación): aviso al cliente armado en el servidor (MensajeRetiro). */
    mensaje_retiro?: string | null;
};

export type Negocio = { nombre: string; logo: string | null; /** Etapa 21.7 (solo en la ficha). */ terminos_url?: string | null };

const MARCA = '#465fff';
const MARCA_OSCURO = '#3641f5';
const TINTA = '#1d2939';
const GRIS = '#667085';

/** Enlace a WhatsApp con el chat del cliente (si hay número internacional) y el texto. */
export function enlaceChat(whatsapp: string | null, texto = ''): string {
    const q = texto ? `?text=${encodeURIComponent(texto)}` : '';
    return whatsapp ? `https://wa.me/${whatsapp}${q}` : `https://wa.me/${q}`;
}

export function mensajeWhatsApp(o: OrdenParaCliente, negocio: Negocio): string {
    // V2: con emojis, como los comprobantes de ventas y pedidos.
    const lineas = [
        `👋 Hola${o.cliente ? ` ${o.cliente.split(' ')[0]}` : ''}, te escribimos de ${negocio.nombre}.`,
        `📱 Recibimos tu equipo ${o.equipo}.`,
        `🧾 Orden N.º *${o.numero}*`,
        o.entrega ? `📅 Entrega estimada: ${o.entrega}.` : null,
        o.precio ? `💰 Precio: ${o.precio}.` : null,
        '📌 Te adjuntamos el comprobante. Guardá el número de orden para consultar el estado.',
    ];
    return lineas.filter(Boolean).join('\n');
}

function cargarImagen(url: string): Promise<HTMLImageElement | null> {
    return new Promise((resolver) => {
        const img = new Image();
        img.onload = () => resolver(img);
        img.onerror = () => resolver(null);
        img.src = url;
    });
}

/** Corta un texto en líneas que entren en `ancho` (máximo `max` líneas, con «…»). */
function lineas(ctx: CanvasRenderingContext2D, texto: string, ancho: number, max = 4): string[] {
    const palabras = texto.replace(/\s+/g, ' ').trim().split(' ');
    const salida: string[] = [];
    let actual = '';
    for (const p of palabras) {
        const prueba = actual ? `${actual} ${p}` : p;
        if (ctx.measureText(prueba).width > ancho && actual) {
            salida.push(actual);
            actual = p;
        } else {
            actual = prueba;
        }
    }
    if (actual) {
        salida.push(actual);
    }
    if (salida.length > max) {
        const cortadas = salida.slice(0, max);
        cortadas[max - 1] = `${cortadas[max - 1].replace(/\s+\S*$/, '')}…`;
        return cortadas;
    }
    return salida;
}

export async function generarImagen(o: OrdenParaCliente, negocio: Negocio): Promise<Blob> {
    const W = 1080;
    const M = 72;
    const anchoTexto = W - M * 2;
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d')!;
    const fuente = (peso: number, tam: number) => `${peso} ${tam}px Outfit, "Segoe UI", Roboto, Arial, sans-serif`;

    type Fila = { etiqueta: string; texto: string };
    const filas: Fila[] = [
        { etiqueta: 'Cliente', texto: o.cliente ?? '—' },
        { etiqueta: 'Equipo', texto: o.equipo },
        ...(o.falla ? [{ etiqueta: 'Falla informada', texto: o.falla }] : []),
        ...(o.trabajos.length ? [{ etiqueta: 'Trabajo', texto: o.trabajos.join(', ') }] : []),
        ...(o.elementos.length ? [{ etiqueta: 'Recibido con', texto: o.elementos.join(', ') }] : []),
        { etiqueta: 'Ingreso', texto: o.ingreso },
        ...(o.entrega ? [{ etiqueta: 'Entrega estimada', texto: o.entrega }] : []),
    ];

    // Primero se mide para saber el alto.
    ctx.font = fuente(500, 38);
    const medidas = filas.map((f) => lineas(ctx, f.texto, anchoTexto));
    const alto = 300 + 170 + medidas.reduce((t, l) => t + 46 + l.length * 50 + 26, 0) + (o.precio ? 190 : 0) + 150;
    canvas.width = W;
    canvas.height = alto;

    // Fondo y franja superior con los colores de la marca.
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, alto);
    const grad = ctx.createLinearGradient(0, 0, W, 0);
    grad.addColorStop(0, MARCA);
    grad.addColorStop(1, MARCA_OSCURO);
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, W, 260);

    let xNombre = M;
    if (negocio.logo) {
        const logo = await cargarImagen(negocio.logo);
        if (logo && logo.width > 0) {
            const h = 130;
            const w = Math.min(260, (logo.width / logo.height) * h);
            ctx.fillStyle = '#ffffff';
            ctx.beginPath();
            ctx.roundRect(M - 12, 65 - 12, w + 24, h + 24, 22);
            ctx.fill();
            ctx.drawImage(logo, M, 65, w, h);
            xNombre = M + w + 48;
        }
    }
    ctx.fillStyle = '#ffffff';
    ctx.font = fuente(700, 54);
    ctx.textBaseline = 'middle';
    ctx.fillText(lineas(ctx, negocio.nombre, W - xNombre - M, 1)[0] ?? '', xNombre, 112);
    ctx.font = fuente(400, 32);
    ctx.fillText('Orden de reparación', xNombre, 178);

    // Número de orden.
    let y = 330;
    ctx.textBaseline = 'alphabetic';
    ctx.fillStyle = GRIS;
    ctx.font = fuente(500, 30);
    ctx.fillText('N.º DE ORDEN', M, y);
    y += 78;
    ctx.fillStyle = TINTA;
    ctx.font = fuente(700, 76);
    ctx.fillText(o.numero, M, y);
    y += 60;
    ctx.strokeStyle = '#e4e7ec';
    ctx.lineWidth = 3;
    ctx.beginPath();
    ctx.moveTo(M, y);
    ctx.lineTo(W - M, y);
    ctx.stroke();
    y += 30;

    filas.forEach((f, i) => {
        y += 46;
        ctx.fillStyle = GRIS;
        ctx.font = fuente(500, 28);
        ctx.fillText(f.etiqueta.toUpperCase(), M, y);
        ctx.fillStyle = TINTA;
        ctx.font = fuente(500, 38);
        for (const l of medidas[i]) {
            y += 50;
            ctx.fillText(l, M, y);
        }
        y += 26;
    });

    if (o.precio) {
        y += 30;
        ctx.fillStyle = '#ecf3ff';
        ctx.beginPath();
        ctx.roundRect(M, y, anchoTexto, 140, 24);
        ctx.fill();
        ctx.fillStyle = MARCA_OSCURO;
        ctx.font = fuente(500, 28);
        ctx.fillText('PRECIO', M + 36, y + 50);
        ctx.font = fuente(700, 50);
        ctx.fillText(lineas(ctx, o.precio, anchoTexto - 72, 1)[0] ?? '', M + 36, y + 112);
        y += 160;
    }

    ctx.fillStyle = GRIS;
    ctx.font = fuente(400, 28);
    y += 60;
    ctx.fillText('Guardá este número para consultar el estado de tu equipo.', M, y);

    return new Promise((resolver, rechazar) =>
        canvas.toBlob((b) => (b ? resolver(b) : rechazar(new Error('No se pudo generar la imagen.'))), 'image/png'),
    );
}

type PropsEnvio = { abierto: boolean; onClose: () => void; orden: OrdenParaCliente; negocio: Negocio };

/**
 * Con la orden lista para retirar se envía el aviso de retiro (solo texto, con los datos de la
 * orden); en los demás estados, el comprobante de recepción con imagen, como siempre.
 */
export default function ImagenWhatsApp(props: PropsEnvio) {
    return props.orden.mensaje_retiro ? <AvisoRetiro {...props} mensaje={props.orden.mensaje_retiro} /> : <ComprobanteWhatsApp {...props} />;
}

function AvisoRetiro({ abierto, onClose, orden, mensaje }: PropsEnvio & { mensaje: string }) {
    const [aviso, setAviso] = useState('');
    useEffect(() => setAviso(''), [abierto]);
    const copiar = async () => {
        try {
            await navigator.clipboard.writeText(mensaje);
            setAviso('Mensaje copiado: pegalo en el chat del cliente.');
        } catch {
            setAviso('El navegador no permitió copiar: seleccioná el texto y copialo a mano.');
        }
    };
    return (
        <Modal abierto={abierto} titulo={`Avisar que la orden ${orden.numero} está lista para retirar`} onClose={onClose}>
            <div className="space-y-4">
                <p className="text-sm text-gray-600">Este mensaje se arma con los datos de la orden. Revisalo antes de enviarlo.</p>
                <p className="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm whitespace-pre-line text-gray-800" aria-label="Mensaje">
                    {mensaje}
                </p>
                {!orden.whatsapp && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {orden.telefono
                            ? `El teléfono «${orden.telefono}» no tiene código de país: WhatsApp se abre sin chat elegido. Para abrir el chat directo, cargalo como +54 9 …`
                            : 'El cliente no tiene WhatsApp cargado: WhatsApp se abre sin chat elegido.'}
                    </p>
                )}
                <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:justify-end">
                    <a
                        href={enlaceChat(orden.whatsapp, mensaje)}
                        target="_blank"
                        rel="noopener noreferrer"
                        onClick={() => setAviso('Se abrió el chat con el mensaje escrito. Revisá en WhatsApp que se haya enviado.')}
                        className={`${botonPrimario} bg-emerald-600 hover:bg-emerald-700`}
                    >
                        Abrir WhatsApp con el mensaje
                    </a>
                    <button type="button" onClick={copiar} className={botonSecundario}>
                        Copiar mensaje
                    </button>
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cerrar
                    </button>
                </div>
                {aviso && (
                    <p role="status" className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                        {aviso}
                    </p>
                )}
            </div>
        </Modal>
    );
}

function ComprobanteWhatsApp({ abierto, onClose, orden, negocio }: PropsEnvio) {
    const [url, setUrl] = useState<string | null>(null);
    const [blob, setBlob] = useState<Blob | null>(null);
    const [error, setError] = useState('');
    const [aviso, setAviso] = useState('');

    useEffect(() => {
        if (!abierto) {
            return;
        }
        let vivo = true;
        let creada: string | null = null;
        setError('');
        setAviso('');
        generarImagen(orden, negocio)
            .then((b) => {
                if (!vivo) {
                    return;
                }
                creada = URL.createObjectURL(b);
                setBlob(b);
                setUrl(creada);
            })
            .catch((e: Error) => vivo && setError(e.message));
        return () => {
            vivo = false;
            if (creada) {
                URL.revokeObjectURL(creada);
            }
            setUrl(null);
            setBlob(null);
        };
    }, [abierto, orden, negocio]);

    const nombreArchivo = `orden-${orden.numero}.png`;
    const mensaje = mensajeWhatsApp(orden, negocio);
    const archivo = blob ? new File([blob], nombreArchivo, { type: 'image/png' }) : null;
    const puedeCompartir = !!archivo && typeof navigator !== 'undefined' && !!navigator.canShare && navigator.canShare({ files: [archivo] });

    const enlaceWhatsApp = enlaceChat(orden.whatsapp, mensaje);

    /**
     * P01 v2: un solo botón. Con Web Share (celular en HTTPS) la imagen y el texto van juntos a
     * WhatsApp. Si el navegador no lo permite (por ejemplo, MobilPro abierto por http en la red
     * local), se descarga la imagen, se intenta copiarla al portapapeles y se abre el chat con
     * el mensaje escrito: el usuario la adjunta o la pega. Nunca se afirma que se envió.
     */
    const enviar = async () => {
        if (!archivo || !url) {
            return;
        }
        if (puedeCompartir) {
            try {
                await navigator.share({ files: [archivo], text: mensaje, title: `Orden ${orden.numero}` });
                setAviso('Se abrió el menú para compartir con la imagen y el mensaje. Si elegiste WhatsApp, revisá en el chat que se haya enviado.');
                return;
            } catch (e) {
                if ((e as Error).name === 'AbortError') {
                    return;
                }
            }
        }
        // El chat se abre primero (dentro del clic, para que el navegador no lo bloquee).
        const ventana = window.open(enlaceWhatsApp, '_blank', 'noopener');
        const a = document.createElement('a');
        a.href = url;
        a.download = nombreArchivo;
        a.click();
        let copiada = false;
        try {
            if (window.isSecureContext && navigator.clipboard?.write && typeof ClipboardItem !== 'undefined') {
                await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob as Blob })]);
                copiada = true;
            }
        } catch {
            copiada = false;
        }
        setAviso(
            `${ventana === null ? 'El navegador bloqueó la ventana de WhatsApp: tocá «Abrir chat» abajo. ' : 'Se abrió el chat con el mensaje escrito. '}` +
                `La imagen ${nombreArchivo} quedó descargada${copiada ? ' y copiada: pegala en el chat (Ctrl+V o mantener apretado → Pegar)' : ': en WhatsApp tocá el clip y elegila de la galería o descargas'}. ` +
                'Después tocá enviar en WhatsApp.',
        );
    };

    const descargar = () => {
        if (!url) {
            return;
        }
        const a = document.createElement('a');
        a.href = url;
        a.download = nombreArchivo;
        a.click();
        setAviso('Imagen descargada.');
    };

    return (
        <Modal abierto={abierto} titulo={`Enviar orden ${orden.numero} por WhatsApp`} onClose={onClose}>
            <div className="space-y-4">
                {error ? (
                    <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                        {error}
                    </p>
                ) : url ? (
                    <img
                        src={url}
                        alt={`Vista previa de la orden ${orden.numero}`}
                        className="mx-auto max-h-[55vh] rounded-lg border border-gray-200 shadow-sm"
                    />
                ) : (
                    <p className="text-sm text-gray-500">Generando la imagen…</p>
                )}
                <p className="text-xs text-gray-500">La imagen no incluye PIN, patrón, contraseña, datos del técnico ni diagnósticos.</p>
                {!orden.whatsapp && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {orden.telefono
                            ? `El teléfono «${orden.telefono}» no tiene código de país: WhatsApp se abre sin chat elegido. Para abrir el chat directo, cargalo como +54 9 …`
                            : 'El cliente no tiene WhatsApp cargado: WhatsApp se abre sin chat elegido.'}
                    </p>
                )}
                <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:justify-end">
                    <button type="button" onClick={enviar} disabled={!url} className={`${botonPrimario} bg-emerald-600 hover:bg-emerald-700`}>
                        Enviar por WhatsApp
                    </button>
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cerrar
                    </button>
                </div>
                <p className="flex flex-wrap justify-end gap-x-4 gap-y-1 text-xs">
                    <a href={enlaceWhatsApp} target="_blank" rel="noopener noreferrer" className="font-medium text-brand-600 underline">
                        Abrir chat sin imagen
                    </a>
                    <button type="button" onClick={descargar} disabled={!url} className="font-medium text-brand-600 underline">
                        Solo descargar la imagen
                    </button>
                </p>
                {aviso && (
                    <p role="status" className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                        {aviso}
                    </p>
                )}
            </div>
        </Modal>
    );
}
