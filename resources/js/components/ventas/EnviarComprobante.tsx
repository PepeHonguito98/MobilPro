/**
 * V2: comprobante de una venta o un pedido para mandarle al cliente. El texto (con emojis) y los datos llegan armados del
 * servidor (ComprobanteParaEnviar); la imagen se dibuja acá, en el navegador, sin servicios externos.
 *
 * Enviar: con Web Share (celular en HTTPS) van imagen y texto juntos; si no, se abre el chat con el texto y se descarga la
 * imagen para adjuntarla. MobilPro no puede saber si el mensaje salió, así que nunca lo afirma.
 */
import { ClipboardCopy, Download, MessageCircle, Send } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { enlaceChat } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import { moneda } from '@/types/clientes';

export type ComprobanteParaEnviar = {
    titulo: string;
    numero: string;
    fecha: string;
    cliente: string | null;
    whatsapp: string | null;
    renglones: { texto: string; importe: string | null }[];
    totales: { etiqueta: string; importe: string; destacado: boolean }[];
    notas: string[];
    texto: string;
    negocio: { nombre: string; logo: string | null };
};

const MARCA = '#465fff';
const MARCA_OSCURO = '#3641f5';
const TINTA = '#1d2939';
const GRIS = '#667085';

function cargarImagen(url: string): Promise<HTMLImageElement | null> {
    return new Promise((resolver) => {
        const img = new Image();
        img.onload = () => resolver(img);
        img.onerror = () => resolver(null);
        img.src = url;
    });
}

/** Corta un texto en líneas que entren en `ancho`. */
function cortar(ctx: CanvasRenderingContext2D, texto: string, ancho: number): string[] {
    const salida: string[] = [];
    let actual = '';
    for (const p of texto.replace(/\s+/g, ' ').trim().split(' ')) {
        const prueba = actual ? `${actual} ${p}` : p;
        if (ctx.measureText(prueba).width > ancho && actual) {
            salida.push(actual);
            actual = p;
        } else {
            actual = prueba;
        }
    }
    return actual ? [...salida, actual] : salida;
}

export async function dibujarComprobante(c: ComprobanteParaEnviar): Promise<Blob> {
    const W = 1080;
    const M = 72;
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d')!;
    const fuente = (peso: number, tam: number) => `${peso} ${tam}px Outfit, "Segoe UI", Roboto, Arial, sans-serif`;
    const anchoImporte = 260;

    ctx.font = fuente(500, 36);
    const renglones = c.renglones.map((r) => ({ lineas: cortar(ctx, r.texto, W - M * 2 - anchoImporte - 24), importe: r.importe }));
    ctx.font = fuente(400, 30);
    const notas = c.notas.flatMap((n) => cortar(ctx, n, W - M * 2));
    const alto =
        260 + 230 + (c.cliente ? 70 : 0) + 60 + renglones.reduce((t, r) => t + r.lineas.length * 46 + 22, 0) + 40 + c.totales.length * 70 + notas.length * 42 + 160;
    canvas.width = W;
    canvas.height = alto;

    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, alto);
    const grad = ctx.createLinearGradient(0, 0, W, 0);
    grad.addColorStop(0, MARCA);
    grad.addColorStop(1, MARCA_OSCURO);
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, W, 260);

    let xNombre = M;
    if (c.negocio.logo) {
        const logo = await cargarImagen(c.negocio.logo);
        if (logo && logo.width > 0) {
            const h = 130;
            const w = Math.min(260, (logo.width / logo.height) * h);
            ctx.fillStyle = '#ffffff';
            ctx.beginPath();
            ctx.roundRect(M - 12, 53, w + 24, h + 24, 22);
            ctx.fill();
            ctx.drawImage(logo, M, 65, w, h);
            xNombre = M + w + 48;
        }
    }
    ctx.fillStyle = '#ffffff';
    ctx.textBaseline = 'middle';
    ctx.font = fuente(700, 54);
    ctx.fillText(cortar(ctx, c.negocio.nombre, W - xNombre - M)[0] ?? '', xNombre, 112);
    ctx.font = fuente(400, 32);
    ctx.fillText(c.titulo, xNombre, 178);

    ctx.textBaseline = 'alphabetic';
    let y = 340;
    ctx.fillStyle = TINTA;
    ctx.font = fuente(700, 70);
    ctx.fillText(c.numero, M, y);
    y += 56;
    ctx.fillStyle = GRIS;
    ctx.font = fuente(400, 32);
    ctx.fillText(c.fecha, M, y);
    if (c.cliente) {
        y += 56;
        ctx.fillStyle = TINTA;
        ctx.font = fuente(600, 36);
        ctx.fillText(c.cliente, M, y);
    }
    y += 44;
    ctx.strokeStyle = '#e4e7ec';
    ctx.lineWidth = 3;
    ctx.beginPath();
    ctx.moveTo(M, y);
    ctx.lineTo(W - M, y);
    ctx.stroke();
    y += 20;

    for (const r of renglones) {
        ctx.fillStyle = TINTA;
        ctx.font = fuente(500, 36);
        r.lineas.forEach((l, i) => {
            y += 46;
            ctx.textAlign = 'left';
            ctx.fillText(l, M, y);
            if (i === 0) {
                ctx.textAlign = 'right';
                ctx.fillStyle = r.importe === null ? GRIS : TINTA;
                ctx.fillText(r.importe === null ? 'a confirmar' : moneda(r.importe), W - M, y);
                ctx.fillStyle = TINTA;
            }
        });
        y += 22;
    }
    ctx.textAlign = 'left';
    y += 20;
    ctx.beginPath();
    ctx.moveTo(M, y);
    ctx.lineTo(W - M, y);
    ctx.stroke();

    for (const t of c.totales) {
        y += 70;
        ctx.fillStyle = t.destacado ? MARCA_OSCURO : GRIS;
        ctx.font = t.destacado ? fuente(700, 48) : fuente(500, 34);
        ctx.textAlign = 'left';
        ctx.fillText(t.etiqueta, M, y);
        ctx.textAlign = 'right';
        ctx.fillText(moneda(t.importe), W - M, y);
    }
    ctx.textAlign = 'left';
    y += 30;
    ctx.fillStyle = GRIS;
    ctx.font = fuente(400, 30);
    for (const n of notas) {
        y += 42;
        ctx.fillText(n, M, y);
    }

    return new Promise((resolver, rechazar) =>
        canvas.toBlob((b) => (b ? resolver(b) : rechazar(new Error('No se pudo generar la imagen.'))), 'image/png'),
    );
}

