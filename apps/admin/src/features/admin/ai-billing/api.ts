import type { AiTokenPackageRequest } from '@/features/agent/api';
import { jsonFetch } from '@/lib/http';

const PATH = '/api/admin/tenants/ai-billing';
const OPTIONS = { contentType: 'application/json', accept: 'application/json' } as const;
export interface BillingReport {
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
    package_requests?: AiTokenPackageRequest[];
    package_grants?: Array<{
      id: string;
      tokens: number;
      source: string;
      reference: string;
      expires_at: string;
    }>;
  }>;
  tariffs: Record<
    string,
    { version: string; input: number; output: number; cache_read: number; cache_creation: number }
  >;
  audit: Record<string, Record<string, string>>;
}

export function getPlatformAiBilling(month: string): Promise<BillingReport> {
  return jsonFetch<BillingReport>(PATH, { ...OPTIONS, query: { month } });
}

export function updatePlatformAiBilling(
  path: string,
  body: Record<string, unknown>,
): Promise<unknown> {
  return jsonFetch(`${PATH}/${path}`, { ...OPTIONS, method: 'POST', body });
}
