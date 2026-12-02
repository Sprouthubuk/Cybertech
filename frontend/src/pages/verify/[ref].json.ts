import type { APIRoute } from 'astro';
import { apiBase, requestContext } from '../../lib/api';

// The public RaffleLabs Verity verification record for one drop, proxied from the API so the verify page can
// load it from this site (the page's own browser then re-runs every check on it).
export const GET: APIRoute = async ({ params }) => {
  const ref = params.ref ?? '';
  if (!/^[A-Za-z0-9-]{1,60}$/.test(ref)) return new Response('Not found', { status: 404 });
  const ip = requestContext.getStore()?.ip;
  const res = await fetch(`${apiBase}/verity/${encodeURIComponent(ref)}`, { headers: { Accept: 'application/json', ...(ip ? { 'X-Forwarded-For': ip } : {}) } });
  if (!res.ok) return new Response(JSON.stringify({ message: 'Not found' }), { status: res.status === 429 ? 429 : 404, headers: { 'Content-Type': 'application/json' } });
  return new Response(res.body, { headers: { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'public, max-age=30' } });
};
