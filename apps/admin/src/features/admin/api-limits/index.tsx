import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { jsonFetch } from '@/lib/http';

const PATH = '/api/admin/tenants/api-limits';
const fields = ['tenant', 'user', 'machine', 'expensive'] as const;
type LimitField = (typeof fields)[number];
interface TenantLimit {
  code: string;
  name: string;
  plan: string;
  limits: Record<LimitField, number>;
  overrides: Record<LimitField, number | null>;
}

export function AdminApiLimitsPage() {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const query = useQuery({
    queryKey: ['platform-api-limits'],
    queryFn: () => jsonFetch<{ tenants: TenantLimit[] }>(PATH),
  });
  const [selected, setSelected] = useState('');
  const [values, setValues] = useState<Partial<Record<LimitField, string>>>({});
  const save = useMutation({
    mutationFn: () =>
      jsonFetch(`${PATH}/policy`, {
        method: 'POST',
        body: {
          tenant_code: selected,
          ...Object.fromEntries(
            fields.map((field) => [field, values[field] ? Number(values[field]) : null]),
          ),
        },
      }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['platform-api-limits'] });
    },
  });
  const row = query.data?.tenants.find((tenant) => tenant.code === selected);
  return (
    <div className="space-y-5">
      <Link to="/admin/tenants" className="text-sm text-muted-foreground">
        {t('admin.ai_billing.back')}
      </Link>
      <h1 className="text-xl font-semibold">{t('admin.api_limits.title')}</h1>
      {query.isLoading && <p role="status">{t('app.loading')}</p>}
      {query.isError && <p role="alert">{t('admin.api_limits.unavailable')}</p>}
      {query.data && (
        <section className="space-y-4 rounded-lg border p-4">
          <label className="block text-sm">
            {t('admin.api_limits.choose')}
            <select
              className="mt-1 block w-full rounded-md border p-2"
              value={selected}
              onChange={(event) => {
                setSelected(event.target.value);
                const chosen = query.data?.tenants.find(
                  (tenant) => tenant.code === event.target.value,
                );
                setValues(
                  Object.fromEntries(
                    fields.map((field) => [field, chosen?.overrides[field]?.toString() ?? '']),
                  ),
                );
                save.reset();
              }}
            >
              <option value="">—</option>
              {query.data.tenants.map((tenant) => (
                <option key={tenant.code} value={tenant.code}>
                  {tenant.name} · {tenant.plan}
                </option>
              ))}
            </select>
          </label>
          {row && (
            <form
              className="space-y-4"
              onSubmit={(event) => {
                event.preventDefault();
                save.mutate();
              }}
            >
              <p className="text-sm text-muted-foreground">{t('admin.api_limits.inherit')}</p>
              <div className="grid gap-3 md:grid-cols-2">
                {fields.map((field) => (
                  <label key={field} className="block text-sm">
                    {t(`admin.api_limits.${field}`)}
                    <span className="ml-2 text-muted-foreground">
                      {row.limits[field].toLocaleString()}/h
                    </span>
                    <Input
                      className="mt-1"
                      type="number"
                      min={1}
                      max={300000}
                      step={1}
                      value={values[field] ?? ''}
                      onChange={(event) =>
                        setValues((old) => ({ ...old, [field]: event.target.value }))
                      }
                    />
                  </label>
                ))}
              </div>
              <Button type="submit" disabled={save.isPending}>
                {t('app.save')}
              </Button>
              {save.isError && <p role="alert">{t('admin.api_limits.unavailable')}</p>}
              {save.isSuccess && <p role="status">{t('admin.ai_billing.saved')}</p>}
            </form>
          )}
        </section>
      )}
    </div>
  );
}
