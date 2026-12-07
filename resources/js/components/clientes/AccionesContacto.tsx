/**
 * Botones de acción directa de un contacto (Llamar, WhatsApp, correo, enlace).
 * Las URL las arma Laravel (ClienteContacto::acciones): si no hay datos suficientes,
 * no llega ninguna acción y el contacto se muestra solo como texto.
 */
import { ExternalLink, Mail, MessageCircle, Phone } from 'lucide-react';
import type { AccionContacto } from '@/types/clientes';

const ICONOS = {
    llamar: Phone,
    whatsapp: MessageCircle,
    email: Mail,
    enlace: ExternalLink,
};

const COLORES = {
    llamar: 'text-brand-600 hover:bg-brand-50',
    whatsapp: 'text-green-600 hover:bg-green-50',
    email: 'text-brand-600 hover:bg-brand-50',
    enlace: 'text-gray-600 hover:bg-gray-100',
};

export default function AccionesContacto({ acciones, valor }: { acciones: AccionContacto[]; valor: string }) {
    if (acciones.length === 0) {
        return null;
    }

    return (
        <span className="inline-flex shrink-0 items-center gap-1">
            {acciones.map((a) => {
                const Icono = ICONOS[a.tipo];
                const externo = a.tipo === 'whatsapp' || a.tipo === 'enlace';
                return (
                    <a
                        key={a.tipo}
                        href={a.url}
                        target={externo ? '_blank' : undefined}
                        rel={externo ? 'noopener noreferrer' : undefined}
                        title={`${a.texto}: ${valor}`}
                        aria-label={`${a.texto}: ${valor}`}
                        className={`inline-flex size-8 items-center justify-center rounded-lg border border-gray-200 bg-white ${COLORES[a.tipo]}`}
                    >
                        <Icono className="size-4" aria-hidden="true" />
                    </a>
                );
            })}
        </span>
    );
}
