// Amendment 421b-2: a 14k-character Prompt 1 grows with its text, has no inner scroll, and typing in its middle keeps the
// caret in view without the page jumping (the box is measured in a hidden copy, never shrunk to measure it). Also: the
// list's columns are not cut at the given width. Local headless Chrome only.
//
//   node tests/browser/page-settings-long-text-421b.mjs <base url> <page id> [chrome.exe]
//
// <base url> is a local server of this app signed in as a page manager (only 127.0.0.1 is reachable). Prints one JSON
// report; exit 1 on a failure.
import { spawn } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [base, page, chromeArg] = process.argv.slice(2);
if (!base || !page) { console.error('usage: node page-settings-long-text-421b.mjs <base url> <page id> [chrome.exe]'); process.exit(2); }
const port = 9432;
const chrome = spawn(chromeArg || 'C:/Program Files/Google/Chrome/Application/chrome.exe', [
  '--headless=new', '--disable-gpu', '--no-first-run', `--user-data-dir=${mkdtempSync(join(tmpdir(), 'cbp421b2-'))}`, `--remote-debugging-port=${port}`,
  '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1', '--disable-background-networking', '--disable-component-update', '--disable-sync', 'about:blank',
], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let target;
for (let i = 0; i < 50 && !target; i++) {
  await sleep(200);
  try { target = (await (await fetch(`http://127.0.0.1:${port}/json`)).json()).find((t) => t.type === 'page'); } catch { /* not up yet */ }
}
const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener('open', r, { once: true }));
let id = 0;
const waiting = new Map();
ws.addEventListener('message', (e) => {
  const m = JSON.parse(e.data);
  if (m.id && waiting.has(m.id)) { waiting.get(m.id)(m); waiting.delete(m.id); }
  // Leaving the edited page: its unsaved-changes question is answered Leave (nothing is saved).
  if (m.method === 'Page.javascriptDialogOpening') send('Page.handleJavaScriptDialog', { accept: true });
});
const send = (method, params = {}) => new Promise((res, rej) => { const n = ++id; waiting.set(n, (m) => (m.error ? rej(new Error(method + ': ' + m.error.message)) : res(m.result))); ws.send(JSON.stringify({ id: n, method, params })); });
const evaluate = async (expression) => (await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })).result.value;
const until = async (cond, ms = 15000) => { const t0 = Date.now(); while (Date.now() - t0 < ms) { if (await evaluate(`(() => { try { return !!(${cond}); } catch (e) { return false; } })()`)) return true; await sleep(150); } return false; };

