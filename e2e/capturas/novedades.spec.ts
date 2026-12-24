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
        await page.getByRole('button', { name: 'Acciones y configuración' }).click();
        await page.getByRole('button', { name: 'Recuento de stock' }).click();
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

test('capturas de la novedad «Buscar órdenes por cliente, número o equipo»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const CARPETA_BUSCAR = 'public/novedades/2026-12-buscar-ordenes-por';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Un número de orden de la DEMO, para buscarlo.
        await page.goto('/panel/ordenes?vista=todas');
        const numero = (await page.getByText(/^OR-[A-Z]+-\d{6}$/).first().textContent())!.trim();
        const ultimos = String(Number(numero.slice(-6)));

        // 1. El buscador con «Dónde buscar».
        await page.goto('/panel/ordenes');
        const buscador = page.getByRole('search');
        await buscador.getByRole('button', { name: 'Cliente' }).click();
        await expect(buscador.getByRole('button', { name: 'Cliente' })).toHaveAttribute('aria-pressed', 'true');
        await limpiar(page);
        await buscador.screenshot({ path: `${CARPETA_BUSCAR}/1.png` });

        // 2. Por número de orden, con los últimos dígitos.
        await page.goto(`/panel/ordenes?vista=todas&campo=orden&buscar=${ultimos}`);
        await expect(page.getByRole('search').getByRole('button', { name: 'N.º de orden' })).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByText(numero).first()).toBeVisible();
        await limpiar(page);
        await page.evaluate(() => window.scrollTo(0, 0));
        await page.screenshot({ path: `${CARPETA_BUSCAR}/2.png`, clip: { x: 0, y: 0, width: 1366, height: 860 } });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Billetera del cliente»', async ({ sesion }) => {
    test.setTimeout(150_000);
    const CARPETA_BILLETERA = 'public/novedades/2026-12-billetera-cliente';
    // Cliente de la DEMO que debe una venta y una orden; se le carga dinero a favor solo para la captura y se revierte.
    const CLIENTE = 10;
    const ORDEN = 10;
    // Orden de la DEMO lista para retirar que debe $6.000 (cliente 16): para revisar la billetera en la entrega.
    const CLIENTE_ENTREGA = 16;
    const ORDEN_ENTREGA = 16;
    const CONCEPTO = 'Captura de la novedad «Billetera»';
    const { page } = await sesion('programador');
    // Cada paso con un tope corto: si algo falla, queda tiempo para revertir el crédito de prueba.
    page.setDefaultTimeout(15_000);
    await page.setViewportSize({ width: 1366, height: 860 });

    const xsrf = async () => decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')!.value);
    const datosPagina = () =>
        page.evaluate(() => {
            const s = document.querySelector('script[data-page]') as HTMLScriptElement | null;
            return JSON.parse(s ? s.textContent! : document.querySelector('#app')!.getAttribute('data-page')!);
        });

    // Revierte los créditos de captura que hayan quedado sin revertir (también de una corrida anterior cortada).
    const revertirCreditos = async () => {
        for (const cliente of [CLIENTE, CLIENTE_ENTREGA]) {
            await page.goto(`/panel/clientes/${cliente}`);
            const movimientos = (await datosPagina()).props.movimientos.data as { id: number; concepto: string; tipo: string }[];
            for (const m of movimientos.filter((x) => x.concepto === CONCEPTO && x.tipo === 'credito')) {
                const r = await page.request.post(`/panel/clientes/${cliente}/movimientos/${m.id}/revertir`, {
                    headers: { 'X-XSRF-TOKEN': await xsrf(), Accept: 'text/html' },
                    form: { motivo: 'Solo era para la captura de la novedad' },
                });
                // 302 con error «ya fue revertido» también es aceptable: queda revertido.
                expect(r.status()).toBeLessThan(500);
            }
        }
    };

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        await revertirCreditos();
        const ahora = new Date().toLocaleString('sv-SE', { timeZone: 'America/Argentina/Buenos_Aires' }).slice(0, 16).replace(' ', 'T');
        const r = await page.request.post(`/panel/clientes/${CLIENTE}/movimientos`, {
            headers: { 'X-XSRF-TOKEN': await xsrf(), Accept: 'text/html' },
            form: { tipo: 'credito', importe: '50000', fecha: ahora, concepto: CONCEPTO },
        });
        expect(r.ok()).toBeTruthy();

        // 1. Nueva venta: la billetera arriba, y «Usar billetera» arma el pago (billetera + efectivo por el resto).
        await page.goto(`/panel/ventas/nueva?cliente=${CLIENTE}`);
        const billetera = page.getByRole('region', { name: 'Billetera del cliente' });
        await expect(billetera.getByText('Pendientes de pago')).toBeVisible();
        // La cuenta del cliente, separada: a favor y lo que debe (16.000 de la orden + 34.000 de la venta), sin el neto.
        await expect(page.getByText('A favor $ 50.000,00').first()).toBeVisible();
        await expect(page.getByText('Debe $ 50.000,00').first()).toBeVisible();
        await page.getByLabel('Buscar producto').fill('A52');
        await page.getByRole('button', { name: /Galaxy A52 \/ Galaxy A52s 5G OLED C\/M.*Stock: 42/ }).first().click();
        await billetera.getByRole('button', { name: 'Usar billetera para pagar' }).click();
        const medios = page.getByLabel('Medio de pago');
        const importes = page.getByLabel('Importe');
        await expect(medios).toHaveCount(2);
        await expect(medios.nth(0)).toHaveValue('saldo');
        await expect(importes.nth(0)).toHaveValue('50000,00');
        await expect(medios.nth(1)).toHaveValue('efectivo');
        await expect(importes.nth(1)).toHaveValue('10000,00');
        // Elegir «Billetera» en el medio también completa el importe (sin pasar lo que falta cobrar).
        await page.getByRole('button', { name: 'Quitar pago' }).nth(1).click();
        await medios.nth(0).selectOption('efectivo');
        await importes.nth(0).fill('');
        await medios.nth(0).selectOption('saldo');
        await expect(importes.nth(0)).toHaveValue('50000,00');
        await expect(importes.nth(1)).toHaveValue('10000,00');
        // Paga el resto con un billete de $20.000: sobran $10.000 y se elige usar menos billetera o dar vuelto.
        await importes.nth(1).fill('20000');
        const diferencia = page.getByRole('radiogroup', { name: 'Qué hacer con la diferencia' });
        await expect(diferencia.getByText('Usar $ 10.000,00 menos de la billetera')).toBeVisible();
        await expect(diferencia.getByText('Entregar $ 10.000,00 de vuelto')).toBeVisible();
        await expect(diferencia.getByText(/a cuenta del cliente/)).toHaveCount(0);
        await diferencia.getByText('Usar $ 10.000,00 menos de la billetera').click();
        await expect(page.getByText('✓ Pago completo · Se usan $ 10.000,00 menos de la billetera')).toBeVisible();
        await diferencia.getByText('Entregar $ 10.000,00 de vuelto').click();
        await expect(page.getByText('✓ Pago completo · Vuelto en efectivo: $ 10.000,00')).toBeVisible();
        await importes.nth(1).fill('10000');
        await expect(diferencia).toHaveCount(0);
        await limpiar(page);
        await page.evaluate(() => window.scrollTo(0, 0));
        await page.screenshot({ path: `${CARPETA_BILLETERA}/1.png`, clip: { x: 290, y: 100, width: 1076, height: 760 } });

        // La ficha: a favor y debe por separado; el neto queda chico, para control.
        await page.goto(`/panel/clientes/${CLIENTE}`);
        await expect(page.getByText('A favor (billetera)')).toBeVisible();
        await expect(page.getByText(/Saldo neto de la cuenta:/)).toBeVisible();

        // 2. Cobro de la orden: la billetera como medio de pago.
        await page.goto(`/panel/ordenes/${ORDEN}`);
        await page.getByRole('tab', { name: 'Pagos y entrega' }).click();
        await page.getByRole('button', { name: 'Registrar pago o seña' }).click();
        const dialogo = page.getByRole('heading', { name: /^Seña o pago/ }).locator('xpath=ancestor::*[contains(@class,"rounded-2xl")][1]');
        await expect(dialogo.getByRole('region', { name: 'Billetera del cliente' })).toBeVisible();
        await dialogo.getByLabel('Medio del pago 1').selectOption('saldo');
        // Elegir «Billetera» completa el importe con lo que debe la orden (no más que la billetera).
        await expect(dialogo.getByLabel('Importe $', { exact: true })).toHaveValue('16000,00');
        await limpiar(page);
        await dialogo.screenshot({ path: `${CARPETA_BILLETERA}/2.png` });

        // 3. Entrega de una orden, igual que en la venta (sin confirmar la entrega).
        const r2 = await page.request.post(`/panel/clientes/${CLIENTE_ENTREGA}/movimientos`, {
            headers: { 'X-XSRF-TOKEN': await xsrf(), Accept: 'text/html' },
            form: { tipo: 'credito', importe: '5000', fecha: ahora, concepto: CONCEPTO },
        });
        expect(r2.ok()).toBeTruthy();
        await page.goto(`/panel/ordenes/${ORDEN_ENTREGA}#entregar`);
        const entrega = page.getByRole('heading', { name: /^Entrega · / }).locator('xpath=ancestor::*[contains(@class,"rounded-2xl")][1]');
        const enEntrega = entrega.getByRole('region', { name: 'Billetera del cliente' });
        await enEntrega.getByRole('button', { name: 'Usar billetera para pagar' }).click();
        await expect(entrega.getByLabel('Medio del pago 1')).toHaveValue('saldo');
        await expect(entrega.getByLabel(/Cobrar ahora/)).toHaveValue('5000,00');
        await expect(entrega.getByLabel('Medio del pago 2')).toHaveValue('efectivo');
        await expect(entrega.getByLabel('Importe 2 $')).toHaveValue('1000,00');
        // Paga los $1.000 con un billete de $2.000: usar menos billetera o vuelto, y sin elegir no se entrega.
        await entrega.getByLabel('Importe 2 $').fill('2000');
        const diferenciaEntrega = entrega.getByRole('radiogroup', { name: 'Qué hacer con la diferencia' });
        await expect(diferenciaEntrega.getByText('Usar $ 1.000,00 menos de la billetera')).toBeVisible();
        await expect(diferenciaEntrega.getByText('Entregar $ 1.000,00 de vuelto')).toBeVisible();
        await expect(diferenciaEntrega.getByText(/a cuenta del cliente|Corrección de costo/)).toHaveCount(0);
        await diferenciaEntrega.getByText('Usar $ 1.000,00 menos de la billetera').click();
        await expect(entrega.getByLabel(/Cobrar ahora/)).toHaveValue('5000,00');

        // 4. Orden sin nada que cobrar (OR-F-000019, sin reparación y sin cargo): lo dice, sin cobro ni botón apagado.
        await page.goto('/panel/ordenes/19#entregar');
        const sinCobro = page.getByRole('heading', { name: /^Entrega · / }).locator('xpath=ancestor::*[contains(@class,"rounded-2xl")][1]');
        await expect(sinCobro.getByRole('status').filter({ hasText: 'No hay nada que cobrar en esta orden.' })).toBeVisible();
        await expect(sinCobro.getByLabel(/Cobrar ahora/)).toHaveCount(0);
        await expect(sinCobro.getByRole('button', { name: 'Usar billetera para pagar' })).toHaveCount(0);
    } finally {
        await revertirCreditos();
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Precios por proveedor»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-precios-proveedor';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.addInitScript(() => window.localStorage.setItem('mobilpro.vista.inventario', 'detalles'));

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    await page.goto('/panel');

    try {
        // 1. El desplegable de precios por proveedor en la tabla (solo mira: no elige).
        await page.goto('/panel/inventario?buscar=sam-029');
        const fila = page.locator('tbody tr').first();
        await expect(fila).toContainText('SAM-029');
        await limpiar(page);
        await fila.getByRole('button', { name: 'Precios por proveedor' }).click();
        const panel = page.getByText('Precios por proveedor', { exact: true }).locator('xpath=..');
        await expect(panel).toContainText('Stock');
        await expect(panel.locator('li')).toHaveCount(2);
        const caja = await panel.boundingBox();
        await page.screenshot({ path: `${carpeta}/1.png`, clip: { x: caja!.x - 260, y: caja!.y - 60, width: caja!.width + 280, height: caja!.height + 80 } });
        await page.keyboard.press('Escape');

        // 2. La ficha: stock, precio y costo de cada proveedor, y «Pasar stock a otro proveedor».
        await fila.getByTitle('Ver ficha del artículo').click();
        const seccion = page.getByRole('heading', { name: /^Proveedores \(2\)$/ }).locator('xpath=..');
        await expect(seccion).toContainText('Stock');
        await expect(seccion.getByRole('button', { name: 'Pasar stock a otro proveedor' })).toBeVisible();
        await seccion.screenshot({ path: `${carpeta}/2.png` });
        await page.keyboard.press('Escape');

        // 3. Nueva venta: el selector de proveedor de la línea (no se confirma la venta).
        await page.goto('/panel/ventas/nueva');
        await page.getByRole('searchbox', { name: 'Buscar producto' }).fill('a22 5g');
        await page.getByRole('button', { name: /A22 5G/ }).filter({ hasText: 'Stock: 8' }).first().click();
        // Cualquier proveedor del registro (o uno nuevo); abajo, el stock de cada uno.
        await expect(page.getByText(/Stock por proveedor: ★ CHINA 8/)).toBeVisible();
        await page.getByPlaceholder('Buscar o agregar proveedor').fill('chin');
        await page.getByRole('option').filter({ hasText: /^CHINA$/ }).getByRole('button').click();
        const linea = page.getByText(/Stock por proveedor:/).locator('xpath=ancestor::li[1]');
        await expect(linea).toContainText('$ 19.500,00');
        await linea.screenshot({ path: `${carpeta}/3.png` });

        // 3b. Nueva venta en modo Pedido: se busca cualquier proveedor (o se agrega uno nuevo). No se confirma.
        await page.goto('/panel/ventas/nueva?modo=pedido');
        await page.getByRole('searchbox', { name: 'Buscar producto' }).fill('a22 5g');
        await page.getByRole('button', { name: /A22 5G/ }).filter({ hasText: 'Stock: 8' }).first().click();
        const buscadorProveedor = page.getByPlaceholder('Buscar o agregar proveedor');
        await buscadorProveedor.fill('chin');
        await page.getByRole('option').filter({ hasText: /^CHINA$/ }).getByRole('button').click();
        await expect(page.getByLabel('Precio pactado $ (c/u)')).toHaveValue('19500,00');
        await page.getByLabel('Precio pactado $ (c/u)').locator('xpath=ancestor::li[1]').screenshot({ path: `${carpeta}/4.png` });

        // 4. Nueva compra: la línea pide el precio de venta (no se registra la compra).
        await page.goto('/panel/compras/anotar');
        await page.getByRole('searchbox', { name: 'Buscar producto' }).fill('a22 5g');
        await page.getByRole('button', { name: /A22 5G/ }).filter({ hasText: 'Stock: 8' }).first().click();
        await expect(page.getByText('Precio de venta $')).toBeVisible();
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Cotizados en el taller»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-cotizados-taller';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: «En espera» con el grupo de cotizados y su cantidad.
        await page.goto('/panel/tablero');
        const espera = page.locator('#sector-espera');
        const grupo = espera.getByRole('heading', { level: 3, name: /^Cotizados: esperan respuesta del cliente \(\d+\)$/ });
        await expect(grupo).toBeVisible();
        await expect(espera.getByRole('heading', { level: 3, name: /^Otras en espera \(\d+\)$/ })).toBeVisible();
        await limpiar(page);
        await espera.evaluate((el) => el.scrollIntoView());
        await espera.screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Historial, cuenta de la compra y cierre con control»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-historial-cuenta-cierre';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: no se confirma ninguna venta, compra ni orden.
        // 1. Historial de ventas en Nueva venta.
        await page.goto('/panel/ventas/nueva');
        await page.getByRole('button', { name: 'Historial de ventas' }).click();
        const panel = page.getByRole('dialog', { name: 'Historial de ventas' });
        await expect(panel.getByRole('link').first()).toBeVisible();
        await page.screenshot({ path: `${carpeta}/1.png` });
        await page.keyboard.press('Escape');

        // 2. Nueva compra: las cajitas de cuentas se capturan en la novedad «Ficha del proveedor…» (3.png).

        // 3. Orden que tomó un técnico: el cierre pide el control de calidad y la reparación queda de ese técnico.
        await page.goto('/panel/ordenes/11');
        const aviso = page.getByText(/^La tomó /);
        await expect(aviso).toBeVisible();
        await expect(page.getByText('Control de calidad (obligatorio: es tu firma)')).toBeVisible();
        await limpiar(page);
        await aviso.evaluate((el) => { el.scrollIntoView({ block: 'start' }); window.scrollBy(0, -140); });
        await page.screenshot({ path: `${carpeta}/3.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Ficha del proveedor y compras pagadas con varias cuentas»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-ficha-proveedor';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });

    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: no se guarda ningún contacto ni compra.
        // 1. La ficha de un proveedor con artículos.
        await page.goto('/panel/proveedores/6');
        await expect(page.getByRole('heading', { name: 'Contactos' })).toBeVisible();
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/1.png` });

        // 2. Agregar un contacto (WhatsApp): se abre el formulario y se cierra sin guardar.
        await page.getByRole('button', { name: 'Agregar contacto' }).click();
        await expect(page.getByRole('heading', { name: 'Agregar contacto' })).toBeVisible();
        await page.getByLabel('Tipo').selectOption('whatsapp');
        await page.screenshot({ path: `${carpeta}/2.png` });
        await page.keyboard.press('Escape');

        // 3. Nueva compra pagada por transferencia desde dos cuentas.
        await page.goto('/panel/compras/anotar');
        await page.getByLabel('Importe total de la compra $').fill('150000');
        await page.getByLabel('¿Se pagó en el momento?').selectOption('transferencia');
        const cajitas = page.getByText('¿De qué cuentas salió?').locator('xpath=following-sibling::div[1]//button');
        // Dos cuentas en pesos (la primera de la DEMO es en USDT).
        const enPesos = cajitas.filter({ hasText: '$' });
        await enPesos.nth(0).click();
        await page.getByLabel(/^Salió de .* \$$/).first().fill('100000');
        await enPesos.nth(1).click();
        await expect(page.getByText(/^Pagado /)).toBeVisible();
        await limpiar(page);
        await page.getByText(/^Pagado /).evaluate((el) => { el.scrollIntoView({ block: 'end' }); window.scrollBy(0, 40); });
        await page.screenshot({ path: `${carpeta}/3.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Todo entra en el celular»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-pantallas-chicas';
    const { page } = await sesion('programador');
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: Nueva venta en el ancho de un celular.
        await page.setViewportSize({ width: 360, height: 740 });
        await page.goto('/panel/ventas/nueva');
        await expect(page.getByRole('heading', { name: 'Nueva venta', level: 1 })).toBeVisible();
        await page.screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.setViewportSize({ width: 1366, height: 860 });
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Lista de compras: órdenes de compra»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-ordenes-compra';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: se abre el pedido y el modal, sin guardar nada.
        // 1. Pedir un repuesto desde la orden (aunque no haya stock).
        await page.goto('/panel/ordenes/11');
        await page.getByRole('button', { name: 'Pedir repuesto' }).click();
        await expect(page.getByRole('heading', { name: 'Pedir repuesto para comprar' })).toBeVisible();
        await page.getByLabel('O escribí qué repuesto hace falta').fill('Flex de carga original');
        await page.getByLabel('Nota (opcional)').fill('el original, no alternativo');
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/1.png` });
        // El paso 2 de esa novedad usa la captura de la «Lista de compras» (su propia prueba, más abajo).
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Lista de compras»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-lista-compras';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: se escribe un renglón sin agregarlo.
        await page.goto('/panel/compras/nueva');
        await expect(page.getByRole('heading', { name: 'Lista de compras', level: 1 }).last()).toBeVisible();
        await page.getByLabel('Qué hay que comprar').fill('Pegamento B7000');
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Pedidos a la lista de compras y proveedores»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-lista-vigente';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Proveedores con número, ubicación y categoría (solo navegación).
        await page.goto('/panel/proveedores');
        await expect(page.getByRole('columnheader', { name: 'Categoría' })).toBeVisible();
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/1.png` });

        // 2. Nuevo pedido: la casilla de la lista de compras (no se confirma nada).
        await page.goto('/panel/ventas/nueva?modo=pedido');
        await expect(page.getByText('Agregar lo que falta a la lista de compras')).toBeVisible();
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/2.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Historial de compras y pedidos sin venta»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-historial-compras';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Lista de compras con el botón «Historial» (solo navegación).
        await page.goto('/panel/compras/nueva');
        await expect(page.getByRole('link', { name: 'Historial', exact: true })).toBeVisible();
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/1.png` });

        // 2. Pedidos con el filtro «Sin venta».
        await page.goto('/panel/pedidos?estado=sin_venta');
        await expect(page.getByRole('button', { name: 'Sin venta' })).toBeVisible();
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/2.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

