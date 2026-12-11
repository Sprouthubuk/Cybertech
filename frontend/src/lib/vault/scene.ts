// The Safe: a real-time 3D vault for the keycard reveal.
// Everything is built in code except the door face artwork. One deterministic timeline drives
// the whole sequence so it can be skipped, replayed and stepped frame by frame.
import * as THREE from 'three';
import { EffectComposer } from 'three/examples/jsm/postprocessing/EffectComposer.js';
import { RenderPass } from 'three/examples/jsm/postprocessing/RenderPass.js';
import { UnrealBloomPass } from 'three/examples/jsm/postprocessing/UnrealBloomPass.js';
import { OutputPass } from 'three/examples/jsm/postprocessing/OutputPass.js';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';

export type VaultPrize = { kind: 'credit' | 'image' | 'text'; label: string; sub?: string } | null;
export type VaultEvent = 'scan' | 'granted' | 'dial' | 'tick' | 'clunk' | 'bolt' | 'unseat' | 'swing' | 'power' | 'doorstop' | 'prize' | 'result' | 'jam' | 'alarm' | 'held';
export interface VaultOptions {
  assets?: string;
  onEvent?: (e: VaultEvent) => void;
  /** Called each frame with where the prize sits on screen (CSS px in the canvas box) so a DOM image can follow it. */
  onPrizeAnchor?: (x: number, y: number, size: number, visible: number) => void;
}

const TAU = Math.PI * 2;
const TEAL = new THREE.Color(0x00f4c8);
const CYAN = new THREE.Color(0x1e8fff);
const RED = new THREE.Color(0xff2a2a);
const clamp = (x: number, a = 0, b = 1) => Math.min(b, Math.max(a, x));
const lerp = (a: number, b: number, t: number) => a + (b - a) * t;
const seg = (t: number, a: number, b: number) => clamp((t - a) / (b - a));
const eio = (x: number) => (x < 0.5 ? 4 * x * x * x : 1 - Math.pow(-2 * x + 2, 3) / 2);
const eo = (x: number) => 1 - Math.pow(1 - x, 3);
const ei = (x: number) => x * x * x;
const eoBack = (x: number) => { const c = 1.70158; return 1 + (c + 1) * Math.pow(x - 1, 3) + c * Math.pow(x - 1, 2); };
const hash = (n: number) => { const s = Math.sin(n * 127.1) * 43758.5453; return s - Math.floor(s); };

// ---------- small canvas textures ----------
function canvasTex(w: number, h: number, draw: (c: CanvasRenderingContext2D) => void, srgb = true) {
  const cv = document.createElement('canvas'); cv.width = w; cv.height = h;
  draw(cv.getContext('2d')!);
  const t = new THREE.CanvasTexture(cv);
  if (srgb) t.colorSpace = THREE.SRGBColorSpace;
  t.anisotropy = 4;
  return t;
}
function scuffTex() {
  const t = canvasTex(512, 512, (c) => {
    c.fillStyle = '#808080'; c.fillRect(0, 0, 512, 512);
    for (let i = 0; i < 2600; i++) {
      const x = hash(i) * 512, y = hash(i + 9.3) * 512, l = 4 + hash(i + 3.1) * 46, a = hash(i + 5.7) * Math.PI;
      const v = hash(i + 1.9) > 0.5 ? 255 : 0;
      c.strokeStyle = `rgba(${v},${v},${v},${0.03 + hash(i + 7.7) * 0.1})`; c.lineWidth = 0.5 + hash(i + 2.2) * 1.6;
      c.beginPath(); c.moveTo(x, y); c.lineTo(x + Math.cos(a) * l, y + Math.sin(a) * l * 0.25); c.stroke();
    }
    for (let i = 0; i < 60; i++) {
      const x = hash(i * 3.3) * 512, y = hash(i * 4.1) * 512, r = 10 + hash(i * 5.9) * 50;
      const g = c.createRadialGradient(x, y, 0, x, y, r); const v = hash(i) > 0.5 ? 255 : 0;
      g.addColorStop(0, `rgba(${v},${v},${v},.12)`); g.addColorStop(1, `rgba(${v},${v},${v},0)`);
      c.fillStyle = g; c.fillRect(x - r, y - r, r * 2, r * 2);
    }
  }, false);
  t.wrapS = t.wrapT = THREE.RepeatWrapping;
  return t;
}
function radialTex(stops: [number, string][], size = 256) {
  return canvasTex(size, size, (c) => {
    const g = c.createRadialGradient(size / 2, size / 2, 0, size / 2, size / 2, size / 2);
    for (const [o, col] of stops) g.addColorStop(o, col);
    c.fillStyle = g; c.fillRect(0, 0, size, size);
  });
}
function panelTex() {
  const t = canvasTex(512, 512, (c) => {
    c.fillStyle = '#4c5c68'; c.fillRect(0, 0, 512, 512);
    c.strokeStyle = 'rgba(0,0,0,.55)'; c.lineWidth = 5;
    for (const [x, y, w, h] of [[14, 14, 484, 150], [14, 178, 236, 320], [262, 178, 236, 320]]) {
      c.strokeRect(x, y, w, h);
      c.fillStyle = 'rgba(255,255,255,.035)'; c.fillRect(x + 6, y + 6, w - 12, h - 12);
      c.fillStyle = 'rgba(0,0,0,.6)';
      for (const [rx, ry] of [[x + 16, y + 16], [x + w - 16, y + 16], [x + 16, y + h - 16], [x + w - 16, y + h - 16]]) { c.beginPath(); c.arc(rx, ry, 4, 0, TAU); c.fill(); }
    }
    c.fillStyle = 'rgba(0,0,0,.5)';
    for (let i = 0; i < 5; i++) c.fillRect(60, 46 + i * 20, 170, 9);
    for (let i = 0; i < 5; i++) c.fillRect(300, 380 + i * 20, 160, 9);
  });
  t.wrapS = t.wrapT = THREE.RepeatWrapping;
  return t;
}
function grateTex() {
  const t = canvasTex(256, 256, (c) => {
    c.fillStyle = '#2c3539'; c.fillRect(0, 0, 256, 256);
    c.fillStyle = '#060809';
    for (let y = 0; y < 8; y++) for (let x = 0; x < 4; x++) c.fillRect(10 + x * 64 + (y % 2) * 16, 8 + y * 32, 36, 12);
  });
  t.wrapS = t.wrapT = THREE.RepeatWrapping; t.repeat.set(3, 3);
  return t;
}
function hazeTex() {
  const t = canvasTex(256, 256, (c) => {
    c.fillStyle = '#000'; c.fillRect(0, 0, 256, 256);
    for (let i = 0; i < 26; i++) {
      const x = hash(i * 1.7) * 256, y = hash(i * 2.9) * 256, r = 30 + hash(i * 4.3) * 70;
      for (const [ox, oy] of [[0, 0], [256, 0], [-256, 0], [0, 256], [0, -256]]) {
        const g = c.createRadialGradient(x + ox, y + oy, 0, x + ox, y + oy, r);
        g.addColorStop(0, 'rgba(255,255,255,.16)'); g.addColorStop(1, 'rgba(255,255,255,0)');
        c.fillStyle = g; c.fillRect(x + ox - r, y + oy - r, r * 2, r * 2);
      }
    }
  });
  t.wrapS = t.wrapT = THREE.RepeatWrapping;
  return t;
}

// ---------- geometry helpers ----------
function chamferPath<T extends THREE.Path>(p: T, w: number, h: number, c: number): T {
  const x = w / 2, y = h / 2;
  p.moveTo(-x + c, -y); p.lineTo(x - c, -y); p.lineTo(x, -y + c); p.lineTo(x, y - c);
  p.lineTo(x - c, y); p.lineTo(-x + c, y); p.lineTo(-x, y - c); p.lineTo(-x, -y + c); p.closePath();
  return p;
}
function slab(w: number, h: number, c: number, depth: number, bevel = 0.012, hole?: [number, number, number]) {
  const s = chamferPath(new THREE.Shape(), w, h, c);
  if (hole) s.holes.push(chamferPath(new THREE.Path(), hole[0], hole[1], hole[2]));
  return new THREE.ExtrudeGeometry(s, { depth, bevelEnabled: bevel > 0, bevelSize: bevel, bevelThickness: bevel, bevelSegments: 2, curveSegments: 4 });
}

