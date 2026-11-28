import { defineMiddleware } from 'astro:middleware';
import { api, TOKEN_COOKIE } from './lib/api';

let settingsCache: { at: number; data: any } | null = null;

export const onRequest = defineMiddleware(async (ctx, next) => {
  const { cookies, locals, url, redirect } = ctx;
  locals.token = cookies.get(TOKEN_COOKIE)?.value ?? null;
  locals.user = null;

  if (!settingsCache || Date.now() - settingsCache.at > 60_000) {
    try {
      settingsCache = { at: Date.now(), data: (await api('/settings')).settings };
    } catch {
      settingsCache = { at: Date.now(), data: settingsCache?.data ?? {} };
    }
  }
  locals.settings = settingsCache.data;

  if (locals.token && !url.pathname.startsWith('/_') && !/\.(webp|png|jpg|svg|ico|css|js|woff2?)$/.test(url.pathname)) {
    try {
      locals.user = (await api('/me', { token: locals.token })).user;
    } catch {
      cookies.delete(TOKEN_COOKIE, { path: '/' });
      locals.token = null;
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
  return next();
});
