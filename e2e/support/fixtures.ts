import { test as base, expect } from '@playwright/test';
import type { Browser, BrowserContext, Page } from '@playwright/test';

/**
 * Soporte de E2E para MobilPro (http://localhost:8000, base `mobilpro`).
 *
 * - Cada usuario tiene su propio contexto (cookies y sesión independientes), así varias
 *   cuentas operan a la vez.
 * - Las credenciales salen de variables de entorno: E2E_<ALIAS>_EMAIL y E2E_<ALIAS>_PASSWORD.
 * - Ningún contexto puede modificar ni eliminar clientes existentes: esos pedidos se cortan
 *   antes de llegar al servidor. Crear un cliente nuevo sí está permitido.
 */

export type Sesion = { alias: string; context: BrowserContext; page: Page };

/** Cambios sobre un cliente existente (ficha, contactos, categoría, cuenta corriente, borrado). */
const CAMBIO_DE_CLIENTE = /^\/panel\/(simulacion\/)?clientes\/(?!rapido(?:[/?#]|$))[^/?#]+/;

export function credenciales(alias: string): { email: string; password: string } {
    const clave = alias.toUpperCase().replace(/[^A-Z0-9]/g, '_');
    const email = process.env[`E2E_${clave}_EMAIL`];
    const password = process.env[`E2E_${clave}_PASSWORD`];

    if (!email || !password) {
        throw new Error(`Faltan E2E_${clave}_EMAIL o E2E_${clave}_PASSWORD para el usuario «${alias}».`);
    }

    return { email, password };
}

/** Corta todo pedido que modifique o elimine un cliente existente. */
export async function protegerClientes(context: BrowserContext): Promise<void> {
    await context.route('**/panel/**', (route) => {
        const pedido = route.request();
        const ruta = new URL(pedido.url()).pathname;

        if (!['GET', 'HEAD'].includes(pedido.method()) && CAMBIO_DE_CLIENTE.test(ruta)) {
            return route.abort('blockedbyclient');
        }

        return route.continue();
    });
}

/** Abre un contexto nuevo, protegido, e inicia sesión con el usuario indicado. */
export async function iniciarSesion(browser: Browser, alias: string): Promise<Sesion> {
    const { email, password } = credenciales(alias);
    const context = await browser.newContext();
    await protegerClientes(context);

    const page = await context.newPage();
    await page.goto('/auth/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Iniciar sesión' }).click();
    await expect(page).not.toHaveURL(/\/auth\/login/);

    return { alias, context, page };
}

/**
 * `sesion(alias)` devuelve un usuario logueado en su propio contexto; todos se cierran al
 * terminar la prueba. Para operaciones simultáneas: Promise.all sobre las páginas.
 */
export const test = base.extend<{ sesion: (alias: string) => Promise<Sesion> }>({
    sesion: async ({ browser }, use) => {
        const abiertas: Sesion[] = [];

        await use(async (alias) => {
            const nueva = await iniciarSesion(browser, alias);
            abiertas.push(nueva);

            return nueva;
        });

        await Promise.all(abiertas.map((s) => s.context.close()));
    },
});

export { expect };
