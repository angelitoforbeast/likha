{{-- ✅ resources/views/macro_output/index.blade.php (FULL) --}}
<x-layout>
  <x-slot name="title">Encoder</x-slot>

  <x-slot name="heading">
    <div class="sticky-header lk-content-x">
      CHECKER 1
    </div>
  </x-slot>

  <style>
    .sticky-header {
      position: fixed;
      top: 64px;
      background-color: white;
      z-index: 100;
      padding: 1rem;
      margin: 0;
      box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05);
    }

    .all-user-input {
      transition: all 0.25s ease;
      max-height: 4.5em;
      overflow: hidden;
      white-space: nowrap;
      text-overflow: ellipsis;
    }
    .all-user-input.expanded {
      white-space: normal;
      overflow: visible;
      text-overflow: initial;
      max-height: none;
    }

    table td, table th { word-break: break-word; }

    textarea {
      overflow: hidden !important;
      resize: none;
      min-height: 3em;
      line-height: 1.2em;
    }

    mark.hl-brgy {
      background: #fde68a;
      padding: 0 2px;
      border-radius: 3px;
    }
    mark.hl-city {
      background: #bfdbfe;
      padding: 0 2px;
      border-radius: 3px;
    }
    mark.hl-prov {
      background: #e9d5ff;
      padding: 0 2px;
      border-radius: 3px;
    }

    .col-hidden { display: none !important; }

    /* ✅ Logs: collapsed by default (~2 lines), expand on click (expand-only-once) */
    .log-cell { cursor: pointer; }
    .log-cell .log-content {
      overflow: hidden;
      max-height: 2.6em;       /* ~2 lines */
      line-height: 1.3em;
    }
    .log-cell.expanded .log-content {
      max-height: none;
      overflow: visible;
    }

    .log-content ul {
      margin: 0;
      padding-left: 1.05rem;
    }
    .log-content li { margin: 0; }

    /* smaller font for historical logs */
    .hist-log { font-size: 0.72rem; }   /* smaller than text-xs */
    .status-log { font-size: 0.8rem; }

    /* ✅ Pancake extra text formatting */
    .pancake-extra {
      margin-top: .5rem;
      font-size: 0.75rem;
      white-space: pre-wrap;
      line-height: 1.25rem;
    }
    .pancake-match {
      font-size: 0.7rem;
      color: #6b7280; /* gray-500 */
    }
    .see-more-link {
      display: inline-block;
      margin-top: .25rem;
      font-size: 0.75rem;
      color: #2563eb; /* blue-600 */
      text-decoration: underline;
      cursor: pointer;
    }

    /* ✅ Validation highlight (does NOT overwrite edited-green inline styles) */
    .validate-invalid {
      background-color: #ff0000 !important;
    }
    /* 🟧 Soft warning (shop-details mismatch only) */
