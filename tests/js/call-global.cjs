// Runner only, like call.cjs, for the browser scripts that put their name on `window` (the 421 page settings
// scripts): every script given after the name is run in one context whose `window` and `self` are the context itself,
// then the calls ({fn, args}) read as JSON from stdin go to window[name]. An answer that is a Promise is awaited. An
// argument {"$fn": "source"} is turned into a function (for callbacks such as the work of CbUi.pool).
const fs = require('fs');
const vm = require('vm');

const [, , name, ...scripts] = process.argv;
// A window and document that only take listeners: the scripts add a few at load (menus close on click, Escape, scroll).
const page = { setTimeout, clearTimeout, Promise, console, addEventListener() {}, removeEventListener() {}, document: { addEventListener() {}, removeEventListener() {}, querySelector() { return null; }, querySelectorAll() { return []; }, getElementById() { return null; } } };
page.window = page;
page.self = page;
vm.createContext(page);
for (const file of scripts) vm.runInContext(fs.readFileSync(file, 'utf8'), page, { filename: file });
const api = page[name];
if (!api) { process.stderr.write('no ' + name); process.exit(1); }

const revive = (v) => (v && typeof v === 'object' && !Array.isArray(v) && typeof v.$fn === 'string')
  ? vm.runInContext('(' + v.$fn + ')', page)
  : (v && typeof v === 'object' && !Array.isArray(v) ? Object.fromEntries(Object.entries(v).map(([k, x]) => [k, revive(x)])) : v);

let input = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => { input += chunk; });
process.stdin.on('end', async () => {
  const out = [];
  for (const call of JSON.parse(input)) {
    if (typeof api[call.fn] !== 'function') { out.push({ error: 'no function: ' + call.fn }); continue; }
    try {
      const value = await api[call.fn](...call.args.map(revive));
      out.push({ value: value === undefined ? null : value, log: page.__log || null });
    } catch (e) {
      out.push({ error: String((e && e.message) || e) });
    }
  }
  process.stdout.write(JSON.stringify(out));
});
