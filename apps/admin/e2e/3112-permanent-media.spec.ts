import { createServer } from 'node:http';
import { expect, type Page, test } from '@playwright/test';

import { ADMIN_EMAIL, ADMIN_PASSWORD } from './helpers/auth';

const PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGMQSekAAAGQAQGmvmvUAAAAAElFTkSuQmCC',
  'base64',
);

async function signIn(page: Page): Promise<string> {
  const response = await page.request.post('/api/auth/login', {
    data: { email: ADMIN_EMAIL, password: ADMIN_PASSWORD },
    headers: { accept: 'application/json' },
  });
  expect(response.ok(), await response.text()).toBe(true);
  return ((await response.json()) as { token: string }).token;
}

test('DAM copies a permanent URL and lets an authorized user disable and restore it', async ({
  page,
  context,
  baseURL,
}) => {
  const token = await signIn(page);
  const headers = { Authorization: `Bearer ${token}`, accept: 'application/json' };
  const name = `med-3112-${Date.now()}.png`;
  const image = Buffer.concat([PNG, Buffer.from(name)]);
  const uploaded = await page.request.post('/api/assets/upload', {
    headers,
    multipart: { file: { name, mimeType: 'image/png', buffer: image } },
  });
  expect(uploaded.status(), await uploaded.text()).toBe(201);
  const { id, publicUrl } = (await uploaded.json()) as { id: string; publicUrl: string };
  const path = new URL(publicUrl).pathname;
  try {
    const storage = await page.request.get(`/api/asset_storage/${id}`, { headers });
    expect(storage.ok(), await storage.text()).toBe(true);
    const { objectId } = (await storage.json()) as { objectId: string };
    await page.goto(`/assets/${objectId}`);
    const copy = page.getByRole('button', { name: /Kopiuj stały URL|Copy permanent URL/ });
    await expect(copy).toBeVisible();
    await expect(copy).toContainText(publicUrl);
    if (baseURL)
      await context.grantPermissions(['clipboard-read', 'clipboard-write'], {
        origin: new URL(baseURL).origin,
      });
    await copy.click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(publicUrl);
    await page
      .getByRole('button', { name: /Wyłącz publiczny dostęp|Disable public access/ })
      .click();
    const enable = page.getByRole('button', { name: /Udostępnij publicznie|Enable public access/ });
    await expect(enable).toBeVisible();
    expect((await page.request.get(path)).status()).toBe(404);
    await enable.click();
    await expect(copy).toContainText(publicUrl);
    const publicResponse = await page.request.get(path);
    expect(publicResponse.status()).toBe(200);
    expect(publicResponse.headers()['cross-origin-resource-policy']).toBe('cross-origin');
    expect(publicResponse.headers()['content-security-policy']).toContain('sandbox');
    // A real browser must be able to embed the original image on a partner origin.
    const server = createServer((_request, response) => {
      response.writeHead(200, { 'Content-Type': 'text/html' });
      response.end('<html><body></body></html>');
    });
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
    const address = server.address();
    if (!address || typeof address === 'string') throw new Error('Partner server did not start');
    const partner = await context.newPage();
    try {
      await partner.goto(`http://127.0.0.1:${address.port}/`);
      const imageUrl = new URL(path, page.url()).href;
      expect(
        await partner.evaluate(async (src) => {
          const image = new Image();
          image.src = src;
          document.body.append(image);
          await image.decode();
          return image.naturalWidth;
        }, imageUrl),
      ).toBeGreaterThan(0);
    } finally {
      await partner.close();
      server.close();
    }
  } finally {
    await page.request.delete(`/api/assets/${id}`, { headers });
  }
});

test('CSV/XLSX offer the public URL option and XML always uses public URLs', async ({ page }) => {
  await signIn(page);
  await page.goto('/integrations/exports/new');
  await page
    .getByRole('radio', { name: /Produkty|Products/ })
    .first()
    .click();
  await page.getByRole('button', { name: /Dalej|Next/ }).click();
  const urls = page.getByRole('checkbox', {
    name: /Eksportuj stałe publiczne URL|Export permanent public media URLs/,
  });
  await expect(urls).toBeVisible();
  await expect(urls).not.toBeChecked();
  await urls.check();
  await expect(urls).toBeChecked();
  await page.getByRole('radio', { name: /^XML/ }).click();
  await expect(urls).not.toBeVisible();
  await expect(
    page.getByText(/XML zawiera stałe publiczne URL|XML includes permanent public URLs/),
  ).toBeVisible();
});
