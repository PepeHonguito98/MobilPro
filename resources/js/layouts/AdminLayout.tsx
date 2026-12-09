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
 * - Con el modo simulación activado muestra el aviso fijo "SIMULACIÓN ACTIVA" y el botón
 *   flotante "Eventos de simulación".
 */
import { Head, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import Requisitos from '@/components/Requisitos';
import PanelSimulacion, { AvisoSimulacion } from '@/components/simulacion/PanelSimulacion';
import { aplicarTema } from '@/lib/tema';
import { fijarNombreTitulo } from '@/lib/titulo';
import Header from './admin/Header';
import PanelProgramador, { AvisoVistaPrevia } from './admin/PanelProgramador';
import Sidebar from './admin/Sidebar';

type Props = {
    title: string;
    children: ReactNode;
};

export default function AdminLayout({ title, children }: Props) {
    const [collapsed, setCollapsed] = useState(false);
    const [mobileOpen, setMobileOpen] = useState(false);
    const { apariencia, simulacion } = usePage().props;
    // Antes de <Head>: el título de la pestaña lleva el nombre de la identidad activa.
    fijarNombreTitulo(apariencia?.nombre_comercial);

    useEffect(() => {
        if (apariencia) {
            aplicarTema(apariencia.colores, apariencia.originales);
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
            {/* <title> del navegador: «título - nombre comercial de la identidad activa» (app.tsx). */}
            <Head title={title} />

            <Sidebar collapsed={collapsed} mobileOpen={mobileOpen} onNavigate={() => setMobileOpen(false)} />

            {/* Fondo oscuro detrás del menú en móvil; al tocarlo se cierra. */}
            {mobileOpen && <div className="fixed inset-0 z-40 bg-gray-900/50 lg:hidden" onClick={() => setMobileOpen(false)} />}

            {/* Columna derecha: se corre a la derecha el ancho del sidebar. overflow-x-clip: la página
                nunca se desplaza de costado; lo ancho se desplaza dentro de su propio contenedor. */}
            <div className={`min-w-0 overflow-x-clip transition-all duration-300 ${collapsed ? 'lg:ml-[90px]' : 'lg:ml-[290px]'}`}>
                {/* Aviso y barra superior quedan juntos fijos arriba al hacer scroll. */}
                <div className="sticky top-0 z-30">
                    {simulacion?.solicitada && <AvisoSimulacion activa={simulacion.activa} />}
                    <AvisoVistaPrevia />
                    <Header title={title} mobileOpen={mobileOpen} onToggleSidebar={toggleSidebar} />
                </div>

                <main className="mx-auto w-full max-w-screen-2xl p-4 md:p-6">{children}</main>
            </div>

            {simulacion?.activa && <PanelSimulacion />}

            {/* P01c: una acción bloqueada muestra todo lo que falta y lleva a cada solución. */}
            <Requisitos />

            {/* Solo para el programador (superadministrador); para el resto no se dibuja. */}
            <PanelProgramador />
        </div>
    );
}
