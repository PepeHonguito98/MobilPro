/**
 * P01 v2 — chat global del taller: mensajes, avisos y las observaciones internas de todas las
 * órdenes (cada una con el enlace a su orden). Solo para usuarios del sistema.
 */
import { route } from 'ziggy-js';
import type { MensajeChat } from '@/components/chat/Chat';
import Chat from '@/components/chat/Chat';
import AdminLayout from '@/layouts/AdminLayout';

export default function ChatIndex({ mensajes, disponible, puede_avisar }: { mensajes: MensajeChat[]; disponible: boolean; puede_avisar: boolean }) {
    return (
        <AdminLayout title="Chat del taller">
            <div className="mx-auto max-w-3xl">
                <div className="mb-3">
                    <h1 className="text-xl font-semibold text-gray-800">Chat del taller</h1>
                    <p className="text-sm text-gray-500">
                        Mensajes y avisos para todo el equipo, más las observaciones internas de cada orden. No lo ven los clientes.
                    </p>
                </div>
                {!disponible && (
                    <p className="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                        Esta base todavía no tiene la actualización del chat: se ven las notas de las órdenes, pero no se pueden enviar mensajes
                        generales.
                    </p>
                )}
                <Chat
                    urlListar={route('panel.chat.mensajes')}
                    urlEnviar={route('panel.chat.enviar')}
                    inicial={mensajes}
                    puedeEscribir={disponible}
                    puedeAvisar={puede_avisar}
                    alto="h-[calc(100dvh-17rem)] min-h-72"
                    vacio="Todavía no hay mensajes. Escribí el primero."
                />
            </div>
        </AdminLayout>
    );
}
