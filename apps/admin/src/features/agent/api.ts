import { jsonFetch } from '@/lib/http';

/**
 * AGENT-P6-01 (#1974) — typed client for the public agent API (P4-01).
 * The admin uses exactly the endpoints integrators use (ADR-0020).
 */

export type AgentRunStatus =
  | 'planning'
  | 'bulk_running'
  | 'paused_budget'
  | 'awaiting_input'
  | 'awaiting_approval'
  | 'committing'
  | 'done'
  | 'rejected'
  | 'cancelled'
  | 'error'
  | 'rolled_back';

export interface AgentRunSummary {
  id: string;
  status: AgentRunStatus;
  surface: 'chat' | 'cmdk' | 'proactive' | 'dashboard';
  intent: string;
  model: string | null;
  pending_change_batch_id: string | null;
  affected_count: number | null;
  bulk_progress?: {
    total: number;
    processed: number;
    affected: number;
    resume_at: string | null;
  } | null;
  bulk_operation_id: string | null;
  tokens_input: number;
  tokens_output: number;
  cache_read_tokens: number;
  cache_creation_tokens: number;
  llm_calls: number;
  llm_duration_ms: number;
  llm_ttft_ms: number;
  queue_delay_ms: number | null;
  billing_tokens: number;
  approved_by: string | null;
  approved_at: string | null;
  started_at: string;
  completed_at: string | null;
}

export interface AgentMessageBlock {
  type?: string;
  text?: string;
  name?: string;
  [key: string]: unknown;
}

export interface AgentMessageDto {
  id: string;
  role: 'user' | 'assistant' | 'tool';
  content: AgentMessageBlock[];
  created_at: string;
}

export interface AgentToolCallDto {
  id: string;
  tool: string;
  kind: string;
  arguments: Record<string, unknown>;
  result_summary: Record<string, unknown> | null;
  duration_ms: number | null;
  created_at: string;
}

export interface AgentRunDetail extends AgentRunSummary {
  context: Record<string, unknown>;
  error_message: string | null;
  messages: AgentMessageDto[];
  tool_calls: AgentToolCallDto[];
}

const JSON_OPTS = { contentType: 'application/json', accept: 'application/json' } as const;

export function startAgentRun(
  intent: string,
  surface: 'chat' | 'cmdk' | 'dashboard',
  context: Record<string, unknown> = {},
): Promise<AgentRunSummary> {
  return jsonFetch<AgentRunSummary>('/api/agent/runs', {
    ...JSON_OPTS,
    method: 'POST',
    body: { intent, surface, context },
  });
}

export interface ContentCostEstimate {
  product_count: number;
  input_tokens_per_product: number;
  output_tokens_per_product: number;
  est_input_tokens: number;
  est_output_tokens: number;
  est_billing_tokens: number;
  available_billing_tokens: number | null;
  model: string;
}

export interface BulkGenerateContentResult {
  run_id: string;
  pending_change_batch_id: string;
  product_count: number;
  estimate: ContentCostEstimate;
}

export type BulkContentMode = 'descriptions' | 'seo';

/**
 * AICG-P6-03 (#2346) — the deterministic pre-flight estimate for a bulk
 * content run, so the modal shows estimated billing tokens before spending.
 */
export function previewContentCost(
  productCount: number,
  mode: BulkContentMode,
  recipeId?: string,
  locale?: string,
): Promise<ContentCostEstimate> {
  return jsonFetch<ContentCostEstimate>('/api/agent/content/cost-preview', {
    ...JSON_OPTS,
    method: 'POST',
    body: {
      product_count: productCount,
      mode,
      ...(recipeId ? { recipe_id: recipeId } : {}),
      ...(locale ? { locale } : {}),
    },
  });
}

/**
 * AICG-P6-03 (#2346) — the dedicated bulk path: one run whose write tool
 * runs per product in a memory-bounded worker batch (no 10-tool-call cap).
 */
export function bulkGenerateContent(input: {
  objectTypeCode: string;
  mode: BulkContentMode;
  selectedIds: string[];
  recipeId?: string;
  locale?: string;
}): Promise<BulkGenerateContentResult> {
  return jsonFetch<BulkGenerateContentResult>('/api/agent/content/bulk-generate', {
    ...JSON_OPTS,
    method: 'POST',
    body: {
      object_type_code: input.objectTypeCode,
      mode: input.mode,
      selected_ids: input.selectedIds,
      ...(input.recipeId ? { recipe_id: input.recipeId } : {}),
      ...(input.locale ? { locale: input.locale } : {}),
    },
  });
}

export function getAgentRun(id: string): Promise<AgentRunDetail> {
  return jsonFetch<AgentRunDetail>(`/api/agent/runs/${id}`, JSON_OPTS);
}

export function listAgentRuns(
  page = 1,
  perPage = 20,
): Promise<{ items: AgentRunSummary[]; page: number; per_page: number }> {
  return jsonFetch(`/api/agent/runs`, { ...JSON_OPTS, query: { page, per_page: perPage } });
}

export function listPendingAgentRuns(
  page = 1,
  perPage = 100,
): Promise<{ items: AgentRunSummary[]; total: number; page: number; per_page: number }> {
  return jsonFetch('/api/agent/inbox', {
    ...JSON_OPTS,
    query: { page, per_page: perPage },
  });
}

