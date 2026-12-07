import type { Apariencia, EstadoSimulacion } from '@/types/ajustes';
import type { Capacidad, RolActual } from '@/types/permisos';
import type { Auth } from '@/types/auth';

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
            // Panel flotante del programador (null para cualquier otro usuario).
            programador: {
                roles: { valor: string; texto: string; descripcion: string }[];
                vista_previa: { clave: string; nombre: string } | null;
            } | null;
            [key: string]: unknown;
        };
    }
}
