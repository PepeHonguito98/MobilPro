/**
 * «Enviar orden por WhatsApp» (etapa 15).
 *
 * Arma en el navegador (canvas, sin servicios externos) una imagen con el logo, el nombre
 * comercial y los colores de MobilPro, y los datos que el cliente necesita: número, nombre,
 * equipo, falla, elementos recibidos, entrega estimada y precio. Nunca lleva PIN, patrón,
 * contraseña, datos del técnico ni diagnósticos: los datos llegan ya filtrados desde
 * OrdenController::paraCliente.
 *
 * Para mandarla: compartir (Web Share con archivo, en el celular), abrir el chat de
 * WhatsApp con el mensaje escrito, o descargarla y adjuntarla a mano. MobilPro no puede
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
};

export type Negocio = { nombre: string; logo: string | null; /** Etapa 21.7 (solo en la ficha). */ terminos_url?: string | null };

const MARCA = '#465fff';
const MARCA_OSCURO = '#3641f5';
const TINTA = '#1d2939';
const GRIS = '#667085';

export function mensajeWhatsApp(o: OrdenParaCliente, negocio: Negocio): string {
    const lineas = [
        `Hola${o.cliente ? ` ${o.cliente.split(' ')[0]}` : ''}, te escribimos de ${negocio.nombre}.`,
        `Recibimos tu equipo ${o.equipo}. Orden N.º ${o.numero}.`,
        o.entrega ? `Entrega estimada: ${o.entrega}.` : null,
        o.precio ? `Precio: ${o.precio}.` : null,
        'Te adjuntamos el comprobante. Guardá el número de orden para consultar el estado.',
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

export default function ImagenWhatsApp({
    abierto,
    onClose,
    orden,
    negocio,
}: {
    abierto: boolean;
    onClose: () => void;
    orden: OrdenParaCliente;
    negocio: Negocio;
}) {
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

    const compartir = async () => {
        if (!archivo) {
            return;
        }
        try {
            await navigator.share({ files: [archivo], text: mensaje, title: `Orden ${orden.numero}` });
            setAviso('Se abrió el menú para compartir. Si elegiste WhatsApp, revisá en el chat que la imagen se haya enviado.');
        } catch (e) {
            if ((e as Error).name !== 'AbortError') {
                setAviso('No se pudo compartir desde este navegador. Descargá la imagen y adjuntala en WhatsApp.');
            }
        }
    };

    const descargar = () => {
        if (!url) {
            return;
        }
        const a = document.createElement('a');
        a.href = url;
        a.download = nombreArchivo;
        a.click();
        setAviso('Imagen descargada. Abrí el chat de WhatsApp del cliente y adjuntala (clip → Galería o Documento).');
    };

    const enlaceWhatsApp = `https://wa.me/${orden.whatsapp ?? ''}?text=${encodeURIComponent(mensaje)}`;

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
                    {puedeCompartir && (
                        <button type="button" onClick={compartir} className={botonPrimario}>
                            Compartir imagen
                        </button>
                    )}
                    <button type="button" onClick={descargar} disabled={!url} className={puedeCompartir ? botonSecundario : botonPrimario}>
                        Descargar imagen
                    </button>
                    <a
                        href={enlaceWhatsApp}
                        target="_blank"
                        rel="noopener noreferrer"
                        onClick={() => setAviso('Se abrió WhatsApp con el mensaje escrito. Adjuntá la imagen y envialo desde ahí.')}
                        className={botonSecundario}
                    >
                        Abrir chat de WhatsApp
                    </a>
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
