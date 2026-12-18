import { expect, test } from '@playwright/test';
import { loginAsAdmin } from './helpers/auth';

const report = {
  configured: true,
  month: '2026-12',
  budget: {
    enabled: true,
    limit_tokens: 100000000,
    consumed_tokens: 80000000,
    reserved_tokens: 5000000,
    remaining_tokens: 15000000,
    percent: 85,
  },
  tenants: [
    {
      code: 'demo',
      name: 'Demo',
      plan: 'pro',
      active: true,
      allocation: { enabled: true, monthly: null, daily: null, weekly: null },
      cloud_cost_usd: '10.00',
      revenue_usd: '30.00',
      profit_usd: '20.00',
      reserved_tokens: 5000000,
    },
  ],
  rows: [
    {
      tenant: 'demo',
      plan: 'pro',
      funding: 'cloud',
      model: 'claude-sonnet-5-5',
      calls: 100,
      billing_tokens: 5000000,
      provider_cost_usd: '10.00',
      input_tokens: 100,
      output_tokens: 100,
      cache_read_tokens: 0,
      cache_creation_tokens: 0,
    },
  ],
  tariffs: {},
  audit: {},
};

test('platform operator sees global cap and internal cost, can change cap without exposing it to clients', async ({
  page,
}) => {
  await loginAsAdmin(page, 'platform-operator@cortex.localhost');
  let captured: unknown;
  await page.route('**/api/admin/tenants/ai-billing**', async (route) => {
    if (route.request().method() === 'POST') {
      captured = route.request().postDataJSON();
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ updated: true }),
      });
    } else
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(report),
      });
  });
  await page.goto('/admin/tenants/ai-billing');
  await expect(page.getByTestId('platform-ai-billing')).toBeVisible();
  await expect(page.getByTestId('platform-ai-cap')).toContainText('85%');
  await expect(page.getByTestId('platform-ai-usage')).toContainText('$10.00');
  await page.getByTestId('platform-ai-cap').getByRole('spinbutton').fill('120000000');
  await page.getByTestId('platform-ai-cap').getByRole('button').click();
  await expect.poll(() => captured).toEqual({ monthly_tokens: 120000000, enabled: true });
});

test('tenant owner is blocked from the platform AI panel', async ({ page }) => {
  await loginAsAdmin(page);
  await page.goto('/admin/tenants/ai-billing');
  await expect(page.getByTestId('platform-ai-billing')).toHaveCount(0);
});
