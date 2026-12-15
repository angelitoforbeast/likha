<x-layout>
  <x-slot name="title">Users</x-slot>
  <x-slot name="heading">👥 Users</x-slot>

  <style>
    .u-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .u-card-header { display:flex; align-items:center; justify-content:space-between; padding:10px 14px; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; gap:8px; }
    .u-title { font-size:13px; font-weight:600; color:#0f172a; }
    .u-btn { display:inline-flex; align-items:center; gap:5px; background:#4f46e5; color:#fff; font-weight:600; font-size:12px; padding:6px 11px; border-radius:6px; cursor:pointer; border:0; }
    .u-btn:hover { background:#4338ca; }
    .u-btn-ghost { display:inline-flex; align-items:center; gap:4px; background:transparent; color:#64748b; font-size:12px; padding:5px 10px; border-radius:6px; text-decoration:none; }
    .u-btn-ghost:hover { background:#f1f5f9; color:#0f172a; }

    .u-table { width:100%; border-collapse:separate; border-spacing:0; font-size:12.5px; }
    .u-table thead th {
      position:sticky; top:0; z-index:1; background:#f8fafc; color:#475569;
      font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em;
      padding:9px 10px; text-align:left; border-bottom:2px solid #e2e8f0;
    }
    .u-table tbody td { padding:9px 10px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
    .u-table tbody tr:hover td { background:#f8fafc; }

    .pill { display:inline-flex; align-items:center; gap:4px; padding:2px 8px; border-radius:999px; font-size:10.5px; font-weight:600; }
    .pill.role-ceo        { background:#fee2e2; color:#991b1b; }
    .pill.role-moic       { background:#dbeafe; color:#1e40af; }
    .pill.role-marketing  { background:#fef3c7; color:#92400e; }
    .pill.role-encoder    { background:#d1fae5; color:#065f46; }
    .pill.role-default    { background:#f1f5f9; color:#475569; }

    .pw-cell { font-family:ui-monospace,monospace; font-size:12px; color:#0f172a; }
    .pw-empty { color:#94a3b8; font-style:italic; }

    .modal-backdrop { position:fixed; inset:0; background:rgba(15,23,42,0.5); z-index:50;
                      display:flex; align-items:center; justify-content:center; padding:1rem; }
    .modal-card { background:#fff; border-radius:10px; box-shadow:0 10px 25px rgba(0,0,0,0.2);
                  max-width:440px; width:100%; }
    .modal-section { padding:16px 20px; }
    .modal-section label { display:block; font-size:10.5px; color:#64748b; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; margin-bottom:6px; }
    .modal-section input { width:100%; padding:8px 11px; border:1.5px solid #cbd5e1; border-radius:6px; font-size:13px; font-family:ui-monospace,monospace; }
    .modal-section input:focus { outline:none; border-color:#4f46e5; box-shadow:0 0 0 3px rgba(99,102,241,0.15); }
    .g-pill { display:inline-block; padding:1px 7px; border-radius:999px; font-size:10.5px; font-weight:600; margin-right:4px; }
    .g-linked { background:#dcfce7; color:#166534; } .g-pending { background:#fef3c7; color:#92400e; } .g-none { background:#f1f5f9; color:#64748b; }
    .u-edit { background:transparent; border:1px solid #cbd5e1; color:#334155; font-size:11px; padding:2px 8px; border-radius:6px; cursor:pointer; margin-top:4px; }
    .u-edit:hover { background:#f1f5f9; }
    .modal-section select { width:100%; padding:8px 11px; border:1.5px solid #cbd5e1; border-radius:6px; font-size:13px; }
    .modal-footer { display:flex; justify-content:flex-end; gap:8px; padding:12px 20px; border-top:1px solid #f1f5f9; background:#f8fafc; border-radius:0 0 10px 10px; }
  </style>

  <div x-data="ownerUsersUI()" x-init="init()" class="w-full flex flex-col gap-4 p-2">

    <div class="u-card">
      <div class="u-card-header">
        <div class="u-title">
          👥 Users ({{ count($users) }} total)
          <span style="font-weight:400;color:#94a3b8;margin-left:6px;">— your company's accounts: edit name, email, role and Gmail; reset a password</span>
        </div>
        <div style="display:flex;align-items:center;gap:6px;">
          {{-- Spec 298: dito na gumagawa ng account (CEO at Marketing - OIC). --}}
          <a href="{{ route('accounts.create') }}" class="u-btn" style="text-decoration:none;" data-new-account>＋ New account</a>
          @if(!empty($showIntegrations))
            {{-- Amendment 391-1: the company's Facebook Pages and their bot connection (Owner and CEO). --}}
            <a href="{{ route('owner.integrations') }}" class="u-btn-ghost" data-integrations-link>Integrations</a>
          @endif
          <a href="/owner/private" class="u-btn-ghost">← Back to Page Summary</a>
        </div>
      </div>

      <div style="overflow-x:auto;">
        <table class="u-table">
          <thead>
            <tr>
              <th style="min-width:200px;">Name</th>
              <th style="min-width:160px;">Role</th>
              <th style="min-width:220px;">Email</th>
              <th style="min-width:170px;">Gmail</th>
              <th style="min-width:110px;">Company</th>
              <th style="min-width:170px;">Org</th>
              <th style="min-width:160px;">Password</th>
              <th style="min-width:160px;">Date Created</th>
              <th style="min-width:180px;">Created by</th>
              @if(!empty($showCompany))
                {{-- Spec 368d: the owner sees each user's company once the server has more than one. --}}
                <th style="min-width:140px;">Company</th>
              @endif
            </tr>
          </thead>
          <tbody>
            @forelse($users as $u)
              @php
                $role = trim((string)($u->role ?? ''));
                $roleClass = match(true) {
                    \App\Support\AccountRoles::isCeoOrOwner($role)              => 'role-ceo',
                    preg_match('/oic/iu', $role) === 1                         => 'role-moic',
                    preg_match('/marketing/iu', $role) === 1                   => 'role-marketing',
                    preg_match('/encoder|checker/iu', $role) === 1             => 'role-encoder',
                    default                                                   => 'role-default',
                };
              @endphp
              <tr>
                <td>
                  <div style="font-weight:600;color:#0f172a;">
                    {{ $u->employee_name ?? '—' }}
                  </div>
                  @if(!empty($u->employment_type) || !empty($u->employment_status))
                    <div style="font-size:10.5px;color:#94a3b8;margin-top:2px;">
                      {{ $u->employment_type }}{{ !empty($u->employment_status) ? ' · '.$u->employment_status : '' }}
                    </div>
                  @endif
                  @if(!empty($u->can_edit))
                    {{-- Spec 391: name, email, role and Gmail, with the rules of the identity API. --}}
                    <button type="button" class="u-edit" data-edit="{{ $u->id }}"
                            @click="openPerson(@js(['id' => $u->id, 'name' => $u->employee_name ?? '', 'email' => $u->email, 'role' => \App\Support\AccountRoles::canonical($u->role) ?? $u->role, 'roles' => $u->roles, 'gmail' => $u->gmail]))">✎ Edit</button>
                  @endif
                </td>
                <td>
                  <span class="pill {{ $roleClass }}">{{ $role !== '' ? $role : '—' }}</span>
                </td>
                <td style="font-family:ui-monospace,monospace;font-size:12px;color:#475569;">
                  {{ $u->email }}
                </td>
                <td data-gmail="{{ $u->gmail['state'] }}" style="font-size:12px;color:#475569;">
                  @if($u->gmail['state'] === 'linked')
                    <span class="g-pill g-linked">Linked</span>{{ $u->gmail['address'] ?? '' }}
                  @elseif($u->gmail['state'] === 'pending')
                    <span class="g-pill g-pending" title="Links at this person's first Google sign-in with it">Waiting</span>{{ $u->gmail['address'] }}
                  @else
                    <span class="g-pill g-none">Not set</span>
                  @endif
                </td>
                {{-- Spec 391: read-only. A person's company is set when the account is made; it is not moved here. --}}
                <td style="font-size:12px;color:#475569;" data-company="{{ $u->company }}">{{ \App\Support\Company::name($u->company) }}</td>
                <td style="font-size:12px;color:#475569;" data-org>
                  @if($u->org)
                    <div>{{ $u->org['level'] ?? 'No level' }}{{ $u->org['team'] ? ' · Team '.$u->org['team'] : '' }}</div>
                    <a href="/org-chart#box-{{ $u->org['box'] }}" style="font-size:11px;color:#4f46e5;" data-org-link>{{ $u->org['title'] }} ↗</a>
                  @elseif(!empty($orgChartOn))
                    <a href="/org-chart" style="font-size:11px;color:#94a3b8;">Not in the chart ↗</a>
                  @else
                    <span style="color:#cbd5e1;">—</span>
                  @endif
                </td>
                <td>
                  {{-- No one sees a password here, the CEO included; only a reset. --}}
                  @if($u->can_reset)
                    <button type="button" class="u-btn" style="padding:3px 8px;font-size:11px;background:#0ea5e9;" data-reset="{{ $u->id }}"
                            @click="openEdit({{ $u->id }}, @js($u->email), @js($u->employee_name ?? $u->email))">
                      ✎ Reset password
                    </button>
                    <span class="pw-empty" id="pw-{{ $u->id }}"></span>
                  @else
                    <span class="pw-empty">{{ \App\Support\AccountRoles::isOwner($u->role) ? '— only the Owner resets this account —' : '— only a CEO resets this account —' }}</span>
                  @endif
                </td>
                <td style="font-family:ui-monospace,monospace;font-size:11.5px;color:#64748b;">
                  {{ $u->created_at ? \Carbon\Carbon::parse($u->created_at)->format('Y-m-d H:i') : '—' }}
                </td>
                {{-- Sino ang gumawa sa /accounts/create (spec 298); "—" sa mga account na nauna roon. --}}
                <td style="font-size:12px;color:#475569;" data-created-by>
                  {{ ($u->created_by_name ?? null) ?: (($u->created_by_email ?? null) ?: '—') }}
                </td>
                @if(!empty($showCompany))
                  <td style="font-size:12px;color:#475569;" data-user-company="{{ $u->company }}">{{ \App\Support\Company::name($u->company) }}</td>
                @endif
              </tr>
            @empty
              <tr>
                <td colspan="9" style="text-align:center;padding:30px;color:#94a3b8;">No users found.</td>
              </tr>
            @endforelse
          </tbody>
        </table>
      </div>

      <div style="padding:9px 14px;font-size:10.5px;color:#94a3b8;border-top:1px solid #f1f5f9;">
        Passwords are never shown. A reset sets a new password and signs the person out everywhere.
        Company is read-only: it is set when the account is made, and an account is not moved to another company here.
        A Gmail you set waits until that person signs in with Google using it once.
      </div>
    </div>

    {{-- Spec 391: edit a person --}}
    <template x-if="person.open">
      <div class="modal-backdrop" @click.self="person.open = false">
        <div class="modal-card" data-person-modal>
          <div class="modal-section" style="border-bottom:1px solid #e2e8f0;">
            <div style="font-size:10.5px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;">Edit account</div>
            <div style="font-size:15px;font-weight:700;color:#0f172a;margin-top:4px;" x-text="person.name || person.email"></div>
          </div>
          <div class="modal-section" style="display:flex;flex-direction:column;gap:10px;">
            <div><label>Name</label><input type="text" x-model="person.name" maxlength="255" style="font-family:inherit;"></div>
            <div><label>Email (password sign-in)</label><input type="email" x-model="person.email" maxlength="255"></div>
            <div><label>Role</label>
              <select x-model="person.role">
                <template x-for="r in person.roles" :key="r"><option :value="r" x-text="r" :selected="r === person.role"></option></template>
              </select>
            </div>
            <div><label>Gmail (Google sign-in)</label>
              <input type="email" x-model="person.gmail" maxlength="255" placeholder="name@gmail.com — empty to clear">
              <div style="font-size:10.5px;color:#94a3b8;margin-top:6px;">
                Now: <span x-text="person.gmailNow"></span>. A new Gmail waits until this person signs in with Google using it.
                Leave it as it is to keep it; empty it to remove the Gmail and its link.
              </div>
            </div>
          </div>
          <template x-if="person.error">
            <div class="modal-section" style="background:#fef2f2;color:#991b1b;font-size:12px;" x-text="person.error" data-person-error></div>
          </template>
          <div class="modal-footer">
            <button type="button" class="u-btn-ghost" @click="person.open = false">Cancel</button>
            <button type="button" class="u-btn" :disabled="person.saving" @click="savePerson()">
              <span x-text="person.saving ? 'Saving…' : 'Save'"></span>
            </button>
          </div>
        </div>
      </div>
    </template>

    {{-- Edit Password Modal --}}
    <template x-if="edit.open">
      <div class="modal-backdrop" @click.self="edit.open = false">
        <div class="modal-card">
          <div class="modal-section" style="border-bottom:1px solid #e2e8f0;">
            <div style="font-size:10.5px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;">Reset Password</div>
            <div style="font-size:15px;font-weight:700;color:#0f172a;margin-top:4px;" x-text="edit.label"></div>
            <div style="font-size:12px;color:#475569;margin-top:2px;font-family:ui-monospace,monospace;" x-text="edit.email"></div>
          </div>
          <div class="modal-section">
            <label>New Password</label>
            <input type="text" x-model="edit.password" maxlength="255" placeholder="Type the new password (plaintext)" autofocus>
            <div style="font-size:10.5px;color:#94a3b8;margin-top:6px;">
              The person signs in with this password from now on. It is not shown again.
            </div>
          </div>
          <template x-if="edit.error">
            <div class="modal-section" style="background:#fef2f2;color:#991b1b;font-size:12px;" x-text="edit.error"></div>
          </template>
          <div class="modal-footer">
            <button type="button" class="u-btn-ghost" @click="edit.open = false">Cancel</button>
            <button type="button" class="u-btn" :disabled="edit.saving" @click="submitEdit()">
              <span x-text="edit.saving ? 'Saving…' : 'Save Password'"></span>
            </button>
          </div>
        </div>
      </div>
    </template>
  </div>

  <script>
    function ownerUsersUI() {
      return {
        edit: { open:false, saving:false, error:null, id:null, email:'', label:'', password:'' },
        person: { open:false },

        openPerson(u) {
          const now = u.gmail.state === 'linked' ? 'linked ' + (u.gmail.address || '') : (u.gmail.state === 'pending' ? 'waiting ' + u.gmail.address : 'not set');
          this.person = { open:true, saving:false, error:null, id:u.id, name:u.name, email:u.email, role:u.role, roles:u.roles,
                          gmail: u.gmail.state === 'none' ? '' : '(keep)', gmailNow: now, orig: { name:u.name, email:u.email, role:u.role } };
        },

        async send(url, method, body) {
          const r = await fetch(url, { method, headers: { 'Content-Type':'application/json', 'Accept':'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }, body: JSON.stringify(body) });
          let j = {};
          try { j = await r.json(); } catch (e) {}
          if (!r.ok || !j.ok) throw new Error(j.message || (j.errors ? Object.values(j.errors).flat().join('\n') : 'HTTP ' + r.status));
          return j;
        },

        async savePerson() {
          const p = this.person;
          p.saving = true; p.error = null;
          try {
            const changes = {};
            for (const k of ['name', 'email', 'role']) if ((p[k] || '') !== (p.orig[k] || '')) changes[k] = p[k];
            if (Object.keys(changes).length) await this.send('/owner/users/' + p.id, 'PATCH', changes);
            if (p.gmail !== '(keep)' && !(p.gmail === '' && p.gmailNow === 'not set')) {
              await this.send('/owner/users/' + p.id + '/gmail', 'POST', { gmail: p.gmail.trim() === '' ? null : p.gmail.trim() });
            }
            location.reload();
          } catch (e) {
            p.error = e.message;
          } finally {
            p.saving = false;
          }
        },

        init() {},

        openEdit(id, email, label) {
          this.edit = { open:true, saving:false, error:null, id, email, label, password:'' };
          this.$nextTick(() => {
            const input = document.querySelector('.modal-card input[type="text"]');
            if (input) input.focus();
          });
        },

        async submitEdit() {
          this.edit.saving = true; this.edit.error = null;
          const pw = (this.edit.password || '').trim();
          if (pw.length < 4) {
            this.edit.error = 'Password must be at least 4 characters.';
            this.edit.saving = false; return;
          }
          try {
            const r = await fetch('/owner/users/' + this.edit.id + '/password', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
              },
              body: JSON.stringify({ password: pw }),
            });
            const j = await r.json();
            if (!r.ok || !j.ok) {
              this.edit.error = j.message || (j.errors ? Object.values(j.errors).flat().join('\n') : 'HTTP ' + r.status);
              return;
            }
            // The password is never shown; only a note that it was reset.
            const cell = document.getElementById('pw-' + this.edit.id);
            if (cell) cell.textContent = 'Password reset.';
            this.edit.open = false;
          } catch (e) {
            console.error(e);
            this.edit.error = 'Network error: ' + e.message;
          } finally {
            this.edit.saving = false;
          }
        },
      };
    }
  </script>
</x-layout>