export default function EnviarComprobante({ abierto, onClose, comprobante }: { abierto: boolean; onClose: () => void; comprobante: ComprobanteParaEnviar }) {
    const [texto, setTexto] = useState(comprobante.texto);
    const [url, setUrl] = useState<string | null>(null);
    const [blob, setBlob] = useState<Blob | null>(null);
    const [error, setError] = useState('');
    const [aviso, setAviso] = useState('');

    useEffect(() => {
        if (!abierto) return;
        let vivo = true;
        let creada: string | null = null;
        setTexto(comprobante.texto);
        setError('');
        setAviso('');
        dibujarComprobante(comprobante)
            .then((b) => {
                if (!vivo) return;
                creada = URL.createObjectURL(b);
                setBlob(b);
                setUrl(creada);
            })
            .catch((e: Error) => vivo && setError(e.message));
        return () => {
            vivo = false;
            if (creada) URL.revokeObjectURL(creada);
            setUrl(null);
            setBlob(null);
        };
    }, [abierto, comprobante]);

    const nombreArchivo = `${comprobante.numero}.png`;
    const archivo = blob ? new File([blob], nombreArchivo, { type: 'image/png' }) : null;
    const puedeCompartir = !!archivo && typeof navigator !== 'undefined' && !!navigator.canShare && navigator.canShare({ files: [archivo] });
    const chat = enlaceChat(comprobante.whatsapp, texto);

    const descargar = () => {
        if (!url) return;
        const a = document.createElement('a');
        a.href = url;
        a.download = nombreArchivo;
        a.click();
    };

    const enviar = async () => {
        if (!archivo) return;
        if (puedeCompartir) {
            try {
                await navigator.share({ files: [archivo], text: texto, title: `${comprobante.titulo} ${comprobante.numero}` });
                setAviso('Se abrió el menú para compartir con la imagen y el texto. Revisá en el chat que se haya enviado.');
                return;
            } catch (e) {
                if ((e as Error).name === 'AbortError') return;
            }
        }
        const ventana = window.open(chat, '_blank', 'noopener');
        descargar();
        setAviso(
            `${ventana === null ? 'El navegador bloqueó la ventana de WhatsApp: tocá «Solo el texto». ' : 'Se abrió el chat con el texto escrito. '}` +
                `La imagen ${nombreArchivo} quedó descargada: adjuntala en el chat y tocá enviar.`,
        );
    };

    const copiar = async () => {
        try {
            await navigator.clipboard.writeText(texto);
            setAviso('Texto copiado: pegalo en el chat del cliente.');
        } catch {
            setAviso('El navegador no permitió copiar: seleccioná el texto y copialo a mano.');
        }
    };

    return (
        <Modal abierto={abierto} titulo={`Enviar ${comprobante.titulo.toLowerCase()} ${comprobante.numero}`} onClose={onClose}>
            <div className="space-y-4">
                {error ? (
                    <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                        {error}
                    </p>
                ) : url ? (
                    <img src={url} alt={`Vista previa de ${comprobante.numero}`} className="mx-auto max-h-[45vh] rounded-lg border border-gray-200 shadow-sm" />
                ) : (
                    <p className="text-sm text-gray-500">Generando la imagen…</p>
                )}
                <label className="block text-sm">
                    <span className="mb-1 block font-medium text-gray-700">Texto (podés retocarlo)</span>
                    <textarea value={texto} onChange={(e) => setTexto(e.target.value)} rows={8} className={`${inputClase} text-sm`} />
                </label>
                {!comprobante.whatsapp && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {comprobante.cliente
                            ? 'El cliente no tiene un WhatsApp o celular con código de país: WhatsApp se abre sin chat elegido.'
                            : 'Venta sin cliente: WhatsApp se abre sin chat elegido.'}
                    </p>
                )}
                <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:justify-end">
                    <button type="button" onClick={enviar} disabled={!url} className={`${botonPrimario} bg-emerald-600 hover:bg-emerald-700`}>
                        <Send className="size-4" aria-hidden /> Enviar imagen y texto
                    </button>
                    <a href={chat} target="_blank" rel="noopener noreferrer" className={botonSecundario}>
                        <MessageCircle className="size-4" aria-hidden /> Solo el texto
                    </a>
                    <button type="button" onClick={copiar} className={botonSecundario}>
                        <ClipboardCopy className="size-4" aria-hidden /> Copiar texto
                    </button>
                    <button type="button" onClick={descargar} disabled={!url} className={botonSecundario}>
                        <Download className="size-4" aria-hidden /> Descargar imagen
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
