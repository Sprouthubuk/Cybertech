// @ts-check
import { defineConfig } from 'astro/config';
import node from '@astrojs/node';
import { loadEnv } from 'vite';

// Hostnames this site answers on. Astro only trusts the Host / X-Forwarded-Host header for these;
// anything else is treated as "localhost", which would make the origin check reject every form
// POST from the real domain. Set SITE_URL (and optionally EXTRA_HOSTS, comma separated) before building.
const env = loadEnv(process.env.NODE_ENV ?? 'production', process.cwd(), '');
const site = new URL(env.SITE_URL || 'http://localhost:4321');
const hosts = new Set([site.hostname, ...(env.EXTRA_HOSTS || '').split(',').map((h) => h.trim()).filter(Boolean)]);
if (!site.hostname.startsWith('www.') && site.hostname.includes('.')) hosts.add(`www.${site.hostname}`);
if (site.hostname === 'localhost') hosts.add('127.0.0.1');

// Server-rendered: every page reads live data from the Laravel API.
export default defineConfig({
  site: site.origin,
  output: 'server',
  adapter: node({ mode: 'standalone' }),
  security: {
    checkOrigin: true,
    allowedDomains: [...hosts].map((hostname) => ({ hostname })),
  },
  server: { port: 4321, host: true },
});
