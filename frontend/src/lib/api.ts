import { AsyncLocalStorage } from 'node:async_hooks';

// Server-side client for the Laravel API. The Sanctum token lives in an httpOnly cookie
// set by Astro, so it is never readable by browser JavaScript.
// Read at runtime (process.env) so the same build can point at any API.
const BASE = (process.env.API_URL ?? import.meta.env.API_URL ?? 'http://127.0.0.1:8000/api').replace(/\/$/, '');

export const TOKEN_COOKIE = 'ctv_token';

/** Per-request context (the player's IP) so Laravel can rate-limit per player, not per site. */
export const requestContext = new AsyncLocalStorage<{ ip: string }>();

export class ApiError extends Error {
  constructor(public status: number, public data: any) {
    super(data?.message ?? `API error ${status}`);
  }
  /** Flattened validation messages, keyed by field. */
  get errors(): Record<string, string> {
    const out: Record<string, string> = {};
    for (const [k, v] of Object.entries(this.data?.errors ?? {})) out[k] = Array.isArray(v) ? String(v[0]) : String(v);
    return out;
  }
  get first(): string {
    if (this.status === 429) return 'Too many attempts. Please wait a minute and try again.';
    if (this.status >= 500) return 'Something went wrong on our side. Please try again.';
    if (this.status === 404) return 'We couldn\'t find that. It may have been removed.';
    if (this.status === 403) return 'You don\'t have access to that.';
    if (this.status === 401) return 'Please log in again.';
    return Object.values(this.errors)[0] ?? (this.message || 'Something went wrong. Please try again.');
  }
}

export async function api<T = any>(path: string, opts: { method?: string; token?: string | null; body?: any; form?: FormData } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (opts.token) headers.Authorization = `Bearer ${opts.token}`;
  const ip = requestContext.getStore()?.ip;
  if (ip) headers['X-Forwarded-For'] = ip;
  let body: BodyInit | undefined;
  if (opts.form) body = opts.form;
  else if (opts.body !== undefined) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(opts.body);
  }
  const res = await fetch(BASE + path, { method: opts.method ?? (body ? 'POST' : 'GET'), headers, body, signal: AbortSignal.timeout(20_000) });
  const text = await res.text();
  let data: any = null;
  try {
    data = text ? JSON.parse(text) : null;
  } catch {
    data = { message: `Unexpected response from API (${res.status})` };
  }
  if (!res.ok) throw new ApiError(res.status, data);
  return data as T;
}

export const apiBase = BASE;
/** Origin of the API without the /api suffix (for streaming files). */
export const apiOrigin = BASE.replace(/\/api$/, '');
