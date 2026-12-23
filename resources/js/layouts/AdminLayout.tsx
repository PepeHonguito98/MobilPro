/**
 * AdminLayout.tsx — Estructura general del panel administrativo.
 *
 *   ┌──────────┬──────────────────────────────┐
 *   │          │ Header                       │
 *   │ Sidebar  ├──────────────────────────────┤
 *   │          │ children (contenido página)  │
 *   └──────────┴──────────────────────────────┘
 *
 * Cada página React lo usa así:
 *
 *   <AdminLayout title="Inicio">
 *       ...contenido de la página...
 *   </AdminLayout>
 *
 * Aquí vive el único estado del layout:
 * - collapsed:  en escritorio, el sidebar muestra solo iconos.
 * - mobileOpen: en móvil, el sidebar está desplegado.
 *
 * Etapa 13:
 * - Aplica los colores de Ajustes > Apariencia (así un cambio guardado se ve sin recargar).
 * - En las bases DEMO y PRUEBA muestra siempre el aviso fijo y el marco (AvisoDemo).
 */
import { Head, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import Requisitos from '@/components/Requisitos';
import { AvisoLocalCerrado } from '@/components/ajustes/LocalCerrado';
import ChatFlotante from '@/components/clini/ChatFlotante';
import { BordeAvatar } from '@/components/avatar/Avatar';
import { AvisoDemo } from '@/components/entorno/Entorno';
import PanelSimulacion from '@/components/simulacion/PanelSimulacion';
import { usePuede } from '@/lib/permisos';
import { aplicarTema } from '@/lib/tema';
import { fijarNombreTitulo } from '@/lib/titulo';
import { NovedadesPendientes } from '@/components/novedades/ModalNovedades';
import Header from './admin/Header';
import SelectorVista from './admin/SelectorVista';
import Sidebar from './admin/Sidebar';

type Props = {
    title: string;
    children: ReactNode;
};

export default function AdminLayout({ title, children }: Props) {
    const [collapsed, setCollapsed] = useState(false);
    const [mobileOpen, setMobileOpen] = useState(false);
    const { component, props } = usePage();
    const { apariencia, simulacion, simulador, flash } = props;
    const puede = usePuede();
    // Estas pantallas ya muestran su error.
    const error = ['Dispositivos/Index', 'Reseteo/Index'].includes(component)
        ? null
        : ((flash as { error?: string | null } | undefined)?.error ?? null);
    // Antes de <Head>: el título de la pestaña lleva el nombre de la identidad activa.
    fijarNombreTitulo(apariencia?.nombre_comercial);

    useEffect(() => {
        if (apariencia) {
            aplicarTema(apariencia.colores, apariencia.originales);
            // Ícono de la pestaña: Inertia no vuelve a cargar el <head> al activar otra configuración o cambiar el logo.
            document.querySelectorAll<HTMLLinkElement>('link[rel="icon"], link[rel="apple-touch-icon"]').forEach((l) => {
                if (l.getAttribute('href') !== apariencia.logos.compacto.claro) {
                    l.removeAttribute('type');
                    l.href = apariencia.logos.compacto.claro;
                }
            });
        }
    }, [apariencia]);

    // El mismo botón hace cosas distintas según el tamaño de pantalla
    // (lg = 1024px, el mismo punto de corte que usa Tailwind).
    const toggleSidebar = () => {
        if (window.innerWidth >= 1024) {
            setCollapsed(!collapsed);
        } else {
            setMobileOpen(!mobileOpen);
        }
    };

    return (
        <div className="min-h-screen">
            {/* <title> del navegador: «MobilPro - título» (inertia.tsx). */}
            <Head title={title} />
            <BordeAvatar />
            {/* Novedades del sistema que la persona todavía no vio en esta página (y las del menú de usuario). */}
            <NovedadesPendientes />

            <Sidebar collapsed={collapsed} mobileOpen={mobileOpen} onNavigate={() => setMobileOpen(false)} />

            {/* Fondo oscuro detrás del menú en móvil; al tocarlo se cierra. */}
            {mobileOpen && <div className="fixed inset-0 z-40 bg-gray-900/50 lg:hidden" onClick={() => setMobileOpen(false)} />}

            {/* Columna derecha: se corre a la derecha el ancho del sidebar. overflow-x-clip: la página
                nunca se desplaza de costado; lo ancho se desplaza dentro de su propio contenedor. */}
            <div className={`min-w-0 overflow-x-clip transition-all duration-300 ${collapsed ? 'lg:ml-[90px]' : 'lg:ml-[290px]'}`}>
                {/* Aviso y barra superior quedan juntos fijos arriba al hacer scroll. */}
                <div className="sticky top-0 z-30">
                    <AvisoDemo />
                    <AvisoLocalCerrado />
                    <Header title={title} mobileOpen={mobileOpen} onToggleSidebar={toggleSidebar} />
                </div>

                <main className="mx-auto w-full max-w-screen-2xl p-4 md:p-6">
                    {error && (
                        <p role="alert" className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            {error}
                        </p>
                    )}
                    {children}
                </main>
            </div>

            {simulador && simulacion?.activa && props.entorno.clave === 'demo' && <PanelSimulacion />}

            {/* P01c: una acción bloqueada muestra todo lo que falta y lleva a cada solución. */}
            <Requisitos />

            {/* Vista de trabajo por rol: para todos los usuarios con rol. */}
            <SelectorVista />

            {/* Chat con Clini, en todas las páginas, para quien puede usarla y lo encendió en la página Clini. */}
            {puede('clini.usar') && props.clini_chat && <ChatFlotante />}
        </div>
    );
}
