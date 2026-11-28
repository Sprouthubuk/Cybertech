// Server-side client for the Laravel API. The Sanctum token lives in an httpOnly cookie
// set by Astro, so it is never readable by browser JavaScript.
const BASE = (import.meta.env.API_URL ?? process.env.API_URL ?? 'http://127.0.0.1:8000/api').replace(/\/$/, '');

export const TOKEN_COOKIE = 'ctv_token';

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
    return Object.values(this.errors)[0] ?? this.message;
  }
}

export async function api<T = any>(path: string, opts: { method?: string; token?: string | null; body?: any; form?: FormData } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (opts.token) headers.Authorization = `Bearer ${opts.token}`;
  let body: BodyInit | undefined;
  if (opts.form) body = opts.form;
  else if (opts.body !== undefined) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(opts.body);
  }
  const res = await fetch(BASE + path, { method: opts.method ?? (body ? 'POST' : 'GET'), headers, body });
  const text = await res.text();
  const data = text ? JSON.parse(text) : null;
  if (!res.ok) throw new ApiError(res.status, data);
  return data as T;
}

export const apiBase = BASE;
