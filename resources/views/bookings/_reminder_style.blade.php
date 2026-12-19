{{-- Spec 447: the booking card's reminder section (recipient, due time, status and reason, reply) and the preset picker. --}}
<style>
  .bk-rem-skipped { background:#fff8eb; }
  .bk-rem-skipped .bk-rem-st { color:#a15c07; }
  .bk-rem-nochat { background:#f5f5f3; }
  .bk-rem-nochat .bk-rem-st { color:var(--bk-muted); }
  .bk-rem-nochat .bk-rem-lead { padding-left:0; }
  .bk-rem-grid { display:grid; grid-template-columns:auto 1fr; gap:3px 10px; margin:6px 0 0; font-size:11.5px; }
  .bk-rem-grid dt { color:var(--bk-soft); }
  .bk-rem-grid dd { margin:0; color:var(--bk-ink); font-weight:500; word-break:break-word; }
  .bk-rem-grid .bk-rem-why { color:var(--bk-rose); font-weight:500; }
  .bk-rem-skipped .bk-rem-grid .bk-rem-why { color:#a15c07; }
  .bk-rem-reply-reconfirmed { color:var(--bk-green-2); }
  .bk-rem-reply-reschedule_requested { color:#a15c07; }
  .bk-rem-reply-awaiting_reply { color:var(--bk-muted); }
  .bk-rem-pick { display:flex; flex-direction:column; gap:8px; }
  .bk-rem-pick [hidden] { display:none; }
</style>
