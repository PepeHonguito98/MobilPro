/**
 * Campos de un contacto (tipo, dato, etiqueta, observaciones). Los usan el alta de
 * cliente (varios contactos) y el modal de la ficha. La validación la hace Laravel.
 */
import type { Opcion } from '@/types/clientes';
import { Campo, inputClase } from './ui';

export type ContactoEditable = {
    tipo: string;
    valor: string;
    etiqueta: string;
    observaciones: string;
    principal: boolean;
    /** Correcciones funcionales: número internacional corregido a mano (casos especiales). */
    numero_manual?: string;
};

export const contactoVacio = (principal = false): ContactoEditable => ({ tipo: 'whatsapp', valor: '', etiqueta: '', observaciones: '', principal });

const AYUDA: Record<string, { placeholder: string; ayuda?: string; modo?: 'tel' | 'email' | 'url' }> = {
    telefono: { placeholder: 'Ej.: 261 635-0112', ayuda: 'Con código de área. Se pasa solo al formato internacional (+549…).', modo: 'tel' },
    whatsapp: { placeholder: 'Ej.: 261 635-0112', ayuda: 'Con código de área. Se pasa solo al formato internacional para abrir WhatsApp directo.', modo: 'tel' },
    email: { placeholder: 'nombre@correo.com', modo: 'email' },
    instagram: { placeholder: '@usuario o enlace al perfil' },
    facebook: { placeholder: 'Enlace al perfil (https://…)', modo: 'url' },
    red_social: { placeholder: 'Enlace o usuario' },
    otro: { placeholder: 'Dato de contacto' },
};

type Props = {
    contacto: ContactoEditable;
    tipos: Opcion[];
    onChange: (cambios: Partial<ContactoEditable>) => void;
    errores: { tipo?: string; valor?: string; etiqueta?: string; observaciones?: string; numero_manual?: string };
};

export default function CamposContacto({ contacto, tipos, onChange, errores }: Props) {
    const ayuda = AYUDA[contacto.tipo] ?? AYUDA.otro;

    return (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-[10rem_1fr]">
            <Campo label="Tipo" error={errores.tipo}>
                <select value={contacto.tipo} onChange={(e) => onChange({ tipo: e.target.value })} className={inputClase}>
                    {tipos.map((t) => (
                        <option key={t.valor} value={t.valor}>
                            {t.texto}
                        </option>
                    ))}
                </select>
            </Campo>
            <Campo label="Dato de contacto" ayuda={ayuda.ayuda} error={errores.valor}>
                <input
                    type={ayuda.modo === 'email' ? 'email' : 'text'}
                    inputMode={ayuda.modo}
                    maxLength={255}
                    value={contacto.valor}
                    onChange={(e) => onChange({ valor: e.target.value })}
                    placeholder={ayuda.placeholder}
                    className={inputClase}
                />
            </Campo>
            {(contacto.tipo === 'telefono' || contacto.tipo === 'whatsapp') && (
                <details className="sm:col-span-2" open={Boolean(contacto.numero_manual) || Boolean(errores.numero_manual)}>
                    <summary className="cursor-pointer text-xs text-gray-600">Corregir el formato internacional a mano (casos especiales)</summary>
                    <Campo label="Número internacional" ayuda="Solo si la conversión automática no sirve. Ej.: +54 9 261 635-0112" error={errores.numero_manual}>
                        <input
                            type="text"
                            inputMode="tel"
                            maxLength={25}
                            value={contacto.numero_manual ?? ''}
                            onChange={(e) => onChange({ numero_manual: e.target.value })}
                            placeholder="+54 9 …"
                            className={inputClase}
                        />
                    </Campo>
                </details>
            )}
            <Campo label="Etiqueta (opcional)" error={errores.etiqueta}>
                <input
                    type="text"
                    maxLength={80}
                    value={contacto.etiqueta}
                    onChange={(e) => onChange({ etiqueta: e.target.value })}
                    placeholder="Personal, trabajo…"
                    className={inputClase}
                />
            </Campo>
            <Campo label="Observaciones (opcional)" error={errores.observaciones}>
                <input
                    type="text"
                    maxLength={1000}
                    value={contacto.observaciones}
                    onChange={(e) => onChange({ observaciones: e.target.value })}
                    placeholder="Ej.: llamar después de las 18"
                    className={inputClase}
                />
            </Campo>
        </div>
    );
}
