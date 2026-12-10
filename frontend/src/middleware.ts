import { defineMiddleware } from 'astro:middleware';
import { rememberSource } from './lib/source';
import { can, pageAbility } from './lib/adminAccess';
import { api, requestContext, TOKEN_COOKIE } from './lib/api';

// Times are shown and entered in UK time whatever the server's clock is set to.
process.env.TZ = process.env.TZ || 'Europe/London';

const PRELAUNCH_OPEN = ['/launch', '/preview', '/two-factor', '/login', '/forgot-password', '/reset-password', '/competition-terms', '/website-terms', '/closed-account', '/privacy', '/cookies', '/policies', '/contact', '/admin', '/logout', '/robots.txt', '/sitemap.xml', '/404', '/500'];

// Preview link check results, cached briefly so a preview visitor doesn't cost an API call per page.
const previewCache = new Map<string, { ok: boolean; at: number }>();
async function previewOk(token: string | undefined): Promise<boolean> {
  if (!token || token.length !== 40) return false;
  const hit = previewCache.get(token);
  if (hit && Date.now() - hit.at < 60_000) return hit.ok;
  let ok = false;
  try { ok = !!(await api('/preview/check', { body: { token } })).ok; } catch {}
  if (previewCache.size > 200) previewCache.clear();
  previewCache.set(token, { ok, at: Date.now() });
  return ok;
}

let settingsCache: { at: number; data: any } | null = null;

const SECURITY_HEADERS: Record<string, string> = {
  'X-Frame-Options': 'DENY',
  'X-Content-Type-Options': 'nosniff',
  'Referrer-Policy': 'strict-origin-when-cross-origin',
  'Permissions-Policy': 'camera=(), microphone=(), geolocation=(), payment=()',
  // Scripts and styles only from this site (inline allowed for the few small inline handlers).
  // Forms may only post here or hand over to an https page (the Cashflows payment page).
  'Content-Security-Policy': [
    "default-src 'self'",
    // Omnisend (email/SMS): its on-site script, forms and tracking. Only loads after marketing-cookie consent.
    "script-src 'self' 'unsafe-inline' https://omnisnippet1.com https://*.omnisnippet1.com https://*.omnisend.com https://omnisrc.com https://*.omnisrc.com https://*.omnisendlink.com https://*.soundestlink.com",
    "style-src 'self' 'unsafe-inline' https://omnisnippet1.com https://*.omnisend.com https://omnisrc.com https://*.omnisrc.com https://fonts.googleapis.com",
    "img-src 'self' data: https:",
    "font-src 'self' data: https://*.omnisend.com https://omnisrc.com https://*.omnisrc.com https://fonts.gstatic.com",
    "connect-src 'self' https://omnisnippet1.com https://*.omnisnippet1.com https://*.omnisend.com https://omnisrc.com https://*.omnisrc.com https://*.omnisendlink.com https://*.soundestlink.com",
    "frame-src 'none'",
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self' https:",
    "frame-ancestors 'none'",
  ].join('; '),
};

export const onRequest = defineMiddleware(async (ctx, next) => {
  let ip = '';
  try { ip = ctx.clientAddress; } catch {}
  return requestContext.run({ ip }, async () => {
    const { cookies, locals, url, redirect } = ctx;
    locals.token = cookies.get(TOKEN_COOKIE)?.value ?? null;
    if (ctx.request.method === 'GET') rememberSource(cookies, url);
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
        // Staff must turn on two-factor sign-in before anything else.
        if (!locals.user.two_factor_enabled && p !== '/admin/security') return redirect('/admin/security');
        if (p !== '/admin/security' && !can(locals.user, pageAbility(p))) return redirect('/admin?denied=1');
      }
      // Maintenance mode: everyone but staff sees the "back soon" page (admin and sign-in stay reachable).
      if (locals.settings?.maintenance_mode && !locals.user?.is_admin && !['/admin', '/logout', '/maintenance'].some((x) => p === x || p.startsWith(x + '/'))) {
        return ctx.rewrite('/maintenance');
      }
      // Pre-launch mode (admin > Site settings): visitors only see the sign-up page and the policies.
      // Admins still see the whole site so it can be checked before launch.
      if (locals.settings?.prelaunch_mode && !locals.user?.is_admin && !PRELAUNCH_OPEN.some((x) => p === x || p.startsWith(x + '/'))
        && !(await previewOk(cookies.get('ctv_preview')?.value))) {
        return redirect('/launch', 302);
      }
    } else {
      locals.settings = settingsCache?.data ?? {};
    }

    const res = await next();
    for (const [k, v] of Object.entries(SECURITY_HEADERS)) if (!res.headers.has(k)) res.headers.set(k, v);
    // HSTS only over HTTPS (behind Nginx the scheme arrives as X-Forwarded-Proto).
    const proto = ctx.request.headers.get('x-forwarded-proto') ?? url.protocol.replace(':', '');
    if (proto === 'https') res.headers.set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    // Preview/staging servers (NOINDEX=true) must never appear in search results.
    if (process.env.NOINDEX === 'true') res.headers.set('X-Robots-Tag', 'noindex, nofollow');
    if (url.pathname.startsWith('/account') || url.pathname.startsWith('/admin') || url.pathname.startsWith('/checkout') || url.pathname.startsWith('/orders')) {
      res.headers.set('Cache-Control', 'no-store');
    }
    return res;
  });
});
