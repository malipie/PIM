const assert = require('node:assert/strict');
const { readFileSync, writeFileSync } = require('node:fs');
const { createRequire } = require('node:module');
const { resolve } = require('node:path');
const { chromium, expect } = createRequire(resolve(__dirname, '../apps/admin/package.json'))(
  '@playwright/test',
);

const [passwordFile, apiReportFile, outputFile] = process.argv.slice(2);
if (!passwordFile || !apiReportFile || !outputFile) {
  console.error('Użycie: node tools/verify-purles-ui.cjs PLIK_HASŁA RAPORT_API RAPORT_UI');
  process.exit(2);
}

const origin = 'https://purles.app.harmonpim.pl';
const catalog = JSON.parse(readFileSync(apiReportFile, 'utf8'));
const id = (code) => catalog.uuid[code].id;
const results = {};
const pageErrors = [];
const ancillaryErrors = new Set();

async function run() {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const page = await browser.newPage({ locale: 'pl' });
  page.on('pageerror', (error) => pageErrors.push(error.message));
  page.on('response', (response) => {
    const path = new URL(response.url()).pathname;
    if (path.startsWith('/api/') && response.status() >= 400) {
      ancillaryErrors.add(`${response.status()} ${path}`);
    }
  });

  const go = (path) => page.goto(origin + path, { waitUntil: 'domcontentloaded' });
  const tab = (name) => page.getByRole('tab', { name });
  const title = () => page.getByRole('textbox', { name: 'Nazwa produktu' });
  const preset = (name) => page.getByText(name, { exact: true }).click();
  const resultCount = (count) =>
    expect(page.getByText(new RegExp(`^${count} (wynik|produkt)`)).first()).toBeVisible({
      timeout: 12_000,
    });
  const text = (value) => page.getByText(value, { exact: true }).first();
  const loadedImages = () =>
    page.locator('main img').evaluateAll((images) => images.filter((img) => img.naturalWidth > 0).length);

  try {
    await go('/login?lng=pl');
    await page.locator('#email').fill('demo@purles.example');
    await page.locator('#password').fill(readFileSync(passwordFile, 'utf8').trim());
    const login = page.waitForResponse(
      (r) => r.url().endsWith('/api/auth/login') && r.request().method() === 'POST',
    );
    await page.locator('form button[type=submit]').click();
    assert.equal((await login).status(), 200);
    await page.waitForURL((url) => url.pathname !== '/login');
    results.logowanie = { http: 200, język: 'pl', pierwszyEkran: new URL(page.url()).pathname };

    await go('/products');
    await preset('Katalog Purlés');
    await resultCount(71);
    for (const header of ['Numer Purlés', 'Nazwa', 'Linia produktowa', 'Pojemność na etykiecie', 'Cena brutto (PLN)', 'Kompletność']) {
      await expect(page.getByText(header, { exact: true }).first()).toBeVisible();
    }
    results.katalog = { karty: 71, widoczneMiniatury: await loadedImages() };

    await preset('Zestawy Purlés');
    await resultCount(15);
    results.zestawy = 15;

    await preset('Exosome · skóra wrażliwa');
    await resultCount(2);
    for (const value of ['181 ExoFusion Intensive Serum', '182 ExoFusion Face Cream', '30 ml', '50 ml']) {
      await expect(text(value)).toBeVisible();
    }
    results.filtrExosome = { wynik: ['181', '182'], objętośćMl: [30, 50] };
    await page.reload({ waitUntil: 'domcontentloaded' });
    await preset('Exosome · skóra wrażliwa');
    await resultCount(2);
    results.filtrExosome.poPonownymWybraniuPoOdświeżeniu = 2;

    await go(`/products/${id('purles-96139')}`);
    await expect(title()).toHaveValue(/^Świąteczny zestaw Exosome/);
    await tab(/^Multimedia$/).click();
    await expect.poll(loadedImages, { timeout: 12_000 }).toBeGreaterThan(0);
    await tab(/^Zawartość zestawu/).click();
    const componentNames = ['180 ExoFusion Eye Cream', '181 ExoFusion Intensive Serum', '182 ExoFusion Face Cream'];
    for (const name of componentNames) {
      await expect(text(name)).toBeVisible();
    }
    const targetLink = await text(componentNames[1]).evaluate((el) => !!el.closest('a'));
    const componentImages = await loadedImages();
    const expandButtons = page.getByRole('button', { name: 'Rozwiń szczegóły' });
    await expect(expandButtons).toHaveCount(3);
    await expandButtons.nth(1).click();
    await expect(page.getByText(/Edytujesz współdzielony obiekt/)).toBeVisible();
    results.zawartość = { składniki: ['180', '181', '182'], szczegółyInline: true, linkDoSkładnika: targetLink, miniaturySkładników: componentImages, zdjęcieZestawu: true };

    await go(`/products/${id('purles-96089')}`);
    const reverse = tab(/^(relations|Powiązania)$/i);
    await reverse.click();
    for (const code of ['purles-96090', 'purles-96091', 'purles-96139']) {
      await expect(page.getByRole('link', { name: code, exact: true })).toBeVisible();
    }
    await page.getByRole('link', { name: 'purles-96139', exact: true }).click();
    await expect(title()).toHaveValue(/^Świąteczny zestaw Exosome/);
    results.relacjeZwrotne = { zestawy: ['96090', '96091', '96139'], powrótDoKarty: true };

    await go('/products');
    const search = page.locator('main input[aria-label="Szukaj produktów"]');
    await search.fill('194 Daily Glow Drops SPF 50');
    await expect(text('194 Daily Glow Drops SPF 50')).toBeVisible({ timeout: 12_000 });
    await go(`/products/${id('purles-96125')}`);
    await expect(title()).toHaveValue('194 Daily Glow Drops SPF 50');
    await expect(page.getByRole('button', { name: /Glow & Glass/ }).first()).toBeVisible();
    await tab(/^Opakowanie i ochrona/).click();
    await expect(page.getByRole('button', { name: /SPF 50/ }).first()).toBeVisible();
    await expect.poll(() => page.locator('main input').evaluateAll((fields) => fields.map((field) => field.value))).toContain('30 ml');
    await tab(/^Potrzeby skóry/).click();
    const benefits = ['Nawilżanie', 'Rozświetlanie', 'Fotoochrona', 'Wygładzenie'];
    for (const label of ['Działanie', 'Rodzaj skóry', ...benefits]) {
      await expect(text(label)).toBeVisible();
    }
    await tab(/^Skład i deklaracje/).click();
    await expect(text('Skład INCI')).toBeVisible();
    await expect(page.locator('main textarea').first()).not.toHaveValue('');
    results.produkt194 = { linia: 'Glow & Glass', objętośćMl: 30, spf: 'SPF 50', działania: benefits, inci: true };

    await go('/products');
    await preset('SPF 50');
    await resultCount(1);
    await expect(text('194 Daily Glow Drops SPF 50')).toBeVisible();
    await preset('SPF 50+');
    await resultCount(3);
    await expect(text('194 Daily Glow Drops SPF 50')).toHaveCount(0);
    results.porównanieSPF = { 'SPF 50': 1, 'SPF 50+': 3 };
  } finally {
    writeFileSync(outputFile, JSON.stringify({
      wyniki: results,
      błędySkryptuPrzeglądarki: pageErrors,
      odpowiedziHTTP: [...ancillaryErrors].sort(),
    }, null, 2) + '\n');
    await browser.close();
  }
}

run().catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
