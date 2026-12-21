import { expect, test } from './support/fixtures';
import type { Page } from '@playwright/test';

/**
 * Menú lateral: orden pedido por el negocio, «Servicios» deshabilitada y la opción activa
 * correcta cuando dos entradas abren la misma página con distinto filtro.
 * Solo navega (GET): no modifica datos.
 *
 * Usuario: E2E_PROGRAMADOR_EMAIL / E2E_PROGRAMADOR_PASSWORD (rol Programador: ve todo).
 */

const ORDEN = [
    'Inicio',
    'Clini',
    'Chat Global',
    'Nueva venta',
    'Nueva orden',
    'Nuevo cliente',
    'Taller',
    'Clientes',
    'Órdenes',
    'Repuestos',
    'Equipos',
    'Productos',
    'Servicios',
    'Faltantes',
    'Análisis e informes',
    'Rendimiento',
    'Caja',
    'Cuentas',
    'Por pagar',
    'Repuestos por reponer',
    'Proveedores',
    'Divisas',
    'Historial de ventas',
    'Historial de órdenes',
    'Peticiones a aprobar',
    'Base de datos',
    'Usuarios',
];

const menu = (page: Page) => page.locator('aside nav');

/** Nombre de las opciones marcadas como activas. */
async function activas(page: Page): Promise<string[]> {
    return menu(page).locator('.menu-item-active').evaluateAll((nodos) => nodos.map((n) => (n as HTMLElement).title));
}

test('el menú tiene el orden pedido, con 8 bloques y sin las entradas quitadas', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.goto('/panel');

    const opciones = await menu(page).locator('li > [title]').evaluateAll((nodos) =>
        nodos.map((n) => ((n as HTMLElement).title ?? '').replace(' (próximamente)', '')),
    );
    expect(opciones).toEqual(ORDEN);
    await expect(menu(page).locator(':scope > div')).toHaveCount(8);

    for (const quitada of ['Gastos', 'Centro de simulación', 'Reseteo de datos', 'Administración']) {
        await expect(menu(page).getByText(quitada, { exact: true })).toHaveCount(0);
    }
});

test('«Servicios» se ve deshabilitada, con la leyenda y sin enlace', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.goto('/panel');

    const servicios = menu(page).locator('[title="Servicios (próximamente)"]');
    await expect(servicios).toHaveAttribute('aria-disabled', 'true');
    await expect(servicios).toContainText('Próximamente');
    await expect(menu(page).getByRole('link', { name: 'Servicios' })).toHaveCount(0);
});

test('entre dos entradas de la misma página se marca solo la que corresponde al filtro', async ({ sesion }) => {
    const { page } = await sesion('programador');
    await page.goto('/panel');

    const casos: [string, RegExp][] = [
        ['Órdenes', /\/panel\/ordenes\?vista=todas$/],
        ['Historial de órdenes', /\/panel\/ordenes\?.*estado=entregado/],
        ['Repuestos', /\/panel\/inventario$/],
        ['Productos', /\/panel\/inventario\?clasificacion=insumos$/],
        ['Caja', /\/panel\/caja-del-dia$/],
        ['Base de datos', /\/panel\/dispositivos$/],
    ];

    for (const [nombre, url] of casos) {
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