// ---------- particles ----------
class Particles {
  points: THREE.Points; n: number; cursor = 0;
  pos: Float32Array; vel: Float32Array; col: Float32Array; size: Float32Array; life: Float32Array; max: Float32Array; grav: Float32Array; drag: Float32Array; base: Float32Array;
  constructor(n: number, additive: boolean, public uScale: { value: number }) {
    this.n = n;
    this.pos = new Float32Array(n * 3); this.vel = new Float32Array(n * 3); this.col = new Float32Array(n * 4); this.base = new Float32Array(n * 4);
    this.size = new Float32Array(n); this.life = new Float32Array(n); this.max = new Float32Array(n).fill(1); this.grav = new Float32Array(n); this.drag = new Float32Array(n);
    const g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.BufferAttribute(this.pos, 3));
    g.setAttribute('aColor', new THREE.BufferAttribute(this.col, 4));
    g.setAttribute('aSize', new THREE.BufferAttribute(this.size, 1));
    const m = new THREE.ShaderMaterial({
      uniforms: { uScale },
      vertexShader: 'attribute float aSize; attribute vec4 aColor; varying vec4 vC; uniform float uScale; void main(){ vC=aColor; vec4 mv=modelViewMatrix*vec4(position,1.0); gl_PointSize=aSize*uScale/max(0.1,-mv.z); gl_Position=projectionMatrix*mv; }',
      fragmentShader: `varying vec4 vC; void main(){ float d=length(gl_PointCoord-0.5); float a=1.0-smoothstep(${additive ? '0.05' : '0.0'},0.5,d); gl_FragColor=vec4(vC.rgb${additive ? '*a*vC.a' : ''}, a*vC.a); }`,
      transparent: true, depthWrite: false, blending: additive ? THREE.AdditiveBlending : THREE.NormalBlending,
    });
    this.points = new THREE.Points(g, m); this.points.frustumCulled = false;
  }
  emit(p: THREE.Vector3, v: THREE.Vector3, color: THREE.Color, alpha: number, size: number, life: number, grav = 0, drag = 0) {
    const i = this.cursor; this.cursor = (i + 1) % this.n;
    this.pos.set([p.x, p.y, p.z], i * 3); this.vel.set([v.x, v.y, v.z], i * 3);
    this.base.set([color.r, color.g, color.b, alpha], i * 4);
    this.size[i] = size; this.life[i] = life; this.max[i] = life; this.grav[i] = grav; this.drag[i] = drag;
  }
  update(dt: number) {
    for (let i = 0; i < this.n; i++) {
      if (this.life[i] <= 0) { this.col[i * 4 + 3] = 0; continue; }
      this.life[i] -= dt;
      const k = Math.max(0, this.life[i] / this.max[i]); const d = Math.max(0, 1 - this.drag[i] * dt);
      this.vel[i * 3] *= d; this.vel[i * 3 + 1] = this.vel[i * 3 + 1] * d - this.grav[i] * dt; this.vel[i * 3 + 2] *= d;
      this.pos[i * 3] += this.vel[i * 3] * dt; this.pos[i * 3 + 1] += this.vel[i * 3 + 1] * dt; this.pos[i * 3 + 2] += this.vel[i * 3 + 2] * dt;
      this.col[i * 4] = this.base[i * 4]; this.col[i * 4 + 1] = this.base[i * 4 + 1]; this.col[i * 4 + 2] = this.base[i * 4 + 2];
      this.col[i * 4 + 3] = this.base[i * 4 + 3] * Math.min(1, k * 2.2) * Math.min(1, (1 - k) * 8);
    }
    const g = this.points.geometry;
    g.attributes.position.needsUpdate = true; g.attributes.aColor.needsUpdate = true; g.attributes.aSize.needsUpdate = true;
  }
  clear() { this.life.fill(0); this.col.fill(0); this.points.geometry.attributes.aColor.needsUpdate = true; }
}

type Pose = { tx: number; ty: number; tz: number; yaw: number; pitch: number; w: number; h: number };
const POSE: Record<string, Pose> = {
  idle: { tx: -0.06, ty: -0.04, tz: -0.3, yaw: -24, pitch: 5, w: 3.05, h: 3.62 },
  scan: { tx: 0.42, ty: 0.12, tz: 0.1, yaw: -9, pitch: 2, w: 1.75, h: 2.0 },
  dial: { tx: 0.06, ty: 0.02, tz: 0.1, yaw: -5, pitch: 1, w: 1.45, h: 1.55 },
  unlock: { tx: 0.12, ty: 0, tz: 0.1, yaw: -10, pitch: 2, w: 2.3, h: 3.0 },
  open: { tx: -0.2, ty: -0.05, tz: 0.2, yaw: 17, pitch: 4, w: 3.5, h: 3.7 },
  prize: { tx: -0.1, ty: -0.04, tz: 0.3, yaw: 9, pitch: 3, w: 3.0, h: 3.3 },
  spin: { tx: 0.05, ty: -0.02, tz: 0.1, yaw: -13, pitch: 3, w: 2.55, h: 3.45 },
  held: { tx: -0.03, ty: -0.04, tz: -0.3, yaw: -14, pitch: 4, w: 2.85, h: 3.62 },
};
const CAM: Record<string, [number, string][]> = {
  idle: [[0, 'idle']],
  scan: [[0, 'idle'], [0.9, 'scan']],
  spin: [[0, 'spin']],
  win: [[0, 'scan'], [0.7, 'dial'], [2.25, 'dial'], [3.3, 'unlock'], [5.5, 'open'], [7.5, 'prize']],
  lose: [[0, 'scan'], [0.7, 'dial'], [1.7, 'dial'], [3.0, 'held']],
};
export const END = { win: 7.8, lose: 3.2 };

