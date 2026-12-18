import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { AiTokenPackageRequest } from '@/features/agent/api';

interface Grant {
  id: string;
  tokens: number;
  source: string;
  reference: string;
  expires_at: string;
}

export function PackageGrants({
  tenant,
  requests,
  grants,
  busy,
  onGrant,
}: {
  tenant: string;
  requests: AiTokenPackageRequest[];
  grants: Grant[];
  busy: boolean;
  onGrant: (body: Record<string, unknown>) => Promise<void>;
}) {
  const { t } = useTranslation();
  const [source, setSource] = useState('promotion');
  const [requestId, setRequestId] = useState('');
  const [tokens, setTokens] = useState('1000000');
  const [reference, setReference] = useState('');
  const [expires, setExpires] = useState('');
  const [reason, setReason] = useState('');
  const [verified, setVerified] = useState(false);
  const pending = requests.filter((request) => request.status === 'requested');
  const selected = pending.find((request) => request.id === requestId);
  const changeSource = (value: string) => {
    setSource(value);
    setVerified(false);
  };
  return (
    <section className="space-y-3 rounded-lg border p-3" data-testid="platform-ai-packages">
      <h3 className="font-medium text-sm">{t('admin.ai_billing.packages')}</h3>
      {requests.map((request) => (
        <p key={request.id} className="text-sm">
          {request.tokens.toLocaleString()} · {t(`agent.settings.packages.${request.status}`)} ·{' '}
          {request.id}
        </p>
      ))}
      {grants.map((grant) => (
        <p key={grant.id} className="text-sm">
          {grant.tokens.toLocaleString()} · {t(`agent.settings.packages.${grant.source}`)} ·{' '}
          {grant.reference} ·{' '}
          {new Date(grant.expires_at).toLocaleDateString(undefined, { timeZone: 'UTC' })}
        </p>
      ))}
      <form
        className="grid gap-3 md:grid-cols-2"
        onSubmit={(event) => {
          event.preventDefault();
          void onGrant({
            tenant,
            source,
            reference,
            reason,
            expires_at: expires,
            tokens: source === 'paid' ? selected?.tokens : Number(tokens),
            request_id: source === 'paid' ? requestId : null,
            payment_verified: source === 'paid' && verified,
          });
        }}
      >
        <label className="text-sm">
          {t('admin.ai_billing.funding')}
          <select
            className="mt-1 w-full rounded-md border p-2"
            value={source}
            onChange={(event) => changeSource(event.target.value)}
          >
            {['promotion', 'correction', 'paid'].map((value) => (
              <option key={value} value={value}>
                {t(`agent.settings.packages.${value}`)}
              </option>
            ))}
          </select>
        </label>
        {source === 'paid' ? (
          <label className="text-sm">
            {t('admin.ai_billing.package_request')}
            <select
              required
              className="mt-1 w-full rounded-md border p-2"
              value={requestId}
              onChange={(event) => {
                setRequestId(event.target.value);
                setVerified(false);
              }}
            >
              <option value="">{t('admin.ai_billing.choose')}</option>
              {pending.map((request) => (
                <option key={request.id} value={request.id}>
                  {request.tokens.toLocaleString()} · {request.id}
                </option>
              ))}
            </select>
          </label>
        ) : (
          <label className="text-sm">
            {t('agent.settings.tokens')}
            <input
              type="number"
              min="1"
              max="1000000000"
              required
              className="mt-1 w-full rounded-md border p-2"
              value={tokens}
              onChange={(event) => setTokens(event.target.value)}
            />
          </label>
        )}
        <label className="text-sm">
          {t('admin.ai_billing.package_reference')}
          <input
            required
            maxLength={160}
            className="mt-1 w-full rounded-md border p-2"
            value={reference}
            onChange={(event) => {
              setReference(event.target.value);
              setVerified(false);
            }}
          />
        </label>
        <label className="text-sm">
          {t('agent.settings.packages.expires')}
          <input
            type="date"
            required
            className="mt-1 w-full rounded-md border p-2"
            value={expires}
            onChange={(event) => setExpires(event.target.value)}
          />
        </label>
        <label className="text-sm">
          {t('admin.ai_billing.reason')}
          <input
            required
            maxLength={500}
            className="mt-1 w-full rounded-md border p-2"
            value={reason}
            onChange={(event) => setReason(event.target.value)}
          />
        </label>
        {source === 'paid' && (
          <label className="flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              required
              checked={verified}
              onChange={(event) => setVerified(event.target.checked)}
            />
            {t('admin.ai_billing.package_verified')}
          </label>
        )}
        <Button
          type="submit"
          size="sm"
          disabled={busy || (source === 'paid' && (!selected || !verified))}
        >
          {t('admin.ai_billing.package_grant')}
        </Button>
      </form>
    </section>
  );
}
