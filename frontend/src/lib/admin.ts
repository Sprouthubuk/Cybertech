import type { AstroGlobal } from 'astro';
import { api, ApiError } from './api';

/** Run an admin form action and return { error, ok } for the page to display. */
export async function adminAction(Astro: AstroGlobal, fn: (f: Record<string, string>, raw: FormData) => Promise<string | Response | void>) {
  if (Astro.request.method !== 'POST') return { error: null as string | null, ok: Astro.url.searchParams.get('ok') };
  const raw = await Astro.request.formData();
  const f = Object.fromEntries([...raw.entries()].map(([k, v]) => [k, String(v)]));
  try {
    const res = await fn(f, raw);
    if (res instanceof Response) return { response: res, error: null, ok: null };
    return { error: null, ok: res ?? 'Saved' };
  } catch (e) {
    return { error: e instanceof ApiError ? e.first : (e as Error).message, ok: null };
  }
}

export const adminApi = (Astro: AstroGlobal) => <T = any>(path: string, opts: { method?: string; body?: any } = {}) =>
  api<T>('/admin' + path, { ...opts, token: Astro.locals.token });
