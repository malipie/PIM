import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { AgentRunSummary } from './api';

export function BulkRunProgress({
  run,
  onFinish,
}: {
  run: AgentRunSummary;
  onFinish?: () => void;
}) {
  const { t } = useTranslation();
  const progress = run.bulk_progress;
  if (!progress) return null;

  const description = t('aicg.bulk.progress', {
    defaultValue: '{{processed}} z {{total}} produktów · {{affected}} propozycji',
    processed: progress.processed,
    total: progress.total,
    affected: progress.affected,
  });

  return (
    <div
      className="space-y-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-sm"
      data-testid="agent-bulk-progress"
    >
      <p className="font-medium">{description}</p>
      <progress
        className="h-2 w-full accent-purple-600"
        value={progress.processed}
        max={Math.max(1, progress.total)}
        aria-label={description}
      />
      {run.status === 'paused_budget' && progress.resume_at && (
        <p className="text-amber-800" data-testid="agent-bulk-resume">
          {t('aicg.bulk.paused_until', {
            defaultValue: 'Wstrzymano. Przewidywane wznowienie: {{date}}.',
            date: new Date(progress.resume_at).toLocaleString(),
          })}
        </p>
      )}
      {onFinish &&
        progress.affected > 0 &&
        (run.status === 'paused_budget' || run.status === 'bulk_running') && (
          <Button size="sm" variant="outline" onClick={onFinish} data-testid="agent-bulk-finish">
            {t('aicg.bulk.finish_partial', { defaultValue: 'Zakończ z gotowymi propozycjami' })}
          </Button>
        )}
    </div>
  );
}
