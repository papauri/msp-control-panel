// Screenshots of the LIVE licence panel, signed in, READ-ONLY (owner 2026-12-03: "full access to look at any
// screenshots / redesigns"). Used by Claude to check how real pages look.
//
//   node .claude/tools/panel-shot.mjs [--width=1440] [--height=900] [--viewport] [--local-assets] [--css-append=FILE] [--out=DIR] page.php "client.php?id=1" ...
//
// - Signs in as the dedicated preview admin (claude-preview@...). Its password and 2-step code secret live ONLY in
//   %LOCALAPPDATA%\msp-panel-preview\account.json (never in git, never printed). Delete the user on the Users page to
//   revoke it; then delete that folder.
// - Read-only by construction: every request that is not GET is blocked in the browser (so no form can be submitted),
//   as are logout and any other host. The only POST it ever lets through is the sign-in form itself.
// - Signs in inside Edge each run (Edge uses the PC's normal connection; shell commands have no web access by design).
// - Full-page PNGs by default (--viewport for the first screen only). Output: --out, default the OS temp folder.
// - Uses the installed Microsoft Edge in headless mode over the DevTools protocol; no packages needed (Node 22+).

import { readFileSync, writeFileSync, existsSync, mkdirSync, rmSync, mkdtempSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { spawn } from 'node:child_process';
import { createHmac } from 'node:crypto';

const ACC_DIR = join(process.env.LOCALAPPDATA || tmpdir(), 'msp-panel-preview');
const acc = JSON.parse(readFileSync(join(ACC_DIR, 'account.json'), 'utf8'));
const BASE = new URL(acc.base);

const args = process.argv.slice(2);
const opt = (k, d) => { const a = args.find((x) => x.startsWith(`--${k}=`)); return a ? a.split('=').slice(1).join('=') : d; };
const width = parseInt(opt('width', '1440'), 10);
const height = parseInt(opt('height', '900'), 10);
const viewportOnly = args.includes('--viewport');
// --local-assets: the live pages, but with THIS repo's public/assets (CSS, JS, fonts): preview a style change before it is deployed.
const cssAppend = opt('css-append', ''); // --css-append=FILE: extra CSS added to the end of app.css (try a theme); implies --local-assets
const localAssets = args.includes('--local-assets') || cssAppend !== '';
const ASSETS = join(import.meta.dirname, '..', '..', 'public', 'assets');
const MIME = { css: 'text/css', js: 'text/javascript', woff2: 'font/woff2', png: 'image/png', svg: 'image/svg+xml' };
const outDir = opt('out', join(tmpdir(), 'panel-shots'));
const pages = args.filter((a) => !a.startsWith('--'));
if (!pages.length) { console.error('usage: node panel-shot.mjs [--width=1440] [--out=DIR] page.php ...'); process.exit(2); }
mkdirSync(outDir, { recursive: true });

// ---- 2-step code (RFC 6238, SHA-1, 30 s, 6 digits) ----
function base32(s) {
  const al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; const out = [];
  for (const c of s.replace(/=+$/, '').toUpperCase()) { const v = al.indexOf(c); if (v < 0) continue; bits += v.toString(2).padStart(5, '0'); }
  for (let i = 0; i + 8 <= bits.length; i += 8) out.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(out);
}
function totp(secret, step) {
  const msg = Buffer.alloc(8); msg.writeBigUInt64BE(BigInt(step));
  const h = createHmac('sha1', base32(secret)).update(msg).digest();
  const o = h[h.length - 1] & 15;
  return String(((h.readUInt32BE(o) & 0x7fffffff) % 1e6)).padStart(6, '0');
}

// ---- Minimal DevTools client ----
class Cdp {
  constructor(url) { this.ws = new WebSocket(url); this.id = 0; this.wait = new Map(); this.handlers = new Map();
    this.ws.onmessage = (ev) => { const m = JSON.parse(ev.data);
      if (m.id && this.wait.has(m.id)) { const { ok, ko } = this.wait.get(m.id); this.wait.delete(m.id); m.error ? ko(new Error(m.error.message)) : ok(m.result); }
      else if (m.method) (this.handlers.get(m.method) || []).forEach((f) => f(m.params)); };
    this.open = new Promise((r, j) => { this.ws.onopen = r; this.ws.onerror = j; }); }
  send(method, params = {}) { const id = ++this.id; this.ws.send(JSON.stringify({ id, method, params }));
    return new Promise((ok, ko) => this.wait.set(id, { ok, ko })); }
  on(method, f) { if (!this.handlers.has(method)) this.handlers.set(method, []); this.handlers.get(method).push(f); }
  once(method, ms = 30000) { return new Promise((ok, ko) => { const t = setTimeout(() => ko(new Error(`timeout waiting for ${method}`)), ms);
    this.on(method, (p) => { clearTimeout(t); ok(p); }); }); }
}

const EDGE = ['C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Microsoft/Edge/Application/msedge.exe'].find(existsSync);
if (!EDGE) { console.error('Microsoft Edge not found'); process.exit(1); }

const profile = mkdtempSync(join(tmpdir(), 'panel-shot-'));
const port = 9300 + Math.floor(Math.random() * 500);
const edge = spawn(EDGE, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run',
  '--disable-extensions', '--hide-scrollbars', 'about:blank'], { stdio: 'ignore' });
