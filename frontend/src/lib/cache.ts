import { api } from './api';

// Tiny in-memory cache for data shown on every page (the live ticker).
let breaches: { at: number; data: any[] } | null = null;

export async function getBreaches(): Promise<{ winner: string; prize_name: string; competition: string }[]> {
  if (breaches && Date.now() - breaches.at < 30_000) return breaches.data;
  try {
    breaches = { at: Date.now(), data: (await api('/breaches')).breaches };
  } catch {
    breaches = { at: Date.now(), data: breaches?.data ?? [] };
  }
  return breaches.data;
}
