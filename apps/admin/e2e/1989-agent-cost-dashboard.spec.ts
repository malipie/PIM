import { expect, test } from '@playwright/test';
import { loginAsAdmin } from './helpers/auth';

const windowUsage = (limit: number, consumed: number, reserved: number) => ({
  limit_tokens: limit,
  consumed_tokens: consumed,
  reserved_tokens: reserved,
  remaining_tokens: Math.max(0, limit - consumed - reserved),
  renews_at: '2027-01-01T00:00:00Z',
  alert_threshold: consumed / limit >= 0.95 ? 95 : consumed / limit >= 0.8 ? 80 : 50,
  percent: Math.min(100, ((consumed + reserved) / limit) * 100),
});

for (const [plan, month, day, week] of [
  ['starter', 9000000, 900000, 2250000],
  ['pro', 27000000, 2700000, 6750000],
] as const) {
  test(`${plan} AI usage displays rolling windows, reservation and blocked allowance in tokens`, async ({
    page,
  }) => {
    await loginAsAdmin(page);
    await page.route('**/api/agent/cost', (route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          funding: 'cloud',
          plan,
          windows: {
            month: windowUsage(month, month / 2, 0),
            day: windowUsage(day, day - 100, 100),
            week: windowUsage(week, week * 0.8, 0),
          },
          per_user: [
            {
              user_id: 'u1',
              user_email: 'admin@demo.localhost',
              funding: 'cloud',
              calls: 2,
              billing_tokens: 1000,
            },
          ],
          per_operation: [
            { operation: 'bulk.seo', funding: 'cloud', calls: 2, billing_tokens: 1000 },
          ],
          history: [],
        }),
      }),
    );
    await page.goto('/settings/ai');
    const panel = page.getByTestId('agent-cost');
    await expect(panel).toBeVisible();
    await expect(page.getByTestId('agent-funding-source')).toContainText(
      plan === 'starter' ? 'Cloud' : 'Cloud Pro',
    );
    await expect(page.getByTestId('ai-window-month')).toContainText('50%');
    await expect(page.getByTestId('ai-window-day')).toContainText('100%');
    await expect(page.getByTestId('ai-window-week')).toContainText('80%');
    await expect(page.getByTestId('ai-window-day').getByTestId('ai-usage-threshold')).toContainText(
      '95%',
    );
    await expect(panel).not.toContainText('USD');
    await panel.getByText(/użytkownika|by user/i).click();
    await expect(panel.getByText('admin@demo.localhost', { exact: false })).toBeVisible();
  });
}

test('BYOK shows usage without a Harmon allowance', async ({ page }) => {
  await loginAsAdmin(page);
  const byok = {
    limit_tokens: null,
    consumed_tokens: 45,
    reserved_tokens: 0,
    remaining_tokens: null,
    renews_at: null,
    alert_threshold: 0,
    percent: null,
  };
  await page.route('**/api/agent/cost', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        funding: 'byok',
        plan: 'starter',
        windows: { month: byok, day: byok, week: byok },
        per_user: [],
        per_operation: [],
        history: [],
      }),
    }),
  );
  await page.goto('/settings/ai');
  await expect(page.getByTestId('agent-funding-source')).toContainText('BYOK');
  await expect(page.getByTestId('ai-window-day')).toContainText('45');
  await expect(page.getByTestId('agent-cap-pct')).toHaveCount(0);
});

test('Cloud customer requests and cancels additional tokens with no currency fields', async ({
  page,
}) => {
  await loginAsAdmin(page);
  let request: { id: string; tokens: number; status: string; created_at: string } | null = null;
  const report = () => ({
    funding: 'cloud',
    funding_available: true,
    plan: 'starter',
    windows: {
      month: windowUsage(9000000, 9000000, 0),
      day: windowUsage(900000, 100000, 0),
      week: windowUsage(2250000, 400000, 0),
    },
    per_user: [],
    per_operation: [],
    history: [],
    packages: [
      {
        id: 'promo',
        source: 'promotion',
        tokens: 1000000,
        remaining_tokens: 800000,
        consumed_tokens: 200000,
        reserved_tokens: 0,
        expires_at: '2099-01-01T00:00:00Z',
      },
    ],
    package_requests: request ? [request] : [],
  });
  await page.route('**/api/agent/cost', (route) => route.fulfill({ json: report() }));
  await page.route('**/api/agent/token-packages/**', async (route) => {
    if (route.request().url().endsWith('/request')) {
      const body = route.request().postDataJSON();
      request = {
        id: body.id,
        tokens: body.tokens,
        status: 'requested',
        created_at: new Date().toISOString(),
      };
    } else if (request) request.status = 'cancelled';
    await route.fulfill({ json: { updated: true } });
  });
  await page.goto('/settings/ai');
  const panel = page.getByTestId('ai-token-packages');
  await expect(panel).toBeVisible();
  await expect(panel).toContainText(/800[,.\s]?000/);
  await panel.getByRole('combobox').selectOption('5000000');
  await panel.getByRole('button', { name: /zgłoś zakup|request purchase/i }).click();
  await expect(panel).toContainText(/oczekuje na potwierdzenie|awaiting payment/i);
  await expect.poll(() => request?.tokens).toBe(5000000);
  await panel.getByRole('button', { name: /anuluj zgłoszenie|cancel request/i }).click();
  await expect(panel).toContainText(/anulowano|cancelled/i);
  await expect(panel).not.toContainText(/USD|PLN|\$/);
});
