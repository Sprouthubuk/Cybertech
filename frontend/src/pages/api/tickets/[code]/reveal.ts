import type { APIRoute } from 'astro';
import { api, ApiError } from '../../../../lib/api';

// Browser → Astro → Laravel. The Sanctum token never reaches client JavaScript.
export const POST: APIRoute = async ({ params, locals }) => {
  if (!locals.token) return new Response(JSON.stringify({ message: 'Please log in.' }), { status: 401 });
  try {
    const res = await api(`/tickets/${encodeURIComponent(params.code!)}/reveal`, { method: 'POST', token: locals.token });
    return new Response(JSON.stringify(res), { headers: { 'Content-Type': 'application/json' } });
  } catch (e) {
    const status = e instanceof ApiError ? e.status : 500;
    return new Response(JSON.stringify({ message: 'Could not decrypt that keycard.' }), { status });
  }
};
