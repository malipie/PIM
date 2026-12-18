import { Link2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { GatedButton } from '@/components/identity';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast';
import { jsonFetch } from '@/lib/http';

interface Props {
  assetId: string;
  publicUrl: string | null;
  onChanged: () => void;
}

export function AssetPublicLink({ assetId, publicUrl, onChanged }: Props) {
  const { t } = useTranslation();
  const [url, setUrl] = useState(publicUrl);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    setUrl(publicUrl);
  }, [publicUrl]);

  const copy = async () => {
    if (url === null) return;
    try {
      await navigator.clipboard.writeText(url);
      toast.success(t('assets.drawer.url_copied'));
    } catch {
      toast.error(t('assets.public_link.copy_error'));
    }
  };

  const toggle = async () => {
    setSaving(true);
    try {
      const result = await jsonFetch<{ publicUrl: string | null }>(`/api/assets/${assetId}`, {
        method: 'PATCH',
        accept: 'application/json',
        body: { publicEnabled: url === null },
      });
      setUrl(result.publicUrl);
      onChanged();
    } catch {
      toast.error(t('assets.detail.save_error'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-2">
      <h3 className="text-[12px] font-medium text-zinc-600">{t('assets.public_link.title')}</h3>
      {url !== null ? (
        <>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={copy}
            aria-label={t('assets.public_link.copy')}
            className="h-auto w-full justify-start whitespace-normal break-all text-left font-mono text-xs"
          >
            <Link2 className="size-4 shrink-0" aria-hidden />
            <span>{url}</span>
          </Button>
          <p className="text-xs text-muted-foreground">{t('assets.public_link.help')}</p>
        </>
      ) : (
        <p className="text-xs text-muted-foreground">{t('assets.public_link.disabled')}</p>
      )}
      <GatedButton
        anyOf={['asset.write', 'multimedia.add_edit_own', 'multimedia.add_edit_any']}
        variant="outline"
        size="sm"
        disabled={saving}
        onClick={toggle}
      >
        {t(url === null ? 'assets.public_link.enable' : 'assets.public_link.disable')}
      </GatedButton>
    </div>
  );
}
