import type { APIRoute } from 'astro';
export const GET: APIRoute = ({ url }) => new Response(`User-agent: *\nDisallow: /account\nDisallow: /admin\nDisallow: /checkout\nDisallow: /orders\nDisallow: /breach\nSitemap: ${url.origin}/sitemap.xml\n`, { headers: { 'Content-Type': 'text/plain' } });
