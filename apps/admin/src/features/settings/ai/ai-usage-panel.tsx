import { Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { AgentCostReport, AiTokenWindow } from '@/features/agent/api';
import { AiTokenPackages } from './ai-token-packages';

function WindowUsage({
  name,
  window,
  subscription = false,
}: {
  name: string;
  window: AiTokenWindow;
  subscription?: boolean;
}) {
  const { t } = useTranslation();
  const tokens = (number: number) => number.toLocaleString();
  const label = subscription
    ? t('agent.settings.packages.subscription')
    : t(`agent.settings.window_${name}`);
  return (
    <div
      className="space-y-2 rounded-lg border border-zinc-200 p-3"
      data-testid={`ai-window-${name}`}
    >
      <div className="flex items-center justify-between gap-2">
        <p className="text-sm font-medium">{label}</p>
        <span
          className="text-sm tabular-nums"
          data-testid={name === 'day' ? 'agent-cost-today' : undefined}
        >
          {tokens(window.consumed_tokens)}{' '}
          {window.limit_tokens !== null ? ` / ${tokens(window.limit_tokens)}` : ''}
        </span>
      </div>
      {window.percent !== null && (
        <>
          <progress
            className="h-2 w-full accent-purple-600"
            value={window.percent}
            max={100}
            aria-label={label}
          />
          <div className="flex flex-wrap justify-between gap-1 text-xs text-zinc-600">
            <span data-testid="agent-cap-pct">{window.percent}%</span>
            <span>
              {t('agent.settings.reserved', { defaultValue: 'Zarezerwowane' })}:{' '}
              {tokens(window.reserved_tokens)}
            </span>
            <span>
              {t('agent.settings.remaining', { defaultValue: 'Pozostało' })}:{' '}
              {tokens(window.remaining_tokens ?? 0)}
            </span>
          </div>
          {window.renews_at && (
            <p className="text-xs text-zinc-500">
              {t('agent.settings.renews', { defaultValue: 'Najbliższe odnowienie' })}:{' '}
              {new Date(window.renews_at).toLocaleString()}
            </p>
          )}
          {window.alert_threshold > 0 && (
            <p className="text-xs font-medium text-amber-800" data-testid="ai-usage-threshold">
              {t('agent.settings.threshold', {
                defaultValue: 'Przekroczono próg {{threshold}}% zużycia.',
                threshold: window.alert_threshold,
              })}
            </p>
          )}
        </>
      )}
    </div>
  );
}

export function AiUsagePanel({ report }: { report: AgentCostReport }) {
  const { t } = useTranslation();
  return (
    <section
      className="space-y-4 rounded-xl border border-zinc-200 bg-white p-4"
      aria-labelledby="agent-cost-heading"
      data-testid="agent-cost"
    >
      <h2 id="agent-cost-heading" className="flex items-center gap-2 text-sm font-semibold">
        <Sparkles className="size-4 text-zinc-500" aria-hidden />
        {t('agent.settings.usage_heading', { defaultValue: 'Zużycie i limity tokenów AI' })}
      </h2>
      <p className="text-sm text-zinc-600" data-testid="agent-funding-source">
        {report.funding === 'cloud'
          ? `${t('agent.settings.funding_cloud', { defaultValue: 'Finansowanie Harmon' })} · ${report.plan === 'starter' ? 'Cloud' : report.plan === 'pro' ? 'Cloud Pro' : 'Enterprise'}`
          : t('agent.settings.funding_byok', {
              defaultValue: 'Własny klucz (BYOK). Zużycie rozlicza dostawca.',
            })}
      </p>
      {report.funding === 'cloud' && report.funding_available === false && (
        <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          {t('agent.settings.funding_unavailable', {
            defaultValue:
              'Finansowanie Harmon jest obecnie niedostępne. Jeśli problem się utrzymuje, skontaktuj się z Harmon.',
          })}
        </p>
      )}
      <div className="space-y-2">
        <WindowUsage
          name="month"
          window={report.windows.month}
          subscription={report.funding === 'cloud'}
        />
        <WindowUsage name="day" window={report.windows.day} />
        <WindowUsage name="week" window={report.windows.week} />
      </div>
      {report.funding === 'cloud' && <AiTokenPackages report={report} />}
      <details className="space-y-2 border-t border-zinc-100 pt-3">
        <summary className="cursor-pointer text-sm font-medium">
          {t('agent.settings.usage_by_user', {
            defaultValue: 'Zużycie wg użytkownika w tym miesiącu',
          })}
        </summary>
        {report.per_user.length === 0 && (
          <p className="text-sm text-zinc-500">
            {t('agent.settings.usage_empty', { defaultValue: 'Brak zużycia.' })}
          </p>
        )}
        {report.per_user.map((row) => (
          <div
            key={`${row.user_id}:${row.funding}`}
            className="flex items-center justify-between gap-2 text-sm"
          >
            <span className="min-w-0 truncate">
              {row.user_email ??
                row.user_id ??
                t('agent.settings.system_user', { defaultValue: 'System' })}{' '}
              · {row.funding}
            </span>
            <span className="tabular-nums">{row.billing_tokens.toLocaleString()}</span>
          </div>
        ))}
      </details>
      <details className="space-y-2 border-t border-zinc-100 pt-3">
        <summary className="cursor-pointer text-sm font-medium">
          {t('agent.settings.usage_by_operation', {
            defaultValue: 'Zużycie wg operacji w tym miesiącu',
          })}
        </summary>
        {report.per_operation.length === 0 && (
          <p className="text-sm text-zinc-500">
            {t('agent.settings.usage_empty', { defaultValue: 'Brak zużycia.' })}
          </p>
        )}
        {report.per_operation.map((row) => (
          <div
            key={`${row.operation}:${row.funding}`}
            className="flex items-center justify-between gap-2 text-sm"
          >
            <span>
              {row.operation} · {row.funding}
            </span>
            <span className="tabular-nums">{row.billing_tokens.toLocaleString()}</span>
          </div>
        ))}
      </details>
      <details className="space-y-2 border-t border-zinc-100 pt-3">
        <summary className="cursor-pointer text-sm font-medium">
          {t('agent.settings.usage_history', { defaultValue: 'Ostatnie wywołania AI' })}
        </summary>
        {report.history.length === 0 && (
          <p className="text-sm text-zinc-500">
            {t('agent.settings.usage_empty', { defaultValue: 'Brak zużycia.' })}
          </p>
        )}
        <ul className="max-h-80 space-y-2 overflow-auto text-sm" data-testid="ai-usage-history">
          {report.history.map((entry) => (
            <li key={entry.id} className="flex justify-between gap-2 border-b border-zinc-100 pb-2">
              <div className="min-w-0">
                <p>
                  {entry.operation} · {entry.funding}
                </p>
                <p className="truncate text-xs text-zinc-500">
                  {entry.user_email ??
                    entry.user_id ??
                    t('agent.settings.system_user', { defaultValue: 'System' })}{' '}
                  · {new Date(entry.recorded_at).toLocaleString()}
                </p>
              </div>
              <strong className="shrink-0 tabular-nums">
                {entry.billing_tokens.toLocaleString()}
              </strong>
            </li>
          ))}
        </ul>
      </details>
    </section>
  );
}
