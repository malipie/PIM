import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { httpErrorDetail, jsonFetch } from '@/lib/http';

const PATH = '/api/admin/tenants/ai-billing';
const OPTIONS = { contentType: 'application/json', accept: 'application/json' } as const;
interface BillingReport {
  configured: boolean;
  month: string;
  budget: {
    enabled: boolean;
    limit_tokens: number;
    consumed_tokens: number;
    reserved_tokens: number;
    remaining_tokens: number;
    percent: number;
  } | null;
  rows: Array<{
    tenant: string;
    plan: string;
    funding: string;
    model: string;
    calls: number;
    billing_tokens: number;
    provider_cost_usd: string;
    input_tokens: number;
    output_tokens: number;
    cache_read_tokens: number;
    cache_creation_tokens: number;
  }>;
  tenants: Array<{
    code: string;
    name: string;
    plan: string;
    active: boolean;
    allocation: {
      enabled: boolean;
      monthly: number | null;
      daily: number | null;
      weekly: number | null;
    } | null;
    cloud_cost_usd: string;
    revenue_usd: string | null;
    profit_usd: string | null;
    reserved_tokens: number;
  }>;
  tariffs: Record<
    string,
    { version: string; input: number; output: number; cache_read: number; cache_creation: number }
  >;
  audit: Record<string, Record<string, string>>;
}

const inputClass = 'mt-1 w-full rounded-md border border-zinc-200 px-2.5 py-2 text-sm';
const numberFormat = (n: number) => n.toLocaleString();
const usd = (n: string | null) => (n === null ? '—' : `$${Number(n).toFixed(2)}`);

