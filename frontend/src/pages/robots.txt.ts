import type { APIRoute } from 'astro';

// NOINDEX=true (preview/staging) blocks all crawling; the live site only hides private areas.
export const GET: APIRoute = ({ url }) => {
  const body = process.env.NOINDEX === 'true'
    ? 'User-agent: *\nDisallow: /\n'
    : `User-agent: *\nDisallow: /account\nDisallow: /admin\nDisallow: /checkout\nDisallow: /orders\nDisallow: /breach\nSitemap: ${url.origin}/sitemap.xml\n`;
  return new Response(body, { headers: { 'Content-Type': 'text/plain' } });
};
