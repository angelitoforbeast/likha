<x-layout>
  <x-slot name="heading">Assign Roles</x-slot>

  {{-- Spec 419 amendment 3: changes are collected on the page and saved together with one Save; the history below. --}}
  <div class="p-4 space-y-4" id="assign-roles" data-save-url="{{ url('/assign-roles/save') }}">
    <div class="flex flex-wrap items-center gap-2">
      <p class="text-sm text-gray-600 grow min-w-[12rem]">
        @if($isTop)
          Pick a role for each person, then press Save.
        @else
          People under your box in the org chart. You can give {{ $department ?? 'your department' }} roles ranked below yours.
        @endif
      </p>
      <button type="button" id="history-toggle" class="border border-gray-300 bg-white text-gray-700 px-3 py-1.5 rounded text-sm" aria-expanded="false" aria-controls="role-history">History</button>
      <button type="button" id="discard-changes" class="hidden border border-gray-300 bg-white text-gray-700 px-3 py-1.5 rounded text-sm">Undo changes</button>
      <button type="button" id="save-roles" class="hidden bg-blue-600 text-white px-4 py-1.5 rounded text-sm font-semibold disabled:opacity-60" disabled>Save</button>
    </div>

    <div id="save-message" class="hidden rounded border px-3 py-2 text-sm" role="status"></div>

    <div class="overflow-x-auto">
      <table class="table-auto w-full border text-sm">
        <thead>
          <tr class="bg-gray-100">
            <th class="border px-3 py-2 hidden sm:table-cell">User ID</th>
            <th class="border px-3 py-2">Name</th>
            <th class="border px-3 py-2 hidden md:table-cell">Email</th>
            <th class="border px-3 py-2">Role</th>
          </tr>
        </thead>
        <tbody>
          @forelse ($users as $user)
            @php
              $profile = $user->employeeProfile;
              $role = $profile?->role ?? '';
              $canEdit = $editable === null || in_array((int) $user->id, $editable, true);
              $options = collect($roles);
            @endphp
            <tr data-row="{{ $user->id }}">
              <td class="border px-3 py-2 text-center hidden sm:table-cell">{{ $user->id }}</td>
              <td class="border px-3 py-2 text-center">{{ $profile?->name ?: $user->name }}<div class="md:hidden text-xs text-gray-500 break-all">{{ $user->email }}</div></td>
              <td class="border px-3 py-2 text-center break-all hidden md:table-cell">{{ $user->email }}</td>
              <td class="border px-3 py-2 text-center">
                @if(\App\Support\AccountRoles::isOwner($role) && !($viewerIsOwner ?? false))
                  {{-- Spec 385: only the Owner changes the Owner's role. --}}
                  <span title="Only the Owner changes the Owner's role">{{ \App\Support\AccountRoles::OWNER }}</span>
                @elseif(!$canEdit)
                  {{-- Spec 419 amendment 3: a role at or above the viewer's own rank, or of another department. --}}
                  <span title="Only someone ranked above this role can change it">{{ $role !== '' ? $role : 'No role' }}</span>
                @else
                  <select class="border px-2 py-1 rounded role-select max-w-full" data-user-id="{{ $user->id }}" data-original="{{ $role }}" aria-label="Role of {{ $profile?->name ?: $user->name }}">
                    <option value="">Select a role</option>
                    @if($role !== '' && !$options->contains($role))
                      <option value="{{ $role }}" selected>{{ $role }}</option>
                    @endif
                    @foreach ($options as $r)
                      <option value="{{ $r }}" {{ $r === $role ? 'selected' : '' }}>{{ $r }}</option>
                    @endforeach
                  </select>
                  <span class="changed-badge hidden ml-1 text-xs font-semibold text-amber-700">Changed</span>
                  <div class="row-error hidden text-xs text-red-700 mt-1"></div>
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="4" class="border px-3 py-6 text-center text-gray-500">No one is under your box in the org chart yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>

    <section id="role-history" class="hidden border rounded bg-white" aria-label="History">
      <div class="flex items-center justify-between border-b px-3 py-2">
        <h2 class="font-semibold">History</h2>
        <span class="text-xs text-gray-500">{{ $isTop ? 'Every role change' : 'Role changes of people under your box' }}</span>
      </div>
      @if(empty($history))
        <p class="px-3 py-4 text-sm text-gray-500">No changes yet.</p>
      @else
        <ol class="divide-y">
          @foreach ($history as $h)
            @php
              $at = $h['at'] ? \Illuminate\Support\Carbon::parse($h['at'])->timezone(config('app.timezone'))->format('M j, Y g:i A') : '';
            @endphp
            <li class="px-3 py-2 text-sm">
              <div><span class="font-semibold">{{ $h['label'] }}</span> <span>{{ $h['subject'] }}</span></div>
              <div>{{ ($h['before'] ?? null) === null ? 'No role' : $h['before'] }} -&gt; {{ ($h['after'] ?? null) === null ? 'No role' : $h['after'] }}</div>
              <div class="text-xs text-gray-500">{{ $h['actor'] ?? 'Someone' }} · {{ $at }}</div>
            </li>
          @endforeach
        </ol>
      @endif
    </section>
  </div>

  <script>
    (function () {
      const root = document.getElementById('assign-roles');
      const selects = Array.from(document.querySelectorAll('.role-select'));
      const saveBtn = document.getElementById('save-roles');
      const undoBtn = document.getElementById('discard-changes');
      const message = document.getElementById('save-message');
      const LEAVE = 'You changed roles and did not save. Leave without saving?';
      let saving = false;

      const changed = () => selects.filter(s => s.value !== (s.dataset.original || ''));

      function showMessage(text, ok) {
        message.textContent = text;
        message.className = 'rounded border px-3 py-2 text-sm ' + (ok ? 'border-green-300 bg-green-50 text-green-800' : 'border-red-300 bg-red-50 text-red-800');
      }

      function refresh() {
        const n = changed().length;
        selects.forEach(s => {
          const row = s.closest('tr');
          const on = s.value !== (s.dataset.original || '');
          row.classList.toggle('bg-amber-50', on);
          row.querySelector('.changed-badge')?.classList.toggle('hidden', !on);
        });
        saveBtn.textContent = n > 0 ? 'Save (' + n + ')' : 'Save';
        saveBtn.classList.toggle('hidden', n === 0);
        saveBtn.disabled = n === 0 || saving;
        undoBtn.classList.toggle('hidden', n === 0);
      }

      selects.forEach(s => s.addEventListener('change', () => {
        const err = s.closest('td').querySelector('.row-error');
        if (err) { err.textContent = ''; err.classList.add('hidden'); }
        refresh();
      }));

      undoBtn.addEventListener('click', () => {
        selects.forEach(s => { s.value = s.dataset.original || ''; });
        selects.forEach(s => { const e = s.closest('td').querySelector('.row-error'); if (e) e.classList.add('hidden'); });
        message.classList.add('hidden');
        refresh();
      });

      saveBtn.addEventListener('click', async () => {
        const rows = changed();
        if (rows.length === 0) return;
        const empty = rows.filter(s => s.value === '');
        if (empty.length) { showMessage('Pick a role for every changed row.', false); return; }
        saving = true;
        refresh();
        try {
          const res = await fetch(root.dataset.saveUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
            body: JSON.stringify({ changes: rows.map(s => ({ user_id: Number(s.dataset.userId), role_name: s.value })) }),
          });
          const data = await res.json().catch(() => ({}));
          if (res.ok && data.success) {
            rows.forEach(s => { s.dataset.original = s.value; });
            showMessage('Saved ' + rows.length + (rows.length === 1 ? ' change.' : ' changes.'), true);
            saving = false;
            refresh();
            setTimeout(() => location.reload(), 600);
            return;
          }
          (data.refusals || []).forEach(r => {
            const s = selects.find(x => Number(x.dataset.userId) === Number(r.user_id));
            const e = s && s.closest('td').querySelector('.row-error');
            if (e) { e.textContent = r.error; e.classList.remove('hidden'); }
          });
          const list = (data.refusals || []).map(r => r.name + ': ' + r.error).join(' ');
          showMessage((data.error || 'Could not save.') + (list ? ' ' + list : ''), false);
        } catch (e) {
          showMessage('Something went wrong. Nothing was saved.', false);
        }
        saving = false;
        refresh();
      });

      document.getElementById('history-toggle').addEventListener('click', (e) => {
        const panel = document.getElementById('role-history');
        const open = panel.classList.toggle('hidden') === false;
        e.currentTarget.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });

      // Leaving with unsaved changes asks first: the browser's own prompt, and in-page links.
      window.addEventListener('beforeunload', (e) => {
        if (!saving && changed().length > 0) { e.preventDefault(); e.returnValue = LEAVE; return LEAVE; }
      });
      document.addEventListener('click', (e) => {
        const a = e.target.closest && e.target.closest('a[href]');
        if (!a || changed().length === 0 || a.target === '_blank' || a.getAttribute('href').startsWith('#')) return;
        if (!window.confirm(LEAVE)) { e.preventDefault(); e.stopPropagation(); return; }
        selects.forEach(s => { s.dataset.original = s.value; }); // no second prompt from beforeunload
      }, true);

      refresh();
      if (location.hash === '#history') document.getElementById('history-toggle').click();
    })();
  </script>
</x-layout>
