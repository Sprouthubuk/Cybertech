import type { APIRoute } from 'astro';
import { apiBase } from '../../lib/api';

// Admin-only (the middleware checks /admin/*): download the pre-launch list as CSV.
export const GET: APIRoute = async ({ locals }) => {
  const res = await fetch(`${apiBase}/admin/waitlist/export`, { headers: { Accept: 'text/csv', Authorization: `Bearer ${locals.token}` } });
  if (!res.ok) return new Response('Not available', { status: res.status === 403 ? 403 : 404 });
  return new Response(res.body, {
    headers: {
      'Content-Type': 'text/csv; charset=utf-8',
      'Content-Disposition': res.headers.get('Content-Disposition') ?? 'attachment; filename="pre-launch-signups.csv"',
      'Cache-Control': 'no-store',
    },
  });
};
