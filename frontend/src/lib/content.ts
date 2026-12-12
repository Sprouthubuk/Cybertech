import { api } from './api';

export interface SiteContent {
  categories: { id: number; name: string; slug: string; live_count: number }[];
  faqs: { id: number; question: string; answer: string }[];
  banners: { id: number; title: string; subtitle: string | null; image_url: string | null; link_url: string | null; button_text: string | null }[];
}

// Categories, FAQs and banners change rarely: keep a copy for 60 seconds per server process.
let cache: { at: number; data: SiteContent } | null = null;
export async function siteContent(): Promise<SiteContent> {
  if (cache && Date.now() - cache.at < 60_000) return cache.data;
  try {
    const d = await api<SiteContent>('/content');
    // Never trust the shape: a list that isn't a list would break every page that maps over it.
    const list = <T,>(v: unknown): T[] => (Array.isArray(v) ? (v as T[]) : []);
    cache = { at: Date.now(), data: { categories: list(d?.categories), faqs: list(d?.faqs), banners: list(d?.banners) } };
  } catch {
    return cache?.data ?? { categories: [], faqs: [], banners: [] };
  }
  return cache.data;
}
