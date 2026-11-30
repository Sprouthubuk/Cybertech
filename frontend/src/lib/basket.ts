import type { AstroCookies } from 'astro';

// The basket lives in a cookie: [{ id, qty }]. Prices are always re-quoted by the API.
export interface BasketLine { id: number; qty: number }
export const BASKET_COOKIE = 'ctv_basket';

export function readBasket(cookies: AstroCookies): BasketLine[] {
  try {
    const raw = cookies.get(BASKET_COOKIE)?.value;
    const lines = raw ? JSON.parse(raw) : [];
    return Array.isArray(lines) ? lines.filter((l) => Number.isInteger(l.id) && Number.isInteger(l.qty) && l.qty > 0).slice(0, 20) : [];
  } catch {
    return [];
  }
}

export function writeBasket(cookies: AstroCookies, lines: BasketLine[]) {
  cookies.set(BASKET_COOKIE, JSON.stringify(lines), { path: '/', sameSite: 'lax', httpOnly: true, secure: import.meta.env.PROD, maxAge: 60 * 60 * 24 * 7 });
}

export function addToBasket(cookies: AstroCookies, id: number, qty: number) {
  const lines = readBasket(cookies);
  const hit = lines.find((l) => l.id === id);
  if (hit) hit.qty = Math.min(500, hit.qty + qty);
  else lines.push({ id, qty: Math.min(500, qty) });
  writeBasket(cookies, lines);
}
