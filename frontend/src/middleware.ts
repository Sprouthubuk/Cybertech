import { defineMiddleware } from 'astro:middleware';
import { api, requestContext, TOKEN_COOKIE } from './lib/api';

// Times are shown and entered in UK time whatever the server's clock is set to.
process.env.TZ = process.env.TZ || 'Europe/London';

let settingsCache: { at: number; data: any } | null = null;

const SECURITY_HEADERS: Record<string, string> = {
  'X-Frame-Options': 'DENY',
  'X-Content-Type-Options': 'nosniff',
  'Referrer-Policy': 'strict-origin-when-cross-origin',
  'Permissions-Policy': 'camera=(), microphone=(), geolocation=(), payment=()',
};

export const onRequest = defineMiddleware(async (ctx, next) => {
  let ip = '';
  try { ip = ctx.clientAddress; } catch {}
  return requestContext.run({ ip }, async () => {
    const { cookies, locals, url, redirect } = ctx;
    locals.token = cookies.get(TOKEN_COOKIE)?.value ?? null;
    locals.user = null;
    const isAsset = url.pathname.startsWith('/_') || url.pathname.startsWith('/media/') || /\.(webp|png|jpg|svg|ico|css|js|woff2?|txt|xml)$/.test(url.pathname);

    if (!isAsset) {
      if (!settingsCache || Date.now() - settingsCache.at > 60_000) {
        try {
          settingsCache = { at: Date.now(), data: (await api('/settings')).settings };
        } catch {
          settingsCache = { at: Date.now() - 50_000, data: settingsCache?.data ?? {} };
        }
      }
      locals.settings = settingsCache.data;

      if (locals.token) {
        try {
          locals.user = (await api('/me', { token: locals.token })).user;
        } catch (e: any) {
          // Only drop the cookie when the token is actually rejected (not when the API is briefly down).
          if (e?.status === 401) {
            cookies.delete(TOKEN_COOKIE, { path: '/' });
            locals.token = null;
          }
        }
      }

      const p = url.pathname;
      if ((p.startsWith('/account') || p === '/checkout' || p === '/breach' || p.startsWith('/orders')) && !locals.user) {
        return redirect('/login?next=' + encodeURIComponent(p + url.search));
      }
      if (p.startsWith('/admin') && p !== '/admin/login') {
        if (!locals.user) return redirect('/admin/login');
        if (!locals.user.is_admin) return redirect('/');
      }
    } else {
      locals.settings = settingsCache?.data ?? {};
    }

    const res = await next();
    for (const [k, v] of Object.entries(SECURITY_HEADERS)) if (!res.headers.has(k)) res.headers.set(k, v);
    // Preview/staging servers (NOINDEX=true) must never appear in search results.
    if (process.env.NOINDEX === 'true') res.headers.set('X-Robots-Tag', 'noindex, nofollow');
    if (url.pathname.startsWith('/account') || url.pathname.startsWith('/admin') || url.pathname.startsWith('/checkout') || url.pathname.startsWith('/orders')) {
      res.headers.set('Cache-Control', 'no-store');
    }
    return res;
  });
});
