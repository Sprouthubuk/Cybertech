import type { APIRoute } from 'astro';
import { api } from '../lib/api';

export const GET: APIRoute = async ({ url, locals }) => {
  if ((locals as any).settings?.prelaunch_mode) {
    const only = ['/launch', '/competition-terms', '/website-terms', '/privacy', '/cookies'].map((p) => `<url><loc>${url.origin}${p}</loc></url>`).join('');
    return new Response(`<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">${only}</urlset>`, { headers: { 'Content-Type': 'application/xml' } });
  }
  const statics = ['/', '/competitions', '/results', '/winners', '/how-it-works', '/tiers', '/community', '/contact', '/competition-terms', '/website-terms', '/privacy', '/cookies', '/policies/postal-entry', '/policies/responsible-play', '/policies/complaints'];
  let comps: string[] = [];
  try { comps = (await api('/competitions')).competitions.map((c: any) => `/competitions/${c.slug}`); } catch {}
  const body = [...statics, ...comps].map((p) => `<url><loc>${url.origin}${p}</loc></url>`).join('');
  return new Response(`<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">${body}</urlset>`, { headers: { 'Content-Type': 'application/xml' } });
};
