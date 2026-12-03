import type { APIRoute } from 'astro';
import { apiBase, requestContext } from '../../lib/api';

// Live draw state for the stream screen, proxied from the API (polled every 2 seconds).
export const GET: APIRoute = async ({ params }) => {
  const slug = params.slug ?? '';
  if (!/^[a-z0-9-]{1,120}$/.test(slug)) return new Response('Not found', { status: 404 });
  const ip = requestContext.getStore()?.ip;
  const res = await fetch(`${apiBase}/live/${slug}`, { headers: { Accept: 'application/json', ...(ip ? { 'X-Forwarded-For': ip } : {}) } });
  return new Response(res.body, { status: res.ok ? 200 : res.status === 429 ? 429 : 404, headers: { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' } });
};
