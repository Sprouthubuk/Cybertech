import type { APIRoute } from 'astro';
import { apiBase } from '../../../../lib/api';

// Admin-only view of a winner's ID document (stored privately by Laravel). Middleware enforces admin.
export const GET: APIRoute = async ({ params, locals }) => {
  if (!locals.user?.is_admin) return new Response('Forbidden', { status: 403 });
  const res = await fetch(`${apiBase}/admin/claims/${encodeURIComponent(params.id!)}/id-document`, { headers: { Authorization: `Bearer ${locals.token}` } });
  if (!res.ok) return new Response('Not found', { status: 404 });
  return new Response(res.body, { headers: { 'Content-Type': res.headers.get('Content-Type') ?? 'application/octet-stream', 'Cache-Control': 'no-store', 'Content-Disposition': 'inline', 'X-Content-Type-Options': 'nosniff', 'Content-Security-Policy': "sandbox; default-src 'none'; img-src 'self' data:; object-src 'self'" } });
};
