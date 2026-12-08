import { readSource } from './source';
import { safeRedirect } from './redirect';
import type { AstroGlobal } from 'astro';
import { api, ApiError, TOKEN_COOKIE } from './api';

/** Handles the login/register POST. Must run in a page's frontmatter (not a component). */
export async function handleAuth(Astro: AstroGlobal, mode: 'login' | 'join') {
  const { request, cookies, redirect, url } = Astro;
  let errors: Record<string, string> = {};
  let values: Record<string, string> = {};
  const next = url.searchParams.get('next');
  const safeNext = safeRedirect(next);

  if (request.method === 'POST') {
    const f = await request.formData();
    values = Object.fromEntries([...f.entries()].map(([k, v]) => [k, String(v)]));
    try {
      const body = mode === 'login'
        ? { email: values.email, password: values.password }
        : { first_name: values.first_name, last_name: values.last_name, username: values.username, email: values.email, password: values.password, date_of_birth: values.date_of_birth, marketing_opt_in: values.marketing_opt_in === 'on', sms_opt_in: values.sms_opt_in === 'on', phone: values.phone || null, agree: values.agree === 'on', ...readSource(cookies) };
      const res = await api(mode === 'login' ? '/auth/login' : '/auth/register', { body });
      if (res.two_factor) {
        // Password was right; the authenticator code comes next (5 minutes).
        cookies.set('ctv_2fa', JSON.stringify({ c: res.challenge, a: url.pathname.startsWith('/admin'), n: safeNext ?? '' }), { path: '/', httpOnly: true, sameSite: 'lax', secure: import.meta.env.PROD, maxAge: 300 });
        return { response: redirect('/two-factor'), errors, values };
      }
      cookies.set(TOKEN_COOKIE, res.token, { path: '/', httpOnly: true, sameSite: 'lax', secure: import.meta.env.PROD, maxAge: 60 * 60 * 24 * 30 });
      if (mode === 'join') {
        // Send new players to whichever free draw is live right now.
        const free = (await api('/competitions?type=free').catch(() => ({ competitions: [] }))).competitions.find((c: any) => !c.block);
        return { response: redirect(free ? `/competitions/${free.slug}?welcome=1` : '/account'), errors, values };
      }
      const dest = url.pathname.startsWith('/admin') ? (res.user.is_admin ? '/admin' : '/') : safeNext ?? '/account';
      return { response: redirect(dest), errors, values };
    } catch (e) {
      if (!(e instanceof ApiError)) console.error('[auth]', e);
      errors = e instanceof ApiError ? { ...e.errors, _: Object.keys(e.errors).length ? '' : e.message } : { _: 'Something went wrong. Please try again.' };
    }
  }
  return { response: null, errors, values };
}
