import { useTranslation } from 'react-i18next';
import type { BillingReport } from './api';

export function PlatformBillingAudit({ audit }: Pick<BillingReport, 'audit'>) {
  const { t } = useTranslation();
  return (
    <details className="rounded-xl border bg-white p-4">
      <summary className="cursor-pointer font-semibold">
        {t('admin.ai_billing.audit', { defaultValue: 'Historia zmian i alerty platformy' })}
      </summary>
      <ul className="mt-3 max-h-80 space-y-2 overflow-auto text-sm">
        {Object.entries(audit).map(([id, row]) => (
          <li key={id} className="border-b pb-2">
            <strong>{row.action}</strong> · {row.tenant ?? row.model ?? ''}
            <p className="break-all text-xs text-zinc-600">
              {row.actor} · {row.details} {row.reason}
            </p>
          </li>
        ))}
      </ul>
    </details>
  );
}
