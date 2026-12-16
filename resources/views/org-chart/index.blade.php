<x-layout>
  <x-slot name="title">Org Chart</x-slot>
  <x-slot name="heading">Org Chart — {{ $company }}</x-slot>

  <style>
    .oc-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .oc-head { display:flex; align-items:center; justify-content:space-between; gap:8px; padding:10px 14px; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; }
    .oc-title { font-size:13px; font-weight:600; color:#0f172a; }
    .oc-sub { font-size:12px; color:#64748b; }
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
    .oc-tag { display:inline-flex; align-items:center; gap:4px; font-size:11px; font-weight:600; padding:2px 7px; border-radius:999px; background:#f1f5f9; color:#334155; }
    .oc-tag.team { background:#eef2ff; color:#3730a3; }
    .oc-panel { padding:10px 14px 12px; border-bottom:1px solid #f1f5f9; background:#f8fafc; display:flex; flex-direction:column; gap:8px; font-size:12.5px; }
    .oc-pages { max-height:260px; overflow:auto; border:1px solid #e2e8f0; border-radius:8px; background:#fff; }
    .oc-page { display:flex; align-items:center; gap:8px; padding:5px 10px; border-bottom:1px solid #f1f5f9; }
    .oc-page:last-child { border-bottom:0; }
    .oc-held { font-size:11px; color:#92400e; }
    .oc-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(240px, 1fr)); gap:8px; padding:10px 14px; }
    .oc-line { display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
    @media (max-width: 640px) {
      .oc-row { padding-left:14px !important; }
      .oc-row .oc-box, .oc-row .oc-who { min-width:0; width:100%; }
      .oc-in { width:100%; }
      .oc-depth { display:inline-block; }
    }
  </style>

  @if($unreadable)
    <div class="oc-card"><div class="oc-msg err" data-unreadable>The chart can't be read. Nothing can be changed until it is fixed.</div></div>
  @else
  <div x-data="orgChartUI(@js($chart), @js((object) $people), @js($org), @js($me))" class="w-full flex flex-col gap-4 p-2">

    <template x-if="conflict">
      <div class="oc-card"><div class="oc-msg warn" data-conflict>
        Someone else changed the chart. Reload.
        <button type="button" class="oc-btn ghost" style="margin-left:8px;" @click="location.reload()">Reload</button>
      </div></div>
    </template>

    {{-- Spec 411 amendment 3: the company's "Page access follows the org chart" switch, Owner and CEO only. --}}
    <template x-if="me.top">
      <div class="oc-card" data-page-access>
        <div class="oc-head">
          <div>
            <div class="oc-title">Page access follows the org chart</div>
            <div class="oc-sub">When on, only the chart gives access to pages: the CEO, the Owner and people on the top level see every page, a team member sees their team's pages, a Manager sees the teams under them, and anyone not placed in a team sees no pages. When off, people not in a team see every page.</div>
          </div>
          <label class="oc-line"><input type="checkbox" :checked="org.page_access_by_chart" :disabled="busy" @change="savePageAccess($event.target)"> <span x-text="org.page_access_by_chart ? 'On' : 'Off'"></span></label>
        </div>
        <template x-if="errors.access"><div class="oc-msg err" x-text="errors.access"></div></template>
      </div>
    </template>

    {{-- Spec 389: the levels and the role map, Owner and CEO only. --}}
    <template x-if="me.top">
      <div class="oc-card" data-levels>
        <div class="oc-head">
          <div>
            <div class="oc-title">Levels</div>
            <div class="oc-sub">Highest first. The top level sees every page. Levels between it and the team level are managers: they see the teams under them.</div>
          </div>
          <button type="button" class="oc-btn" :disabled="busy" @click="saveLevels()">Save levels</button>
        </div>
        <template x-if="errors.levels"><div class="oc-msg err" x-text="errors.levels"></div></template>
        <template x-for="(l, i) in levelsForm" :key="'lv' + i">
          <div class="oc-row">
            <span class="oc-sub" style="min-width:18px;" x-text="i + 1"></span>
            <input class="oc-in" style="width:180px;" maxlength="40" x-model="l.name" aria-label="Level name">
            <label class="oc-line oc-sub"><input type="radio" name="team-level" :checked="l.team" @change="levelsForm.forEach((x, j) => x.team = j === i)"> Teams sit on this level</label>
            <button type="button" class="oc-btn ghost" :disabled="i === 0" @click="moveLevel(i, -1)" aria-label="Move up">Up</button>
            <button type="button" class="oc-btn ghost" :disabled="i === levelsForm.length - 1" @click="moveLevel(i, 1)" aria-label="Move down">Down</button>
            <button type="button" class="oc-btn ghost" @click="levelsForm.splice(i, 1)">Remove</button>
          </div>
        </template>
        <div class="oc-row">
          <input class="oc-in" style="width:180px;" maxlength="40" placeholder="New level name" x-model="newLevel">
          <button type="button" class="oc-btn ghost" :disabled="!newLevel.trim()" @click="levelsForm.push({ name: newLevel.trim(), team: false }); newLevel = ''">Add level</button>
        </div>

        <div class="oc-head" style="border-top:1px solid #f1f5f9;">
          <div>
            <div class="oc-title">Roles and levels</div>
            <div class="oc-sub">A role with no level keeps seeing every page. The Owner sits above every level.</div>
          </div>
          <button type="button" class="oc-btn" :disabled="busy" @click="saveRoles()">Save roles</button>
        </div>
        <template x-if="errors.roles"><div class="oc-msg err" x-text="errors.roles"></div></template>
        <div class="oc-grid">
          <template x-for="role in Object.keys(rolesForm)" :key="'r' + role">
            <label class="oc-line"><span style="min-width:130px;" x-text="role"></span>
              <select class="oc-in" x-model="rolesForm[role]">
                <option value="">No level</option>
                <template x-for="l in org.levels" :key="role + l.id"><option :value="l.id" x-text="l.name" :selected="rolesForm[role] === l.id"></option></template>
              </select>
            </label>
          </template>
        </div>
      </div>
    </template>

    <div class="oc-card">
      <div class="oc-head">
        <div class="oc-title">Boxes (<span x-text="chart.boxes.length"></span>)</div>
        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
          <input class="oc-in" x-model="addForm.title" maxlength="80" placeholder="New box title">
          <select class="oc-in" x-model="addForm.parent_id">
            <template x-if="me.boxes"><option value="">Directly under the company</option></template>
            <template x-for="b in ordered().filter(x => me.boxes || x.id === me.box || below(x.id))" :key="'p'+b.id"><option :value="b.id" x-text="'— '.repeat(b.depth) + b.title"></option></template>
          </select>
          <button type="button" class="oc-btn" :disabled="busy" @click="add()">Add box</button>
        </div>
      </div>
      <template x-if="errors.add"><div class="oc-msg err" x-text="errors.add"></div></template>

      <template x-if="chart.boxes.length === 0">
        <div class="oc-msg" style="color:#94a3b8;">No boxes yet. Add the first box above.</div>
      </template>

      <template x-for="b in ordered()" :key="b.id">
        <div>
          <div class="oc-row" :style="'padding-left:' + (14 + b.depth * 24) + 'px' + (focusBox === b.id ? ';background:#eef2ff' : '')" :data-box="b.id" :id="'box-' + b.id">
            <span class="oc-box" x-text="b.title"></span>
            <template x-if="levelOf(b.id)"><span class="oc-tag" x-text="levelName(levelOf(b.id))"></span></template>
            <template x-if="teamOf(b.id)"><span class="oc-tag team" x-text="'Team ' + teamOf(b.id).name + ' · ' + (teamOf(b.id).pages === 'all' ? 'all pages' : teamOf(b.id).pages.length + ' pages')"></span></template>
            <span class="oc-who">
              <template x-if="b.user_id === null"><span class="oc-vacant">vacant</span></template>
              <template x-if="b.user_id !== null && people[b.user_id] === undefined"><span class="oc-left">vacant (left)</span></template>
              <template x-if="b.user_id !== null && people[b.user_id] !== undefined"><span x-text="people[b.user_id]"></span></template>
            </span>

            <template x-if="editable(b.id)">
              <span class="oc-line">
                <input class="oc-in" style="width:150px;" maxlength="80" placeholder="Rename to" x-model="forms[b.id].title">
                <button type="button" class="oc-btn ghost" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { title: forms[b.id].title }, null, b.id)">Rename</button>

                <select class="oc-in" x-model="forms[b.id].parent_id">
                  <template x-if="me.boxes"><option value="">Under the company</option></template>
                  <template x-for="p in ordered().filter(x => me.boxes || x.id === me.box || below(x.id))" :key="b.id+'u'+p.id"><option :value="p.id" x-text="p.title"></option></template>
                </select>
                <button type="button" class="oc-btn ghost" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { parent_id: forms[b.id].parent_id || null }, null, b.id)">Move under</button>

                <template x-if="b.user_id === null || people[b.user_id] === undefined">
                  <span style="display:inline-flex;gap:6px;">
                    <select class="oc-in" x-model="forms[b.id].user_id">
                      <option value="">Choose a person</option>
                      <template x-for="[id, name] in personList()" :key="b.id+'f'+id"><option :value="id" x-text="name"></option></template>
                    </select>
                    <button type="button" class="oc-btn" :disabled="busy || !forms[b.id].user_id" @click="send('PATCH', '/org-chart/boxes/' + b.id, { user_id: parseInt(forms[b.id].user_id, 10) }, null, b.id)">Fill</button>
                  </span>
                </template>
                <template x-if="b.user_id !== null">
                  <span style="display:inline-flex;gap:6px;">
                    <button type="button" class="oc-btn ghost" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { user_id: null }, null, b.id)">Empty</button>
                    <template x-if="people[b.user_id] !== undefined">
                      <span style="display:inline-flex;gap:6px;">
                        <select class="oc-in" x-model="forms[b.id].to">
                          <option value="">Move this person to…</option>
                          <template x-for="t in ordered().filter(x => editable(x.id))" :key="b.id+'t'+t.id"><option :value="t.id" x-text="t.title"></option></template>
                        </select>
                        <button type="button" class="oc-btn ghost" :disabled="busy || !forms[b.id].to" @click="send('POST', '/org-chart/moves', { user_id: b.user_id, box_id: forms[b.id].to }, null, b.id)">Move person</button>
                      </span>
                    </template>
                  </span>
                </template>
                <button type="button" class="oc-btn danger" :disabled="busy" @click="send('DELETE', '/org-chart/boxes/' + b.id, {}, null, b.id)">Remove</button>
              </span>
            </template>

            <template x-if="organizable(b.id)">
              <span class="oc-line">
                <select class="oc-in" x-model="forms[b.id].level" aria-label="Level">
                  <option value="">No level</option>
                  <template x-for="l in levelChoices()" :key="b.id + 'l' + l.id"><option :value="l.id" x-text="l.name" :selected="forms[b.id].level === l.id"></option></template>
                </select>
                <button type="button" class="oc-btn ghost" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { level: forms[b.id].level || null }, null, b.id)">Set level</button>
                <template x-if="!levelOf(b.id) || levelOf(b.id) === org.team_level">
                  <button type="button" class="oc-btn ghost" @click="openTeam(b.id)" x-text="teamOf(b.id) ? 'Edit team' : 'Make a team'"></button>
                </template>
              </span>
            </template>
          </div>

          <template x-if="errors[b.id]"><div class="oc-msg err" x-text="errors[b.id]" :data-error="b.id"></div></template>

          <template x-if="held[b.id]">
            <div class="oc-msg warn" data-move-confirm>
              <div x-text="held[b.id].message"></div>
              <ul style="margin:6px 0 6px 18px;list-style:disc;">
                <template x-for="h in held[b.id].list" :key="b.id + 'h' + h.page"><li x-text="h.page + ' — now in team ' + h.team"></li></template>
              </ul>
              <button type="button" class="oc-btn" :disabled="busy" @click="confirmMove(b.id)">Move them</button>
              <button type="button" class="oc-btn ghost" @click="delete held[b.id]">Cancel</button>
            </div>
          </template>

          <template x-if="teamForms[b.id] && teamForms[b.id].open">
            <div class="oc-panel" :data-team-panel="b.id">
              <div class="oc-line">
                <label class="oc-line">Team name <input class="oc-in" maxlength="80" x-model="teamForms[b.id].name" placeholder="Team name"></label>
                <template x-if="me.top">
                  <label class="oc-line"><input type="checkbox" x-model="teamForms[b.id].all"> All pages (includes pages added later)</label>
                </template>
              </div>
              <template x-if="!teamForms[b.id].all">
                <div style="display:flex;flex-direction:column;gap:6px;">
                  <div class="oc-line">
                    <input class="oc-in" style="width:220px;" placeholder="Search pages" x-model="teamForms[b.id].search" aria-label="Search pages">
                    <span class="oc-sub" x-text="teamForms[b.id].pages.length + ' selected of ' + org.pages.length"></span>
                    <button type="button" class="oc-btn ghost" @click="selectShown(b.id, true)">Select shown</button>
                    <button type="button" class="oc-btn ghost" @click="selectShown(b.id, false)">Clear shown</button>
                  </div>
                  <div class="oc-pages">
                    <template x-for="p in shownPages(b.id)" :key="b.id + 'pg' + p.name">
                      <label class="oc-page">
                        <input type="checkbox" :value="p.name" x-model="teamForms[b.id].pages">
                        <span x-text="p.name"></span>
                        <template x-if="!p.page_ids.length"><span class="oc-sub">no Facebook page id</span></template>
                        <template x-if="p.team_box_id && p.team_box_id !== b.id">
                          <span class="oc-held" x-text="'in team ' + (teamOf(p.team_box_id) ? teamOf(p.team_box_id).name : '?')"></span>
                        </template>
                      </label>
                    </template>
                    <template x-if="shownPages(b.id).length === 0"><div class="oc-page oc-sub">No page matches.</div></template>
                  </div>
                </div>
              </template>
              <div class="oc-line">
                <button type="button" class="oc-btn" :disabled="busy" @click="saveTeam(b.id)">Save team</button>
                <template x-if="teamOf(b.id)">
                  <button type="button" class="oc-btn danger" :disabled="busy" @click="send('PATCH', '/org-chart/boxes/' + b.id, { team: null }, () => { teamForms[b.id].open = false }, b.id)">Remove team</button>
                </template>
                <button type="button" class="oc-btn ghost" @click="teamForms[b.id].open = false">Close</button>
              </div>
            </div>
          </template>
        </div>
      </template>
    </div>
  </div>

  <script>
    function orgChartUI(chart, people, org, me) {
      return {
        chart, people, org, me, busy: false, conflict: false,
        errors: {}, held: {},
        addForm: { title: '', parent_id: '', key: null },
        forms: {}, teamForms: {},
        levelsForm: [], rolesForm: {}, newLevel: '',

        // Spec 391: /org-chart#box-<id> (from the accounts screen) marks that box and scrolls to it.
        focusBox: (location.hash.match(/^#box-([0-9a-f]{12})$/) || [])[1] || null,
        init() { this.syncForms(); this.syncOrgForms(); if (!me.boxes && me.box) this.addForm.parent_id = me.box;
          if (this.focusBox) this.$nextTick(() => document.getElementById('box-' + this.focusBox)?.scrollIntoView({ block: 'center' })); },

        syncForms() {
          for (const b of this.chart.boxes) {
            if (!this.forms[b.id]) this.forms[b.id] = { title: '', parent_id: b.parent_id || '', user_id: '', to: '', level: this.levelOf(b.id) || '' };
            else this.forms[b.id].level = this.levelOf(b.id) || '';
          }
        },

        syncOrgForms() {
          this.levelsForm = this.org.levels.map(l => ({ id: l.id, name: l.name, team: l.id === this.org.team_level }));
          this.rolesForm = Object.fromEntries(Object.entries(this.org.roles).map(([r, l]) => [r, l || '']));
        },

        personList() {
          return Object.entries(this.people).sort((a, b) => a[1].localeCompare(b[1]));
        },

        box(id) { return this.chart.boxes.find(b => b.id === id); },

        // True when the box is strictly below the Manager's own box.
        below(id) {
          if (!this.me.box) return false;
          let at = this.box(id), steps = 0;
          while (at && at.parent_id && steps++ < this.chart.boxes.length) {
            if (at.parent_id === this.me.box) return true;
            at = this.box(at.parent_id);
          }
          return false;
        },
        editable(id) { return this.me.boxes || this.below(id); },
        organizable(id) { return this.me.top || this.below(id); },

        levelOf(id) { const m = this.org.boxes[id]; return m ? m.level : null; },
        teamOf(id) { const m = this.org.boxes[id]; return m ? m.team : null; },
        levelName(id) { const l = this.org.levels.find(x => x.id === id); return l ? l.name : ''; },
        // A Manager gives only levels below their own.
        levelChoices() {
          if (this.me.top) return this.org.levels;
          const own = this.org.levels.findIndex(l => l.id === this.me.level);
          return own < 0 ? [] : this.org.levels.filter((l, i) => i > own);
        },

        // Depth-first, children in the order stored.
        ordered() {
          const kids = {}, out = [];
          for (const b of this.chart.boxes) (kids[b.parent_id || ''] ||= []).push(b);
          const walk = (pid, depth) => { for (const b of (kids[pid] || [])) { out.push({ ...b, depth }); walk(b.id, depth + 1); } };
          walk('', 0);
          return out;
        },

        moveLevel(i, step) {
          const j = i + step, l = this.levelsForm;
          [l[i], l[j]] = [l[j], l[i]];
        },

        openTeam(id) {
          const t = this.teamOf(id);
          this.teamForms[id] = { open: true, name: t ? t.name : (this.box(id)?.title || ''), all: !!t && t.pages === 'all',
            pages: t && t.pages !== 'all' ? [...t.pages] : [], search: '' };
        },
        shownPages(id) {
          const q = (this.teamForms[id].search || '').trim().toLowerCase();
          return this.org.pages.filter(p => !q || p.name.toLowerCase().includes(q));
        },
        selectShown(id, on) {
          const f = this.teamForms[id], shown = this.shownPages(id).map(p => p.name);
          f.pages = on ? [...new Set([...f.pages, ...shown])] : f.pages.filter(n => !shown.includes(n));
        },
        saveTeam(id) {
          const f = this.teamForms[id];
          this.send('PATCH', '/org-chart/boxes/' + id, { team: { name: f.name, pages: f.all ? 'all' : f.pages } }, () => { f.open = false; }, id);
        },
        confirmMove(id) {
          const h = this.held[id];
          delete this.held[id];
          this.send(h.method, h.url, { ...h.body, confirm_move: true }, h.done, id);
        },

        saveLevels() {
          this.send('PUT', '/org-chart/levels', { levels: this.levelsForm.map(l => (l.id ? { id: l.id, name: l.name, team: l.team } : { name: l.name, team: l.team })) }, null, 'levels');
        },
        saveRoles() {
          this.send('PUT', '/org-chart/roles', { roles: Object.fromEntries(Object.entries(this.rolesForm).map(([r, l]) => [r, l || null])) }, null, 'roles');
        },

        // Spec 411 amendment 3: the switch is a company setting, not part of the chart (no version).
        async savePageAccess(box) {
          this.busy = true; delete this.errors.access;
          try {
            const r = await fetch('/org-chart/page-access', {
              method: 'PUT',
              headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
              body: JSON.stringify({ on: box.checked }),
            });
            const j = await r.json().catch(() => ({}));
            if (!r.ok) { box.checked = this.org.page_access_by_chart; this.errors.access = j.message || ('The change was not saved (HTTP ' + r.status + ').'); return; }
            this.org.page_access_by_chart = j.page_access_by_chart;
          } catch (e) {
            box.checked = this.org.page_access_by_chart;
            this.errors.access = 'The change was not saved. Check the connection and try again.';
          } finally {
            this.busy = false;
          }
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
          }, 'add');
        },

        // `where` names the place the error is shown: a box id, 'add', 'levels' or 'roles'.
        async send(method, url, body, done, where) {
          where = where || 'add';
          this.busy = true; delete this.errors[where];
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
            if (r.status === 422 && j.error === 'pages_held') {
              // Pages of another team: say which, and move them only when confirmed.
              this.held[where] = { message: j.message, list: j.held || [], method, url, body, done };
              return;
            }
            if (!r.ok) { this.errors[where] = j.message || ('The change was not saved (HTTP ' + r.status + ').'); return; }
            this.chart = j.chart;
            if (j.org) { this.org = j.org; this.syncOrgForms(); }
            this.syncForms();
            if (done) done();
          } catch (e) {
            this.errors[where] = 'The change was not saved. Check the connection and try again.';
          } finally {
            this.busy = false;
          }
        },
      };
    }
  </script>
  @endif
</x-layout>
