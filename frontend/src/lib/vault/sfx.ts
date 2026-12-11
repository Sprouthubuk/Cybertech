// Sound for The Safe, synthesised in the browser (no audio files to download).
// Nothing plays until the player turns sound on.
import type { VaultEvent } from './scene';

export function createSfx() {
  let ctx: AudioContext | null = null, out: GainNode | null = null, noise: AudioBuffer | null = null, on = false;
  function ensure() {
    if (ctx) return ctx;
    const AC = window.AudioContext || (window as any).webkitAudioContext; if (!AC) return null;
    ctx = new AC();
    const comp = ctx.createDynamicsCompressor(); comp.threshold.value = -14; comp.ratio.value = 5; comp.connect(ctx.destination);
    out = ctx.createGain(); out.gain.value = 0.55; out.connect(comp);
    // a short echo gives the vault some room
    const delay = ctx.createDelay(0.5); delay.delayTime.value = 0.19; const fb = ctx.createGain(); fb.gain.value = 0.24; const wet = ctx.createGain(); wet.gain.value = 0.22;
    out.connect(delay); delay.connect(fb); fb.connect(delay); delay.connect(wet); wet.connect(comp);
    noise = ctx.createBuffer(1, ctx.sampleRate * 2, ctx.sampleRate);
    const d = noise.getChannelData(0); for (let i = 0; i < d.length; i++) d[i] = Math.random() * 2 - 1;
    return ctx;
  }
  const env = (g: GainNode, t: number, peak: number, attack: number, decay: number) => { g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(peak, t + attack); g.gain.exponentialRampToValueAtTime(0.0001, t + attack + decay); };
  function tone(type: OscillatorType, f0: number, f1: number, at: number, dur: number, peak: number, attack = 0.005) {
    const c = ctx!, o = c.createOscillator(), g = c.createGain(), t = c.currentTime + at;
    o.type = type; o.frequency.setValueAtTime(f0, t); o.frequency.exponentialRampToValueAtTime(Math.max(1, f1), t + dur);
    env(g, t, peak, attack, dur); o.connect(g); g.connect(out!); o.start(t); o.stop(t + dur + attack + 0.05);
  }
  function hiss(type: BiquadFilterType, f0: number, f1: number, at: number, dur: number, peak: number, q = 1, attack = 0.01) {
    const c = ctx!, s = c.createBufferSource(), f = c.createBiquadFilter(), g = c.createGain(), t = c.currentTime + at;
    s.buffer = noise; s.loop = true; f.type = type; f.Q.value = q; f.frequency.setValueAtTime(f0, t); f.frequency.exponentialRampToValueAtTime(f1, t + dur);
    env(g, t, peak, attack, dur); s.connect(f); f.connect(g); g.connect(out!); s.start(t, Math.random()); s.stop(t + dur + attack + 0.05);
  }
  const thud = (at: number, peak = 0.9) => { tone('sine', 82, 34, at, 0.32, peak); hiss('lowpass', 500, 120, at, 0.16, peak * 0.5); };
  const play: Partial<Record<VaultEvent, () => void>> = {
    scan() { for (let i = 0; i < 6; i++) tone('sine', 1560, 1560, i * 0.2, 0.05, 0.12); hiss('bandpass', 2400, 2600, 0, 1.2, 0.03, 6); },
    granted() { tone('sine', 880, 880, 0, 0.09, 0.2); tone('sine', 1320, 1320, 0.1, 0.16, 0.2); },
    dial() {
      // servo whirr that speeds up and slows down, with ratchet clicks
      const c = ctx!, o = c.createOscillator(), f = c.createBiquadFilter(), g = c.createGain(), t = c.currentTime;
      o.type = 'sawtooth'; o.frequency.setValueAtTime(70, t); o.frequency.linearRampToValueAtTime(230, t + 0.9); o.frequency.linearRampToValueAtTime(80, t + 1.8);
      f.type = 'lowpass'; f.frequency.value = 700; g.gain.setValueAtTime(0.0001, t); g.gain.linearRampToValueAtTime(0.11, t + 0.5); g.gain.linearRampToValueAtTime(0.0001, t + 1.8);
      o.connect(f); f.connect(g); g.connect(out!); o.start(t); o.stop(t + 1.9);
      for (let i = 0; i < 30; i++) { const x = i / 29, e = x < 0.5 ? 4 * x * x * x : 1 - Math.pow(-2 * x + 2, 3) / 2; hiss('highpass', 3200, 3000, 0.02 + invEase(i / 30) * 1.8 + e * 0, 0.02, 0.1, 1, 0.002); }
    },
    clunk() { thud(0, 1); tone('square', 190, 90, 0, 0.07, 0.12); },
    bolt() { hiss('bandpass', 900, 2200, 0, 0.1, 0.22, 3); tone('sine', 130, 70, 0.07, 0.12, 0.5); },
    unseat() { hiss('highpass', 2600, 5200, 0, 0.75, 0.2, 0.7, 0.03); thud(0, 0.55); },
    swing() { hiss('lowpass', 160, 520, 0, 1.9, 0.26, 2, 0.5); tone('sawtooth', 48, 62, 0, 1.9, 0.07, 0.5); },
    power() { for (const [i, f] of [130.8, 196, 261.6].entries()) tone('sawtooth', f, f * 1.005, i * 0.2, 1.3, 0.035, 0.4); hiss('bandpass', 300, 1800, 0, 1.2, 0.05, 2, 0.5); },
    doorstop() { thud(0, 0.7); },
    prize() { hiss('bandpass', 280, 4200, 0, 0.62, 0.2, 1.5, 0.45); tone('sine', 220, 880, 0, 0.6, 0.08, 0.4); },
    result() {},
    jam() { thud(0, 1); tone('square', 150, 60, 0, 0.16, 0.2); hiss('bandpass', 1800, 700, 0, 0.14, 0.4, 2); },
    alarm() { for (let i = 0; i < 3; i++) { tone('square', 196, 196, i * 0.46, 0.16, 0.11); tone('square', 147, 147, i * 0.46 + 0.18, 0.2, 0.11); } },
    held() { tone('sine', 110, 40, 0, 0.5, 0.4); },
  };
  function invEase(y: number) { let lo = 0, hi = 1; for (let i = 0; i < 18; i++) { const m = (lo + hi) / 2; const e = m < 0.5 ? 4 * m * m * m : 1 - Math.pow(-2 * m + 2, 3) / 2; if (e < y) lo = m; else hi = m; } return lo; }
  return {
    get on() { return on; },
    set(v: boolean) { on = v; if (v) { const c = ensure(); c?.resume?.(); } },
    /** Call from a tap or click so browsers allow audio. */
    unlock() { if (on) ensure()?.resume?.(); },
    event(e: VaultEvent, win = true) {
      if (!on || !ensure() || ctx!.state !== 'running') return;
      try {
        play[e]?.();
        if (e === 'result' && win) { for (const [i, f] of [523.3, 659.3, 784, 987.8, 1174.7, 1568].entries()) { tone('triangle', f, f, i * 0.085, 0.9, 0.16); tone('sine', f * 2, f * 2, i * 0.085, 0.5, 0.05); } thud(0, 0.5); }
      } catch { /* sound is a nicety; never break the reveal */ }
    },
  };
}