const report = { prompt: null, typing: [], list: {} };
const fail = [];
await send('Page.enable');
await send('Runtime.enable');
await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
await send('Page.navigate', { url: `${base}/chatbot/pages/${page}#ai` });
if (!(await until('document.querySelector("textarea[data-key=prompt_1]")'))) fail.push('Prompt 1 not found');
else {
  // 14,000 characters of paragraphs, put in as typed text would be.
  await evaluate(`(() => { const t = document.querySelector('textarea[data-key=prompt_1]'); const p = 'Ikaw ay isang magalang na sales assistant ng shop. Sagutin ang tanong ng customer nang maikli at malinaw, gamit ang presyo at detalye ng produkto. '; let s = ''; let n = 0; while (s.length < 14000) { s += p + (++n % 4 === 0 ? '\\n\\n' : ''); } t.value = s.slice(0, 14000); t.dispatchEvent(new Event('input', {bubbles: true})); return true; })()`);
  await sleep(300);
  report.prompt = await evaluate(`(() => { const t = document.querySelector('textarea[data-key=prompt_1]'); return {chars: t.value.length, height: t.clientHeight, scrollHeight: t.scrollHeight, overflowY: getComputedStyle(t).overflowY}; })()`);
  if (report.prompt.scrollHeight > report.prompt.height + 1) fail.push('Prompt 1 has an inner scroll');
  // The caret in the middle, scrolled into the middle of the window; then type 12 characters and a new line there.
  await evaluate(`(() => { const t = document.querySelector('textarea[data-key=prompt_1]'); t.focus(); const at = 7000; t.setSelectionRange(at, at); let s = t.parentElement; while (s && !(s.scrollHeight > s.clientHeight + 1 && /auto|scroll/.test(getComputedStyle(s).overflowY))) s = s.parentElement; window.__sc = s || document.scrollingElement; const r = t.getBoundingClientRect(); window.__sc.scrollTop += r.top + r.height / 2 - innerHeight / 2; return window.__sc.scrollTop; })()`);
  await sleep(200);
  // Every height the box is given while typing (a shrink to 3 lines would show here).
  await evaluate(`(() => { const t = document.querySelector('textarea[data-key=prompt_1]'); window.__h = []; new MutationObserver(() => window.__h.push(t.clientHeight)).observe(t, {attributes: true, attributeFilter: ['style']}); return true; })()`);
  const before = await evaluate('window.__sc.scrollTop');
  for (const ch of [...'abcdefghijkl', '\r']) {
    if (ch === '\r') await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r' });
    else await send('Input.insertText', { text: ch });
    if (ch === '\r') await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
    await sleep(40);
    report.typing.push(await evaluate('window.__sc.scrollTop'));
  }
  await sleep(200);
  // Where the caret is: a marker copy of the text up to the caret, measured in the box's own width.
  const caret = await evaluate(`(() => { const t = document.querySelector('textarea[data-key=prompt_1]'); const cs = getComputedStyle(t); const m = document.createElement('div'); ['fontFamily','fontSize','lineHeight','paddingTop','paddingLeft','paddingRight','letterSpacing','whiteSpace','wordBreak','overflowWrap','boxSizing','borderLeftWidth','borderRightWidth','borderStyle'].forEach((p) => m.style[p] = cs[p]); m.style.whiteSpace = 'pre-wrap'; m.style.position = 'absolute'; m.style.visibility = 'hidden'; m.style.width = t.getBoundingClientRect().width + 'px'; m.textContent = t.value.slice(0, t.selectionStart); const s = document.createElement('span'); s.textContent = '|'; m.appendChild(s); document.body.appendChild(m); const y = t.getBoundingClientRect().top + s.offsetTop; m.remove(); return {y, inner: innerHeight, typed: t.value.slice(7000, 7013), min: Math.min.apply(null, window.__h.length ? window.__h : [t.clientHeight]), height: t.clientHeight, scrollHeight: t.scrollHeight}; })()`);
  report.caret = caret;
  report.scroll = { before, after: report.typing[report.typing.length - 1] };
  if (caret.typed !== 'abcdefghijkl\n') fail.push('typed text not at the caret: ' + JSON.stringify(caret.typed));
  if (caret.y < 0 || caret.y > caret.inner) fail.push('caret out of view at y ' + Math.round(caret.y));
  if (caret.min < report.prompt.height - 40) fail.push('the box shrank while typing (' + caret.min + ' px)');
  if (Math.abs(report.scroll.after - before) > 60) fail.push('the page jumped ' + (report.scroll.after - before) + ' px');
  if (caret.scrollHeight > caret.height + 1) fail.push('inner scroll after typing');
}

// The list: no column cut (each cell's text fits its cell, the table fits the window).
await send('Page.navigate', { url: `${base}/chatbot/pages` });
await until('document.querySelector("[role=row][data-row]")');
await sleep(500);
report.list = await evaluate(`(() => { const tb = document.querySelector('[role=table]'); const cut = []; tb.querySelectorAll('[role=columnheader], [role=cell], [role=cell] a, [role=cell] div, [role=cell] span').forEach((c) => { if (c.offsetParent && (c.scrollWidth > c.clientWidth + 1 || c.scrollHeight > c.clientHeight + 1 && getComputedStyle(c).overflow === 'hidden' && !/line-clamp-2/.test(c.className))) cut.push((c.textContent || '').trim().slice(0, 30)); }); return {table: Math.round(tb.getBoundingClientRect().width), scroll: tb.scrollWidth, client: tb.clientWidth, page: document.documentElement.scrollWidth, window: innerWidth, cut: cut.slice(0, 10)}; })()`);
if (report.list.cut.length || report.list.page > report.list.window || report.list.scroll > report.list.client + 1) fail.push('list columns cut');

report.fail = fail;
console.log(JSON.stringify(report, null, 1));
ws.close();
chrome.kill();
process.exit(fail.length ? 1 : 0);