.validate-warn {
  background-color: #f59e0b !important; /* orange */
}
    /* 📝 Whitelisted phone indicator */
    .phone-whitelisted-badge {
      display: inline-block;
      font-size: 9px;
      background: #dbeafe;
      color: #1d4ed8;
      padding: 1px 5px;
      border-radius: 8px;
      margin-left: 4px;
      font-weight: 600;
      vertical-align: middle;
      line-height: 1.4;
    }


    /* ✅ Custom searchable dropdown (Page) */
    .page-dd { position: relative; width: 220px; }
    .page-dd-btn {
      width: 220px;
      border: 1px solid #d1d5db;
      border-radius: 0.25rem;
      padding: 0.25rem 0.5rem;
      background: white;
      text-align: left;
      font-size: 0.875rem;
      line-height: 1.25rem;
    }
    .page-dd-btn:focus { outline: 2px solid transparent; outline-offset: 2px; }
    .page-dd-panel {
      position: absolute;
      top: calc(100% + 6px);
      left: 0;
      width: 220px;
      background: white;
      border: 1px solid #e5e7eb;
      border-radius: 0.5rem;
      box-shadow: 0 10px 25px rgba(0,0,0,0.08);
      z-index: 9999;
      padding: 0.5rem;
      display: none;
    }
    .page-dd.open .page-dd-panel { display: block; }
    .page-dd-search {
      width: 100%;
      border: 1px solid #d1d5db;
      border-radius: 0.375rem;
      padding: 0.35rem 0.5rem;
      font-size: 0.875rem;
    }
    .page-dd-list {
      margin-top: 0.5rem;
      max-height: 260px;
      overflow: auto;
      border: 1px solid #f3f4f6;
      border-radius: 0.375rem;
    }
    .page-dd-item {
      padding: 0.45rem 0.6rem;
      cursor: pointer;
      font-size: 0.875rem;
      line-height: 1.25rem;
      border-bottom: 1px solid #f3f4f6;
      user-select: none;
    }
    .page-dd-item:last-child { border-bottom: 0; }
    .page-dd-item:hover { background: #f9fafb; }
    .page-dd-item.selected { background: #eef2ff; }
    .page-dd-empty {
      padding: 0.6rem;
      font-size: 0.8rem;
      color: #6b7280;
    }
  </style>

  @php
    $role = Auth::user()?->employeeProfile?->role ?? null;
    // Spec 419-5: the OIC roles of marketing and encoding (App\Support\Roles, as Checker1Access), as the two OICs before;
    // the STATUS LOGS column hidden from every encoding role but the OICs, as from the Data Encoder before.
    $canEditItemAndCod = \App\Support\AccountRoles::isCeoOrOwner($role) || \App\Support\Roles::isMarketingOic($role) || \App\Support\Roles::isEncodingOic($role);
    $canSeeDownloadAll = \App\Support\Roles::isMarketingOic($role);
    $showsStatusLogs = !\App\Support\Roles::isEncodingStaff($role);

    /**
     * ✅ STATUS LOGS renderer
     * New DB format: ts|user|NEW_STATUS
     * Display: [ts] → NEW_STATUS - user (bold NEW_STATUS)
     *
     * Also supports old legacy:
     * [ts] Bryan changed STATUS: "" → "PROCEED
     */
    if (!function_exists('render_status_logs')) {
      function render_status_logs($raw) {
        $raw = trim((string)($raw ?? ''));
        if ($raw === '') return '';

        $lines = preg_split("/\r\n|\n|\r/", $raw);
        $lines = array_values(array_filter(array_map('trim', $lines))); // remove blanks
        $lines = array_reverse($lines); // latest first (since we append)

        $items = [];

        foreach ($lines as $line) {
          $line = trim($line);
          if ($line === '') continue;

          // New pipe format: ts|user|value
          if (str_contains($line, '|')) {
            $p = explode('|', $line);
            if (count($p) >= 3) {
              $ts   = e(trim($p[0] ?? ''));
              $user = e(trim($p[1] ?? ''));
              $val  = e(trim($p[2] ?? ''));
              $items[] = "<li><span class=\"text-gray-500\">[{$ts}]</span> → <strong>{$val}</strong> <span class=\"text-gray-500\">- {$user}</span></li>";
              continue;
            }
          }

          // Legacy: [ts] User changed STATUS: "old" → "new"  (allow missing end quote)
          if (preg_match('/^\[(.*?)\]\s*(.*?)\s*changed\s*STATUS:\s*"(.*)"\s*→\s*"(.*)\s*$/u', $line, $m)) {
            $ts   = e(trim($m[1] ?? ''));
            $user = e(trim($m[2] ?? ''));
            $new  = e(trim($m[4] ?? ''));
            $items[] = "<li><span class=\"text-gray-500\">[{$ts}]</span> → <strong>{$new}</strong> <span class=\"text-gray-500\">- {$user}</span></li>";
            continue;
          }

          // fallback
          $items[] = "<li><span class=\"text-gray-500\">" . e($line) . "</span></li>";
        }

        return $items ? '<ul class="list-disc space-y-1">'.implode('', $items).'</ul>' : '';
      }
    }

    /**
     * ✅ HISTORICAL LOGS renderer
     * New DB format: ts|user|FIELD|OLD|NEW
     * Display: ts — FIELD: OLD → NEW — user (bold OLD/NEW)
     *
     * Supports legacy:
     * [ts] Bryan updated BARANGAY: "OLD" → "NEW
     */
    if (!function_exists('render_hist_logs')) {
      function render_hist_logs($raw) {
        $raw = trim((string)($raw ?? ''));
        if ($raw === '') return '';

        $lines = preg_split("/\r\n|\n|\r/", $raw);
        $items = [];

        foreach ($lines as $line) {
          $line = trim($line);
          if ($line === '') continue;

          // New pipe format: ts|user|field|old|new
          if (str_contains($line, '|')) {
            $p = explode('|', $line);
            if (count($p) >= 5) {
              $ts    = e(trim($p[0] ?? ''));
              $user  = e(trim($p[1] ?? ''));
              $field = e(trim($p[2] ?? ''));
              $old   = e(trim($p[3] ?? ''));
              $new   = e(trim($p[4] ?? ''));
              $items[] = "<li><span class=\"text-gray-500\">{$ts}</span> — <strong>{$field}</strong>: <strong>{$old}</strong> → <strong>{$new}</strong> <span class=\"text-gray-500\">— {$user}</span></li>";
              continue;
            }

            // Older pipe format from previous version
            if (count($p) >= 6 && ($p[3] ?? '') === 'from') {
              $ts    = e(trim($p[0] ?? ''));
              $user  = e(trim($p[1] ?? ''));
              $field = e(trim($p[2] ?? ''));
              $old   = e(trim($p[4] ?? ''));
              $new   = e(trim($p[5] ?? ''));
              $items[] = "<li><span class=\"text-gray-500\">{$ts}</span> — <strong>{$field}</strong>: <strong>{$old}</strong> → <strong>{$new}</strong> <span class=\"text-gray-500\">— {$user}</span></li>";
              continue;
            }
            if (count($p) >= 5 && ($p[3] ?? '') === 'to') {
              $ts    = e(trim($p[0] ?? ''));
              $user  = e(trim($p[1] ?? ''));
              $field = e(trim($p[2] ?? ''));
              $new   = e(trim($p[4] ?? ''));
              $items[] = "<li><span class=\"text-gray-500\">{$ts}</span> — <strong>{$field}</strong>: → <strong>{$new}</strong> <span class=\"text-gray-500\">— {$user}</span></li>";
              continue;
            }
          }

          // Legacy: [ts] User updated FIELD: "old" → "new" (allow missing end quote)
          if (preg_match('/^\[(.*?)\]\s*(.*?)\s*updated\s*(.*?):\s*"(.*)"\s*→\s*"(.*)\s*$/u', $line, $m)) {
            $ts    = e(trim($m[1] ?? ''));
            $user  = e(trim($m[2] ?? ''));
            $field = e(trim($m[3] ?? ''));
            $old   = e(trim($m[4] ?? ''));
            $new   = e(trim($m[5] ?? ''));
            $items[] = "<li><span class=\"text-gray-500\">{$ts}</span> — <strong>{$field}</strong>: <strong>{$old}</strong> → <strong>{$new}</strong> <span class=\"text-gray-500\">— {$user}</span></li>";
            continue;
          }

          // fallback
          $items[] = "<li><span class=\"text-gray-500\">" . e($line) . "</span></li>";
        }

        return $items ? '<ul class="list-disc space-y-1">'.implode('', $items).'</ul>' : '';
      }
    }

    $currentPage = request('PAGE') ?? '';
  @endphp

  <div id="fixed-header" class="fixed lk-content-x top-[128px] z-40 bg-white px-4 pt-4 pb-2 shadow">
    {{-- Filters --}}
    <form id="filtersForm" method="get" action="{{ route('macro_output.index') }}" class="flex items-end gap-4 mb-2 flex-wrap w-full">
      <div>
        <label class="text-sm font-medium">Date</label>
        {{-- 🌙 Ang night filter ay para sa petsa ng mga order ng iisang gabi: kapag pinalitan ang petsa, inaalis muna ito
             bago mag-submit (walang ginagawa kapag walang night filter) --}}
        <input type="date" name="date" value="{{ $date }}"
          class="border rounded px-2 py-1"
          onchange="document.getElementById('nightStepHidden')?.remove(); resetCheckerAndSubmit(this.form)" />
      </div>

      {{-- 🌙 Para dala ng Page at Filter ang night filter. Step id (integer) o nakapirming 0 lang: hindi ang text mula sa address bar --}}
      @if(!empty($nightFilter))
        <input type="hidden" name="night_step" id="nightStepHidden" value="{{ $nightFilter['valid'] ? (int) $nightFilter['step_id'] : 0 }}">
      @endif

      <x-team-filter screen="checker-1" stacked label-class="block text-sm font-medium" />{{-- Spec 419 amendment 2: the Team filter (only for a person whose pages span two or more teams). --}}{{-- ✅ Page: Click shows ALL, typing FILTERS inside dropdown --}}
      <div class="page-dd" id="pageDd">
        <label class="text-sm font-medium">Page</label>

        {{-- Hidden field submitted to backend --}}
        <input type="hidden" name="PAGE" id="pageHidden" value="{{ $currentPage }}">

        {{-- Button that opens dropdown --}}
        <button type="button" class="page-dd-btn" id="pageDdBtn" aria-haspopup="listbox" aria-expanded="false">
          <span id="pageDdLabel">{{ $currentPage !== '' ? $currentPage : 'All' }}</span>
        </button>

        {{-- Panel --}}
        <div class="page-dd-panel" id="pageDdPanel">
          <input
            type="text"
            class="page-dd-search"
            id="pageDdSearch"
            placeholder="Type to filter..."
            autocomplete="off"
          >
          <div class="page-dd-list" id="pageDdList" role="listbox">
            {{-- All option --}}
            <div class="page-dd-item {{ $currentPage === '' ? 'selected' : '' }}" data-value="">
              All
            </div>

            @foreach($pages as $page)
              <div class="page-dd-item {{ $currentPage == $page ? 'selected' : '' }}" data-value="{{ $page }}">
                {{ $page }}
              </div>
            @endforeach

            <div class="page-dd-empty hidden" id="pageDdEmpty">No matches.</div>
          </div>

          <div class="text-[11px] text-gray-500 mt-2">
            Click dropdown shows all. Type here to filter.
          </div>
        </div>
      </div>

      {{-- ✅ Checker filter dropdown (ONLY: All, Check, To Fix, Blank) --}}
      <div>
        <label class="text-sm font-medium">Filter</label>
        <select name="checker" class="border rounded px-2 py-1" onchange="this.form.submit()">
          <option value="" @selected(!request()->filled('checker'))>All</option>
          <option value="__CHECK__"  @selected(request('checker') === '__CHECK__')>Check</option>
          <option value="__TO_FIX__" @selected(request('checker') === '__TO_FIX__')>To Fix</option>
          <option value="__BLANK__"  @selected(request('checker') === '__BLANK__')>Blank</option>
        </select>
      </div>

      @php
        $statusColors = [
          'TOTAL' => 'bg-gray-300',
          'PROCEED' => 'bg-green-200',
          'CANNOT PROCEED' => 'bg-red-200',
          'ODZ' => 'bg-yellow-200',
          'BLANK' => 'bg-blue-200',
          'INCOMPLETE' => 'bg-orange-200',
        ];
      @endphp

      <div class="mb-2 text-sm space-x-4 flex flex-wrap gap-2">
        @foreach ($statusCounts as $status => $count)
          <a
            href="{{ $status === 'TOTAL'
              ? route('macro_output.index', request()->except('status_filter'))
              : route('macro_output.index', array_merge(request()->all(), ['status_filter' => $status]))
            }}"
            class="inline-block px-3 py-1 rounded {{ $statusColors[$status] ?? 'bg-gray-200' }} hover:bg-opacity-80"
          >
            <strong>{{ $status }}:</strong> {{ $count }}
          </a>
        @endforeach
      </div>

      {{-- ✅ LIVE BADGES --}}
      <div class="text-sm text-gray-700 flex items-center gap-4">
        <span>
          VALIDATED:
          <strong id="validated-badge" class="px-2 py-1 rounded bg-gray-200">—</strong>
        </span>

        <span>
          PROCEED OK:
          <strong id="proceed-ok-badge" class="px-2 py-1 rounded bg-gray-200">—</strong>
        </span>
      </div>

      <div class="ml-auto flex gap-2 items-center">
        @if($canEditItemAndCod)
          <button type="button" id="itemCheckerBtn" class="bg-yellow-600 text-white px-4 py-2 rounded hover:bg-yellow-700">
            ITEM CHECKER
          </button>
          <span id="item-checker-status" class="text-sm text-gray-600"></span>
        @endif

        @if(!empty($canUseAiChecker))
        {{-- AI Checker (CHECKER_11_1 PHP port) — drives MacroCheckerController.
             Role-gated: visible lang for CEO / Marketing / Marketing - OIC. --}}
        @php $aiUi = config('services.openai.ai_checker_ui', 'both'); @endphp
        <button type="button" id="aiCheckerBtn"
                class="bg-red-600 text-white px-4 py-2 rounded hover:bg-red-700 {{ $aiUi === 'astra' ? 'hidden' : '' }}"
                title="Run AI Checker on all rows na may blank na FULL NAME / PHONE / ADDRESS / PROVINCE / CITY / BARANGAY sa current view filter."
                disabled>
          🤖 AI Checker <span id="aiCheckerCount" class="ml-1 text-xs opacity-80">(…)</span>
        </button>
        {{-- ✨ Astra Check — parehong rows, Astra engine (form → CXD → J&T list tool → anim na field → check) --}}
        <button type="button" id="astraCheckBtn"
                class="bg-emerald-600 text-white px-4 py-2 rounded hover:bg-emerald-700 {{ $aiUi === 'classic' ? 'hidden' : '' }}"
                title="Astra Check: lahat ng pending rows sa current filter gamit ang Astra engine (gpt-6-astra + web search + J&T list)."
                disabled>
          ✨ Astra Check <span id="astraCheckCount" class="ml-1 text-xs opacity-80">(…)</span>
        </button>
        <select id="astraScope" class="border rounded px-2 py-2 text-sm {{ $aiUi === 'classic' ? 'hidden' : '' }}" title="Saklaw ng Astra Check">
          <option value="incomplete">Incomplete lang</option>
          <option value="blank">Lahat ng walang STATUS</option>
        </select>
        @endif

        <button type="button" id="validate1-btn" class="bg-indigo-700 text-white px-4 py-2 rounded hover:bg-indigo-800">
          Validate 1
        </button>

        <button type="button" id="validate-btn" class="bg-gray-700 text-white px-4 py-2 rounded hover:bg-gray-800">
          Validate
        </button>

        <span id="validate-status" class="text-sm text-gray-600"></span>
        <span id="validate1-status" class="text-sm text-gray-600"></span>

        @if(!empty($canAccessWhitelist))
        <a href="{{ route('validation-lists.index') }}" class="inline-block bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700 ml-2 text-sm" title="Manage validation lists (whitelist & blacklists)">
          📋 Validation Lists
        </a>
        @endif
      </div>
    </form>

    {{-- 🌙 Night run filter: isang linya para hindi mapagkamalang maikling araw ang listahan.
         Nakapirming salita, bilang at petsa lang ang nababasa — walang galing sa kahit anong row. Ang address lang ng
         "Show all rows" ang may dala ng ibang parameter ng address bar (naka-encode). --}}
    @if(!empty($nightFilter))
      @php
        // Tinatanggal din ang `page`: ang page 3 ng maikling listahan ay maaaring wala sa buong araw.
        // Ang query string ay binubuo nang hiwalay (at `+`, hindi array_merge) para manatili ang parameter na numero ang pangalan.
        $nightClearUrl = route('macro_output.index') . '?' . http_build_query(
          ['date' => $date] + request()->except(['night_step', 'page'])
        );
      @endphp
      <div id="nightFilterLine" class="text-sm text-gray-700 mb-2 flex flex-wrap items-center gap-x-2 gap-y-1">
        @if($nightFilter['valid'])
          <strong>Night run filter</strong>
          <span>· night of {{ \Carbon\Carbon::parse($nightFilter['night_date'])->format('D, M j') }} (orders of {{ \Carbon\Carbon::parse($nightFilter['orders_date'])->format('M j') }})</span>
          <span>· {{ (int) $nightFilter['shown'] }} of {{ (int) $nightFilter['total'] }} shown</span>
          @if($nightFilter['date_differs'])
            <span class="font-semibold text-red-700">· this date is not the night's orders date</span>
          @endif
          <span>· Validate 1, Download and the AI buttons still use the whole date</span>
        @else
          <strong>Night run filter not valid. No rows shown.</strong>
        @endif
        <span>· <a href="{{ $nightClearUrl }}" class="text-blue-600 underline hover:text-blue-800">Show all rows</a></span>
      </div>
    @endif

    {{-- ✅ Pagination shown UNDER Page dropdown area (inside header) --}}
    @if(!empty($paginateOnlyWhenAll) && $paginateOnlyWhenAll)
      <div class="mt-2">
        {{ $records->withQueryString()->links() }}
      </div>
    @endif

    {{-- Column toggles (default unchecked) --}}
    <div class="flex items-center justify-end gap-4 text-sm mb-3 mt-2">
      <label class="inline-flex items-center gap-2">
        <input type="checkbox" id="toggleHistorical">
        Show Historical Logs
      </label>

      @if($showsStatusLogs)
        <label class="inline-flex items-center gap-2">
          <input type="checkbox" id="toggleStatusLogs">
          Show Status Logs
        </label>
      @endif
    </div>

    {{-- Download --}}
    @if($showsStatusLogs)
      <div class="flex items-center justify-end gap-3">
        @if($canSeeDownloadAll)
          <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" id="downloadAll">
            Download All (include CANNOT PROCEED, ODZ, etc.)
          </label>
        @endif

        <a href="#" id="downloadBtn" class="bg-gray-700 text-white px-4 py-2 rounded hover:bg-gray-800">
          Download
        </a>
      </div>
    @endif

    @if(session('error'))
      <div class="bg-red-100 text-red-700 border border-red-400 p-3 rounded mt-2">
        {{ session('error') }}
      </div>
    @endif
  </div>

  {{-- Table Head --}}
  <table class="table-fixed w-full border text-sm">
    <thead class="bg-gray-100 text-left">
      <tr>
        <th class="border p-2" style="width: 10%">FULL NAME</th>
        <th class="border p-2" style="width: 10%">PHONE NUMBER</th>
        <th class="border p-2" style="width: 10%">ADDRESS</th>
        <th class="border p-2" style="width: 8%">PROVINCE</th>
        <th class="border p-2" style="width: 8%">CITY</th>
        <th class="border p-2" style="width: 8%">BARANGAY</th>
        <th class="border p-2" style="width: 8%">STATUS</th>
        @if($canEditItemAndCod)
          <th class="border p-2" style="width: 8%">ITEM NAME</th>
          <th class="border p-2" style="width: 8%">COD</th>
        @endif
        <th class="border p-2" style="width: 20%">CUSTOMER DETAILS</th>

        <th class="border p-2 col-historical" style="width: 10%">HISTORICAL LOGS</th>

        @if($showsStatusLogs)
          <th class="border p-2 col-statuslogs" style="width: 10%">STATUS LOGS</th>
        @endif
      </tr>
    </thead>
  </table>

  <div class="h-[0px]"></div>

  <div id="table-body-wrapper" class="px-4">
    <table class="table-fixed w-full border text-sm" id="table-body">
      <tbody>
        @foreach($records as $record)
          @php
            // Ang mga pulang cell ay mula sa code (spec 322: ang ADDRESS ay pula sa code na may "Address Line").
            $redCells = \App\Services\AddressLineCode::red($record['APP SCRIPT CHECKER'] ?? '');
            $shouldHighlight = fn ($field) => in_array($field, $redCells, true);
            $rowClass = ($record->STATUS === 'CANNOT PROCEED') ? 'bg-red-500' : '';
          @endphp

          <tr class="{{ $rowClass }}" data-id="{{ $record->id }}">
            @foreach(['FULL NAME','PHONE NUMBER','ADDRESS','PROVINCE','CITY','BARANGAY','STATUS','ITEM_NAME','COD'] as $field)
              @if (in_array($field, ['ITEM_NAME', 'COD']) && !$canEditItemAndCod)
                @continue
              @endif

              @php
                $editFlag = match($field) {
                  'FULL NAME' => $record->edited_full_name ?? false,
                  'PHONE NUMBER' => $record->edited_phone_number ?? false,
                  'ADDRESS' => $record->edited_address ?? false,
                  'PROVINCE' => $record->edited_province ?? false,
                  'CITY' => $record->edited_city ?? false,
                  'BARANGAY' => $record->edited_barangay ?? false,
                  'ITEM_NAME' => $record->edited_item_name ?? false,
                  'COD' => $record->edited_cod ?? false,
                  default => false
                };

                $finalClass = 'editable-input auto-resize w-full px-2 py-1 border rounded text-sm';
                $customStyle = '';

                if ($editFlag) {
                  $customStyle = 'background-color: #00ff00;';
                } elseif ($shouldHighlight($field)) {
                  $finalClass .= ' bg-red-200';
                }

                $columnWidth = match($field) {
                  'PROVINCE','CITY','BARANGAY','STATUS','ITEM_NAME','COD' => '8%',
                  default => '10%',
                };
              @endphp

              <td class="border p-1 align-top" style="width: {{ $columnWidth }}">
                @if($field === 'STATUS')
                  <select data-id="{{ $record->id }}" data-field="{{ $field }}" class="editable-input w-full px-2 py-1 border rounded text-sm">
                    <option value="">—</option>
                    @foreach(['PROCEED','CANNOT PROCEED','ODZ'] as $option)
                      <option value="{{ $option }}" @selected(($record[$field] ?? '') === $option)>{{ $option }}</option>
                    @endforeach
                  </select>
                @else
                  <textarea
                    data-id="{{ $record->id }}"
                    data-field="{{ $field }}"
                    class="{{ $finalClass }}"
                    style="{{ $customStyle }}"
                    oninput="autoResize(this)"
                  >{{ $record[$field] ?? '' }}</textarea>
                @endif
              </td>
            @endforeach

            {{-- CUSTOMER DETAILS --}}
            <td
              class="border p-2 text-gray-700 cursor-pointer all-user-input customer-details"
              style="width: 20%"
              onclick="expandAndHighlight(this)"
              data-brgy='@json($record->brgy_tokens ?? [])'
              data-city='@json($record->city_tokens ?? [])'
              data-prov='@json($record->prov_tokens ?? [])'
              data-fbname="{{ $record->fb_name ?? '' }}"
              data-orderid="{{ $record->id }}"
            >
              <span class="all-user-input-text">{{ $record['all_user_input'] }}</span>

              {{-- ✅ Pancake extra area (filled by JS) --}}
              <div class="pancake-extra hidden"></div>
              <div class="pancake-match hidden"></div>

              {{-- ✅ See more link (only if exists in pancake_conversations) --}}
              @if(!empty($record->has_pancake))
                <a href="#" class="see-more-link">See more</a>
              @endif
            </td>

            {{-- HIST LOGS: expand-only-once --}}
            <td class="border p-2 text-gray-700 log-cell col-historical" style="width: 10%" onclick="expandOnlyOnce(this)">
              <div class="log-content hist-log">
                {!! render_hist_logs($record['HISTORICAL LOGS'] ?? '') !!}
              </div>
            </td>

            {{-- STATUS LOGS: expand-only-once --}}
            @if($showsStatusLogs)
              <td class="border p-2 text-gray-700 log-cell col-statuslogs" style="width: 10%" onclick="expandOnlyOnce(this)">
                <div class="log-content status-log">
                  {!! render_status_logs($record->status_logs ?? '') !!}
                </div>
              </td>
            @endif
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

  {{-- ✅ Bottom pagination (ONLY when All pages) --}}
  @if(!empty($paginateOnlyWhenAll) && $paginateOnlyWhenAll)
    <div class="mt-6 px-4">
      {{ $records->withQueryString()->links() }}
    </div>
  @endif

  <script>
    function resetCheckerAndSubmit(form) {
      const checker = form.querySelector('select[name="checker"]');
      if (checker) checker.value = '';
      form.submit();
    }
  </script>

  {{-- ✅ Validate 1 --}}
  <script>
    document.getElementById('validate1-btn')?.addEventListener('click', function () {
      const statusEl = document.getElementById('validate1-status');
      statusEl.textContent = 'Validating (checker)...';
      statusEl.classList.remove('text-green-600', 'text-red-600');
      statusEl.classList.add('text-gray-600');

      const date = document.querySelector('input[name="date"]')?.value || '';
      const page = document.getElementById('pageHidden')?.value || '';

      // keep status_filter if user clicked TOTAL/PROCEED/etc pills
      const url = new URL(window.location.href);
      const statusFilter = url.searchParams.get('status_filter') || '';

      fetch("{{ route('macro_output.validate1') }}", {
        method: 'POST',
        headers: {
          'X-CSRF-TOKEN': '{{ csrf_token() }}',
          'Content-Type': 'application/json'
        },
        body: JSON.stringify({
          date: date,
          PAGE: page,
          status_filter: statusFilter
        })
      })
      .then(res => res.json())
      .then(data => {
        if (data.status === 'success') {
          // ✅ controller returns "updated" + breakdown
          const upd = data.updated ?? 0;
          const tofix = data.updated_to_fix ?? 0;
          const ok = data.updated_ok ?? 0;

          statusEl.textContent = `Updated: ${upd} (TO FIX: ${tofix}, OK: ${ok})`;
          statusEl.classList.remove('text-gray-600');
          statusEl.classList.add('text-green-600');

          // ✅ LIVE UPDATE badges
          if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();

          if (data.redirect_url) {
            window.location.href = data.redirect_url; // ✅ auto refresh to TO FIX
          }
        } else {
          statusEl.textContent = data.message || 'Validate 1 failed.';
          statusEl.classList.remove('text-gray-600');
          statusEl.classList.add('text-red-600');

          if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
        }
      })
      .catch(() => {
        statusEl.textContent = 'Validate 1 failed.';
        statusEl.classList.remove('text-gray-600');
        statusEl.classList.add('text-red-600');

        if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
      });
    });
  </script>

  {{-- ✅ Page dropdown JS (click shows all, typing filters) --}}
  <script>
    (function initPageDropdown() {
      const dd = document.getElementById('pageDd');
      if (!dd) return;

      const btn = document.getElementById('pageDdBtn');
      const panel = document.getElementById('pageDdPanel');
      const search = document.getElementById('pageDdSearch');
      const list = document.getElementById('pageDdList');
      const empty = document.getElementById('pageDdEmpty');
      const hidden = document.getElementById('pageHidden');
      const label = document.getElementById('pageDdLabel');

      function norm(s) {
        return (s || '')
          .toString()
          .toLowerCase()
          .normalize('NFD')
          .replace(/[\u0300-\u036f]/g, '')
          .trim();
      }

      function open() {
        dd.classList.add('open');
        btn.setAttribute('aria-expanded', 'true');

        // IMPORTANT: click open -> show ALL
        search.value = '';
        filter('');

        setTimeout(() => search.focus(), 0);
      }

      function close() {
        dd.classList.remove('open');
        btn.setAttribute('aria-expanded', 'false');
      }

      function filter(q) {
        const query = norm(q);
        let shown = 0;

        const items = Array.from(list.querySelectorAll('.page-dd-item'));
        items.forEach(item => {
          const text = norm(item.textContent);
          const isMatch = query === '' ? true : text.includes(query);
          item.style.display = isMatch ? 'block' : 'none';
          if (isMatch) shown++;
        });

        if (empty) {
          empty.classList.toggle('hidden', shown > 0);
        }
      }

      function selectValue(val, text) {
        hidden.value = val;
        label.textContent = (val === '' ? 'All' : text);

        // mark selected class
        list.querySelectorAll('.page-dd-item').forEach(i => i.classList.remove('selected'));
        const selectedEl = Array.from(list.querySelectorAll('.page-dd-item')).find(i => (i.dataset.value ?? '') === (val ?? ''));
        if (selectedEl) selectedEl.classList.add('selected');

        close();

        // Submit filters form
        const form = document.getElementById('filtersForm');
        if (form) resetCheckerAndSubmit(form);
      }

      btn.addEventListener('click', (e) => {
        e.preventDefault();
        if (dd.classList.contains('open')) close();
        else open();
      });

      search.addEventListener('input', () => filter(search.value));

      list.addEventListener('click', (e) => {
        const item = e.target.closest('.page-dd-item');
        if (!item) return;
        const val = item.dataset.value ?? '';
        selectValue(val, item.textContent.trim());
      });

      // close on outside click
      document.addEventListener('click', (e) => {
        if (!dd.classList.contains('open')) return;
        if (dd.contains(e.target)) return;
        close();
      });

      // close on ESC
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && dd.classList.contains('open')) close();
      });
    })();
  </script>

  <script>
    document.getElementById('downloadBtn')?.addEventListener('click', function (e) {
      e.preventDefault();
      const date = document.querySelector('input[name="date"]')?.value || '';
      const page = document.getElementById('pageHidden')?.value || '';
      const downloadAll = document.getElementById('downloadAll')?.checked;

      const params = new URLSearchParams();
      if (date) params.set('date', date);
      if (page) params.set('PAGE', page);
      if (downloadAll) params.set('download_all', '1');
{!! \App\Support\OrgChart\TeamFilter::onPage("      window.TeamFilter.ids().forEach(id => params.append('teams[]', id)); // spec 419: the picked teams\n") !!}
      window.location.href = "{{ route('macro_output.download') }}?" + params.toString();
    });
  </script>

  {{-- Column toggles (default unchecked) --}}
  <script>
    function setColumnHidden(selectorClass, hidden) {
      document.querySelectorAll('.' + selectorClass).forEach(el => {
        el.classList.toggle('col-hidden', !!hidden);
      });
    }

    function initColumnToggles() {
      const hist = document.getElementById('toggleHistorical');
      const stat = document.getElementById('toggleStatusLogs');

      setColumnHidden('col-historical', !hist.checked);
      if (stat) setColumnHidden('col-statuslogs', !stat.checked);

      hist.addEventListener('change', () => setColumnHidden('col-historical', !hist.checked));
      stat?.addEventListener('change', () => setColumnHidden('col-statuslogs', !stat.checked));
    }

    window.addEventListener('load', initColumnToggles);
  </script>

  {{-- ✅ Expand only once (no collapse on click) --}}
  <script>
    function expandOnlyOnce(cell) {
      if (!cell.classList.contains('expanded')) cell.classList.add('expanded');
    }
  </script>

  {{-- Editable save --}}
  <script>
    function autoResize(el) {
      el.style.height = 'auto';
      el.style.height = el.scrollHeight + 'px';
    }

    function quickTokens(raw, type) {
      let s = (raw || '').toString().trim();
      if (!s) return [];
      s = s.replace(/\u00A0/g, ' ').replace(/[(){}\[\]"“”'`]+/g, ' ');

      if (type === 'brgy') s = s.replace(/^(brgy\.?|barangay|bgy|brg)\s*/i, '');
      if (type === 'city') s = s.replace(/^(city\s+of|city|municipality\s+of|municipality|mun\.?)\s*/i, '');
      if (type === 'prov') s = s.replace(/^(province\s+of|prov\.?)\s*/i, '');

      const stop = new Set(['brgy','barangay','bgy','brg','city','of','province','prov','municipality','mun']);
      const parts = s.split(/[^0-9A-Za-zñÑ]+/).filter(Boolean);

      const uniq = {};
      for (const p of parts) {
        const t = (p || '').trim();
        if (!t) continue;
        const low = t.toLowerCase();
        if (stop.has(low)) continue;
        if (t.length === 1 && /^[0-9]$/.test(t)) continue;
        if (t.length < 2 && !/^\d{2,}$/.test(t)) continue;
        uniq[t] = true;
      }
      return Object.keys(uniq).sort((a,b) => b.length - a.length);
    }

    document.querySelectorAll('.editable-input').forEach(input => {
      if (input.tagName.toLowerCase() === 'textarea') autoResize(input);

      const handler = function () {
        const id = this.dataset.id;
        const field = this.dataset.field;
        const value = this.value;

        fetch('{{ route("macro_output.update_field") }}', {
          method: 'POST',
          headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Content-Type': 'application/json'
          },
          body: JSON.stringify({ id, field, value })
        })
        .then(res => res.json())
        .then(data => {
          if (data.status === 'success') {
            this.classList.remove('bg-red-200');
            this.classList.remove('validate-invalid');
            this.classList.add('bg-green-100');

            const row = this.closest('tr');

            // update tokens after editing
            if (row && (field === 'BARANGAY' || field === 'CITY' || field === 'PROVINCE')) {
              const cell = row.querySelector('.customer-details');
              if (cell) {
                if (field === 'BARANGAY') cell.dataset.brgy = JSON.stringify(quickTokens(value, 'brgy'));
                if (field === 'CITY') cell.dataset.city = JSON.stringify(quickTokens(value, 'city'));
                if (field === 'PROVINCE') cell.dataset.prov = JSON.stringify(quickTokens(value, 'prov'));
              }
            }

            // ✅ Only when STATUS changed: collapse logs (same row) + customer details
            if (field === 'STATUS' && row) {
              const userInputCell = row.querySelector('.customer-details.expanded');
              if (userInputCell) userInputCell.classList.remove('expanded');

              row.querySelectorAll('.log-cell.expanded').forEach(c => c.classList.remove('expanded'));
            }

            // ✅ LIVE UPDATE badges
            if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
          } else {
            this.classList.add('validate-invalid');
            if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
          }
        })
        .catch(() => {
          this.classList.add('validate-invalid');
          if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
        });
      };

      input.addEventListener('blur', handler);
      input.addEventListener('change', handler);
    });
  </script>

  {{-- Highlight logic --}}
  <script>
    function escapeRegExp(str) {
      return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    function highlightTokenInTextNode(textNode, token, className) {
      const text = textNode.nodeValue;
      if (!text || !text.trim()) return false;

      const re = new RegExp(
        `(^|[^\\p{L}\\p{N}])(${escapeRegExp(token)})(?=[^\\p{L}\\p{N}]|\\p{N}|$)`,
        'giu'
      );

      const matches = [...text.matchAll(re)];
      if (!matches.length) return false;

      const frag = document.createDocumentFragment();
      let lastIndex = 0;

      for (const m of matches) {
        const matchStart = m.index ?? 0;
        const prefix = m[1] ?? '';
        const tok = m[2] ?? '';
        const tokenStart = matchStart + prefix.length;

        if (matchStart > lastIndex) frag.appendChild(document.createTextNode(text.slice(lastIndex, matchStart)));
        if (prefix) frag.appendChild(document.createTextNode(prefix));

        const mark = document.createElement('mark');
        mark.className = className;
        mark.textContent = tok;
        frag.appendChild(mark);

        lastIndex = tokenStart + tok.length;
      }

      if (lastIndex < text.length) frag.appendChild(document.createTextNode(text.slice(lastIndex)));

      textNode.parentNode.replaceChild(frag, textNode);
      return true;
    }

    function highlightTokens(container, tokens, className) {
      if (!container || !tokens?.length) return;

      for (const token of tokens) {
        const walker = document.createTreeWalker(
          container,
          NodeFilter.SHOW_TEXT,
          {
            acceptNode(node) {
              if (!node.nodeValue || !node.nodeValue.trim()) return NodeFilter.FILTER_REJECT;
              if (node.parentElement && node.parentElement.closest('mark')) return NodeFilter.FILTER_REJECT;
              return NodeFilter.FILTER_ACCEPT;
            }
          }
        );

        const nodes = [];
        while (walker.nextNode()) nodes.push(walker.currentNode);
        nodes.forEach(n => highlightTokenInTextNode(n, token, className));
      }
    }

    // ✅ Updated: rebuild as BASE + EXTRA so we don't lose Pancake appended text
    function expandAndHighlight(cell) {
      if (!cell.classList.contains('expanded')) cell.classList.add('expanded');

      const span = cell.querySelector('.all-user-input-text');
      if (!span) return;

      // base text (original all_user_input)
      if (!span.dataset.baseText) span.dataset.baseText = span.textContent || '';

      const extraText = cell.dataset.extraText || '';
      const combined = extraText ? (span.dataset.baseText + "\n\n" + extraText) : span.dataset.baseText;

      span.textContent = combined;

      const brgyTokens = JSON.parse(cell.dataset.brgy || '[]');
      const cityTokens = JSON.parse(cell.dataset.city || '[]');
      const provTokens = JSON.parse(cell.dataset.prov || '[]');

      highlightTokens(span, brgyTokens, 'hl-brgy');
      highlightTokens(span, cityTokens, 'hl-city');
      highlightTokens(span, provTokens, 'hl-prov');
    }
  </script>

  {{-- ✅ OPTION B: Auto expand + highlight ALL user inputs on page load --}}
  <script>
    window.addEventListener('load', () => {
      document.querySelectorAll('.customer-details').forEach(cell => {
        expandAndHighlight(cell);
      });
    });
  </script>

  {{-- ✅ Pancake: See more loader --}}
  <script>
    function getCsrfToken() {
      return '{{ csrf_token() }}';
    }

    // ✅ Pancake: See more loader (customers_chat only, NOT appended)
    async function loadPancakeMore(cell, linkEl) {
      const fbName = (cell.dataset.fbname || '').trim();
      const orderId = parseInt(cell.dataset.orderid || '', 10);

      // ✅ load once guard (NEW FLAG)
      if (cell.dataset.pancakeLoaded === '1') {
        linkEl.textContent = 'Loaded';
        linkEl.style.pointerEvents = 'none';
        return;
      }

      linkEl.textContent = 'Loading...';
      linkEl.style.pointerEvents = 'none';

      try {
        const res = await fetch("{{ route('macro_output.pancake_more') }}", {
          method: 'POST',
          headers: {
            'X-CSRF-TOKEN': getCsrfToken(),
            'Content-Type': 'application/json'
          },
          // Order id ang ipinapadala: ang server ang kumukuha ng page, pangalan at PSID ng order.
          body: JSON.stringify(orderId ? { id: orderId } : { fb_name: fbName })
        });

        const data = await res.json();

        // ✅ Show ONLY customers_chat (controller should return chat-only in data.text)
        const chatOnly = (data && typeof data.text === 'string') ? data.text : '';

        const extraDiv = cell.querySelector('.pancake-extra');
        if (extraDiv) {
          extraDiv.classList.remove('hidden');
          extraDiv.textContent = chatOnly; // ✅ ONLY customers_chat
        }

        // Maliit na grey label kung paano tumugma ang chat (textContent, hindi HTML)
        const matchDiv = cell.querySelector('.pancake-match');
        if (matchDiv && data && data.found && typeof data.label === 'string') {
          matchDiv.classList.remove('hidden');
          matchDiv.textContent = data.label;
        }

        // ✅ mark loaded
        cell.dataset.pancakeLoaded = '1';

        linkEl.textContent = 'Loaded';
      } catch (e) {
        linkEl.textContent = 'See more';
        linkEl.style.pointerEvents = 'auto';

        const extraDiv = cell.querySelector('.pancake-extra');
        if (extraDiv) {
          extraDiv.classList.remove('hidden');
          extraDiv.textContent = '(Load failed)';
        }
      }
    }

    // ✅ Attach click handlers
    window.addEventListener('load', () => {
      document.querySelectorAll('.customer-details .see-more-link').forEach(link => {
        link.addEventListener('click', function (e) {
          e.preventDefault();
          e.stopPropagation();

          const cell = this.closest('.customer-details');
          if (!cell) return;

          // ✅ only load once (using pancakeLoaded flag)
          if (cell.dataset.pancakeLoaded === '1') {
            this.textContent = 'Loaded';
            this.style.pointerEvents = 'none';
            return;
          }

          loadPancakeMore(cell, this);
        });
      });
    });
  </script>

  {{-- Sticky offset --}}
  <script>
    function adjustTableBodyMargin() {
      const sticky = document.querySelector('.sticky-header');
      const fixed = document.getElementById('fixed-header');
      const bodyWrapper = document.getElementById('table-body-wrapper');

      if (sticky && fixed && bodyWrapper) {
        const totalOffset = sticky.offsetHeight + fixed.offsetHeight;
        bodyWrapper.style.marginTop = totalOffset + 'px';
      }
    }
    window.addEventListener('load', adjustTableBodyMargin);
    window.addEventListener('resize', adjustTableBodyMargin);
  </script>

  {{-- ✅ Validation helpers (FULL NAME rules + move-to-top) --}}
  <script>
    function isValidFullName(v) {
      const s = (v ?? '').toString();
      if (s.trim() === '') return true; // blank = allowed
      return /^[\p{L}\s\.,\-']+$/u.test(s);
    }

    function clearValidateMarks() {
  document.querySelectorAll('.validate-invalid').forEach(el => el.classList.remove('validate-invalid'));
  document.querySelectorAll('.validate-warn').forEach(el => el.classList.remove('validate-warn'));
}

function markInvalid(id, field) {
  const el = document.querySelector(`[data-id="${id}"][data-field="${field}"]`);
  if (!el) return;

  // 🔴 invalid always wins
  el.classList.remove('validate-warn');
  el.classList.add('validate-invalid');
}

function markWarn(id, field) {
  const el = document.querySelector(`[data-id="${id}"][data-field="${field}"]`);
  if (!el) return;

  // if already invalid, don't overwrite
  if (el.classList.contains('validate-invalid')) return;

  // optional: wag i-orange pag edited green (para di matabunan)
  const styleAttr = (el.getAttribute('style') || '').toLowerCase();
  const isEditedGreenInline = styleAttr.includes('#00ff00');
  const isEditedGreenClass = el.classList.contains('bg-green-100');

  if (isEditedGreenInline || isEditedGreenClass) return;

  el.classList.add('validate-warn');
}


    function moveRowsWithIssuesToTop(invalidIdsSet) {
      const tbody = document.querySelector('#table-body tbody');
      if (!tbody) return;

      const rows = Array.from(tbody.querySelectorAll('tr[data-id]'));
      if (!rows.length) return;

      const invalidRows = [];
      const okRows = [];

      rows.forEach(r => {
        const id = r.getAttribute('data-id');
        if (invalidIdsSet.has(String(id))) invalidRows.push(r);
        else okRows.push(r);
      });

      const frag = document.createDocumentFragment();
      invalidRows.forEach(r => frag.appendChild(r));
      okRows.forEach(r => frag.appendChild(r));
      tbody.appendChild(frag);
    }
  </script>

  {{-- Validate --}}
  <script>
    document.getElementById('validate-btn')?.addEventListener('click', function () {
      const statusEl = document.getElementById('validate-status');
      statusEl.textContent = 'Validating...';
      statusEl.classList.remove('text-green-600', 'text-red-600');
      statusEl.classList.add('text-gray-600');

      clearValidateMarks();

      const rows = Array.from(document.querySelectorAll('tr[data-id]'));
      const ids = rows
        .filter(row => row.querySelector('[data-field="STATUS"]')?.value !== 'CANNOT PROCEED')
        .map(row => row.dataset.id);

      fetch("{{ route('macro_output.validate') }}", {
        method: 'POST',
        headers: {
          'X-CSRF-TOKEN': '{{ csrf_token() }}',
          'Content-Type': 'application/json'
        },
        body: JSON.stringify({ ids })
      })
      .then(res => res.json())
      .then(results => {
        let errorCount = 0;
        const invalidRowIds = new Set();

        results.forEach(result => {
          const id = String(result.id);
          if (!result.invalid_fields) return;

          let rowHasIssue = false;

          Object.keys(result.invalid_fields).forEach(field => {
            if (result.invalid_fields[field]) {
              errorCount++;
              rowHasIssue = true;
              markInvalid(id, field);
            }
          });

          if (rowHasIssue) invalidRowIds.add(id);
        });

        rows.forEach(row => {
          const id = String(row.dataset.id || '');
          if (!id) return;

          const status = row.querySelector('[data-field="STATUS"]')?.value || '';
          if (status === 'CANNOT PROCEED') return;

          const fullNameEl = row.querySelector('[data-field="FULL NAME"]');
          if (!fullNameEl) return;

          const fullNameVal = (fullNameEl.value ?? fullNameEl.textContent ?? '').toString();
          if (!isValidFullName(fullNameVal)) {
            errorCount++;
            invalidRowIds.add(id);
            markInvalid(id, 'FULL NAME');
          }
        });

        if (invalidRowIds.size > 0) {
          moveRowsWithIssuesToTop(invalidRowIds);
        }

        statusEl.textContent = errorCount > 0 ? `${errorCount} cell(s) with issues` : 'All good! ✅';
        statusEl.classList.remove('text-gray-600');
        statusEl.classList.add(errorCount > 0 ? 'text-red-600' : 'text-green-600');

        if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
      })
      .catch(() => {
        statusEl.textContent = 'Validation failed.';
        statusEl.classList.remove('text-gray-600');
        statusEl.classList.add('text-red-600');

        if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
      });
    });
  </script>

  {{-- Item checker --}}
  {{-- Item checker (RED = invalid_fields, ORANGE = warn_fields) --}}
<script>
  document.getElementById('itemCheckerBtn')?.addEventListener('click', async function () {
    const statusEl = document.getElementById('item-checker-status');
    statusEl.textContent = 'Checking...';
    statusEl.classList.remove('text-green-600', 'text-red-600', 'text-yellow-700');
    statusEl.classList.add('text-gray-600');

    clearValidateMarks();

    const rows = Array.from(document.querySelectorAll('tr[data-id]'));
    const ids = rows
      .filter(row => row.querySelector('[data-field="STATUS"]')?.value !== 'CANNOT PROCEED')
      .map(row => row.getAttribute('data-id'))
      .filter(Boolean);

    const response = await fetch('/macro_output/validate-items', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': '{{ csrf_token() }}',
      },
      body: JSON.stringify({ ids }),
    });

    const results = await response.json();

    let invalidCount = 0; // 🔴 hard invalid only
    let warnCount = 0;    // 🟧 shop-details mismatch only
    const invalidRowIds = new Set();

    results.forEach(result => {
      const id = String(result.id);
      const invalid = result.invalid_fields || {};
      const warn = result.warn_fields || {};

      let rowHasInvalid = false;

      // ITEM_NAME
      if (invalid.ITEM_NAME) {
        markInvalid(id, 'ITEM_NAME');
        invalidCount++;
        rowHasInvalid = true;
      } else if (warn.ITEM_NAME) {
        markWarn(id, 'ITEM_NAME');
        warnCount++;
      }

      // COD
      if (invalid.COD) {
        markInvalid(id, 'COD');
        invalidCount++;
        rowHasInvalid = true;
      } else if (warn.COD) {
        markWarn(id, 'COD');
        warnCount++;
      }

      if (rowHasInvalid) invalidRowIds.add(id);
    });

    // move ONLY invalid to top (warning stays where it is)
    if (invalidRowIds.size > 0) {
      moveRowsWithIssuesToTop(invalidRowIds);
    }

    // status text
    statusEl.classList.remove('text-gray-600');
    if (invalidCount > 0) {
      statusEl.textContent = `${invalidCount} item/cod field(s) need fixing`;
      statusEl.classList.add('text-red-600');
    } else if (warnCount > 0) {
      statusEl.textContent = `No invalids ✅ (${warnCount} warning(s) from shop details)`;
      statusEl.classList.add('text-yellow-700');
    } else {
      statusEl.textContent = 'All good! ✅';
      statusEl.classList.add('text-green-600');
    }

    if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
  });
</script>


  {{-- ✅ LIVE BADGES: fetch + debounce + polling --}}
  <script>
    const validatedSummaryUrl = "{{ route('macro_output.validated_summary') }}";
    let _validatedTimer = null;

    async function refreshValidatedBadges() {
      const date = document.querySelector('input[name="date"]')?.value || '';
      const page = document.getElementById('pageHidden')?.value || '';

      const vb = document.getElementById('validated-badge');
      const pb = document.getElementById('proceed-ok-badge');

      if (!vb || !pb) return;

      try {
        const params = new URLSearchParams();
        if (date) params.set('date', date);
        if (page) params.set('PAGE', page);

        const res = await fetch(validatedSummaryUrl + '?' + params.toString(), {
          headers: { 'Accept': 'application/json' }
        });

        const data = await res.json();

        vb.textContent = data.validated ?? 'NO';
        pb.textContent = `${data.proceed_ok ?? 0}/${data.proceed_total ?? 0}`;

        vb.classList.remove('bg-gray-200','bg-green-200','bg-red-200');
        vb.classList.add((data.validated === 'YES') ? 'bg-green-200' : 'bg-red-200');

        pb.classList.remove('bg-gray-200','bg-green-200','bg-red-200');
        if ((data.proceed_total ?? 0) <= 0) {
          pb.classList.add('bg-gray-200');
        } else {
          pb.classList.add((data.proceed_ok === data.proceed_total) ? 'bg-green-200' : 'bg-red-200');
        }

      } catch (e) {
        vb.textContent = 'NO';
        vb.classList.remove('bg-gray-200','bg-green-200');
        vb.classList.add('bg-red-200');

        pb.textContent = '0/0';
        pb.classList.remove('bg-gray-200','bg-green-200');
        pb.classList.add('bg-gray-200');
      }
    }

    function scheduleRefreshValidatedBadges() {
      clearTimeout(_validatedTimer);
      _validatedTimer = setTimeout(refreshValidatedBadges, 350);
    }

    window.addEventListener('load', () => {
      refreshValidatedBadges();

      setInterval(() => {
        if (!document.hidden) refreshValidatedBadges();
      }, 5000);
    });

    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) refreshValidatedBadges();
    });
  </script>

  {{-- ═══ WHITELISTED BADGE INDICATOR (always active for all users) ═══ --}}
  <script>
    // Override clearValidateMarks to also remove whitelist badges
    const _origClearValidateMarks = clearValidateMarks;
    clearValidateMarks = function() {
      _origClearValidateMarks();
      document.querySelectorAll('.phone-whitelisted-badge').forEach(el => el.remove());
      document.querySelectorAll('.fbname-blacklisted-badge').forEach(el => el.remove());
      document.querySelectorAll('.keyword-blacklisted-badge').forEach(el => el.remove());
    };

    // After validate results, add whitelisted/blacklisted badges
    function addWhitelistedBadges(results) {
      results.forEach(result => {
        const id = String(result.id);

        // Phone whitelisted badge
        if (result.phone_whitelisted) {
          const phoneEl = document.querySelector(`[data-id="${id}"][data-field="PHONE NUMBER"]`);
          if (phoneEl && !phoneEl.parentElement.querySelector('.phone-whitelisted-badge')) {
            const badge = document.createElement('span');
            badge.className = 'phone-whitelisted-badge';
            badge.textContent = 'Whitelisted';
            badge.title = 'This phone number is whitelisted — duplicate check skipped';
            phoneEl.parentElement.appendChild(badge);
          }
        }

        // FB Name blacklisted badge
        if (result.fbname_blacklisted) {
          const row = document.querySelector(`tr[data-id="${id}"]`);
          const customerCell = row?.querySelector('.customer-details');
          if (customerCell && !customerCell.querySelector('.fbname-blacklisted-badge')) {
            const badge = document.createElement('span');
            badge.className = 'fbname-blacklisted-badge';
            badge.style.cssText = 'display:inline-block;font-size:9px;background:#fef2f2;color:#dc2626;padding:1px 6px;border-radius:4px;margin-left:6px;font-weight:600;border:1px solid #fecaca;';
            badge.textContent = 'Blacklisted FB';
            badge.title = 'This FB name is blacklisted';
            customerCell.appendChild(badge);
          }
        }

        // Keyword blacklisted badge
        if (result.keyword_blacklisted) {
          const row = document.querySelector(`tr[data-id="${id}"]`);
          const customerCell = row?.querySelector('.customer-details');
          if (customerCell && !customerCell.querySelector('.keyword-blacklisted-badge')) {
            const badge = document.createElement('span');
            badge.className = 'keyword-blacklisted-badge';
            badge.style.cssText = 'display:inline-block;font-size:9px;background:#fff7ed;color:#ea580c;padding:1px 6px;border-radius:4px;margin-left:6px;font-weight:600;border:1px solid #fed7aa;';
            badge.textContent = 'Keyword: ' + (result.matched_keyword || '?');
            badge.title = 'Blacklisted keyword found in customer input: ' + (result.matched_keyword || '');
            customerCell.appendChild(badge);
          }
        }
      });
    }

    // Monkey-patch validate button to also call addWhitelistedBadges
    (function() {
      const btn = document.getElementById('validate-btn');
      if (!btn) return;

      const newBtn = btn.cloneNode(true);
      btn.parentNode.replaceChild(newBtn, btn);

      newBtn.addEventListener('click', function () {
        const statusEl = document.getElementById('validate-status');
        statusEl.textContent = 'Validating...';
        statusEl.classList.remove('text-green-600', 'text-red-600');
        statusEl.classList.add('text-gray-600');

        clearValidateMarks();

        const rows = Array.from(document.querySelectorAll('tr[data-id]'));
        const ids = rows
          .filter(row => row.querySelector('[data-field="STATUS"]')?.value !== 'CANNOT PROCEED')
          .map(row => row.dataset.id);

        fetch("{{ route('macro_output.validate') }}", {
          method: 'POST',
          headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Content-Type': 'application/json'
          },
          body: JSON.stringify({ ids })
        })
        .then(res => res.json())
        .then(results => {
          let errorCount = 0;
          const invalidRowIds = new Set();

          results.forEach(result => {
            const id = String(result.id);
            if (!result.invalid_fields) return;
            let rowHasIssue = false;
            Object.keys(result.invalid_fields).forEach(field => {
              if (result.invalid_fields[field]) {
                errorCount++;
                rowHasIssue = true;
                markInvalid(id, field);
              }
            });
            if (rowHasIssue) invalidRowIds.add(id);
          });

          rows.forEach(row => {
            const id = String(row.dataset.id || '');
            if (!id) return;
            const status = row.querySelector('[data-field="STATUS"]')?.value || '';
            if (status === 'CANNOT PROCEED') return;
            const fullNameEl = row.querySelector('[data-field="FULL NAME"]');
            if (!fullNameEl) return;
            const fullNameVal = (fullNameEl.value ?? fullNameEl.textContent ?? '').toString();
            if (!isValidFullName(fullNameVal)) {
              errorCount++;
              invalidRowIds.add(id);
              markInvalid(id, 'FULL NAME');
            }
          });

          addWhitelistedBadges(results);

          if (invalidRowIds.size > 0) {
            moveRowsWithIssuesToTop(invalidRowIds);
          }

          statusEl.textContent = errorCount > 0 ? `${errorCount} cell(s) with issues` : 'All good! ✅';
          statusEl.classList.remove('text-gray-600');
          statusEl.classList.add(errorCount > 0 ? 'text-red-600' : 'text-green-600');

          if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
        })
        .catch(() => {
          statusEl.textContent = 'Validation failed.';
          statusEl.classList.remove('text-gray-600');
          statusEl.classList.add('text-red-600');
          if (typeof scheduleRefreshValidatedBadges === 'function') scheduleRefreshValidatedBadges();
        });
      });
    })();
  </script>

  @if(!empty($canUseAiChecker))
  {{-- ─── AI Checker (CHECKER_11_1 PHP port) UI ───────────────────────────
       Wrapped sa @if($canUseAiChecker) — only CEO / Marketing / Marketing - OIC
       see/use this. Other roles: walang button, walang sticky bar, walang
       per-row 🤖 AI Fix button (JS doesn't run). --}}
  <style>
    /* Green flash sa cells na in-update ng AI Fix per-row button */
    .ai-just-updated {
      animation: aiPulse 2.5s ease-out;
      background-color: #bbf7d0 !important; /* tailwind green-200 */
    }
    @keyframes aiPulse {
      0%   { background-color: #4ade80; box-shadow: 0 0 0 3px rgba(74,222,128,0.6); }
      40%  { background-color: #bbf7d0; box-shadow: 0 0 0 2px rgba(74,222,128,0.3); }
      100% { background-color: #ecfdf5; box-shadow: 0 0 0 0 rgba(74,222,128,0); }
    }
    /* Row currently being processed by the batch loop — yellow highlight */
    tr.ai-row-current {
      background-color: #fef3c7 !important; /* tailwind yellow-100 */
      box-shadow: inset 0 0 0 2px #f59e0b;  /* yellow-500 ring */
    }
    /* Per-row button states */
    .ai-fix-row-btn.queued    { background-color: #cbd5e1 !important; color: #475569 !important; }
    .ai-fix-row-btn.fixing    { background-color: #f59e0b !important; color: #fff !important; }
    .ai-fix-row-btn.done      { background-color: #16a34a !important; color: #fff !important; }
    .ai-fix-row-btn.partial   { background-color: #ca8a04 !important; color: #fff !important; }
    .ai-fix-row-btn.fail      { background-color: #dc2626 !important; color: #fff !important; }
    @keyframes aiSpin { to { transform: rotate(360deg); } }
    .ai-spin { display: inline-block; animation: aiSpin 1s linear infinite; }
  </style>

  {{-- Sticky top bar (replaces modal — table stays visible behind) --}}
  <div id="aiCheckerBar"
       class="hidden fixed lk-content-x bottom-0 z-[60] bg-white border-t-2 border-red-500 shadow-lg px-4 py-2">
    <div class="max-w-7xl mx-auto flex items-center gap-3 text-sm">
      <span id="aiBarTitle" class="font-bold text-red-700">🤖 AI Checker</span>
      <span id="aiBarCounts" class="text-slate-700 font-mono">0 / 0</span>
      <span class="text-slate-300">·</span>
      <span class="text-green-700">✅ <span id="aiBarFixed">0</span></span>
      <span class="text-yellow-700">⚠ <span id="aiBarPartial">0</span></span>
      <span class="text-red-700">❌ <span id="aiBarFailed">0</span></span>
      <span class="text-slate-300">·</span>
      <span id="aiBarEta" class="text-slate-500 text-xs">starting…</span>
      <span class="text-slate-300">·</span>
      <span id="aiBarCurrent" class="text-slate-800 text-xs font-mono truncate max-w-[380px]" title="Kasalukuyang row"></span>

      {{-- Inline progress bar --}}
      <div class="flex-1 mx-2 bg-slate-200 rounded-full h-2 min-w-[100px]">
        <div id="aiBarProgress" class="bg-red-600 h-2 rounded-full transition-all" style="width:0%"></div>
      </div>

      <button type="button" id="aiBarPauseBtn"
              class="bg-amber-500 hover:bg-amber-600 text-white text-xs font-semibold px-3 py-1 rounded"
              title="Halt after current row. Pwede ka pa mag-Continue.">
        ⏸ Pause
      </button>
      <button type="button" id="aiBarContinueBtn"
              class="hidden bg-green-600 hover:bg-green-700 text-white text-xs font-semibold px-3 py-1 rounded"
              title="Resume from where paused.">
        ▶ Continue
      </button>
      <button type="button" id="aiBarStopBtn"
              class="bg-red-600 hover:bg-red-700 text-white text-xs font-semibold px-3 py-1 rounded"
              title="Cancel completely. Remaining rows hindi na ma-process.">
        ✕ Stop
      </button>
      <button type="button" id="aiBarRefreshBtn"
              class="hidden bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold px-3 py-1 rounded">
        Refresh
      </button>
      <button type="button" id="aiBarCloseBtn"
              class="text-slate-400 hover:text-slate-700 text-lg leading-none px-1">
        &times;
      </button>
    </div>
  </div>

  <script>
    (function () {
      const URL_COUNT   = "{{ route('macro_checker.count') }}";
      const URL_START   = "{{ route('macro_checker.start') }}";
      const URL_RUN_ROW = "{{ url('/encoder/checker_1/ai-checker/run-row') }}"; // + /{id}
      const URL_ROW_STATE = "{{ url('/encoder/checker_1/ai-checker/row-state') }}"; // + /{id} — recovery pag nag-timeout
      const CSRF        = "{{ csrf_token() }}";
      const AI_UI       = "{{ config('services.openai.ai_checker_ui', 'both') }}"; // both | astra | classic

      // Toolbar button + count
      const btn     = document.getElementById('aiCheckerBtn');
      const countEl = document.getElementById('aiCheckerCount');
      const btnAstra     = document.getElementById('astraCheckBtn');   // ✨ Astra Check (batch)
      const countElAstra = document.getElementById('astraCheckCount');
      const scopeAstra   = document.getElementById('astraScope');       // incomplete | blank
      const astraScope   = () => (scopeAstra && scopeAstra.value === 'blank') ? 'blank' : 'incomplete';
      let   currentEngine = 'classic';                                 // aling per-row button ang ia-update ng batch

      // Sticky top bar elements
      const bar           = document.getElementById('aiCheckerBar');
      const barCounts     = document.getElementById('aiBarCounts');
      const barFixed      = document.getElementById('aiBarFixed');
      const barPartial    = document.getElementById('aiBarPartial');
      const barFailed     = document.getElementById('aiBarFailed');
      const barEta        = document.getElementById('aiBarEta');
      const barTitle      = document.getElementById('aiBarTitle');
      const barCurrent    = document.getElementById('aiBarCurrent');
      const barProgress   = document.getElementById('aiBarProgress');
      const barPauseBtn   = document.getElementById('aiBarPauseBtn');
      const barContinueBtn= document.getElementById('aiBarContinueBtn');
      const barStopBtn    = document.getElementById('aiBarStopBtn');
      const barRefreshBtn = document.getElementById('aiBarRefreshBtn');
      const barCloseBtn   = document.getElementById('aiBarCloseBtn');

      // Batch state (frontend-driven, no backend job)
      let stopFlag  = false;   // hard cancel — exits loop, can't resume
      let pauseFlag = false;   // soft pause — loop waits, can resume
      let running   = false;

      // Build the count URL with current filter context (date, PAGE).
      function filterQuery() {
        const qs = new URLSearchParams();
        const u = new URL(window.location.href);
        const date = u.searchParams.get('date') || '';
        const page = u.searchParams.get('PAGE') || '';
        if (date) qs.set('date', date);
        if (page) qs.set('PAGE', page);
        return qs.toString();
      }

      async function refreshCount() {
        try {
          const r = await fetch(`${URL_COUNT}?${filterQuery()}`, { headers: { 'Accept': 'application/json' } });
          if (!r.ok) throw new Error('HTTP ' + r.status);
          const j = await r.json();
          if (j.ok) {
            const n = Number(j.count || 0);
            countEl.textContent = '(' + n + ')';
            btn.disabled = (n === 0) || running;
            if (btnAstra) {
              if (astraScope() === 'blank') {
                const r2 = await fetch(`${URL_COUNT}?${filterQuery()}&scope=blank`, { headers: { 'Accept': 'application/json' } });
                const j2 = await r2.json();
                const n2 = Number((j2 && j2.count) || 0);
                countElAstra.textContent = '(' + n2 + ')'; btnAstra.disabled = (n2 === 0) || running;
              } else {
                countElAstra.textContent = '(' + n + ')'; btnAstra.disabled = (n === 0) || running;
              }
            }
            btn.title = n > 0
              ? `Run AI Checker on ${n} pending row(s).`
              : 'No blank rows in current view. Filter to a date with pending rows.';
          }
        } catch (e) {
          countEl.textContent = '(err)';
          btn.disabled = true;
          if (btnAstra) { countElAstra.textContent = '(err)'; btnAstra.disabled = true; }
        }
      }

      // ── Timeout-safe JSON + recovery ─────────────────────────────────
      // Kapag HTML (hal. 504 ng nginx) ang bumalik sa halip na JSON, huwag mag-crash ng 'Unexpected token' — markahan na notJson.
      async function safeJson(r) {
        const txt = await r.text();
        try { return JSON.parse(txt); }
        catch (e) { return { ok: false, notJson: true, error: 'HTTP ' + r.status + ' — hindi JSON ang sagot (timeout ng server?)' }; }
      }
      // Tumatakbo pa ang server kahit nag-timeout ang browser: hintayin hanggang 2 minuto at kunin ang bagong estado ng row.
      async function recoverRow(id, startedAt) {
        for (let i = 0; i < 8; i++) {
          await new Promise(res => setTimeout(res, 15000));
          try {
            const r = await fetch(`${URL_ROW_STATE}/${encodeURIComponent(id)}`, { headers: { 'Accept': 'application/json' } });
            const j = await safeJson(r);
            if (j.ok && j.row && Number(j.updated_at_ms || 0) >= startedAt - 5000) {
              return { ok: true, row: j.row, result: { final_code: j.row['APP SCRIPT CHECKER'] || '—', all_filled: j.all_filled !== false }, recovered: true };
            }
          } catch (e) {}
        }
        return null;
      }

      // ── Sticky bar helpers ────────────────────────────────────────────
      // Ipakita kung ALING row ang pinoproseso: #id · pangalan · page, o "nasa ibang page" kung wala sa screen
      function setBarCurrent(id, rowData, code) {
        if (!barCurrent) return;
        const tr = document.querySelector(`tr[data-id="${id}"]`);
        const name = (rowData && rowData['FULL NAME']) || tr?.querySelector('[data-field="FULL NAME"]')?.value || '';
        const page = tr?.querySelector('[data-field="PAGE"]')?.value || '';
        barCurrent.textContent = (code ? code + ' ' : '⏳ ') + '#' + id + (name ? ' · ' + name : '') + (page ? ' · ' + page : '') + (tr ? '' : ' (nasa ibang page)');
      }
      function showBar() { bar.classList.remove('hidden'); document.body.style.paddingBottom = '60px'; }
      function hideBar() { bar.classList.add('hidden'); document.body.style.paddingBottom = ''; }

      function updateBar(state) {
        const { total, processed, fixed, partial, failed, startedAt } = state;
        const pct = total > 0 ? Math.round(processed / total * 100) : 0;
        barCounts.textContent = `${processed} / ${total}`;
        barFixed.textContent = fixed;
        barPartial.textContent = partial;
        barFailed.textContent = failed;
        barProgress.style.width = pct + '%';

        // ETA: avg time per row × remaining rows
        if (processed > 0 && processed < total && startedAt) {
          const elapsedMs = Date.now() - startedAt;
          const avgPerRowMs = elapsedMs / processed;
          const remainingMs = avgPerRowMs * (total - processed);
          barEta.textContent = `${pct}% · ETA ${formatDuration(remainingMs)}`;
        } else if (processed === total) {
          barEta.textContent = `${pct}% · done`;
        }
      }

      function formatDuration(ms) {
        const sec = Math.round(ms / 1000);
        if (sec < 60) return sec + 's';
        const min = Math.floor(sec / 60);
        const rem = sec % 60;
        return `${min}m ${rem}s`;
      }

      // ── Per-row button state helpers ──────────────────────────────────
      function setRowButtonState(id, state, label) {
        const tr = document.querySelector(`tr[data-id="${id}"]`);
        if (!tr) return;
        const b = tr.querySelector(currentEngine === 'astra' ? '.ai-fix-row-btn.astra' : '.ai-fix-row-btn:not(.astra)') || tr.querySelector('.ai-fix-row-btn');
        if (!b) return;
        b.classList.remove('queued', 'fixing', 'done', 'partial', 'fail');
        b.classList.add(state);
        if (state === 'fixing') {
          tr.classList.add('ai-row-current');
          b.innerHTML = '<span class="ai-spin">⏳</span> Fixing…';
          b.disabled = true;
          // Auto-scroll the current row into view so user can watch it
          tr.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else {
          tr.classList.remove('ai-row-current');
          b.innerHTML = label;
          b.disabled = state === 'queued';
        }
      }

      // ── Main batch loop (sequential, frontend-driven) ─────────────────
      async function startBatch(engine) {
        engine = (engine === 'astra') ? 'astra' : 'classic';
        currentEngine = engine;
        const isAstra = engine === 'astra';
        const n = parseInt(((isAstra ? countElAstra : countEl).textContent.match(/\d+/) || [0])[0], 10);
        if (n === 0) { alert('Walang rows na pwedeng i-process.'); return; }
        const est = isAstra ? Math.round(n * 10) : Math.round(n * 3);
        const scopeLabel = isAstra ? (astraScope() === 'blank' ? ' · saklaw: LAHAT ng walang STATUS' : ' · saklaw: incomplete lang') : '';
        if (!confirm(`Process ${n} row(s) sa ${isAstra ? '✨ Astra Check' : '🤖 AI Checker'}${scopeLabel}?\n\nIsa-isa lang yan — same behavior ng per-row ${isAstra ? 'Astra Fix' : 'AI Fix'} button, sequential.\nEst. cost: ~₱${est} (${isAstra ? 'gpt-6-astra + web search + J&T list, ~₱8–12/row' : 'gpt-5.2 + web search, ~₱2–3/row'}).`)) return;

        running = true;
        stopFlag = false;
        btn.disabled = true;
        if (btnAstra) btnAstra.disabled = true;

        // Step 1: resolve the list of IDs to process
        let ids = [];
        let batchId = null;   // galing sa start() — para magrupo ang per-batch logs
        try {
          const body = new URLSearchParams(filterQuery());
          if (isAstra) body.set('scope', astraScope());
          const r = await fetch(URL_START, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
          });
          const j = await r.json();
          if (!r.ok || !j.ok) {
            alert('Failed to start: ' + (j.error || ('HTTP ' + r.status)));
            running = false; btn.disabled = false; if (btnAstra) btnAstra.disabled = false;
            return;
          }
          ids = j.ids || [];
          batchId = j.batch_id || null;
          // Unahin ang mga row na nasa screen ngayon (page na ito), tapos ang nasa ibang page
          const inDom = new Set(Array.from(document.querySelectorAll('tr[data-id]')).map(tr => String(tr.getAttribute('data-id'))));
          ids = ids.filter(x => inDom.has(String(x))).concat(ids.filter(x => !inDom.has(String(x))));
          if (barTitle) barTitle.textContent = isAstra ? '✨ Astra Check' : '🤖 AI Checker';
          if (barCurrent) barCurrent.textContent = '';
        } catch (e) {
          alert('Failed to start: ' + e.message);
          running = false; btn.disabled = false; if (btnAstra) btnAstra.disabled = false;
          return;
        }

        if (ids.length === 0) {
          alert('No rows to process.');
          running = false; btn.disabled = false; if (btnAstra) btnAstra.disabled = false;
          return;
        }

        // Step 2: show sticky bar + mark all target rows as queued
        showBar();
        barPauseBtn.classList.remove('hidden');
        barContinueBtn.classList.add('hidden');
        barStopBtn.classList.remove('hidden');
        barRefreshBtn.classList.add('hidden');
        barPauseBtn.disabled = false;
        barStopBtn.disabled = false;

        const state = { total: ids.length, processed: 0, fixed: 0, partial: 0, failed: 0, startedAt: Date.now() };
        updateBar(state);
        ids.forEach((id) => setRowButtonState(id, 'queued', '⏸ Queued'));

        // Step 3: loop sequentially through IDs — calls SAME /run-row endpoint
        //         as clicking per-row AI Fix one at a time.
        for (const id of ids) {
          if (stopFlag) break;

          // Pause loop — wait until pauseFlag clears or stopFlag fires
          while (pauseFlag && !stopFlag) {
            await new Promise(res => setTimeout(res, 500));
          }
          if (stopFlag) break;

          setRowButtonState(id, 'fixing');
          setBarCurrent(id, null, null);

          try {
            const t0 = Date.now();
            const r = await fetch(`${URL_RUN_ROW}/${encodeURIComponent(id)}`, {
              method: 'POST',
              headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
              body: new URLSearchParams({ source: 'batch', engine, batch_id: batchId || '', batch_total: String(ids.length) }).toString(),
            });
            let j = await safeJson(r);
            if (!j.ok && j.notJson) {
              // nag-timeout ang sagot (nginx/PHP) pero malamang tumatakbo pa ang server → hintayin ang row
              setBarCurrent(id, null, '⏱ hinihintay');
              const rec = await recoverRow(id, t0);
              if (rec) j = rec;
            }

            if (!j.ok) {
              setRowButtonState(id, 'fail', j.notJson ? '⏱ timeout' : '❌ Failed');
              state.failed++;
            } else {
              // Apply updated cell values (same as per-row click behavior)
              if (j.row) applyRowUpdate(id, j.row);

              const code = j.result?.final_code || '—';
              setBarCurrent(id, j.row || null, code);
              // PROCEED gate: code = ✅ but if all_filled is false, treat as partial
              const allFilled = j.result?.all_filled !== false; // default true if missing
              if (code === '✅' && allFilled) {
                setRowButtonState(id, 'done', '✅ Fixed');
                state.fixed++;
              } else if (code === '✅' && !allFilled) {
                setRowButtonState(id, 'partial', '⚠ ✅ but blank');
                state.partial++;
              } else {
                setRowButtonState(id, 'partial', '⚠ ' + code);
                state.partial++;
              }
            }
          } catch (e) {
            setRowButtonState(id, 'fail', '❌ ' + e.message.slice(0, 20));
            state.failed++;
          }

          state.processed++;
          updateBar(state);
        }

        // Step 4: done (or stopped)
        barPauseBtn.classList.add('hidden');
        barContinueBtn.classList.add('hidden');
        barStopBtn.classList.add('hidden');
        barRefreshBtn.classList.remove('hidden');
        barEta.textContent = stopFlag
          ? `Stopped after ${state.processed}/${state.total}`
          : `Done · ${state.processed} processed in ${formatDuration(Date.now() - state.startedAt)}`;

        running = false;
        btn.disabled = false;
        if (btnAstra) btnAstra.disabled = false;
        refreshCount();
      }

      function pauseBatch() {
        if (!running || pauseFlag) return;
        pauseFlag = true;
        barPauseBtn.classList.add('hidden');
        barContinueBtn.classList.remove('hidden');
        barEta.textContent = `⏸ Paused at ${barCounts.textContent}`;
      }

      function continueBatch() {
        if (!running || !pauseFlag) return;
        pauseFlag = false;
        barContinueBtn.classList.add('hidden');
        barPauseBtn.classList.remove('hidden');
        barEta.textContent = 'Resuming…';
      }

      function stopBatch() {
        if (!running) return;
        if (!confirm('Stop the AI Checker batch? Yung remaining rows hindi na ma-process. (Use Pause kung gusto mo lang i-halt for a while.)')) return;
        stopFlag = true;
        pauseFlag = false; // unfreeze the loop so it can exit
        barEta.textContent = 'Stopping after current row…';
        barPauseBtn.disabled = true;
        barContinueBtn.disabled = true;
        barStopBtn.disabled = true;
      }

      // Per-row "🤖 AI Fix" button — injected sa first td ng each tr[data-id]
      // (temporary per user spec — aalisin pag stable na yung batch flow)
      function injectPerRowButtons() {
        const rows = document.querySelectorAll('tr[data-id]');
        rows.forEach((tr) => {
          if (tr.querySelector('.ai-fix-row-btn')) return; // already injected
          const id = tr.getAttribute('data-id');
          const firstTd = tr.querySelector('td:first-child');
          if (!firstTd) return;

          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'ai-fix-row-btn block w-full mb-1 bg-red-600 hover:bg-red-700 text-white text-xs font-semibold px-2 py-1 rounded shadow-sm';
          btn.title = 'AI Fix this row — runs CHECKER_11_1 logic (PROV → CITY → BRGY → NAME+ADDR → VERIFY)';
          btn.innerHTML = '🤖 AI Fix';
          btn.addEventListener('click', () => runOneRow(id, btn, 'classic'));
          if (AI_UI === 'astra') btn.classList.add('hidden');

          // Prepend so the button sits at the top of the FULL NAME cell
          firstTd.insertBefore(btn, firstTd.firstChild);

          // ✨ Astra Fix — parehong row, Astra engine (form → CXD → J&T list → anim na field → check)
          if (AI_UI !== 'classic') {
            const ab = document.createElement('button');
            ab.type = 'button';
            ab.className = 'ai-fix-row-btn astra block w-full mb-1 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold px-2 py-1 rounded shadow-sm';
            ab.title = 'Astra Fix this row — gpt-6-astra + web search + J&T list (form → CXD → labels → check)';
            ab.innerHTML = '✨ Astra Fix';
            ab.addEventListener('click', () => runOneRow(id, ab, 'astra'));
            btn.insertAdjacentElement('afterend', ab);
          }
        });
      }

      // Update one editable cell sa row + flash green so user sees the change.
      function applyRowUpdate(id, fields) {
        // fields = {FULL NAME, PHONE NUMBER, ADDRESS, PROVINCE, CITY, BARANGAY, STATUS, ...}
        Object.entries(fields).forEach(([field, value]) => {
          if (value === undefined || value === null) return;
          // Find the editable input/textarea/select sa same row + field
          const el = document.querySelector(`tr[data-id="${id}"] [data-id="${id}"][data-field="${field}"]`);
          if (!el) return;
          const newVal = String(value);
          if (el.value === newVal) return; // no change
          el.value = newVal;
          // Flash green to highlight the change
          el.classList.add('ai-just-updated');
          setTimeout(() => el.classList.remove('ai-just-updated'), 2500);
          // Trigger any auto-resize handler if present (matches existing editable-input pattern)
          el.dispatchEvent(new Event('input', { bubbles: true }));
        });
      }

      async function runOneRow(id, button, engine) {
        engine = (engine === 'astra') ? 'astra' : 'classic';
        const orig = button.innerHTML;
        button.disabled = true;
        button.innerHTML = engine === 'astra' ? '⏳ Astra…' : '⏳ Fixing…';
        try {
          const t0 = Date.now();
          const r = await fetch(`${URL_RUN_ROW}/${encodeURIComponent(id)}`, {
            method: 'POST',
            headers: {
              'X-CSRF-TOKEN': CSRF,
              'Accept': 'application/json',
              'Content-Type': 'application/x-www-form-urlencoded',
            },
            body: new URLSearchParams({ source: 'single', engine }).toString(),
          });
          let j = await safeJson(r);
          if (!j.ok && j.notJson) {
            button.innerHTML = '⏱ hinihintay…';
            const rec = await recoverRow(id, t0);
            if (rec) j = rec;
          }
          if (!j.ok) {
            button.innerHTML = '❌';
            alert('Row #' + id + ' failed: ' + (j.error || ('HTTP ' + r.status)));
            setTimeout(() => { button.innerHTML = orig; button.disabled = false; }, 2000);
            return;
          }

          // ✅ Apply updated values inline — walang reload kailangan
          if (j.row) applyRowUpdate(id, j.row);

          const code = j.result?.final_code || '—';
          button.innerHTML = code === '✅' ? '✅ Fixed' : ('⚠ ' + code);
          button.title = 'AI verdict: ' + code + ' — fields updated inline. Click ulit kung gusto mong i-rerun.';
          // Re-enable so user can re-trigger if needed
          setTimeout(() => { button.disabled = false; }, 1500);
        } catch (e) {
          button.innerHTML = '❌';
          alert('Row #' + id + ' error: ' + e.message);
          setTimeout(() => { button.innerHTML = orig; button.disabled = false; }, 2000);
        }
      }

      // ── Wire up ───────────────────────────────────────────────────────
      btn.addEventListener('click', () => startBatch('classic'));
      if (btnAstra) btnAstra.addEventListener('click', () => startBatch('astra'));
      if (scopeAstra) scopeAstra.addEventListener('change', refreshCount);
      barPauseBtn.addEventListener('click', pauseBatch);
      barContinueBtn.addEventListener('click', continueBatch);
      barStopBtn.addEventListener('click', stopBatch);
      barCloseBtn.addEventListener('click', hideBar);
      barRefreshBtn.addEventListener('click', () => window.location.reload());

      refreshCount();
      injectPerRowButtons();
    })();
  </script>
  @endif {{-- canUseAiChecker --}}

</x-layout>
