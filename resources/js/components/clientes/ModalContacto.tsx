/**
 * Alta y edición de un contacto desde la ficha del cliente.
 * Laravel valida el dato según el tipo y mantiene un único contacto principal.
 */
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect } from 'react';
import { route } from 'ziggy-js';
import type { Contacto, Opcion } from '@/types/clientes';
import CamposContacto, { contactoVacio } from './CamposContacto';
import type { ContactoEditable } from './CamposContacto';
import { Modal, botonPrimario, botonSecundario } from './ui';

type Props = {
    abierto: boolean;
    clienteId: number;
    contacto: Contacto | null; // null = nuevo
    esPrimero: boolean;
    tipos: Opcion[];
    onClose: () => void;
    /** Otras rutas (p. ej., los contactos de un proveedor). Sin esto, las del cliente `clienteId`. */
    urls?: { crear: string; editar: (contactoId: number) => string };
};

const editable = (c: Contacto | null, esPrimero: boolean): ContactoEditable =>
    c
        ? {
              tipo: c.tipo,
              valor: c.valor,
              etiqueta: c.etiqueta ?? '',
              observaciones: c.observaciones ?? '',
              principal: c.principal,
              numero_manual: c.normalizacion === 'manual' ? (c.normalizado ?? '') : '',
          }
        : contactoVacio(esPrimero);

export default function ModalContacto({ abierto, clienteId, contacto, esPrimero, tipos, onClose, urls }: Props) {
    const { data, setData, post, put, processing, errors, clearErrors } = useForm(editable(contacto, esPrimero));

    // Al abrir, el formulario arranca con el contacto elegido (o vacío).
    useEffect(() => {
        if (abierto) {
            setData(editable(contacto, esPrimero));
            clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [abierto, contacto?.id]);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        const opciones = { preserveScroll: true, onSuccess: () => onClose() };
        if (contacto) {
            put(urls ? urls.editar(contacto.id) : route('panel.clientes.contactos.update', { cliente: clienteId, contacto: contacto.id }), opciones);
        } else {
            post(urls ? urls.crear : route('panel.clientes.contactos.store', clienteId), opciones);
        }
    };

    return (
        <Modal abierto={abierto} titulo={contacto ? 'Editar contacto' : 'Agregar contacto'} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <CamposContacto contacto={data} tipos={tipos} onChange={(c) => setData({ ...data, ...c })} errores={errors} />
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input
                        type="checkbox"
                        checked={data.principal}
                        onChange={(e) => setData('principal', e.target.checked)}
                        className="size-4 accent-brand-500"
                    />
                    Contacto principal {contacto?.principal ? '' : '(reemplaza al actual)'}
                </label>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : contacto ? 'Guardar contacto' : 'Agregar contacto'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
