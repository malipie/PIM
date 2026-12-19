import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { AgentCostReport } from '@/features/agent/api';
import { httpErrorDetail, jsonFetch } from '@/lib/http';

const PATH = '/api/agent/token-packages';
const OPTIONS = {
  contentType: 'application/json',
  accept: 'application/json',
  method: 'POST',
} as const;

export function AiTokenPackages({ report }: { report: AgentCostReport }) {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const [tokens, setTokens] = useState(1000000);
  const [requestId, setRequestId] = useState(() => crypto.randomUUID());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const packages = report.packages ?? [];
  const requests = report.package_requests ?? [];
  const mutate = async (path: string, body?: Record<string, unknown>) => {
    setBusy(true);
    setError(null);
    try {
      await jsonFetch(`${PATH}/${path}`, { ...OPTIONS, body });
      if (path === 'request') setRequestId(crypto.randomUUID());
      await queryClient.invalidateQueries({ queryKey: ['settings', 'agent-cost'] });
    } catch (failure) {
      setError(httpErrorDetail(failure) ?? String(failure));
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="space-y-3 border-t border-zinc-100 pt-3" data-testid="ai-token-packages">
      <h3 className="text-sm font-medium">{t('agent.settings.packages.title')}</h3>
      <p className="font-semibold tabular-nums">
        {packages.reduce((sum, item) => sum + item.remaining_tokens, 0).toLocaleString()}{' '}
        {t('agent.settings.packages.available')}
      </p>
      <p className="text-xs text-zinc-600">{t('agent.settings.packages.rules')}</p>
      {packages.map((item) => (
        <div key={item.id} className="rounded-lg border p-2 text-sm">
          <div className="flex justify-between gap-2">
            <span>
              {t(`agent.settings.packages.${item.source}`)}
              {item.expired && ` · ${t('agent.settings.packages.expired')}`}
            </span>
            <strong>
              {item.remaining_tokens.toLocaleString()} / {item.tokens.toLocaleString()}
            </strong>
          </div>
          <p className="text-xs text-zinc-600">
            {t('agent.settings.packages.expires')}{' '}
            {new Date(item.expires_at).toLocaleString(undefined, { timeZone: 'UTC' })} ·{' '}
            {t('agent.settings.reserved')} {item.reserved_tokens.toLocaleString()}
          </p>
        </div>
      ))}
      {requests.map((item) => (
        <div key={item.id} className="flex items-center justify-between gap-2 text-sm">
          <span>
            {item.tokens.toLocaleString()} · {t(`agent.settings.packages.${item.status}`)}
          </span>
          {item.status === 'requested' && (
            <Button
              disabled={busy}
              size="sm"
              variant="outline"
              onClick={() => void mutate(`${item.id}/cancel`)}
            >
              {t('agent.settings.packages.cancel')}
            </Button>
          )}
        </div>
      ))}
      {error && (
        <p role="alert" className="text-sm text-red-700">
          {error}
        </p>
      )}
      <form
        className="space-y-2"
        onSubmit={(event) => {
          event.preventDefault();
          void mutate('request', { id: requestId, tokens });
        }}
      >
        <label className="block text-sm">
          {t('agent.settings.packages.select')}
          <select
            className="mt-1 w-full rounded-md border p-2"
            value={tokens}
            onChange={(event) => setTokens(Number(event.target.value))}
          >
            {[1000000, 5000000, 10000000].map((size) => (
              <option key={size} value={size}>
                {size.toLocaleString()} {t('agent.settings.tokens')}
              </option>
            ))}
          </select>
        </label>
        <Button type="submit" size="sm" disabled={busy || report.funding_available === false}>
          {t('agent.settings.packages.request')}
        </Button>
      </form>
    </section>
  );
}
