<x-layout>
  <x-slot name="heading">My Profile</x-slot>

  <div class="max-w-2xl mx-auto bg-white shadow-sm rounded-lg p-6">
    @if (session('status'))
      <div class="mb-4 rounded border border-green-200 bg-green-50 text-green-700 px-4 py-2">
        {{ session('status') }}
      </div>
    @endif

    <form method="POST" action="{{ route('profile.update') }}" class="space-y-6">
      @csrf

      {{-- Email (read-only) --}}
      <div>
        <label class="block text-sm font-medium text-gray-700">Email</label>
        <input
          type="email"
          value="{{ Auth::user()->email }}"
          disabled
          class="mt-1 block w-full rounded-md border-gray-300 bg-gray-100 text-gray-700 shadow-sm focus:outline-none"
        >
        <p class="text-xs text-gray-500 mt-1">Your email is read-only.</p>
      </div>

      {{-- Name (editable) --}}
      <div>
        <label for="name" class="block text-sm font-medium text-gray-700">Name</label>
        <input
          id="name"
          name="name"
          type="text"
          value="{{ old('name', Auth::user()->name) }}"
          class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
          required
        >
        @error('name')
          <p class="text-sm text-red-600 mt-1">{{ $message }}</p>
        @enderror
      </div>

      <div class="flex justify-end">
        <button
          type="submit"
          class="inline-flex items-center px-4 py-2 rounded-md bg-blue-600 text-white hover:bg-blue-700 focus:outline-none"
        >
          Save Changes
        </button>
      </div>
    </form>
  </div>

  {{-- Spec 391: the person's Gmail. Linked through a Google round trip; a pending Gmail is one a manager set. --}}
  <div class="max-w-2xl mx-auto bg-white shadow-sm rounded-lg p-6 mt-4" data-gmail-card data-gmail-state="{{ $gmail['state'] }}">
    <div class="flex items-start justify-between gap-4 flex-wrap">
      <div>
        <h3 class="text-sm font-semibold text-gray-900">Gmail sign-in</h3>
        @if ($gmail['state'] === 'linked')
          <p class="text-sm text-gray-700 mt-1">
            <span class="inline-block rounded-full bg-green-100 text-green-800 text-xs font-semibold px-2 py-0.5 mr-1">Linked</span>
            {{ $gmail['address'] ?? 'Gmail address not recorded' }}
          </p>
          <p class="text-xs text-gray-500 mt-1">You can sign in with this Google account.</p>
        @elseif ($gmail['state'] === 'pending')
          <p class="text-sm text-gray-700 mt-1">
            <span class="inline-block rounded-full bg-amber-100 text-amber-800 text-xs font-semibold px-2 py-0.5 mr-1">Waiting</span>
            {{ $gmail['address'] }}
          </p>
          <p class="text-xs text-gray-500 mt-1">Set for you by a manager. Sign in with Google using this Gmail once to link it.</p>
        @else
          <p class="text-sm text-gray-700 mt-1">
            <span class="inline-block rounded-full bg-gray-100 text-gray-600 text-xs font-semibold px-2 py-0.5 mr-1">Not linked</span>
          </p>
          <p class="text-xs text-gray-500 mt-1">Link your Gmail to sign in with Google.</p>
        @endif
      </div>
      @if ($googleOn)
        <div class="flex gap-2">
          <form method="POST" action="{{ route('auth.google.link') }}">
            @csrf
            <button type="submit" data-gmail-link class="inline-flex items-center px-3 py-2 rounded-md bg-blue-600 text-white text-sm hover:bg-blue-700">
              {{ $gmail['state'] === 'linked' ? 'Link another Gmail' : 'Link Gmail' }}
            </button>
          </form>
          @if ($gmail['state'] === 'linked')
            <form method="POST" action="{{ route('auth.google.unlink') }}" onsubmit="return confirm('Unlink your Gmail? You will sign in with your password only.');">
              @csrf
              <button type="submit" data-gmail-unlink class="inline-flex items-center px-3 py-2 rounded-md border border-gray-300 text-gray-700 text-sm hover:bg-gray-50">Unlink</button>
            </form>
          @endif
        </div>
      @endif
    </div>
    @error('gmail')
      <p class="text-sm text-red-600 mt-3" data-gmail-error>{{ $message }}</p>
    @enderror
  </div>
</x-layout>
