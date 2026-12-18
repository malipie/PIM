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