export function sendAgentMessage(id: string, message: string): Promise<AgentRunSummary> {
  return jsonFetch<AgentRunSummary>(`/api/agent/runs/${id}/messages`, {
    ...JSON_OPTS,
    method: 'POST',
    body: { message },
  });
}

export function approveAgentRun(id: string): Promise<AgentRunSummary> {
  return jsonFetch<AgentRunSummary>(`/api/agent/runs/${id}/approve`, {
    ...JSON_OPTS,
    method: 'POST',
    body: {},
  });
}

export function rejectAgentRun(id: string): Promise<AgentRunSummary> {
  return jsonFetch<AgentRunSummary>(`/api/agent/runs/${id}/reject`, {
    ...JSON_OPTS,
    method: 'POST',
    body: {},
  });
}

export function rollbackAgentRun(id: string): Promise<AgentRunSummary> {
  return jsonFetch<AgentRunSummary>(`/api/agent/runs/${id}/rollback`, {
    ...JSON_OPTS,
    method: 'POST',
    body: {},
  });
}

export function cancelAgentRun(id: string): Promise<AgentRunSummary> {
  return jsonFetch<AgentRunSummary>(`/api/agent/runs/${id}/cancel`, {
    ...JSON_OPTS,
    method: 'POST',
    body: {},
  });
}

export function finishAgentBulkRun(id: string): Promise<AgentRunSummary> {
  return jsonFetch<AgentRunSummary>(`/api/agent/runs/${id}/finish-bulk`, {
    ...JSON_OPTS,
    method: 'POST',
    body: {},
  });
}

export interface AgentPlanRow {
  id: string;
  change_type: 'value' | 'schema' | 'category' | 'object' | 'status';
  status: string;
  target_object_id: string | null;
  target_object_code: string | null;
  target_object_name: string | null;
  attribute_code: string | null;
  scope_locale: string | null;
  scope_channel: string | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  meta: Record<string, unknown> | null;
  provenance: string;
}

export function getAgentPlan(
  id: string,
  page = 1,
  perPage = 50,
): Promise<{ items: AgentPlanRow[]; total: number; page: number; per_page: number }> {
  return jsonFetch(`/api/agent/runs/${id}/plan`, {
    ...JSON_OPTS,
    query: { page, per_page: perPage },
  });
}

/** Statuses in which the loop is still working server-side (poll). */
export interface AiTokenWindow {
  limit_tokens: number | null;
  consumed_tokens: number;
  reserved_tokens: number;
  remaining_tokens: number | null;
  renews_at: string | null;
  alert_threshold: number;
  percent: number | null;
}

export interface AiTokenPackage {
  id: string;
  source: 'paid' | 'promotion' | 'correction';
  tokens: number;
  expires_at: string;
  expired?: boolean;
  consumed_tokens: number;
  reserved_tokens: number;
  remaining_tokens: number;
}

export interface AiTokenPackageRequest {
  id: string;
  tokens: number;
  status: 'requested' | 'confirmed' | 'cancelled';
  created_at: string;
}

export interface AgentCostReport {
  funding: 'cloud' | 'byok';
  funding_available?: boolean | null;
  plan: 'starter' | 'pro' | 'enterprise';
  windows: Record<'month' | 'day' | 'week', AiTokenWindow>;
  packages?: AiTokenPackage[];
  package_requests?: AiTokenPackageRequest[];
  per_user: Array<{
    user_id: string | null;
    user_email: string | null;
    funding: string;
    calls: number;
    billing_tokens: number;
  }>;
  per_operation: Array<{
    operation: string;
    funding: string;
    calls: number;
    billing_tokens: number;
  }>;
  history: Array<{
    id: string;
    user_id: string | null;
    user_email: string | null;
    operation: string;
    funding: string;
    model: string;
    recorded_at: string;
    billing_tokens: number;
  }>;
}

export function getAgentCost(): Promise<AgentCostReport> {
  return jsonFetch<AgentCostReport>('/api/agent/cost', JSON_OPTS);
}

/**
 * #2246 — agent capability discovery: quick-action chips derived from
 * the backend tool registry (RBAC-filtered per user), plus availability
 * for graceful degradation. A tool that implements
 * ProvidesQuickActionInterface shows up here with zero UI wiring.
 */
export interface AgentQuickActionDto {
  id: string;
  label: { pl: string; en: string };
  prompt: { pl: string; en: string };
}

export interface AgentCapabilities {
  enabled: boolean;
  reason: 'feature_disabled' | 'missing_byok_key' | 'cloud_unavailable' | 'no_permission' | null;
  actions: AgentQuickActionDto[];
}

export function getAgentCapabilities(): Promise<AgentCapabilities> {
  return jsonFetch<AgentCapabilities>('/api/agent/capabilities', JSON_OPTS);
}

export function isRunBusy(status: AgentRunStatus): boolean {
  return status === 'planning' || status === 'bulk_running' || status === 'committing';
}

export function isRunTerminal(status: AgentRunStatus): boolean {
  return (
    status === 'done' ||
    status === 'rejected' ||
    status === 'cancelled' ||
    status === 'error' ||
    status === 'rolled_back'
  );
}
