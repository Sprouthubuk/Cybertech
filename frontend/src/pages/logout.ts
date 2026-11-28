import type { APIRoute } from 'astro';
import { api, TOKEN_COOKIE } from '../lib/api';

export const POST: APIRoute = async ({ cookies, locals, redirect }) => {
  if (locals.token) await api('/auth/logout', { method: 'POST', token: locals.token }).catch(() => null);
  cookies.delete(TOKEN_COOKIE, { path: '/' });
  return redirect('/');
};