/** Enciende o apaga el MODO AVATAR de la cuenta (preferencia propia). */
async function modoAvatar(page: Page, activo: boolean): Promise<void> {
    const estado = await page.evaluate(async (activo) => {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        const r = await fetch('/panel/preferencias/avatar', {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', Accept: 'text/html', 'X-CSRF-TOKEN': token },
            body: JSON.stringify({ activo }),
            credentials: 'same-origin',
            redirect: 'manual',
        });
        return r.type === 'opaqueredirect' ? 200 : r.status;
    }, activo);
    expect(estado).toBe(200);
}

test('capturas de la novedad «Eliminar usuarios en MODO AVATAR»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-eliminar-usuarios';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    // Después de cambiar la base se recarga: con la pestaña vieja el servidor rechaza el pedido (409).
    await page.goto('/panel');
    await modoAvatar(page, true);
    try {
        // Solo se abre la ventana de «Eliminar»: no se elimina nada.
        await page.goto('/panel/usuarios');
        const fila = page
            .locator('li')
            .filter({ hasText: 'E2E' })
            .filter({ has: page.getByRole('button', { name: 'Eliminar' }) })
            .first();
        await fila.getByRole('button', { name: 'Eliminar' }).click();
        await expect(page.getByText('Pasar sus registros a', { exact: false })).toBeVisible();
        await expect(page.getByText('Revisando sus registros…')).toHaveCount(0);
        await limpiar(page);
        await page.screenshot({ path: `${carpeta}/1.png` });
        await page.getByRole('button', { name: 'Cancelar' }).click();
    } finally {
        await page.goto('/panel');
        await modoAvatar(page, false);
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Plata a favor de clientes en Cuentas»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-plata-clientes';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: la DEMO tiene un cliente ficticio con plata a favor.
        await page.goto('/panel/finanzas/cuentas');
        const tarjeta = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Plata a favor de clientes' }) });
        await expect(tarjeta).toBeVisible();
        await limpiar(page);
        await tarjeta.screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

/** Ventana abierta con ese título (el recuadro del modal). */
function ventana(page: Page, titulo: RegExp | string) {
    return page.getByRole('heading', { name: titulo }).locator('xpath=ancestor::*[contains(@class,"rounded-2xl")][1]');
}

test('capturas de la novedad «Seña y devoluciones al entregar»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2026-12-sena-devoluciones';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // OR-F-000011 de la DEMO: precio aprobado de $ 65.000, seña de $ 10.000 y cancelada. No se confirma la entrega.
        await page.goto('/panel/ordenes/11#entregar');
        const entrega = ventana(page, /^Entrega · /);
        await expect(entrega.getByText(/tenía un precio aprobado/)).toBeVisible();
        await entrega.getByLabel('Se cobra $').fill('3000');
        await expect(entrega.getByText(/a favor del cliente \(seña/)).toBeVisible();
        await entrega.getByText('Devolverla ahora').click();
        await expect(entrega.getByText('Se devuelve por')).toBeVisible();
        await limpiar(page);
        const pregunta = entrega.locator('div.border-amber-200');
        const favor = entrega.locator('div.border-emerald-200');
        const arriba = await pregunta.boundingBox();
        const abajo = await favor.boundingBox();
        await page.screenshot({ path: `${carpeta}/1.png`, clip: { x: arriba!.x - 8, y: arriba!.y - 8, width: arriba!.width + 16, height: abajo!.y + abajo!.height - arriba!.y + 16 } });
        await page.keyboard.press('Escape');

        // «Devolver dinero»: además del medio, la cuenta de la que sale (solo se abre la ventana).
        await page.goto('/panel/ordenes/11');
        await page.getByRole('tab', { name: 'Pagos y entrega' }).click();
        await page.getByRole('button', { name: 'Devolver dinero' }).click();
        const devolucion = ventana(page, 'Devolver dinero al cliente');
        await expect(devolucion.getByText('Sale de la cuenta')).toBeVisible();
        await limpiar(page);
        await devolucion.screenshot({ path: `${carpeta}/2.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Transferir entre cuentas desde Caja»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2026-12-caja-transferir';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        await page.goto('/panel/finanzas/caja');
        await page.getByRole('button', { name: 'Transferir entre cuentas' }).click();
        const dialogo = ventana(page, 'Transferir entre cuentas');
        await expect(dialogo.getByText('Hacia')).toBeVisible();
        await limpiar(page);
        await dialogo.screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Compra en efectivo con plata de otro lado»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2026-12-compra-efectivo-extra';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // OC-000001 de la DEMO, en curso con $ 20.000 en efectivo. No se cierra.
        await page.goto('/panel/compras/ordenes/1');
        const seccion = page.locator('section').filter({ has: page.getByRole('heading', { name: '¿Cómo se pagó?' }) });
        await seccion.getByRole('button', { name: '+ Agregar de dónde salió' }).click();
        await seccion.getByRole('button', { name: '+ Agregar de dónde salió' }).click();
        const origenes = seccion.getByLabel('De dónde');
        await origenes.nth(0).selectOption({ index: 1 });
        await seccion.getByLabel('Importe $').nth(0).fill('5000');
        const socio = await origenes.nth(1).locator('option', { hasText: 'Del bolsillo de' }).first().getAttribute('value');
        await origenes.nth(1).selectOption(socio!);
        await seccion.getByLabel('Importe $').nth(1).fill('3000');
        await seccion.getByLabel('Queda como').selectOption('devolver');
        await limpiar(page);
        await seccion.screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Buscar sin acentos»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-buscar-sin-acentos';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 860 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: «julian» (sin acento) encuentra a Julián, un cliente ficticio de la DEMO.
        await page.goto('/panel/clientes?buscar=julian');
        await expect(page.locator('main').getByText('Julián').first()).toBeVisible();
        await limpiar(page);
        const buscador = await page.getByRole('searchbox').first().boundingBox();
        const fila = await page.locator('main').getByText('Julián').first().boundingBox();
        await page.screenshot({
            path: `${carpeta}/1.png`,
            clip: { x: buscador!.x - 16, y: buscador!.y - 16, width: 640, height: fila!.y + fila!.height - buscador!.y + 40 },
        });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Pagar lo que debe con la billetera»', async ({ sesion }) => {
    test.setTimeout(150_000);
    const carpeta = 'public/novedades/2027-01-pagar-con-billetera';
    // Cliente de la DEMO que debe una venta y una orden; se le carga dinero a favor solo para la captura y se revierte.
    const CLIENTE = 10;
    const CONCEPTO = 'Captura de la novedad «Pagar con billetera»';
    const { page } = await sesion('programador');
    page.setDefaultTimeout(15_000);
    await page.setViewportSize({ width: 1366, height: 860 });
    const xsrf = async () => decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')!.value);
    const revertirCreditos = async () => {
        await page.goto(`/panel/clientes/${CLIENTE}`);
        const movimientos = await page.evaluate(() => {
            const s = document.querySelector('script[data-page]') as HTMLScriptElement | null;
            return JSON.parse(s ? s.textContent! : document.querySelector('#app')!.getAttribute('data-page')!).props.movimientos.data;
        });
        for (const m of (movimientos as { id: number; concepto: string; tipo: string }[]).filter((x) => x.concepto === CONCEPTO && x.tipo === 'credito')) {
            const r = await page.request.post(`/panel/clientes/${CLIENTE}/movimientos/${m.id}/revertir`, {
                headers: { 'X-XSRF-TOKEN': await xsrf(), Accept: 'text/html' },
                form: { motivo: 'Solo era para la captura de la novedad' },
            });
            expect(r.status()).toBeLessThan(500);
        }
    };
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        await revertirCreditos();
        const ahora = new Date().toLocaleString('sv-SE', { timeZone: 'America/Argentina/Buenos_Aires' }).slice(0, 16).replace(' ', 'T');
        const r = await page.request.post(`/panel/clientes/${CLIENTE}/movimientos`, {
            headers: { 'X-XSRF-TOKEN': await xsrf(), Accept: 'text/html' },
            form: { tipo: 'credito', importe: '20000', fecha: ahora, concepto: CONCEPTO },
        });
        expect(r.ok()).toBeTruthy();

        // 1. La billetera en la ficha, con «Pagar con billetera» en cada pendiente.
        await page.goto(`/panel/clientes/${CLIENTE}`);
        const billetera = page.getByRole('region', { name: 'Billetera del cliente' });
        await expect(billetera.getByRole('button', { name: 'Pagar con billetera' }).first()).toBeVisible();
        await limpiar(page);
        await billetera.screenshot({ path: `${carpeta}/1.png` });

        // 2. La ventana del pago (no se confirma).
        await billetera.getByRole('button', { name: 'Pagar con billetera' }).first().click();
        const dialogo = ventana(page, /con la billetera$/);
        await expect(dialogo).toBeVisible();
        await limpiar(page);
        await dialogo.screenshot({ path: `${carpeta}/2.png` });
        await page.keyboard.press('Escape');
    } finally {
        await revertirCreditos();
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Cuenta para cobrar cada categoría»', async ({ sesion }) => {
    test.setTimeout(150_000);
    const carpeta = 'public/novedades/2027-01-cuenta-por-categoria';
    const { page } = await sesion('programador');
    page.setDefaultTimeout(15_000);
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    const selector = () => page.getByLabel(/^Cuenta para cobrar Módulos? con Transferencia/);
    try {
        // Se elige una cuenta para los módulos solo para la captura; al final vuelve a la cuenta por defecto.
        await page.goto('/panel/finanzas/cuentas');
        const seccion = page.locator('details').filter({ hasText: 'Cuenta para cobrar cada categoría' });
        if (!(await seccion.evaluate((el) => (el as HTMLDetailsElement).open))) {
            await seccion.locator('summary').click();
        }
        await selector().selectOption({ label: 'Galicia Ale' });
        await expect(seccion.getByText('1 con cuenta propia')).toBeVisible();
        await limpiar(page);
        await seccion.screenshot({ path: `${carpeta}/1.png` });

        // 2. En la venta, la cuenta vacía dice que se elige según lo que se vende (no se guarda la venta).
        await page.goto('/panel/ventas/nueva');
        await page.getByLabel('Buscar producto').fill('A22');
        await page.getByRole('button', { name: /A22/ }).first().click();
        await page.getByLabel('Medio de pago').first().selectOption('transferencia');
        const cuenta = page.locator('select').filter({ has: page.locator('option', { hasText: 'Según la categoría' }) }).first();
        await expect(cuenta).toBeVisible();
        await limpiar(page);
        // Abierto, para que se lea la opción; el recorte va del medio de pago a la lista de cuentas.
        const medio = await page.getByLabel('Medio de pago').first().boundingBox();
        await cuenta.focus();
        const lista = await cuenta.boundingBox();
        const x = Math.min(medio!.x, lista!.x) - 16;
        const y = Math.min(medio!.y, lista!.y) - 40;
        await page.screenshot({
            path: `${carpeta}/2.png`,
            clip: { x, y, width: Math.max(medio!.x + medio!.width, lista!.x + lista!.width) - x + 16, height: Math.max(medio!.y + medio!.height, lista!.y + lista!.height) - y + 16 },
        });
    } finally {
        await page.goto('/panel/finanzas/cuentas');
        const seccion = page.locator('details').filter({ hasText: 'Cuenta para cobrar cada categoría' });
        if (!(await seccion.evaluate((el) => (el as HTMLDetailsElement).open))) {
            await seccion.locator('summary').click();
        }
        if ((await selector().inputValue()) !== '') {
            await selector().selectOption('');
            await expect(seccion.getByText('todas a la cuenta por defecto')).toBeVisible();
        }
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Faltantes por proveedor»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-faltantes-proveedor';
    const { page } = await sesion('programador');
    page.setDefaultTimeout(15_000);
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    const proveedorDe = () => page.getByLabel('Proveedor de Pin de carga Moto G22');
    try {
        // A un faltante de la DEMO se le pone proveedor solo para la captura; al final vuelve a «sin proveedor».
        await page.goto('/panel/faltantes');
        const elegido = (await proveedorDe().locator('option').nth(1).textContent())!.trim();
        await proveedorDe().selectOption({ index: 1 });
        await page.waitForLoadState('networkidle');
        await page.goto('/panel/faltantes');
        await page.locator('main label').filter({ has: page.getByText('Proveedor', { exact: true }) }).locator('select').selectOption({ label: elegido });
        await page.getByText('Ver el mensaje').first().click();
        await limpiar(page);
        const main = await page.locator('main').boundingBox();
        await page.screenshot({ path: `${carpeta}/1.png`, clip: { x: main!.x, y: main!.y, width: Math.min(main!.width, 1000), height: 700 } });
    } finally {
        await page.goto('/panel/faltantes');
        if ((await proveedorDe().inputValue()) !== '') {
            await proveedorDe().selectOption('');
            await page.waitForLoadState('networkidle');
        }
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Stock por proveedor en la ficha»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-stock-por-proveedor';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // Solo navegación: el A22 5G de la DEMO tiene dos proveedores. No se guarda.
        await page.goto('/panel/inventario/37/editar');
        const grupo = page.locator('fieldset').filter({ hasText: 'Stock por proveedor' });
        await expect(grupo).toBeVisible();
        await grupo.scrollIntoViewIfNeeded();
        await limpiar(page);
        // Sin el precio de venta en la captura.
        const fila = page.locator('div.grid', { has: page.getByText('Stock (suma de los proveedores)') }).last();
        await fila.locator(':scope > *').first().evaluate((el) => ((el as HTMLElement).style.visibility = 'hidden'));
        const total = await page.getByText('Stock (suma de los proveedores)').boundingBox();
        const abajo = await grupo.boundingBox();
        await page.screenshot({ path: `${carpeta}/1.png`, clip: { x: abajo!.x - 16, y: total!.y - 16, width: abajo!.width + 32, height: abajo!.y + abajo!.height - total!.y + 32 } });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Cuenta del pago y vuelto de más»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-cuenta-pago-y-sobrante';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Pago desde la ficha del cliente: se elige la cuenta (solo se abre el formulario; no se guarda).
        await page.goto('/panel/clientes/9');
        await page.getByRole('button', { name: 'Registrar pago' }).first().click();
        const dialogo = page.getByRole('dialog');
        await dialogo.locator('select').first().selectOption('transferencia');
        await expect(dialogo.getByText('Cuenta donde entra')).toBeVisible();
        await limpiar(page);
        await dialogo.locator('form').screenshot({ path: `${carpeta}/1.png` });
        await page.keyboard.press('Escape');

        // 2. Orden de compra en curso: volvió más vuelto del esperado (se escribe, no se cierra).
        await page.goto('/panel/compras/ordenes/1');
        const vuelto = page.getByLabel('Vuelto que devuelve a la caja $');
        const esperado = Number((await vuelto.inputValue()).replace(/\./g, '').replace(',', '.')) || 0;
        await vuelto.fill(String(Math.round(esperado) + 500));
        const aviso = page.getByText('como sobrante de caja').first().locator('xpath=ancestor::div[contains(@class,"rounded-lg")][1]');
        await expect(aviso).toBeVisible();
        await limpiar(page);
        await aviso.screenshot({ path: `${carpeta}/2.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Perfiles con enlaces y estrellas en todas partes»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-perfiles-y-estrellas';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.addInitScript(() => window.localStorage.setItem('mobilpro.vista.ordenes', 'mosaicos'));
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Ficha del cliente: el origen de cada movimiento lleva a su orden o venta.
        await page.goto('/panel/clientes/9');
        const origen = page.getByText('Origen:').first();
        await expect(origen).toBeVisible();
        await limpiar(page);
        await origen.locator('xpath=ancestor::li[1]').screenshot({ path: `${carpeta}/1.png` });

        // 2. Listado de órdenes: la estrella se pone desde cada tarjeta.
        await page.goto('/panel/ordenes');
        const estrella = page.getByRole('button', { name: /con tu estrella|Tu estrella en/ }).first();
        await expect(estrella).toBeVisible();
        await limpiar(page);
        await estrella.locator('xpath=ancestor::div[contains(@class,"rounded-xl")][1]').screenshot({ path: `${carpeta}/2.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Para avisar al cliente y cotizar con repuestos»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-avisar-y-cotizar';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Panel de inicio: órdenes listas o con presupuesto sin avisar al cliente.
        await page.goto('/panel');
        const bloque = page.locator('section[aria-labelledby="para-avisar-titulo"]');
        await expect(bloque).toBeVisible();
        await limpiar(page);
        await bloque.screenshot({ path: `${carpeta}/1.png` });

        // 2. Cotización: repuesto buscado en el inventario, sin sacarlo del stock.
        await page.goto('/panel/ordenes?estado=en_diagnostico');
        await page.locator('a[href*="/panel/ordenes/"]').filter({ hasText: /OR-/ }).first().click();
        await page.getByRole('button', { name: /Nueva cotización/ }).click();
        await page.getByRole('button', { name: 'Sumar un repuesto del inventario' }).click();
        await page.getByLabel('Buscar producto').fill('mod');
        await page.locator('[role="dialog"] li button').first().click();
        await limpiar(page);
        await page.locator('[role="dialog"]').screenshot({ path: `${carpeta}/2.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Orden en la lista de compras, faltantes para imprimir y proveedor de equipos»', async ({ sesion }) => {
    test.setTimeout(120_000);
    const carpeta = 'public/novedades/2027-01-compras-faltantes-equipos';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Lista de compras: «Para la orden» al agregar.
        await page.goto('/panel/compras/nueva');
        const agregar = page.getByText('Agregar a la lista').locator('xpath=ancestor::div[contains(@class,"border-dashed")][1]');
        await expect(agregar).toBeVisible();
        await limpiar(page);
        await agregar.screenshot({ path: `${carpeta}/1.png` });

        // 2. Faltantes: botones para imprimir o abrir en Excel.
        await page.goto('/panel/faltantes');
        await expect(page.getByRole('link', { name: /Imprimir \/ PDF/ })).toBeVisible();
        await limpiar(page);
        await page.locator('main').screenshot({ path: `${carpeta}/2.png` });

        // 3. Equipo nuevo: el proveedor en la sección Stock.
        await page.goto('/panel/equipos/nuevo');
        const proveedor = page.getByText('Proveedor', { exact: true }).first();
        await expect(proveedor).toBeVisible();
        await limpiar(page);
        await proveedor.locator('xpath=ancestor::section[1]').screenshot({ path: `${carpeta}/3.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Mis órdenes en el inicio»', async ({ sesion }) => {
    const carpeta = 'public/novedades/2027-01-mis-ordenes-inicio';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Inicio: «Mis órdenes» con el filtro «Tomadas por mí» y los desplegables de pausa y listas.
        await page.goto('/panel');
        const bloque = page.locator('section[aria-labelledby="a-cargo-titulo"]');
        await expect(bloque.getByRole('button', { name: /Tomadas por mí/ })).toBeVisible();
        await limpiar(page);
        await bloque.screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Estadísticas por sector, auditables, facturado y margen»', async ({ sesion }) => {
    const carpeta = 'public/novedades/2027-01-estadisticas-sectores';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Sector Técnicos: tarjetas de pendientes, pendientes del período y listas de hoy.
        await page.goto('/panel/estadisticas-equipo?sector=tecnicos');
        await expect(page.getByRole('button', { name: /Pendientes del período/ })).toBeVisible();
        await limpiar(page);
        await page.locator('main').screenshot({ path: `${carpeta}/1.png` });

        // 2. Detalle auditable de un número.
        await page.getByRole('button', { name: /Pendientes \(todas\)/ }).click();
        await expect(page.getByText('Qué se cuenta:')).toBeVisible();
        await page.getByRole('dialog').screenshot({ path: `${carpeta}/2.png` });
        await page.keyboard.press('Escape');

        // 3. Facturado y margen, con los importes a la vista.
        await page.getByRole('button', { name: 'Mostrar importes' }).click();
        const panel = page.getByText('Facturado y margen de contribución').locator('xpath=ancestor::section[1]');
        await limpiar(page);
        await panel.screenshot({ path: `${carpeta}/3.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Proveedores con filtros, agrupación y modo edición»', async ({ sesion }) => {
    const carpeta = 'public/novedades/2027-01-proveedores-planilla';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Filtros y agrupación por categoría.
        await page.goto('/panel/proveedores?agrupar=categoria');
        await page.getByRole('button', { name: /^Filtros/ }).click();
        await expect(page.getByLabel('Agrupar por')).toBeVisible();
        await limpiar(page);
        await page.locator('#listado-proveedores').screenshot({ path: `${carpeta}/1.png` });

        // 2. Modo edición: una celda abierta, como en una planilla.
        await page.getByRole('button', { name: 'Modo edición' }).click();
        await page.getByRole('button', { name: /^Localidad de .*doble clic/ }).first().dblclick();
        await limpiar(page);
        await page.locator('#listado-proveedores').screenshot({ path: `${carpeta}/2.png` });
        await page.keyboard.press('Escape');
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Menú lateral en grupos»', async ({ sesion }) => {
    const carpeta = 'public/novedades/2027-01-menu-grupos';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. Menú con los grupos cerrados (solo Inicio y los accesos rápidos a la vista).
        await page.goto('/panel');
        await limpiar(page);
        await page.locator('aside').screenshot({ path: `${carpeta}/1.png` });

        // 2. Un grupo abierto: Compras y proveedores.
        await page.locator('aside nav').getByRole('button', { name: 'Compras y proveedores', exact: true }).click();
        await page.locator('aside').screenshot({ path: `${carpeta}/2.png` });
        await page.locator('aside nav').getByRole('button', { name: 'Compras y proveedores', exact: true }).click();
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});

test('capturas de la novedad «Mano de obra en los precios de reparación»', async ({ sesion }) => {
    const carpeta = 'public/novedades/2027-01-precios-mano-obra';
    const { page } = await sesion('programador');
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/panel');
    await elegirEntorno(page, 'demo');
    try {
        // 1. La lista con las columnas de total y de mano de obra (solo se mira: no se guarda nada).
        await page.goto('/panel/precios-reparacion');
        await expect(page.getByRole('columnheader', { name: 'Mano de obra mayorista' }).first()).toBeVisible();
        await limpiar(page);
        await page.locator('main').screenshot({ path: `${carpeta}/1.png` });
    } finally {
        await page.goto('/panel');
        await elegirEntorno(page, null);
    }
});
