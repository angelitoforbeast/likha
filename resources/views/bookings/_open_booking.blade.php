{{-- Spec 445: /bookings?date=...&booking=ID (the ID link of Raw data) highlights and scrolls to that booking's card once
     the day panel draws it, and the Raw data link follows the page picker. Only watches #bk-cards and #bk-page; the card
     code itself is not touched. --}}
<style>
  .bk-bcard.bk-bcard-open { box-shadow:inset 3px 0 0 var(--bk-green-2), 0 0 0 2px var(--bk-green-bg); background:var(--bk-green-bg); padding-left:10px; border-radius:6px; }
</style>
<script>
(() => {
  const pick = document.getElementById('bk-page');
  const raw = document.getElementById('bk-raw');
  if (pick && raw) pick.addEventListener('change', () => { raw.href = '/bookings/raw?page=' + encodeURIComponent(pick.value); });

  const id = new URLSearchParams(location.search).get('booking');
  const box = document.getElementById('bk-cards');
  if (!box || !/^\d{1,18}$/.test(id || '')) return;
  const open = () => {
    const card = box.querySelector('[data-id="' + id + '"]');
    if (!card) return false;
    card.classList.add('bk-bcard-open');
    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return true;
  };
  if (open()) return;
  const watch = new MutationObserver(() => { if (open()) watch.disconnect(); });
  watch.observe(box, { childList: true });
  setTimeout(() => watch.disconnect(), 15000);
})();
</script>