export function AdminAiBillingPage() {
  const { t } = useTranslation();
  const [month, setMonth] = useState(new Date().toISOString().slice(0, 7));
  const [cap, setCap] = useState('0');
  const [enabled, setEnabled] = useState(false);
  const [tenant, setTenant] = useState('');
  const [allocationEnabled, setAllocationEnabled] = useState(false);
  const [monthly, setMonthly] = useState('');
  const [daily, setDaily] = useState('');
  const [weekly, setWeekly] = useState('');
  const [reason, setReason] = useState('');
  const [revenue, setRevenue] = useState('');
  const [revenueReason, setRevenueReason] = useState('');
  const [model, setModel] = useState('claude-sonnet-5-5');
  const [tier, setTier] = useState('default');
  const [version, setVersion] = useState('');
  const [input, setInput] = useState('2');
  const [output, setOutput] = useState('10');
  const [cacheRead, setCacheRead] = useState('0.1');
  const [cacheWrite, setCacheWrite] = useState('2.5');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const query = useQuery({
    queryKey: ['platform-ai-billing', month],
    queryFn: () => jsonFetch<BillingReport>(PATH, { ...OPTIONS, query: { month } }),
  });
  const report = query.data;
  const budget = report?.budget;
  useEffect(() => {
    if (budget) {
      setCap(String(budget.limit_tokens));
      setEnabled(budget.enabled);
    }
  }, [budget]);
  const selected = report?.tenants.find((row) => row.code === tenant);
  useEffect(() => {
    setAllocationEnabled(selected?.allocation?.enabled ?? false);
    setMonthly(selected?.allocation?.monthly?.toString() ?? '');
    setDaily(selected?.allocation?.daily?.toString() ?? '');
    setWeekly(selected?.allocation?.weekly?.toString() ?? '');
    setRevenue(selected?.revenue_usd ?? '');
  }, [selected]);

  const mutate = async (path: string, body: Record<string, unknown>) => {
    setBusy(true);
    setError(null);
    setMessage(null);
    try {
      await jsonFetch(`${PATH}/${path}`, { ...OPTIONS, method: 'POST', body });
      await query.refetch();
      setMessage(t('admin.ai_billing.saved', { defaultValue: 'Zapisano.' }));
    } catch (failure) {
      setError(httpErrorDetail(failure) ?? String(failure));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-5" data-testid="platform-ai-billing">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to="/admin/tenants" className="text-sm underline">
            {t('admin.ai_billing.back', { defaultValue: 'Lista instancji' })}
          </Link>
          <h1 className="mt-1 text-xl font-semibold">
            {t('admin.ai_billing.title', { defaultValue: 'Rozliczenia AI platformy' })}
          </h1>
        </div>
        <label className="text-sm">
          {t('admin.ai_billing.month', { defaultValue: 'Okres' })}
          <input
            aria-label="Okres rozliczenia"
            type="month"
            className={inputClass}
            value={month}
            onChange={(e) => setMonth(e.target.value)}
          />
        </label>
      </header>
      {(error || query.error) && (
        <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">
          {error ?? httpErrorDetail(query.error) ?? String(query.error)}
        </p>
      )}
      {message && (
        <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">
          {message}
        </p>
      )}
      {query.isLoading && <p role="status">{t('app.loading', { defaultValue: 'Wczytywanie…' })}</p>}
      {report && !report.configured && (
        <p className="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm">
          {t('admin.ai_billing.unconfigured', {
            defaultValue:
              'Wspólny rejestr AI nie został skonfigurowany. Ustaw AGENT_CLOUD_BUDGET_DSN w środowisku instancji platformowej.',
          })}
        </p>
      )}
      {report?.configured && budget && (
        <>
          <section
            className="rounded-xl border bg-white p-4 space-y-3"
            data-testid="platform-ai-cap"
          >
            <h2 className="font-semibold">
              {t('admin.ai_billing.cap', { defaultValue: 'Wspólny budżet miesięczny Harmon' })}
            </h2>
            <div className="grid grid-cols-2 gap-3 text-sm md:grid-cols-4">
              {[
                [t('agent.settings.tokens', { defaultValue: 'Tokeny AI' }), budget.limit_tokens],
                [
                  t('agent.settings.usage_heading', { defaultValue: 'Zużycie' }),
                  budget.consumed_tokens,
                ],
                [
                  t('agent.settings.reserved', { defaultValue: 'Zarezerwowane' }),
                  budget.reserved_tokens,
                ],
                [
                  t('agent.settings.remaining', { defaultValue: 'Pozostało' }),
                  budget.remaining_tokens,
                ],
              ].map(([label, value]) => (
                <div key={label} className="rounded-lg bg-zinc-50 p-3">
                  <p className="text-zinc-500">{label}</p>
                  <p className="text-lg font-semibold tabular-nums">
                    {numberFormat(Number(value))}
                  </p>
                </div>
              ))}
            </div>
            {budget.percent >= 50 && (
              <p className="text-sm font-medium text-amber-800">
                {t('admin.ai_billing.threshold', {
                  defaultValue: 'Wykorzystanie wspólnej puli: {{percent}}%.',
                  percent: budget.percent,
                })}
              </p>
            )}
            <form
              onSubmit={(e) => {
                e.preventDefault();
                void mutate('config', { monthly_tokens: Number(cap), enabled });
              }}
              className="flex flex-wrap items-end gap-3"
            >
              <label className="text-sm flex-1">
                {t('admin.ai_billing.monthly_tokens', {
                  defaultValue: 'Limit miesięczny (tokeny)',
                })}
                <input
                  type="number"
                  min="0"
                  max="1000000000"
                  required
                  className={inputClass}
                  value={cap}
                  onChange={(e) => setCap(e.target.value)}
                />
              </label>
              <label className="flex gap-2 text-sm items-center pb-2">
                <input
                  type="checkbox"
                  checked={enabled}
                  onChange={(e) => setEnabled(e.target.checked)}
                />
                {t('admin.ai_billing.enabled', { defaultValue: 'Finansowanie aktywne' })}
              </label>
              <Button disabled={busy} type="submit">
                {t('app.save', { defaultValue: 'Zapisz' })}
              </Button>
            </form>
          </section>
          <section className="rounded-xl border bg-white p-4 space-y-3">
            <h2 className="font-semibold">
              {t('admin.ai_billing.allocations', { defaultValue: 'Pule i przychody tenantów' })}
            </h2>
            <div className="overflow-x-auto">
              <table className="w-full text-sm text-left">
                <thead className="border-b text-xs text-zinc-500">
                  <tr>
                    <th>Tenant</th>
                    <th>Plan</th>
                    <th>{t('admin.ai_billing.cloud_cost', { defaultValue: 'Koszt Cloud' })}</th>
                    <th>{t('admin.ai_billing.revenue', { defaultValue: 'Przychód' })}</th>
                    <th>{t('admin.ai_billing.profit', { defaultValue: 'Wynik' })}</th>
                    <th>{t('agent.settings.reserved', { defaultValue: 'Rezerwacje' })}</th>
                  </tr>
                </thead>
                <tbody>
                  {report.tenants.map((row) => (
                    <tr key={row.code} className="border-b last:border-0">
                      <td className="py-2">
                        {row.name} <span className="text-xs text-zinc-500">{row.code}</span>
                      </td>
                      <td>{row.plan}</td>
                      <td>{usd(row.cloud_cost_usd)}</td>
                      <td>{usd(row.revenue_usd)}</td>
                      <td>{usd(row.profit_usd)}</td>
                      <td>{numberFormat(row.reserved_tokens)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <label className="block text-sm">
              Tenant
              <select
                className={inputClass}
                value={tenant}
                onChange={(e) => setTenant(e.target.value)}
              >
                <option value="">
                  {t('admin.ai_billing.choose', { defaultValue: 'Wybierz instancję' })}
                </option>
                {report.tenants.map((row) => (
                  <option key={row.code} value={row.code}>
                    {row.name} ({row.code})
                  </option>
                ))}
              </select>
            </label>
            {selected && (
              <div className="grid gap-3 md:grid-cols-2">
                <form
                  className="space-y-2 rounded-lg border p-3"
                  onSubmit={(e) => {
                    e.preventDefault();
                    void mutate('allocation', {
                      tenant,
                      enabled: allocationEnabled,
                      reason,
                      ...([monthly, daily, weekly].some(Boolean)
                        ? {
                            monthly_tokens: Number(monthly || -1),
                            daily_tokens: Number(daily || -1),
                            weekly_tokens: Number(weekly || -1),
                          }
                        : {}),
                    });
                  }}
                >
                  <h3 className="font-medium text-sm">
                    {t('admin.ai_billing.allocation', {
                      defaultValue: 'Uprawnienie i indywidualna pula',
                    })}
                  </h3>
                  <label className="flex items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={allocationEnabled}
                      onChange={(e) => setAllocationEnabled(e.target.checked)}
                    />
                    {t('admin.ai_billing.enabled', { defaultValue: 'Finansowanie aktywne' })}
                  </label>
                  <div className="grid grid-cols-3 gap-2">
                    {[
                      [
                        t('agent.settings.window_month', { defaultValue: 'Miesiąc' }),
                        monthly,
                        setMonthly,
                      ],
                      [t('agent.settings.window_day', { defaultValue: '24h' }), daily, setDaily],
                      [
                        t('agent.settings.window_week', { defaultValue: '7 dni' }),
                        weekly,
                        setWeekly,
                      ],
                    ].map(([label, val, set]) => (
                      <label key={String(label)} className="text-xs">
                        {String(label)}
                        <input
                          type="number"
                          min="0"
                          placeholder="Plan"
                          value={String(val)}
                          className={inputClass}
                          onChange={(e) => (set as (v: string) => void)(e.target.value)}
                        />
                      </label>
                    ))}
                  </div>
                  <label className="block text-sm">
                    {t('admin.ai_billing.reason', { defaultValue: 'Uzasadnienie' })}
                    <input
                      required
                      className={inputClass}
                      value={reason}
                      onChange={(e) => setReason(e.target.value)}
                    />
                  </label>
                  <Button disabled={busy} size="sm">
                    {t('app.save', { defaultValue: 'Zapisz' })}
                  </Button>
                </form>
                <form
                  className="space-y-2 rounded-lg border p-3"
                  onSubmit={(e) => {
                    e.preventDefault();
                    void mutate('revenue', {
                      tenant,
                      month,
                      revenue_usd: revenue,
                      reason: revenueReason,
                    });
                  }}
                >
                  <h3 className="font-medium text-sm">
                    {t('admin.ai_billing.revenue', { defaultValue: 'Przychód' })} USD
                  </h3>
                  <label className="block text-sm">
                    USD
                    <input
                      inputMode="decimal"
                      required
                      className={inputClass}
                      value={revenue}
                      onChange={(e) => setRevenue(e.target.value)}
                    />
                  </label>
                  <label className="block text-sm">
                    {t('admin.ai_billing.reason', { defaultValue: 'Uzasadnienie' })}
                    <input
                      required
                      className={inputClass}
                      value={revenueReason}
                      onChange={(e) => setRevenueReason(e.target.value)}
                    />
                  </label>
                  <Button disabled={busy} size="sm">
                    {t('app.save', { defaultValue: 'Zapisz' })}
                  </Button>
                </form>
              </div>
            )}
          </section>
          <section
            className="rounded-xl border bg-white p-4 space-y-3"
            data-testid="platform-ai-usage"
          >
            <h2 className="font-semibold">
              {t('admin.ai_billing.model_report', {
                defaultValue: 'Zużycie wg klienta, planu, źródła i modelu',
              })}
            </h2>
            <div className="overflow-x-auto">
              <table className="w-full text-sm text-left">
                <thead className="border-b text-xs text-zinc-500">
                  <tr>
                    {[
                      'Tenant',
                      'Plan',
                      t('admin.ai_billing.funding', { defaultValue: 'Źródło' }),
                      'Model',
                      t('agent.settings.tokens', { defaultValue: 'Tokeny AI' }),
                      'USD',
                    ].map((label) => (
                      <th key={label}>{label}</th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {report.rows.map((row) => (
                    <tr
                      key={`${row.tenant}|${row.plan}|${row.funding}|${row.model}`}
                      className="border-b last:border-0"
                    >
                      <td className="py-2">{row.tenant}</td>
                      <td>{row.plan}</td>
                      <td>{row.funding}</td>
                      <td>{row.model}</td>
                      <td>{numberFormat(row.billing_tokens)}</td>
                      <td>{usd(row.provider_cost_usd)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {report.rows.length === 0 && (
              <p className="text-sm text-zinc-500">
                {t('agent.settings.usage_empty', { defaultValue: 'Brak zużycia.' })}
              </p>
            )}
          </section>
          <section className="rounded-xl border bg-white p-4 space-y-3">
            <h2 className="font-semibold">
              {t('admin.ai_billing.tariffs', {
                defaultValue: 'Taryfy dostawcy (USD za milion tokenów)',
              })}
            </h2>
            {Object.entries(report.tariffs).map(([name, value]) => (
              <p key={name} className="break-all font-mono text-xs text-zinc-600">
                {name} · {value.version} · {value.input} / {value.output} / {value.cache_read} /{' '}
                {value.cache_creation}
              </p>
            ))}
            <form
              className="grid gap-3 md:grid-cols-3"
              onSubmit={(e) => {
                e.preventDefault();
                void mutate('tariff', {
                  model,
                  tier,
                  version,
                  input,
                  output,
                  cache_read: cacheRead,
                  cache_creation: cacheWrite,
                });
              }}
            >
              <label className="text-sm">
                Model
                <input
                  required
                  className={inputClass}
                  value={model}
                  onChange={(e) => setModel(e.target.value)}
                />
              </label>
              <label className="text-sm">
                Tier
                <select
                  className={inputClass}
                  value={tier}
                  onChange={(e) => setTier(e.target.value)}
                >
                  <option value="default">Default</option>
                  <option value="long">Long context</option>
                </select>
              </label>
              <label className="text-sm">
                {t('admin.ai_billing.version', { defaultValue: 'Wersja' })}
                <input
                  required
                  className={inputClass}
                  value={version}
                  onChange={(e) => setVersion(e.target.value)}
                />
              </label>
              {(
                [
                  ['Input', input, setInput],
                  ['Output', output, setOutput],
                  ['Cache read', cacheRead, setCacheRead],
                  ['Cache write', cacheWrite, setCacheWrite],
                ] as const
              ).map(([label, value, set]) => (
                <label key={label} className="text-sm">
                  {label}
                  <input
                    required
                    inputMode="decimal"
                    value={value}
                    className={inputClass}
                    onChange={(e) => set(e.target.value)}
                  />
                </label>
              ))}
              <div className="flex items-end">
                <Button disabled={busy}>{t('app.save', { defaultValue: 'Zapisz' })}</Button>
              </div>
            </form>
          </section>
          <details className="rounded-xl border bg-white p-4">
            <summary className="cursor-pointer font-semibold">
              {t('admin.ai_billing.audit', { defaultValue: 'Historia zmian i alerty platformy' })}
            </summary>
            <ul className="mt-3 max-h-80 overflow-auto space-y-2 text-sm">
              {Object.entries(report.audit).map(([id, row]) => (
                <li key={id} className="border-b pb-2">
                  <strong>{row.action}</strong> · {row.tenant ?? row.model ?? ''}
                  <p className="break-all text-xs text-zinc-600">
                    {row.actor} · {row.details} {row.reason}
                  </p>
                </li>
              ))}
            </ul>
          </details>
        </>
      )}
    </div>
  );
}
