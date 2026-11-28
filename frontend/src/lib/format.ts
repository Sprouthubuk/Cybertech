export const money = (pence: number | null | undefined) => '£' + ((pence ?? 0) / 100).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
export const moneyShort = (pence: number) => (pence % 100 === 0 ? '£' + (pence / 100).toLocaleString('en-GB') : money(pence));
export const num = (n: number | null | undefined) => (n ?? 0).toLocaleString('en-GB');

export function parts(iso: string | null | undefined) {
  const ms = Math.max(0, (iso ? new Date(iso).getTime() : Date.now()) - Date.now());
  const s = Math.floor(ms / 1000);
  const p = (n: number) => String(n).padStart(2, '0');
  return [
    { v: p(Math.floor(s / 86400)), l: 'DAYS' },
    { v: p(Math.floor((s % 86400) / 3600)), l: 'HRS' },
    { v: p(Math.floor((s % 3600) / 60)), l: 'MINS' },
    { v: p(s % 60), l: 'SECS' },
  ];
}

export function short(iso: string | null | undefined) {
  const [d, h, m] = parts(iso);
  return `${d.v}d ${h.v}h ${m.v}m`;
}

export const date = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '');
export const dateTime = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '');

export const typeLabel: Record<string, string> = { vault: 'THE VAULT', safe: 'THE SAFE', rapid: 'RAPID EXTRACTION', free: 'LAUNCH SPECIAL' };
export const typeColor: Record<string, string> = { vault: '#00F4C8', safe: '#1E8FFF', rapid: '#F2C94C', free: '#3BF07A' };

export function competitionHref(c: { slug: string }) {
  return `/competitions/${c.slug}`;
}
