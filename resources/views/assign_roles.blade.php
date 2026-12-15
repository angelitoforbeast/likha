<x-layout>
  <x-slot name="heading">Assign Roles</x-slot>

  <div class="p-4">
    <table class="table-auto w-full border">
      <thead>
        <tr class="bg-gray-100">
          <th class="border px-4 py-2">User ID</th>
          <th class="border px-4 py-2">Name</th>
          <th class="border px-4 py-2">Email</th>
          <th class="border px-4 py-2">Role</th>
        </tr>
      </thead>
      <tbody>
        @foreach ($users as $user)
          @php
            $profile = $user->employeeProfile;
            $role = $profile?->role ?? '';
          @endphp
          <tr>
            <td class="border px-4 py-2 text-center">{{ $user->id }}</td>
            <td class="border px-4 py-2 text-center">{{ $user->name }}</td>
            <td class="border px-4 py-2 text-center">{{ $user->email }}</td>
            <td class="border px-4 py-2 text-center">
              @if(\App\Support\AccountRoles::isOwner($role) && !($viewerIsOwner ?? false))
                {{-- Spec 385: only the Owner changes the Owner's role. --}}
                <span title="Only the Owner changes the Owner's role">{{ \App\Support\AccountRoles::OWNER }}</span>
              @else
              <select class="border px-2 py-1 rounded role-select" data-user-id="{{ $user->id }}">
                <option value="">— Select Role —</option>
                @foreach ($roles as $r)
                  <option value="{{ $r }}" {{ $r === $role ? 'selected' : '' }}>{{ $r }}</option>
                @endforeach
              </select>
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

  <script>
    document.querySelectorAll('.role-select').forEach(select => {
      select.addEventListener('change', function () {
        const userId = this.dataset.userId;
        const roleName = this.value;

        fetch('/assign-roles/' + userId, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
          },
          body: JSON.stringify({
            user_id: userId,
            role_name: roleName
          }),
        })
        .then(response => response.json())
        .then(data => {
          if (!data.success) {
            alert(data.error || 'Failed to update role.');
          }
        })
        .catch(() => alert('Something went wrong.'));
      });
    });
  </script>
</x-layout>
