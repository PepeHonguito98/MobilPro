import { expect, test } from './support/fixtures';
import type { Page } from '@playwright/test';

/**
 * Menú lateral: Inicio y los accesos rápidos siempre a la vista y el resto en grupos desplegables con título;
 * «Precios de reparación» en el lugar de «Servicios» y la opción activa correcta cuando dos entradas abren la misma
 * página con distinto filtro. Solo navega (GET): no modifica datos.
 *
 * Usuario: E2E_PROGRAMADOR_EMAIL / E2E_PROGRAMADOR_PASSWORD (rol Programador: ve todo).
 */

const ORDEN = [
    'Inicio',
    'Clini',
    'Chat Global',
    'Nueva venta',
    'Lista de compras',
    'Nueva orden',
    'Nuevo cliente',
    'Taller',
    'Órdenes',
    'Historial de órdenes',
    'Peticiones a aprobar',
    'Clientes',
    'Historial de ventas',
    'Repuestos',
    'Productos',
    'Equipos',
    'Faltantes',
    'Precios de reparación',
    'Precios de la competencia',
    'Compras',
    'Pedidos a importadores',
    'Proveedores',
    'Repuestos por reponer',
    'Caja',
    'Cuentas',
    'Por pagar',
    'Divisas',
    'Análisis e informes',
    'Rendimiento',
    'Estadísticas del equipo',
    'Base de datos',
    'Usuarios',
];

const GRUPOS = ['Taller y órdenes', 'Ventas y clientes', 'Inventario', 'Compras y proveedores', 'Finanzas', 'Análisis', 'Administración'];

const menu = (page: Page) => page.locator('aside nav');

/** Nombre de las opciones marcadas como activas. */
async function activas(page: Page): Promise<string[]> {
    return menu(page).locator('.menu-item-active').evaluateAll((nodos) => nodos.map((n) => (n as HTMLElement).title));
}

/** Abre un grupo desplegable del menú (si ya está abierto, no hace nada). */
async function abrirGrupo(page: Page, nombre: string): Promise<void> {
    const boton = menu(page).getByRole('button', { name: nombre, exact: true });
    if ((await boton.getAttribute('aria-expanded')) === 'false') {
        await boton.click();
    }
}

test('el menú tiene el orden pedido, en 9 bloques (7 desplegables) y sin las entradas quitadas', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.goto('/panel');

    const opciones = await menu(page).locator('li > [title]').evaluateAll((nodos) =>
        nodos.map((n) => ((n as HTMLElement).title ?? '').replace(' (próximamente)', '')),
    );
    expect(opciones).toEqual(ORDEN);
    await expect(menu(page).locator(':scope > div')).toHaveCount(9);
    for (const grupo of GRUPOS) {
        await expect(menu(page).getByRole('button', { name: grupo, exact: true })).toBeVisible();
    }

    for (const quitada of ['Gastos', 'Centro de simulación', 'Reseteo de datos']) {
        await expect(menu(page).getByText(quitada, { exact: true })).toHaveCount(0);
    }
});

test('«Precios de reparación» ocupa el lugar de «Servicios» y abre la lista de precios', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.goto('/panel');
    await abrirGrupo(page, 'Inventario');

    await expect(menu(page).locator('[title="Servicios (próximamente)"]')).toHaveCount(0);
    await expect(menu(page).getByRole('link', { name: 'Precios de reparación' })).toHaveAttribute('href', /\/panel\/precios-reparacion$/);
});

test('entre dos entradas de la misma página se marca solo la que corresponde al filtro', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.goto('/panel');

    const casos: [string, string, RegExp][] = [
        ['Taller y órdenes', 'Órdenes', /\/panel\/ordenes\?vista=todas$/],
        ['Taller y órdenes', 'Historial de órdenes', /\/panel\/ordenes\?.*estado=entregado/],
        ['Inventario', 'Repuestos', /\/panel\/inventario$/],
        ['Inventario', 'Productos', /\/panel\/inventario\?clasificacion=insumos$/],
        ['Finanzas', 'Caja', /\/panel\/caja-del-dia$/],
        ['Administración', 'Base de datos', /\/panel\/dispositivos$/],
    ];

    for (const [grupo, nombre, url] of casos) {
        await abrirGrupo(page, grupo);
        await menu(page).getByRole('link', { name: nombre, exact: true }).click();
        await expect(page).toHaveURL(url);
        await expect.poll(() => activas(page)).toEqual([nombre]);
    }
});

test('con el menú contraído los bloques conservan sus líneas y no se ven los textos', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/panel');
    await page.screenshot({ path: 'test-results/menu-expandido.png', fullPage: true });

    await page.getByRole('button', { name: 'Abrir o cerrar el menú' }).click();
    await expect(menu(page).getByText('Historial de órdenes', { exact: true })).toBeHidden();
    await page.screenshot({ path: 'test-results/menu-contraido.png', fullPage: true });
});

test('el grupo de la página actual empieza abierto y lo que se abre a mano se recuerda', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.goto('/panel/proveedores');
    await expect(menu(page).getByRole('button', { name: 'Compras y proveedores', exact: true })).toHaveAttribute('aria-expanded', 'true');
    await expect(menu(page).getByRole('link', { name: 'Proveedores', exact: true })).toBeVisible();

    const analisis = menu(page).getByRole('button', { name: 'Análisis', exact: true });
    await analisis.click();
    await expect(analisis).toHaveAttribute('aria-expanded', 'true');
    await page.reload();
    await expect(menu(page).getByRole('button', { name: 'Análisis', exact: true })).toHaveAttribute('aria-expanded', 'true');
    await menu(page).getByRole('button', { name: 'Análisis', exact: true }).click(); // deja el estado como estaba
});
