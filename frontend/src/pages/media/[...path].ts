import type { APIRoute } from 'astro';
import { apiBase } from '../../lib/api';

// Winner photos and prize images are stored by Laravel; stream them through Astro so the API can stay private.
export const GET: APIRoute = async ({ params }) => {
  const path = params.path ?? '';
  const m = /^((?:winner-photos|prize-images)\/[A-Za-z0-9._-]+)$/.exec(path);
  if (!m) return new Response('Not found', { status: 404 });
  const res = await fetch(`${apiBase}/media/${m[1]}`);
  if (!res.ok) return new Response('Not found', { status: 404 });
  return new Response(res.body, { headers: { 'Content-Type': res.headers.get('Content-Type') ?? 'image/jpeg', 'Cache-Control': 'public, max-age=604800', 'X-Content-Type-Options': 'nosniff' } });
};
