import { execSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { expect, test } from '../support/fixtures';
import type { Page } from '@playwright/test';

/**
 * Auditoría de pantallas chicas: recorre las páginas del panel en la DEMO local a 360, 768 y 1366 px y anota cada
 * elemento visible que queda fuera de la vista (cortado por el borde). No cuenta lo que está dentro de un contenedor con
 * desplazamiento horizontal propio (las tablas anchas se deslizan con el dedo dentro de su recuadro).
 *
 * Solo navegación (GET): no guarda nada. Informe en test-results/auditoria-pantallas-chicas/informe.json y una captura
 * de cada página con problemas.
 *
 * Uso: npx playwright test e2e/auditoria/pantallas-chicas.spec.ts --project=chromium --reporter=list
 * (con E2E_PROGRAMADOR_EMAIL / E2E_PROGRAMADOR_PASSWORD). Con AUDITORIA_RUTAS="/panel/ventas/nueva,/panel" revisa solo esas.
 */

const ANCHOS = [
    { nombre: '360', width: 360, height: 740 },
    { nombre: '768', width: 768, height: 1024 },
    { nombre: '1366', width: 1366, height: 860 },
];

/** Rutas GET que no son páginas (descargas, datos para buscadores, eventos en vivo). */
const NO_PAGINAS = /buscar|opciones|recientes|mensajes|exportar|eventos|historial$|comprobante|archivo|foto|logo|precios-proveedor|compras\/proveedores|pedidos\/proveedores|novedades$/;

/** Fichas de muestra de la DEMO (ids que existen en la base ficticia). */
const FICHAS = [
    '/panel/clientes/100',
    '/panel/clientes/100/editar',
    '/panel/clientes/100/billetera',
    '/panel/ordenes/20',
    '/panel/ordenes/11',
    '/panel/ventas/20',
    '/panel/proveedores/6',
    '/panel/finanzas/proveedores/6',
    '/panel/inventario/1/editar',
    '/panel/inventario/recuentos/9',
    '/panel/dispositivos/1/editar',
    '/panel/equipos/116/editar',
];

/** AUDITORIA_CAPTURAR=1: captura todas las páginas en celular y tablet, tengan o no problemas. */
const CAPTURAR_TODO = Boolean(process.env.AUDITORIA_CAPTURAR);

type Fuera = { selector: string; texto: string; izquierda: number; derecha: number; ancho: number };

function rutasDelPanel(): string[] {
    if (process.env.AUDITORIA_RUTAS) {
        return process.env.AUDITORIA_RUTAS.split(',').map((r) => r.trim());
    }
    const lista = JSON.parse(execSync('php artisan route:list --method=GET --path=panel --json', { encoding: 'utf-8' })) as { uri: string }[];
    const simples = lista
        .map((r) => `/${r.uri}`)
        .filter((u) => !u.includes('{') && !NO_PAGINAS.test(u));
    return [...new Set([...simples, ...FICHAS])];
}

/** Elementos visibles que se salen por un costado (solo el más externo de cada rama). */
async function fueraDeVista(page: Page): Promise<Fuera[]> {
    return page.evaluate(() => {
        const vw = document.documentElement.clientWidth;
        const sale = (el: Element): boolean => {
            const r = el.getBoundingClientRect();
            if (r.width <= 1 || r.height <= 1) return false;
            // Totalmente afuera = oculto a propósito (menú lateral cerrado, paneles fuera de pantalla).
            if (r.right <= 0 || r.left >= vw) return false;
            if (r.right <= vw + 1 && r.left >= -1) return false;
            const cs = getComputedStyle(el);
            if (cs.visibility === 'hidden' || cs.display === 'none' || Number(cs.opacity) === 0) return false;
            // Dentro de un contenedor que se desplaza de costado: se ve deslizando.
            for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
                const s = getComputedStyle(p);
                if (s.overflowX === 'auto' || s.overflowX === 'scroll') return false;
            }
            return true;
        };
        const nombre = (el: Element): string => {
            const clases = typeof el.className === 'string' ? el.className.trim().split(/\s+/).slice(0, 6).join('.') : '';
            const padre = el.parentElement;
            const pc = padre && typeof padre.className === 'string' ? padre.className.trim().split(/\s+/).slice(0, 4).join('.') : '';
            return `${padre?.tagName.toLowerCase() ?? ''}${pc ? '.' + pc : ''} > ${el.tagName.toLowerCase()}${clases ? '.' + clases : ''}`;
        };
        const resultado: Fuera[] = [];
        for (const el of Array.from(document.querySelectorAll('body *'))) {
            if (!sale(el)) continue;
            if (el.parentElement && el.parentElement !== document.body && sale(el.parentElement)) continue;
            const r = el.getBoundingClientRect();
            resultado.push({
                selector: nombre(el),
                texto: (el.textContent ?? '').replace(/\s+/g, ' ').trim().slice(0, 80),
                izquierda: Math.round(r.left),
                derecha: Math.round(r.right),
                ancho: vw,
            });
        }
        return resultado;
    });
}

