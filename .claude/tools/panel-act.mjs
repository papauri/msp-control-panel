// The billing lead's hands on the LIVE licence panel (owner 2026-12-04: "I want our billing lead to have an account
// and be able to access these things ... full privileges of anything I want it to do").
//
// Signs in as the dedicated panel user billing@promanaged-it.com ("Billing Lead"). Its password and 2-step code secret
// live ONLY in %LOCALAPPDATA%\msp-panel-billing\account.json (never in git, never printed). Every action is the real
// panel form, so the panel's own CSRF, once-tokens, checks and audit log apply, under this user's name.
// Revoke: Users page > remove billing@promanaged-it.com, then delete that folder.
//
//   node .claude/tools/panel-act.mjs setup                       first sign-in: finish set-up (temp password -> own password + codes)
//   node .claude/tools/panel-act.mjs text  "client.php?id=2" ...  print the page's visible text (read only)
//   node .claude/tools/panel-act.mjs shot  [--out=DIR] [--width=1280] page.php ...   full-page PNG (read only)
//   node .claude/tools/panel-act.mjs run   steps.json             do one named action: a list of steps (below)
//
// steps.json: { "action": "plain words of what this does (logged)", "steps": [
//   {"goto": "document.php?kind=quote"},                 open a page
//   {"fill": "input[name=customer_name]", "value": "x"}, set a field (input/textarea/select)
//   {"check": "input[name=x]", "value": true},           tick / untick
//   {"pick": "#catalog-pick", "option": "option[data-lifetime='1']"},  choose a select option by a selector
//   {"replace": "textarea.x", "find": "old words", "with": "new words"},  change one exact piece of a field's text
//   {"click": "button[name=action][value=save]"},        click (a submit button posts its form; waits for the next page)
//   {"text": true}, {"shot": "name"} ]}                  print the page text / save a screenshot of where it stands
//
// Guard (kept on purpose, owner can lift it): no POST to users.php, account.php, setup.php (after set-up), keys.php or
// logout.php and no "regen_key" post (a new hotel key stops the live hotel's current one), so this account cannot change
// users, sign-in details or signing keys, or sign itself out. Other hosts are
// blocked. Every POST it lets through is logged (time, page, action words; never form values) to actions.log next to
// the account file. Rules for USING it: the agent's brief must name the exact action; an email to a client, a payment,
// void or refund only when the owner's own message in the session says so for that one document.

import { readFileSync, writeFileSync, existsSync, mkdirSync, rmSync, mkdtempSync, appendFileSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { spawn } from 'node:child_process';
import { createHmac, randomBytes } from 'node:crypto';

const ACC_DIR = join(process.env.LOCALAPPDATA || tmpdir(), 'msp-panel-billing');
const ACC_FILE = join(ACC_DIR, 'account.json');
const acc = JSON.parse(readFileSync(ACC_FILE, 'utf8'));
const BASE = new URL(acc.base);
const LOG = join(ACC_DIR, 'actions.log');

const [mode, ...rest] = process.argv.slice(2);
const opt = (k, d) => { const a = rest.find((x) => x.startsWith(`--${k}=`)); return a ? a.split('=').slice(1).join('=') : d; };
const targets = rest.filter((a) => !a.startsWith('--'));
const width = parseInt(opt('width', '1280'), 10);
const outDir = opt('out', join(tmpdir(), 'panel-act'));
if (!['setup', 'text', 'shot', 'run'].includes(mode)) { console.error('usage: panel-act.mjs setup | text page... | shot page... | run steps.json'); process.exit(2); }

// ---- 2-step code (RFC 6238, SHA-1, 30 s, 6 digits) ----
function base32(s) {
  const al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; const out = [];
  for (const c of s.replace(/[=\s]+/g, '').toUpperCase()) { const v = al.indexOf(c); if (v < 0) continue; bits += v.toString(2).padStart(5, '0'); }
  for (let i = 0; i + 8 <= bits.length; i += 8) out.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(out);
}
function totp(secret) {
  const msg = Buffer.alloc(8); msg.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const h = createHmac('sha1', base32(secret)).update(msg).digest();
  const o = h[h.length - 1] & 15;
  return String(((h.readUInt32BE(o) & 0x7fffffff) % 1e6)).padStart(6, '0');
}
const newPassword = () => { const al = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
  return Array.from(randomBytes(32), (b) => al[b % al.length]).join(''); };
const waitNextStep = () => new Promise((r) => setTimeout(r, 31000 - (Date.now() % 30000)));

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
    const f = (p) => { clearTimeout(t); this.handlers.set(method, (this.handlers.get(method) || []).filter((x) => x !== f)); ok(p); };
    this.on(method, f); }); }
}

