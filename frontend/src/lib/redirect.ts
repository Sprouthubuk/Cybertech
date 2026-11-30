/**
 * Only allow redirects to a path on this site. Browsers treat "/\\evil.com" and "//evil.com" as other
 * hosts, so resolve the value and keep it only if it stays on the same origin.
 */
export function safeRedirect(next: string | null | undefined): string | null {
  if (!next || !next.startsWith('/') || /[\\\s]/.test(next.slice(0, 2)) || next.includes('\\')) return null;
  try {
    const base = 'https://ctv.invalid';
    const u = new URL(next, base);
    return u.origin === base ? u.pathname + u.search + u.hash : null;
  } catch {
    return null;
  }
}
