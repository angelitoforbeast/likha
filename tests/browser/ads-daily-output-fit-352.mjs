// Spec 352 S-352.5: width check of /ads_manager/daily-output in local headless Chrome, offline.
//
//   node tests/browser/ads-daily-output-fit-352.mjs <rendered.html> <built app.css> <out dir> [chrome.exe]
//
// <rendered.html> is the page written by AdsDailyOutputFitWidthTest (RENDER_352_DIR); <built app.css> is the
// `npm run build` stylesheet (public/build/assets/app-*.css). The page's external scripts and stylesheets (Tailwind's
// CDN, Alpine, Font Awesome) are removed and the built CSS is inlined, so nothing is fetched from the network; a v3-like
// border colour is added and transitions are off (the live page uses Tailwind's v3 CDN; widths do not depend on it).
// At 1512x795 and 1366x768, with the sidebar open, it measures scrollWidth vs clientWidth of the page and of each
// list's own scroll box (.overflow-x-auto), the smallest font size in the lists and the widest list's columns, and
// writes a full-page screenshot of each to <out dir>. Then it finds the narrowest window (1024 to 2560 px) where
// everything fits. Prints one JSON report.
import { spawn } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const [htmlPath, cssPath, outDir, chromeArg] = process.argv.slice(2);
if (!htmlPath || !cssPath || !outDir) {
  console.error('usage: node ads-daily-output-fit-352.mjs <rendered.html> <app.css> <out dir> [chrome.exe]');
  process.exit(2);
}
const chrome = chromeArg || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
mkdirSync(outDir, { recursive: true });

let html = readFileSync(htmlPath, 'utf8');
html = html
  .replace(/<script\b[^>]*\bsrc=["']https?:\/\/[^"']*["'][^>]*>\s*<\/script>/gi, '')
  .replace(/<link\b[^>]*\bhref=["']https?:\/\/[^"']*["'][^>]*>/gi, '')
  .replace(/<link\b[^>]*rel=["'](manifest|apple-touch-icon|icon)["'][^>]*>/gi, '')
  .replace(/\bsrc=["']https?:\/\/[^"']*["']/gi, 'src=""')
  .replace('</head>', `<style>${readFileSync(cssPath, 'utf8')}</style><style>*,::before,::after{border-color:#e5e7eb;transition:none!important}</style></head>`);
const page = resolve(join(outDir, 'daily-output-352-offline.html'));
writeFileSync(page, html);

const port = 9352;
const profile = resolve(join(outDir, 'chrome-profile'));
const proc = spawn(chrome, [
  '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run', '--no-default-browser-check',
  '--disable-background-networking', '--disable-component-update', '--disable-extensions', '--disable-sync',
  '--hide-scrollbars=false', 'about:blank',
], { stdio: 'ignore' });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function target() {
  for (let i = 0; i < 50; i++) {
    try {
      const list = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
      const t = list.find((x) => x.type === 'page');
      if (t) return t.webSocketDebuggerUrl;
    } catch { /* not up yet */ }
    await sleep(200);
  }
  throw new Error('Chrome did not start');
}

const ws = new WebSocket(await target());
await new Promise((r) => ws.addEventListener('open', r, { once: true }));
let seq = 0;
const waiting = new Map();
const events = [];
ws.addEventListener('message', (m) => {
  const msg = JSON.parse(m.data);
  if (msg.id && waiting.has(msg.id)) { waiting.get(msg.id)(msg); waiting.delete(msg.id); } else events.push(msg);
});
const send = (method, params = {}) => new Promise((res, rej) => {
  const id = ++seq;
  waiting.set(id, (msg) => (msg.error ? rej(new Error(`${method}: ${msg.error.message}`)) : res(msg.result)));
  ws.send(JSON.stringify({ id, method, params }));
});
const evaluate = async (expr) => (await send('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;

const MEASURE = `(() => {
  const d = document.documentElement;
  const boxes = [...document.querySelectorAll('[data-list] .overflow-x-auto')].map((b) => ({
    list: b.closest('[data-list]').dataset.list, scrollWidth: b.scrollWidth, clientWidth: b.clientWidth,
  }));
  let minFont = 99;
  document.querySelectorAll('[data-list] table *').forEach((el) => {
    if ([...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim() !== '')) {
      minFont = Math.min(minFont, parseFloat(getComputedStyle(el).fontSize));
    }
  });
  const content = document.querySelector('main > div');
  return {
    page: { scrollWidth: d.scrollWidth, clientWidth: d.clientWidth },
    body: { scrollWidth: document.body.scrollWidth, clientWidth: document.body.clientWidth },
    contentWidth: content ? Math.round(content.getBoundingClientRect().width) : null,
    sidebarWidth: Math.round(document.querySelector('.lk-sidebar')?.getBoundingClientRect().width ?? 0),
    lists: boxes, minFontPx: minFont,
    // The widest list's columns at their laid-out width, and the table's narrowest possible width (min-content).
    columns: (() => { const t = document.querySelector('[data-list="budget_up"] table'); if (!t) return null;
      const row = t.querySelector('tbody tr'); const cols = [...row.children].map((td) => [td.dataset.col || td.textContent.trim().slice(0, 12), Math.round(td.getBoundingClientRect().width)]);
      const w = t.style.width; t.style.width = '1px'; const min = t.offsetWidth; t.style.width = w; return { cols, minContent: min }; })(),
    fits: d.scrollWidth <= d.clientWidth && document.body.scrollWidth <= document.body.clientWidth && boxes.every((b) => b.scrollWidth <= b.clientWidth),
  };
})()`;

async function at(width, height) {
  await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
  await send('Page.navigate', { url: pathToFileURL(page).href });
  for (let i = 0; i < 50 && (await evaluate('document.readyState')) !== 'complete'; i++) await sleep(100);
  await sleep(150);
  return evaluate(MEASURE);
}

await send('Page.enable');
await send('Runtime.enable');
const report = { laptop: {}, sweep: [] };
for (const [w, h] of [[1512, 795], [1366, 768]]) {
  report.laptop[`${w}x${h}`] = await at(w, h);
  // The whole page in one picture: the window made as tall as the page (the width, and so the layout, stays).
  const full = await evaluate('Math.ceil(Math.max(document.body.scrollHeight, document.querySelector("main").getBoundingClientRect().bottom + scrollY))');
  await send('Emulation.setDeviceMetricsOverride', { width: w, height: full, deviceScaleFactor: 1, mobile: false });
  await sleep(150);
  const shot = await send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(join(outDir, `352-fit-${w}.png`), Buffer.from(shot.data, 'base64'));
}
// The narrowest window (1024 to 2560 px, sidebar open) where the page and every list fit: a binary search, since a
// wider window never fits less.
let [lo, hi] = [1024, 2560];
if (!(await at(hi, 800)).fits) {
  report.narrowestFit = null;
} else {
  while (lo < hi) {
    const mid = Math.floor((lo + hi) / 2);
    const m = await at(mid, 800);
    report.sweep.push({ width: mid, fits: m.fits });
    if (m.fits) hi = mid; else lo = mid + 1;
  }
  report.narrowestFit = lo;
}
console.log(JSON.stringify(report, null, 1));
ws.close();
proc.kill();