try {
  let target;
  for (let i = 0; i < 50 && !target; i++) {
    await new Promise((r) => setTimeout(r, 200));
    try { target = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find((t) => t.type === 'page'); } catch { /* not up yet */ }
  }
  if (!target) throw new Error('Edge did not start');
  const c = new Cdp(target.webSocketDebuggerUrl); await c.open;
  await c.send('Page.enable'); await c.send('Network.enable');
  // Read-only guard: block every non-GET request, logout, and other hosts (fonts/scripts are self-hosted).
  // The one exception is the sign-in form's POST to login.php, allowed only while signing in.
  let signingIn = false;
  await c.send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
  c.on('Fetch.requestPaused', (p) => {
    const u = new URL(p.request.url);
    const own = u.host === BASE.host || u.protocol === 'data:';
    const ok = own && !/logout\.php/.test(u.pathname)
      && (p.request.method === 'GET' || (signingIn && p.request.method === 'POST' && /\/login\.php$/.test(u.pathname)));
    const m = ok && localAssets && p.request.method === 'GET' && u.host === BASE.host ? u.pathname.match(/\/assets\/([A-Za-z0-9._\/-]+)$/) : null;
    const local = m && !m[1].includes('..') ? join(ASSETS, m[1]) : '';
    if (local && existsSync(local)) {
      c.send('Fetch.fulfillRequest', { requestId: p.requestId, responseCode: 200, body: (/app\.css$/.test(local) && cssAppend ? Buffer.concat([readFileSync(local), Buffer.from([10]), readFileSync(cssAppend)]) : readFileSync(local)).toString('base64'),
        responseHeaders: [{ name: 'Content-Type', value: MIME[local.split('.').pop()] || 'application/octet-stream' }] });
      return;
    }
    c.send(ok ? 'Fetch.continueRequest' : 'Fetch.failRequest', ok ? { requestId: p.requestId } : { requestId: p.requestId, errorReason: 'BlockedByClient' });
  });
  const go = async (href) => { const l = c.once('Page.loadEventFired'); await c.send('Page.navigate', { url: href }); await l; };
  const evalJs = async (expression) => (await c.send('Runtime.evaluate', { expression, returnByValue: true })).result.value;

  // Reuse the last session (saved next to the account file) so repeated runs do not sign in each time: the panel allows
  // only 10 sign-ins per 15 minutes from one address.
  const SESSION_FILE = join(ACC_DIR, 'session.json');
  if (existsSync(SESSION_FILE)) {
    try {
      for (const ck of JSON.parse(readFileSync(SESSION_FILE, 'utf8'))) {
        await c.send('Network.setCookie', { name: ck.name, value: ck.value, url: BASE.href, secure: ck.secure, httpOnly: ck.httpOnly, sameSite: ck.sameSite });
      }
    } catch { /* a bad file: sign in again */ }
  }
  // Sign in inside the browser (the browser uses the PC's normal connection). A 2-step code works once per 30 s step,
  // so a failed try waits for the next step and tries once more.
  for (let attempt = 0; ; attempt++) {
    await go(new URL('login.php', BASE).href);
    if (!(await evalJs('location.pathname.endsWith("login.php")'))) break; // already signed in
    const code = totp(acc.totp_secret, Math.floor(Date.now() / 30000));
    signingIn = true;
    const loaded = c.once('Page.loadEventFired');
    await evalJs(`(() => { const f = document.querySelector('form[action="login.php"]');
      f.email.value = ${JSON.stringify(acc.email)}; f.password.value = ${JSON.stringify(acc.password)}; f.code.value = ${JSON.stringify(code)};
      f.submit(); return true; })()`);
    await loaded; signingIn = false;
    const path = await evalJs('location.pathname');
    if (/setup\.php$/.test(path)) throw new Error('the preview account asks for set-up: it was reset on the Users page');
    if (!/login\.php$/.test(path)) break;
    if (attempt >= 1) throw new Error('sign-in failed (account removed, locked, or too many tries)');
    await new Promise((r) => setTimeout(r, 31000 - (Date.now() % 30000)));
  }
  const { cookies } = await c.send('Network.getCookies', { urls: [BASE.href] });
  writeFileSync(SESSION_FILE, JSON.stringify(cookies.map(({ name, value, secure, httpOnly, sameSite }) => ({ name, value, secure, httpOnly, sameSite }))));
  await c.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 600 });
  for (const pg of pages) {
    const url = new URL(pg, BASE);
    const loaded = c.once('Page.loadEventFired');
    await c.send('Page.navigate', { url: url.href });
    await loaded; await new Promise((r) => setTimeout(r, 700));
    const { result } = await c.send('Runtime.evaluate', { expression: 'location.pathname.endsWith("login.php")', returnByValue: true });
    if (result.value) throw new Error('signed out while taking screenshots');
    let shot;
    if (viewportOnly) shot = await c.send('Page.captureScreenshot', { format: 'png' });
    else {
      const m = await c.send('Page.getLayoutMetrics');
      const h = Math.max(height, Math.min(Math.ceil(m.cssContentSize.height), 12000));
      // Grow the window to the whole page first, so the sidebar and the sticky action bar sit where they would at the end.
      await c.send('Emulation.setDeviceMetricsOverride', { width, height: h, deviceScaleFactor: 1, mobile: width < 600 });
      await new Promise((r) => setTimeout(r, 300));
      shot = await c.send('Page.captureScreenshot', { format: 'png' });
      await c.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 600 });
    }
    const file = join(outDir, `${pg.replace(/[^a-z0-9]+/gi, '_').replace(/_php/, '')}-${width}.png`);
    writeFileSync(file, Buffer.from(shot.data, 'base64'));
    console.log(file);
  }
} finally {
  edge.kill();
  await new Promise((r) => setTimeout(r, 500));
  try { rmSync(profile, { recursive: true, force: true }); } catch { /* Edge may still hold a lock */ }
}
process.exit(0);
