<script>
/*
 * Spec 446: the desk views. Tabs (Calendar | Day | List | Needs attention | Raw data), the month cells' first entry,
 * count and blocks, arrow keys on the month, the phone switch to the day's schedule, the Day view (a column per staff
 * member, 15-minute rows), the List view, Needs attention, the Available slots panel (a time fills + Add booking) and the
 * auto refresh (every 30 s while visible, at once on focus, never under an open form). It reuses the 444 page's state,
 * card and dialogs (window.bkDesk). Data goes in as text only (textContent), never as HTML.
 */
(() => {
  const bkDesk = window.bkDesk;
  const root = document.getElementById('bk');
  if (!bkDesk || !root) return;
  const { st, api, el, toast } = bkDesk;
  const $ = (id) => document.getElementById(id);
  const qs = (o) => new URLSearchParams(Object.entries(o).filter(([, v]) => v !== '' && v !== null && v !== undefined)).toString();
  const VIEWS = ['calendar', 'day', 'list', 'attention'];
  const data = { schedule: null, list: null, attention: null, slots: null };
  const isTyping = (t) => !!t && (t.isContentEditable || /^(INPUT|SELECT|TEXTAREA)$/.test(t.tagName || ''));
  const formOpen = () => document.getElementById('bk-dlg').open;
  const iso = (d) => d.toISOString().slice(0, 10);
  const parts = (date) => date.split('-').map(Number);
  const addDays = (date, n) => { const [y, m, d] = parts(date); return iso(new Date(Date.UTC(y, m - 1, d + n))); };
  const addMonths = (date, n) => {
    const [y, m, d] = parts(date);
    const last = new Date(Date.UTC(y, m - 1 + n + 1, 0)).getUTCDate();
    return iso(new Date(Date.UTC(y, m - 1 + n, Math.min(d, last))));
  };
  const toMin = (v) => { const [h, m] = String(v).split(':').map(Number); return h * 60 + m; };
  const label12 = (min) => { const h = Math.floor(min / 60) % 24; const m = min % 60; return ((h % 12) || 12) + (m ? ':' + String(m).padStart(2, '0') : '') + ' ' + (h < 12 ? 'AM' : 'PM'); };
  const fmtDate = (date) => new Date(date + 'T00:00:00Z').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
  const span = (b) => (b.duration_min >= 1440 ? 'Whole day' : b.time + ' – ' + b.ends_time);
  const plural = (n, word) => n + ' ' + word + (n === 1 ? '' : 's');
  const EVERY = 30000;
  let last = Date.now(); // the last refresh
  root.classList.add('bkv-on');

  // ---- tabs ----
  const asked = new URLSearchParams(location.search).get('view');
  let view = VIEWS.includes(asked) ? asked : 'calendar';
  function setView(v) {
    view = v;
    root.dataset.view = v;
    document.querySelectorAll('.bkv-tab[data-view]').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.view === v)));
    $('bkv-day').hidden = v !== 'day';
    $('bkv-list').hidden = v !== 'list';
    $('bkv-attention').hidden = v !== 'attention';
    $('bkv-slots').hidden = !(v === 'calendar' || v === 'day');
    root.classList.remove('bkv-m-day');
  }
  function show(v) {
    setView(v);
    const u = new URL(location.href);
    if (v === 'calendar') u.searchParams.delete('view'); else u.searchParams.set('view', v);
    history.replaceState(null, '', u);
    if (v === 'calendar' && st.day && st.day.date !== st.date) { st.month = st.date.slice(0, 7); bkDesk.refresh(); return; }
    loadActive().catch((e) => toast(e.message));
  }
  document.querySelectorAll('.bkv-tab[data-view]').forEach((b) => b.addEventListener('click', () => show(b.dataset.view)));
  $('bkv-add').addEventListener('click', () => bkDesk.addBooking());
  $('bkv-block').addEventListener('click', () => bkDesk.blockTime(null));
  setView(view);

  async function loadActive() {
    if (view === 'day') await loadSchedule();
    else if (view === 'list') await loadList();
    else if (view === 'attention') await loadAttention();
    if (view === 'calendar' || view === 'day') await loadSlots();
  }

  // ---- the pickers of the views follow the page's services and staff ----
  function fillSelect(id, first, items) {
    const s = $(id);
    const keep = s.value;
    s.replaceChildren();
    if (first !== null) { const o = el('option', null, first); o.value = ''; s.append(o); }
    items.forEach(([v, t]) => { const o = el('option', null, t); o.value = String(v); s.append(o); });
    if ([...s.options].some((o) => o.value === keep)) s.value = keep;
  }
  function syncPickers(c) {
    if (root.dataset.vpage === c.page) return;
    root.dataset.vpage = c.page;
    fillSelect('bkv-l-staff', 'All staff', c.staff.map((s) => [s.id, s.label + (s.active ? '' : ' (off)')]));
    fillSelect('bkv-l-service', 'All services', c.services.map((s) => [s.id, s.name + (s.active ? '' : ' (off)')]));
    fillSelect('bkv-s-staff', 'Any staff member', c.staff.filter((s) => s.active).map((s) => [s.id, s.label]));
    fillSelect('bkv-s-service', null, c.services.filter((s) => s.active).map((s) => [s.id, s.name + ' · ' + s.duration_min + ' min']));
  }

  // ---- the month: first entry, "+N more", count, blocks; arrow keys; the phone switch to the day ----
  let keyNav = false;
  root.addEventListener('bk:cal', (e) => decorate(e.detail));
  function decorate(c) {
    syncPickers(c);
    const firsts = Object.fromEntries((c.firsts || []).map((f) => [f.date, f]));
    const blocks = Object.fromEntries((c.blocks || []).map((b) => [b.date, b]));
    document.querySelectorAll('#bk-grid .bk-cell').forEach((cell) => {
      if (cell.classList.contains('bk-out')) return;
      const f = firsts[cell.dataset.date];
      const bl = blocks[cell.dataset.date];
      if (f) {
        cell.append(el('span', 'bkv-count', f.count));
        const first = el('span', 'bkv-first');
        first.style.setProperty('--c', bkDesk.color(f.color));
        first.title = f.service;
        first.append(el('i', 'bk-dot'), el('span', null, f.time + ' ' + f.name));
        cell.append(first);
        if (f.more > 0) cell.append(el('span', 'bkv-more', '+' + f.more + ' more'));
      }
      if (bl) {
        const x = el('span', 'bkv-blocks');
        x.append(el('span', null, bl.count === 1 ? 'Blocked' : bl.count + ' blocked'));
        if (bl.reasons.length) x.title = bl.reasons.join(', ');
        cell.append(x);
        cell.setAttribute('aria-label', (cell.getAttribute('aria-label') || cell.dataset.date) + ', ' + plural(bl.count, 'blocked time'));
      }
    });
    if (keyNav) { const s = document.querySelector('#bk-grid .bk-sel'); if (s) s.focus(); keyNav = false; }
  }
  function goTo(date) {
    const cell = document.querySelector('#bk-grid .bk-cell[data-date="' + date + '"]');
    if (cell) {
      const inMonth = !cell.classList.contains('bk-out');
      cell.click();
      if (inMonth) { cell.focus(); keyNav = false; }
      return;
    }
    st.date = date; st.month = date.slice(0, 7);
    bkDesk.refresh();
  }
  document.addEventListener('keydown', (e) => {
    if (view !== 'calendar' || e.altKey || e.ctrlKey || e.metaKey || isTyping(e.target) || document.querySelector('dialog[open]')) return;
    const step = { 'ArrowLeft': -1, 'ArrowRight': 1, 'ArrowUp': -7, 'ArrowDown': 7 }[e.key];
    let to = null;
    if (step) to = addDays(st.date, step);
    else if (e.key === 'PageUp') to = addMonths(st.date, -1);
    else if (e.key === 'PageDown') to = addMonths(st.date, 1);
    else if (e.key === 'Home') to = st.today;
    if (!to) return;
    e.preventDefault();
    keyNav = true;
    goTo(to);
  });
  // A day picked on a phone: the screen switches to its schedule (Back to month returns).
  $('bk-grid').addEventListener('click', (e) => {
    if (!e.target.closest('.bk-cell')) return;
    if (window.matchMedia('(max-width: 900px)').matches && !keyNav) root.classList.add('bkv-m-day');
    setTimeout(() => { if (view === 'calendar') loadSlots().catch(() => {}); }, 0);
  }, true);
  $('bkv-back').addEventListener('click', () => { root.classList.remove('bkv-m-day'); $('bk-grid').scrollIntoView({ block: 'start' }); });

  // ---- the booking card (444's) opened from any view ----
  const cardDlg = $('bkv-card');
  let opened = null;
  function openCard(b) {
    opened = b.id;
    $('bkv-card-body').replaceChildren(b.kind === 'block' ? bkDesk.blockCard(b) : bkDesk.card(b));
    if (!cardDlg.open) cardDlg.showModal();
  }
  $('bkv-card-close').addEventListener('click', () => cardDlg.close());
  cardDlg.addEventListener('click', (e) => { if (e.target === cardDlg) cardDlg.close(); });
  cardDlg.addEventListener('close', () => { opened = null; });
  /** After a change, the open card is drawn again from the fresh data (or closed when it is gone). */
  async function reopen() {
    if (!cardDlg.open || opened === null) return;
    const pools = [st.day && st.day.cards, data.schedule && data.schedule.cards, data.list && data.list.cards, ...(data.attention ? data.attention.groups.map((g) => g.cards) : [])];
    let b = null;
    pools.forEach((p) => { if (!b && p) b = p.find((x) => x.id === opened) || null; });
    if (!b) {
      try { b = (await api('GET', '/bookings/data/day?' + qs({ page: st.page, date: st.date }))).cards.find((x) => x.id === opened) || null; } catch (e) { b = null; }
    }
    if (b) $('bkv-card-body').replaceChildren(b.kind === 'block' ? bkDesk.blockCard(b) : bkDesk.card(b)); else cardDlg.close();
  }

  // ---- Day view ----
  const ROW = 26; // px per 15 minutes (the grid's --row)
  let showCancelled = false;
  async function loadSchedule() {
    data.schedule = await api('GET', '/bookings/data/schedule?' + qs({ page: st.page, date: st.date }));
    drawSchedule();
  }
  const pill = (text, cls) => el('span', 'bkv-pill' + (cls ? ' ' + cls : ''), text);
  /** Lanes for entries that overlap in one column (a cancelled one shown next to the booking that took its time). */
  function lanes(list, place) {
    const sorted = list.slice().sort((x, y) => place[x.id].from - place[y.id].from || x.id - y.id);
    const out = [];
    let group = [];
    let ends = [];
    let groupEnd = -1;
    const flush = () => { const n = Math.max(1, ...group.map((g) => g.lane + 1)); group.forEach((g) => { g.of = n; out.push(g); }); group = []; ends = []; };
    sorted.forEach((b) => {
      const p = place[b.id];
      if (p.from >= groupEnd) { flush(); groupEnd = -1; }
      let lane = ends.findIndex((x) => x <= p.from);
      if (lane < 0) { lane = ends.length; ends.push(p.to); } else ends[lane] = p.to;
      group.push({ b, lane, of: 1 });
      groupEnd = Math.max(groupEnd, p.to);
    });
    flush();
    return out;
  }
  function entry(b, p, start, lane, of) {
    const block = b.kind === 'block';
    const e = el('button', 'bkv-ev bkv-st-' + b.status + (block ? ' bkv-ev-block' : '') + (b.clash ? ' bkv-ev-clash' : ''));
    e.type = 'button';
    e.style.top = ((p.from - start) / 15 * ROW) + 'px';
    e.style.height = Math.max(ROW - 2, (p.to - p.from) / 15 * ROW - 2) + 'px';
    e.style.left = 'calc(' + (lane * 100 / of) + '% + 2px)';
    e.style.width = 'calc(' + (100 / of) + '% - 4px)';
    if (!block && b.service) e.style.setProperty('--c', bkDesk.color(b.service.color));
    const name = block ? (b.notes || 'Blocked time') : b.customer_name;
    e.append(el('b', null, span(b)), el('span', 'bkv-ev-name', name));
    if (!block) e.append(el('span', 'bkv-ev-sub', (b.service ? b.service.name + ' · ' : '') + b.status_label));
    e.setAttribute('aria-label', name + ', ' + b.time + ' to ' + b.ends_time + ', ' + b.status_label);
    e.addEventListener('click', () => openCard(b));
    return e;
  }
  function drawSchedule() {
    const s = data.schedule;
    $('bkv-d-title').textContent = s.heading;
    $('bkv-d-date').value = s.date;
    const counts = [pill(plural(s.counts.bookings, 'booking')), pill(plural(s.counts.blocks, 'block'), 'bkv-pill-block')];
    if (s.counts.cancelled) counts.push(pill(s.counts.cancelled + ' cancelled', 'bkv-pill-off'));
    $('bkv-day-counts').replaceChildren(...counts);
    const grid = $('bkv-grid');
    grid.replaceChildren();
    const start = toMin(s.start);
    const end = toMin(s.end);
    grid.style.setProperty('--cols', String(Math.max(1, s.columns.length)));
    grid.style.setProperty('--h', ((end - start) / 15 * ROW) + 'px');
    grid.append(el('div', 'bkv-corner'));
    if (!s.columns.length) grid.append(el('div', 'bkv-colhead', 'No staff yet. Add staff in Setup.'));
    s.columns.forEach((c) => {
      const h = el('div', 'bkv-colhead');
      h.append(el('b', null, c.label), el('small', null, c.off ? 'Off' : c.hours.map(([a, b]) => label12(toMin(a)) + '–' + label12(toMin(b))).join(', ')));
      grid.append(h);
    });
    const axis = el('div', 'bkv-axis');
    s.rows.forEach((r) => axis.append(el('div', 'bkv-tick', r.endsWith(':00') ? label12(toMin(r)) : '')));
    grid.append(axis);
    if (!s.columns.length) grid.append(el('div', 'bkv-col'));
    s.columns.forEach((c) => {
      const col = el('div', 'bkv-col');
      col.dataset.staff = c.id;
      c.hours.forEach(([a, b]) => {
        const f = Math.max(start, toMin(a));
        const t = Math.min(end, toMin(b));
        if (t <= f) return;
        const on = el('div', 'bkv-open');
        on.style.top = ((f - start) / 15 * ROW) + 'px';
        on.style.height = ((t - f) / 15 * ROW) + 'px';
        col.append(on);
      });
      const mine = s.cards.filter((b) => (s.place[b.id] || {}).col === c.id && !(b.status === 'cancelled' && !showCancelled));
      lanes(mine, s.place).forEach(({ b, lane, of }) => col.append(entry(b, s.place[b.id], start, lane, of)));
      grid.append(col);
    });
  }
  const dayGo = (date) => { if (!/^\d{4}-\d{2}-\d{2}$/.test(date || '')) return; st.date = date; loadSchedule().then(loadSlots).catch((e) => toast(e.message)); };
  $('bkv-d-prev').addEventListener('click', () => dayGo(addDays(st.date, -1)));
  $('bkv-d-next').addEventListener('click', () => dayGo(addDays(st.date, 1)));
  $('bkv-d-today').addEventListener('click', () => dayGo(st.today));
  $('bkv-d-date').addEventListener('change', (e) => dayGo(e.target.value));
  $('bkv-show-cancelled').addEventListener('change', (e) => { showCancelled = e.target.checked; if (data.schedule) drawSchedule(); });

  // ---- List view ----
  const L = (k) => $('bkv-l-' + k);
  const listParams = () => ({ page: st.page, q: L('q').value.trim(), from: L('from').value, to: L('to').value, staff: L('staff').value, service: L('service').value,
    status: L('status').value, source: L('source').value, sort: L('sort').value });
  async function loadList() {
    try {
      data.list = await api('GET', '/bookings/data/list?' + qs(listParams()));
    } catch (e) {
      L('count').textContent = e.message;
      L('rows').replaceChildren();
      return;
    }
    drawList();
  }
  function drawList() {
    const r = data.list;
    if (!L('from').value) L('from').value = r.from;
    if (!L('to').value) L('to').value = r.to;
    L('sorthead').textContent = 'Start ' + (r.sort === 'desc' ? '↓' : '↑');
    L('count').textContent = (r.total === r.shown ? plural(r.total, 'result') : 'Showing ' + r.shown + ' of ' + r.total + ' results') + ' · ' + fmtDate(r.from) + ' to ' + fmtDate(r.to)
      + (r.capped ? ' · many records: narrow the dates to see them all' : '');
    const body = L('rows');
    body.replaceChildren();
    if (!r.cards.length) { const tr = el('tr'); const td = el('td', 'bk-none', 'No bookings match.'); td.colSpan = 7; tr.append(td); body.append(tr); return; }
    r.cards.forEach((b) => {
      const tr = el('tr', b.status === 'cancelled' ? 'bkv-off' : '');
      tr.tabIndex = 0;
      const when = el('td'); when.append(el('b', null, fmtDate(b.date)), el('div', 'bkv-sub', span(b)));
      const who = el('td'); who.append(el('b', null, b.kind === 'block' ? (b.notes || 'Blocked time') : b.customer_name));
      if (b.contact_name && b.contact_name !== b.customer_name) who.append(el('div', 'bkv-sub', 'Contact: ' + b.contact_name));
      const svc = el('td');
      if (b.service) { const x = el('span', 'bk-svc'); x.style.setProperty('--c', bkDesk.color(b.service.color)); x.append(el('i', 'bk-dot'), el('span', null, b.service.name)); svc.append(x); }
      else svc.textContent = '—';
      const status = el('td'); status.append(el('span', 'bk-badge bk-st-' + b.status, b.status_label));
      tr.append(when, who, svc, el('td', null, b.staff ? b.staff.label : '—'), status, el('td', null, b.source_label), el('td', 'bk-key', b.id));
      tr.addEventListener('click', () => openCard(b));
      tr.addEventListener('keydown', (e) => { if (e.key === 'Enter') openCard(b); });
      body.append(tr);
    });
  }
  let typing = null;
  L('q').addEventListener('input', () => { clearTimeout(typing); typing = setTimeout(() => loadList(), 300); });
  L('form').addEventListener('submit', (e) => { e.preventDefault(); loadList(); });
  ['from', 'to', 'staff', 'service', 'status', 'source', 'sort'].forEach((k) => L(k).addEventListener('change', () => loadList()));
  L('sorthead').addEventListener('click', () => { L('sort').value = L('sort').value === 'desc' ? 'asc' : 'desc'; loadList(); });
  L('clear').addEventListener('click', () => {
    ['q', 'from', 'to', 'staff', 'service', 'status', 'source'].forEach((k) => { L(k).value = ''; });
    L('sort').value = 'asc';
    loadList();
  });

  // ---- Needs attention ----
  let attKey = null;
  async function loadAttention() {
    data.attention = await api('GET', '/bookings/data/attention?' + qs({ page: st.page }));
    const n = data.attention.total;
    const badge = $('bkv-att-count');
    badge.hidden = !n;
    badge.textContent = String(n);
    if (view === 'attention') drawAttention();
  }
  function drawAttention() {
    const a = data.attention;
    if (!attKey || !a.groups.some((g) => g.key === attKey && g.count)) attKey = (a.groups.find((g) => g.count) || a.groups[0]).key;
    $('bkv-att-sum').textContent = a.total ? plural(a.total, 'booking') + ' from today on' : 'Nothing needs attention.';
    const tiles = $('bkv-att-tiles');
    tiles.replaceChildren();
    a.groups.forEach((g) => {
      const t = el('button', 'bkv-tile' + (g.count ? ' bkv-tile-on' : ''));
      t.type = 'button';
      t.setAttribute('aria-pressed', String(g.key === attKey));
      t.append(el('b', null, g.count), el('span', null, g.label), el('small', null, g.hint));
      t.addEventListener('click', () => { attKey = g.key; drawAttention(); });
      tiles.append(t);
    });
    const g = a.groups.find((x) => x.key === attKey);
    const box = $('bkv-att-list');
    box.replaceChildren(el('h4', null, g.label + ' (' + g.count + ')'));
    if (!g.cards.length) { box.append(el('p', 'bk-none', 'None right now.')); return; }
    g.cards.forEach((b) => {
      const row = el('button', 'bkv-att-row');
      row.type = 'button';
      row.append(el('span', 'bkv-att-when', fmtDate(b.date) + ' · ' + b.time), el('b', null, b.customer_name),
        el('span', 'bkv-sub', [b.service ? b.service.name : '', b.staff ? b.staff.label : '', b.status_label].filter(Boolean).join(' · ')),
        el('span', 'bkv-why', ((g.why || {})[b.id] || []).join('; ')));
      row.addEventListener('click', () => openCard(b));
      box.append(row);
    });
    if (g.count > g.cards.length) box.append(el('p', 'bk-hint', 'Showing the first ' + g.cards.length + '.'));
  }

  // ---- Available slots ----
  let slotsFor = null; // the desk date the panel last followed
  async function loadSlots() {
    if (slotsFor !== st.date) { $('bkv-s-date').value = st.date; slotsFor = st.date; }
    const service = $('bkv-s-service').value;
    const clear = () => { $('bkv-s-morning').replaceChildren(); $('bkv-s-afternoon').replaceChildren(); $('bkv-s-when').textContent = ''; };
    if (!service) { clear(); $('bkv-s-msg').textContent = 'Add a service in Setup to see open times.'; return; }
    try {
      data.slots = await api('GET', '/bookings/data/slots?' + qs({ page: st.page, date: $('bkv-s-date').value || st.date, service, staff: $('bkv-s-staff').value }));
    } catch (e) { clear(); $('bkv-s-msg').textContent = e.message; return; }
    drawSlots();
  }
  function drawSlots() {
    const r = data.slots;
    const use = r.count ? r : r.next;
    const date = r.count ? r.date : (r.next ? r.next.date : null);
    $('bkv-s-msg').textContent = r.message;
    $('bkv-s-when').textContent = use ? '· ' + (r.count ? r.label : r.next.label) : '';
    ['morning', 'afternoon'].forEach((part) => {
      const box = $('bkv-s-' + part);
      box.replaceChildren();
      const list = use ? use[part] : [];
      if (!list.length) box.append(el('span', 'bkv-none', 'None'));
      list.forEach((t) => {
        const b = el('button', 'bkv-time', t.time);
        b.type = 'button';
        if (!r.staff_id && t.staff) b.title = t.staff;
        b.addEventListener('click', () => prefillAdd({ service: r.service_id, staff: r.staff_id || '', date, time: t.value }));
        box.append(b);
      });
    });
  }
  ['bkv-s-service', 'bkv-s-staff', 'bkv-s-date'].forEach((id) => $(id).addEventListener('change', () => loadSlots()));
  const waitFor = (test, ms = 6000) => new Promise((resolve) => {
    const t0 = Date.now();
    const loop = () => { if (test()) resolve(true); else if (Date.now() - t0 > ms) resolve(false); else setTimeout(loop, 60); };
    loop();
  });
  /** A time of the panel opens + Add booking (444's dialog) with the service, staff member, date and time filled in. */
  async function prefillAdd(want) {
    st.date = want.date;
    bkDesk.addBooking();
    const dlg = $('bk-dlg');
    const f = dlg.querySelector('form');
    if (!dlg.open || !f || !f.elements.service || !f.elements.time) return;
    const loaded = () => f.elements.time.options.length > 0 && f.elements.time.options[0].textContent !== 'Loading…';
    await waitFor(loaded);
    f.elements.service.value = String(want.service);
    f.elements.staff.value = String(want.staff || '');
    f.elements.date.value = want.date;
    f.elements.service.dispatchEvent(new Event('change'));
    if (await waitFor(() => loaded() && [...f.elements.time.options].some((o) => o.value === want.time))) {
      f.elements.time.value = want.time;
      f.elements.time.dispatchEvent(new Event('change'));
    }
    if (f.elements.customer_name) f.elements.customer_name.focus();
  }

  // ---- after a change (and at each refresh): the open view, the slots, the attention count, the open card ----
  // Spec 449: opts.slots false (the 30 s auto refresh) leaves the Available slots panel as it is: it reloads only on a
  // person's action (a save, a pick in the panel) or on focus.
  let quiet = false;
  async function onChanged(opts = {}) {
    last = Date.now();
    try {
      if (view === 'day') await loadSchedule();
      else if (view === 'list') await loadList();
      if ((view === 'calendar' || view === 'day') && opts.slots !== false) await loadSlots();
      await loadAttention();
      await reopen();
    } catch (e) { toast(e.message); }
  }
  root.addEventListener('bk:changed', () => { const q = quiet; quiet = false; onChanged({ slots: !q }); });
  // The 444 page's first load may finish before this script runs: catch up with what it already drew.
  if (st.cal) decorate(st.cal);
  if (st.day) onChanged();

  // ---- auto refresh: every 30 s while the tab is visible, at once on focus; never under an open form ----
  async function tick(now) {
    if (document.visibilityState !== 'visible') return;
    if (formOpen()) return;
    const active = document.activeElement;
    if (active && active.closest && active.closest('.bk-acts')) return; // a status control in use
    if (now && Date.now() - last < 5000) return;
    last = Date.now();
    if (view === 'calendar') {
      quiet = !now; // the 30 s tick (now false) leaves the slots panel alone; focus (now true) reloads it
      try { await bkDesk.refresh(); } finally { quiet = false; } // the month and the day panel; bk:changed brings the rest
    }
    else await onChanged({ slots: !!now });
  }
  setInterval(() => tick(false), EVERY);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') tick(true); });
  window.addEventListener('focus', () => tick(true));
})();
</script>
