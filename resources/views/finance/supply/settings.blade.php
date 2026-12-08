<x-layout>
  <x-slot name="title">{{ $section === 'access' ? 'Access' : 'Activity log' }} — Supply Finance</x-slot>
  <x-slot name="heading">Supply Finance</x-slot>

  @php $levelLabel = ['view' => 'View', 'encode' => 'Encode', 'full' => 'Full']; @endphp

  <div data-page="settings" x-data>
    @include('finance.supply.partials.shell')

    <div class="grid gap-6 lg:grid-cols-[12rem_minmax(0,1fr)]">
      <nav class="no-scrollbar flex gap-1 overflow-x-auto lg:flex-col" aria-label="Settings">
        @if ($can['manage'])
          <a href="{{ route('finance.supply.settings') }}" data-settings-link="access" @if ($section === 'access') aria-current="page" @endif
             class="shrink-0 rounded-lg px-3 py-2 text-sm font-semibold {{ $section === 'access' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100' }}">
            <i class="fa-solid fa-user-shield w-4 text-xs"></i> Access</a>
        @endif
        <a href="{{ route('finance.supply.log') }}" data-settings-link="log" @if ($section === 'log') aria-current="page" @endif
           class="shrink-0 rounded-lg px-3 py-2 text-sm font-semibold {{ $section === 'log' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100' }}">
          <i class="fa-solid fa-clock-rotate-left w-4 text-xs"></i> Activity log</a>
      </nav>

      <div class="min-w-0">
        @if ($section === 'access' && $access)
          {{-- Access (CEO only) --}}
          <section data-section="access">
            <h2 class="text-lg font-semibold text-gray-900">Access</h2>
            <p class="mt-1 text-sm text-gray-600">Who can open Supply Finance, and what they can do.</p>
            <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-3">
              <div class="rounded-lg border border-gray-200 bg-white p-3"><dt class="font-semibold text-gray-900">View</dt><dd class="text-gray-600">Sees everything, changes nothing.</dd></div>
              <div class="rounded-lg border border-gray-200 bg-white p-3"><dt class="font-semibold text-gray-900">Encode</dt><dd class="text-gray-600">View, plus add orders and suppliers, mark delivered, count, add report files.</dd></div>
              <div class="rounded-lg border border-gray-200 bg-white p-3"><dt class="font-semibold text-gray-900">Full</dt><dd class="text-gray-600">Encode, plus payments, opening balances, delete and restore, the Activity log.</dd></div>
            </dl>

            <div class="mt-4 overflow-x-auto rounded-xl border border-gray-200 bg-white">
              <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-500">
                  <tr><th class="px-4 py-2.5 text-left">User</th><th class="px-4 py-2.5 text-left">Role</th><th class="px-4 py-2.5 text-left">Level</th><th class="px-4 py-2.5"></th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  @foreach ($access['ceos'] as $u)
                    <tr>
                      <td class="px-4 py-3 text-gray-900">{{ $u->name }}</td>
                      <td class="px-4 py-3 text-gray-600">{{ $u->role }}</td>
                      <td class="px-4 py-3"><span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-700">Full (CEO, fixed)</span></td>
                      <td></td>
                    </tr>
                  @endforeach
                  @foreach ($access['grants'] as $g)
                    <tr>
                      <td class="px-4 py-3 text-gray-900">{{ $g['name'] }}</td>
                      <td class="px-4 py-3 text-gray-600">{{ $g['role'] ?? '—' }}</td>
                      <td class="px-4 py-3">
                        <form method="POST" action="{{ route('finance.supply.access.store') }}" class="flex items-center gap-2">
                          @csrf
                          <input type="hidden" name="user_id" value="{{ $g['id'] }}">
                          <select name="level" aria-label="Level for {{ $g['name'] }}" class="h-9 rounded-lg border border-gray-300 px-2 text-sm">
                            @foreach ($levelLabel as $value => $label)
                              <option value="{{ $value }}" @selected($g['level'] === $value)>{{ $label }}</option>
                            @endforeach
                          </select>
                          <button class="h-9 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Change</button>
                        </form>
                      </td>
                      <td class="px-4 py-3 text-right">
                        <form method="POST" action="{{ route('finance.supply.access.destroy', $g['id']) }}" onsubmit="return confirm('Remove this user\'s access to Supply Finance?')">
                          @csrf @method('DELETE')
                          <button class="h-9 rounded-lg px-3 text-sm font-semibold text-red-600 hover:bg-red-50">Remove</button>
                        </form>
                      </td>
                    </tr>
                  @endforeach
                  @if ($access['grants']->isEmpty())
                    <tr><td colspan="4" class="px-4 py-4 text-sm text-gray-500">Nobody else has access yet.</td></tr>
                  @endif
                </tbody>
              </table>
            </div>

            <form method="POST" action="{{ route('finance.supply.access.store') }}" class="mt-4 flex flex-wrap items-end gap-2 rounded-xl border border-gray-200 bg-white p-4">
              @csrf
              <label class="flex flex-col text-sm font-medium text-gray-700">User
                <select name="user_id" required class="mt-1 h-9 min-w-[16rem] rounded-lg border border-gray-300 px-2 text-sm font-normal">
                  <option value="">Choose a user…</option>
                  @foreach ($access['candidates'] as $u)
                    <option value="{{ $u->id }}">{{ $u->name }}{{ $u->role ? ' — ' . $u->role : '' }}</option>
                  @endforeach
                </select>
              </label>
              <label class="flex flex-col text-sm font-medium text-gray-700">Level
                <select name="level" class="mt-1 h-9 rounded-lg border border-gray-300 px-2 text-sm font-normal">
                  @foreach ($levelLabel as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                  @endforeach
                </select>
              </label>
              <button class="h-9 rounded-lg bg-gray-900 px-4 text-sm font-semibold text-white hover:bg-gray-800">Add user</button>
            </form>
          </section>
        @else
          {{-- Activity log (Full, CEO) --}}
          <section data-section="log">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <h2 class="text-lg font-semibold text-gray-900">Activity log</h2>
              <p class="text-sm text-gray-500">Every change, newest first. The log cannot be edited or deleted.</p>
            </div>

            <form method="GET" action="{{ route('finance.supply.log') }}" class="my-3 flex flex-wrap items-end gap-2">
              <label class="flex flex-col text-xs font-medium text-gray-500">User
                <select name="user" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
                  <option value="">Everyone</option>
                  @foreach ($users as $id => $name)
                    <option value="{{ $id }}" @selected($filters['user'] === (int) $id)>{{ $name }}</option>
                  @endforeach
                </select>
              </label>
              <label class="flex flex-col text-xs font-medium text-gray-500">Supplier
                <select name="supplier" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
                  <option value="">All suppliers</option>
                  @foreach ($suppliers as $id => $name)
                    <option value="{{ $id }}" @selected($filters['supplier'] === (int) $id)>{{ $name }}</option>
                  @endforeach
                </select>
              </label>
              <label class="flex flex-col text-xs font-medium text-gray-500">Action
                <select name="action" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
                  <option value="">All actions</option>
                  @foreach ($actions as $a)
                    <option value="{{ $a }}" @selected($filters['action'] === $a)>{{ ucfirst(str_replace('_', ' ', $a)) }}</option>
                  @endforeach
                </select>
              </label>
              <label class="flex flex-col text-xs font-medium text-gray-500">From
                <input type="date" name="from" value="{{ $filters['from'] }}" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
              </label>
              <label class="flex flex-col text-xs font-medium text-gray-500">To
                <input type="date" name="to" value="{{ $filters['to'] }}" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
              </label>
              <button class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Apply</button>
              @if (array_filter($filters))
                <a href="{{ route('finance.supply.log') }}" class="h-9 px-1 text-sm leading-9 text-blue-600 hover:underline">Clear</a>
              @endif
              <span class="ml-auto self-center text-sm text-gray-500">{{ number_format($rows->total()) }} {{ $rows->total() === 1 ? 'row' : 'rows' }}</span>
            </form>

            @include('finance.supply.partials.log-table', ['logRows' => $rows, 'names' => $names, 'supplierNames' => $suppliers])

            @if ($rows->hasPages())
              <div class="mt-3">{{ $rows->onEachSide(1)->links() }}</div>
            @endif
          </section>
        @endif
      </div>
    </div>

    @include('finance.supply.partials.new-forms')
  </div>
</x-layout>
