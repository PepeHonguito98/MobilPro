/**
 * Permisos (etapa 16A). La matriz vive en el backend (App\Support\Permisos\Permisos) y
 * HandleInertiaRequests comparte las capacidades efectivas del usuario. En el frontend
 * sirven solo para mostrar u ocultar: cada ruta vuelve a controlarlas en Laravel.
 */

/** Clave de capacidad, por ejemplo "ventas.crear" o "usuarios.administrar". */
export type Capacidad = string;

export type RolActual = { clave: string; nombre: string };
