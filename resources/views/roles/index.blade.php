<x-layout>
  <x-slot name="heading">Manage Roles</x-slot>

  <div class="mb-4">
    <form method="POST" action="{{ route('roles.store') }}" class="flex flex-wrap gap-2">
      @csrf
      <input name="name" placeholder="Role name" class="border p-1 rounded" required>
      <input name="access_level" placeholder="Access level" class="border p-1 rounded w-32" type="number">
      @if($hasLadder ?? false)
        <input name="department" placeholder="Department" class="border p-1 rounded w-40" maxlength="40">
        <input name="rank" placeholder="Rank" class="border p-1 rounded w-24" type="number" min="1">
      @endif
      <button type="submit" class="bg-blue-500 text-white px-4 py-1 rounded">Add Role</button>
    </form>
  </div>

  @if(session('success'))
    <div class="text-green-600 mb-2">{{ session('success') }}</div>
  @endif
  @if($errors->any())
    <div class="text-red-700 mb-2">{{ $errors->first() }}</div>
  @endif

  {{-- Spec 419 amendment 3: department and rank (a branch editor gives only roles of their department ranked below
       their own), and "Sees all pages" for this company. --}}
  <p class="text-sm text-gray-600 mb-2">
    Department and Rank: someone with people under them in the org chart can give only roles of their own department with a lower rank.
    Sees all pages: with Page access follows the org chart on, people with this role see every page's data. Without it they see only their team's pages. It never opens screens.
  </p>

  {{-- Phones: one card per role (its own form), the same fields as the table's row. --}}
  <div class="md:hidden space-y-2">
    @foreach ($roles as $role)
      @php
        $access = ($seesAll ?? [])[\App\Support\OrgChart\RolePageAccess::key($role->name)] ?? null;
        $fixed = \App\Support\OrgChart\RolePageAccess::fixed($role->name);
      @endphp
      <form action="{{ route('roles.update', $role->id) }}" method="POST" class="border rounded bg-white p-3 text-sm space-y-2">
        @csrf
        <input type="hidden" name="sees_all_sent" value="1">
        <input type="hidden" name="access_level" value="{{ $role->access_level ?? '' }}">
        <div class="flex items-center gap-2">
          <span class="text-xs text-gray-500 w-8">#{{ $role->id }}</span>
          <input name="name" value="{{ $role->name }}" class="border rounded px-2 py-1 grow min-w-0" aria-label="Name">
        </div>
        @if($hasLadder ?? false)
          <div class="flex items-center gap-2">
            <label class="text-xs text-gray-600 w-20">Department</label>
            <input name="department" value="{{ $role->department ?? '' }}" maxlength="40" placeholder="None" class="border rounded px-2 py-1 grow min-w-0">
            <label class="text-xs text-gray-600">Rank</label>
            <input name="rank" type="number" min="1" value="{{ $role->rank ?? '' }}" class="border rounded px-2 py-1 w-16">
          </div>
        @endif
        <div class="flex items-center justify-between gap-2">
          <label class="flex items-center gap-2">
            <input type="checkbox" name="sees_all" value="1" {{ ($fixed || ($access['sees_all'] ?? false)) ? 'checked' : '' }} {{ $fixed ? 'disabled' : '' }}>
            <span>Sees all pages</span>
          </label>
          <button type="submit" class="bg-green-600 text-white px-3 py-1 rounded">Save</button>
        </div>
      </form>
    @endforeach
  </div>

  <div class="overflow-x-auto hidden md:block">
  <table class="table-auto w-full border text-sm">
    <thead>
      <tr class="bg-gray-200">
        <th class="border px-3 py-2">ID</th>
        <th class="border px-3 py-2">Name</th>
        <th class="border px-3 py-2">Access Level</th>
        @if($hasLadder ?? false)
          <th class="border px-3 py-2">Department</th>
          <th class="border px-3 py-2">Rank</th>
        @endif
        <th class="border px-3 py-2">Sees all pages</th>
        <th class="border px-3 py-2">Action</th>
      </tr>
    </thead>
    <tbody>
      @foreach ($roles as $role)
        @php
          $access = ($seesAll ?? [])[\App\Support\OrgChart\RolePageAccess::key($role->name)] ?? null;
          $fixed = \App\Support\OrgChart\RolePageAccess::fixed($role->name);
          $formId = 'role-form-' . $role->id;
        @endphp
        <tr>
          <td class="border px-3 py-2 text-center">{{ $role->id }}</td>
          <td class="border px-3 py-2">
            <form id="{{ $formId }}" action="{{ route('roles.update', $role->id) }}" method="POST">
              @csrf
              <input type="hidden" name="sees_all_sent" value="1">
            </form>
            <input form="{{ $formId }}" name="name" value="{{ $role->name }}" class="border rounded px-2 py-1 w-44" aria-label="Name">
          </td>
          <td class="border px-3 py-2">
            <input form="{{ $formId }}" name="access_level" type="number" value="{{ $role->access_level ?? '' }}" class="border rounded px-2 py-1 w-20" aria-label="Access level">
          </td>
          @if($hasLadder ?? false)
            <td class="border px-3 py-2">
              <input form="{{ $formId }}" name="department" value="{{ $role->department ?? '' }}" maxlength="40" placeholder="None" class="border rounded px-2 py-1 w-40" aria-label="Department">
            </td>
            <td class="border px-3 py-2">
              <input form="{{ $formId }}" name="rank" type="number" min="1" value="{{ $role->rank ?? '' }}" class="border rounded px-2 py-1 w-16" aria-label="Rank">
            </td>
          @endif
          <td class="border px-3 py-2 text-center">
            <input form="{{ $formId }}" type="checkbox" name="sees_all" value="1" aria-label="Sees all pages"
              {{ ($fixed || ($access['sees_all'] ?? false)) ? 'checked' : '' }} {{ $fixed ? 'disabled' : '' }}
              @if($fixed) title="The Owner and the CEO always see every page" @endif>
          </td>
          <td class="border px-3 py-2">
            <button form="{{ $formId }}" type="submit" class="bg-green-600 text-white px-3 py-1 rounded">Save</button>
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
  </div>
</x-layout>