const EDGE = ['C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Microsoft/Edge/Application/msedge.exe'].find(existsSync);
if (!EDGE) { console.error('Microsoft Edge not found'); process.exit(1); }

let steps = null; let actionWords = '';
if (mode === 'run') {
  const spec = JSON.parse(readFileSync(targets[0], 'utf8'));
  actionWords = String(spec.action || '').trim();
  steps = Array.isArray(spec.steps) ? spec.steps : [];
  if (!actionWords || !steps.length) { console.error('steps.json needs "action" (plain words) and "steps"'); process.exit(2); }
}

const profile = mkdtempSync(join(tmpdir(), 'panel-act-'));
const port = 9800 + Math.floor(Math.random() * 500);
const edge = spawn(EDGE, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run',
  '--disable-extensions', '--hide-scrollbars', 'about:blank'], { stdio: 'ignore' });
let code = 0;
try {
  let target;
  for (let i = 0; i < 50 && !target; i++) {
    await new Promise((r) => setTimeout(r, 200));
    try { target = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find((t) => t.type === 'page'); } catch { /* not up yet */ }
  }
  if (!target) throw new Error('Edge did not start');
  const c = new Cdp(target.webSocketDebuggerUrl); await c.open;
  await c.send('Page.enable'); await c.send('Network.enable');

  // Guard: own host only; never logout; POSTs to the blocked pages refused; sign-in/set-up posts only while signing in.
  const BLOCKED_POST = /\/(users|account|keys|logout)\.php$/;
  let signingIn = false; let writes = mode === 'run'; let blocked = 0;
  await c.send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
  c.on('Fetch.requestPaused', (p) => {
    const u = new URL(p.request.url);
    const own = u.host === BASE.host || u.protocol === 'data:';
    const get = p.request.method === 'GET';
    const signPost = /\/(login|setup)\.php$/.test(u.pathname);
    // A new licence key stops the hotel's current key (live hotel offline until it is installed): never from here.
    // Fails closed: a post to the business page whose body the browser does not show us is refused too.
    const keyPost = /(^|&)action=regen_key(&|$)/.test(String(p.request.postData || ''))
      || (/\/tenant\.php$/.test(u.pathname) && !get && p.request.hasPostData && p.request.postData === undefined);
    const ok = own && !/logout\.php/.test(u.pathname) && (get
      || (signingIn && signPost)
      || (writes && !signPost && !keyPost && !BLOCKED_POST.test(u.pathname)));
    if (!get) {
      const line = `${new Date().toISOString()}\t${ok ? 'POST' : 'BLOCKED'}\t${u.pathname}\t${signingIn ? 'sign-in' : actionWords}\n`;
      try { appendFileSync(LOG, line); } catch { /* log is best effort; the panel audit log is the record */ }
      if (!ok) { blocked++; console.error(`blocked: ${p.request.method} ${u.pathname}`); }
    }
    c.send(ok ? 'Fetch.continueRequest' : 'Fetch.failRequest', ok ? { requestId: p.requestId } : { requestId: p.requestId, errorReason: 'BlockedByClient' });
  });
  const evalJs = async (expression) => {
    const r = await c.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text);
    return r.result.value;
  };
  const go = async (href) => { const l = c.once('Page.loadEventFired'); await c.send('Page.navigate', { url: new URL(href, BASE).href }); await l;
    await new Promise((r) => setTimeout(r, 400)); };
  const path = () => evalJs('location.pathname');
  const pageText = () => evalJs('document.querySelector("main")?.innerText || document.body.innerText');
  await c.send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 });

  const SESSION_FILE = join(ACC_DIR, 'session.json');
  const saveSession = async () => { const { cookies } = await c.send('Network.getCookies', { urls: [BASE.href] });
    writeFileSync(SESSION_FILE, JSON.stringify(cookies.map(({ name, value, secure, httpOnly, sameSite }) => ({ name, value, secure, httpOnly, sameSite })))); };
  const submitLogin = async (pw, withCode) => {
    signingIn = true; const loaded = c.once('Page.loadEventFired');
    await evalJs(`(() => { const f = document.querySelector('form[action="login.php"]');
      f.email.value = ${JSON.stringify(acc.email)}; f.password.value = ${JSON.stringify(pw)}; f.code.value = ${JSON.stringify(withCode ? totp(acc.totp_secret) : '')};
      f.submit(); return true; })()`);
    await loaded; signingIn = false;
  };

  if (mode === 'setup') {
    if (acc.totp_secret && !acc.pending_setup) throw new Error('already set up (account.json has a code secret)');
    if (!acc.temp_password) throw new Error('no temp_password in account.json');
    await go('login.php');
    await submitLogin(acc.temp_password, false);
    if (!/setup\.php$/.test(await path())) throw new Error('sign-in with the temporary password did not reach set-up: has the owner added the user with that password?');
    const secret = (await evalJs('document.querySelector("code.keybox")?.textContent || ""')).replace(/\s+/g, '');
    if (!/^[A-Z2-7]{16,}$/.test(secret)) throw new Error('could not read the set-up key');
    const pw = newPassword();
    // Save first: if the set-up goes through but the file write failed we would be locked out of our own account.
    writeFileSync(ACC_FILE, JSON.stringify({ ...acc, password: pw, totp_secret: secret, pending_setup: true }, null, 1));
    for (let attempt = 0; ; attempt++) {
      signingIn = true; const loaded = c.once('Page.loadEventFired');
      await evalJs(`(() => { const f = document.querySelector('form[action="setup.php"]');
        f.code.value = ${JSON.stringify(totp(secret))}; f.password.value = ${JSON.stringify(pw)}; f.password2.value = ${JSON.stringify(pw)};
        f.submit(); return true; })()`);
      await loaded; signingIn = false;
      if (!/setup\.php$/.test(await path())) break;
      if (attempt >= 1) {
        // The server never took this password + secret: put the file back so set-up can simply run again.
        const why = await evalJs('document.querySelector(".flash-error")?.innerText || "unknown"');
        const { pending_setup, ...orig } = { ...acc, password: '', totp_secret: '' };
        writeFileSync(ACC_FILE, JSON.stringify(orig, null, 1));
        throw new Error('set-up refused (account file restored; run setup again later): ' + why);
      }
      await waitNextStep();
    }
    const { temp_password, pending_setup, ...done } = { ...acc, password: pw, totp_secret: secret };
    writeFileSync(ACC_FILE, JSON.stringify(done, null, 1));
    try { rmSync(join(ACC_DIR, 'TEMP-PASSWORD.txt'), { force: true }); } catch { /* owner can delete it */ }
    await saveSession();
    console.log(`set up and signed in as ${acc.email} (${await path()})`);
  } else {
    if (!acc.totp_secret || acc.pending_setup) throw new Error('not set up yet: run "panel-act.mjs setup" after the owner adds the user');
    if (existsSync(SESSION_FILE)) {
      try { for (const ck of JSON.parse(readFileSync(SESSION_FILE, 'utf8'))) await c.send('Network.setCookie', { ...ck, url: BASE.href }); } catch { /* sign in again */ }
    }
    for (let attempt = 0; ; attempt++) {
      await go('login.php');
      if (!/login\.php$/.test(await path())) break; // session still good
      await submitLogin(acc.password, true);
      const p = await path();
      if (/setup\.php$/.test(p)) throw new Error('the account was reset on the Users page: set it up again');
      if (!/login\.php$/.test(p)) break;
      if (attempt >= 1) throw new Error('sign-in failed (account removed, locked, or too many tries)');
      await waitNextStep();
    }
    await saveSession();
    mkdirSync(outDir, { recursive: true });
    const shoot = async (name) => {
      const m = await c.send('Page.getLayoutMetrics');
      const h = Math.max(900, Math.min(Math.ceil(m.cssContentSize.height), 12000));
      await c.send('Emulation.setDeviceMetricsOverride', { width, height: h, deviceScaleFactor: 1, mobile: width < 600 });
      await new Promise((r) => setTimeout(r, 300));
      const shot = await c.send('Page.captureScreenshot', { format: 'png' });
      await c.send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 });
      const file = join(outDir, `${String(name).replace(/[^a-z0-9]+/gi, '_')}-${width}.png`);
      writeFileSync(file, Buffer.from(shot.data, 'base64')); console.log(file);
    };
    const signedOut = async () => { if (/login\.php$/.test(await path())) throw new Error('signed out'); };
    if (mode === 'text' || mode === 'shot') {
      for (const pg of targets) {
        await go(pg); await signedOut();
        if (mode === 'text') console.log(`===== ${pg}\n${await pageText()}\n`); else await shoot(pg);
      }
    } else {
      console.log(`action: ${actionWords}`);
      for (const [i, s] of steps.entries()) {
        const sel = JSON.stringify(s.fill || s.check || s.click || '');
        if (s.goto) { await go(s.goto); await signedOut(); }
        else if (s.fill) {
          const r = await evalJs(`(() => { const el = document.querySelector(${sel}); if (!el) return 'missing';
            el.value = ${JSON.stringify(String(s.value ?? ''))}; el.dispatchEvent(new Event('input', {bubbles:true})); el.dispatchEvent(new Event('change', {bubbles:true})); return 'ok'; })()`);
          if (r !== 'ok') throw new Error(`step ${i + 1}: field not found ${sel}`);
        } else if (s.replace) {
          // change one exact piece of text inside a field, keeping the rest (refuses when the piece is not there once)
          const r = await evalJs(`(() => { const el = document.querySelector(${JSON.stringify(s.replace)}); if (!el) return 'missing';
            const v = el.value, f = ${JSON.stringify(String(s.find || ''))}; if (!f || v.split(f).length !== 2) return 'text not found once';
            el.value = v.replace(f, () => ${JSON.stringify(String(s.with ?? ''))}); el.dispatchEvent(new Event('input', {bubbles:true})); return 'ok'; })()`);
          if (r !== 'ok') throw new Error(`step ${i + 1}: ${r} in ${s.replace}`);
        } else if (s.download) {
          // save a file the page links to (GET only, own host): {"download": "a[href*='part=pdf']", "as": "name.pdf"}
          const b64 = await evalJs(`(async () => { const el = document.querySelector(${JSON.stringify(s.download)}); if (!el) return 'missing';
            const u = new URL(el.getAttribute('href') || el.getAttribute('src') || el.getAttribute('data') || '', location.href);
            if (u.host !== location.host) return 'missing';
            const r = await fetch(u, { credentials: 'same-origin' }); if (!r.ok) return 'missing';
            const a = new Uint8Array(await r.arrayBuffer()); let s = ''; for (let i = 0; i < a.length; i += 8192) s += String.fromCharCode(...a.subarray(i, i + 8192));
            return btoa(s); })()`);
          if (b64 === 'missing') throw new Error(`step ${i + 1}: nothing to download at ${s.download}`);
          const file = join(outDir, String(s.as || 'download.bin').replace(/[^a-z0-9._-]+/gi, '_'));
          writeFileSync(file, Buffer.from(b64, 'base64')); console.log(file);
        } else if (s.pick) {
          // choose the option matching s.option (a CSS selector inside the select), e.g. option[data-lifetime='1']
          const r = await evalJs(`(() => { const el = document.querySelector(${JSON.stringify(s.pick)}); if (!el) return 'missing';
            const o = el.querySelector(${JSON.stringify(String(s.option || ''))}); if (!o) return 'no option';
            el.value = o.value; el.dispatchEvent(new Event('change', {bubbles:true})); return 'ok'; })()`);
          if (r !== 'ok') throw new Error(`step ${i + 1}: ${r} for ${s.pick} ${s.option}`);
        } else if (s.check) {
          const r = await evalJs(`(() => { const el = document.querySelector(${sel}); if (!el) return 'missing';
            if (el.checked !== ${!!s.value}) el.click(); return 'ok'; })()`);
          if (r !== 'ok') throw new Error(`step ${i + 1}: box not found ${sel}`);
        } else if (s.click) {
          // Up to 2 minutes (an email send can be slow); a page that never answers is an error, never silently "done".
          const nav = c.once('Page.loadEventFired', 120000).then(() => true, () => false);
          const r = await evalJs(`(() => { const el = document.querySelector(${sel}); if (!el) return 'missing'; el.click(); return 'ok'; })()`);
          if (r !== 'ok') throw new Error(`step ${i + 1}: nothing to click at ${sel}`);
          if (s.navigates !== false && !(await nav)) throw new Error(`step ${i + 1}: the page did not answer within 2 minutes: check the panel before trying again`);
          await new Promise((r2) => setTimeout(r2, 500)); await signedOut();
        } else if (s.text) { console.log(`----- step ${i + 1}: ${await path()}\n${await pageText()}\n`); }
        else if (s.shot) { await shoot(s.shot); }
        else throw new Error(`step ${i + 1}: unknown step`);
      }
      const flash = await evalJs('[...document.querySelectorAll(".flash")].map(f => f.innerText).join("\\n")');
      console.log(`done on ${await path()}${flash ? `\n${flash}` : ''}`);
      if (blocked) { console.error(`${blocked} request(s) were blocked by the guard: the action did NOT fully happen`); code = 1; }
    }
  }
} catch (e) {
  console.error(`panel-act: ${e.message}`); code = 1;
} finally {
  edge.kill();
  await new Promise((r) => setTimeout(r, 500));
  try { rmSync(profile, { recursive: true, force: true }); } catch { /* Edge may still hold a lock */ }
}
process.exit(code);
