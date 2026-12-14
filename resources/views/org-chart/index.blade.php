<x-layout>
  <x-slot name="title">Org Chart</x-slot>
  <x-slot name="heading">Org Chart — {{ $company }}</x-slot>

  <style>
    .oc-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .oc-head { display:flex; align-items:center; justify-content:space-between; gap:8px; padding:10px 14px; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; }
    .oc-title { font-size:13px; font-weight:600; color:#0f172a; }
    .oc-btn { display:inline-flex; align-items:center; gap:4px; background:#4f46e5; color:#fff; font-weight:600; font-size:12px; padding:5px 10px; border-radius:6px; border:0; cursor:pointer; }
    .oc-btn:disabled { opacity:.5; cursor:default; }
    .oc-btn.ghost { background:transparent; color:#475569; border:1px solid #e2e8f0; }
    .oc-btn.danger { background:#dc2626; }
    .oc-in { padding:5px 8px; border:1.5px solid #cbd5e1; border-radius:6px; font-size:12.5px; }
    .oc-row { display:flex; align-items:center; gap:8px; padding:7px 14px; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; font-size:12.5px; }
    .oc-box { font-weight:600; color:#0f172a; min-width:160px; }
    .oc-who { color:#475569; min-width:140px; }
    .oc-left { color:#b45309; font-style:italic; }
    .oc-vacant { color:#94a3b8; font-style:italic; }
    .oc-msg { padding:9px 14px; font-size:12.5px; }
    .oc-msg.err { background:#fef2f2; color:#991b1b; }
    .oc-msg.warn { background:#fffbeb; color:#92400e; }
  </style>

  @if($unreadable)
    <div class="oc-card"><div class="oc-msg err" data-unreadable>The chart can't be read. Nothing can be changed until it is fixed.</div></div>
  @else
  <div x-data="orgChartUI(@js($chart), @js((object) $people))" class="w-full flex flex-col gap-4 p-2">
    <div class="oc-card">
      <div class="oc-head">
        <div class="oc-title">Boxes (<span x-text="chart.boxes.length"></span>)</div>
        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
          <input class="oc-in" x-model="addForm.title" maxlength="80" placeholder="New box title">
          <select class="oc-in" x-model="addForm.parent_id">
            <option value="">Directly under the company</option>
            <template x-for="b in ordered()" :key="'p'+b.id"><option :value="b.id" x-text="'— '.repeat(b.depth) + b.title"></option></template>
          </select>
          <button type="button" class="oc-btn" :disabled="busy" @click="add()">Add box</button>
        </div>
      </div>

      <template x-if="conflict">
        <div class="oc-msg warn" data-conflict>
          Someone else changed the chart. Reload.
          <button type="button" class="oc-btn ghost" style="margin-left:8px;" @click="location.reload()">Reload</button>
        </div>
      </template>
      <template x-if="error"><div class="oc-msg err" x-text="error"></div></template>

      <template x-if="chart.boxes.length === 0">
        <div class="oc-msg" style="color:#94a3b8;">No boxes yet. Add the first box above.</div>
      </template>

      <template x-for="b in ordered()" :key="b.id">
        <div class="oc-row" :style="'padding-left:' + (14 + b.depth * 24) + 'px'">
          <span class="oc-box" x-text="b.title"></span>
          <span class="oc-who">
            <template x-if="b.user_id === null"><span class="oc-vacant">vacant</span></template>
            <template x-if="b.user_id !== null && people[b.user_id] === undefined"><span class="oc-left">vacant (left)</span></template>
            <template x-if="b.user_id !== null && people[b.user_id] !== undefined"><span x-text="people[b.user_id]"></span></template>
          </span>

          <input class="oc-in" style="width:150px;" maxlength="80" placeholder="Rename to" x-model="forms[b.id].title">
          <button type="button" class="oc-btn ghost" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { title: forms[b.id].title })">Rename</button>

          <select class="oc-in" x-model="forms[b.id].parent_id">
            <option value="">Under the company</option>
            <template x-for="p in ordered()" :key="b.id+'u'+p.id"><option :value="p.id" x-text="p.title"></option></template>
          </select>
          <button type="button" class="oc-btn ghost" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { parent_id: forms[b.id].parent_id || null })">Move under</button>

          <template x-if="b.user_id === null || people[b.user_id] === undefined">
            <span style="display:inline-flex;gap:6px;">
              <select class="oc-in" x-model="forms[b.id].user_id">
                <option value="">Choose a person</option>
                <template x-for="[id, name] in personList()" :key="b.id+'f'+id"><option :value="id" x-text="name"></option></template>
              </select>
              <button type="button" class="oc-btn" :disabled="busy || !forms[b.id].user_id" @click="send('PATCH', '/org-chart/boxes/' + b.id, { user_id: parseInt(forms[b.id].user_id, 10) })">Fill</button>
            </span>
          </template>
          <template x-if="b.user_id !== null">
            <span style="display:inline-flex;gap:6px;">
              <button type="button" class="oc-btn ghost" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { user_id: null })">Empty</button>
              <template x-if="people[b.user_id] !== undefined">
                <span style="display:inline-flex;gap:6px;">
                  <select class="oc-in" x-model="forms[b.id].to">
                    <option value="">Move this person to…</option>
                    <template x-for="t in ordered()" :key="b.id+'t'+t.id"><option :value="t.id" x-text="t.title"></option></template>
                  </select>
                  <button type="button" class="oc-btn ghost" :disabled="busy || !forms[b.id].to" @click="send('POST', '/org-chart/moves', { user_id: b.user_id, box_id: forms[b.id].to })">Move person</button>
                </span>
              </template>
            </span>
          </template>
          <button type="button" class="oc-btn danger" :disabled="busy" @click="send('DELETE', '/org-chart/boxes/' + b.id, {})">Remove</button>
        </div>
      </template>
    </div>
  </div>

  <script>
    function orgChartUI(chart, people) {
      return {
        chart, people, busy: false, error: null, conflict: false,
        addForm: { title: '', parent_id: '', key: null },
        forms: {},

        init() { this.syncForms(); },

        syncForms() {
          for (const b of this.chart.boxes) {
            if (!this.forms[b.id]) this.forms[b.id] = { title: '', parent_id: b.parent_id || '', user_id: '', to: '' };
          }
        },

        personList() {
          return Object.entries(this.people).sort((a, b) => a[1].localeCompare(b[1]));
        },

        // Depth-first, children in the order stored.
        ordered() {
          const kids = {}, out = [];
          for (const b of this.chart.boxes) (kids[b.parent_id || ''] ||= []).push(b);
          const walk = (pid, depth) => { for (const b of (kids[pid] || [])) { out.push({ ...b, depth }); walk(b.id, depth + 1); } };
          walk('', 0);
          return out;
        },

        newKey() {
          const a = new Uint8Array(16); crypto.getRandomValues(a);
          return Array.from(a, x => x.toString(16).padStart(2, '0')).join('');
        },

        add() {
          // The same key until a save succeeds, so a double click makes one box.
          this.addForm.key ||= this.newKey();
          this.send('POST', '/org-chart/boxes', { title: this.addForm.title, parent_id: this.addForm.parent_id || null, add_key: this.addForm.key }, () => {
            this.addForm.title = ''; this.addForm.key = null;
          });
        },

        async send(method, url, body, done) {
          this.busy = true; this.error = null;
          try {
            const r = await fetch(url, {
              method,
              headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
              body: JSON.stringify({ ...body, version: this.chart.version }),
            });
            const j = await r.json().catch(() => ({}));
            if (r.status === 409) {
              // Stale: keep everything typed on screen; the person reloads when ready.
              this.conflict = true;
              return;
            }
            if (!r.ok) { this.error = j.message || ('The change was not saved (HTTP ' + r.status + ').'); return; }
            this.chart = j.chart;
            this.syncForms();
            if (done) done();
          } catch (e) {
            this.error = 'The change was not saved. Check the connection and try again.';
          } finally {
            this.busy = false;
          }
        },
      };
    }
  </script>
  @endif
</x-layout>
