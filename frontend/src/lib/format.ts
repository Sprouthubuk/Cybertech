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

const TZ = 'Europe/London';
export const date = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: TZ }) : '');
/** "Saturday 16 January 2027, 7:30 pm": for times players act on, such as the postal entry deadline. */
export const dateTimeLong = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true, timeZone: TZ }).replace(' at ', ', ') : '');
export const dateTime = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: TZ }) : '');

/** ISO -> value for <input type="datetime-local">, in UK time. */
export function toLocalInput(iso: string | null | undefined) {
  if (!iso) return '';
  const p = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(iso)).map((x) => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}

/** <input type="datetime-local"> value entered in UK time -> ISO (handles GMT/BST). */
export function fromLocalInput(v: string | undefined) {
  if (!v) return null;
  const guess = new Date(v + 'Z');
  const shown = toLocalInput(guess.toISOString());
  const drift = new Date(shown + 'Z').getTime() - guess.getTime();
  return new Date(guess.getTime() - drift).toISOString();
}

export const typeLabel: Record<string, string> = { vault: 'THE VAULT', safe: 'THE SAFE', rapid: 'RAPID EXTRACTION', free: 'LAUNCH SPECIAL' };
export const typeColor: Record<string, string> = { vault: '#00F4C8', safe: '#1E8FFF', rapid: '#F2C94C', free: '#3BF07A' };

export function competitionHref(c: { slug: string }) {
  return `/competitions/${c.slug}`;
}

/** A ticket number for display. Entries with a wrong skill answer are never entered into the draw, so have none. */
export const ticketNo = (n: number | null | undefined) => (n == null ? 'Not entered' : '#' + String(n).padStart(4, '0'));
