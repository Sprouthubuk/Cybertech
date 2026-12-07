import type { AstroCookies } from 'astro';

// Which tagged link (utm_source / utm_campaign, or ?ref=) a visitor arrived from. Only stored once they have
// accepted marketing cookies (it's attribution, not essential). First tagged visit wins, kept 30 days.
export const SOURCE_COOKIE = 'ctv_src';

export function readSource(cookies: AstroCookies): { source?: string; campaign?: string } {
  try {
    const v = JSON.parse(decodeURIComponent(cookies.get(SOURCE_COOKIE)?.value ?? ''));
    return { source: typeof v.s === 'string' ? v.s.slice(0, 60) : undefined, campaign: typeof v.c === 'string' ? v.c.slice(0, 80) : undefined };
  } catch { return {}; }
}

export function rememberSource(cookies: AstroCookies, url: URL): void {
  if (cookies.get('ctv_consent')?.value !== 'marketing' || cookies.get(SOURCE_COOKIE)) return;
  const s = url.searchParams.get('utm_source') ?? url.searchParams.get('ref');
  if (!s) return;
  const c = url.searchParams.get('utm_campaign') ?? '';
  cookies.set(SOURCE_COOKIE, encodeURIComponent(JSON.stringify({ s: s.slice(0, 60), c: c.slice(0, 80) })), { path: '/', sameSite: 'lax', secure: import.meta.env.PROD, maxAge: 60 * 60 * 24 * 30 });
}
