import type { APIRoute } from 'astro';
import { apiBase } from '../../../lib/api';

// Public entry list for a completed draw (index, ticket number), proxied from the API.
export const GET: APIRoute = async ({ params }) => {
  const slug = params.slug ?? '';
  if (!/^[a-z0-9-]+$/i.test(slug)) return new Response('Not found', { status: 404 });
  const res = await fetch(`${apiBase}/results/${encodeURIComponent(slug)}/entries`, { headers: { Accept: 'text/csv' } });
  if (!res.ok) return new Response('Not found', { status: 404 });
  return new Response(res.body, {
    headers: {
      'Content-Type': 'text/csv; charset=utf-8',
      'Content-Disposition': res.headers.get('Content-Disposition') ?? `attachment; filename="${slug}-entries.csv"`,
      'Cache-Control': 'public, max-age=300',
    },
  });
};
