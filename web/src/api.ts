export const SYNC_CLIENT_REV = '6279b67c';

export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';
export type Reason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export interface Counts {
  total: number;
  create: number;
  update: number;
  unchanged: number;
  skip: number;
  conflict: number;
}

export interface PreviewMeta {
  id: string;
  filename: string;
  size: number;
  created_at: string;
  status: 'previewed' | 'applied';
  summary: Counts;
  /** keyed "action:reason" */
  reasons: Record<string, number>;
  rejects_count: number;
}

export interface Problem {
  code: string;
  field: string | null;
  message: string;
}

export interface RowItem {
  line: number;
  action: Action;
  reason: Reason;
  detail: string | null;
  problems: Problem[];
  changes: string[];
  email: string;
  course_code: string;
  role: string;
  status: string;
}

export interface RowsPage {
  rows: RowItem[];
  total: number;
  page: number;
  per_page: number;
}

export interface ApplyResult {
  preview_id: string;
  summary: Counts;
  guard_skipped: number;
}

export interface RowQuery {
  action: Action | '';
  reason: Reason | '';
  q: string;
  page: number;
  perPage: number;
}

export class ApiError extends Error {
  constructor(
    message: string,
    readonly code: string,
    readonly status: number,
  ) {
    super(message);
  }
}

async function request<T>(path: string, init?: RequestInit): Promise<T> {
  let res: Response;
  try {
    res = await fetch(path, init);
  } catch (e) {
    if (e instanceof DOMException && e.name === 'AbortError') {
      throw e;
    }
    throw new ApiError('Cannot reach the server. Check that the API is running, then try again.', 'network', 0);
  }
  if (!res.ok) {
    let code = 'error';
    let message = `The server returned an error (${res.status}).`;
    try {
      const body = (await res.json()) as { error?: { code?: string; message?: string } };
      code = body.error?.code ?? code;
      message = body.error?.message ?? message;
    } catch {
      // The body was not JSON; keep the generic message.
    }
    throw new ApiError(message, code, res.status);
  }
  return (await res.json()) as T;
}

export const api = {
  uploadPreview(file: File): Promise<PreviewMeta> {
    const form = new FormData();
    form.append('file', file);
    return request<PreviewMeta>('/api/previews', { method: 'POST', body: form });
  },

  rows(id: string, query: RowQuery, signal: AbortSignal): Promise<RowsPage> {
    const params = new URLSearchParams({ page: String(query.page), per_page: String(query.perPage) });
    if (query.action !== '') params.set('action', query.action);
    if (query.reason !== '') params.set('reason', query.reason);
    if (query.q.trim() !== '') params.set('q', query.q.trim());
    return request<RowsPage>(`/api/previews/${id}/rows?${params.toString()}`, { signal });
  },

  apply(id: string): Promise<ApplyResult> {
    return request<ApplyResult>(`/api/previews/${id}/apply`, { method: 'POST' });
  },

  rejectsUrl(id: string): string {
    return `/api/previews/${id}/rejects.csv`;
  },
};

export function messageOf(e: unknown): string {
  return e instanceof Error ? e.message : 'Something went wrong. Try again.';
}
