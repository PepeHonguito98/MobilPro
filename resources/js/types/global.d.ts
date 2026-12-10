import type { Apariencia, EstadoSimulacion } from '@/types/ajustes';
import type { Capacidad, RolActual } from '@/types/permisos';
import type { Auth } from '@/types/auth';
import type { PreferenciaSonido } from '@/lib/sonido';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            // Etapa 13 (HandleInertiaRequests::share)
            apariencia: Apariencia;
            simulacion: EstadoSimulacion;
            // Etapa 16A: capacidades efectivas y rol (solo para mostrar u ocultar; Laravel controla cada acción).
            capacidades: Capacidad[];
            rol: RolActual | null;
            // Selector de vista de trabajo (null sin rol): roles elegibles y el activo. Solo visual.
            vista_rol: {
                propio: string;
                activa: string;
                roles: { valor: string; texto: string; descripcion: string }[];
            } | null;
            // Sonido de las notificaciones elegido por el usuario.
            sonido: PreferenciaSonido;
            [key: string]: unknown;
        };
    }
}
