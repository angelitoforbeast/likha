<x-layout>
  <x-slot name="title">Import Macro Output</x-slot>
  <x-slot name="heading">Import From Google Sheets</x-slot>

  @php
  $runId = request('run_id');

  // ✅ Fallback in case controller didn't pass these (duplicate route / wrong view / etc.)
  // Spec 381 L36: the company's runs only (MacroImportStarter::ownRuns).
  $lastAttemptRun = $lastAttemptRun ?? \App\Services\Imports\MacroImportStarter::ownRuns(\App\Models\MacroImportRun::orderByDesc('id'))->first();

  $lastSuccessRun = $lastSuccessRun ?? \App\Services\Imports\MacroImportStarter::ownRuns(\App\Models\MacroImportRun::where('status', 'done'))
      ->orderByDesc('finished_at')
      ->first();
@endphp


  {{-- Flash messages --}}
  @if (session('success'))
    <div class="bg-green-100 text-green-900 p-2 rounded mb-4">
      {{ session('success') }}
    </div>
  @elseif (session('error'))
    <div class="bg-red-100 text-red-800 p-2 rounded mb-4">
      {{ session('error') }}
    </div>
  @endif

  {{-- Running run banner — kalmadong info kung healthy, warning lang kung STALE --}}
  @if (!empty($running))
    @php
      // Stale = walang progress-update nang >10 min → malamang stuck/dead
      $stale = $running->updated_at && $running->updated_at->lt(now()->subMinutes(10));
    @endphp
    <div class="p-3 rounded mb-4 border flex flex-col md:flex-row md:items-center md:justify-between gap-3
                {{ $stale ? 'bg-red-50 border-red-200 text-red-800' : 'bg-blue-50 border-blue-200 text-blue-800' }}">
      <div>
        @if ($stale)
          ⚠️ Mukhang <b>STUCK</b> ang <b>Run #{{ $running->id }}</b> — walang progress nang mahigit 10 min
          (hal. dahil sa server/disk issue). I-force stop para makapag-import ulit.
        @else
          ⏳ May tumatakbong import (<b>Run #{{ $running->id }}</b>) — <b>normal 'to</b>, hayaan lang matapos.
          Kung talagang kailangan mong ihinto, pwede i-cancel (hihinto pagkatapos ng kasalukuyang sheet).
        @endif
      </div>
      <form method="POST" action="{{ route('macro.import.cancel') }}"
            onsubmit="return confirm('{{ $stale ? 'Force-stop' : 'Cancel' }} Run #{{ $running->id }}?')">
        @csrf
        <button type="submit"
                class="text-white px-3 py-2 rounded whitespace-nowrap {{ $stale ? 'bg-red-600 hover:bg-red-700' : 'bg-gray-600 hover:bg-gray-700' }}">
          {{ $stale ? '🛑 Force stop' : '✋ Cancel' }} Run #{{ $running->id }}
        </button>
      </form>
    </div>
  @endif

  {{-- Controls --}}
  <div class="bg-white rounded shadow p-4 mb-4">
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
      <div class="text-sm text-gray-600">
        Click the button below to import data from <b>ALL configured sheets</b>.
      </div>

      <div class="flex items-center gap-2">
        <a href="{{ url('/macro/gsheet/settings') }}"
           class="bg-gray-600 hover:bg-gray-700 text-white px-4 py-2 rounded inline-flex items-center">
          Settings
        </a>

        <form method="POST" action="{{ route('macro.import') }}" onsubmit="return confirm('Are you sure you want to import?')">
          @csrf
          <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded">
            Run Import Now
          </button>
        </form>
      </div>
    </div>

    {{-- ✅ Always-visible Last Import Summary --}}
    <div class="mt-4 rounded border bg-gray-50 p-3 text-sm">
      <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
        <div class="text-gray-700">
          <div>
            <span class="font-semibold">Last attempt:</span>
            <span id="lastAttemptText">
              @if(!empty($lastAttemptRun))
                {{ $lastAttemptRun->started_at ? \Carbon\Carbon::parse($lastAttemptRun->started_at)->format('Y-m-d H:i:s') : \Carbon\Carbon::parse($lastAttemptRun->created_at)->format('Y-m-d H:i:s') }}
                <span class="ml-2 px-2 py-0.5 rounded bg-gray-200 text-gray-700 text-xs">
                  {{ strtoupper($lastAttemptRun->status ?? 'UNKNOWN') }}
                </span>
              @else
                -
              @endif
            </span>
          </div>

          <div class="mt-1">
            <span class="font-semibold">Last successful:</span>
            <span id="lastSuccessText">
              @if(!empty($lastSuccessRun))
                {{ $lastSuccessRun->finished_at ? \Carbon\Carbon::parse($lastSuccessRun->finished_at)->format('Y-m-d H:i:s') : \Carbon\Carbon::parse($lastSuccessRun->updated_at ?? $lastSuccessRun->created_at)->format('Y-m-d H:i:s') }}
              @else
                -
              @endif
            </span>
          </div>
        </div>

        <div class="text-xs text-gray-600">
          <div class="font-semibold text-gray-700 mb-1">Last message</div>
          <div id="lastMessageText">
            @if(!empty($lastAttemptRun) && !empty($lastAttemptRun->message))
              {{ $lastAttemptRun->message }}
            @else
              -
            @endif
          </div>
        </div>
      </div>
    </div>

    {{-- Run Summary (shows when polling / runId exists) --}}
    <div id="runSummary" class="mt-4 hidden">
      <div class="grid grid-cols-1 md:grid-cols-6 gap-2 text-sm">
        <div class="border rounded p-2">
          <div class="text-gray-500">Run</div>
          <div class="font-semibold" id="runIdText">-</div>
        </div>
        <div class="border rounded p-2">
          <div class="text-gray-500">Status</div>
          <div class="font-semibold" id="runStatusText">-</div>
        </div>
        <div class="border rounded p-2">
          <div class="text-gray-500">Sheets</div>
          <div class="font-semibold"><span id="runProcessedSettings">0</span>/<span id="runTotalSettings">0</span></div>
        </div>
        <div class="border rounded p-2">
          <div class="text-gray-500">Processed</div>
          <div class="font-semibold" id="runProcessed">0</div>
        </div>
        <div class="border rounded p-2">
          <div class="text-gray-500">Inserted</div>
          <div class="font-semibold" id="runInserted">0</div>
        </div>
        <div class="border rounded p-2">
          <div class="text-gray-500">Updated</div>
          <div class="font-semibold" id="runUpdated">0</div>
        </div>
      </div>

      <div class="mt-2 text-xs text-gray-500">
        <span id="runMessage">-</span>
        <span class="ml-2">• Last refresh: <span id="lastRefresh">-</span></span>
      </div>
    </div>
  </div>

  {{-- Settings Table --}}
  <div class="bg-white rounded shadow p-4">
    <div class="overflow-x-auto">
      <table class="table-auto w-full border text-sm">
        <thead class="bg-gray-100">
          <tr>
            <th class="border px-3 py-2 text-left">#</th>
            <th class="border px-3 py-2 text-left">Spreadsheet Title</th>
            <th class="border px-3 py-2 text-left">Sheet URL</th>
            <th class="border px-3 py-2 text-left">Range</th>
            <th class="border px-3 py-2 text-left">Last Imported</th>
            <th class="border px-3 py-2 text-left">Status</th>
            <th class="border px-3 py-2 text-right">Processed</th>
            <th class="border px-3 py-2 text-right">Inserted</th>
            <th class="border px-3 py-2 text-right">Updated</th>
            <th class="border px-3 py-2 text-right">Skipped</th>
            <th class="border px-3 py-2 text-left">Message</th>
          </tr>
        </thead>

        <tbody id="sheetRows">
          @foreach ($settings as $i => $setting)
            {{-- Archived sheets stay visible so admin sees they exist, but
                 won't be picked up by the import job (filtered in import()).
                 Manage at /macro/gsheet/settings. --}}
            <tr data-setting-id="{{ $setting->id }}"
                class="{{ ($setting->is_archived ?? false) ? 'bg-gray-100 text-gray-500' : '' }}">
              <td class="border px-3 py-2">{{ $i + 1 }}</td>
              <td class="border px-3 py-2 titleCell">
                {{ $setting->gsheet_name ?? 'N/A' }}
                @if($setting->is_archived ?? false)
                  <span class="ml-2 inline-block px-1.5 py-0.5 text-[10px] font-bold uppercase
                               bg-amber-200 text-amber-900 border border-amber-300 rounded"
                        title="This sheet is archived — skipped on import. Unarchive at /macro/gsheet/settings.">
                    📦 Archived
                  </span>
                @endif
              </td>
              <td class="border px-3 py-2">
                <a href="{{ $setting->sheet_url }}" target="_blank" class="text-blue-600 underline">Open</a>
              </td>
              <td class="border px-3 py-2 rangeCell">{{ $setting->sheet_range }}</td>

              {{-- Persisted on refresh --}}
              <td class="border px-3 py-2 lastImportedCell text-xs text-gray-700">
                @php $ts = $lastImportedMap[$setting->id] ?? null; @endphp
                @if($ts) {{ $ts }} @else - @endif
              </td>

              <td class="border px-3 py-2 statusCell">
                @if($setting->is_archived ?? false)
                  {{-- Archived sheets never enter the import job, so Status
                       stays "Archived" instead of "Idle". --}}
                  <span class="px-2 py-1 rounded text-xs bg-amber-100 text-amber-800 font-semibold">Archived</span>
                @else
                  <span class="px-2 py-1 rounded text-xs bg-gray-100 text-gray-700">Idle</span>
                @endif
              </td>
              <td class="border px-3 py-2 text-right processedCell">0</td>
              <td class="border px-3 py-2 text-right insertedCell">0</td>
              <td class="border px-3 py-2 text-right updatedCell">0</td>
              <td class="border px-3 py-2 text-right skippedCell">0</td>
              <td class="border px-3 py-2 text-gray-500 messageCell">-</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>

  <script>
    const runIdFromUrl = @json($runId);
    let polling = null;

    function badge(status) {
      const s = (status || '').toLowerCase();
      if (s === 'queued')  return `<span class="px-2 py-1 rounded text-xs bg-yellow-100 text-yellow-800">Queued</span>`;
      if (s === 'running') return `<span class="px-2 py-1 rounded text-xs bg-blue-100 text-blue-800">Running</span>`;
      if (s === 'done')    return `<span class="px-2 py-1 rounded text-xs bg-green-100 text-green-800">Done</span>`;
      if (s === 'failed')  return `<span class="px-2 py-1 rounded text-xs bg-red-100 text-red-800">Failed</span>`;
      if (s === 'skipped') return `<span class="px-2 py-1 rounded text-xs bg-gray-200 text-gray-700">Skipped</span>`;
      return `<span class="px-2 py-1 rounded text-xs bg-gray-100 text-gray-700">${status || 'Idle'}</span>`;
    }

    function setText(id, val) {
      const el = document.getElementById(id);
      if (el) el.textContent = val ?? '-';
    }

    function updateGlobalLastImport(run) {
      if (!run) return;

      const lastAttempt = document.getElementById('lastAttemptText');
      const lastSuccess = document.getElementById('lastSuccessText');
      const lastMsg     = document.getElementById('lastMessageText');

      if (lastAttempt && run.started_at) {
        lastAttempt.innerHTML = `
          ${run.started_at}
          <span class="ml-2 px-2 py-0.5 rounded bg-gray-200 text-gray-700 text-xs">
            ${(run.status || 'UNKNOWN').toUpperCase()}
          </span>
        `;
      }
      if (lastMsg) lastMsg.textContent = run.message || '-';

      if ((run.status || '').toLowerCase() === 'done' && run.finished_at && lastSuccess) {
        lastSuccess.textContent = run.finished_at;
      }
    }

    async function poll(runId) {
      if (!runId) return;

      document.getElementById('runSummary').classList.remove('hidden');
      setText('runIdText', '#' + runId);

      try {
        const res = await fetch(`{{ route('macro.import.status') }}?run_id=${runId}`, {
          headers: { 'Accept': 'application/json' }
        });

        if (!res.ok) throw new Error('Status request failed: ' + res.status);
        const json = await res.json();
        if (!json.ok) throw new Error(json.message || 'Status not ok');

        const run = json.run;
        setText('runStatusText', run.status);
        setText('runTotalSettings', run.total_settings ?? 0);
        setText('runProcessedSettings', run.processed_settings ?? 0);
        setText('runProcessed', run.total_processed ?? 0);
        setText('runInserted', run.total_inserted ?? 0);
        setText('runUpdated', run.total_updated ?? 0);
        setText('runMessage', run.message || '-');
        setText('lastRefresh', new Date().toLocaleTimeString());

        updateGlobalLastImport(run);

        const items = json.items || [];
        for (const it of items) {
          const tr = document.querySelector(`tr[data-setting-id="${it.setting_id}"]`);
          if (!tr) continue;

          tr.querySelector('.statusCell').innerHTML = badge(it.status);
          tr.querySelector('.processedCell').textContent = it.processed ?? 0;
          tr.querySelector('.insertedCell').textContent = it.inserted ?? 0;
          tr.querySelector('.updatedCell').textContent = it.updated ?? 0;
          tr.querySelector('.skippedCell').textContent = it.skipped ?? 0;
          tr.querySelector('.messageCell').textContent = it.message ?? '-';

          if ((it.status || '').toLowerCase() === 'done' && it.finished_at) {
            tr.querySelector('.lastImportedCell').textContent = it.finished_at;
          }
        }

        const rs = (run.status || '').toLowerCase();
        if (rs === 'done' || rs === 'failed') {
          clearInterval(polling);
          polling = null;
        }

      } catch (e) {
        console.error(e);
        setText('runMessage', 'Error: ' + e.message);
      }
    }

    if (runIdFromUrl) {
      poll(runIdFromUrl);
      polling = setInterval(() => poll(runIdFromUrl), 1500);
    }
  </script>
</x-layout>
