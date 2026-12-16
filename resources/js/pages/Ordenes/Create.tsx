/**
 * Nueva orden de reparación (recepción del equipo): /panel/ordenes/nueva.
 *
 * Etapa 15, recepción rápida. A la vista, en este orden: cliente, equipo (tipo y modelo
 * vinculados, con variante 4G/5G y código técnico), precio, falla y observaciones, tipo de
 * trabajo, elementos recibidos y ¿enciende?, entrega estimada y acceso al dispositivo. El
 * resto (técnico, color, IMEI, checklist, daños, accesorios…) va en «Opciones avanzadas»,
 * plegado: ahí nunca hay nada obligatorio.
 *
 * «Revisar y crear» valida en Laravel y reserva el número (vista previa). «Volver y
 * corregir» lo libera; «Confirmar» crea la orden con ese número (un doble clic no crea dos).
 * Después se puede mandar la orden por WhatsApp o seguir con otra (mismo cliente, otro
 * equipo…): nunca se copian credenciales, accesorios ni elementos recibidos.
 */
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { esPasada } from '@/components/ordenes/recepcion/entrega';
import { Formulario } from '@/components/ordenes/recepcion/Formulario';
import type { Negocio, OrdenParaCliente } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import { PanelRecibida } from '@/components/ordenes/recepcion/PanelRecibida';
import { leerRecordado } from '@/components/ordenes/recepcion/recordado';
import type { Inicial } from '@/components/ordenes/recepcion/recordado';
import AdminLayout from '@/layouts/AdminLayout';
import type { ClienteElegido, OpcionesRecepcion } from '@/types/operaciones';

type Props = {
    opciones: OpcionesRecepcion;
    ahora: string;
    cliente: ClienteElegido | null;
    recibida: OrdenParaCliente | null;
    negocio: Negocio;
};

export default function Create({ opciones, ahora, cliente, recibida, negocio }: Props) {
    const [panel, setPanel] = useState(Boolean(recibida));
    const [inicial, setInicial] = useState<Inicial>({ cliente });
    const [vuelta, setVuelta] = useState(0);

    // Después de crear, Laravel vuelve a esta página con la orden recibida.
    useEffect(() => {
        if (recibida) {
            setPanel(true);
        }
    }, [recibida?.id]);

    const seguir = (como: 'cliente' | 'equipo' | 'comunes') => {
        const r = leerRecordado(recibida?.numero);
        if (!r) {
            // Sin lo recordado (otra pestaña, recarga): al menos el cliente, que viene del servidor.
            router.visit(route('panel.ordenes.create', recibida ? { cliente: recibida.cliente_id } : {}));
            return;
        }
        const entrega = esPasada(r.fecha_estimada, new Date()) ? '' : r.fecha_estimada;
        const precio = { precio_modalidad: r.precio_modalidad, precio_desde: r.precio_desde, precio_hasta: r.precio_hasta };
        const nueva: Inicial =
            como === 'cliente'
                ? { cliente: r.cliente }
                : como === 'equipo'
                  ? {
                        cliente: r.cliente,
                        tipos_trabajo: r.tipos_trabajo,
                        tipos_detalle: r.tipos_detalle,
                        falla_declarada: r.falla_declarada,
                        ...precio,
                        fecha_estimada: entrega,
                        copiadoDe: r.numero,
                        copiados: 'cliente, falla, tipo de trabajo, precio y entrega',
                    }
                  : {
                        cliente: r.cliente,
                        ...precio,
                        fecha_estimada: entrega,
                        medio_comunicacion: r.medio_comunicacion,
                        tecnico_id: r.tecnico_id,
                        copiadoDe: r.numero,
                        copiados: 'cliente, precio, entrega, medio de aviso y técnico',
                    };
        setInicial(nueva);
        setVuelta((v) => v + 1);
        setPanel(false);
        window.scrollTo({ top: 0 });
    };

    return (
        <AdminLayout title="Nueva orden de reparación">
            {panel && recibida ? (
                <PanelRecibida orden={recibida} negocio={negocio} onSeguir={seguir} />
            ) : (
                <Formulario key={vuelta} opciones={opciones} ahora={ahora} inicial={inicial} />
            )}
        </AdminLayout>
    );
}
