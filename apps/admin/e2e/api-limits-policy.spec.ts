import { expect, test } from '@playwright/test';
import { ADMIN_PASSWORD, apiSignIn } from './helpers/auth';

const PATH = '/api/admin/tenants/api-limits';

test('operator edits a tenant hourly policy and restores inherited allowance', async ({ page }) => {
  const jwt = await apiSignIn(page, 'platform-operator@cortex.localhost', ADMIN_PASSWORD);
  const headers = { Authorization: `Bearer ${jwt}` };
  const response = await page.request.get(PATH, { headers });
  expect(response.ok()).toBeTruthy();
  const data = (await response.json()) as {
    tenants: Array<{ code: string; overrides: Record<string, number | null> }>;
  };
  const tenant = data.tenants.find((row) => row.code === 'demo');
  expect(tenant).toBeDefined();
  if (!tenant) throw new Error('Demo tenant missing');
  try {
    await page.goto('/admin/tenants/api-limits');
    await page.getByLabel(/wybierz instancję|choose an instance/i).selectOption(tenant.code);
    await page.getByLabel(/klucz, token i profil|key, token and profile/i).fill('900');
    const saved = page.waitForResponse((result) => result.url().endsWith('/api-limits/policy'));
    await page.getByRole('button', { name: /zapisz|save/i }).click();
    expect((await saved).ok()).toBeTruthy();
    await expect(page.getByRole('status')).toContainText(/zapisano|saved/i);
    const updated = await page.request.get(PATH, { headers });
    const next = (await updated.json()) as {
      tenants: Array<{ code: string; limits: { machine: number } }>;
    };
    expect(next.tenants.find((row) => row.code === 'demo')?.limits.machine).toBe(900);
  } finally {
    const restore = await page.request.post(`${PATH}/policy`, {
      headers,
      data: { tenant_code: tenant.code, ...tenant.overrides },
    });
    expect(restore.ok()).toBeTruthy();
  }
});
