// Spec 421: /chatbot/pages/{page}, one page's editor. It loads that page only (the API's "page"), keeps every change in
// a draft (fields, flow, the bot switch and Replies via) until Save, which writes them all at once (with History), and
// warns before leaving with unsaved changes. Tabs: Overview, Product, Messages, Follow-ups and After order (timelines,
// amendment 421-2), Comments, AI. Copy values, Paste values (a row, or from another page), Preview and History.
// The bot's copy of this screen (its React page) mounts the same code: CbPageEditor.mount(element) gives the unmount.
(function () {
  'use strict';
  function mount(root) {
  var U = window.CbUi, P = window.ChatbotPaste, esc = U.esc, ic = U.ic, D = U.D;
  var cfg = root.dataset;
  var offs = [];
  var on = function (t, ev, fn, o) { t.addEventListener(ev, fn, o); offs.push(function () { t.removeEventListener(ev, fn, o); }); };
  var api = U.makeApi(cfg.api);
  var TABS = [['overview', 'Overview'], ['product', 'Product'], ['messages', 'Messages'], ['followups', 'Follow-ups'], ['after_order', 'After order'], ['comments', 'Comments'], ['ai', 'AI']];
  var SEQ = {followups: {img: 'seq_img_', txt: 'seq_', max: 20, word: 'Follow-up'}, after_order: {img: 'after_order_img_', txt: 'after_order_', max: 4, word: 'After order'}};

  var st = {data: null, saved: {}, draft: {}, flow: null, active: null, via: null, ptype: null, tab: (location.hash || '#messages').slice(1), error: '', saving: false, dragFrom: null};
  if (!TABS.some(function (t) { return t[0] === st.tab; })) st.tab = 'messages';

  // Spec 424: the page's type (Orders or Appointments, as saved) decides which fields the editor shows.
  var ptype = function () { return st.data.page.page_type || 'orders'; };
  var appt = function () { return ptype() === 'appointments'; };
  var shown = function (f) { return !f.used_for || f.used_for === 'both' || f.used_for === ptype(); };
  var fieldsOf = function (group) { return st.data.fields.filter(function (f) { return f.group === group && shown(f); }); };
  var F = function (key) { return st.data.fields.find(function (f) { return f.key === key && shown(f); }); };
  var tabLabel = function (t) { return (st.data && st.data.groups && st.data.groups[t[0]]) || t[1]; };
  var val = function (key) { return Object.prototype.hasOwnProperty.call(st.draft, key) ? st.draft[key] : (st.saved[key] || ''); };
  // Spec 437: the default of the page's type for a field (its text, '' when none) and what the field uses now.
  var def = function (key) { var f = F(key); return (f && f.default) || ''; };
  var uses = function (key) { return contentSource(F(key), val(key)); };
  var ph = function (key, fallback) { var d = def(key); return d ? ' placeholder="' + esc(d) + '"' : (fallback ? ' placeholder="' + esc(fallback) + '"' : ''); };
  var useChip = function (key) { var u = uses(key); return u.source === 'default' ? '<span data-uses-default="' + key + '" class="rounded-md bg-sky-50 px-1.5 py-px text-[11px] font-medium text-sky-700 ring-1 ring-inset ring-sky-200">' + esc(u.text) + '</span>' : ''; };
  var changedKeys = function () { return Object.keys(st.draft).filter(function (k) { return st.draft[k] !== (st.saved[k] || ''); }); };
  var dirtyCount = function () {
    var pg = st.data.page;
    return changedKeys().length + (st.flow !== null && st.flow !== (pg.flow || '') ? 1 : 0) + (st.active !== null && st.active !== pg.active ? 1 : 0)
      + (st.via !== null && st.via !== pg.provider ? 1 : 0) + (st.ptype !== null && st.ptype !== ptype() ? 1 : 0);
  };
  var pageRef = function (p) { return encodeURIComponent(p.page_id || p.page); };

  function set(key, value) {
    if (value === (st.saved[key] || '')) delete st.draft[key]; else st.draft[key] = value;
  }

  function load(ref) {
    return api('page', 'GET', {page: ref || cfg.page}).then(function (r) {
      if (!r.ok) { st.error = r.data.error || 'This page could not be loaded (' + r.status + ').'; render(); return; }
      take(r.data);
      render();
      if (/[?&]paste=1/.test(location.search)) pasteDialog();
      var g = location.search.match(/[?&]generate=([A-Za-z0-9]{32})/);
      if (g) generate({token: g[1]});
    });
  }
  function take(data) {
    st.data = data;
    // The site says whether Generate is on (the bot's copy of this screen cannot know).
    if (typeof data.generate === 'boolean') cfg.generate = data.generate && window.CbGenerate ? '1' : '0';
    st.saved = {};
    data.fields.forEach(function (f) { st.saved[f.key] = f.value || ''; });
    st.draft = {}; st.flow = null; st.active = null; st.via = null; st.ptype = null;
  }

  // ---- Render ----
  function render() {
    if (!st.data) {
      root.innerHTML = '<div class="max-w-[1200px] mx-auto px-4 lg:px-8 py-10">' + (st.error
        ? '<p class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">' + esc(st.error) + ' <a class="ml-2 font-medium underline" href="' + esc(cfg.listUrl) + '">Back to pages</a></p>'
        : '<p class="text-sm text-gray-500">Loading…</p>') + '</div>';
      return;
    }
    var keepScroll = (root.closest('main') || document.scrollingElement).scrollTop;
    var focus = document.activeElement && document.activeElement.dataset ? document.activeElement.dataset.key : null;
    var caret = focus ? [document.activeElement.selectionStart, document.activeElement.selectionEnd] : null;
    root.innerHTML = top() + '<div data-body>' + body() + '</div>' + phoneBar();
    U.fit(root);
    (root.closest('main') || document.scrollingElement).scrollTop = keepScroll;
    if (focus) {
      var el = root.querySelector('[data-key="' + focus + '"]');
      if (el) { el.focus(); try { el.setSelectionRange(caret[0], caret[1]); } catch (e) { /* not text */ } }
    }
  }
  // A light repaint after typing: the counters and the unsaved line, not the whole page (the caret stays).
  function repaintStatus() {
    var n = dirtyCount();
    root.querySelectorAll('[data-dirty]').forEach(function (e) { e.innerHTML = dirtyHtml(n); });
    root.querySelectorAll('[data-save]').forEach(function (b) { b.disabled = !n || st.saving; });
    root.querySelectorAll('[data-discard]').forEach(function (b) { b.disabled = !n; });
  }
  var dirtyHtml = function (n) {
    var pg = st.data.page;
    return n ? '<span class="inline-flex items-center gap-1.5 text-[13px] font-medium text-amber-700"><span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>' + U.plural(n, 'unsaved change') + '</span>'
      : (pg.edited ? '<span class="text-[13px] text-gray-400">Saved ' + esc(U.ago(pg.edited.at)) + ' by ' + esc(pg.edited.by) + '</span>' : '');
  };

  function counts(tab) {
    var s = SEQ[tab];
    if (!s) return '';
    return used(tab) + '/' + s.max;
  }
  function used(tab) {
    var s = SEQ[tab], n = 0;
    // Spec 437: a step the page leaves empty but a default fills is in use too (shown with the default as placeholder).
    for (var i = 1; i <= s.max; i++) if ((val(s.img + i) || val(s.txt + i) || def(s.img + i) || def(s.txt + i)).trim()) n = i;
    return n;
  }

  function top() {
    var pg = st.data.page, n = dirtyCount(), on = st.active !== null ? st.active : pg.active;
    var act = function (attr, d, t) { return '<button type="button" ' + attr + ' class="' + U.btn.ghost + '">' + ic(d) + t + '</button>'; };
    var gen = cfg.generate === '1' ? '<button type="button" data-generate class="' + U.btn.gen + '"><span aria-hidden="true">✨</span>Generate</button>' : '';
    var status = pg.status && pg.status.count > 0 ? U.statusCell(pg.status, pg.active)
      : '<span class="inline-flex items-center gap-1 font-medium text-emerald-700">' + ic(D.check, 'w-3.5 h-3.5') + 'Ready</span>';
    var tabs = TABS.map(function (t) {
      var a = t[0] === st.tab, c = counts(t[0]);
      return '<a href="#' + t[0] + '" role="tab" aria-selected="' + a + '" data-tab="' + t[0] + '" class="flex shrink-0 items-center gap-1.5 px-3 pb-3 pt-1 border-b-2 text-sm font-medium ' + (a ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-800') + '">' + esc(tabLabel(t))
        + (c ? '<span class="rounded-full px-1.5 py-px text-[11px] font-semibold ' + (a ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-500') + '">' + c + '</span>' : '') + '</a>';
    }).join('');
    var sw = '<button type="button" data-active role="switch" aria-checked="' + on + '" ' + (pg.can_set_up ? '' : 'disabled title="Only the page managers switch the bot"') + ' class="disabled:opacity-60">' + U.sw(on) + '</button>';

    return '<div class="bg-white border-b border-gray-200">'
      // Desktop
      + '<div class="hidden lg:block max-w-[1200px] mx-auto px-8 pt-4">'
      + '<div class="flex items-center gap-2 text-[13px]"><a href="' + esc(cfg.listUrl) + '" data-leave class="inline-flex items-center gap-1 font-medium text-gray-500 hover:text-gray-800">' + ic(D.back, 'w-3.5 h-3.5') + 'Pages</a><span class="text-gray-300">/</span>'
      + '<button type="button" data-switcher aria-haspopup="dialog" class="inline-flex items-center gap-2 h-8 rounded-lg border border-gray-200 bg-white pl-1.5 pr-2 font-medium text-gray-800 shadow-sm shadow-gray-900/[.02] hover:bg-gray-50">' + U.avatar(pg.page, 'w-5 h-5 text-[9px] rounded-md') + esc(pg.page) + '<span class="text-gray-400">' + ic(D.chev, 'w-3.5 h-3.5') + '</span></button>'
      + '<span class="ml-auto text-gray-400">' + (pg.edited ? 'Saved ' + esc(U.ago(pg.edited.at)) + ' by ' + esc(pg.edited.by) : '') + '</span></div>'
      + '<div class="mt-4 flex items-center gap-4">' + U.avatar(pg.page, 'w-12 h-12 text-[15px] rounded-xl')
      + '<div class="min-w-0"><div class="flex items-center gap-2"><h1 class="truncate text-[22px] font-semibold tracking-tight">' + esc(pg.page) + '</h1>' + (pg.page_id ? U.fb('w-5 h-5') : '') + '</div>'
      + '<div class="mt-0.5 flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[13px] text-gray-500"><span>Page ID <span class="font-mono text-gray-700">' + esc(pg.page_id || '-') + '</span></span><span class="text-gray-300">·</span>' + status
      + (pg.team ? '<span class="text-gray-300">·</span><span>Team ' + esc(pg.team) + '</span>' : '')
      // Spec 421b: what answers for this page, next to Ready and Team.
      // Spec 424: the page's type.
      + '<span class="text-gray-300">·</span><span data-page-type>Type <span class="font-medium text-gray-700">' + esc((st.data.page_types || {})[ptype()] || ptype()) + '</span></span>'
      + '<span class="text-gray-300">·</span><span data-bot-type>Bot type <span class="font-medium text-gray-700">' + esc(pg.bot_type || pg.replies_via || '-') + '</span></span>'
      + '<span class="text-gray-300">·</span><span>' + U.plural(pg.today || 0, 'chat') + ' today</span></div></div>'
      + '<label class="ml-auto flex items-center gap-2.5 rounded-xl border border-gray-200 bg-gray-50 pl-3 pr-2 h-11 text-sm font-medium text-gray-700">Bot ' + (on ? 'on' : 'off') + sw + '</label></div>'
      + '<div class="mt-5 flex items-center gap-2">' + gen + (gen ? '<span class="w-px h-6 bg-gray-200 mx-1.5"></span>' : '')
      + act('data-copy-values', D.copy, 'Copy values') + act('data-paste aria-haspopup="dialog"', D.paste, 'Paste values') + act('data-preview', D.eye, 'Preview') + act('data-history', D.hist, 'History')
      + '<span class="ml-auto" data-dirty>' + dirtyHtml(n) + '</span>'
      + '<button type="button" data-discard class="' + U.btn.ghost + '" ' + (n ? '' : 'disabled') + '>Discard</button>'
      + '<button type="button" data-save class="' + U.btn.primary + ' px-5" ' + (n && !st.saving ? '' : 'disabled') + '>' + (st.saving ? 'Saving…' : 'Save') + '</button></div>'
      + '<nav class="mt-5 flex gap-1 -mb-px" role="tablist">' + tabs + '</nav></div>'
      // Phone
      + '<div class="lg:hidden sticky top-0 z-20">'
      + '<div class="h-14 flex items-center gap-2 px-2"><a href="' + esc(cfg.listUrl) + '" data-leave class="inline-flex items-center gap-0.5 h-10 pl-1 pr-2 text-[13px] font-medium text-gray-500">' + ic(D.back, 'w-5 h-5') + 'Pages</a><span class="w-px h-5 bg-gray-200"></span>'
      + '<button type="button" data-switcher aria-haspopup="dialog" class="min-w-0 flex items-center gap-2 pl-1.5 text-left">' + U.avatar(pg.page, 'w-7 h-7 text-[10px] rounded-lg')
      + '<span class="min-w-0"><span class="flex items-center gap-1"><span class="truncate text-[14.5px] font-semibold">' + esc(pg.page) + '</span><span class="text-gray-400">' + ic(D.chev, 'w-3.5 h-3.5') + '</span></span>'
      + '<span class="block truncate text-[11px] font-medium ' + (pg.status && pg.status.count ? 'text-orange-700' : 'text-emerald-700') + '">' + esc(pg.status && pg.status.count ? pg.status.text : 'Ready') + (pg.team ? ' · Team ' + esc(pg.team) : '') + '<span class="text-gray-500"> · ' + esc((st.data.page_types || {})[ptype()] || ptype()) + ' · ' + esc(pg.bot_type || pg.replies_via || '') + '</span></span></span></button>'
      + '<span class="ml-auto pr-2">' + sw + '</span></div>'
      + '<div class="px-4 pb-3 flex gap-2">' + (gen ? gen.replace('class="', 'class="h-10 flex-1 justify-center ') : '<span class="flex-1"></span>')
      + '<button type="button" data-phone-more aria-haspopup="menu" aria-label="More actions" class="' + U.btn.ghost + ' h-10 w-11 justify-center px-0">' + ic(D.dots) + '</button></div>'
      + '<nav class="flex gap-1 overflow-x-auto cbp-noscroll px-2 whitespace-nowrap" role="tablist">' + tabs.replace(/pb-3/g, 'pb-2.5') + '</nav></div>'
      + '</div>';
  }

  function phoneBar() {
    var n = dirtyCount();
    return '<div class="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white/95 backdrop-blur border-t border-gray-200 px-4 py-3 flex items-center gap-3 shadow-[0_-4px_12px_rgba(0,0,0,.04)]">'
      + '<span data-dirty class="min-w-0 truncate">' + dirtyHtml(n) + '</span>'
      + '<button type="button" data-discard class="' + U.btn.ghost + ' ml-auto h-10" ' + (n ? '' : 'disabled') + '>Discard</button>'
      + '<button type="button" data-save class="' + U.btn.primary + ' h-10 px-6" ' + (n && !st.saving ? '' : 'disabled') + '>Save</button></div>';
  }

  function body() {
    var wrap = function (title, sub, inner, right) {
      return '<div class="max-w-[1200px] mx-auto px-4 lg:px-8 pt-4 lg:pt-7 pb-28 lg:pb-12">'
        + '<div class="flex items-end gap-4 mb-4 lg:mb-5"><div class="min-w-0"><h2 class="text-[15px] lg:text-base font-semibold">' + title + '</h2><p class="mt-0.5 text-[12.5px] lg:text-[13px] text-gray-500">' + sub + '</p></div>' + (right || '') + '</div>' + inner + '</div>';
    };
    var previewLink = '<button type="button" data-preview class="ml-auto hidden sm:inline-flex items-center gap-1.5 text-[13px] font-medium text-blue-700 hover:underline">' + ic(D.eye) + 'Preview in Messenger</button>';
    switch (st.tab) {
      case 'overview': return wrap('Overview', 'How this page runs: its flow, where replies go and its connections.', overview());
      case 'product': return appt() ? wrap(esc(tabLabel(['product', 'Services'])), 'What the business offers. The bot quotes these values; Generate uses them too.', services())
        : wrap('Product', 'What the page sells. The bot quotes these values; Generate uses them too.', product());
      case 'messages': return wrap('Messages', 'What the bot says in the Main flow, in order. Edit freely; nothing goes live until you Save.',
        '<div class="grid grid-cols-1 lg:grid-cols-2 gap-3 lg:gap-5">' + ['main_flow', 'main_flow_2', 'fill_up_form', 'loop_3_form'].map(msgCard).join('') + '</div>', previewLink);
      case 'followups': return wrap('Follow-ups', 'Sent in order when the customer stops replying', timeline('followups'), timelineHead('followups'));
      case 'after_order': return appt() ? wrap(esc(tabLabel(['after_order', 'After booking'])), 'Sent in order after a booking: the confirmation, then the reminders', timeline('after_order'), timelineHead('after_order'))
        : wrap('After order', 'Sent in order after the order is uploaded', timeline('after_order'), timelineHead('after_order'));
      case 'comments': return wrap('Comments', 'Replies to people who comment on the page\'s posts and ads.',
        '<div class="grid grid-cols-1 lg:grid-cols-2 gap-3 lg:gap-5">' + ['comment_reply_1', 'comment_reply_2', 'comment_reply_3', 'comment_pm'].map(msgCard).join('') + '</div>');
      case 'ai': return wrap('AI', 'The instructions of the AI replies of this page, and which AI answers.', ai());
    }
    return '';
  }

  // ---- Field pieces ----
  var edited = function (key) { return Object.prototype.hasOwnProperty.call(st.draft, key) && st.draft[key] !== (st.saved[key] || ''); };
  var tool = function (attr, d, t) { return '<button type="button" ' + attr + ' class="inline-flex items-center gap-1 h-7 px-2 rounded-md text-xs font-medium text-gray-500 hover:bg-gray-100">' + ic(d, 'w-3.5 h-3.5') + '<span class="hidden sm:inline">' + t + '</span></button>'; };
  var regen = function (key) { return cfg.generate === '1' ? tool('data-regen="' + key + '"', D.refresh, 'Regenerate') : ''; };
  var lockedNote = function (f) { return f.secret ? '<p class="mt-1.5 text-xs text-gray-500">This value is secret: change it in the Table view.</p>' : ''; };

  function msgCard(key) {
    var f = F(key);
    if (!f) return '';
    var v = val(key), e = edited(key);
    return '<div class="rounded-2xl border ' + (e ? 'border-amber-300 ring-4 ring-amber-100/60' : 'border-gray-200') + ' bg-white shadow-sm shadow-gray-900/[.03] p-4 lg:p-5">'
      + '<div class="flex items-start gap-2"><div class="min-w-0"><div class="flex items-center gap-2"><h3 class="text-[15px] font-semibold text-gray-900">' + esc(f.label) + '</h3>' + (e ? '<span class="rounded-md bg-amber-100 px-1.5 py-px text-[11px] font-semibold text-amber-800">Edited</span>' : '') + useChip(key) + '</div>'
      + (f.hint ? '<p class="mt-0.5 text-[12.5px] text-gray-500">' + esc(f.hint) + '</p>' : '') + '</div>'
      + '<div class="ml-auto flex items-center gap-0.5 -mr-1 -mt-0.5">' + tool('data-field-history="' + key + '"', D.hist, 'History') + regen(key) + '</div></div>'
      + '<textarea data-key="' + key + '" data-fit="3" rows="3" ' + (f.editable ? '' : 'readonly') + ph(key) + ' aria-label="' + esc(f.label) + '" class="mt-3 w-full rounded-xl border px-3.5 py-3 text-[14px] leading-[1.6] text-gray-800 resize-none overflow-hidden focus:outline-none focus:ring-2 focus:ring-blue-500/30 ' + (e ? 'bg-white border-amber-300' : 'border-gray-200 bg-gray-50/50') + '">' + esc(v) + '</textarea>'
      + lockedNote(f)
      + '<div class="mt-2 flex items-center gap-2 text-xs text-gray-400">' + (e ? '<span class="font-medium text-amber-700">Changed from the saved version · <button type="button" data-undo="' + key + '" class="underline">Undo</button></span>' : '<span>Use {name} for the customer\'s first name</span>')
      + '<span data-count="' + key + '" class="ml-auto tabular-nums ' + ([...v].length > f.max ? 'text-red-600 font-medium' : '') + '">' + [...v].length.toLocaleString() + ' / ' + f.max.toLocaleString() + '</span></div></div>';
  }

  function field(key, inner, opts) {
    var f = F(key);
    if (!f) return '';
    var e = edited(key);
    return '<div class="' + (e ? 'relative -mx-3 px-3 py-2 rounded-lg bg-amber-50/60 ring-1 ring-amber-200' : '') + '">'
      + '<div class="flex items-center gap-2 mb-1.5"><label for="f-' + key + '" class="text-[13px] font-medium text-gray-700">' + esc(f.label) + '</label>' + (e ? '<span class="rounded bg-amber-100 px-1.5 py-px text-[11px] font-semibold text-amber-800">Edited</span> <button type="button" data-undo="' + key + '" class="text-xs text-amber-800 underline">Undo</button>' : '') + useChip(key)
      + '<button type="button" data-field-history="' + key + '" class="ml-auto text-xs text-gray-400 hover:text-gray-700 flex items-center gap-1">' + ic(D.hist, 'w-3.5 h-3.5') + 'History</button></div>'
      + (inner || input(key)) + lockedNote(f) + (f.hint && !(opts && opts.noHint) ? '<p class="mt-1.5 text-xs text-gray-500">' + esc(f.hint) + '</p>' : '') + '</div>';
  }
  function input(key) {
    var f = F(key);
    return '<input id="f-' + key + '" data-key="' + key + '" value="' + esc(val(key)) + '" ' + (f.editable ? '' : 'readonly') + ph(key) + ' class="w-full h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 read-only:bg-gray-50 read-only:text-gray-500">';
  }
  function area(key, rows) {
    var f = F(key);
    return '<textarea id="f-' + key + '" data-key="' + key + '" data-fit="' + (rows || 3) + '" rows="' + (rows || 3) + '" ' + (f.editable ? '' : 'readonly') + ph(key) + ' class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm leading-relaxed resize-none overflow-hidden focus:outline-none focus:ring-2 focus:ring-blue-500/30">' + esc(val(key)) + '</textarea>';
  }

  function product() {
    var photos = val('product_photos').split('\n').filter(function (x) { return x.trim(); });
    var thumbs = photos.map(function (u, i) {
      return '<div class="relative"><button type="button" data-enlarge="' + esc(u) + '" class="block"><img src="' + esc(u) + '" alt="Product photo ' + (i + 1) + '" loading="lazy" class="w-20 h-20 lg:w-24 lg:h-24 rounded-lg object-cover ring-1 ring-black/10"></button>'
        + '<button type="button" data-photo-remove="' + i + '" aria-label="Remove photo ' + (i + 1) + '" class="absolute top-1 right-1 w-6 h-6 grid place-items-center rounded-md bg-white/90 text-gray-600 shadow-sm hover:text-red-600">' + ic(D.x, 'w-3.5 h-3.5') + '</button></div>';
    }).join('');
    var add = photos.length < 5 ? '<button type="button" data-photo-add class="w-20 h-20 lg:w-24 lg:h-24 rounded-lg border-2 border-dashed border-gray-300 grid place-items-center text-gray-400 text-xs text-center hover:border-gray-400 hover:text-gray-600"><span class="flex flex-col items-center gap-1">' + ic(D.upload, 'w-5 h-5') + 'Upload</span></button>' : '';
    var other = fieldsOf('product').filter(function (f) { return ['product_name', 'price', 'quantity', 'item_name_in_jnt_dashboard', 'picture', 'product_photos', 'selling_points', 'who_buys', 'promo', 'shop_details'].indexOf(f.key) === -1; });
    return '<div class="grid grid-cols-1 lg:grid-cols-[1fr_380px] gap-4 lg:gap-6 items-start">'
      + '<div class="rounded-xl border border-gray-200 bg-white p-4 lg:p-6 space-y-5">'
      + field('product_name')
      + '<div class="grid grid-cols-1 sm:grid-cols-[1.6fr_1fr] gap-4">' + field('price') + field('quantity') + '</div>'
      + field('item_name_in_jnt_dashboard')
      + field('product_photos', '<div class="flex flex-wrap gap-3">' + thumbs + add + '</div><p class="mt-1.5 text-xs text-gray-500">Used by Generate and the AI replies. ' + photos.length + ' of 5.</p>', {noHint: true})
      + field('selling_points', area('selling_points', 4)) + field('who_buys', area('who_buys', 2)) + field('promo', area('promo', 2))
      + other.map(function (f) { return field(f.key); }).join('')
      + (F('shop_details') ? '<div><div class="mb-1.5 text-[13px] font-medium text-gray-700">Shop details</div><p class="whitespace-pre-wrap rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600">' + esc(val('shop_details') || '-') + '</p><p class="mt-1.5 text-xs text-gray-500">Built from the item name, price and quantity.</p></div>' : '')
      + '</div>'
      + '</div>' + pictureCard() + '</div>';
  }

  // Spec 424: the Services tab of an Appointments page: the business, its services, location and hours.
  function services() {
    var other = fieldsOf('product').filter(function (f) { return ['gen_business_name', 'gen_business_services', 'gen_business_location', 'gen_business_hours', 'picture', 'product_photos', 'selling_points'].indexOf(f.key) === -1; });
    var bs = st.data.page.booking_services || [];
    return '<div class="grid grid-cols-1 lg:grid-cols-[1fr_380px] gap-4 lg:gap-6 items-start">'
      + '<div class="rounded-xl border border-gray-200 bg-white p-4 lg:p-6 space-y-5">'
      + field('gen_business_name')
      + field('gen_business_services', area('gen_business_services', 4))
      + (bs.length ? '<p class="-mt-3 text-xs text-gray-500">Booking setup: ' + esc(bs.map(function (s) { return s.name + ' (' + s.minutes + ' min' + (s.price ? ', ₱' + s.price : '') + ')'; }).join(', ')) + '</p>' : '')
      + '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">' + field('gen_business_location') + field('gen_business_hours') + '</div>'
      + field('product_photos', '<div class="flex flex-wrap gap-3">' + photoThumbs() + '</div><p class="mt-1.5 text-xs text-gray-500">Used by Generate and the AI replies. ' + photoList().length + ' of 5.</p>', {noHint: true})
      + field('selling_points', area('selling_points', 4))
      + other.map(function (f) { return field(f.key); }).join('')
      + '</div>' + pictureCard() + '</div>';
  }
  function photoList() { return val('product_photos').split('\n').filter(function (x) { return x.trim(); }); }
  function photoThumbs() {
    var photos = photoList();
    return photos.map(function (u, i) {
      return '<div class="relative"><button type="button" data-enlarge="' + esc(u) + '" class="block"><img src="' + esc(u) + '" alt="Photo ' + (i + 1) + '" loading="lazy" class="w-20 h-20 lg:w-24 lg:h-24 rounded-lg object-cover ring-1 ring-black/10"></button>'
        + '<button type="button" data-photo-remove="' + i + '" aria-label="Remove photo ' + (i + 1) + '" class="absolute top-1 right-1 w-6 h-6 grid place-items-center rounded-md bg-white/90 text-gray-600 shadow-sm hover:text-red-600">' + ic(D.x, 'w-3.5 h-3.5') + '</button></div>';
    }).join('') + (photos.length < 5 ? '<button type="button" data-photo-add class="w-20 h-20 lg:w-24 lg:h-24 rounded-lg border-2 border-dashed border-gray-300 grid place-items-center text-gray-400 text-xs text-center hover:border-gray-400 hover:text-gray-600"><span class="flex flex-col items-center gap-1">' + ic(D.upload, 'w-5 h-5') + 'Upload</span></button>' : '');
  }
  function pictureCard() {
    var own = val('picture'), dpic = !own && U.isImageUrl(def('picture')) ? def('picture') : '', pic = own || dpic;
    return '<div class="rounded-xl border ' + (edited('picture') ? 'border-amber-300 ring-4 ring-amber-100/60' : 'border-gray-200') + ' bg-white p-4 lg:p-5">'
      + '<div class="flex items-center gap-2 mb-3"><h3 class="text-[13px] font-medium text-gray-700">Picture (main image)</h3>' + (edited('picture') ? '<button type="button" data-undo="picture" class="ml-2 text-xs text-amber-800 underline">Undo</button>' : '') + useChip('picture')
      + '<button type="button" data-field-history="picture" class="ml-auto text-xs text-gray-400 hover:text-gray-700 flex items-center gap-1">' + ic(D.hist, 'w-3.5 h-3.5') + 'History</button></div>'
      + (U.isImageUrl(pic) ? '<button type="button" data-enlarge="' + esc(pic) + '" class="block w-full"><img src="' + esc(pic) + '" alt="Main image" class="w-full aspect-square rounded-xl object-cover ring-1 ring-black/10' + (dpic ? ' opacity-60' : '') + '"></button>'
        : '<div class="w-full aspect-square rounded-xl border-2 border-dashed border-gray-200 grid place-items-center text-sm text-gray-400">' + (pic ? 'Not an image link' : 'No picture yet') + '</div>')
      + '<div class="mt-4 flex gap-2"><button type="button" data-replace="picture" class="' + U.btn.ghost + ' flex-1 justify-center">' + ic(D.upload) + 'Replace</button>' + (cfg.generate === '1' ? '<button type="button" data-regen="picture" class="' + U.btn.ghost + ' flex-1 justify-center">' + ic(D.refresh) + 'Regenerate</button>' : '') + '</div>'
      + '<p class="mt-3 text-xs text-gray-500">' + esc(F('picture') ? F('picture').hint : '') + '</p></div>';
  }

  function overview() {
    var pg = st.data.page, flow = st.flow !== null ? st.flow : (pg.flow || ''), via = st.via !== null ? st.via : pg.provider;
    var card = function (title, inner) { return '<div class="rounded-xl border border-gray-200 bg-white p-4 lg:p-5"><h3 class="text-[13px] font-semibold text-gray-900 mb-3">' + title + '</h3>' + inner + '</div>'; };
    var flows = ['<option value="">No flow</option>'].concat((st.data.flows || []).map(function (n) { return '<option value="' + esc(n) + '"' + (n === flow ? ' selected' : '') + '>' + esc(n) + '</option>'; })).join('');
    var provs = Object.keys(st.data.providers || {}).map(function (k) { return '<option value="' + k + '"' + (k === via ? ' selected' : '') + '>' + esc(st.data.providers[k]) + '</option>'; }).join('');
    var conn = (pg.connected || []);
    var ai = pg.ai || {};
    var others = fieldsOf('overview');
    var pt = st.ptype !== null ? st.ptype : ptype(), types = st.data.page_types || {orders: 'Orders', appointments: 'Appointments'};
    return '<div class="grid grid-cols-1 lg:grid-cols-2 gap-4 lg:gap-5">'
      // Spec 424: the page's type: which fields it fills and whether it takes bookings.
      + card('Type', '<select data-ptype aria-label="Page type" class="w-full h-10 rounded-lg border ' + (st.ptype !== null && st.ptype !== ptype() ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white') + ' px-3 text-sm">'
        + Object.keys(types).map(function (k) { return '<option value="' + esc(k) + '"' + (k === pt ? ' selected' : '') + '>' + esc(types[k]) + '</option>'; }).join('') + '</select>'
        + '<p class="mt-1.5 text-xs text-gray-500">' + (pt === 'appointments' ? 'Takes bookings: Services and After booking tabs, booking form, the Bookings calendar.' : 'Takes orders: Product and After order tabs, order form.') + ' Applied with Save.</p>')
      + card('Flow', '<select data-flow class="w-full h-10 rounded-lg border ' + (st.flow !== null && st.flow !== (pg.flow || '') ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white') + ' px-3 text-sm">' + flows + '</select>'
        + (pg.flow_text ? '<p class="mt-1.5 text-xs text-gray-500">Sheet value: ' + esc(pg.flow_text) + '</p>' : '') + '<p class="mt-1.5 text-xs text-gray-500">On with a flow: the bot answers. Without a flow: chats are only received.</p>')
      + card('Replies via', pg.can_set_up && provs ? '<select data-via class="w-full h-10 rounded-lg border ' + (st.via !== null && st.via !== pg.provider ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white') + ' px-3 text-sm">' + provs + '</select><p class="mt-1.5 text-xs text-gray-500">Now: ' + esc(pg.replies_via) + '. Applied with Save.</p>'
        : '<p class="text-sm text-gray-700">' + esc(pg.replies_via) + '</p>')
      + card('Connections', '<p class="text-sm text-gray-700">' + (conn.length ? esc(conn.join(', ')) : 'None connected') + '</p>'
        + (pg.can_set_up && cfg.tableUrl ? '<a href="' + esc(cfg.tableUrl + '?connections=' + encodeURIComponent(pg.page)) + '" data-leave class="mt-2 inline-flex items-center gap-1.5 text-[13px] font-medium text-blue-700 hover:underline">' + ic(D.link) + 'Manage connections</a>' : ''))
      + card('AI provider', '<p class="text-sm text-gray-700">' + esc(ai.label || '-') + '</p>' + (ai.chain ? '<p class="mt-1 text-xs text-gray-500">Order: ' + esc(ai.chain) + '</p>' : '')
        + '<button type="button" data-tab-go="ai" class="mt-2 text-[13px] font-medium text-blue-700 hover:underline">AI prompts</button>')
      + card('Ad groups', '<p class="text-sm text-gray-700">' + (pg.reply_mode === 'ad' ? 'Ad-based: customers from an ad in a group get that group\'s values.' : 'Page-based: every customer gets this page\'s values.') + '</p>'
        + (cfg.tableUrl ? '<a href="' + esc(cfg.tableUrl + '?adgroups=' + encodeURIComponent(pg.page)) + '" data-leave class="mt-2 inline-flex items-center gap-1.5 text-[13px] font-medium text-blue-700 hover:underline">' + ic(D.tag) + 'Manage ad groups</a>' : ''))
      + (others.length ? card('Other fields', '<div class="space-y-4">' + others.map(function (f) { return field(f.key, f.kind === 'image' ? input(f.key) : (f.kind === 'long' ? area(f.key, 3) : null)); }).join('') + '</div>') : '')
      + '</div>' + contentCard();
  }

  // Spec 437: what each field of the page uses: its own value, the default of its type (since its date) or nothing.
  function contentCard() {
    var badge = {own: 'bg-emerald-50 text-emerald-700 ring-emerald-200', 'default': 'bg-sky-50 text-sky-700 ring-sky-200', empty: 'bg-gray-50 text-gray-500 ring-gray-200'};
    var n = {own: 0, 'default': 0, empty: 0};
    var groups = Object.keys(st.data.groups || {}).map(function (g) {
      var list = fieldsOf(g).filter(function (f) { return f.key !== 'shop_details'; });
      if (!list.length) return '';
      return '<div class="py-2"><h4 class="px-1 pb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">' + esc(tabLabel([g, g])) + '</h4>'
        + list.map(function (f) {
          var u = contentSource(f, val(f.key));
          n[u.source]++;
          return '<div data-content-row="' + esc(f.key) + '" data-source="' + u.source + '" class="flex items-center gap-3 px-1 py-1.5 border-b border-gray-100 last:border-0"><span class="min-w-0 truncate text-[13px] text-gray-700">' + esc(f.label) + '</span>'
            + '<span class="ml-auto shrink-0 rounded-md px-1.5 py-px text-[11px] font-medium ring-1 ring-inset ' + badge[u.source] + '">' + esc(u.text) + '</span></div>';
        }).join('') + '</div>';
    }).join('');
    return '<div class="mt-4 lg:mt-5 rounded-xl border border-gray-200 bg-white p-4 lg:p-5" data-content-in-use><div class="flex flex-wrap items-baseline gap-x-3 gap-y-1 mb-2"><h3 class="text-[13px] font-semibold text-gray-900">Content in use</h3>'
      + '<span class="text-xs text-gray-500">' + n.own + ' page\'s own · ' + n['default'] + ' default · ' + n.empty + ' empty</span></div>'
      + '<p class="mb-2 text-xs text-gray-500">A field this page leaves empty uses the default of its type, when the platform set one. Type a value to make it the page\'s own.</p>'
      + '<div class="grid grid-cols-1 lg:grid-cols-2 gap-x-8">' + groups + '</div></div>';
  }

  function ai() {
    var ai = st.data.page.ai || {};
    return '<div class="grid grid-cols-1 gap-3 lg:gap-5">'
      + '<div class="rounded-xl border border-gray-200 bg-white p-4 lg:p-5 flex flex-wrap items-center gap-x-6 gap-y-2 text-sm"><span class="font-semibold text-gray-900">AI settings</span>'
      + '<span class="text-gray-700">Provider: ' + esc(ai.label || '-') + '</span>' + (ai.chain ? '<span class="text-gray-500">Order: ' + esc(ai.chain) + '</span>' : '')
      + (cfg.tableUrl ? '<a href="' + esc(cfg.tableUrl + '?open=ai-site') + '" data-leave class="ml-auto text-[13px] font-medium text-blue-700 hover:underline">AI default</a>' : '') + '</div>'
      + fieldsOf('ai').map(function (f) { return msgCard(f.key); }).join('') + '</div>';
  }

  // ---- Follow-ups and After order: the timeline (amendment 421-2) ----
  function timelineHead(tab) {
    var s = SEQ[tab], n = used(tab);
    return '<div class="ml-auto flex items-center gap-3"><div class="hidden sm:flex items-center gap-2.5"><div class="w-24 h-1.5 rounded-full bg-gray-200 overflow-hidden"><div class="h-full bg-blue-600 rounded-full" style="width:' + Math.round(n / s.max * 100) + '%"></div></div>'
      + '<span class="text-[13px] text-gray-600"><b class="font-semibold text-gray-900">' + n + '</b> of ' + s.max + ' used</span></div>'
      + '</div>';
  }
  function timeline(tab) {
    var s = SEQ[tab], n = used(tab), timing = tab === 'followups' ? (st.data.followup_timing || {}) : {};
    var phoneUsage = '<div class="sm:hidden mb-3 text-[13px] text-gray-600"><b class="font-semibold text-gray-900">' + n + '</b> of ' + s.max + ' used</div>';
    var noTiming = tab === 'followups' && !Object.keys(timing).length ? '<p class="mb-4 text-[12.5px] text-gray-500">The send time of each step comes from the sequence of the page\'s flow; none is set for this page, so the steps show their order only.</p>' : '';
    var rows = [];
    for (var i = 1; i <= n; i++) rows.push(stepRow(tab, i, timing[i]));
    return phoneUsage + noTiming + '<div class="relative">' + (n ? '<span class="absolute left-[20px] lg:left-[35px] top-8 bottom-8 w-0.5 bg-gray-200"></span>' : '')
      + rows.join('<div class="h-4"></div>') + '</div>';
  }
  function stepRow(tab, i, when) {
    var s = SEQ[tab], ik = s.img + i, tk = s.txt + i, img = val(ik), txt = val(tk), e = edited(ik) || edited(tk);
    var fi = F(tk), max = fi ? fi.max : 2000;
    // Spec 437: an empty image the default fills shows the default's picture, greyed, with its badge.
    var dimg = !img && U.isImageUrl(def(ik)) ? def(ik) : '', pic = img || dimg;
    var image = U.isImageUrl(pic)
      ? '<div class="group/img relative w-full aspect-square lg:w-[220px] lg:h-[220px] shrink-0 rounded-2xl overflow-hidden ring-1 ring-black/5 shadow-sm">'
        + '<button type="button" data-enlarge="' + esc(pic) + '" class="block w-full h-full cursor-zoom-in" aria-label="Enlarge the image of step ' + i + '"><img src="' + esc(pic) + '" alt="" loading="lazy" class="w-full h-full object-cover' + (dimg ? ' opacity-60' : '') + '"></button>'
        + (dimg ? '<span class="pointer-events-none absolute top-2 left-2">' + useChip(ik) + '</span>' : '')
        + '<span class="pointer-events-none absolute top-2 right-2 w-8 h-8 grid place-items-center rounded-lg bg-white/90 text-gray-600 shadow-sm">' + ic(D.expand, 'w-4 h-4') + '</span>'
        + '<div class="absolute inset-x-0 bottom-0 flex justify-center gap-2 p-3 opacity-0 group-hover/img:opacity-100 focus-within:opacity-100 bg-gradient-to-t from-gray-900/70 to-transparent">'
        + '<button type="button" data-replace="' + ik + '" class="inline-flex items-center gap-2 h-9 px-4 rounded-lg bg-white text-sm font-semibold text-gray-900 shadow">' + ic(D.img) + 'Replace</button>'
        + (cfg.generate === '1' ? '<button type="button" data-regen="' + ik + '" class="inline-flex items-center gap-2 h-9 px-4 rounded-lg bg-white/15 ring-1 ring-inset ring-white/60 text-sm font-semibold text-white">' + ic(D.refresh) + 'Regenerate</button>' : '') + '</div></div>'
      : '<button type="button" data-replace="' + ik + '" class="w-full aspect-[2/1] lg:aspect-auto lg:w-[220px] lg:h-[220px] shrink-0 rounded-2xl border-2 border-dashed border-gray-200 grid place-items-center text-sm text-gray-400 hover:border-gray-300 hover:text-gray-600"><span class="flex flex-col items-center gap-1.5">' + ic(D.img, 'w-6 h-6') + (img ? 'Not an image link: replace' : 'Add an image') + '</span></button>';
    var tools = '<span class="ml-auto flex items-center gap-0.5 -mr-1.5 -mt-1">'
      + '<span draggable="true" data-drag="' + tab + ':' + i + '" class="w-8 h-8 grid place-items-center rounded-lg text-gray-400 cursor-grab hover:bg-gray-100" title="Drag to reorder" aria-label="Drag step ' + i + ' to reorder" role="button" tabindex="0">' + ic(D.grip) + '</span>'
      + (i > 1 ? '<button type="button" data-step-move="' + tab + ':' + i + ':-1" class="w-8 h-8 grid place-items-center rounded-lg text-gray-400 hover:bg-gray-100 lg:hidden" aria-label="Move step ' + i + ' up">↑</button>' : '')
      + (cfg.generate === '1' ? '<button type="button" data-regen="' + tk + '" class="inline-flex items-center gap-1.5 h-8 px-2 lg:px-2.5 rounded-lg text-[13px] font-medium text-gray-500 hover:bg-gray-100">' + ic(D.refresh) + '<span class="hidden lg:inline">Regenerate</span></button>' : '')
      + '<button type="button" data-field-history="' + tk + '" class="inline-flex items-center gap-1.5 h-8 px-2 lg:px-2.5 rounded-lg text-[13px] font-medium text-gray-500 hover:bg-gray-100">' + ic(D.hist) + '<span class="hidden lg:inline">History</span></button>'
      + '<button type="button" data-step-delete="' + tab + ':' + i + '" class="inline-flex items-center gap-1.5 h-8 px-2 lg:px-2.5 rounded-lg text-[13px] font-medium text-gray-500 hover:bg-red-50 hover:text-red-600">' + ic(D.trash) + '<span class="hidden lg:inline">Delete</span></button></span>';
    return '<div class="relative flex gap-3 lg:gap-6" data-step="' + tab + ':' + i + '">'
      + '<div class="w-[42px] lg:w-[72px] shrink-0 flex flex-col items-center pt-3 lg:pt-4"><span class="relative z-10 w-8 h-8 lg:w-9 lg:h-9 rounded-full bg-blue-600 text-white grid place-items-center text-[13px] lg:text-sm font-semibold ring-4 ring-gray-50 shadow-sm">' + i + '</span>'
      + (when ? '<span class="relative z-10 mt-1.5 lg:mt-2 bg-gray-50 px-1 py-0.5 text-center text-[10.5px] lg:text-[12px] font-medium leading-tight text-gray-500">' + esc(when.replace(/^After/, 'after')) + '</span>' : '') + '</div>'
      + '<div class="flex-1 min-w-0 rounded-2xl border ' + (e ? 'border-amber-300 ring-4 ring-amber-100/60' : 'border-gray-200') + ' bg-white p-3 lg:p-5 lg:flex lg:gap-6 shadow-sm shadow-gray-900/[.03]">'
      + '<div class="flex lg:hidden items-center gap-1 mb-2.5"><span class="text-[14px] font-semibold text-gray-900">Step ' + i + '</span>' + tools + '</div>'
      + image
      + '<div class="flex-1 min-w-0 flex flex-col mt-3 lg:mt-0">'
      + '<div class="hidden lg:flex items-center gap-2 mb-3"><span class="text-[15px] font-semibold text-gray-900">Step ' + i + '</span>' + useChip(tk)
      + (when ? '<span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-[12px] text-gray-600">' + ic(D.clock, 'w-3 h-3') + esc(when) + (tab === 'followups' && when !== 'Right away' ? ' of no reply' : '') + '</span>' : '')
      + (e ? '<span class="rounded-md bg-amber-100 px-1.5 py-px text-[11px] font-semibold text-amber-800">Edited</span>' : '') + tools + '</div>'
      + '<div class="flex items-end gap-2.5">' + U.avatar(st.data.page.page, 'w-7 h-7 lg:w-8 lg:h-8 text-[9px] lg:text-[10px] rounded-full')
      + '<textarea data-key="' + tk + '" data-fit="3" rows="3" aria-label="Step ' + i + ' message" class="flex-1 min-h-[96px] lg:min-h-[132px] px-4 lg:px-5 py-3 lg:py-4 text-[15px] lg:text-[15.5px] rounded-[22px] rounded-bl-md leading-[1.6] text-gray-900 resize-none overflow-hidden border-0 bg-[#f0f2f5] focus:outline-none focus:bg-white focus:ring-2 focus:ring-blue-500 focus:shadow-[0_0_0_6px_rgba(59,130,246,.12)]"' + ph(tk, 'Message of step ' + i) + '>' + esc(txt) + '</textarea></div>'
      + '<div class="mt-2 pl-9 lg:pl-[42px] flex items-center text-xs text-gray-400"><span>' + (tab === 'followups' ? 'Use {name} for the customer\'s first name · sent right after the image' : 'Use {name} for the customer\'s first name') + '</span>'
      + '<span data-count="' + tk + '" class="ml-auto tabular-nums ' + ([...txt].length > max ? 'text-red-600 font-medium' : '') + '">' + [...txt].length.toLocaleString() + ' / ' + max.toLocaleString() + '</span></div>'
      + '</div></div></div>';
  }

  /** The steps of a tab as [img, text] (1-based list), and writing them back in order (no gaps; the rest cleared). */
  function steps(tab) {
    var s = SEQ[tab], out = [];
    for (var i = 1; i <= s.max; i++) out.push([val(s.img + i), val(s.txt + i)]);
    var n = used(tab);
    return out.slice(0, n);
  }
  function writeSteps(tab, list) {
    var s = SEQ[tab];
    for (var i = 1; i <= s.max; i++) {
      var st2 = list[i - 1] || ['', ''];
      if (F(s.img + i)) set(s.img + i, st2[0]);
      if (F(s.txt + i)) set(s.txt + i, st2[1]);
    }
    render();
  }

  // ---- Dialogs ----
  function enlarge(url) {
    U.dialog('<div class="relative bg-gray-900"><button type="button" data-close aria-label="Close" class="absolute top-3 right-3 w-9 h-9 grid place-items-center rounded-lg bg-white/90 text-gray-700">' + ic(D.x, 'w-5 h-5') + '</button>'
      + '<img src="' + esc(url) + '" alt="" class="max-h-[85vh] w-full object-contain"></div>', {width: 'max-w-[900px]'});
  }
  /**
   * Replace (note 421-3): pick a picture file; it goes through the site to the Image Host and the link it gives back goes
   * into the draft (saved with Save). No library and no browsing: people see only the pictures their page uses.
   */
  function pickPicture(key, done) {
    var inp = document.createElement('input');
    inp.type = 'file';
    inp.accept = 'image/jpeg,image/png,image/webp,image/gif';
    inp.addEventListener('change', function () {
      var file = inp.files && inp.files[0];
      if (!file) return;
      if (file.size > 10 * 1024 * 1024) { U.toast('The picture is over 10 MB.', 'error'); return; }
      var fd = new FormData();
      fd.append('page', st.data.page.page_id || st.data.page.page);
      fd.append('key', key);
      fd.append('file', file);
      st.uploading = key; render();
      U.toast('Uploading the picture…');
      api('upload', 'POST', fd).then(function (r) {
        st.uploading = null;
        if (!r.ok) { render(); U.toast(r.data.error || 'The picture was not uploaded.', 'error'); return; }
        done(r.data.url);
        render();
        U.toast('Picture uploaded. Press Save to keep it.');
      });
    });
    inp.click();
  }
  // Spec 433: Replace asks first: upload a file (pickPicture, as before) or use a link the person already has.
  function replaceImage(key) {
    imageChoice((F(key) || {label: key}).label, function () { pickPicture(key, function (url) { set(key, url); }); }, function (url) {
      set(key, url);
      render();
      U.toast('Image link set. Press Save to keep it.');
    });
  }
  function fieldHistory(key) {
    var f = F(key) || {label: key};
    var d = U.dialog(U.dialogHead(ic(D.hist, 'w-5 h-5'), 'History: ' + f.label, st.data.page.page + ' · every saved version, newest first') + '<div data-body class="flex-1 min-h-0 overflow-y-auto text-sm"><p class="p-6 text-gray-500">Loading…</p></div>', {width: 'max-w-[760px]', height: 'max-h-[80vh]'});
    api('history', 'GET', {page: st.data.page.page, key: key}).then(function (r) {
      var b = d.box.querySelector('[data-body]');
      if (!r.ok) { b.innerHTML = '<p class="p-6 text-red-600">' + esc(r.data.error || 'The history could not be loaded.') + '</p>'; return; }
      var v = r.data.versions || [];
      if (!v.length) { b.innerHTML = '<p class="p-6 text-gray-500">No saved version yet.</p>'; return; }
      b.innerHTML = '<div class="divide-y divide-gray-100">' + v.map(function (x, i) {
        return '<div class="px-6 py-3"><div class="flex items-center gap-2 text-xs text-gray-500"><span>' + esc(x.at) + ' · ' + esc(x.by) + '</span>' + (x.current ? '<span class="rounded bg-emerald-50 px-1.5 py-px font-semibold text-emerald-700">Current</span>' : '')
          + (!x.current && !x.secret ? '<button type="button" data-use="' + i + '" class="ml-auto font-medium text-blue-700 hover:underline">Use this version</button>' : '') + '</div>'
          + '<div class="mt-1 whitespace-pre-wrap text-[13px] text-gray-800 line-clamp-6">' + esc(x.value) + '</div></div>';
      }).join('') + '</div>';
      b.addEventListener('click', function (e) {
        var u = e.target.closest('[data-use]');
        if (!u) return;
        set(key, String(v[+u.dataset.use].value || ''));
        d.close();
        render();
        U.toast('That version is in the editor. Press Save to keep it.');
      });
    });
  }

  function switcher(anchor) {
    var others = st.data.pages || [];
    var d = U.dialog('<div class="p-3 border-b border-gray-200"><div class="relative"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400">' + ic(D.search) + '</span><input data-q autofocus aria-label="Find a page" placeholder="Find a page" class="w-full h-10 rounded-lg border border-gray-300 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30"></div></div>'
      + '<div data-list class="max-h-[60vh] overflow-y-auto p-1.5"></div>', {width: 'max-w-[420px]'});
    var paint = function () {
      var q = d.box.querySelector('[data-q]').value.trim().toLowerCase();
      d.box.querySelector('[data-list]').innerHTML = others.filter(function (p) { return !q || (p.page + ' ' + (p.page_id || '')).toLowerCase().indexOf(q) !== -1; }).map(function (p) {
        var cur = p.page === st.data.page.page;
        return '<a href="' + esc(cfg.base + '/' + pageRef(p)) + '" data-leave class="flex items-center gap-3 rounded-lg px-2.5 py-2 hover:bg-gray-100 ' + (cur ? 'bg-blue-50' : '') + '">' + U.avatar(p.page, 'w-7 h-7 text-[10px] rounded-lg')
          + '<span class="min-w-0"><span class="block truncate text-[13.5px] font-medium text-gray-900">' + esc(p.page) + '</span><span class="block text-[11.5px] font-mono text-gray-400">' + esc(p.page_id || '') + '</span></span>' + (cur ? '<span class="ml-auto text-blue-600">' + ic(D.check) + '</span>' : '') + '</a>';
      }).join('') || '<p class="p-4 text-sm text-gray-500">No page matches.</p>';
    };
    d.box.querySelector('[data-q]').addEventListener('input', paint);
    paint();
  }

  function copyValues() {
    api('row', 'GET', {page: st.data.page.page}).then(function (r) {
      if (!r.ok) { U.toast(r.data.error || 'Nothing was copied.', 'error'); return; }
      U.copyText(r.data.text).then(function (ok) {
        U.toast(ok ? 'Copied the whole row (' + r.data.columns.length + ' columns' + (dirtyCount() ? ', saved values' : '') + '). Paste it in Google Sheets or in Paste values.' : 'The browser did not allow copying.', ok ? null : 'error');
      });
    });
  }

  // ---- Paste values ----
  var GROUPS = [['product', 'Product', D.tag], ['messages', 'Messages', D.doc], ['followups', 'Follow-ups', D.clock], ['after_order', 'After order', D.send], ['comments', 'Comments', D.list], ['ai', 'AI', D.sparkle], ['images', 'Images', D.img]];
  var groupOf = function (f) { return f.kind === 'image' || f.kind === 'images' ? 'images' : f.group; };

  function pasteDialog() {
    var cols = st.data.row_columns || [], pg = st.data.page;
    var tab = 'row', rowPlan = [], other = {page: null, values: null}, picked = {messages: true, followups: true, after_order: true, comments: true}, off = {};
    var d = U.dialog(U.dialogHead(ic(D.paste, 'w-5 h-5'), 'Paste values', 'Into ' + pg.page + '. You see every change before it is applied.')
      + '<div class="px-4 sm:px-6 pt-4 shrink-0"><div class="inline-flex gap-1 rounded-xl bg-gray-100 p-1" role="tablist">'
      + '<button type="button" data-ptab="row" role="tab" class="inline-flex items-center gap-2 h-9 px-3.5 rounded-lg text-sm font-medium">' + ic(D.sheet) + 'Paste a row</button>'
      + '<button type="button" data-ptab="other" role="tab" class="inline-flex items-center gap-2 h-9 px-3.5 rounded-lg text-sm font-medium">' + ic(D.pages) + 'From another page</button></div></div>'
      + '<div data-pbody class="flex-1 min-h-0 overflow-y-auto"></div>'
      + '<div class="flex items-center gap-3 px-4 sm:px-6 h-16 border-t border-gray-200 bg-white shrink-0"><span class="hidden sm:inline min-w-0 truncate text-[13px] text-gray-500">Changes go into the editor. Nothing is saved until you press Save.</span>'
      + '<button type="button" data-close class="' + U.btn.ghost + ' ml-auto">Cancel</button><button type="button" data-papply class="' + U.btn.primary + '" disabled>' + ic(D.check) + 'Apply changes</button></div>', {width: 'max-w-[1000px]', height: 'h-[90vh] sm:h-[800px]'});
    var box = d.box, pbody = box.querySelector('[data-pbody]');
    var current = function () { var o = {}; st.data.fields.forEach(function (f) { o[f.key] = val(f.key); }); return o; };
    var changeRow = function (c, i) {
      var segs = U.diff(c.old, c.value), on = !off[c.key], f = F(c.key) || {};
      var cell = function (side) {
        if (f.kind === 'image' && (U.isImageUrl(c.old) || U.isImageUrl(c.value))) {
          var u = side === 'was' ? c.old : c.value;
          return u ? '<img src="' + esc(u) + '" alt="" loading="lazy" class="w-14 h-14 rounded-lg object-cover ring-1 ring-black/10 ' + (side === 'was' ? 'opacity-70' : '') + '">' : '<span class="text-gray-300">(empty)</span>';
        }
        return U.diffHtml(segs, side) || '<span class="text-gray-300">(empty)</span>';
      };
      return '<label class="grid grid-cols-[28px_1fr] sm:grid-cols-[28px_180px_1fr_1fr] gap-x-4 gap-y-1 items-start px-4 sm:px-5 py-2.5 border-b border-gray-100 cursor-pointer ' + (on ? '' : 'opacity-55') + '">'
        + '<span class="pt-0.5"><input type="checkbox" data-pick="' + esc(c.key) + '" ' + (on ? 'checked' : '') + ' class="sr-only">' + U.cbx(on) + '</span>'
        + '<div><div class="text-[13px] font-medium text-gray-900">' + esc(c.label) + '</div><div class="text-[11px] text-gray-400">' + esc((TABS.find(function (t) { return t[0] === f.group; }) || ['', ''])[1]) + '</div>'
        + (c.note ? '<div class="text-[11px] ' + (c.note === 'Not sure: check this' ? 'text-amber-700' : 'text-gray-500') + '">' + esc(c.note) + '</div>' : '') + '</div>'
        + '<div class="col-start-2 sm:col-start-auto text-[13px] leading-[1.45] text-gray-500 line-clamp-2">' + cell('was') + '</div><div class="col-start-2 sm:col-start-auto text-[13px] leading-[1.45] text-gray-800 line-clamp-2">' + cell('new') + '</div></label>';
    };
    var list = function (changes, same, note) {
      return '<div class="mt-5 mx-4 sm:mx-6 mb-5 rounded-xl border border-gray-200 overflow-hidden">'
        + '<div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 sm:px-5 py-2.5 bg-gray-50 border-b border-gray-200"><span class="text-[13px] font-semibold text-gray-900">What will change</span>'
        + '<span class="text-[13px] text-gray-500">' + changes.length + ' of ' + (changes.length + same) + ' fields are different · ' + same + ' are the same and hidden</span>' + (note ? '<span class="text-[13px] text-amber-700">' + note + '</span>' : '') + '</div>'
        + '<div class="hidden sm:grid grid-cols-[28px_180px_1fr_1fr] gap-4 px-5 py-2 text-[11px] font-semibold uppercase tracking-wide text-gray-400 border-b border-gray-100"><span></span><span>Field</span><span>Current</span><span>New</span></div>'
        + (changes.length ? changes.map(changeRow).join('') : '<p class="px-5 py-6 text-sm text-gray-500">Nothing to change.</p>') + '</div>';
    };
    var applyBtn = function (n) {
      var b = box.querySelector('[data-papply]');
      b.disabled = !n;
      b.innerHTML = ic(D.check) + 'Apply ' + U.plural(n, 'change');
    };

    // Paste a row
    // Amendment 421-4: Auto by default (P.autoStart: the page's name or ID first is the old Sheets layout, else PRICE).
    var rowText = '', startKey = 'auto', blanks = 'keep';
    // Spec 427: the old grid's paste (specs 141/152). The AI picks each value's field (paste-map) with the header names or
    // the old sheet order from "Starting at field" as its guesses, then the Seq order rule; without an answer (AI off or
    // failed, 30 s) the header/position mapping is used, as the old grid did. ai.seq: only the last paste's answer counts.
    var ai = {seq: 0, state: null, row: null, mapping: null, missing: [], note: ''}, aiTimer = null, AI_WAIT_MS = 30000;
    var startFor = function () { return startKey === 'auto' ? P.autoStart(rowText, [{page: pg.page, page_id: pg.page_id}], cols) : startKey; };
    var askAi = function () {
      clearTimeout(aiTimer);
      var seq = ++ai.seq, row = rowText.trim() && !P.isCopy(rowText) ? P.aiRow(rowText, cols, true) : null;
      ai = {seq: seq, state: row ? 'asking' : null, row: row, mapping: null, missing: [], note: ''};
      if (!row) return;
      var guesses = P.positionKeys(rowText, cols, startFor(), true);
      aiTimer = setTimeout(function () {
        Promise.race([api('paste-map', 'POST', {page: pg.page, cells: row.cells, header: row.header, guesses: guesses}),
          new Promise(function (ok) { setTimeout(function () { ok({ok: false, data: {}}); }, AI_WAIT_MS); })]).then(function (r) {
          if (seq !== ai.seq) return;
          off = {}; // the answer replaces the preview: every field is ticked again
          if (r.ok && Array.isArray(r.data.mapping)) { ai.state = 'mapped'; ai.mapping = r.data.mapping; ai.missing = Array.isArray(r.data.missing) ? r.data.missing : []; }
          else {
            ai.state = 'fallback';
            ai.note = r.data.note || (r.status === 429 && r.data.error ? r.data.error + ' The header/position mapping was used.' : 'AI could not map this paste, so the header/position mapping was used.');
          }
          if (tab === 'row') paintRow(false);
        });
      }, 400);
    };
    var planRow = function () {
      rowPlan = [];
      var note = '';
      if (!rowText.trim()) return {html: '', n: 0};
      var cur = current(), changes = [], same = 0;
      if (P.isCopy(rowText)) {
        var c = P.readCopy(rowText);
        if (c.error) return {html: '<p class="mx-6 mt-4 text-sm text-red-600">' + esc(c.error) + '</p>', n: 0};
        Object.keys(c.values).forEach(function (k) {
          var f = F(k);
          if (!f || !f.editable || f.secret) return;
          var v = String(c.values[k]);
          if (v === (cur[k] || '')) same++; else changes.push({key: k, label: f.label, old: cur[k] || '', value: v});
        });
      } else if (ai.state === 'asking') {
        return {html: '<p class="mx-6 mt-4 text-sm text-gray-500">Asking AI which field each value goes to…</p>', n: 0};
      } else if (ai.state === 'mapped') {
        var m = P.aiChanges({cells: ai.row.cells, mapping: ai.mapping, fields: st.data.fields.filter(shown), current: cur, blanksEmpty: blanks === 'clear'});
        changes = m.changes; same = m.same;
        var item = P.itemMismatch(ai.row.cells, ai.row.cells.map(function (_, i) { var x = ai.mapping.find(function (y) { return y && y.cell === i; }); return x ? x.key : null; }), cur.item_name_in_jnt_dashboard);
        var miss = P.missingText(ai.missing);
        note = ['AI picked a field for each value: check them.', m.conflicts.length ? 'Two values went to ' + m.conflicts.join(', ') + ': the first one is shown.' : '',
          miss ? miss.text : '', item ? 'The pasted texts mention ' + item.pasted + "; this page's item is " + item.page + '. Check you copied the right row.' : ''].filter(Boolean).join(' ');
      } else {
        var res = P.plan({text: rowText, columns: cols, targets: [{page: pg.page, cells: cur}], startKey: startFor(), blanksEmpty: blanks === 'clear', firstRowOnly: true, sheet: true});
        if (res.error) return {html: '<p class="mx-6 mt-4 text-sm text-red-600">' + esc(res.error) + '</p>', n: 0};
        var notes = [ai.note];
        res.changes.forEach(function (c) {
          var f = F(c.key);
          if (!f || !f.editable || f.secret || c.key === 'shop_details') return;
          if (c.status === 'changed') changes.push({key: c.key, label: f.label, old: c.old, value: c.value});
          else if (c.status === 'flagged') notes.push('Some cells are not image links and are left out.');
          else same++;
        });
        // The old grid's notes (spec 427): the header's names that are not a field, the rows past the first.
        if (res.ignored.length) notes.push('Not a field, ignored: ' + res.ignored.join(', ') + '.');
        if (res.extraRows) notes.push('Only the first row is used.');
        note = notes.filter(function (x, i) { return x && notes.indexOf(x) === i; }).join(' ');
      }
      rowPlan = changes;
      return {html: list(changes, same, note), n: changes.filter(function (c) { return !off[c.key]; }).length};
    };
    var cells = function () { return rowText.trim() && !P.isCopy(rowText) ? (P.parseTsv(rowText)[0] || []).length : 0; };
    var paintRow = function (full) {
      var p = planRow();
      if (full) {
        pbody.innerHTML = '<div class="px-4 sm:px-6 pt-5"><label class="block text-[13px] font-medium text-gray-700 mb-1.5" for="p-text">Paste a row copied from Google Sheets or from Copy values</label>'
          + '<div class="relative rounded-xl border-2 border-blue-500/70 ring-4 ring-blue-100 bg-white"><textarea id="p-text" data-ptext rows="4" autofocus class="block w-full resize-none rounded-xl px-3.5 py-3 font-mono text-[12px] leading-[1.6] text-gray-600 focus:outline-none" placeholder="Click here and press Ctrl+V">' + esc(rowText) + '</textarea>'
          + '<span data-pcells class="absolute right-3 bottom-2.5"></span></div>'
          + '<div class="mt-4 flex flex-wrap items-center gap-x-8 gap-y-3"><label class="flex items-center gap-2.5 text-[13px] font-medium text-gray-700">Starting at field<select data-pstart class="h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm">'
          + '<option value="auto"' + (startKey === 'auto' ? ' selected' : '') + '>Auto</option>'
          + cols.map(function (c) { return '<option value="' + esc(c.key) + '"' + (c.key === startKey ? ' selected' : '') + '>' + esc(c.key === '_page' ? 'Page name (column A)' : c.label) + '</option>'; }).join('') + '</select></label>'
          + '<div class="flex items-center gap-4" role="radiogroup" aria-label="Blank cells"><span class="text-[13px] font-medium text-gray-700">Blank cells</span>'
          + ['keep', 'clear'].map(function (k) { return '<label class="inline-flex items-center gap-2 text-sm"><input type="radio" name="p-blanks" value="' + k + '"' + (blanks === k ? ' checked' : '') + ' class="text-blue-600">' + (k === 'keep' ? 'Keep current' : 'Clear') + '</label>'; }).join('') + '</div></div></div>'
          + '<div data-plist></div>';
      }
      var n = cells();
      box.querySelector('[data-pcells]').innerHTML = n ? '<span class="inline-flex items-center gap-1.5 rounded-md bg-emerald-50 px-2 py-0.5 text-[11.5px] font-medium text-emerald-700 ring-1 ring-inset ring-emerald-200">' + ic(D.check, 'w-3 h-3') + '1 row · ' + n + ' cells read</span>' : '';
      box.querySelector('[data-plist]').innerHTML = p.html;
      applyBtn(p.n);
    };

    // From another page
    var planOther = function () {
      if (!other.values) return {changes: [], same: 0};
      var cur = current(), changes = [], same = 0;
      st.data.fields.forEach(function (f) {
        if (!f.editable || f.secret || !Object.prototype.hasOwnProperty.call(other.values, f.key) || !picked[groupOf(f)]) return;
        var v = other.values[f.key] || '';
        if (v === (cur[f.key] || '')) same++; else changes.push({key: f.key, label: f.label, old: cur[f.key] || '', value: v});
      });
      return {changes: changes, same: same};
    };
    var paintOther = function (full) {
      var others = (st.data.pages || []).filter(function (p) { return p.page !== pg.page; });
      if (full) {
        pbody.innerHTML = '<div class="px-4 sm:px-6 py-5 space-y-6"><div><label class="block text-[13px] font-medium text-gray-700 mb-1.5" for="p-q">Copy from page</label>'
          + '<div class="rounded-xl border border-gray-300 bg-white shadow-sm"><div class="relative border-b border-gray-200"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400">' + ic(D.search) + '</span><input id="p-q" data-pq autofocus class="w-full h-11 rounded-t-xl pl-9 pr-3 text-sm placeholder:text-gray-400 focus:outline-none" placeholder="Find a page"></div>'
          + '<div data-ppages class="max-h-48 overflow-y-auto"></div></div></div>'
          + '<div><div class="flex items-center mb-2"><span class="text-[13px] font-medium text-gray-700">What to copy</span><button type="button" data-pall class="ml-auto text-[13px] font-medium text-blue-700 hover:underline">Select all</button></div>'
          + '<div data-pgroups class="grid grid-cols-2 sm:grid-cols-4 gap-2.5"></div><p data-psum class="mt-3 text-[13px] text-gray-500"></p></div></div><div data-plist></div>';
      }
      var q = (box.querySelector('[data-pq]').value || '').trim().toLowerCase();
      box.querySelector('[data-ppages]').innerHTML = others.filter(function (p) { return !q || (p.page + ' ' + (p.page_id || '')).toLowerCase().indexOf(q) !== -1; }).slice(0, 100).map(function (p) {
        var sel = other.page === p.page;
        return '<button type="button" data-ppage="' + esc(p.page) + '" class="flex w-full items-center gap-3 px-3 py-2.5 text-left border-b border-gray-100 last:border-0 ' + (sel ? 'bg-blue-50' : 'hover:bg-gray-50') + '">' + U.avatar(p.page, 'w-8 h-8 text-[11px] rounded-lg')
          + '<span class="min-w-0"><span class="block text-[13.5px] font-medium text-gray-900">' + esc(p.page) + '</span><span class="block text-[11.5px] font-mono text-gray-400">' + esc(p.page_id || '') + '</span></span>' + (sel ? '<span class="ml-auto text-blue-600">' + ic(D.check) + '</span>' : '') + '</button>';
      }).join('') || '<p class="px-3 py-3 text-sm text-gray-500">No other page matches.</p>';
      var countIn = function (g) { return st.data.fields.filter(function (f) { return f.editable && !f.secret && groupOf(f) === g && other.values && (other.values[f.key] || '').trim(); }).length; };
      box.querySelector('[data-pgroups]').innerHTML = GROUPS.map(function (g) {
        var on = !!picked[g[0]], n = other.values ? countIn(g[0]) : null;
        return '<button type="button" data-pgroup="' + g[0] + '" aria-pressed="' + on + '" class="flex items-center gap-3 rounded-xl border ' + (on ? 'border-blue-300 bg-blue-50/60' : 'border-gray-200 bg-white hover:bg-gray-50') + ' px-3.5 py-3 text-left">' + U.cbx(on)
          + '<span class="' + (on ? 'text-blue-600' : 'text-gray-400') + '">' + ic(g[2]) + '</span><span><span class="block text-[13.5px] font-medium text-gray-900">' + g[1] + '</span><span class="block text-xs text-gray-500">' + (n === null ? '&nbsp;' : U.plural(n, 'field')) + '</span></span></button>';
      }).join('');
      var p = planOther(), picks = p.changes.filter(function (c) { return !off[c.key]; });
      var kept = GROUPS.filter(function (g) { return !picked[g[0]]; }).map(function (g) { return g[1].toLowerCase(); });
      box.querySelector('[data-psum]').innerHTML = other.values ? 'From ' + esc(other.page) + ': <b class="font-semibold text-gray-700">' + U.plural(picks.length, 'field') + '</b> will change. The page name and page ID stay as they are' + (kept.length ? ', and so do ' + esc(kept.join(', ')) : '') + '.' : (other.page ? 'Loading ' + esc(other.page) + '…' : 'Pick a page.');
      box.querySelector('[data-plist]').innerHTML = other.values ? list(p.changes, p.same) : '';
      rowPlan = p.changes;
      applyBtn(picks.length);
    };

    var paint = function (full) {
      box.querySelectorAll('[data-ptab]').forEach(function (b) {
        var a = b.dataset.ptab === tab;
        b.setAttribute('aria-selected', a);
        b.className = 'inline-flex items-center gap-2 h-9 px-3.5 rounded-lg text-sm font-medium ' + (a ? 'bg-white text-gray-900 shadow-sm ring-1 ring-gray-200' : 'text-gray-500 hover:text-gray-800');
      });
      if (tab === 'row') paintRow(full); else paintOther(full);
    };
    box.addEventListener('input', function (e) {
      if (e.target.matches('[data-ptext]')) { rowText = e.target.value; off = {}; askAi(); paintRow(false); }
      if (e.target.matches('[data-pq]')) paintOther(false);
    });
    box.addEventListener('change', function (e) {
      if (e.target.matches('[data-pstart]')) { startKey = e.target.value; askAi(); paintRow(false); }
      if (e.target.name === 'p-blanks') { blanks = e.target.value; paintRow(false); }
      if (e.target.matches('[data-pick]')) { var k = e.target.dataset.pick; if (off[k]) delete off[k]; else off[k] = true; paint(false); }
    });
    box.addEventListener('click', function (e) {
      var x;
      if ((x = e.target.closest('[data-ptab]'))) { tab = x.dataset.ptab; off = {}; paint(true); return; }
      if ((x = e.target.closest('[data-ppage]'))) {
        other = {page: x.dataset.ppage, values: null}; off = {};
        paintOther(false);
        var ref = (st.data.pages.find(function (p) { return p.page === other.page; }) || {}).page_id || other.page, want = other.page;
        api('values', 'GET', {page: ref}).then(function (r) {
          if (other.page !== want) return;
          if (!r.ok) { U.toast(r.data.error || 'That page could not be read.', 'error'); return; }
          other.values = r.data.values;
          paintOther(false);
        });
        return;
      }
      if ((x = e.target.closest('[data-pgroup]'))) { picked[x.dataset.pgroup] = !picked[x.dataset.pgroup]; paintOther(false); return; }
      if (e.target.closest('[data-pall]')) { GROUPS.forEach(function (g) { picked[g[0]] = true; }); paintOther(false); }
    });
    box.querySelector('[data-papply]').addEventListener('click', function () {
      var n = 0;
      rowPlan.forEach(function (c) { if (!off[c.key]) { set(c.key, c.value); n++; } });
      d.close();
      render();
      U.toast(U.plural(n, 'change') + ' applied. Press Save to keep them.');
    });
    paint(true);
  }

  // ---- Save ----
  function save(force) {
    if (st.saving || !dirtyCount()) return;
    var pg = st.data.page, changes = {};
    changedKeys().forEach(function (k) {
      var f = F(k);
      if (f && [...st.draft[k]].length > f.max && f.max < 50000) return;
      changes[k] = {value: st.draft[k], was: st.saved[k] || ''};
    });
    var over = changedKeys().filter(function (k) { var f = F(k); return f && [...st.draft[k]].length > f.max; });
    if (over.length && !window.confirm(over.map(function (k) { return F(k).label; }).join(', ') + ': longer than Messenger sends in one message. Save anyway?')) return;
    over.forEach(function (k) { changes[k] = {value: st.draft[k], was: st.saved[k] || ''}; });
    var flowChanged = st.flow !== null && st.flow !== (pg.flow || ''), activeChanged = st.active !== null && st.active !== pg.active, viaChanged = st.via !== null && st.via !== pg.provider;
    var typeChanged = st.ptype !== null && st.ptype !== ptype();
    var wantActive = st.active, wantVia = st.via;
    st.saving = true; repaintStatus();
    var body = {page: pg.page, changes: changes, force: !!force};
    // Amendment 421-4: the flow the editor loaded goes too, for the same conflict check as the fields.
    if (flowChanged) { body.flow = st.flow; body.flow_was = pg.flow || ''; }
    // Amendment 424-1: the type the editor loaded goes too, for the same conflict check.
    if (typeChanged) { body.page_type = st.ptype; body.page_type_was = ptype(); }
    var after = [];
    var step1 = Object.keys(changes).length || flowChanged || typeChanged ? api('save', 'POST', body) : Promise.resolve({ok: true, status: 200, data: null});
    step1.then(function (r) {
      if (r.status === 409) { st.saving = false; repaintStatus(); conflict(r.data); return; }
      if (!r.ok) {
        st.saving = false; repaintStatus();
        var errs = (r.data.errors || []).map(function (e) { return e.label + ': ' + e.error; }).join('\n');
        U.toast((r.data.error || 'Nothing was saved.') + (errs ? ' ' + errs : ''), 'error');
        return;
      }
      var chain = Promise.resolve();
      if (viaChanged) chain = chain.then(function () { return api('provider', 'POST', {pages: [pg.page], provider: wantVia}).then(function (x) {
        if (x.status === 409 && window.confirm(x.data.message || x.data.error || 'Continue?')) return api('provider', 'POST', {pages: [pg.page], provider: wantVia, confirm: true}).then(function (y) { if (!y.ok) after.push('Replies via: ' + (y.data.error || y.status)); });
        if (!x.ok) after.push('Replies via: ' + (x.data.error || x.status));
      }); });
      if (activeChanged) chain = chain.then(function () { return api('active', 'POST', {page: pg.page, on: wantActive}).then(function (x) {
        if (x.status === 409 && x.data.needs_confirm && window.confirm(x.data.message || x.data.error || 'Switch on anyway?')) return api('active', 'POST', {page: pg.page, on: wantActive, confirm: true}).then(function (y) { if (!y.ok || y.data.error) after.push('Bot: ' + (y.data.error || y.status)); });
        if (!x.ok || x.data.error) after.push('Bot: ' + (x.data.error || x.status));
      }); });
      return chain.then(function () { return api('page', 'GET', {page: pg.page_id || pg.page}); }).then(function (x) {
        st.saving = false;
        if (x.ok) take(x.data);
        render();
        U.toast(after.length ? 'Saved, but: ' + after.join('; ') : 'Saved.', after.length ? 'error' : null);
      });
    });
  }

  // The draft's own value of a conflict: the type and the flow are no fields.
  function mine(c) {
    if (c.key === 'page_type') return (st.data.page_types || {})[st.ptype] || st.ptype || '';
    if (c.key === 'flow') return st.flow !== null ? st.flow : '';
    return val(c.key);
  }

  function conflict(data) {
    var d = U.dialog(U.dialogHead(ic(D.alert, 'w-5 h-5'), 'Someone else changed this page', data.error || '', 'bg-amber-50 text-amber-700')
      + '<div class="flex-1 min-h-0 overflow-y-auto divide-y divide-gray-100">' + (data.conflicts || []).map(function (c) {
        return '<div class="px-6 py-3"><div class="text-[13px] font-medium text-gray-900">' + esc(c.label) + '</div><div class="mt-1 text-xs text-gray-500">Now saved:</div><div class="whitespace-pre-wrap text-[13px] text-gray-700 line-clamp-4">' + esc(c.current || '(empty)') + '</div>'
          + '<div class="mt-1 text-xs text-gray-500">Yours:</div><div class="whitespace-pre-wrap text-[13px] text-gray-900 line-clamp-4">' + esc(mine(c) || '(empty)') + '</div></div>';
      }).join('') + '</div>'
      + '<div class="flex flex-wrap items-center gap-3 px-6 py-3 border-t border-gray-200 shrink-0"><button type="button" data-reload class="' + U.btn.ghost + '">Take theirs for these fields</button>'
      + '<button type="button" data-close class="' + U.btn.ghost + ' ml-auto">Cancel</button><button type="button" data-force class="' + U.btn.primary + '">Save mine anyway</button></div>', {width: 'max-w-[700px]', height: 'max-h-[85vh]'});
    d.box.querySelector('[data-force]').addEventListener('click', function () { d.close(); save(true); });
    d.box.querySelector('[data-reload]').addEventListener('click', function () {
      (data.conflicts || []).forEach(function (c) {
        if (c.key === 'page_type') { st.data.page.page_type = c.value || ptype(); st.ptype = null; return; }
        st.saved[c.key] = c.current; delete st.draft[c.key];
      });
      d.close(); render();
    });
  }

  // ---- Events ----
  root.addEventListener('input', function (e) {
    var k = e.target.dataset && e.target.dataset.key;
    if (!k) return;
    set(k, e.target.value);
    if (e.target.tagName === 'TEXTAREA') U.fit(e.target);
    var f = F(k), n = [...e.target.value].length, c = root.querySelector('[data-count="' + k + '"]');
    if (c && f) { c.textContent = n.toLocaleString() + ' / ' + f.max.toLocaleString(); c.classList.toggle('text-red-600', n > f.max); c.classList.toggle('font-medium', n > f.max); }
    repaintStatus();
  });
  root.addEventListener('focusout', function (e) {
    // Repaint the "Edited" marks once the person leaves a field (not on every key).
    if (e.target.dataset && e.target.dataset.key) setTimeout(function () { if (!root.contains(document.activeElement) || !document.activeElement.dataset.key) render(); }, 0);
  });
  root.addEventListener('change', function (e) {
    if (e.target.matches('[data-flow]')) { st.flow = e.target.value === (st.data.page.flow || '') ? null : e.target.value; render(); }
    if (e.target.matches('[data-via]')) { st.via = e.target.value === st.data.page.provider ? null : e.target.value; render(); }
    if (e.target.matches('[data-ptype]')) { st.ptype = e.target.value === ptype() ? null : e.target.value; render(); }
  });
  root.addEventListener('click', function (e) {
    // Spec 421b (bug 4): U.hit, never closest(): the screen's own box carries data-generate and other settings.
    var x, t = e.target;
    if ((x = U.hit(root, t, '[data-tab]'))) { e.preventDefault(); st.tab = x.dataset.tab; history.replaceState(null, '', '#' + st.tab); render(); return; }
    if ((x = U.hit(root, t, '[data-tab-go]'))) { st.tab = x.dataset.tabGo; history.replaceState(null, '', '#' + st.tab); render(); return; }
    if ((x = U.hit(root, t, '[data-active]'))) { var now = st.active !== null ? st.active : st.data.page.active; st.active = !now === st.data.page.active ? null : !now; render(); return; }
    if (U.hit(root, t, '[data-generate]')) { generate(null); return; }
    if ((x = U.hit(root, t, '[data-regen]'))) { generate({only: [x.dataset.regen]}); return; }
    if (U.hit(root, t, '[data-save]')) { save(false); return; }
    if (U.hit(root, t, '[data-discard]')) { if (window.confirm('Discard ' + U.plural(dirtyCount(), 'unsaved change') + '?')) { st.draft = {}; st.flow = null; st.active = null; st.via = null; st.ptype = null; render(); } return; }
    if ((x = U.hit(root, t, '[data-undo]'))) { delete st.draft[x.dataset.undo]; render(); return; }
    if ((x = U.hit(root, t, '[data-field-history]'))) { fieldHistory(x.dataset.fieldHistory); return; }
    if ((x = U.hit(root, t, '[data-enlarge]'))) { enlarge(x.dataset.enlarge); return; }
    if ((x = U.hit(root, t, '[data-replace]'))) { replaceImage(x.dataset.replace); return; }
    if (U.hit(root, t, '[data-copy-values]')) { copyValues(); return; }
    if (U.hit(root, t, '[data-paste]')) { pasteDialog(); return; }
    if (U.hit(root, t, '[data-preview]')) { U.previewDialog(api, st.data.page); if (dirtyCount()) U.toast('The preview shows the saved values.'); return; }
    if (U.hit(root, t, '[data-history]')) { U.historyDialog(api, st.data.page); return; }
    if ((x = U.hit(root, t, '[data-switcher]'))) { switcher(x); return; }
    if ((x = U.hit(root, t, '[data-phone-more]'))) {
      U.menu(x, [{icon: ic(D.copy), label: 'Copy values', run: copyValues}, {icon: ic(D.paste), label: 'Paste values', run: pasteDialog},
        {icon: ic(D.eye), label: 'Preview', run: function () { U.previewDialog(api, st.data.page); }}, {icon: ic(D.hist), label: 'History', run: function () { U.historyDialog(api, st.data.page); }}], {width: 'w-48'});
      return;
    }
    if ((x = U.hit(root, t, '[data-photo-add]'))) {
      pickPicture('product_photos', function (u) { set('product_photos', val('product_photos').split('\n').filter(function (l) { return l.trim(); }).concat([u]).slice(0, 5).join('\n')); });
      return;
    }
    if ((x = U.hit(root, t, '[data-photo-remove]'))) {
      var ph = val('product_photos').split('\n').filter(function (l) { return l.trim(); });
      ph.splice(+x.dataset.photoRemove, 1);
      set('product_photos', ph.join('\n')); render(); return;
    }
    if ((x = U.hit(root, t, '[data-step-delete]'))) {
      var b = x.dataset.stepDelete.split(':'), l3 = steps(b[0]), it = l3[+b[1] - 1];
      if ((it[0] || it[1]).trim() && !window.confirm('Delete step ' + b[1] + '? The steps after it move up. Nothing is saved until you press Save.')) return;
      l3.splice(+b[1] - 1, 1); writeSteps(b[0], l3); return;
    }
    if ((x = U.hit(root, t, '[data-step-move]'))) { var m = x.dataset.stepMove.split(':'); move(m[0], +m[1], +m[1] + (+m[2])); return; }
  });
  function move(tab, from, to) {
    var l = steps(tab);
    if (to < 1 || to > l.length || from === to) return;
    var it = l.splice(from - 1, 1)[0];
    l.splice(to - 1, 0, it);
    writeSteps(tab, l);
  }
  // Drag a step by its handle onto another step.
  root.addEventListener('dragstart', function (e) {
    var h = e.target.closest && e.target.closest('[data-drag]');
    if (!h) return;
    st.dragFrom = h.dataset.drag;
    e.dataTransfer.effectAllowed = 'move';
    try { e.dataTransfer.setData('text/plain', st.dragFrom); } catch (err) { /* old browsers */ }
  });
  root.addEventListener('dragover', function (e) {
    var row = e.target.closest && e.target.closest('[data-step]');
    if (!row || !st.dragFrom || row.dataset.step.split(':')[0] !== st.dragFrom.split(':')[0]) return;
    e.preventDefault();
    root.querySelectorAll('.cbp-drop').forEach(function (r) { r.classList.remove('cbp-drop'); });
    row.classList.add('cbp-drop');
  });
  root.addEventListener('drop', function (e) {
    var row = e.target.closest && e.target.closest('[data-step]');
    if (!row || !st.dragFrom) return;
    e.preventDefault();
    var a = st.dragFrom.split(':'), b = row.dataset.step.split(':');
    st.dragFrom = null;
    if (a[0] === b[0]) move(a[0], +a[1], +b[1]);
  });
  root.addEventListener('dragend', function () { st.dragFrom = null; root.querySelectorAll('.cbp-drop').forEach(function (r) { r.classList.remove('cbp-drop'); }); });
  root.addEventListener('keydown', function (e) {
    var h = e.target.closest && e.target.closest('[data-drag]');
    if (!h || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) return;
    e.preventDefault();
    var a = h.dataset.drag.split(':');
    move(a[0], +a[1], +a[1] + (e.key === 'ArrowUp' ? -1 : 1));
  });

  // The unsaved-changes guard: leaving by a link of this page asks; closing or reloading the tab gets the browser's own ask.
  on(document, 'click', function (e) {
    var a = e.target.closest('a[href]');
    if (!a || !st.data || !dirtyCount() || a.target === '_blank' || a.getAttribute('href').charAt(0) === '#') return;
    if (!window.confirm('You have ' + U.plural(dirtyCount(), 'unsaved change') + '. Leave without saving?')) e.preventDefault();
    else st.leaving = true;
  }, true);
  var guard = function (e) { if (st.data && !st.leaving && dirtyCount()) { e.preventDefault(); e.returnValue = ''; } };
  on(window, 'beforeunload', guard);
  on(window, 'resize', function () { U.fit(root); });
  on(window, 'hashchange', function () { var t = location.hash.slice(1); if (TABS.some(function (x) { return x[0] === t; }) && t !== st.tab) { st.tab = t; render(); } });

  // Generate (chatbot-page-generate.js) works on this editor's draft through ctx.
  var ctx = {st: st, set: function (k, v) { set(k, v); }, render: function () { render(); }, api: api, F: F, val: function (k) { return val(k); }, pick: function (k, done) { pickPicture(k, done); }};
  function generate(opts) {
    if (!window.CbGenerate || !st.data) { U.toast('Generate is not available here.', 'error'); return; }
    window.CbGenerate.open(ctx, opts);
  }
  render();
  load();
  return function () { offs.forEach(function (f) { f(); }); U.closeMenus(); };
  }

  // ---- Spec 433: Replace with a link ----
  var LINK_ERROR = 'Use an image link that starts with http:// or https:// and ends in .jpg, .png, .webp or .gif.';
  /** Why a typed link cannot be the image (null: it can). Paste's image rule (ChatbotPaste.isImageValue), not a new one. */
  function imageLinkError(v) {
    return window.ChatbotPaste.isImageValue(String(v == null ? '' : v).trim()) ? null : LINK_ERROR;
  }
  /** The Replace choice: "Upload a file", or "Use a link" (a box and Use, in a form so Enter submits it). */
  function imageChoiceHtml(label) {
    var U = window.CbUi;
    return U.dialogHead(U.ic(U.D.img, 'w-5 h-5'), 'Replace: ' + label, 'Upload a file, or use a link to an image you already have.')
      + '<div class="p-6 space-y-5">'
      + '<button type="button" data-img-upload class="' + U.btn.ghost + ' w-full justify-center">' + U.ic(U.D.upload) + 'Upload a file</button>'
      + '<form data-img-link-form novalidate class="space-y-2">'
      + '<label for="cbp-img-link" class="block text-[13px] font-medium text-gray-700">Use a link</label>'
      + '<div class="flex gap-2"><input id="cbp-img-link" data-img-link type="url" inputmode="url" autocomplete="off" spellcheck="false" aria-describedby="cbp-img-link-error" placeholder="https://…/picture.jpg" class="flex-1 min-w-0 h-10 rounded-lg border border-gray-300 px-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">'
      + '<button type="submit" class="' + U.btn.primary + '">Use</button></div>'
      + '<p id="cbp-img-link-error" data-img-link-error role="alert" class="text-xs text-red-600" hidden></p>'
      + '</form></div>';
  }
  /** Opens the choice (U.dialog: Esc and Close shut it). upload() runs after it closes; use(url) only for an image link. */
  function imageChoice(label, upload, use) {
    var d = window.CbUi.dialog(imageChoiceHtml(label), {width: 'max-w-[520px]'});
    var box = d.box, input = box.querySelector('[data-img-link]'), note = box.querySelector('[data-img-link-error]');
    box.querySelector('[data-img-upload]').addEventListener('click', function () { d.close(); upload(); });
    box.querySelector('[data-img-link-form]').addEventListener('submit', function (e) {
      e.preventDefault();
      var v = input.value.trim(), err = imageLinkError(v);
      if (err) { note.textContent = err; note.hidden = false; input.setAttribute('aria-invalid', 'true'); input.focus(); return; }
      d.close();
      use(v);
    });
    // A new try clears the old message.
    input.addEventListener('input', function () { note.hidden = true; input.removeAttribute('aria-invalid'); });
    return d;
  }

  /**
   * Spec 437: what a field uses with $value in the editor (the draft or the saved value): the page's own value, the
   * default of the page's type (field.default, field.default_since from the site) or nothing. {source, text}.
   */
  function contentSource(f, value) {
    if (f && (f.secret || String(value || '').trim() !== '')) return {source: 'own', text: 'Page\'s own'};
    if (f && f['default']) return {source: 'default', text: 'Default · since ' + (f.default_since || '')};
    return {source: 'empty', text: 'Empty'};
  }

  window.CbPageEditor = {mount: mount, imageLinkError: imageLinkError, imageChoiceHtml: imageChoiceHtml, imageChoice: imageChoice, LINK_ERROR: LINK_ERROR, contentSource: contentSource};
  var el = document.getElementById('cbp-editor');
  if (el && el.dataset.mount !== 'manual') mount(el);
})();
