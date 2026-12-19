<x-layout>
  <x-slot name="title">Booking setup</x-slot>
  <x-slot name="heading">Bookings</x-slot>

  @include('bookings._style')

  {{-- Spec 412: /bookings/setup, for the CEO and the Owner: the page's services, staff, hours, booking settings and the
       Messenger booking flow. Names are put in as text. Spec 436: it follows the page's type (spec 424): an Orders page, or
       no Appointments page, reads one plain line; the company's business type is not here (platform admins only). --}}
  <div class="bk" id="bks" data-page="{{ $page }}" data-appointments="{{ $appointments ? '1' : '0' }}">
    <div class="bk-top">
      <div>
        <h2 class="bk-h">Booking setup<span class="bk-h-dot">.</span></h2>
        <div class="bk-sub">{{ $company }} · services, staff and hours per page. All times in Manila (GMT+8).</div>
      </div>
      <div class="bk-tools">
        @if (count($pages) > 1 || !$appointments && count($pages) > 0)
          <label class="bk-pick">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V8l8-5 8 5v13H4zm5-2h6v-6H9v6z" fill="currentColor"/></svg>
            <select id="bks-page" aria-label="Page">
              @if (!$appointments)
                <option value="" selected disabled>Appointments pages</option>
              @endif
              @foreach ($pages as $p)
                <option value="{{ $p['name'] }}" @selected($p['name'] === $page)>{{ $p['name'] }}</option>
              @endforeach
            </select>
          </label>
        @elseif ($appointments && $page)
          <span class="bk-pick bk-pick-one">{{ $page }}</span>
        @endif
        @if ($appointments)
          <a class="bk-btn-ghost" id="bks-cal" href="{{ url('/bookings') . ($page ? '?page=' . rawurlencode($page) : '') }}">Calendar</a>
        @endif
      </div>
    </div>

    @if (!$appointments && $empty)
      <div class="bk-card-box bk-empty"><div class="bk-empty-title">No pages yet</div><p>When the company has a Facebook page, set up its services here.</p></div>
    @elseif (!$appointments)
      <div class="bk-card-box bk-empty" id="bks-orders"><p>{{ $ordersLine }}</p></div>
    @else
      <section class="bk-card-box bk-sec" id="bks-services">
        <div class="bk-sec-head"><div><h3>Services</h3><p>What customers book, how long it takes (and the buffer kept free after it, e.g. to clean up) and its color on the calendar. Custom fields are the questions a booking of the service asks (the flow asks them; a required one must be answered).</p></div></div>
        <table class="bk-table"><thead><tr><th>Name</th><th style="width:110px">Minutes</th><th style="width:110px" title="Minutes kept free after the service">Buffer</th><th style="width:110px">Price</th><th style="width:120px">Color</th><th style="width:70px">On</th><th style="width:120px"></th></tr></thead><tbody id="bks-svc-rows"></tbody></table>
        <div class="bk-row-acts"><button type="button" class="bk-btn-ghost bk-small" id="bks-svc-add">+ Service</button><button type="button" class="bk-btn bk-small" id="bks-svc-save">Save services</button><span class="bk-err" id="bks-svc-err"></span></div>
      </section>

      <section class="bk-card-box bk-sec" id="bks-staff">
        <div class="bk-sec-head"><div><h3>Staff</h3><p>Who takes bookings. With no service ticked, a staff member does every service. Hours are set per staff member below.</p></div></div>
        <table class="bk-table"><thead><tr><th style="width:110px">Title</th><th>Name</th><th>Services</th><th style="width:70px">On</th><th style="width:40px"></th></tr></thead><tbody id="bks-staff-rows"></tbody></table>
        <div class="bk-row-acts"><button type="button" class="bk-btn-ghost bk-small" id="bks-staff-add">+ Staff member</button><button type="button" class="bk-btn bk-small" id="bks-staff-save">Save staff</button><span class="bk-err" id="bks-staff-err"></span></div>
      </section>

      <section class="bk-card-box bk-sec" id="bks-hours">
        <div class="bk-sec-head"><div><h3>Hours</h3><p>The weekly hours of a staff member (a day with no range is a day off), and dates with a day off or other hours. A change that leaves bookings outside the hours shows them first.</p></div></div>
        <div class="bk-tabs" id="bks-hours-tabs"></div>
        <div id="bks-hours-body"></div>
      </section>

      <section class="bk-card-box bk-sec" id="bks-settings">
        <div class="bk-sec-head"><div><h3>Booking settings</h3><p>For this page.</p></div></div>
        <div class="bk-grid2" id="bks-settings-body"></div>
        <div class="bk-row-acts"><button type="button" class="bk-btn bk-small" id="bks-settings-save">Save settings</button><span class="bk-err" id="bks-settings-err"></span></div>
      </section>

      <section class="bk-card-box bk-sec" id="bks-rules">
        <div class="bk-sec-head"><div><h3>Clinic rules</h3><p>For the whole page, in Messenger and at the desk: breaks when no one is booked, dates the clinic is closed, how many patients can be seen at the same time, and how long an unconfirmed Messenger booking holds its time.</p></div></div>
        <div class="bk-grid2" id="bks-rules-body"></div>
        <div class="bk-row-acts"><button type="button" class="bk-btn bk-small" id="bks-rules-save">Save clinic rules</button><span class="bk-err" id="bks-rules-err"></span></div>
      </section>

      <section class="bk-card-box bk-sec" id="bks-flow">
        <div class="bk-sec-head"><div><h3>Messenger booking flow</h3><p>The chatbot books with three steps of the flow editor: "Booking: open times", "Booking: book" and "Booking: change". They read and write this site's bookings directly; each shows its inputs and outputs in the editor. "Create booking flow" makes a ready flow for this page with them; a page that already has a flow keeps it.</p></div></div>
        <div class="bk-grid2">
          <div><div class="bk-hint">This page's flow</div><div id="bks-flow-state" style="margin-top:4px"></div></div>
          <div><div class="bk-hint">Chatbot replies</div><div style="margin-top:4px">{!! $repliesOn ? '<span class="bk-tag bk-tag-on">On</span>' : '<span class="bk-tag">Off: no message or reminder is sent</span>' !!}</div></div>
        </div>
        <div class="bk-row-acts">
          <button type="button" class="bk-btn bk-small" id="bks-create-flow">Create booking flow</button>
          <span class="bk-hint" id="bks-flow-msg"></span>
        </div>
      </section>
    @endif

    <dialog class="bk-dlg" id="bks-dlg"></dialog>
    <div class="bk-toast" id="bks-toast" role="status" hidden></div>
  </div>

  <script>
  (() => {
    const root = document.getElementById('bks');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const $ = (id) => document.getElementById(id);
    const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined && text !== null) e.textContent = String(text); return e; };
    async function api(method, url, body) {
      const r = await fetch(url, { method, credentials: 'same-origin', body: body ? JSON.stringify(body) : undefined,
        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' } });
      let j = null;
      try { j = await r.json(); } catch (e) { /* not JSON */ }
      if (!r.ok) { const x = new Error((j && (j.message || j.reason || j.error)) || ('Something went wrong (HTTP ' + r.status + ').')); x.data = j; throw x; }
      return j;
    }
    function toast(text) { const t = $('bks-toast'); t.textContent = text; t.hidden = false; clearTimeout(toast.t); toast.t = setTimeout(() => { t.hidden = true; }, 3200); }

    const pick = $('bks-page');
    if (pick) pick.onchange = () => { if (pick.value) location.href = '/bookings/setup?page=' + encodeURIComponent(pick.value); };
    if (root.dataset.appointments !== '1' || !root.dataset.page) return;

    const st = { page: root.dataset.page, data: null, services: [], staff: [], hoursFor: null, hours: null };
    const DAYS = [[1, 'Monday'], [2, 'Tuesday'], [3, 'Wednesday'], [4, 'Thursday'], [5, 'Friday'], [6, 'Saturday'], [0, 'Sunday']];
    const inp = (type, value, attrs = {}) => { const i = el('input'); i.type = type; if (value !== undefined && value !== null) i.value = value; Object.entries(attrs).forEach(([k, v]) => i.setAttribute(k, v)); return i; };
    const sel = (opts, value) => { const s = el('select'); opts.forEach(([v, t]) => { const o = el('option', null, t); o.value = v; s.append(o); }); if (value !== undefined && value !== null) s.value = String(value); return s; };
    const td = (cls, ...kids) => { const c = el('td', cls); kids.forEach((k) => c.append(k)); return c; };
    const xBtn = (title, fn) => { const b = el('button', 'bk-x', '×'); b.type = 'button'; b.title = title; b.onclick = fn; return b; };

    async function load() {
      st.data = await api('GET', '/bookings/data/setup?page=' + encodeURIComponent(st.page));
      st.services = st.data.services.map((s) => ({ ...s, fields: s.fields.map((f) => ({ ...f })) }));
      st.staff = st.data.staff.map((s) => ({ ...s }));
      if (!st.staff.some((s) => s.id === st.hoursFor)) st.hoursFor = st.staff[0] ? st.staff[0].id : null;
      drawServices(); drawStaff(); drawHours(); drawSettings(); drawRules(); drawFlow();
    }

    // ---- services ----
    function drawServices() {
      const body = $('bks-svc-rows'); body.replaceChildren();
      const colors = Object.keys(st.data.colors);
      st.services.forEach((s, i) => {
        const tr = el('tr');
        const name = inp('text', s.name, { maxlength: 80, placeholder: 'e.g. Dental cleaning', 'aria-label': 'Service name' }); name.oninput = () => { s.name = name.value; };
        const dur = inp('number', s.duration_min, { min: 5, max: 600, step: 5, 'aria-label': 'Minutes' }); dur.oninput = () => { s.duration_min = dur.value; };
        const buffer = inp('number', s.buffer_min || '', { min: 0, max: 240, step: 5, placeholder: '0', 'aria-label': 'Buffer minutes after' }); buffer.oninput = () => { s.buffer_min = buffer.value; };
        const price = inp('number', s.price ?? '', { min: 0, step: '0.01', placeholder: '—', 'aria-label': 'Price' }); price.oninput = () => { s.price = price.value; };
        const color = sel(colors.map((c) => [c, c[0].toUpperCase() + c.slice(1)]), s.color); color.onchange = () => { s.color = color.value; drawServices(); };
        color.style.borderLeft = '6px solid ' + st.data.colors[s.color];
        const on = inp('checkbox'); on.checked = s.active !== false; on.onchange = () => { s.active = on.checked; };
        const fieldsBtn = el('button', 'bk-btn-ghost bk-small', 'Fields (' + s.fields.length + ')'); fieldsBtn.type = 'button';
        fieldsBtn.onclick = () => { s.open = !s.open; drawServices(); };
        tr.append(td('bk-wide', name), td(null, dur), td(null, buffer), td(null, price), td(null, color), td(null, on), td(null, fieldsBtn, xBtn('Remove (turned off when saved)', () => { st.services.splice(i, 1); drawServices(); })));
        body.append(tr);
        if (s.open) {
          const box = el('div', 'bk-sub-fields');
          s.fields.forEach((f, j) => {
            const row = el('div', 'bk-ranges');
            const label = inp('text', f.label, { maxlength: 60, placeholder: 'Question, e.g. Preferred branch', class: 'bk-in', style: 'max-width:280px' }); label.oninput = () => { f.label = label.value; };
            const req = el('label', 'bk-hint'); const rc = inp('checkbox'); rc.checked = !!f.required; rc.onchange = () => { f.required = rc.checked; }; req.append(rc, document.createTextNode(' Required'));
            row.append(label, req, f.key ? el('span', 'bk-tag', f.key) : el('span', 'bk-hint', 'new'), xBtn('Remove field', () => { s.fields.splice(j, 1); drawServices(); }));
            box.append(row);
          });
          const add = el('button', 'bk-btn-ghost bk-small', '+ Field'); add.type = 'button'; add.onclick = () => { s.fields.push({ key: '', label: '', required: false }); drawServices(); };
          box.append(add);
          const r2 = el('tr'); const c2 = el('td'); c2.colSpan = 7; c2.className = 'bk-wide'; c2.append(box); r2.append(c2); body.append(r2);
        }
      });
      if (!st.services.length) { const tr = el('tr'); const c = el('td', 'bk-hint', 'No services yet.'); c.colSpan = 7; tr.append(c); body.append(tr); }
    }
    $('bks-svc-add').onclick = () => { st.services.push({ id: null, name: '', duration_min: 30, buffer_min: 0, price: '', color: Object.keys(st.data.colors)[st.services.length % 8], active: true, fields: [] }); drawServices(); };
    $('bks-svc-save').onclick = async () => {
      const err = $('bks-svc-err'); err.textContent = '';
      try {
        await api('PUT', '/bookings/setup/services', { page: st.page, services: st.services.map((s) => ({ id: s.id, name: s.name, duration_min: Number(s.duration_min), buffer_min: s.buffer_min === '' || s.buffer_min === undefined ? 0 : Number(s.buffer_min), price: s.price === '' ? null : s.price,
          color: s.color, active: s.active !== false, fields: s.fields.filter((f) => (f.label || '').trim() !== '').map((f) => ({ key: f.key, label: f.label, required: !!f.required })) })) });
        toast('Services saved.'); await load();
      } catch (e) { err.textContent = e.message; }
    };

    // ---- staff ----
    function drawStaff() {
      const body = $('bks-staff-rows'); body.replaceChildren();
      st.staff.forEach((s, i) => {
        const tr = el('tr');
        const title = inp('text', s.title, { maxlength: 30, placeholder: 'Dr.', 'aria-label': 'Title' }); title.oninput = () => { s.title = title.value; };
        const name = inp('text', s.name, { maxlength: 80, placeholder: 'Name', 'aria-label': 'Name' }); name.oninput = () => { s.name = name.value; };
        const svc = el('div', 'bk-ranges');
        st.data.services.filter((x) => x.active).forEach((x) => {
          const l = el('label', 'bk-tag'); const c = inp('checkbox'); c.checked = (s.services || []).includes(x.id);
          c.onchange = () => { s.services = c.checked ? [...(s.services || []), x.id] : (s.services || []).filter((y) => y !== x.id); };
          l.append(c, document.createTextNode(' ' + x.name)); svc.append(l);
        });
        if (!st.data.services.length) svc.append(el('span', 'bk-hint', 'Save services first.'));
        const on = inp('checkbox'); on.checked = s.active !== false; on.onchange = () => { s.active = on.checked; };
        tr.append(td(null, title), td(null, name), td('bk-wide', svc), td(null, on), td(null, xBtn('Remove (turned off when saved)', () => { st.staff.splice(i, 1); drawStaff(); })));
        body.append(tr);
      });
      if (!st.staff.length) { const tr = el('tr'); const c = el('td', 'bk-hint', 'No staff yet.'); c.colSpan = 5; tr.append(c); body.append(tr); }
    }
    $('bks-staff-add').onclick = () => { st.staff.push({ id: null, title: '', name: '', services: [], active: true, user_id: null }); drawStaff(); };
    $('bks-staff-save').onclick = async () => {
      const err = $('bks-staff-err'); err.textContent = '';
      try {
        await api('PUT', '/bookings/setup/staff', { page: st.page, staff: st.staff.map((s) => ({ id: s.id, title: s.title, name: s.name, services: s.services || [], active: s.active !== false, user_id: s.user_id })) });
        toast('Staff saved.'); await load();
      } catch (e) { err.textContent = e.message; }
    };

    // ---- hours ----
    function rangeEl(list, k, redraw) {
      const r = list[k]; const box = el('span', 'bk-range');
      const a = inp('time', r.start, { 'aria-label': 'From', step: 300 }); a.onchange = () => { r.start = a.value; };
      const b = inp('time', r.end, { 'aria-label': 'To', step: 300 }); b.onchange = () => { r.end = b.value; };
      box.append(a, el('span', 'bk-hint', '–'), b, xBtn('Remove range', () => { list.splice(k, 1); redraw(); }));
      return box;
    }
    function drawHours() {
      const tabs = $('bks-hours-tabs'), body = $('bks-hours-body');
      tabs.replaceChildren(); body.replaceChildren();
      const saved = st.data.staff.filter((s) => s.id);
      if (!saved.length) { body.append(el('p', 'bk-hint', 'Save a staff member first.')); return; }
      saved.forEach((s) => { const b = el('button', 'bk-tab', s.label); b.type = 'button'; b.setAttribute('aria-pressed', String(s.id === st.hoursFor)); b.onclick = () => { st.hoursFor = s.id; st.hours = null; drawHours(); }; tabs.append(b); });
      const s = saved.find((x) => x.id === st.hoursFor) || saved[0];
      st.hoursFor = s.id;
      if (!st.hours || st.hours.id !== s.id) st.hours = { id: s.id, weekly: s.hours.weekly.map((d) => d.map((r) => ({ ...r }))), dates: s.hours.dates.map((d) => ({ ...d, ranges: d.ranges.map((r) => ({ ...r })) })), removed: [] };
      const h = st.hours;
      const grid = el('div', 'bk-hours');
      DAYS.forEach(([wd, name]) => {
        const cell = el('div', 'bk-ranges');
        const list = h.weekly[wd];
        list.forEach((_, k) => cell.append(rangeEl(list, k, drawHours)));
        if (!list.length) cell.append(el('span', 'bk-off', 'Day off'));
        const add = el('button', 'bk-btn-ghost bk-small', '+'); add.type = 'button'; add.title = 'Add a range';
        add.onclick = () => { list.push(list.length ? { start: '13:00', end: '17:00' } : { start: '09:00', end: '12:00' }); drawHours(); };
        cell.append(add);
        grid.append(el('div', 'bk-day-name', name), cell);
      });
      body.append(grid, el('h4', null, 'Dates'));
      body.lastChild.style.cssText = 'margin:16px 0 6px;font-size:13px;';
      const dates = el('div');
      h.dates.forEach((d, i) => {
        const row = el('div', 'bk-ranges'); row.style.marginBottom = '6px';
        const date = inp('date', d.date, { class: 'bk-in', style: 'width:160px' }); date.onchange = () => { d.date = date.value; };
        const offL = el('label', 'bk-tag'); const off = inp('checkbox'); off.checked = !!d.off; off.onchange = () => { d.off = off.checked; if (d.off) d.ranges = []; drawHours(); }; offL.append(off, document.createTextNode(' Day off'));
        row.append(date, offL);
        if (!d.off) { d.ranges.forEach((_, k) => row.append(rangeEl(d.ranges, k, drawHours))); const add = el('button', 'bk-btn-ghost bk-small', '+ hours'); add.type = 'button'; add.onclick = () => { d.ranges.push({ start: '09:00', end: '12:00' }); drawHours(); }; row.append(add); }
        const note = inp('text', d.note || '', { maxlength: 120, placeholder: 'Note (e.g. Seminar)', class: 'bk-in', style: 'width:180px' }); note.oninput = () => { d.note = note.value; };
        row.append(note, xBtn('Back to the weekly hours', () => { h.removed.push(d.date); h.dates.splice(i, 1); drawHours(); }));
        dates.append(row);
      });
      const addDate = el('button', 'bk-btn-ghost bk-small', '+ Date'); addDate.type = 'button';
      addDate.onclick = () => { h.dates.push({ date: new Date(Date.now() + 8 * 3600e3).toISOString().slice(0, 10), off: true, ranges: [], note: '' }); drawHours(); };
      const save = el('button', 'bk-btn bk-small', 'Save hours'); save.type = 'button';
      const err = el('span', 'bk-err');
      const acts = el('div', 'bk-row-acts'); acts.append(addDate, save, err);
      const clashBox = el('div');
      body.append(dates, acts, clashBox);
      save.onclick = () => saveHours(s, h, false, err, clashBox);
    }
    async function saveHours(s, h, confirm, err, clashBox) {
      err.textContent = ''; clashBox.replaceChildren();
      const weekly = {}; DAYS.forEach(([wd]) => { weekly[wd] = h.weekly[wd]; });
      const dates = [...h.dates.map((d) => ({ date: d.date, off: !!d.off, ranges: d.off ? [] : d.ranges, note: d.note })), ...h.removed.filter((x) => !h.dates.some((d) => d.date === x)).map((x) => ({ date: x, off: false, ranges: [] }))];
      try {
        const r = await api('PUT', '/bookings/setup/staff/' + s.id + '/hours', { page: st.page, weekly, dates, confirm });
        toast(r.clashes_marked ? r.clashes_marked + ' booking(s) marked as outside hours.' : 'Hours saved.');
        st.hours = null; await load();
      } catch (e) {
        if (e.data && e.data.error === 'clashes') {
          const box = el('div', 'bk-clashes'); box.append(el('div', null, e.message));
          const ul = el('ul'); ul.style.margin = '6px 0 8px 18px';
          e.data.clashes.slice(0, 20).forEach((c) => ul.append(el('li', null, c.day + ' · ' + c.time)));
          if (e.data.clashes.length > 20) ul.append(el('li', null, '…and ' + (e.data.clashes.length - 20) + ' more'));
          const go = el('button', 'bk-btn bk-small', 'Save anyway'); go.type = 'button'; go.onclick = () => saveHours(s, h, true, err, clashBox);
          box.append(ul, go); clashBox.append(box);
        } else { err.textContent = e.message; }
      }
    }

    // ---- settings ----
    function drawSettings() {
      const s = st.data.settings, body = $('bks-settings-body'); body.replaceChildren();
      const lbl = (text, input, hint) => { const l = el('label', 'bk-lbl'); l.append(el('span', null, text), input); if (hint) l.append(el('small', 'bk-hint', hint)); return l; };
      const notice = [[0, 'None'], [30, '30 minutes'], [60, '1 hour'], [120, '2 hours'], [180, '3 hours'], [360, '6 hours'], [720, '12 hours'], [1440, '1 day'], [2880, '2 days']];
      if (!notice.some(([v]) => v === s.min_notice_min)) notice.push([s.min_notice_min, s.min_notice_min + ' minutes']);
      const leads = [[0, 'Off'], ...Object.entries(st.data.leads).map(([v, t]) => [Number(v), t])];
      if (!leads.some(([v]) => v === s.reminder_lead_min)) leads.push([s.reminder_lead_min, s.reminder_lead_min + ' minutes before']);
      const f = {
        enabled: sel([['1', 'On'], ['0', 'Off']], s.enabled ? '1' : '0'),
        auto_confirm: sel([['0', 'Pending until staff confirm'], ['1', 'Confirmed right away']], s.auto_confirm ? '1' : '0'),
        slot_step: sel(st.data.steps.map((v) => [v, v + ' minutes']), s.slot_step),
        horizon_days: inp('number', s.horizon_days, { min: 1, max: 365 }),
        min_notice_min: sel(notice, s.min_notice_min),
        reminder_lead_min: sel(leads, s.reminder_lead_min),
      };
      const text = el('textarea'); text.rows = 3; text.maxLength = 600; text.value = s.reminder_text;
      body.append(lbl('Bookings', f.enabled), lbl('New Messenger bookings', f.auto_confirm), lbl('Slot step', f.slot_step, 'Open times start every this many minutes.'),
        lbl('Book ahead (days)', f.horizon_days), lbl('Minimum notice', f.min_notice_min), lbl('Reminder', f.reminder_lead_min, 'Sent once in Messenger. The default; each booking can pick its own on its card.'));
      const t = lbl('Reminder text', text, 'Can use ' + st.data.placeholders.map((p) => '{' + p + '}').join(', ') + '.'); t.style.gridColumn = '1 / -1';
      body.append(t);
      st.settingsInputs = { ...f, reminder_text: text, ...drawReplies(body, s, lbl) };
    }

    /**
     * Spec 447: Messenger replies: the question after the reminder (Confirm / Reschedule / Cancel) and the answers to the
     * customer's reply. Taglish with po; {options} = the open times offered (up to two other days within 21 days, same staff).
     */
    function drawReplies(body, s, lbl) {
      const head = el('div', 'bks-replies-head');
      head.append(el('h4', null, 'Messenger replies'), el('p', 'bk-hint', 'The reminder asks the customer to confirm. A Confirm keeps the slot; a Reschedule offers up to two other days within 21 days with the same staff member, and the old time stays held until a new one is saved; a Cancel frees the time. Each booking can pick its own reminder time on its card.'));
      head.style.gridColumn = '1 / -1';
      body.append(head);
      const out = {};
      Object.entries(st.data.reply_labels || {}).forEach(([k, label]) => {
        const area = el('textarea'); area.rows = 3; area.maxLength = 600; area.value = s[k] ?? '';
        const allowed = k === 'reminder_ask_text' ? st.data.placeholders : st.data.reply_placeholders;
        const l = lbl(label, area, 'Can use ' + allowed.map((p) => '{' + p + '}').join(', ') + '.');
        l.style.gridColumn = '1 / -1';
        body.append(l);
        out[k] = area;
      });
      return out;
    }
    $('bks-settings-save').onclick = async () => {
      const f = st.settingsInputs, err = $('bks-settings-err'); err.textContent = '';
      try {
        await api('PUT', '/bookings/setup/settings', { page: st.page, enabled: f.enabled.value === '1', auto_confirm: f.auto_confirm.value === '1', slot_step: Number(f.slot_step.value),
          horizon_days: Number(f.horizon_days.value), min_notice_min: Number(f.min_notice_min.value), reminder_lead_min: Number(f.reminder_lead_min.value), reminder_text: f.reminder_text.value,
          ...Object.fromEntries(Object.keys(st.data.reply_labels || {}).map((k) => [k, f[k].value])) });
        toast('Settings saved.'); await load();
      } catch (e) { err.textContent = e.message; }
    };

    // ---- clinic rules (spec 444) ----
    function drawRules() {
      const s = st.data.settings, body = $('bks-rules-body'); body.replaceChildren();
      const lbl = (text, input, hint) => { const l = el('label', 'bk-lbl'); l.append(el('span', null, text), input); if (hint) l.append(el('small', 'bk-hint', hint)); return l; };
      st.breaks = (s.breaks || []).map((b) => ({ ...b }));
      const breaks = el('div', 'bk-lbl'); breaks.append(el('span', null, 'Breaks'));
      const list = el('div');
      const drawBreaks = () => {
        list.replaceChildren();
        if (!st.breaks.length) list.append(el('div', 'bk-off', 'No breaks.'));
        st.breaks.forEach((b, i) => {
          const r = el('div', 'bk-range');
          const a = inp('time', b.start, { step: 900, 'aria-label': 'Break start' }); a.oninput = () => { b.start = a.value; };
          const z = inp('time', b.end, { step: 900, 'aria-label': 'Break end' }); z.oninput = () => { b.end = z.value; };
          r.append(a, el('span', null, '–'), z, xBtn('Remove break', () => { st.breaks.splice(i, 1); drawBreaks(); }));
          list.append(r);
        });
        const add = el('button', 'bk-btn-ghost bk-small', '+ Break'); add.type = 'button';
        add.onclick = () => { st.breaks.push({ start: '12:00', end: '13:00' }); drawBreaks(); };
        if (st.breaks.length < 6) list.append(add);
      };
      drawBreaks();
      breaks.append(list, el('small', 'bk-hint', 'Every day, for every staff member. No visit runs into a break.'));
      const closed = el('textarea'); closed.rows = 3; closed.placeholder = '2026-12-25, 2027-01-01'; closed.value = (s.closed_dates || []).join(', ');
      const chairs = inp('number', s.chairs ?? '', { min: 1, max: 100, placeholder: 'No limit' });
      const hold = inp('number', s.pending_hold_hours || '', { min: 1, max: 720, placeholder: 'No limit' });
      body.append(breaks, lbl('Closed dates', closed, 'No bookings on these dates. Dates like 2026-12-25, separated by commas.'),
        lbl('Chair limit', chairs, 'The most patients seen at the same time on this page. Blank = one per staff member.'),
        lbl('Pending holds for (hours)', hold, 'An unconfirmed Messenger booking is cancelled after this many hours ("Not confirmed in time"); no message is sent. Blank = it waits.'));
      st.rulesInputs = { closed, chairs, hold };
    }
    $('bks-rules-save').onclick = async () => {
      const f = st.rulesInputs, err = $('bks-rules-err'); err.textContent = '';
      try {
        await api('PUT', '/bookings/setup/settings', { page: st.page, breaks: st.breaks.map((b) => ({ start: b.start, end: b.end })),
          closed_dates: f.closed.value.split(/[\s,]+/).map((d) => d.trim()).filter(Boolean),
          chairs: f.chairs.value === '' ? null : Number(f.chairs.value), pending_hold_hours: f.hold.value === '' ? null : Number(f.hold.value) });
        toast('Clinic rules saved.'); await load();
      } catch (e) { err.textContent = e.message; }
    };

    // ---- flow ----
    function drawFlow() {
      const box = $('bks-flow-state'); box.replaceChildren();
      const f = st.data.flow;
      if (f) { const a = el('a', null, f.name); a.href = f.url; box.append(a); } else box.append(el('span', 'bk-tag', 'None'));
      $('bks-create-flow').disabled = !!f;
      $('bks-create-flow').title = f ? 'This page already has a flow.' : '';
    }
    const flowMsg = (t) => { $('bks-flow-msg').textContent = t; };
    $('bks-create-flow').onclick = async () => {
      try { const r = await api('POST', '/bookings/setup/flow', { page: st.page }); flowMsg('Created "' + r.flow.name + '" and set it as this page’s flow.'); await load(); } catch (e) { flowMsg(e.message); }
    };

    load().catch((e) => toast(e.message));
  })();
  </script>
</x-layout>
