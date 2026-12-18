import { expect, test } from '../support/fixtures';
import type { Page } from '@playwright/test';

/**
 * Capturas de las novedades (public/novedades/<clave>/N.png), sacadas en la base DEMO (datos ficticios): así no se
 * muestran precios ni clientes reales a quien no debe verlos.
 *
 * - Usuario: E2E_PROGRAMADOR_EMAIL / E2E_PROGRAMADOR_PASSWORD (Programador). Su cuenta pasa a DEMO al empezar y vuelve
 *   al entorno del sistema al terminar (preferencia propia; no cambia el de los demás).
 * - Solo navega y saca capturas: no modifica datos del negocio.
 * - Correr solo esta carpeta y solo Chromium: npx playwright test e2e/capturas --project=chromium
 */

const CARPETA = 'public/novedades/2026-12-codigos-caja';
const CARPETA_A_MANO = 'public/novedades/2026-12-etiquetas-a-mano';

/** Solo para la captura: sin el marco violeta de la DEMO y sin los totales en pesos. */
async function limpiar(page: Page): Promise<void> {
    await page.addStyleTag({ content: '.fixed.inset-0.border-4 { display: none !important; }' });
    await page.evaluate(() => {
        const totales = [...document.querySelectorAll('main p')].find((p) => p.textContent === 'Costo del stock');
        totales?.closest('.grid')?.setAttribute('style', 'display: none');
    });
}

/** Cambia el entorno propio de la cuenta (null = el del sistema). */
async function elegirEntorno(page: Page, entorno: string | null): Promise<void> {
    const estado = await page.evaluate(async (entorno) => {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        const r = await fetch('/panel/ajustes/simulacion', {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', Accept: 'text/html', 'X-CSRF-TOKEN': token },
            body: JSON.stringify({ alcance: 'propio', entorno }),
            credentials: 'same-origin',
            // Responde con una redirección a Preferencias: no se sigue (con PUT daría 405).
            redirect: 'manual',
        });
        return r.type === 'opaqueredirect' ? 200 : r.status;
    }, entorno);
    expect(estado).toBeLessThan(400);
}

