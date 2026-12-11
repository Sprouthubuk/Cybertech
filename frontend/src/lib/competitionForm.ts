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
  // Prize gallery: keep the existing photos (reordered, minus any marked Remove), then add new uploads and addresses.
  const kept: { url: string; pos: number; i: number }[] = [];
  for (const [k, v] of raw.entries()) {
    const m = /^gallery_url_(\d+)$/.exec(k);
    if (!m || typeof v !== 'string' || raw.get(`gallery_remove_${m[1]}`)) continue;
    const pos = Number(raw.get(`gallery_pos_${m[1]}`));
    kept.push({ url: v, pos: Number.isFinite(pos) && pos > 0 ? pos : 999, i: Number(m[1]) });
  }
  // A photo given a new number goes in front of the one already there (e.g. set the 5th to 1 to make it first).
  const moved = (g: { pos: number; i: number }) => (g.pos !== g.i + 1 ? 0 : 1);
  const urls = kept.sort((a, b) => a.pos - b.pos || moved(a) - moved(b) || a.i - b.i).map((g) => g.url);
  for (const file of raw.getAll('gallery_files')) {
    if (!(file instanceof File) || file.size === 0) continue;
    if (urls.length >= MAX_GALLERY) throw new Error(`A drop can have up to ${MAX_GALLERY} gallery photos. Remove some first.`);
    const form = new FormData();
    form.append('image', file, file.name);
    urls.push((await api<{ url: string }>('/admin/uploads', { token, form })).url);
  }
  for (const line of String(raw.get('gallery_add') ?? '').split('\n')) if (line.trim() && urls.length < MAX_GALLERY) urls.push(line.trim());
  f.gallery = [...new Set(urls)].join('\n');
  return f;
}

export const MAX_GALLERY = 12;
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
    cash_alternative_pence: toPence(f.cash_alternative), prize_cost_pence: toPence(f.prize_cost), category_id: toInt(f.category_id), instant_win_range: toInt(f.instant_win_range), sort: toInt(f.sort) ?? 0,
    opens_at: toIso(f.opens_at), closes_at: toIso(f.closes_at), draw_at: toIso(f.draw_at), postal_cutoff_at: toIso(f.postal_cutoff_at),
    early_access_hours: toInt(f.early_access_hours) ?? 0, draw_method: f.draw_method || 'Live stream', stream_url: f.stream_url || null,
    gold_only: f.gold_only === 'on', featured: f.featured === 'on',
    skill_question: f.skill_question, skill_options: options, skill_answer: Math.min(toInt(f.skill_answer) ?? 0, Math.max(0, options.length - 1)),
  };
}