async function elegirEntorno(page: Page, entorno: string | null): Promise<void> {
    const estado = await page.evaluate(async (entorno) => {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        const r = await fetch('/panel/ajustes/simulacion', {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', Accept: 'text/html', 'X-CSRF-TOKEN': token },
            body: JSON.stringify({ alcance: 'propio', entorno }),
            credentials: 'same-origin',
            redirect: 'manual',
        });
        return r.type === 'opaqueredirect' ? 200 : r.status;
    }, entorno);
    expect(estado).toBeLessThan(400);
}

test('nada queda fuera de la vista en pantallas chicas', async ({ sesion }) => {
    test.setTimeout(40 * 60_000);
    const carpeta = 'test-results/auditoria-pantallas-chicas';
    mkdirSync(carpeta, { recursive: true });
    const { page } = await sesion('programador');
    const informe: Record<string, Record<string, Fuera[] | string>> = {};

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    await page.goto('/panel'); // consume el aviso del cambio de base
    try {
        // AUDITORIA_ANCHOS="360,768": solo esos anchos (de a uno se carga menos el servidor local).
        const elegidos = (process.env.AUDITORIA_ANCHOS ?? '').split(',').filter(Boolean);
        for (const ancho of ANCHOS.filter((a) => elegidos.length === 0 || elegidos.includes(a.nombre))) {
            await page.setViewportSize({ width: ancho.width, height: ancho.height });
            for (const ruta of rutasDelPanel()) {
                try {
                    const respuesta = await page.goto(ruta, { waitUntil: 'networkidle', timeout: 30_000 });
                    if (!respuesta || !(respuesta.headers()['content-type'] ?? '').includes('text/html')) continue;
                    if ((await page.locator('main').count()) === 0) continue;
                } catch (e) {
                    (informe[ruta] ??= {})[ancho.nombre] = `no abrió: ${(e as Error).message.split('\n')[0]}`;
                    continue;
                }
                const fuera = await fueraDeVista(page);
                if (fuera.length > 0) {
                    (informe[ruta] ??= {})[ancho.nombre] = fuera;
                }
                if (ancho.width < 1024 && (fuera.length > 0 || CAPTURAR_TODO)) {
                    await page.screenshot({ path: `${carpeta}/${ancho.nombre}${ruta.replace(/\//g, '_')}.png`, fullPage: true });
                }
            }

            // Lo que se despliega: menú lateral (móvil), menú del usuario y campanita.
            await page.goto('/panel', { waitUntil: 'networkidle' });
            const desplegables: [string, () => Promise<void>][] = [
                ['menú lateral', () => page.getByRole('button', { name: 'Abrir o cerrar el menú' }).click()],
                ['menú del usuario', () => page.locator('header').getByRole('button').last().click()],
                ['campanita', () => page.locator('header').getByRole('button', { name: /notificaciones/i }).first().click()],
            ];
            for (const [nombre, abrir] of desplegables) {
                try {
                    await page.goto('/panel', { waitUntil: 'networkidle' });
                    await abrir();
                    await page.waitForTimeout(400);
                    const fuera = await fueraDeVista(page);
                    if (fuera.length > 0) {
                        (informe[`(${nombre})`] ??= {})[ancho.nombre] = fuera;
                        await page.screenshot({ path: `${carpeta}/${ancho.nombre}_${nombre.replace(/\s/g, '-')}.png` });
                    }
                } catch (e) {
                    (informe[`(${nombre})`] ??= {})[ancho.nombre] = `no abrió: ${(e as Error).message.split('\n')[0]}`;
                }
            }
        }
    } finally {
        writeFileSync(`${carpeta}/informe.json`, JSON.stringify(informe, null, 2));
        await page.setViewportSize({ width: 1366, height: 860 });
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }

    const conProblemas = Object.entries(informe).filter(([, porAncho]) => Object.values(porAncho).some((v) => Array.isArray(v)));
    expect(conProblemas.map(([ruta, porAncho]) => `${ruta}: ${Object.keys(porAncho).join(', ')}`)).toEqual([]);
});
