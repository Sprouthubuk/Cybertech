import { money, num, date, dateTime } from './format';

// Formats used by the admin reports (see ReportService on the API).
export function fmt(v: unknown, format: string): string {
  if (v === null || v === undefined || v === '') return '–';
  switch (format) {
    case 'money': return money(Number(v));
    case 'int': return num(Number(v));
    case 'num': return Number(v).toLocaleString('en-GB', { maximumFractionDigits: 1 });
    case 'pct': return `${Number(v).toLocaleString('en-GB', { maximumFractionDigits: 1 })}%`;
    case 'date': return date(String(v));
    case 'datetime': return dateTime(String(v));
    default: return String(v);
  }
}

/** Change vs the previous period: text plus whether it's good, bad or neither. */
export function delta(value: number | null, prev: number | null, format: string, better: string): { text: string; tone: '' | 'ok' | 'bad' } | null {
  if (value === null || prev === null || value === undefined || prev === undefined) return null;
  const diff = Number(value) - Number(prev);
  if (diff === 0) return { text: 'No change', tone: '' };
  const arrow = diff > 0 ? '▲' : '▼';
  const rel = format === 'pct' ? `${Math.abs(diff).toLocaleString('en-GB', { maximumFractionDigits: 1 })} pts`
    : Number(prev) === 0 ? 'new' : `${Math.abs(Math.round((diff / Number(prev)) * 100))}%`;
  const good = better === 'up' ? diff > 0 : better === 'down' ? diff < 0 : null;
  return { text: `${arrow} ${rel}`, tone: good === null ? '' : good ? 'ok' : 'bad' };
}
