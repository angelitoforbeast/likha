<x-layout>
  <x-slot name="title">Bookings</x-slot>
  <x-slot name="heading">Bookings</x-slot>

  @include('bookings._style')

  {{-- Spec 412: the Booking calendar. The month and the selected day come from /bookings/data/*; customer names, phones,
       notes and custom field values are put on the page as text only (textContent), never as HTML. --}}
  <div class="bk" id="bk" data-page="{{ $page }}" data-today="{{ $today }}" data-setup="{{ $canSetup ? '1' : '0' }}">
    <div class="bk-top">
      <div>
        <h2 class="bk-h">Booking calendar<span class="bk-h-dot">.</span></h2>
        <div class="bk-sub" id="bk-sub">&nbsp;</div>
      </div>
      <div class="bk-tools">
        <button type="button" class="bk-clash-pill" id="bk-clash" hidden></button>
        <x-team-filter screen="bookings" :visible="$teamVisible ?? null" />{{-- Spec 419 amendment 2: the Team filter (the page picker keeps to the picked teams' pages). --}}@if (count($pages) > 1)
          <label class="bk-pick">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V8l8-5 8 5v13H4zm5-2h6v-6H9v6z" fill="currentColor"/></svg>
            <select id="bk-page" aria-label="Page">
              @foreach ($pages as $p)
                <option value="{{ $p['name'] }}" @selected($p['name'] === $page)>{{ $p['name'] }}</option>
              @endforeach
            </select>
          </label>
        @elseif ($page)
          <span class="bk-pick bk-pick-one">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V8l8-5 8 5v13H4zm5-2h6v-6H9v6z" fill="currentColor"/></svg>{{ $page }}
          </span>
        @endif
        <label class="bk-pick">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M7 12h10M10 18h4" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
          <select id="bk-service" aria-label="Service"><option value="">All services</option></select>
        </label>
        @if ($canSetup)
          <a class="bk-btn-ghost" id="bk-setup" href="{{ url('/bookings/setup') . ($page ? '?page=' . rawurlencode($page) : '') }}">Setup</a>
        @endif
      </div>
    </div>

    @if (!$page)
      <div class="bk-card-box bk-empty">
        <div class="bk-empty-title">No pages yet</div>
        <p>Bookings work per Facebook page. When your company has a page (or your team is given one), it shows here.</p>
      </div>
    @else
      @include('bookings._tabs'){{-- Spec 446: Calendar | Day | List | Needs attention | Raw data --}}
      <div class="bk-main">
        <section class="bk-card-box bk-cal" aria-label="Month">
          <div class="bk-cal-head">
            <svg class="bk-ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M3 10h18M8 3v4M16 3v4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
            <h3 id="bk-month">&nbsp;</h3>
            <div class="bk-nav">
              <button type="button" id="bk-prev" aria-label="Previous month">&#8249;</button>
              <button type="button" id="bk-today">Today</button>
              <button type="button" id="bk-next" aria-label="Next month">&#8250;</button>
            </div>
          </div>
          <div class="bk-week" aria-hidden="true"><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span></div>
          <div class="bk-grid" id="bk-grid"></div>
          <div class="bk-legend" id="bk-legend"></div>
        </section>

        <aside class="bk-day" id="bk-day" aria-live="polite">
          <div class="bk-day-head">
            <div class="bk-datebox"><span id="bk-day-mon">&nbsp;</span><b id="bk-day-num">&nbsp;</b></div>
            <div class="bk-day-titles">
              <h3 id="bk-day-title">&nbsp;</h3>
              <div class="bk-day-sum">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2C6.5 2 2 6.1 2 11.2c0 2.9 1.5 5.5 3.8 7.2V22l3.5-1.9c.9.3 1.8.4 2.7.4 5.5 0 10-4.1 10-9.2S17.5 2 12 2zm1 12.4-2.6-2.7-5 2.7 5.5-5.8 2.6 2.7 5-2.7-5.5 5.8z" fill="currentColor"/></svg>
                <span id="bk-day-sum">&nbsp;</span>
              </div>
            </div>
            <div class="bk-day-btns">
              <button type="button" class="bk-btn-ghost" id="bk-block">Block time</button>
              <button type="button" class="bk-btn" id="bk-add">+ Add booking</button>
            </div>
          </div>
          <div class="bk-cards" id="bk-cards"></div>
        </aside>
      </div>
      @include('bookings._views'){{-- Spec 446: the Day, List and Needs attention views and the Available slots panel --}}
      <div class="bk-tz">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="1.6" fill="none" stroke-linecap="round"/></svg>
        All times in Manila (GMT+8)
      </div>
    @endif

    <dialog class="bk-dlg" id="bk-dlg"></dialog>
    <div class="bk-toast" id="bk-toast" role="status" hidden></div>
  </div>

  @if ($page)
  <script>
  (() => {
    const root = document.getElementById('bk');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const $ = (id) => document.getElementById(id);
    // ?date=YYYY-MM-DD opens that day (a link to one day); otherwise today.
    const asked = new URLSearchParams(location.search).get('date');
    const start = /^\d{4}-\d{2}-\d{2}$/.test(asked || '') ? asked : root.dataset.today;
    const st = { page: root.dataset.page, today: root.dataset.today, month: start.slice(0, 7), date: start, service: '', cal: null, day: null };

    // Text only: every value from the server goes in as textContent.
    const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined && text !== null) e.textContent = String(text); return e; };
    const qs = (o) => new URLSearchParams(Object.entries(o).filter(([, v]) => v !== '' && v !== null && v !== undefined)).toString();
    const color = (name) => (st.cal && st.cal.colors[name]) || '#475569';
    async function api(method, url, body) {
      const r = await fetch(url, { method, credentials: 'same-origin', body: body ? JSON.stringify(body) : undefined,
        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' } });
      let j = null;
      try { j = await r.json(); } catch (e) { /* not JSON */ }
      if (!r.ok) { const x = new Error((j && (j.message || j.reason)) || ('Something went wrong (HTTP ' + r.status + ').')); x.data = j; throw x; }
      return j;
    }
    function toast(text) {
      const t = $('bk-toast'); t.textContent = text; t.hidden = false;
      clearTimeout(toast.t); toast.t = setTimeout(() => { t.hidden = true; }, 3200);
    }

    async function loadCal() { st.cal = await api('GET', '/bookings/data/calendar?' + qs({ page: st.page, month: st.month, service: st.service })); drawCal(); }
    async function loadDay() { st.day = await api('GET', '/bookings/data/day?' + qs({ page: st.page, date: st.date })); drawDay(); }
    async function refresh() {
      try { await Promise.all([loadCal(), loadDay()]); } catch (e) { toast(e.message); }
      root.dispatchEvent(new CustomEvent('bk:changed')); // spec 446: the other views follow
    }

    function drawCal() {
      const c = st.cal;
      $('bk-month').textContent = c.label;
      $('bk-sub').textContent = c.subtitle;
      const pill = $('bk-clash');
      pill.hidden = !c.clashes;
      pill.textContent = c.clashes + (c.clashes === 1 ? ' booking' : ' bookings') + ' outside hours';
      const sel = $('bk-service');
      if (sel.dataset.page !== c.page) {
        sel.length = 1;
        c.services.forEach((s) => { const o = el('option', null, s.name + (s.active ? '' : ' (off)')); o.value = s.id; sel.append(o); });
        sel.dataset.page = c.page;
        sel.value = st.service;
      }
      const [y, m] = c.month.split('-').map(Number);
      const lead = (new Date(Date.UTC(y, m - 1, 1)).getUTCDay() + 6) % 7;
      const inMonthDays = new Date(Date.UTC(y, m, 0)).getUTCDate();
      const cells = Math.ceil((lead + inMonthDays) / 7) * 7;
      const days = Object.fromEntries(c.days.map((d) => [d.date, d]));
      const grid = $('bk-grid');
      grid.replaceChildren();
      for (let i = 0; i < cells; i++) {
        const d = new Date(Date.UTC(y, m - 1, 1 - lead + i));
        const iso = d.toISOString().slice(0, 10);
        const inMonth = d.getUTCMonth() === m - 1;
        const info = inMonth ? days[iso] : null;
        const b = el('button', 'bk-cell' + (inMonth ? '' : ' bk-out') + (iso === st.date ? ' bk-sel' : '') + (iso === c.today ? ' bk-is-today' : ''));
        b.type = 'button';
        b.dataset.date = iso;
        b.append(el('span', 'bk-num', d.getUTCDate()));
        if (info) {
          if (info.clashes) b.append(el('span', 'bk-cell-clash', '!'));
          info.chips.forEach((ch) => {
            const chip = el('span', 'bk-chip'); chip.style.setProperty('--c', color(ch.color));
            chip.append(el('i', 'bk-dot'), el('span', 'bk-chip-name', ch.name)); b.append(chip);
          });
          if (info.more > 0) b.append(el('span', 'bk-more', '+' + info.more + ' more'));
          const dots = el('span', 'bk-dots');
          info.chips.forEach((ch) => { const dot = el('i', 'bk-dot'); dot.style.setProperty('--c', color(ch.color)); dots.append(dot); });
          if (info.more > 0) dots.append(el('small', null, '+' + info.more));
          b.append(dots);
          b.setAttribute('aria-label', iso + ': ' + info.count + (info.count === 1 ? ' booking' : ' bookings'));
        }
        b.addEventListener('click', () => {
          st.date = iso;
          if (!inMonth) { st.month = iso.slice(0, 7); refresh(); return; }
          grid.querySelectorAll('.bk-sel').forEach((x) => x.classList.remove('bk-sel'));
          b.classList.add('bk-sel');
          loadDay().catch((e) => toast(e.message));
          if (window.matchMedia('(max-width: 900px)').matches) $('bk-day').scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
        grid.append(b);
      }
      const legend = $('bk-legend');
      legend.replaceChildren();
      c.services.filter((s) => s.active).forEach((s) => { const it = el('span', 'bk-leg'); it.style.setProperty('--c', color(s.color)); it.append(el('i', 'bk-dot'), el('span', null, s.name)); legend.append(it); });
      root.dispatchEvent(new CustomEvent('bk:cal', { detail: c })); // spec 446: the month cells' first entry, count and blocks
    }

    function iconLine(kind, text) {
      const p = el('div', 'bk-line');
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('aria-hidden', 'true');
      const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      path.setAttribute('d', {
        person: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm-7 9a7 7 0 0 1 14 0',
        phone: 'M6.6 10.8a15 15 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1L6.6 10.8z',
        clock: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zm0 4v5l3 2',
      }[kind]);
      path.setAttribute('fill', 'none'); path.setAttribute('stroke', 'currentColor'); path.setAttribute('stroke-width', '1.6'); path.setAttribute('stroke-linecap', 'round');
      svg.append(path); p.append(svg, el('span', null, text));
      return p;
    }

    function drawDay() {
      const d = st.day;
      $('bk-day-mon').textContent = d.month_short;
      $('bk-day-num').textContent = d.day_number;
      $('bk-day-title').textContent = d.heading;
      $('bk-day-sum').textContent = d.count ? (d.messenger === d.count ? d.messenger + ' Messenger booking' + (d.messenger === 1 ? '' : 's') : d.summary) : 'No bookings';
      const box = $('bk-cards');
      box.replaceChildren();
      if (!d.cards.length) { box.append(el('p', 'bk-none', 'No bookings on this day.')); return; }
      d.cards.forEach((b) => box.append(b.kind === 'block' ? blockCard(b) : card(b)));
    }

    const span = (b) => b.time + ' – ' + b.ends_time;

    /** The history of a booking or a block: who, when (Manila), what changed (old → new). */
    function historyBox(b) {
      const h = el('details', 'bk-fields bk-hist');
      h.append(el('summary', null, 'History (' + b.history.length + ')'));
      b.history.slice().reverse().forEach((x) => {
        const row = el('div', 'bk-hist-row');
        const head = el('div', 'bk-field'); head.append(el('b', null, x.action_label), el('span', null, x.at + ' · ' + x.by));
        row.append(head);
        x.changes.forEach((ch) => {
          const line = el('div', 'bk-hist-ch');
          line.append(el('span', null, ch.label + ': '));
          if (ch.from !== null) line.append(el('s', null, ch.from), el('span', null, ' → '));
          line.append(el('b', null, ch.to === null ? '(none)' : ch.to));
          row.append(line);
        });
        h.append(row);
      });
      return h;
    }

    function blockCard(b) {
      const c = el('article', 'bk-bcard bk-bcard-block');
      c.dataset.id = b.id;
      const top = el('div', 'bk-bcard-top');
      const t = el('div', 'bk-time'); t.append(el('b', null, span(b)), el('span', null, b.duration_min + ' min'));
      const badges = el('div', 'bk-badges'); badges.append(el('span', 'bk-badge bk-st-blocked', 'Blocked'));
      top.append(t, badges);
      c.append(top, el('h4', 'bk-name', b.notes || 'Blocked time'));
      if (b.staff) c.append(iconLine('person', b.staff.label));
      const acts = el('div', 'bk-acts');
      if (b.can_edit) {
        const e = el('button', 'bk-act', 'Edit block'); e.type = 'button'; e.onclick = () => blockTime(b); acts.append(e);
        const u = el('button', 'bk-act bk-act-cancel', 'Unblock'); u.type = 'button'; u.onclick = () => unblock(b); acts.append(u);
      }
      const foot = el('div', 'bk-foot');
      if (acts.childElementCount) foot.append(acts);
      foot.append(historyBox(b));
      c.append(foot);
      return c;
    }

    function card(b) {
      const c = el('article', 'bk-bcard' + (b.status === 'cancelled' ? ' bk-bcard-off' : '') + (b.clash ? ' bk-bcard-clash' : ''));
      c.dataset.id = b.id;
      const top = el('div', 'bk-bcard-top');
      const t = el('div', 'bk-time'); t.append(el('b', null, span(b)), el('span', null, b.duration_min + ' min'));
      const badges = el('div', 'bk-badges');
      if (b.clash) badges.append(el('span', 'bk-badge bk-badge-clash', 'Outside hours'));
      if (b.source === 'walk_in' || b.source === 'phone') badges.append(el('span', 'bk-badge', b.source_label));
      badges.append(el('span', 'bk-badge bk-st-' + b.status, (b.status === 'confirmed' ? '✓ ' : '') + b.status_label));
      top.append(t, badges);
      c.append(top, el('h4', 'bk-name', b.customer_name));
      if (b.contact_name && b.contact_name !== b.customer_name) c.append(el('div', 'bk-line bk-contact', 'Booked in Messenger by ' + b.contact_name));
      const svc = el('div', 'bk-svc'); svc.style.setProperty('--c', color(b.service.color)); svc.append(el('i', 'bk-dot'), el('span', null, b.service.name));
      c.append(svc);
      if (b.staff) c.append(iconLine('person', b.staff.label));
      if (b.phone) c.append(iconLine('phone', b.phone));
      if (b.notes) c.append(el('p', 'bk-notes', b.notes));
      if (b.cancel_reason) c.append(el('p', 'bk-notes', 'Cancelled: ' + b.cancel_reason));
      if (b.fields.length) {
        const f = el('details', 'bk-fields'); f.open = true;
        f.append(el('summary', null, 'Custom fields'));
        b.fields.forEach((x) => { const r = el('div', 'bk-field'); r.append(el('span', null, x.label), el('b', null, x.value)); f.append(r); });
        c.append(f);
      }
      if (b.psid) {
        const r = b.reminder;
        const rem = el('div', 'bk-rem bk-rem-' + r.status);
        rem.append(el('div', 'bk-rem-src', 'Messenger'));
        const head = el('div', 'bk-rem-head'); head.append(el('b', null, 'Appointment reminder'), el('span', 'bk-rem-st', r.status_label)); rem.append(head);
        if (r.at_label) rem.append(iconLine('clock', r.at_label));
        rem.append(el('div', 'bk-rem-lead', r.lead_label), el('div', 'bk-rem-to', 'To ' + r.to));
        if (r.note) rem.append(el('div', 'bk-rem-note', r.note));
        if (b.actions.includes('reminder')) { const a = el('button', 'bk-link', 'Edit reminder'); a.type = 'button'; a.onclick = () => editReminder(b); rem.append(a); }
        c.append(rem);
      } else if (b.status !== 'cancelled') {
        c.append(el('div', 'bk-rem-none', 'No Messenger reminder (added by staff)'));
      }
      const foot = el('div', 'bk-foot');
      if (b.conversation_url) {
        const a = el('a', 'bk-conv', 'View conversation'); a.href = b.conversation_url; foot.append(a);
      }
      const acts = el('div', 'bk-acts');
      if (b.statuses.length) {
        // The status control: a wrong pick is set back the same way; Cancelled only through Cancel.
        const s = sel('status', b.statuses.map((x) => [x.value, x.label]), b.status);
        s.className = 'bk-status'; s.setAttribute('aria-label', 'Status of ' + b.customer_name);
        s.onchange = () => changeStatus(b, s);
        acts.append(s);
      }
      if (b.can_edit) { const e = el('button', 'bk-act', 'Edit'); e.type = 'button'; e.onclick = () => editBooking(b); acts.append(e); }
      if (b.can_cancel) { const x = el('button', 'bk-act bk-act-cancel', 'Cancel'); x.type = 'button'; x.onclick = () => cancelIt(b); acts.append(x); }
      if (acts.childElementCount) foot.append(acts);
      foot.append(historyBox(b));
      c.append(foot);
      return c;
    }

    async function changeStatus(b, s) {
      const to = s.value;
      s.disabled = true;
      try {
        await api('PATCH', '/bookings/appointments/' + b.id, { action: 'status', status: to, version: b.version });
        toast('Status: ' + (b.statuses.find((x) => x.value === to) || {}).label + '.');
        await refresh();
      } catch (e) { s.value = b.status; toast(e.message); } finally { s.disabled = false; }
    }

    // ---- dialogs ----
    const dlg = $('bk-dlg');
    function dialog(title, build, okLabel, submit, extra) {
      dlg.replaceChildren();
      const f = el('form', 'bk-form');
      f.append(el('h3', null, title));
      const body = el('div', 'bk-form-body'); f.append(body);
      build(body);
      const err = el('p', 'bk-err'); f.append(err);
      const row = el('div', 'bk-form-acts');
      const close = el('button', 'bk-btn-ghost', 'Close'); close.type = 'button'; close.onclick = () => dlg.close();
      row.append(close);
      if (extra) { const x = el('button', 'bk-btn-ghost', extra.label); x.type = 'button'; x.onclick = () => run(extra.run); row.append(x); }
      const ok = el('button', 'bk-btn', okLabel); ok.type = 'submit'; row.append(ok);
      f.append(row);
      async function run(fn) {
        ok.disabled = true; err.textContent = '';
        try { const msg = await fn(f); dlg.close(); toast(msg || 'Saved.'); await refresh(); } catch (e) { err.textContent = e.message; } finally { ok.disabled = false; }
      }
      f.addEventListener('submit', (e) => { e.preventDefault(); run(submit); });
      dlg.append(f);
      dlg.showModal();
    }
    const lbl = (text, input) => { const l = el('label', 'bk-lbl'); l.append(el('span', null, text), input); return l; };
    const inp = (type, name, value, attrs = {}) => { const i = el('input'); i.type = type; i.name = name; if (value !== undefined && value !== null) i.value = value; Object.entries(attrs).forEach(([k, v]) => i.setAttribute(k, v)); return i; };
    const sel = (name, opts, value) => { const s = el('select'); s.name = name; opts.forEach(([v, t]) => { const o = el('option', null, t); o.value = v; s.append(o); }); if (value !== undefined) s.value = String(value); return s; };

    /**
     * A time picker filled from the desk's open times (15-minute starts) of the date, service, staff member and duration.
     * fill() puts in the open times a refusal ("That time was just taken") brought back.
     */
    function times(body, params, current) {
      const s = sel('time', [['', 'Pick a date first']]);
      const note = el('small', 'bk-hint');
      body.append(lbl('Time', s), note);
      function fill(list, day, staffPicked) {
        const keep = /^\d{2}:\d{2}$/.test(s.value) ? s.value : (current || '');
        s.replaceChildren();
        if (!list.length) { const o = el('option', null, 'No open times' + (day ? ' on ' + day : '')); o.value = ''; s.append(o); }
        list.forEach((t) => { const o = el('option', null, t.time + (staffPicked ? '' : (t.staff ? ' · ' + t.staff : ''))); o.value = t.value; s.append(o); });
        if (list.some((t) => t.value === keep)) s.value = keep;
        note.textContent = list.length ? list.length + ' open time' + (list.length === 1 ? '' : 's') : '';
        s.dispatchEvent(new Event('change'));
      }
      async function load() {
        const p = params();
        s.replaceChildren(el('option', null, 'Loading…'));
        try {
          const r = await api('GET', '/bookings/data/open-times?' + qs({ page: st.page, ...p }));
          fill(r.times, r.day, !!p.staff);
        } catch (e) { s.replaceChildren(el('option', null, e.message)); }
      }
      return { load, fill, select: s };
    }

    /** Durations from 15 minutes to 8 hours in 15-minute steps. */
    function durationPick(value) {
      const opts = [];
      for (let m = 15; m <= 480; m += 15) opts.push([m, m < 60 ? m + ' min' : Math.floor(m / 60) + ' h' + (m % 60 ? ' ' + (m % 60) + ' min' : '')]);
      return sel('duration_min', opts, value);
    }
    function endLabel(time, minutes) {
      if (!/^\d{2}:\d{2}$/.test(time || '')) return '';
      const [h, m] = time.split(':').map(Number);
      const t = h * 60 + m + Number(minutes);
      const hh = Math.floor(t / 60) % 24, mm = t % 60;
      return 'Ends at ' + ((hh % 12) || 12) + ':' + String(mm).padStart(2, '0') + ' ' + (hh < 12 ? 'AM' : 'PM') + (t >= 1440 ? ' (next day)' : '');
    }
    /** A refusal with open times (taken or not open) refills the picker before the message shows. */
    function withOptions(picker, date) {
      return (e) => { if (e.data && Array.isArray(e.data.options)) picker.fill(e.data.options, date); throw e; };
    }
    const staffOptions = () => [['', 'Any staff member'], ...st.cal.staff.filter((s) => s.active).map((s) => [s.id, s.label])];
    const fieldsOf = (box, service, values = {}) => {
      box.replaceChildren();
      (service?.fields || []).forEach((f) => box.append(lbl(f.label + (f.required ? ' *' : ''), inp('text', 'cf_' + f.key, values[f.key] ?? '', { maxlength: 500, ...(f.required ? { required: 'required' } : {}) }))));
    };
    const fieldValues = (fd) => { const o = {}; for (const [k, v] of fd.entries()) if (k.startsWith('cf_')) o[k.slice(3)] = v; return o; };

    function addBooking() {
      const services = st.cal.services.filter((s) => s.active);
      if (!services.length) { toast('Add a service in Setup first.'); return; }
      // One key per form: a retry of the same submit never makes a second booking.
      const requestKey = (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2)).replace(/[^A-Za-z0-9_-]/g, '');
      let fieldsBox, svc, staff, date, dur, picker, end;
      dialog('Add booking', (body) => {
        const source = sel('source', [['walk_in', 'Walk-in'], ['phone', 'Phone']]);
        svc = sel('service', services.map((s) => [s.id, s.name + ' · ' + s.duration_min + ' min']));
        staff = sel('staff', staffOptions());
        date = inp('date', 'date', st.date);
        dur = durationPick(services[0].duration_min);
        body.append(lbl('Patient name', inp('text', 'customer_name', '', { maxlength: 120, required: 'required' })), lbl('Source', source),
          lbl('Service', svc), lbl('Staff', staff), lbl('Date', date), lbl('Duration', dur));
        picker = times(body, () => ({ date: date.value, service: svc.value, staff: staff.value, duration_min: dur.value }));
        end = el('p', 'bk-hint bk-end'); body.append(end);
        picker.select.addEventListener('change', () => { end.textContent = endLabel(picker.select.value, dur.value); });
        body.append(lbl('Phone', inp('tel', 'phone', '', { maxlength: 40 })));
        const notes = el('textarea'); notes.name = 'notes'; notes.rows = 2; notes.maxLength = 1000; body.append(lbl('Notes', notes));
        fieldsBox = el('div', 'bk-cf'); body.append(fieldsBox);
        svc.addEventListener('change', () => { dur.value = String(services.find((s) => String(s.id) === svc.value)?.duration_min || 30); fieldsOf(fieldsBox, services.find((s) => String(s.id) === svc.value)); picker.load(); });
        [staff, date, dur].forEach((x) => x.addEventListener('change', picker.load));
        fieldsOf(fieldsBox, services[0]); picker.load();
      }, 'Add booking', async (f) => {
        const fd = new FormData(f);
        if (!fd.get('time')) throw new Error('Pick an open time.');
        await api('POST', '/bookings/appointments', { page: st.page, source: fd.get('source'), service: fd.get('service'), staff: fd.get('staff') || null, date: fd.get('date'),
          time: fd.get('time'), duration_min: Number(fd.get('duration_min')), customer_name: fd.get('customer_name'), phone: fd.get('phone'), notes: fd.get('notes'),
          fields: fieldValues(fd), request_key: requestKey }).catch(withOptions(picker, fd.get('date')));
        st.date = fd.get('date'); st.month = st.date.slice(0, 7);
        return 'Booking added.';
      });
    }

    /**
     * Edit: name, phone, notes, date, time, duration, custom fields; service and staff too unless it came from Messenger.
     * The booking keeps its ID; a time just taken leaves it where it was and shows the open times.
     */
    function editBooking(b) {
      const messenger = b.source === 'messenger';
      const services = st.cal.services;
      const values = Object.fromEntries(b.fields.map((x) => [x.key, x.value]));
      let svc, staff, date, dur, picker, end, fieldsBox;
      dialog('Edit booking', (body) => {
        svc = sel('service', services.map((s) => [s.id, s.name + ' · ' + s.duration_min + ' min']), b.service.id);
        staff = sel('staff', staffOptions(), b.staff ? b.staff.id : '');
        if (messenger) { svc.disabled = true; staff.disabled = true; body.append(el('p', 'bk-hint', 'From Messenger: the service, staff member and contact stay as booked.')); }
        date = inp('date', 'date', b.date);
        dur = durationPick(b.duration_min);
        body.append(lbl('Patient name', inp('text', 'customer_name', b.customer_name, { maxlength: 120, required: 'required' })),
          lbl('Service', svc), lbl('Staff', staff), lbl('Date', date), lbl('Duration', dur));
        picker = times(body, () => ({ date: date.value, service: svc.value, staff: staff.value || (b.staff ? b.staff.id : ''), duration_min: dur.value, booking: b.id }), b.start_value);
        end = el('p', 'bk-hint bk-end'); body.append(end);
        picker.select.addEventListener('change', () => { end.textContent = endLabel(picker.select.value, dur.value); });
        body.append(lbl('Phone', inp('tel', 'phone', b.phone || '', { maxlength: 40 })));
        const notes = el('textarea'); notes.name = 'notes'; notes.rows = 2; notes.maxLength = 1000; notes.value = b.notes || ''; body.append(lbl('Notes', notes));
        fieldsBox = el('div', 'bk-cf'); body.append(fieldsBox);
        svc.addEventListener('change', () => { fieldsOf(fieldsBox, services.find((s) => String(s.id) === svc.value), values); picker.load(); });
        [staff, date, dur].forEach((x) => x.addEventListener('change', picker.load));
        fieldsOf(fieldsBox, services.find((s) => s.id === b.service.id), values); picker.load();
      }, 'Save changes', async (f) => {
        const fd = new FormData(f);
        if (!fd.get('time')) throw new Error('Pick an open time.');
        const body = { action: 'edit', version: b.version, customer_name: fd.get('customer_name'), date: fd.get('date'), time: fd.get('time'),
          duration_min: Number(fd.get('duration_min')), phone: fd.get('phone'), notes: fd.get('notes'), fields: fieldValues(fd) };
        if (!messenger) { body.service = svc.value; body.staff = staff.value || null; }
        await api('PATCH', '/bookings/appointments/' + b.id, body).catch(withOptions(picker, fd.get('date')));
        st.date = fd.get('date'); st.month = st.date.slice(0, 7);
        return 'Booking saved.';
      });
    }

    function cancelIt(b) {
      dialog('Cancel ' + b.customer_name + '’s booking?', (body) => {
        body.append(el('p', 'bk-hint', span(b) + ' · ' + b.service.name + '. The time becomes open again at once; a reminder not yet sent is turned off. The booking stays here as cancelled, with its history.'));
        body.append(lbl('Reason (optional)', inp('text', 'reason', '', { maxlength: 300 })));
      }, 'Cancel booking', async (f) => {
        await api('PATCH', '/bookings/appointments/' + b.id, { action: 'cancel', reason: new FormData(f).get('reason'), version: b.version });
        return 'Booking cancelled.';
      });
    }

    /** Block time (b = null) or Edit block (b = the block): staff member, date, start and end or the whole day, reason. */
    function blockTime(b) {
      const staffList = st.cal.staff.filter((s) => s.active || (b && b.staff && s.id === b.staff.id));
      if (!staffList.length) { toast('Add a staff member in Setup first.'); return; }
      const whole = !!b && b.duration_min >= 1440;
      dialog(b ? 'Edit block' : 'Block time', (body) => {
        const staff = sel('staff', [['', 'Pick a staff member'], ...staffList.map((s) => [s.id, s.label])], b && b.staff ? b.staff.id : '');
        if (b) staff.disabled = true;
        const day = inp('checkbox', 'whole_day', '1'); day.checked = whole;
        const startIn = inp('time', 'start', b && !whole ? b.start_value : '12:00', { step: 900 });
        const endIn = inp('time', 'end', b && !whole ? b.end_value : '13:00', { step: 900 });
        const wl = el('label', 'bk-lbl bk-check'); wl.append(day, el('span', null, 'Whole day'));
        body.append(lbl('Staff', staff), lbl('Date', inp('date', 'date', b ? b.date : st.date)), wl, lbl('Start', startIn), lbl('End', endIn),
          lbl('Reason (optional)', inp('text', 'reason', b ? (b.notes || '') : '', { maxlength: 300, placeholder: 'Lunch, leave…' })));
        const sync = () => { startIn.disabled = day.checked; endIn.disabled = day.checked; };
        day.addEventListener('change', sync); sync();
      }, b ? 'Save block' : 'Block time', async (f) => {
        const fd = new FormData(f);
        const body = { date: fd.get('date'), whole_day: fd.get('whole_day') === '1', start: fd.get('start'), end: fd.get('end'), reason: fd.get('reason') };
        if (b) await api('PATCH', '/bookings/appointments/' + b.id, { action: 'block_edit', version: b.version, ...body });
        else {
          if (!fd.get('staff')) throw new Error('Staff: pick whose time is blocked.');
          await api('POST', '/bookings/blocks', { page: st.page, staff: fd.get('staff'), ...body });
        }
        st.date = fd.get('date'); st.month = st.date.slice(0, 7);
        return b ? 'Block saved.' : 'Time blocked.';
      }, b ? { label: 'Unblock', run: async () => { await api('PATCH', '/bookings/appointments/' + b.id, { action: 'unblock', version: b.version }); return 'Time unblocked.'; } } : undefined);
    }

    function unblock(b) {
      dialog('Unblock this time?', (body) => {
        body.append(el('p', 'bk-hint', span(b) + (b.staff ? ' · ' + b.staff.label : '') + '. The time becomes open again for Messenger and the desk.'));
      }, 'Unblock', async () => {
        await api('PATCH', '/bookings/appointments/' + b.id, { action: 'unblock', version: b.version });
        return 'Time unblocked.';
      });
    }

    function editReminder(b) {
      const r = b.reminder;
      dialog('Edit reminder', (body) => {
        body.append(el('p', 'bk-hint', 'Sent once in Messenger to ' + r.to + ', before the ' + b.time + ' booking. Manila time.'));
        body.append(lbl('Send at', inp('datetime-local', 'at', r.at ? r.at.replace(' ', 'T') : '')));
      }, 'Save reminder', async (f) => {
        const at = String(new FormData(f).get('at') || '');
        if (!at) throw new Error('Pick a date and time.');
        await api('PATCH', '/bookings/appointments/' + b.id, { action: 'reminder', reminder_at: at.replace('T', ' ') });
        return 'Reminder saved.';
      }, { label: 'Turn off', run: async () => { await api('PATCH', '/bookings/appointments/' + b.id, { action: 'reminder', reminder_off: true }); return 'Reminder turned off.'; } });
    }

    // ---- controls ----
    $('bk-prev').onclick = () => { const [y, m] = st.month.split('-').map(Number); const d = new Date(Date.UTC(y, m - 2, 1)); st.month = d.toISOString().slice(0, 7); loadCal().catch((e) => toast(e.message)); };
    $('bk-next').onclick = () => { const [y, m] = st.month.split('-').map(Number); const d = new Date(Date.UTC(y, m, 1)); st.month = d.toISOString().slice(0, 7); loadCal().catch((e) => toast(e.message)); };
    $('bk-today').onclick = () => { st.month = st.today.slice(0, 7); st.date = st.today; refresh(); };
    $('bk-service').onchange = (e) => { st.service = e.target.value; loadCal().catch((x) => toast(x.message)); };
    $('bk-add').onclick = addBooking;
    $('bk-block').onclick = () => blockTime(null);
    $('bk-clash').onclick = () => toast('Bookings marked "Outside hours" no longer fit their staff member’s hours. Edit or cancel them.');
    const pagePick = $('bk-page');
    if (pagePick) pagePick.onchange = (e) => {
      st.page = e.target.value; st.service = '';
      const u = new URL(location.href); u.searchParams.set('page', st.page); history.replaceState(null, '', u);
      const setup = $('bk-setup'); if (setup) setup.href = '/bookings/setup?page=' + encodeURIComponent(st.page);
      refresh();
    };
    // Spec 446: the desk views reuse this state, the 444 card and dialogs (_views_script).
    window.bkDesk = { st, api, el, toast, color, card, blockCard, refresh, addBooking, blockTime };
    refresh();
  })();
  </script>
  @include('bookings._open_booking'){{-- Spec 445: ?booking=ID highlights that card --}}
  @include('bookings._views_script')
  @endif
</x-layout>
