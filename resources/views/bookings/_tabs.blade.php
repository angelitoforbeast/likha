{{-- Spec 446 story 1: the views of the bookings screen. Calendar is the 412/444 month and day panel; Day, List and Needs
     attention are _views (drawn by _views_script); Raw data is 445's screen (the link keeps id="bk-raw", so the page
     picker keeps it on the picked page). + Add booking and Block time open the 444 dialogs from every view. --}}
<div class="bkv-bar">
  <nav class="bkv-tabs" role="tablist" aria-label="Views">
    <button type="button" class="bkv-tab" role="tab" id="bkv-tab-calendar" data-view="calendar" aria-selected="true">Calendar</button>
    <button type="button" class="bkv-tab" role="tab" id="bkv-tab-day" data-view="day" aria-selected="false">Day</button>
    <button type="button" class="bkv-tab" role="tab" id="bkv-tab-list" data-view="list" aria-selected="false">List</button>
    <button type="button" class="bkv-tab" role="tab" id="bkv-tab-attention" data-view="attention" aria-selected="false">Needs attention <span class="bkv-badge" id="bkv-att-count" hidden></span></button>
    <a class="bkv-tab" id="bk-raw" href="{{ url('/bookings/raw') . '?page=' . rawurlencode($page) }}">Raw data</a>
  </nav>
  <div class="bkv-bar-btns">
    <button type="button" class="bk-btn-ghost bkv-back" id="bkv-back">&#8249; Back to month</button>
    <button type="button" class="bk-btn-ghost bkv-act" id="bkv-block">Block time</button>
    <button type="button" class="bk-btn bkv-act" id="bkv-add">+ Add booking</button>
  </div>
</div>
