// Spec 421b bug 4: every control of the page settings editor opens only its own thing, in local headless Chrome.
//
//   node tests/browser/page-settings-controls-421b.mjs <base url> <page id> [chrome.exe]
//
// <base url> is a local server of this app signed in as a page manager (only 127.0.0.1 is reachable: every other host
// is blocked). On every tab it clicks every visible button, select and tab link of the editor with the mouse (at the
// control's middle, as a person does), one at a time, and checks that the "Generate page content" dialog stays closed
// unless the control is Generate or Regenerate. Then it moves every dropdown (select) with the keyboard and checks the
// new value stays picked. Prints one JSON report; exit 1 when a control opened Generate or a dropdown did not keep its value.
import { spawn } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [base, page, chromeArg] = process.argv.slice(2);
if (!base || !page) { console.error('usage: node page-settings-controls-421b.mjs <base url> <page id> [chrome.exe]'); process.exit(2); }
const port = 9431;
const chrome = spawn(chromeArg || 'C:/Program Files/Google/Chrome/Application/chrome.exe', [
  '--headless=new', '--disable-gpu', '--no-first-run', `--user-data-dir=${mkdtempSync(join(tmpdir(), 'cbp421b-'))}`, `--remote-debugging-port=${port}`,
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
  if (m.method === 'Page.javascriptDialogOpening') send('Page.handleJavaScriptDialog', { accept: false });
});
const send = (method, params = {}) => new Promise((res, rej) => { const n = ++id; waiting.set(n, (m) => (m.error ? rej(new Error(method + ': ' + m.error.message)) : res(m.result))); ws.send(JSON.stringify({ id: n, method, params })); });
const evaluate = async (expression) => (await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })).result.value;
const mouse = async (x, y) => { for (const type of ['mousePressed', 'mouseReleased']) await send('Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 }); };
const GEN = 'Array.from(document.querySelectorAll("[role=dialog] h2")).some((h) => h.textContent === "Generate page content")';
// The controls to click: visible, inside the editor, not a link away and not Generate itself.
const LIST = `Array.from(document.querySelectorAll('#cbp-editor button, #cbp-editor select, #cbp-editor [data-tab]'))
  .filter((e) => e.offsetParent !== null && !e.disabled && !e.closest('#cbp-editor [data-generate], #cbp-editor [data-regen]') && !e.closest('a[data-leave]'))`;

await send('Page.enable');
await send('Runtime.enable');
await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
const open = async (tab) => {
  await send('Page.navigate', { url: `${base}/chatbot/pages/${page}#${tab}` });
  for (let i = 0; i < 60 && !(await evaluate('!!document.querySelector("#cbp-editor [data-body]")')); i++) await sleep(150);
  await evaluate('window.confirm = () => false; window.alert = () => {}; true');
  await sleep(300);
};
const tabs = ['overview', 'product', 'messages', 'followups', 'after_order', 'comments', 'ai'];
const report = { clicked: 0, opened_generate: [], dropdowns: [], kept: [] };
for (const tab of tabs) {
  await open(tab);
  const n = await evaluate(`${LIST}.length`);
  for (let i = 0; i < n; i++) {
    if (!(await evaluate(`location.hash === '#${tab}' && location.pathname.endsWith('/${page}')`))) await open(tab);
    const c = await evaluate(`(() => { const e = ${LIST}[${i}]; if (!e) return null; e.scrollIntoView({block: 'center'}); const b = e.getBoundingClientRect();
      return {x: b.x + b.width / 2, y: b.y + b.height / 2, what: e.tagName.toLowerCase() + ' ' + Array.from(e.attributes).filter((a) => a.name.startsWith('data-')).map((a) => a.name).join(',') + ' "' + (e.textContent || '').trim().slice(0, 30) + '"'}; })()`);
    if (!c) continue;
    await mouse(c.x, c.y);
    await sleep(250);
    report.clicked++;
    if (await evaluate(GEN)) report.opened_generate.push(tab + ': ' + c.what);
    // Close what the click opened (a dialog, a menu, a native dropdown) and go back to the tab.
    await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
    await evaluate('document.querySelectorAll("[role=dialog]").forEach((d) => (d.closest("[data-cb-dialog]") || d).remove()); true');
    await sleep(100);
  }
  // Every dropdown with the keyboard: focus, the next option, and the value stays.
  await open(tab);
  const sels = await evaluate(`Array.from(document.querySelectorAll('#cbp-editor select')).filter((e) => e.offsetParent !== null).length`);
  for (let i = 0; i < sels; i++) {
    await open(tab);
    const before = await evaluate(`(() => { const e = Array.from(document.querySelectorAll('#cbp-editor select')).filter((e) => e.offsetParent !== null)[${i}]; e.focus(); return {attr: Array.from(e.attributes).map((a) => a.name).find((a) => a.startsWith('data-')), value: e.value, count: e.options.length}; })()`);
    if (before.count < 2) continue;
    const key = before.value === (await evaluate(`Array.from(document.querySelectorAll('#cbp-editor select')).filter((e) => e.offsetParent !== null)[${i}].options[${0}].value`)) ? 'ArrowDown' : 'ArrowUp';
    await send('Input.dispatchKeyEvent', { type: 'keyDown', key, code: key, windowsVirtualKeyCode: key === 'ArrowDown' ? 40 : 38 });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', key, code: key, windowsVirtualKeyCode: key === 'ArrowDown' ? 40 : 38 });
    await sleep(400);
    const after = await evaluate(`(document.querySelector('#cbp-editor select[${before.attr}]') || {}).value`);
    const gen = await evaluate(GEN);
    report.dropdowns.push(`${tab} ${before.attr}: ${before.value} -> ${after}`);
    if (after === before.value || gen) report.kept.push(`${tab} ${before.attr}: did not keep the new value${gen ? ' (Generate opened)' : ''}`);
  }
}
console.log(JSON.stringify(report, null, 1));
ws.close();
chrome.kill();
process.exit(report.opened_generate.length || report.kept.length ? 1 : 0);
