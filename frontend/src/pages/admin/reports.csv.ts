import type { APIRoute } from 'astro';
import { apiBase } from '../../lib/api';

// Admin-only (the middleware checks /admin/*): download one table of a report as CSV.
export const GET: APIRoute = async ({ locals, url }) => {
  const q = url.searchParams;
  const type = (q.get('type') ?? '').replace(/[^a-z]/g, '');
  const table = (q.get('table') ?? '').replace(/[^a-z_]/g, '');
  const params = new URLSearchParams({ from: q.get('from') ?? '', to: q.get('to') ?? '' });
  const res = await fetch(`${apiBase}/admin/reports/${type}/export/${table}?${params}`, { headers: { Accept: 'text/csv', Authorization: `Bearer ${locals.token}` } });
  if (!res.ok) return new Response('Not available', { status: res.status === 403 ? 403 : 404 });
  return new Response(res.body, { headers: { 'Content-Type': 'text/csv; charset=utf-8', 'Content-Disposition': res.headers.get('Content-Disposition') ?? 'attachment; filename="report.csv"', 'Cache-Control': 'no-store' } });
};