export function createVault(canvas: HTMLCanvasElement, opts: VaultOptions = {}) {
  const A = opts.assets ?? '/images/vault/';
  const renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: false, powerPreference: 'high-performance' });
  renderer.setClearColor(0x000000, 1);
  renderer.toneMapping = THREE.ACESFilmicToneMapping; renderer.toneMappingExposure = 1.05;
  const scene = new THREE.Scene();
  scene.background = new THREE.Color(0x000000);
  scene.fog = new THREE.Fog(0x000000, 14, 26);
  const pmrem = new THREE.PMREMGenerator(renderer);
  scene.environment = pmrem.fromScene(new RoomEnvironment(), 0.04).texture;
  scene.environmentIntensity = 0.5;
  const camera = new THREE.PerspectiveCamera(28, 1, 0.1, 60);

  const loader = new THREE.TextureLoader();
  let pending = 0; let resolveReady!: () => void;
  const ready = new Promise<void>((r) => { resolveReady = r; });
  const tex = (name: string, srgb = true) => {
    pending++;
    const t = loader.load(A + name, () => { if (--pending === 0) resolveReady(); }, undefined, () => { if (--pending === 0) resolveReady(); });
    if (srgb) t.colorSpace = THREE.SRGBColorSpace;
    t.anisotropy = Math.min(8, renderer.capabilities.getMaxAnisotropy());
    return t;
  };

  // ---------- materials ----------
  const scuff = scuffTex();
  const steel = (color: number, rough = 0.5, rep = 1.5) => {
    const s = scuff.clone(); s.repeat.set(rep, rep); s.needsUpdate = true;
    return new THREE.MeshStandardMaterial({ color, metalness: 0.9, roughness: rough, roughnessMap: s, bumpMap: s, bumpScale: 0.6 });
  };
  const mBody = steel(0x39454e, 0.58, 2), mDark = steel(0x14191d, 0.7, 2), mLight = steel(0x7c8990, 0.38, 1), mDoorEdge = steel(0x3a444b, 0.5, 1.2);
  const neons: { m: THREE.MeshStandardMaterial; base: THREE.Color; gain: number; group: 'ext' | 'int' | 'plinth'; idx: number }[] = [];
  const neon = (base: THREE.Color, gain: number, group: 'ext' | 'int' | 'plinth' = 'ext', idx = 0) => {
    const m = new THREE.MeshStandardMaterial({ color: 0x020606, emissive: base.clone(), emissiveIntensity: gain, roughness: 0.4, metalness: 0 });
    gain *= 0.5;
    neons.push({ m, base, gain, group, idx });
    return m;
  };
  const add = <T extends THREE.Object3D>(parent: THREE.Object3D, o: T, x = 0, y = 0, z = 0) => { o.position.set(x, y, z); parent.add(o); return o; };
  const mesh = (g: THREE.BufferGeometry, m: THREE.Material) => new THREE.Mesh(g, m);

  const root = new THREE.Group(); scene.add(root);

  // ---------- floor ----------
  const floorY = -1.68;
  const floor = mesh(new THREE.CircleGeometry(5, 48), new THREE.MeshStandardMaterial({ color: 0x040607, metalness: 0.6, roughness: 0.34, envMapIntensity: 0.1, transparent: true, alphaMap: radialTex([[0, '#fff'], [0.16, '#fff'], [0.56, '#000'], [1, '#000']]) }));
  floor.rotation.x = -Math.PI / 2; add(root, floor, 0, floorY, -0.6);
  const floorGlowMat = new THREE.MeshBasicMaterial({ map: radialTex([[0, 'rgba(0,244,200,.55)'], [0.45, 'rgba(0,244,200,.12)'], [1, 'rgba(0,0,0,0)']]), transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0.06 });
  const floorGlow = mesh(new THREE.PlaneGeometry(7, 5), floorGlowMat); floorGlow.rotation.x = -Math.PI / 2; add(root, floorGlow, 0, floorY + 0.01, 0.5);
  const shadow = mesh(new THREE.PlaneGeometry(4.2, 3.6), new THREE.MeshBasicMaterial({ map: radialTex([[0, 'rgba(0,0,0,.95)'], [0.55, 'rgba(0,0,0,.6)'], [1, 'rgba(0,0,0,0)']]), transparent: true, depthWrite: false }));
  shadow.rotation.x = -Math.PI / 2; add(root, shadow, 0, floorY + 0.006, -0.85);

  // ---------- body ----------
  const BW = 2.12, BH = 3.26, DEPTH = 1.78, OW = 1.34, OH = 2.47;
  const body = new THREE.Group(); root.add(body);
  add(body, mesh(slab(BW, BH, 0.2, 0.26, 0.016, [OW, OH, 0.11]), mBody), 0, 0, -0.276);
  add(body, mesh(slab(BW, BH, 0.2, 0.05, 0.014, [1.82, 2.96, 0.2]), mDoorEdge), 0, 0, 0.0);
  const sideT = (BW - OW) / 2 - 0.02, capT = (BH - OH) / 2 - 0.02;
  for (const s of [-1, 1]) {
    add(body, mesh(new THREE.BoxGeometry(sideT, BH - 0.06, DEPTH - 0.25), mBody), s * (BW / 2 - sideT / 2), 0, -0.26 - (DEPTH - 0.25) / 2);
    add(body, mesh(new THREE.BoxGeometry(BW - 0.02, capT, DEPTH - 0.25), mBody), 0, s * (BH / 2 - capT / 2), -0.26 - (DEPTH - 0.25) / 2);
    // side armour panel with vents and a neon slit
    const px = s * (BW / 2 + 0.012);
    const panel = add(body, mesh(slab(1.1, 2.3, 0.1, 0.03, 0.01), mDoorEdge), px, 0, -1.0); panel.rotation.y = s * Math.PI / 2;
    for (let i = 0; i < 5; i++) for (const yy of [0.72, -0.72]) add(body, mesh(new THREE.BoxGeometry(0.02, 0.035, 0.5), mDark), px + s * 0.036, yy + (i - 2) * 0.075, -1.0);
    add(body, mesh(new THREE.BoxGeometry(0.02, 0.62, 0.03), neon(TEAL, 2.4)), px + s * 0.04, 0, -0.45);
    add(body, mesh(new THREE.BoxGeometry(0.02, 0.62, 0.03), neon(CYAN, 1.6)), px + s * 0.04, 0, -1.55);
  }
  add(body, mesh(new THREE.BoxGeometry(BW - 0.02, BH - 0.06, 0.1), mBody), 0, 0, -DEPTH + 0.05);
  // corner armour, front and back
  const cornerG = slab(0.44, 0.44, 0.12, 0.11, 0.016);
  const boltHeadG = new THREE.CylinderGeometry(0.028, 0.028, 0.03, 10); boltHeadG.rotateX(Math.PI / 2);
  for (const sx of [-1, 1]) for (const sy of [-1, 1]) {
    add(body, mesh(cornerG, mDoorEdge), sx * (BW / 2 - 0.18), sy * (BH / 2 - 0.18), 0.02);
    add(body, mesh(cornerG, mBody), sx * (BW / 2 - 0.2), sy * (BH / 2 - 0.2), -DEPTH - 0.02);
    add(body, mesh(boltHeadG, mLight), sx * (BW / 2 - 0.1), sy * (BH / 2 - 0.27), 0.155);
    add(body, mesh(boltHeadG, mLight), sx * (BW / 2 - 0.27), sy * (BH / 2 - 0.1), 0.155);
    // diagonal neon ticks, as in the artwork
    const d = add(body, mesh(new THREE.BoxGeometry(0.2, 0.03, 0.02), neon(TEAL, 3)), sx * 0.74, sy * 1.33, 0.07); d.rotation.z = -sx * sy * Math.PI / 4;
  }
  for (const sy of [-1, 1]) {
    add(body, mesh(new THREE.BoxGeometry(0.46, 0.03, 0.02), neon(TEAL, 3.2)), 0, sy * 1.555, 0.07);
    add(body, mesh(new THREE.BoxGeometry(0.46, 0.012, 0.02), neon(TEAL, 2)), 0, sy * 1.51, 0.07);
    for (let i = 0; i < 6; i++) add(body, mesh(boltHeadG, mLight), -0.55 + i * 0.22 + (i > 2 ? 0 : 0), sy * (BH / 2 - 0.045), 0.065).scale.setScalar(0.7);
  }
  for (const sx of [-1, 1]) for (let i = 0; i < 7; i++) add(body, mesh(boltHeadG, mLight), sx * (BW / 2 - 0.045), -0.9 + i * 0.3, 0.065).scale.setScalar(0.7);
  // jamb: dark liner with the bolt sockets
  add(body, mesh(slab(OW + 0.002, OH + 0.002, 0.11, 0.25, 0, [OW - 0.05, OH - 0.05, 0.1]), mDark), 0, 0, -0.27);

  // ---------- interior ----------
  const room = new THREE.Group(); root.add(room);
  const RW = 1.6, RH = 2.82, RD = 1.46, rz = -0.3 - RD / 2, rFloor = -RH / 2;
  const mWall = new THREE.MeshStandardMaterial({ color: 0x6a7f90, map: panelTex(), metalness: 0.15, roughness: 0.85, side: THREE.BackSide, envMapIntensity: 0.1 });
  add(room, mesh(new THREE.BoxGeometry(RW, RH, RD), mWall), 0, 0, rz);
  const mIn = new THREE.MeshStandardMaterial({ color: 0x55636b, metalness: 0.35, roughness: 0.62, envMapIntensity: 0.2 });
  const mInDark = new THREE.MeshStandardMaterial({ color: 0x1b2226, metalness: 0.7, roughness: 0.5, envMapIntensity: 0.2 });
  const back = rz - RD / 2;
  add(room, mesh(slab(0.82, 1.1, 0.16, 0.05, 0.012), mIn), 0, 0.35, back);
  add(room, mesh(slab(0.6, 0.86, 0.13, 0.03, 0.01), mInDark), 0, 0.35, back + 0.06);
  for (const sx of [-1, 1]) {
    add(room, mesh(new THREE.BoxGeometry(0.05, 1.2, 0.03), neon(TEAL, 5, 'int', 1)), sx * 0.6, 0.3, back + 0.03);
    add(room, mesh(new THREE.BoxGeometry(0.1, RH, 0.1), mIn), sx * (RW / 2 - 0.05), 0, back + 0.05);
    add(room, mesh(new THREE.BoxGeometry(0.03, 0.9, 0.03), neon(TEAL, 3.4, 'int', 2)), sx * (RW / 2 - 0.02), -0.2, rz + 0.1);
    add(room, mesh(new THREE.BoxGeometry(0.06, 0.5, 0.9), mIn), sx * (RW / 2 - 0.03), 0.75, rz);
  }
  const pipeG = new THREE.CylinderGeometry(0.035, 0.035, RH, 10);
  add(room, mesh(pipeG, mIn), 0.66, 0, back + 0.14); add(room, mesh(pipeG, mIn), 0.56, 0, back + 0.1);
  add(room, mesh(new THREE.BoxGeometry(0.76, 0.05, 0.3), mInDark), 0, RH / 2 - 0.03, rz - 0.1);
  add(room, mesh(new THREE.BoxGeometry(0.62, 0.02, 0.16), neon(new THREE.Color(0x9ffff0), 5.5, 'int', 0)), 0, RH / 2 - 0.062, rz - 0.1);
  const grate = mesh(new THREE.PlaneGeometry(RW, RD), new THREE.MeshStandardMaterial({ map: grateTex(), metalness: 0.8, roughness: 0.4, envMapIntensity: 0.2 }));
  grate.rotation.x = -Math.PI / 2; add(room, grate, 0, rFloor + 0.004, rz);
  // plinth
  const plinth = new THREE.Group(); add(room, plinth, 0, rFloor, rz - 0.05);
  const oct = (rt: number, rb: number, h: number, y: number, m: THREE.Material) => { const g = new THREE.CylinderGeometry(rt, rb, h, 8); g.rotateY(Math.PI / 8); return add(plinth, mesh(g, m), 0, y + h / 2, 0); };
  oct(0.46, 0.5, 0.1, 0, mIn); oct(0.4, 0.42, 0.2, 0.1, mInDark); oct(0.44, 0.44, 0.05, 0.3, mIn);
  for (let i = 0; i < 8; i++) { const a = (i / 8) * TAU; const s = add(plinth, mesh(new THREE.BoxGeometry(0.035, 0.12, 0.012), neon(TEAL, 3.6, 'plinth', 0)), Math.sin(a) * 0.39, 0.2, Math.cos(a) * 0.39); s.rotation.y = a; }
  const ringG = new THREE.TorusGeometry(0.33, 0.014, 8, 48); ringG.rotateX(Math.PI / 2);
  add(plinth, mesh(ringG, neon(new THREE.Color(0x8dfff0), 6, 'plinth', 0)), 0, 0.356, 0);
  const padMat = new THREE.MeshBasicMaterial({ map: radialTex([[0, 'rgba(190,255,245,1)'], [0.5, 'rgba(0,244,200,.55)'], [1, 'rgba(0,244,200,0)']]), transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
  const pad = mesh(new THREE.CircleGeometry(0.33, 32), padMat); pad.rotation.x = -Math.PI / 2; add(plinth, pad, 0, 0.358, 0);
  const plinthTop = rFloor + 0.36, prizeZ = rz - 0.05;
  // light column over the plinth
  const beamMat = new THREE.ShaderMaterial({
    uniforms: { uOpacity: { value: 0 }, uColor: { value: TEAL.clone() }, uTime: { value: 0 } },
    vertexShader: 'varying vec2 vUv; varying vec3 vN; varying vec3 vV; void main(){ vUv=uv; vec4 mv=modelViewMatrix*vec4(position,1.0); vN=normalize(normalMatrix*normal); vV=normalize(-mv.xyz); gl_Position=projectionMatrix*mv; }',
    fragmentShader: 'varying vec2 vUv; varying vec3 vN; varying vec3 vV; uniform float uOpacity; uniform vec3 uColor; uniform float uTime; void main(){ float f=pow(clamp(abs(dot(normalize(vN),normalize(vV))),0.0,1.0),1.6); float up=pow(clamp(1.0-vUv.y,0.0,1.0),1.4); float s=0.82+0.18*sin(vUv.x*50.0+uTime*1.3)*sin(vUv.x*23.0-uTime*0.7); gl_FragColor=vec4(uColor*f*up*s*uOpacity,1.0); }',
    transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, side: THREE.DoubleSide,
  });
  const beamH = 2.1; const beam = mesh(new THREE.CylinderGeometry(0.46, 0.3, beamH, 40, 1, true), beamMat); add(room, beam, 0, plinthTop + beamH / 2, prizeZ);
  const hazeT = hazeTex();
  const hazes = [-0.55, -1.25].map((z, i) => {
    const t = hazeT.clone(); t.needsUpdate = true; t.repeat.set(1.2, 1.6);
    const m = new THREE.MeshBasicMaterial({ map: t, color: TEAL, transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
    return add(room, mesh(new THREE.PlaneGeometry(RW, RH), m), 0, 0, z - i * 0.01);
  });
  const lCeil = add(room, new THREE.PointLight(0xc4fff4, 0, 3.2, 1.2), 0, 0.55, rz + 0.35);
  const lPlinth = add(room, new THREE.PointLight(0x00f4c8, 0, 3, 1.2), 0, plinthTop + 0.7, prizeZ + 0.3);

  // ---------- door ----------
  const HX = -0.8, HZ = 0.03;
  const pivot = new THREE.Group(); add(root, pivot, HX, 0, HZ);
  const door = new THREE.Group(); add(pivot, door, -HX, 0, -HZ);
  const DW = 1.5, DH = 2.6667, PX = 600; // artwork: 600px per unit
  add(door, mesh(slab(DW - 0.03, DH - 0.03, 0.15, 0.045, 0.012), mDoorEdge), 0, 0, 0.012);
  const tAlb = tex('door-albedo.webp'), tGlow = tex('door-glow.webp'), tMask = tex('door-mask.webp', false);
  const mFace = new THREE.MeshStandardMaterial({ map: tAlb, alphaTest: 0.5, metalness: 0.55, roughness: 0.5, emissive: 0xffffff, emissiveMap: tGlow, emissiveIntensity: 1.6, envMapIntensity: 0.9 });
  const faceW = 1012 / PX; add(door, mesh(new THREE.PlaneGeometry(faceW, DH), mFace), (faceW - DW) / 2, 0, 0.074);
  // plug that seats in the frame, with the lock works on the inside
  const PW = 1.3, PH = 2.43, PD = 0.2;
  add(door, mesh(slab(PW, PH, 0.1, PD, 0.014), mDoorEdge), 0, 0, -PD - 0.005);
  const bz = -PD - 0.02;
  { const t = panelTex(); t.repeat.set(1.6, 1.1); t.offset.set(0.2, 0.45); const g = slab(1.06, 2.14, 0.1, 0.02, 0.008); const m = new THREE.MeshStandardMaterial({ color: 0x6f7c84, map: t, metalness: 0.75, roughness: 0.45 }); add(door, mesh(g, m), 0, 0, bz - 0.022).rotation.y = Math.PI; }
  const gear = new THREE.Group(); add(door, gear, 0.03, 0, bz - 0.05);
  const gcy = (r: number, h: number, m: THREE.Material, seg = 32) => { const g = new THREE.CylinderGeometry(r, r, h, seg); g.rotateX(Math.PI / 2); return mesh(g, m); };
  gear.add(gcy(0.27, 0.05, mIn));
  for (let i = 0; i < 14; i++) { const a = (i / 14) * TAU; const tooth = add(gear, mesh(new THREE.BoxGeometry(0.06, 0.07, 0.05), mIn), Math.cos(a) * 0.29, Math.sin(a) * 0.29, 0); tooth.rotation.z = a + Math.PI / 2; }
  add(gear, gcy(0.12, 0.09, mLight), 0, 0, -0.02);
  const backRing = new THREE.TorusGeometry(0.2, 0.012, 8, 40); add(door, mesh(backRing, neon(TEAL, 3, 'ext', 1)), 0.03, 0, bz - 0.08);
  const bars: THREE.Mesh[] = []; const bolts: THREE.Mesh[] = [];
  const boltG = new THREE.CylinderGeometry(0.048, 0.048, 0.26, 16); boltG.rotateZ(Math.PI / 2);
  const boltY = [0.92, 0.32, -0.32, -0.92];
  for (const y of boltY) {
    bars.push(add(door, mesh(new THREE.BoxGeometry(0.5, 0.055, 0.035), mLight), 0.36, y, bz - 0.045));
    bolts.push(add(door, mesh(boltG, mLight), PW / 2 + 0.04, y, -PD / 2 - 0.01));
    add(door, mesh(new THREE.BoxGeometry(0.12, 0.13, 0.06), mIn), 0.56, y, bz - 0.04);
    const link = add(door, mesh(new THREE.BoxGeometry(0.045, Math.abs(y) + 0.02, 0.03), mIn), 0.2, y / 2, bz - 0.035); link.rotation.z = 0;
  }
  for (const sy of [-1, 1]) {
    add(door, mesh(new THREE.BoxGeometry(0.05, 0.85, 0.035), mLight), 0.03, sy * 0.7, bz - 0.045);
    add(door, mesh(new THREE.BoxGeometry(0.34, 0.03, 0.02), neon(TEAL, 2.6, 'ext', 1)), -0.3, sy * 0.98, bz - 0.035);
  }
  // hinges
  for (const y of [0.86, -0.86]) for (let k = -1; k <= 1; k++) add(root, mesh(new THREE.CylinderGeometry(0.062, 0.062, 0.15, 16), k === 0 ? mLight : mDoorEdge), HX - 0.03, y + k * 0.158, HZ + 0.02);

  // dial: fixed bezel, spinning hand-wheel
  const dial = new THREE.Group(); add(door, dial, 0.033, 0.005, 0.074);
  const lathe = (pts: [number, number][], m: THREE.Material, seg = 56) => { const g = new THREE.LatheGeometry(pts.map(([r, z]) => new THREE.Vector2(r, z)), seg); g.rotateX(Math.PI / 2); return mesh(g, m); };
  dial.add(lathe([[0, 0.012], [0.16, 0.012], [0.17, 0.03], [0.2, 0.03], [0.21, 0.016], [0.27, 0.016], [0.285, 0.034], [0.315, 0.034], [0.33, 0.0]], steel(0x20272c, 0.42, 1)));
  const ringOuter = mesh(new THREE.TorusGeometry(0.24, 0.008, 8, 64), neon(TEAL, 4.2)); add(dial, ringOuter, 0, 0, 0.022);
  const tickMat = new THREE.MeshBasicMaterial({ color: 0xffffff });
  const TICKS = 36; const ticks = new THREE.InstancedMesh(new THREE.BoxGeometry(0.006, 0.022, 0.004), tickMat, TICKS);
  const dummy = new THREE.Object3D();
  for (let i = 0; i < TICKS; i++) { const a = (i / TICKS) * TAU; dummy.position.set(Math.sin(a) * 0.3, Math.cos(a) * 0.3, 0.037); dummy.rotation.set(0, 0, -a); dummy.updateMatrix(); ticks.setMatrixAt(i, dummy.matrix); ticks.setColorAt(i, new THREE.Color(0, 0.3, 0.25)); }
  dial.add(ticks);
  const wheel = new THREE.Group(); add(dial, wheel, 0, 0, 0.05);
  const spokeG = new THREE.CylinderGeometry(0.024, 0.028, 0.2, 14); const gripG = new THREE.CylinderGeometry(0.036, 0.036, 0.075, 16); const capG = new THREE.SphereGeometry(0.036, 14, 8);
  for (let i = 0; i < 6; i++) {
    const a = (i / 6) * TAU; const arm = new THREE.Group(); arm.rotation.z = a; wheel.add(arm);
    add(arm, mesh(spokeG, mLight), 0, 0.2, 0.03); add(arm, mesh(gripG, steel(0x4a555c, 0.35, 1)), 0, 0.325, 0.03);
    const cap = add(arm, mesh(capG, mLight), 0, 0.362, 0.03); cap.scale.y = 0.5;
  }
  wheel.add(lathe([[0, 0.085], [0.085, 0.085], [0.1, 0.07], [0.118, 0.07], [0.13, 0.05], [0.13, 0.0]], mLight, 48));
  const hubRing = mesh(new THREE.TorusGeometry(0.095, 0.006, 8, 48), neon(CYAN, 3.2)); add(wheel, hubRing, 0, 0, 0.086);
  const tHub = tex('hub.webp');
  const mHub = new THREE.MeshStandardMaterial({ map: tHub, emissive: 0xffffff, emissiveMap: tHub, emissiveIntensity: 1.5, roughness: 0.3, metalness: 0.2, transparent: true });
  add(wheel, mesh(new THREE.CircleGeometry(0.09, 40), mHub), 0, 0, 0.0865);
  // scanner bar and glow
  const scanMat = new THREE.MeshBasicMaterial({ map: canvasTex(64, 16, (c) => { const g = c.createLinearGradient(0, 0, 0, 16); g.addColorStop(0, 'rgba(0,0,0,0)'); g.addColorStop(0.5, '#fff'); g.addColorStop(1, 'rgba(0,0,0,0)'); c.fillStyle = g; c.fillRect(0, 0, 64, 16); }), color: 0x7dffe9, transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
  const scanBar = add(door, mesh(new THREE.PlaneGeometry(0.31, 0.05), scanMat), 0.567, 0.16, 0.078);
  const scanGlowMat = new THREE.MeshBasicMaterial({ map: radialTex([[0, 'rgba(255,255,255,.9)'], [1, 'rgba(255,255,255,0)']], 128), color: TEAL, transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
  const scanGlow = add(door, mesh(new THREE.PlaneGeometry(0.75, 0.85), scanGlowMat), 0.567, 0.15, 0.08);
  // seam light that leaks before the door moves
  const seamMat = new THREE.MeshBasicMaterial({ color: 0xbffff3, transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
  const seam = add(root, mesh(slab(OW + 0.05, OH + 0.05, 0.12, 0.004, 0, [OW - 0.01, OH - 0.01, 0.105]), seamMat), 0, 0, 0.004);

  // ---------- light spilling out of the vault ----------
  const spillMat = new THREE.ShaderMaterial({
    uniforms: { uOpacity: { value: 0 }, uColor: { value: TEAL.clone() } },
    vertexShader: 'varying vec2 vUv; void main(){ vUv=uv; gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.0); }',
    fragmentShader: 'varying vec2 vUv; uniform float uOpacity; uniform vec3 uColor; void main(){ float a=pow(clamp(1.0-vUv.y,0.0,1.0),2.2)*smoothstep(0.0,0.2,vUv.x)*(1.0-smoothstep(0.8,1.0,vUv.x)); gl_FragColor=vec4(uColor*a*uOpacity,1.0); }',
    transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, side: THREE.DoubleSide,
  });
  {
    const w = OW - 0.06, h = OH - 0.06, len = 2.6, gr = 1.9; const c = [[-w / 2, -h / 2], [w / 2, -h / 2], [w / 2, h / 2], [-w / 2, h / 2]];
    const p: number[] = [], uv: number[] = [], ix: number[] = [];
    for (let i = 0; i < 4; i++) {
      const a = c[i], b = c[(i + 1) % 4], o = i * 4;
      p.push(a[0], a[1], 0, b[0], b[1], 0, b[0] * gr, b[1] * gr, len, a[0] * gr, a[1] * gr, len); uv.push(0, 0, 1, 0, 1, 1, 0, 1); ix.push(o, o + 1, o + 2, o, o + 2, o + 3);
    }
    const g = new THREE.BufferGeometry(); g.setAttribute('position', new THREE.Float32BufferAttribute(p, 3)); g.setAttribute('uv', new THREE.Float32BufferAttribute(uv, 2)); g.setIndex(ix);
    add(root, mesh(g, spillMat), 0, 0, -0.05);
  }
  const mouthMat = new THREE.MeshBasicMaterial({ map: radialTex([[0, 'rgba(160,255,240,.9)'], [0.6, 'rgba(0,244,200,.25)'], [1, 'rgba(0,244,200,0)']]), transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
  add(root, mesh(new THREE.PlaneGeometry(OW * 1.5, OH * 1.25), mouthMat), 0, -0.1, -0.32);

  // ---------- prize ----------
  const prize = new THREE.Group(); root.add(prize); prize.visible = false;
  const tokenFace = document.createElement('canvas'); tokenFace.width = tokenFace.height = 512;
  const tToken = new THREE.CanvasTexture(tokenFace); tToken.colorSpace = THREE.SRGBColorSpace; tToken.anisotropy = 8;
  const mToken = new THREE.MeshStandardMaterial({ map: tToken, emissive: 0xffffff, emissiveMap: tToken, emissiveIntensity: 0.62, metalness: 0.3, roughness: 0.25 });
  const token = new THREE.Group(); prize.add(token);
  { const g = new THREE.CylinderGeometry(0.36, 0.36, 0.06, 6); g.rotateX(Math.PI / 2); g.rotateZ(Math.PI / 6); token.add(mesh(g, steel(0x8e9ba2, 0.28, 0.6))); }
  for (const s of [1, -1]) {
    const f = add(token, mesh(new THREE.CircleGeometry(0.325, 6), mToken), 0, 0, s * 0.0312); f.rotation.z = Math.PI / 6 * 0; if (s < 0) f.rotation.y = Math.PI;
    const r = add(token, mesh(new THREE.RingGeometry(0.325, 0.345, 6), neon(new THREE.Color(0x9ffff0), 5, 'plinth', 1)), 0, 0, s * 0.0316); if (s < 0) r.rotation.y = Math.PI;
  }
  const frame = new THREE.Group(); prize.add(frame);
  { const g = slab(0.86, 0.86, 0.09, 0.012, 0, [0.81, 0.81, 0.075]); add(frame, mesh(g, neon(new THREE.Color(0x9ffff0), 5, 'plinth', 1)), 0, 0, -0.006);
    add(frame, mesh(new THREE.PlaneGeometry(0.82, 0.82), new THREE.MeshBasicMaterial({ color: 0x03100e, transparent: true, opacity: 0.55 })), 0, 0, -0.012); }
  const haloMat = new THREE.MeshBasicMaterial({ map: radialTex([[0, 'rgba(210,255,248,.95)'], [0.25, 'rgba(0,244,200,.5)'], [1, 'rgba(0,244,200,0)']]), transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
  const halo = mesh(new THREE.PlaneGeometry(1.9, 1.9), haloMat); root.add(halo);
  const raysMat = new THREE.MeshBasicMaterial({ map: canvasTex(512, 512, (c) => {
    c.translate(256, 256);
    for (let i = 0; i < 28; i++) { c.rotate(TAU / 28 + (hash(i) - 0.5) * 0.12); const w = 0.02 + hash(i + 4) * 0.05, l = 150 + hash(i + 8) * 100; const g = c.createLinearGradient(0, 0, l, 0); g.addColorStop(0, 'rgba(160,255,240,.55)'); g.addColorStop(1, 'rgba(0,244,200,0)'); c.fillStyle = g; c.beginPath(); c.moveTo(0, 0); c.lineTo(l, -l * w); c.lineTo(l, l * w); c.closePath(); c.fill(); }
  }), transparent: true, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0 });
  const rays = mesh(new THREE.PlaneGeometry(2.5, 2.5), raysMat); root.add(rays);
  let prizeKind: 'credit' | 'image' | 'text' = 'credit';
  function drawToken(label: string, sub: string) {
    const c = tokenFace.getContext('2d')!; c.setTransform(1, 0, 0, 1, 0, 0); c.clearRect(0, 0, 512, 512);
    const g = c.createRadialGradient(256, 230, 20, 256, 256, 270); g.addColorStop(0, '#0c3a33'); g.addColorStop(0.6, '#04201c'); g.addColorStop(1, '#010807');
    c.fillStyle = g; c.fillRect(0, 0, 512, 512);
    c.strokeStyle = 'rgba(0,244,200,.16)'; c.lineWidth = 1.5;
    for (let r = 60; r < 250; r += 14) { c.beginPath(); c.arc(256, 256, r, 0, TAU); c.stroke(); }
    c.strokeStyle = 'rgba(0,244,200,.55)'; c.lineWidth = 3; c.beginPath();
    for (let i = 0; i < 6; i++) { const a = (i / 6) * TAU; const x = 256 + Math.cos(a) * 214, y = 256 + Math.sin(a) * 214; i ? c.lineTo(x, y) : c.moveTo(x, y); }
    c.closePath(); c.stroke();
    c.textAlign = 'center'; c.textBaseline = 'middle';
    let fs = 190; c.font = `700 ${fs}px Oxanium, sans-serif`;
    while (c.measureText(label).width > 330 && fs > 60) { fs -= 8; c.font = `700 ${fs}px Oxanium, sans-serif`; }
    c.shadowColor = '#00F4C8'; c.shadowBlur = 22; c.fillStyle = '#eafffb'; c.fillText(label, 256, 246);
    c.shadowBlur = 6; c.fillStyle = '#7dffe9'; c.font = '700 36px "Chakra Petch", Oxanium, sans-serif';
    const spaced = sub.split('').join('  '); c.fillText(spaced, 256, 362);
    c.shadowBlur = 0; c.fillStyle = 'rgba(0,244,200,.7)'; c.fillRect(196, 136, 120, 3);
    tToken.needsUpdate = true;
  }

  // ---------- lights ----------
  scene.add(new THREE.HemisphereLight(0x5a7a8c, 0x050708, 0.5));
  const key = new THREE.DirectionalLight(0xdcecff, 2.3); key.position.set(-3.5, 4.5, 7); scene.add(key);
  const rimL = new THREE.DirectionalLight(0x00f4c8, 1.5); rimL.position.set(5, 2.5, -3); scene.add(rimL);
  const fill = new THREE.DirectionalLight(0x1e8fff, 0.9); fill.position.set(-6, 0.5, -1); scene.add(fill);
  const alarmLight = add(root, new THREE.PointLight(0xff2a2a, 0, 9, 1.6), 0.2, 0.2, 1.8);
  const scanLight = add(door, new THREE.PointLight(0x00f4c8, 0, 2.2, 1.8), 0.56, 0.15, 0.4);

  // ---------- particles ----------
  const uScale = { value: 800 };
  const sparks = new Particles(520, true, uScale); const smoke = new Particles(90, false, uScale); const motes = new Particles(70, true, uScale);
  root.add(smoke.points, sparks.points, motes.points);
  const V = () => new THREE.Vector3();
  const rnd = (a = 1) => (Math.random() - 0.5) * 2 * a;
  function sparkBurst(at: THREE.Vector3, n: number, dir: THREE.Vector3, speed: number, spread: number, col: THREE.Color[], size = 0.035, life = 0.7, grav = 5) {
    for (let i = 0; i < n; i++) {
      const v = dir.clone().multiplyScalar(speed * (0.35 + Math.random() * 0.9)).add(V().set(rnd(spread), rnd(spread), rnd(spread)));
      sparks.emit(at, v, col[(Math.random() * col.length) | 0], 1, size * (0.5 + Math.random()), life * (0.5 + Math.random() * 0.8), grav, 1.6);
    }
  }
  function puff(at: THREE.Vector3, dir: THREE.Vector3, n = 5) {
    for (let i = 0; i < n; i++) smoke.emit(at.clone().add(V().set(rnd(0.05), rnd(0.05), 0)), dir.clone().multiplyScalar(0.5 + Math.random() * 0.8).add(V().set(rnd(0.12), 0.15 + rnd(0.1), rnd(0.1))), new THREE.Color(0x9fd8cf), 0.045, 0.22 + Math.random() * 0.2, 0.55 + Math.random() * 0.35, -0.1, 2.4);
  }
  const SPARK_COLS = [TEAL, new THREE.Color(0x9ffff0), new THREE.Color(0xffffff), new THREE.Color(0xffd66b)];

  // ---------- post ----------
  const composer = new EffectComposer(renderer, new THREE.WebGLRenderTarget(256, 256, { type: THREE.HalfFloatType, samples: 4 }));
  composer.addPass(new RenderPass(scene, camera));
  const bloom = new UnrealBloomPass(new THREE.Vector2(256, 256), 0.42, 0.5, 0.9);
  composer.addPass(bloom); composer.addPass(new OutputPass());
  let useBloom = true;

  // ---------- state ----------
  type Phase = 'idle' | 'scan' | 'spin' | 'win' | 'lose';
  let phase: Phase = 'idle', t = 0, clock = 0, fired = 0, pendingResult: { win: boolean } | null = null, quiet = false;
  let W = 1, H = 1, shake = 0, px = 0, py = 0, tpx = 0, tpy = 0, kick = 0, nudge = 0, closing = 0, trans = 0, wheelBase = 0, wheelNow = 0;
  const cur = { swing: 0, interior: 0, alarm: 0 }, from = { swing: 0, interior: 0, alarm: 0 }; const poseFrom: Pose = { ...POSE.idle };
  const ev = (e: VaultEvent) => { if (opts.onEvent) opts.onEvent(e); };
  const wp = (o: THREE.Object3D) => o.getWorldPosition(V());
  const EVENTS: Record<Phase, [number, () => void, boolean?][]> = {
    idle: [],
    spin: [],
    scan: [[0.05, () => ev('scan')]],
    win: [
      [0.02, () => ev('granted')], [0.4, () => ev('dial')],
      [2.2, () => { ev('clunk'); shake = Math.max(shake, 0.55); kick = 1; }],
      ...boltY.map((_, i): [number, () => void] => [2.62 + i * 0.14, () => { ev('bolt'); shake = Math.max(shake, 0.16); if (!quiet) sparkBurst(V().set(OW / 2 + 0.02, boltY[i], 0.06), 9, V().set(0.4, 0.3, 1), 1.6, 0.5, SPARK_COLS, 0.022, 0.4); }]),
      [3.3, () => { ev('unseat'); shake = Math.max(shake, 0.32); if (!quiet) for (let i = 0; i < 7; i++) { puff(V().set(OW / 2 + 0.05, -1.1 + i * 0.36, 0.08), V().set(0.9, 0, 0.5), 2); puff(V().set(-0.55 + i * 0.18, DH / 2 - 0.02, 0.08), V().set(0, 0.6, 0.5), 1); } }],
      [3.62, () => ev('swing')], [4.15, () => ev('power')],
      [5.58, () => { ev('doorstop'); shake = Math.max(shake, 0.22); }],
      [5.72, () => ev('prize')],
      [6.25, () => { if (!quiet) { const at = V().set(0, plinthTop + 0.85, prizeZ + 0.2); sparkBurst(at, 150, V().set(0, 0.5, 0.6), 2.6, 1.9, SPARK_COLS, 0.04, 1.3, 2.6); } }],
      [6.85, () => ev('result'), true],
      [7.55, () => { if (!quiet) sparkBurst(V().set(0, 0.02, 1.0), 60, V().set(0, 0.3, 0.2), 1.6, 1.6, SPARK_COLS, 0.03, 0.9, 1.8); }],
    ],
    lose: [
      [0.02, () => ev('granted')], [0.4, () => ev('dial')],
      [1.5, () => { ev('jam'); shake = Math.max(shake, 0.7); kick = 1; if (!quiet) sparkBurst(wp(wheel), 26, V().set(0, 0.2, 1), 1.8, 0.9, [new THREE.Color(0xff8a5a), new THREE.Color(0xffd66b), new THREE.Color(0xffffff)], 0.026, 0.5); }],
      [1.58, () => ev('alarm')], [2.45, () => ev('result'), true], [2.9, () => ev('held')],
    ],
  };

  const pose: Pose = { ...POSE.idle };
  function camPose(tr: [number, string][], tt: number) {
    let i = 0; while (i < tr.length - 1 && tt >= tr[i + 1][0]) i++;
    const a = POSE[tr[i][1]], b = POSE[tr[Math.min(i + 1, tr.length - 1)][1]];
    const k = i < tr.length - 1 ? eio(seg(tt, tr[i][0], tr[i + 1][0])) : 1;
    (Object.keys(pose) as (keyof Pose)[]).forEach((key) => { pose[key] = lerp(a[key], b[key], k); });
  }
  const tmpC = new THREE.Color();
  function evaluate() {
    const g = clock; let wheelA = 0, swing = 0, unseat = 0, alarm = 0, extLevel = 0.82 + 0.18 * Math.sin(g * 1.7), scanA = 0, scanG = 0.25 + 0.2 * Math.sin(g * 2.6), seamA = 0, interior = 0;
    let prizeT = 0, prizeFwd = 0, rattle = 0, chase = -1, dialGlow = 1;
    const bolt = [0, 0, 0, 0]; const power = [0, 0, 0];
    camPose(CAM[phase], t);
    if (phase === 'scan') {
      scanA = seg(t, 0.15, 0.4); scanG = 0.6 + 0.4 * Math.sin(t * 9);
      scanBar.position.y = 0.16 + 0.19 * Math.sin(t * 4.4);
    } else if (phase === 'spin') {
      // the draw is running: the wheel turns steadily until a result arrives
      const turns = 0.5 * (t + 0.8 * Math.exp(-t / 0.8) - 0.8);
      wheelA = -TAU * turns; chase = turns % 1; dialGlow = 1.5 + 0.4 * Math.sin(t * 3);
      scanA = seg(t, 0.1, 0.4); scanG = 0.7 + 0.4 * Math.sin(t * 7); scanBar.position.y = 0.16 + 0.19 * Math.sin(t * 3.6);
      extLevel = 1.05 + 0.2 * Math.sin(t * 2.2);
    } else if (phase === 'win') {
      scanG = lerp(1.6, 0.35, seg(t, 0, 0.8)); scanA = 1 - seg(t, 0, 0.3);
      const sp = seg(t, 0.4, 2.2);
      wheelA = -TAU * 2.5 * (sp < 1 ? eio(sp) : 1) - 0.16 * Math.sin(Math.PI * seg(t, 2.2, 2.6)) * (1 - seg(t, 2.2, 2.6));
      chase = sp > 0 && sp < 1 ? eio(sp) * 2.5 : -1; dialGlow = 1 + 0.8 * Math.sin(Math.PI * sp) + 1.2 * (1 - seg(t, 2.2, 2.8)) * (t > 2.2 ? 1 : 0);
      for (let i = 0; i < 4; i++) bolt[i] = eio(seg(t, 2.62 + i * 0.14, 2.86 + i * 0.14));
      seamA = seg(t, 2.7, 3.3) * (1 - seg(t, 3.6, 4.3)) * (0.75 + 0.25 * Math.sin(t * 30));
      unseat = eoBack(seg(t, 3.3, 3.62));
      const s = seg(t, 3.62, 5.6); swing = 121 * (s * s * (3 - 2 * s) * 0.55 + eio(s) * 0.45) - 2.2 * Math.sin(Math.PI * seg(t, 5.6, 6.3)) * (1 - seg(t, 5.6, 6.3));
      for (let i = 0; i < 3; i++) { const p = seg(t, 4.15 + i * 0.22, 4.5 + i * 0.22); power[i] = p >= 1 ? 1 : p > 0 ? (hash(Math.floor(t * 34) + i * 7) > 0.45 ? 0.3 + p * 0.7 : 0.06) : 0; }
      interior = (power[0] + power[1] + power[2]) / 3;
      prizeT = seg(t, 5.72, 6.9); prizeFwd = eio(seg(t, 6.5, 7.7));
      extLevel = lerp(extLevel, 1.25, seg(t, 2.2, 3));
    } else if (phase === 'lose') {
      scanG = lerp(1.6, 0.35, seg(t, 0, 0.8)); scanA = 1 - seg(t, 0, 0.3);
      const sp = seg(t, 0.4, 1.5);
      wheelA = -TAU * 1.35 * ei(sp) * (1 / 1) + TAU * 0.02 * Math.sin(seg(t, 1.5, 1.75) * Math.PI * 3) * (1 - seg(t, 1.5, 1.75)) + TAU * 0.35 * eio(seg(t, 1.85, 2.9));
      chase = sp > 0 && sp < 1 ? ei(sp) * 1.35 : -1;
      alarm = seg(t, 1.5, 1.56);
      const pulses = seg(t, 1.5, 3.0); extLevel = alarm > 0 ? lerp(1.7 * (0.45 + 0.55 * Math.abs(Math.cos(pulses * Math.PI * 3))), 0.55, seg(t, 2.9, 3.2)) : extLevel;
      rattle = alarm * (1 - seg(t, 1.5, 2.1)) * Math.sin(t * 70);
      dialGlow = alarm > 0 ? extLevel : 1 + 0.8 * sp;
    }
    if (phase === 'idle' && closing > 0) {
      // the safe shutting itself again for the next keycard
      const k = eio(closing); swing = from.swing * k; interior = from.interior * seg(closing, 0.35, 1); alarm = from.alarm * closing; power.fill(interior);
      (Object.keys(pose) as (keyof Pose)[]).forEach((key) => { pose[key] = lerp(POSE.idle[key], poseFrom[key], k); });
    }
    if (trans > 0) { const k = eio(trans); (Object.keys(pose) as (keyof Pose)[]).forEach((key) => { pose[key] = lerp(pose[key], poseFrom[key], k); }); }
    cur.swing = swing; cur.interior = interior; cur.alarm = alarm;
    if (phase === 'idle' && nudge > 0) { wheelA = 0.22 * nudge * Math.sin(nudge * 22); scanG += nudge * 1.2; }
    // door
    pivot.rotation.y = -THREE.MathUtils.degToRad(swing) + rattle * 0.006;
    pivot.position.z = HZ + unseat * 0.045;
    wheelNow = wheelBase + wheelA; wheel.rotation.z = wheelNow; gear.rotation.z = -wheelNow * 0.5;
    bolts.forEach((b, i) => { b.position.x = PW / 2 + 0.04 - bolt[i] * 0.2; bars[i].position.x = 0.36 - bolt[i] * 0.2; });
    // lights and neon
    for (const n of neons) {
      let lvl = n.group === 'ext' ? extLevel * (n.idx === 1 ? 0.25 + 0.75 * Math.max(interior, alarm) : 1) : n.group === 'int' ? power[n.idx] : interior * (0.35 + 0.65 * seg(t, 5.5, 5.9));
      n.m.emissive.copy(n.base).lerp(RED, n.group === 'ext' ? alarm : 0); n.m.emissiveIntensity = n.gain * lvl;
    }
    if (alarm > 0.5 && mFace.emissiveMap !== tMask) { mFace.emissiveMap = tMask; mFace.emissive.copy(RED); }
    if (alarm <= 0.5 && mFace.emissiveMap !== tGlow) { mFace.emissiveMap = tGlow; mFace.emissive.set(0xffffff); }
    mFace.emissiveIntensity = (alarm > 0.5 ? 1.9 : 1.0) * extLevel;
    mHub.emissiveIntensity = 0.3 * dialGlow; mHub.emissive.set(0xffffff).lerp(RED, alarm);
    (ringOuter.material as THREE.MeshStandardMaterial).emissiveIntensity = 1.5 * dialGlow;
    for (let i = 0; i < TICKS; i++) {
      let v = 0.16;
      if (chase >= 0) { const d = ((i / TICKS - (chase % 1)) % 1 + 1) % 1; v = 0.16 + 3.2 * Math.pow(1 - d, 6); }
      else if (phase === 'win' && t > 2.2) v = 0.3 + 2.4 * (1 - seg(t, 2.2, 3.4));
      tmpC.copy(TEAL).lerp(RED, alarm).multiplyScalar(alarm > 0 ? 1.4 * extLevel : v); ticks.setColorAt(i, tmpC);
    }
    ticks.instanceColor!.needsUpdate = true;
    scanMat.opacity = scanA * 0.95; scanGlowMat.opacity = clamp(scanG * 0.3) * (alarm > 0 ? 1.6 : 1); scanGlowMat.color.copy(TEAL).lerp(RED, alarm);
    scanLight.intensity = scanG * 1.1; scanLight.color.copy(TEAL).lerp(RED, alarm);
    seamMat.opacity = seamA * 0.9;
    alarmLight.intensity = alarm * 26 * Math.max(0, extLevel - 0.5);
    lCeil.intensity = interior * 2.1; lPlinth.intensity = interior * 1.6 * (0.4 + 0.6 * seg(t, 5.6, 6.1));
    const openK = clamp(swing / 60);
    spillMat.uniforms.uOpacity.value = interior * openK * 0.09; mouthMat.opacity = interior * openK * 0.07;
    hazes.forEach((h, i) => { (h.material as THREE.MeshBasicMaterial).opacity = interior * 0.035; const m = (h.material as THREE.MeshBasicMaterial).map!; m.offset.set(g * 0.012 * (i ? -1 : 1), g * 0.02 + i * 0.4); });
    beamMat.uniforms.uOpacity.value = interior * (0.25 + 0.75 * seg(t, 5.6, 6.2)) * 0.4; beamMat.uniforms.uTime.value = g;
    padMat.opacity = interior * (0.3 + 0.7 * seg(t, 5.6, 6.0));
    floorGlowMat.opacity = 0.06 + 0.26 * interior * openK; floorGlowMat.color.copy(TEAL).lerp(RED, alarm);
    rimL.color.copy(TEAL).lerp(RED, alarm);
    // prize
    prize.visible = prizeT > 0;
    if (prize.visible) {
      const rise = eo(prizeT), bob = Math.sin(g * 1.6) * 0.022 * rise;
      const y = lerp(lerp(plinthTop + 0.05, -0.2, rise), 0.02, prizeFwd) + bob, z = lerp(prizeZ, 1.0, prizeFwd);
      prize.position.set(0, y, z);
      const sc = lerp(0.2, 1, eoBack(seg(prizeT, 0, 0.75))) * lerp(1, 1.22, prizeFwd);
      prize.scale.setScalar(sc);
      prize.rotation.y = Math.pow(1 - rise, 2) * TAU * 2.5 + Math.sin(g * 0.9) * 0.2 * rise; prize.rotation.x = Math.sin(g * 1.1) * 0.05;
      token.visible = prizeKind !== 'image'; frame.visible = prizeKind === 'image';
      halo.position.set(0, y, z - 0.25); rays.position.set(0, y, z - 0.3); rays.rotation.z = g * 0.12;
      const flash = Math.sin(Math.PI * seg(t, 6.15, 6.9));
      haloMat.opacity = 0.16 * rise + 0.26 * flash; raysMat.opacity = 0.12 * seg(t, 6.2, 6.8) + 0.35 * flash;
    } else { haloMat.opacity = 0; raysMat.opacity = 0; }
    // camera
    px += (tpx - px) * 0.06; py += (tpy - py) * 0.06;
    const aspect = W / H, tanV = Math.tan(THREE.MathUtils.degToRad(camera.fov / 2));
    const dist = Math.max(pose.h / 2 / tanV, pose.w / 2 / (tanV * aspect));
    const sway = phase === 'idle' ? Math.sin(g * 0.45) * 3 : Math.sin(g * 0.5) * 0.8;
    const yaw = THREE.MathUtils.degToRad(pose.yaw + sway + px * 5), pitch = THREE.MathUtils.degToRad(pose.pitch - py * 3);
    const sh = shake * shake;
    camera.position.set(pose.tx + Math.sin(yaw) * Math.cos(pitch) * dist + sh * 0.07 * Math.sin(g * 71), pose.ty + Math.sin(pitch) * dist + sh * 0.07 * Math.sin(g * 93 + 1), pose.tz + Math.cos(yaw) * Math.cos(pitch) * dist - kick * 0.12);
    camera.lookAt(pose.tx + sh * 0.02 * Math.sin(g * 57), pose.ty, pose.tz);
    if (opts.onPrizeAnchor) {
      if (prize.visible && prizeKind === 'image') {
        const p = V().set(0, 0, 0).applyMatrix4(prize.matrixWorld).project(camera), q = V().set(0, 0.4, 0).applyMatrix4(prize.matrixWorld).project(camera);
        opts.onPrizeAnchor((p.x * 0.5 + 0.5) * W, (-p.y * 0.5 + 0.5) * H, Math.abs(q.y - p.y) * H, seg(prizeT, 0.55, 0.9) * Math.abs(Math.cos(prize.rotation.y)));
      } else opts.onPrizeAnchor(0, 0, 0, 0);
    }
  }
  function step(dt: number) {
    clock += dt; t += dt;
    const list = EVENTS[phase];
    while (fired < list.length && t >= list[fired][0]) { const e = list[fired++]; if (!quiet || e[2]) e[1](); }
    if (phase === 'scan' && pendingResult && t >= 1.35) { phase = pendingResult.win ? 'win' : 'lose'; pendingResult = null; t = 0; fired = 0; }
    shake = Math.max(0, shake - dt * 1.5); kick = Math.max(0, kick - dt * 5); nudge = Math.max(0, nudge - dt * 1.6);
    trans = Math.max(0, trans - dt / 0.9);
    if (closing > 0) { closing = Math.max(0, closing - dt / 0.9); if (closing === 0 && from.swing > 0) { ev('doorstop'); shake = Math.max(shake, 0.3); } }
    if (phase === 'win' && t > 4.4 && !quiet && Math.random() < dt * 14) motes.emit(V().set(rnd(0.6), rFloor + Math.random() * 2.4, rz + rnd(0.6)), V().set(rnd(0.03), 0.05 + Math.random() * 0.08, rnd(0.03)), TEAL, 0.5, 0.016 + Math.random() * 0.02, 3 + Math.random() * 2, 0, 0);
    sparks.update(dt); smoke.update(dt); motes.update(dt);
    evaluate();
  }
  function render() { prize.updateMatrixWorld(); if (useBloom) composer.render(); else renderer.render(scene, camera); }

  function resize() {
    const r = canvas.getBoundingClientRect(); if (!r.width || !r.height) return;
    W = r.width; H = r.height;
    const dpr = Math.min(window.devicePixelRatio || 1, W < 520 ? 2 : 1.75) * quality;
    renderer.setPixelRatio(dpr); renderer.setSize(W, H, false); composer.setPixelRatio(dpr); composer.setSize(W, H);
    camera.aspect = W / H; camera.updateProjectionMatrix();
    uScale.value = (H * dpr) / (2 * Math.tan(THREE.MathUtils.degToRad(camera.fov / 2)));
  }
  let quality = 1, raf = 0, last = 0, running = false, slow = 0, frames = 0, skipFrame = false, onScreen = true;
  function loop() {
    raf = requestAnimationFrame(loop);
    const now = performance.now(); const dt = Math.min(0.05, (now - last) / 1000); last = now;
    // adapt: if frames are slow for a while, drop resolution, then bloom
    if (dt > 0.03) slow++; frames++;
    if (frames >= 90) { if (slow > 45) { if (quality > 0.7) { quality = 0.7; resize(); } else if (useBloom) useBloom = false; } slow = 0; frames = 0; }
    step(dt);
    // nothing much moves while the safe waits, so draw every other frame and save the battery
    if (phase === 'idle' && closing === 0 && nudge === 0 && shake === 0 && (skipFrame = !skipFrame)) return;
    render();
  }
  const onMove = (e: PointerEvent) => { tpx = clamp((e.clientX / window.innerWidth) * 2 - 1, -1, 1); tpy = clamp((e.clientY / window.innerHeight) * 2 - 1, -1, 1); };
  const onTilt = (e: DeviceOrientationEvent) => { if (e.gamma == null || e.beta == null) return; tpx = clamp(e.gamma / 25, -1, 1); tpy = clamp((e.beta - 45) / 30, -1, 1); };
  const onVis = () => { if (document.hidden || !onScreen) stop(); else if (wanted) start(); };
  const io = new IntersectionObserver((en) => { onScreen = en[0].isIntersecting; onVis(); }); io.observe(canvas);
  const ro = new ResizeObserver(resize); ro.observe(canvas);
  let wanted = false;
  function start() { wanted = true; if (running || document.hidden || !onScreen) return; running = true; last = performance.now(); raf = requestAnimationFrame(loop); }
  function stop() { running = false; cancelAnimationFrame(raf); }
  window.addEventListener('pointermove', onMove, { passive: true });
  window.addEventListener('deviceorientation', onTilt, { passive: true });
  document.addEventListener('visibilitychange', onVis);
  resize(); evaluate();
  if (pending === 0) resolveReady();

  const api = {
    ready,
    start,
    /** Compile shaders and draw one frame so the first visible frame does not hitch. */
    warm() { renderer.compile(scene, camera); render(); },
    setPrize(p: VaultPrize) { if (!p) return; prizeKind = p.kind; if (p.kind !== 'image') drawToken(p.label, p.sub ?? ''); },
    /** A tap on the locked safe: it rattles but stays shut. */
    nudge() { if (phase === 'idle' && nudge < 0.3) { nudge = 1; shake = Math.max(shake, 0.3); } },
    /** Shut the safe and get ready for another keycard. */
    reset() {
      if (phase === 'win' || phase === 'lose') { from.swing = cur.swing; from.interior = cur.interior; from.alarm = cur.alarm; Object.assign(poseFrom, pose); closing = 1; }
      else if (phase === 'spin' || phase === 'scan') { Object.assign(poseFrom, pose); trans = 1; }
      phase = 'idle'; t = 0; fired = 0; pendingResult = null; wheelBase = 0; sparks.clear(); smoke.clear(); motes.clear();
    },
    /** Live draw: keep the wheel turning until the result is in. */
    spin() { if (phase !== 'idle') return; Object.assign(poseFrom, pose); trans = 1; closing = 0; phase = 'spin'; t = 0; fired = 0; },
    scan() { if (phase !== 'idle') return; phase = 'scan'; t = 0; fired = 0; },
    resolve(win: boolean) {
      if (phase === 'scan') pendingResult = { win };
      else if (phase === 'idle' || phase === 'spin') { Object.assign(poseFrom, pose); trans = 1; wheelBase = phase === 'spin' ? wheelNow % TAU : 0; phase = win ? 'win' : 'lose'; t = 0; fired = 0; }
    },
    /** Jump straight to the end state (skip, or a keycard that was already scratched). */
    finish(win?: boolean) {
      if (win !== undefined) { phase = win ? 'win' : 'lose'; t = 0; fired = 0; pendingResult = null; }
      else if (phase === 'scan' && pendingResult) { phase = pendingResult.win ? 'win' : 'lose'; pendingResult = null; t = 0; fired = 0; }
      if (phase !== 'win' && phase !== 'lose') return;
      quiet = true; sparks.clear(); smoke.clear(); shake = 0; trans = 0; wheelBase = 0;
      const end = END[phase]; if (t < end) step(end - t);
      quiet = false;
    },
    get phase() { return phase; }, get time() { return t; },
    get done() { return (phase === 'win' || phase === 'lose') && t >= END[phase]; },
    destroy() { stop(); ro.disconnect(); io.disconnect(); window.removeEventListener('pointermove', onMove); window.removeEventListener('deviceorientation', onTilt); document.removeEventListener('visibilitychange', onVis); renderer.dispose(); pmrem.dispose(); },
    /** Test hooks: drive the clock by hand. */
    debug: { step, render, resize, set(p: Phase, time: number) { phase = p; t = 0; fired = 0; let left = time; while (left > 0) { const d = Math.min(1 / 30, left); step(d); left -= d; } }, bloom(on: boolean) { useBloom = on; } },
  };
  return api;
}
export type Vault = ReturnType<typeof createVault>;
