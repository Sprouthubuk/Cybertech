// Front-end motion: sticky header state, scroll reveals, bar fills, cursor spotlights,
// count-ups and price bumps. Purely decorative: with JS off or reduced motion the page
// is complete and static.

const reduced = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

function header() {
  const h = document.querySelector<HTMLElement>('.hdr');
  if (!h) return;
  const on = () => h.classList.toggle('scrolled', scrollY > 8);
  on();
  addEventListener('scroll', on, { passive: true });
}

function reveals() {
  const sel = 'main [class*="grid"] > *, main .duo > *, main .pool > *, main .rb > *, main section, main .card, main .card-g, main table';
  const all = [...document.querySelectorAll<HTMLElement>(sel)];
  const fold = innerHeight * 0.92;
  // Only blocks that start below the fold are hidden, so nothing visible ever flashes.
  const below = all.filter((el) => el.getBoundingClientRect().top > fold);
  const set = new Set(below);
  let pending = below.filter((el) => { for (let p = el.parentElement; p; p = p.parentElement) if (set.has(p)) return false; return true; });
  pending.forEach((el) => {
    const sibs = el.parentElement ? [...el.parentElement.children] : [];
    el.style.setProperty('--rv-delay', `${Math.min(Math.max(0, sibs.indexOf(el)), 6) * 70}ms`);
    el.classList.add('rv');
  });
  // A scroll check rather than an IntersectionObserver, so a fast jump (anchor link,
  // End key) reveals everything it passed instead of leaving blocks hidden.
  let queued = false;
  const check = () => {
    queued = false;
    const line = innerHeight * 0.94;
    pending = pending.filter((el) => (el.getBoundingClientRect().top < line ? (el.classList.add('in'), false) : true));
    if (!pending.length) { removeEventListener('scroll', onScroll); removeEventListener('resize', onScroll); }
  };
  const onScroll = () => { if (!queued) { queued = true; requestAnimationFrame(check); } };
  addEventListener('scroll', onScroll, { passive: true });
  addEventListener('resize', onScroll, { passive: true });
}

function bars() {
  let pending = [...document.querySelectorAll<HTMLElement>('.bar')];
  let queued = false;
  const check = () => {
    queued = false;
    pending = pending.filter((b) => (b.getBoundingClientRect().top < innerHeight * 0.95 ? (b.classList.add('grow'), false) : true));
  };
  check();
  addEventListener('scroll', () => { if (!queued && pending.length) { queued = true; requestAnimationFrame(check); } }, { passive: true });
}

function spotlights() {
  if (!matchMedia('(hover: hover)').matches) return; // no cursor on touch screens
  const els = document.querySelectorAll<HTMLElement>('.cc, .rcard, .wcard, .hero, .launch, .flagship, .card-g');
  els.forEach((el) => {
    el.classList.add('mo-spot');
    let frame = 0, x = 0, y = 0;
    el.addEventListener('pointermove', (e) => {
      x = e.clientX; y = e.clientY;
      if (frame) return; // at most one style update per frame
      frame = requestAnimationFrame(() => {
        frame = 0;
        const r = el.getBoundingClientRect();
        el.style.setProperty('--mx', `${x - r.left}px`);
        el.style.setProperty('--my', `${y - r.top}px`);
      });
    }, { passive: true });
  });
}

function countUps() {
  const els = [...document.querySelectorAll<HTMLElement>('main .stats b, main [data-countup]')].filter((el) => !el.hasAttribute('data-until'));
  const io = new IntersectionObserver((entries) => {
    for (const e of entries) {
      if (!e.isIntersecting) continue;
      io.unobserve(e.target);
      const el = e.target as HTMLElement;
      const text = el.textContent ?? '';
      const m = text.match(/^(\D*)([\d,]+(?:\.\d+)?)(\D*)$/);
      if (!m) continue;
      const [, pre, numStr, post] = m;
      const target = Number(numStr.replace(/,/g, ''));
      const dp = numStr.includes('.') ? numStr.split('.')[1].length : 0;
      const t0 = performance.now(), dur = 1100;
      const fmt = (n: number) => n.toLocaleString('en-GB', { minimumFractionDigits: dp, maximumFractionDigits: dp });
      const step = (t: number) => {
        const k = Math.min(1, (t - t0) / dur), eased = 1 - Math.pow(1 - k, 4);
        el.textContent = pre + fmt(target * eased) + post;
        if (k < 1) requestAnimationFrame(step); else el.textContent = text;
      };
      requestAnimationFrame(step);
    }
  }, { threshold: 0.6 });
  els.forEach((el) => io.observe(el));
}

function priceBumps() {
  document.querySelectorAll<HTMLElement>('[data-total]').forEach((el) => {
    new MutationObserver(() => { el.classList.remove('bump'); void el.offsetWidth; el.classList.add('bump'); })
      .observe(el, { childList: true, characterData: true, subtree: true });
  });
}

export function startMotion() {
  header();
  if (reduced()) return;
  reveals();
  bars();
  spotlights();
  countUps();
  priceBumps();
}
