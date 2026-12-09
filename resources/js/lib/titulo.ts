/**
 * Nombre que acompaña al título de la pestaña del navegador: el nombre comercial de la
 * identidad activa (Ajustes → Apariencia), que llega en cada página como
 * `apariencia.nombre_comercial`. Sin él (pantallas de ingreso), el nombre de la app.
 */
let nombre: string | null = null;

export function fijarNombreTitulo(valor: string | null | undefined): void {
    nombre = valor && valor.trim() !== '' ? valor : null;
}

export function nombreTitulo(): string {
    return nombre ?? (import.meta.env.VITE_APP_NAME || 'MobilPro');
}
