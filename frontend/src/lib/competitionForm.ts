import { fromLocalInput } from './format';
import { api } from './api';

/** If the admin picked an image file, upload it and use its address as the main image. */
export async function uploadImageIfAny(raw: FormData, token: string | null, f: Record<string, string>) {
  const file = raw.get('image_file');
  if (file instanceof File && file.size > 0) {
    const form = new FormData();
    form.append('image', file, file.name);
    const res = await api<{ url: string }>('/admin/uploads', { token, form });
    f.image_url = res.url;
  }
  return f;
}
// Turns the admin competition form into the API payload.
const toPence = (v: string | undefined) => (v === undefined || v === '' ? null : Math.round(Number(v) * 100));
const toInt = (v: string | undefined) => (v === undefined || v === '' ? null : Number(v));
const toIso = (v: string | undefined) => fromLocalInput(v);

export function competitionPayload(f: Record<string, string>) {
  const bundles = [0, 1, 2]
    .map((i) => ({ qty: toInt(f[`bundle_qty_${i}`]), price_pence: toPence(f[`bundle_price_${i}`]) }))
    .filter((b) => b.qty && b.price_pence !== null);
  const options = [0, 1, 2, 3].map((i) => (f[`option_${i}`] ?? '').trim()).filter(Boolean);
  return {
    type: f.type, status: f.status, slug: f.slug || null, title: f.title, subtitle: f.subtitle || null, description: f.description || null,
    prize_name: f.prize_name || null,
    image_url: f.image_url || null,
    gallery: (f.gallery ?? '').split('\n').map((s) => s.trim()).filter(Boolean),
    specs: (f.specs ?? '').split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const [k, ...v] = l.split(':'); return { k: k.trim().toUpperCase(), v: v.join(':').trim() }; }),
    price_pence: toPence(f.price) ?? 0, max_tickets: toInt(f.max_tickets), max_per_user: toInt(f.max_per_user), bundles,
    cash_alternative_pence: toPence(f.cash_alternative), instant_win_range: toInt(f.instant_win_range), sort: toInt(f.sort) ?? 0,
    opens_at: toIso(f.opens_at), closes_at: toIso(f.closes_at), draw_at: toIso(f.draw_at),
    early_access_hours: toInt(f.early_access_hours) ?? 0, draw_method: f.draw_method || 'Live stream', stream_url: f.stream_url || null,
    gold_only: f.gold_only === 'on', featured: f.featured === 'on',
    skill_question: f.skill_question, skill_options: options, skill_answer: Math.min(toInt(f.skill_answer) ?? 0, Math.max(0, options.length - 1)),
  };
}
