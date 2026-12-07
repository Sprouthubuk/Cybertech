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
    cache = { at: Date.now(), data: await api<SiteContent>('/content') };
  } catch {
    return cache?.data ?? { categories: [], faqs: [], banners: [] };
  }
  return cache.data;
}
