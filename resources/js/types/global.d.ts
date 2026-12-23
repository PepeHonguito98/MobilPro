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
            // Base en la que se trabaja (solo el Programador puede cambiarla).
            entorno: { clave: 'produccion' | 'demo' | 'prueba'; puede_cambiar: boolean };
            // Local cerrado: solo para socios y programadores (null para el resto).
            local: { cerrado: boolean; por: string | null; desde: string | null } | null;
            // MODO AVATAR (exclusivo del Programador); activo = encendido y con la base actualizada.
            avatar: { puede: boolean; encendido: boolean; activo: boolean };
            // Simulador de personas, retirado (config/simulacion.php).
            simulador: boolean;
            /** Chat flotante de Clini encendido por la persona (y puede usar Clini). */
            clini_chat: boolean;
            // Etapa 16A: capacidades efectivas y rol (solo para mostrar u ocultar; Laravel controla cada acción).
            capacidades: Capacidad[];
            rol: RolActual | null;
            // Selector de vista de trabajo (null sin rol): roles elegibles y el activo. Solo visual.
            vista_rol: {
                propio: string;
                activa: string;
                estandar: string | null;
                botones: { programador: boolean; selector: boolean };
                roles: { valor: string; texto: string; descripcion: string }[];
            } | null;
            // Sonido de las notificaciones elegido por el usuario.
            sonido: PreferenciaSonido;
            [key: string]: unknown;
        };
    }
}