test('capturas de la novedad «Códigos de caja»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    // Vista «Detalles» (la tabla) del inventario.
    await page.addInitScript(() => window.localStorage.setItem('mobilpro.vista.inventario', 'detalles'));

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    await page.goto('/panel'); // consume el aviso «Ahora trabajás en DEMO»

    try {
        // 1. El código a la izquierda de la tabla (ordenada por caja).
        await page.goto('/panel/inventario?orden=caja&dir=asc');
        await expect(page.locator('tbody tr').first()).toContainText(/[A-Z]{2,5}-\d{3}/);
        await limpiar(page);
        // Solo la columna del artículo y los modelos técnicos, primeras filas: sin precios ni costos.
        const tabla = await page.locator('table').first().boundingBox();
        await page.screenshot({ path: `${CARPETA}/1.png`, fullPage: true, clip: { x: tabla!.x, y: tabla!.y, width: 500, height: 470 } });

        // 2. Buscar por código.
        await page.goto('/panel/inventario?buscar=sam-001');
        await expect(page.locator('tbody tr').first()).toContainText('SAM-001');
        await limpiar(page);
        const buscador = await page.getByRole('searchbox').boundingBox();
        const fila = await page.locator('tbody tr').first().boundingBox();
        await page.screenshot({
            path: `${CARPETA}/2.png`,
            fullPage: true,
            clip: { x: buscador!.x - 16, y: buscador!.y - 16, width: 520, height: fila!.y + fila!.height - buscador!.y + 32 },
        });

        // 3. El campo «Código de caja» del formulario.
        await page.locator('tbody tr').first().getByRole('link', { name: /editar/i }).first().click();
        const campo = page.getByText('Código de caja', { exact: true });
        await campo.scrollIntoViewIfNeeded();
        const caja = await campo.locator('xpath=ancestor::div[contains(@class,"grid")][1]').boundingBox();
        expect(caja).not.toBeNull();
        await page.screenshot({
            path: `${CARPETA}/3.png`,
            clip: { x: caja!.x - 16, y: Math.max(0, caja!.y - 16), width: caja!.width + 32, height: Math.min(caja!.height + 32, 560) },
        });

        // 4. La página de etiquetas (primera hoja).
        await page.evaluate(() => window.localStorage.setItem('mobilpro.etiquetas.modo', 'rango'));
        await page.goto('/panel/inventario/etiquetas?marca=SAMSUNG&hasta=6');
        await page.addStyleTag({ content: '.hoja button { display: none !important; }' }); // la ✕ no se imprime
        await page.locator('section.hoja').first().screenshot({ path: `${CARPETA}/4.png` });

        // Etiquetas a mano. 1. Lista con una caja compartida.
        await page.evaluate(() => window.localStorage.removeItem('mobilpro.etiquetas.lista'));
        await page.goto('/panel/inventario/etiquetas');
        await page.getByRole('tab', { name: /Elegir artículos/ }).click();
        const buscar = page.getByRole('searchbox', { name: 'Buscar artículos para la etiqueta' });
        for (const codigo of ['SAM-001', 'SAM-002', 'SAM-003']) {
            await buscar.fill(codigo.toLowerCase());
            await page.getByRole('button', { name: new RegExp(`^${codigo}\\b`) }).first().click();
            await expect(page.getByRole('checkbox', { name: new RegExp(codigo) })).toBeVisible();
        }
        await buscar.fill('');
        for (const codigo of ['SAM-001', 'SAM-002']) {
            await page.getByRole('checkbox', { name: new RegExp(`Elegir ${codigo}`) }).check();
        }
        await page.getByRole('button', { name: 'Juntar en una caja' }).click();
        await expect(page.getByText('Caja compartida').first()).toBeVisible();
        await page.addStyleTag({ content: '.fixed.inset-0.border-4 { display: none !important; }' });
        const panel = page.locator('div.rounded-xl', { has: buscar });
        await panel.screenshot({ path: `${CARPETA_A_MANO}/1.png` });

        // 2. Empezar en la etiqueta 3: los dos primeros lugares quedan libres.
        await page.getByLabel('Empezar en la etiqueta').selectOption('3');
        await expect(page.getByText('Lugar ya usado')).toHaveCount(2);
        const opciones = await page.getByLabel('Empezar en la etiqueta').locator('xpath=ancestor::div[1]').boundingBox();
        const hoja = page.locator('section.hoja').first();
        await hoja.scrollIntoViewIfNeeded();
        await hoja.screenshot({ path: `${CARPETA_A_MANO}/2.png` });
        expect(opciones).not.toBeNull();

        // 3. «Imprimir etiqueta» en la ficha del artículo.
        await page.goto('/panel/inventario?buscar=sam-004');
        await page.locator('tbody tr').first().getByTitle('Ver ficha del artículo').click();
        const boton = page.getByRole('link', { name: 'Imprimir etiqueta' });
        await expect(boton).toBeVisible();
        await limpiar(page);
        const pie = await boton.locator('xpath=..').boundingBox();
        await page.screenshot({ path: `${CARPETA_A_MANO}/3.png`, clip: { x: pie!.x, y: pie!.y - 8, width: pie!.width, height: pie!.height + 16 } });
        await boton.click();
        await expect(page.getByRole('checkbox', { name: /Elegir SAM-004/ })).toBeVisible();
        await page.evaluate(() => window.localStorage.removeItem('mobilpro.etiquetas.lista'));
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

/** Oculta las columnas de importes (Precio, Costo, Ganancia) de la tabla del inventario: la captura no lleva precios. */
async function sinImportes(page: Page): Promise<void> {
    await expect(page.locator('tbody tr').first()).toBeVisible();
    const columnas = await page.evaluate(() =>
        [...document.querySelectorAll('table thead th')].flatMap((th, i) => (/^(Precio|Costo|Ganancia)/.test(th.textContent?.trim() ?? '') ? [i + 1] : [])),
    );
    if (columnas.length > 0) {
        await page.addStyleTag({ content: columnas.map((n) => `table tr > :nth-child(${n})`).join(', ') + ' { display: none !important; }' });
    }
}

test('capturas de la novedad «Recuento de stock en equipo»', async ({ sesion }) => {
    test.setTimeout(180_000);
    const CARPETA_RECUENTO = 'public/novedades/2026-12-recuento-en-equipo';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.addInitScript(() => window.localStorage.setItem('mobilpro.vista.inventario', 'detalles'));

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    await page.goto('/panel');

    let abierto = false;
    try {
        await page.goto('/panel/inventario?orden=caja&dir=asc');
        // Solo si la DEMO no tiene otro recuento abierto (no se cierra uno ajeno).
        await expect(page.getByText(/Recuento de .* en curso/)).toHaveCount(0);
        await page.getByRole('button', { name: 'Recuento', exact: true }).click();
        await page.getByRole('button', { name: 'Iniciar recuento' }).click();
        await expect(page.getByText('Recuento de todo el inventario en curso')).toBeVisible();
        abierto = true;

        // 1. Todo en rojo, con la barra de avance (banda y primeras filas, sin importes ni totales).
        await page.goto('/panel/inventario?orden=caja&dir=asc');
        await sinImportes(page);
        await limpiar(page);
        await page.addStyleTag({ content: '#listado-inventario > div:first-child { display: none !important; }' });
        const banda = await page.getByText('Recuento de todo el inventario en curso').locator('xpath=ancestor::div[contains(@class,"rounded-xl")][1]').boundingBox();
        const tabla = await page.locator('table').first().boundingBox();
        await page.screenshot({ path: `${CARPETA_RECUENTO}/1.png`, fullPage: true, clip: { x: banda!.x, y: banda!.y, width: banda!.width, height: tabla!.y - banda!.y + 300 } });

        // 2. Contar en la tabla: escribir la cantidad de la primera fila (la misma que dice el sistema) y ✓ en la segunda.
        await page.getByRole('button', { name: /Contar en la tabla/ }).click();
        await expect(page.getByText('Modo edición:')).toBeVisible();
        await page.waitForURL(/recuento=pendiente/);
        const primera = page.getByRole('button', { name: /^Contar .* \(stock \d+\)$/ }).first();
        const stock = (await primera.getAttribute('aria-label'))!.match(/stock (\d+)/)![1];
        await primera.click();
        const campo = page.getByRole('textbox', { name: /Cantidad contada de/ });
        await campo.fill(stock);
        await limpiar(page);
        await sinImportes(page);
        const fila = await campo.locator('xpath=ancestor::tr[1]').boundingBox();
        const celdaStock = await campo.locator('xpath=ancestor::td[1]').boundingBox();
        const cuadro = await campo.boundingBox();
        await page.screenshot({
            path: `${CARPETA_RECUENTO}/2.png`,
            fullPage: true,
            clip: { x: fila!.x, y: fila!.y - 50, width: Math.max(celdaStock!.x + celdaStock!.width, cuadro!.x + cuadro!.width) + 16 - fila!.x, height: fila!.height * 3 + 50 },
        });
        await campo.press('Enter');
        await expect(page.getByText(/✓ \d{2}\/\d{2} \d{2}:\d{2}/).filter({ visible: true }).first()).toBeVisible();
        // Enter pasó a la siguiente roja: se cancela y se usa ✓ «Está bien» en ella.
        await page.keyboard.press('Escape');
        await page.getByRole('button', { name: /^Está bien: hay/ }).first().click();
        await expect(page.getByText(/✓ \d{2}\/\d{2} \d{2}:\d{2}/).filter({ visible: true })).toHaveCount(2);

        // 3. En el celular: las dos contadas en verde y las siguientes en rojo (artículo y Stock, el resto de la tabla se desplaza).
        await page.setViewportSize({ width: 390, height: 844 });
        await page.addStyleTag({ content: 'table tr > :nth-child(2) { display: none !important; }' }); // modelos técnicos
        const primeraFila = page.locator('tbody tr').first();
        await expect(primeraFila).toBeVisible();
        // Posición en la página completa (no en la pantalla): así no la tapan el encabezado fijo ni el aviso de la DEMO.
        const arriba = await primeraFila.evaluate((e) => e.getBoundingClientRect().top + window.scrollY);
        await page.screenshot({ path: `${CARPETA_RECUENTO}/3.png`, fullPage: true, clip: { x: 0, y: arriba - 45, width: 390, height: 560 } });
    } finally {
        await page.setViewportSize({ width: 1366, height: 860 });
        if (abierto) {
            await page.goto('/panel/inventario');
            await page.getByRole('button', { name: 'Cerrar recuento' }).click();
            await expect(page.getByText('Recuento de todo el inventario en curso')).toHaveCount(0);
        }
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Estrellas en el taller»', async ({ sesion }) => {
    test.setTimeout(150_000);
    const CARPETA_ESTRELLAS = 'public/novedades/2026-12-estrellas-taller';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    await page.goto('/panel');

    let numero: string | null = null;
    try {
        await page.goto('/panel/tablero');
        // Solo si el Programador no tiene ya una estrella en la DEMO (no se quita una ajena a la captura).
        await expect(page.getByRole('button', { name: /^Tu estrella en / })).toHaveCount(0);
        const boton = page.locator('#sector-disponibles').getByRole('button', { name: /^Marcar .* con tu estrella$/ }).first();
        numero = (await boton.getAttribute('aria-label'))!.match(/^Marcar (\S+) con/)![1];
        await boton.click();

        // 1. La estrella con la fecha opcional.
        // El panel del modal (la raíz del diálogo de Headless UI no tiene tamaño propio).
        const dialogo = page.getByRole('heading', { name: `Estrella en ${numero}` }).locator('xpath=ancestor::*[contains(@class,"rounded-2xl")][1]');
        await expect(dialogo).toBeVisible();
        const manana = new Date(Date.now() + 2 * 86_400_000).toLocaleDateString('en-CA', { timeZone: 'America/Argentina/Buenos_Aires' });
        await dialogo.getByLabel(/Para cuándo la necesitás/).fill(manana);
        await limpiar(page);
        await dialogo.screenshot({ path: `${CARPETA_ESTRELLAS}/1.png` });
        await dialogo.getByRole('button', { name: 'Poner estrella' }).click();
        await expect(dialogo).toHaveCount(0);

        // 2. La franja «Estrellas» arriba de los sectores.
        const franja = page.locator('section[aria-labelledby="sector-estrellas-titulo"]');
        await expect(franja.getByText(numero)).toBeVisible();
        await limpiar(page);
        // Arriba de todo, la franja queda debajo del encabezado fijo y entra en la pantalla.
        await page.evaluate(() => window.scrollTo(0, 0));
        const caja = (await franja.boundingBox())!;
        await page.screenshot({ path: `${CARPETA_ESTRELLAS}/2.png`, clip: { ...caja, width: Math.min(caja.width, 720) } });
    } finally {
        if (numero) {
            await page.goto('/panel/tablero');
            await page.getByRole('button', { name: `Tu estrella en ${numero}: cambiar o quitar` }).first().click();
            await page.getByRole('button', { name: 'Quitar mi estrella' }).click();
            await expect(page.getByRole('button', { name: /^Tu estrella en / })).toHaveCount(0);
        }
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});
