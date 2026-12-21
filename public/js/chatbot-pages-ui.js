// Spec 421: shared pieces of the new page settings screens (list and editor): icons, avatars, pills, the API call, a
// dialog shell and a small toast. Plain script, not a module: it puts one name on the page, CbUi. Every text from the
// server goes through esc() before it is put in HTML.
(function (root) {
  'use strict';

  var esc = function (s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  };
  var ic = function (d, c) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="' + (c || 'w-4 h-4') + ' shrink-0">' + d + '</svg>'; };
  var D = {
    search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    dots: '<circle cx="5" cy="12" r="1.3" fill="currentColor"/><circle cx="12" cy="12" r="1.3" fill="currentColor"/><circle cx="19" cy="12" r="1.3" fill="currentColor"/>',
    grip: '<circle cx="9" cy="6" r="1.2" fill="currentColor"/><circle cx="15" cy="6" r="1.2" fill="currentColor"/><circle cx="9" cy="12" r="1.2" fill="currentColor"/><circle cx="15" cy="12" r="1.2" fill="currentColor"/><circle cx="9" cy="18" r="1.2" fill="currentColor"/><circle cx="15" cy="18" r="1.2" fill="currentColor"/>',
    chev: '<path d="m6 9 6 6 6-6"/>',
    right: '<path d="m9 18 6-6-6-6"/>',
    hist: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
    link: '<path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
    refresh: '<path d="M20 12a8 8 0 1 1-2.3-5.7L20 8"/><path d="M20 3v5h-5"/>',
    img: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/>',
    trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
    upload: '<path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
    x: '<path d="M6 6l12 12M18 6 6 18"/>',
    back: '<path d="m15 18-6-6 6-6"/>',
    key: '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M17 6l3 3"/>',
    hook: '<circle cx="6" cy="17" r="3"/><circle cx="18" cy="17" r="3"/><circle cx="12" cy="6" r="3"/><path d="M9 17h6M7.5 14.5 10.5 8.5M16.5 14.5 13.5 8.5"/>',
    table: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16"/>',
    tag: '<path d="M20 12 12 20 4 12V4h8z"/><circle cx="8.5" cy="8.5" r="1.5"/>',
    list: '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
    clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    check: '<path d="m5 12 5 5L20 7"/>',
    send: '<path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4z"/>',
    alert: '<path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
    copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h8"/>',
    paste: '<rect x="6" y="4" width="12" height="17" rx="2"/><path d="M9 4V3h6v1M9 10h6M9 14h4"/>',
    eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
    sort: '<path d="M7 4v16M4 17l3 3 3-3M17 20V4M14 7l3-3 3 3"/>',
    flow: '<circle cx="6" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="M8.5 6H14a4 4 0 0 1 4 4v5.5"/>',
    sparkle: '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
    doc: '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/>',
    sheet: '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18"/>',
    pages: '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="8" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/><rect x="13" y="13" width="8" height="8" rx="1.5"/>',
    expand: '<path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/>',
    down: '<path d="M12 5v14M6 13l6 6 6-6"/>'
  };
  var fb = function (c) { return '<svg viewBox="0 0 24 24" aria-label="Facebook page" class="' + (c || 'w-4 h-4') + ' shrink-0"><circle cx="12" cy="12" r="12" fill="#1877F2"/><path fill="#fff" d="M13.4 19v-6h2l.3-2.4h-2.3V9.1c0-.7.2-1.2 1.2-1.2h1.2V5.8c-.2 0-1-.1-1.8-.1-1.8 0-3 1.1-3 3.1v1.8h-2V13h2v6h2.4z"/></svg>'; };

  var btn = {
    ghost: 'inline-flex items-center gap-1.5 h-9 px-3 rounded-lg border border-gray-300 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed',
    primary: 'inline-flex items-center gap-1.5 h-9 px-4 rounded-lg bg-blue-600 text-sm font-semibold text-white shadow-sm hover:bg-blue-700 disabled:bg-blue-600/35 disabled:cursor-not-allowed',
    gen: 'inline-flex items-center gap-2 h-9 px-4 rounded-lg text-sm font-semibold text-white bg-gradient-to-r from-violet-600 to-blue-600 shadow-md shadow-violet-500/25 ring-1 ring-inset ring-white/20 hover:from-violet-700 hover:to-blue-700'
  };

  // A stable hue per page name, for its avatar.
  var hue = function (name) { var h = 0; for (var i = 0; i < name.length; i++) h = (h * 31 + name.charCodeAt(i)) % 360; return h; };
  var initials = function (n) {
    var w = String(n || '').replace(/[^A-Za-z0-9 ]/g, '').split(' ').filter(Boolean);
    return (w.slice(0, 2).map(function (x) { return x[0]; }).join('') || '?').toUpperCase();
  };
  var avatar = function (name, c) {
    var h = hue(String(name || ''));
    return '<span class="' + (c || 'w-9 h-9 text-[12px] rounded-lg') + ' shrink-0 grid place-items-center font-semibold text-white shadow-sm ring-1 ring-black/5" style="background:linear-gradient(135deg,hsl(' + h + ',70%,58%),hsl(' + ((h + 35) % 360) + ',65%,42%))" aria-hidden="true">' + esc(initials(name)) + '</span>';
  };
  var botPill = function (on) {
    return on
      ? '<span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-200/70"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>On</span>'
      : '<span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-500 ring-1 ring-inset ring-gray-200"><span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span>Off</span>';
  };
  var SEV = {red: 'bg-red-50 text-red-700 ring-red-200/70', orange: 'bg-orange-50 text-orange-700 ring-orange-200/80', yellow: 'bg-yellow-50 text-yellow-800 ring-yellow-300/70', white: 'bg-gray-50 text-gray-700 ring-gray-200'};
  var statusCell = function (st, on) {
    if (st && st.count > 0) {
      return '<span class="inline-flex max-w-full items-center gap-1.5 rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset ' + (SEV[st.level] || SEV.red) + '" title="' + esc((st.lines || []).map(function (l) { return l.text; }).join('\n')) + '">' + ic(D.alert, 'w-3.5 h-3.5') + '<span class="truncate">' + esc(st.text) + '</span></span>';
    }
    return '<span class="inline-flex items-center gap-1.5 text-[13px] font-medium ' + (on ? 'text-emerald-700' : 'text-gray-500') + '">' + ic(D.check, 'w-4 h-4') + 'Ready</span>';
  };
  var sw = function (on) {
    return '<span class="relative inline-flex h-6 w-11 rounded-full ' + (on ? 'bg-emerald-500' : 'bg-gray-300') + ' shadow-inner transition-colors"><span class="absolute top-0.5 ' + (on ? 'left-[22px]' : 'left-0.5') + ' h-5 w-5 rounded-full bg-white shadow transition-all"></span></span>';
  };
  var cbx = function (on, mixed) {
    return '<span class="w-4 h-4 rounded-[5px] grid place-items-center ' + (on || mixed ? 'bg-blue-600 text-white' : 'border border-gray-300 bg-white') + '">' + (on ? ic(D.check, 'w-3 h-3') : mixed ? '<span class="w-2 h-0.5 rounded bg-white"></span>' : '') + '</span>';
  };

  /** "35m ago", "3h ago", "Yesterday", "3d ago", "2w ago", "1mo ago". */
  var ago = function (iso) {
    if (!iso) return '';
    var s = (Date.now() - new Date(iso).getTime()) / 1000;
    if (!(s >= 0)) return '';
    if (s < 60) return 'Just now';
    if (s < 3600) return Math.floor(s / 60) + 'm ago';
    if (s < 86400) return Math.floor(s / 3600) + 'h ago';
    var d = Math.floor(s / 86400);
    if (d === 1) return 'Yesterday';
    if (d < 7) return d + 'd ago';
    if (d < 30) return Math.floor(d / 7) + 'w ago';
    if (d < 365) return Math.floor(d / 30) + 'mo ago';
    return Math.floor(d / 365) + 'y ago';
  };
  var plural = function (n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); };

  /**
   * One API call: {ok, status, data}. base: the screen's API ('/chatbot/pages-api' on the site). GET params go in the
   * query; POST params as JSON, with the page's CSRF token.
   */
  function makeApi(base) {
    // The site has the token in a meta tag; the bot's pages (Inertia) have Laravel's XSRF-TOKEN cookie instead.
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var xsrf = function () { var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/); return m ? decodeURIComponent(m[1]) : ''; };
    var token = function (h) { if (csrf) h['X-CSRF-TOKEN'] = csrf; else if (xsrf()) h['X-XSRF-TOKEN'] = xsrf(); };
    return function (action, method, params) {
      var url = base + '/' + action, opts = {method: method, headers: {'Accept': 'application/json'}, credentials: 'same-origin'};
      if (method === 'GET') {
        var q = new URLSearchParams();
        Object.keys(params || {}).forEach(function (k) { if (params[k] != null) q.set(k, params[k]); });
        if (String(q)) url += '?' + q;
      } else if (params instanceof FormData) {
        // A picture for Replace (multipart; the browser sets the boundary).
        token(opts.headers);
        opts.body = params;
      } else {
        opts.headers['Content-Type'] = 'application/json';
        token(opts.headers);
        opts.body = JSON.stringify(params || {});
      }
      return fetch(url, opts).then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) { return {ok: r.ok, status: r.status, data: d}; });
      }).catch(function () { return {ok: false, status: 0, data: {error: 'No connection. Nothing was changed.'}}; });
    };
  }

  /** A dialog over the page: returns {box, close}. The box gets the given HTML; Escape and the backdrop close it. */
  function dialog(html, opts) {
    opts = opts || {};
    var wrap = document.createElement('div');
    wrap.className = 'fixed inset-0 z-50';
    wrap.innerHTML = '<div class="absolute inset-0 bg-gray-900/45 backdrop-blur-[2px]" data-close></div>'
      + '<div class="absolute inset-0 grid place-items-center p-2 sm:p-8 pointer-events-none"><div role="dialog" aria-modal="true" class="pointer-events-auto max-h-full w-full ' + (opts.width || 'max-w-[1000px]') + ' rounded-2xl bg-white shadow-2xl shadow-gray-900/30 flex flex-col overflow-hidden ' + (opts.height || '') + '">' + html + '</div></div>';
    document.body.appendChild(wrap);
    var prev = document.activeElement;
    var close = function () {
      if (opts.beforeClose && opts.beforeClose() === false) return;
      wrap.remove();
      document.removeEventListener('keydown', key);
      if (prev && prev.focus) prev.focus();
      if (opts.onClose) opts.onClose();
    };
    var key = function (e) { if (e.key === 'Escape') close(); };
    document.addEventListener('keydown', key);
    wrap.addEventListener('click', function (e) { if (e.target.closest('[data-close]')) close(); });
    var box = wrap.querySelector('[role=dialog]');
    setTimeout(function () { var f = box.querySelector('[autofocus], input, textarea, select, button:not([data-close])'); if (f) f.focus(); }, 0);
    return {box: box, close: close};
  }

  /** The dialog's header (icon, title, line under it) and its close button. */
  var dialogHead = function (icon, title, sub, tone) {
    return '<div class="flex items-center gap-3 px-6 h-16 border-b border-gray-200 shrink-0">'
      + '<span class="w-9 h-9 rounded-lg ' + (tone || 'bg-blue-50 text-blue-600') + ' grid place-items-center">' + icon + '</span>'
      + '<div class="min-w-0"><h2 class="text-base font-semibold">' + esc(title) + '</h2>' + (sub ? '<p class="truncate text-[13px] text-gray-500">' + esc(sub) + '</p>' : '') + '</div>'
      + '<button type="button" data-close class="ml-auto w-9 h-9 grid place-items-center rounded-lg text-gray-500 hover:bg-gray-100" aria-label="Close">' + ic(D.x, 'w-5 h-5') + '</button></div>';
  };

  var toastBox = null;
  function toast(text, tone) {
    if (!toastBox) {
      toastBox = document.createElement('div');
      toastBox.className = 'fixed top-20 left-1/2 -translate-x-1/2 z-[60] flex flex-col items-center gap-2 pointer-events-none';
      toastBox.setAttribute('aria-live', 'polite');
      document.body.appendChild(toastBox);
    }
    var t = document.createElement('div');
    t.className = 'pointer-events-auto max-w-[90vw] rounded-xl px-4 py-2.5 text-sm font-medium shadow-lg ' + (tone === 'error' ? 'bg-red-600 text-white' : 'bg-gray-900 text-white');
    t.textContent = text;
    toastBox.appendChild(t);
    setTimeout(function () { t.remove(); }, tone === 'error' ? 7000 : 3500);
  }

  /** Copies text to the clipboard (a hidden textarea when the Clipboard API is not there or refused). */
  function copyText(text) {
    var fallback = function () {
      var ta = document.createElement('textarea');
      ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      ta.remove();
      return Promise.resolve(ok);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) return navigator.clipboard.writeText(text).then(function () { return true; }, fallback);
    return fallback();
  }

  /** A small menu under an anchor: items [{icon, label, note, run, tone}], null = divider. */
  function menu(anchor, items, opts) {
    closeMenus();
    opts = opts || {};
    var m = document.createElement('div');
    m.setAttribute('data-cb-menu', '');
    m.setAttribute('role', 'menu');
    m.className = 'fixed z-50 ' + (opts.width || 'w-60') + ' rounded-xl border border-gray-200 bg-white p-1.5 shadow-xl shadow-gray-900/10 text-sm text-left';
    m.innerHTML = items.map(function (it, i) {
      if (!it) return '<div class="my-1 h-px bg-gray-100"></div>';
      var tag = it.href ? 'a href="' + esc(it.href) + '"' + (it.newTab ? ' target="_blank" rel="noopener"' : '') : 'button type="button"';
      return '<' + tag + ' role="menuitem" data-i="' + i + '" class="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 hover:bg-gray-100 ' + (it.tone === 'danger' ? 'text-red-600' : 'text-gray-700') + '"><span class="' + (it.tone === 'danger' ? '' : 'text-gray-500') + '">' + (it.icon || '') + '</span><span class="font-medium">' + esc(it.label) + '</span>' + (it.note ? '<span class="ml-auto text-xs text-gray-400">' + esc(it.note) + '</span>' : '') + '</' + (it.href ? 'a' : 'button') + '>';
    }).join('');
    document.body.appendChild(m);
    var r = anchor.getBoundingClientRect(), w = m.offsetWidth, h = m.offsetHeight;
    var left = opts.alignLeft ? r.left : r.right - w;
    left = Math.max(8, Math.min(left, window.innerWidth - w - 8));
    var top = r.bottom + 6;
    if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 6);
    m.style.left = left + 'px'; m.style.top = top + 'px';
    m.addEventListener('click', function (e) {
      var b = e.target.closest('[data-i]');
      if (!b) return;
      var it = items[+b.dataset.i];
      if (it && it.run) { e.preventDefault(); closeMenus(); it.run(); }
    });
    anchor.setAttribute('aria-expanded', 'true');
    m._anchor = anchor;
    var first = m.querySelector('[role=menuitem]');
    if (first && opts.focus) first.focus();
    return m;
  }
  function closeMenus() {
    document.querySelectorAll('[data-cb-menu]').forEach(function (m) { if (m._anchor) m._anchor.setAttribute('aria-expanded', 'false'); m.remove(); });
  }
  document.addEventListener('click', function (e) {
    if (!e.target.closest('[data-cb-menu]') && !e.target.closest('[aria-haspopup]')) closeMenus();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeMenus(); });
  window.addEventListener('resize', closeMenus);
  document.addEventListener('scroll', closeMenus, true);

  /** A word diff of two texts: [{k: 's'|'d'|'a', t}] (same, deleted, added), by words and spaces. */
  function diff(a, b) {
    var A = String(a || '').split(/(\s+)/), B = String(b || '').split(/(\s+)/);
    if (A.length * B.length > 250000) return [['d', a], ['a', b]];
    var n = A.length, m = B.length, L = [];
    for (var i = 0; i <= n; i++) { L.push(new Uint16Array(m + 1)); }
    for (i = n - 1; i >= 0; i--) for (var j = m - 1; j >= 0; j--) L[i][j] = A[i] === B[j] ? L[i + 1][j + 1] + 1 : Math.max(L[i + 1][j], L[i][j + 1]);
    var out = [], push = function (k, t) { if (out.length && out[out.length - 1][0] === k) out[out.length - 1][1] += t; else out.push([k, t]); };
    i = 0; j = 0;
    while (i < n && j < m) {
      if (A[i] === B[j]) { push('s', A[i]); i++; j++; } else if (L[i + 1][j] >= L[i][j + 1]) { push('d', A[i]); i++; } else { push('a', B[j]); j++; }
    }
    while (i < n) push('d', A[i++]);
    while (j < m) push('a', B[j++]);
    return out;
  }
  /** The diff for one side: 'was' shows the deleted words struck, 'new' the added ones marked. */
  function diffHtml(segs, side) {
    return segs.map(function (s) {
      if (s[0] === 's') return esc(s[1]);
      if (s[0] === 'd') return side === 'was' ? '<del class="cbp-del">' + esc(s[1]) + '</del>' : '';
      return side === 'new' ? '<ins class="cbp-ins">' + esc(s[1]) + '</ins>' : '';
    }).join('');
  }
  var isImageUrl = function (v) { return /^https?:\/\/\S+$/i.test(String(v || '').trim()); };

  function previewHtml(items) {
    if (!items.length) return '<p>No message is filled in yet.</p>';
    return '<div class="space-y-4">' + items.map(function (it) {
      return '<div><div class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">' + esc(it.label) + '</div>'
        + (it.image ? '<img src="' + esc(it.image) + '" alt="" loading="lazy" class="mb-1.5 max-h-56 rounded-2xl ring-1 ring-black/5">' : '')
        + (it.text ? '<div class="inline-block max-w-[90%] whitespace-pre-wrap rounded-[18px] rounded-bl-md bg-white px-4 py-2.5 text-[14px] leading-relaxed text-gray-900 shadow-sm ring-1 ring-black/5">' + esc(it.text) + '</div>' : '')
        + '</div>';
    }).join('') + '</div>';
  }

  function historyHtml(entries) {
    if (!entries.length) return '<p class="p-6 text-gray-500">No change yet.</p>';
    return '<div class="divide-y divide-gray-100">' + entries.map(function (e) {
      return '<div class="grid grid-cols-1 sm:grid-cols-[150px_1fr_1fr] gap-2 sm:gap-4 px-6 py-3"><div><div class="text-[13px] font-medium text-gray-900">' + esc(e.field) + '</div><div class="text-xs text-gray-400">' + esc(e.at) + ' · ' + esc(e.by) + '</div></div>'
        + '<div class="text-[13px] leading-[1.45] text-gray-500 whitespace-pre-wrap line-clamp-4">' + (e.old == null ? '<span class="text-gray-300">(first value)</span>' : '<del class="cbp-del">' + esc(e.old) + '</del>') + '</div>'
        + '<div class="text-[13px] leading-[1.45] text-gray-800 whitespace-pre-wrap line-clamp-4"><ins class="cbp-ins">' + esc(e['new']) + '</ins></div></div>';
    }).join('') + '</div>';
  }

  function previewDialog(api, p) {
    var d = dialog(dialogHead(ic(D.eye, 'w-5 h-5'), 'Preview', p.page + ' · as a sample customer sees it') + '<div data-body class="flex-1 min-h-0 overflow-y-auto bg-gray-50 p-6 text-sm text-gray-500">Loading…</div>', {width: 'max-w-[560px]', height: 'h-[80vh]'});
    api('preview', 'GET', {page: p.page_id || p.page}).then(function (r) {
      var body = d.box.querySelector('[data-body]');
      if (!r.ok) { body.textContent = r.data.error || 'The preview could not be loaded.'; return; }
      body.innerHTML = previewHtml(r.data.items || []);
    });
  }

  /** The page's change history (Changes, kept to this page), newest first, 50 at a time. */
  function historyDialog(api, p) {
    var d = dialog(dialogHead(ic(D.hist, 'w-5 h-5'), 'History', p.page + ' · every change and who made it') + '<div data-body class="flex-1 min-h-0 overflow-y-auto p-0 text-sm"></div><div data-foot class="flex items-center gap-2 px-6 h-14 border-t border-gray-200 shrink-0"></div>', {width: 'max-w-[900px]', height: 'h-[80vh]'});
    var pageNo = 1;
    var show = function () {
      var body = d.box.querySelector('[data-body]'), foot = d.box.querySelector('[data-foot]');
      body.innerHTML = '<p class="p-6 text-gray-500">Loading…</p>';
      api('changes', 'GET', {page: p.page, p: pageNo}).then(function (r) {
        if (!r.ok) { body.innerHTML = '<p class="p-6 text-red-600">' + esc(r.data.error || 'The history could not be loaded.') + '</p>'; return; }
        body.innerHTML = historyHtml(r.data.entries || []);
        foot.innerHTML = '<span class="text-[13px] text-gray-500">' + plural(r.data.total || 0, 'change') + '</span>'
          + '<button type="button" data-h="newer" class="' + btn.ghost + ' ml-auto" ' + (pageNo <= 1 ? 'disabled' : '') + '>Newer</button>'
          + '<button type="button" data-h="older" class="' + btn.ghost + '" ' + (pageNo >= (r.data.last_page || 1) ? 'disabled' : '') + '>Older</button>';
      });
    };
    d.box.addEventListener('click', function (e) {
      var b = e.target.closest('[data-h]');
      if (!b) return;
      pageNo += b.dataset.h === 'older' ? 1 : -1;
      show();
    });
    show();
  }

  // Spec 458: the history of a page's Pricing (AI) analysis (read only: no Restore). The link goes under the pricing
  // cell of a page that has a stored analysis (its `pricing.at`); the dialog lists the runs newest first, each with the
  // 457 cell's lines (lines = CbPagesList.pricingLines) and the stage quotes on expand.
  function pricingHistoryLink(p) {
    if (!p || !p.pricing || !p.pricing.at) return '';
    return '<button type="button" data-pricing-history="' + esc(p.page) + '" aria-label="History of the pricing analysis of ' + esc(p.page) + '" class="mt-1 inline-flex items-center gap-1 text-[12px] font-medium text-blue-700 hover:underline">' + ic(D.hist, 'w-3.5 h-3.5') + 'History</button>';
  }

  var TONE = {red: 'font-medium text-red-700', amber: 'text-amber-800', muted: 'text-gray-400'};
  function pricingHistoryHtml(entries, lines) {
    lines = lines || (root.CbPagesList && root.CbPagesList.pricingLines);
    if (!entries.length) return '<p class="p-6 text-gray-500">No analysis yet.</p>';
    return '<div class="divide-y divide-gray-100">' + entries.map(function (e) {
      var pr = e.pricing || {}, st = e.stages || [];
      return '<div class="grid grid-cols-1 sm:grid-cols-[190px_1fr] gap-2 sm:gap-4 px-6 py-3"><div>'
        + '<div class="flex items-center gap-2 text-[13px] font-medium text-gray-900">Analysed ' + esc(e.analysed_at || pr.at || '-') + (e.current ? '<span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-200">Current</span>' : '') + '</div>'
        + '<div class="text-xs text-gray-400">' + esc(e.by || 'Analysis run') + (e.saved_at ? ' · saved ' + esc(e.saved_at) : '') + (e.model ? ' · ' + esc(e.model) : '') + '</div></div>'
        + '<div class="min-w-0 text-[13px] leading-[1.45]">' + lines(pr).map(function (l) {
          return '<div class="break-words ' + (TONE[l.tone] || 'text-gray-700') + '"' + (l.title ? ' title="' + esc(l.title) + '"' : '') + '>' + esc(l.text) + '</div>';
        }).join('')
        + (pr.status === 'failed' && pr.error ? '<div class="text-xs text-gray-500">' + esc(pr.error) + '</div>' : '')
        + (st.length ? '<details class="mt-1.5"><summary class="cursor-pointer text-xs font-medium text-gray-500">Stage quotes</summary><div class="mt-1 space-y-1">' + st.map(function (s) {
          return '<div class="text-xs"><span class="font-medium text-gray-700">' + esc(s.label) + ':</span> ' + (s.quote ? '<span class="text-gray-800">' + esc(s.quote) + '</span>' : '<span class="text-gray-400">No quote</span>')
            + (s.source ? '<span class="text-gray-400"> · from ' + esc(s.source) + '</span>' : '') + '</div>';
        }).join('') + '</div></details>' : '')
        + '</div></div>';
    }).join('') + '</div>';
  }

  function pricingHistoryDialog(api, p, lines) {
    var d = dialog(dialogHead(ic(D.hist, 'w-5 h-5'), 'Pricing (AI) history', p.page + ' · every analysis run, newest first') + '<div data-body class="flex-1 min-h-0 overflow-y-auto p-0 text-sm"><p class="p-6 text-gray-500">Loading…</p></div>', {width: 'max-w-[900px]', height: 'h-[80vh]'});
    api('pricing-history', 'GET', {page: p.page_id || p.page}).then(function (r) {
      var body = d.box.querySelector('[data-body]');
      if (!r.ok) { body.innerHTML = '<p class="p-6 text-red-600">' + esc(r.data.error || 'The history could not be loaded.') + '</p>'; return; }
      body.innerHTML = pricingHistoryHtml(r.data.entries || [], lines)
        + (r.data.entries && r.data.entries.length >= (r.data.limit || 50) ? '<p class="px-6 py-3 text-xs text-gray-400">The latest ' + (r.data.limit || 50) + ' runs.</p>' : '');
    });
  }

  /**
   * Amendment 421-4: work(item, i) for every item, at most opts.concurrency (2) at once and at most opts.perMinute (100)
   * started a minute, under the bot's limit of 120 calls a minute for one person; opts.progress(done, total) after each.
   * Resolves with the answers in the items' order (a failed one as {error}). opts.now and opts.wait are for tests.
   */
  function pool(items, work, opts) {
    opts = opts || {};
    var list = items || [], conc = Math.max(1, Math.min(opts.concurrency || 2, 2)), gap = 60000 / Math.max(1, Math.min(opts.perMinute || 100, 100));
    var now = opts.now || function () { return Date.now(); };
    var wait = opts.wait || function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };
    var out = new Array(list.length), next = 0, done = 0, slot = -Infinity;
    var lane = function () {
      if (next >= list.length) return Promise.resolve();
      var i = next++, at = Math.max(now(), slot + gap);
      slot = at;
      return wait(Math.max(0, at - now())).then(function () { return work(list[i], i); })
        .then(function (v) { out[i] = v; }, function (e) { out[i] = {error: String((e && e.message) || e)}; })
        .then(function () { done++; if (opts.progress) opts.progress(done, list.length); return lane(); });
    };
    var lanes = [];
    for (var k = 0; k < Math.min(conc, list.length); k++) lanes.push(lane());
    return Promise.all(lanes).then(function () { return out; });
  }
  /**
   * Spec 421b (bug 4): the control `sel` a click on `target` is on, inside the screen `box` and never the box itself. The
   * screen's own box carries settings as data attributes (data-generate, data-page, …); a plain closest() matched the
   * box, so every click that no earlier control took opened Generate.
   */
  function hit(box, target, sel) {
    var x = target && target.closest ? target.closest(sel) : null;
    return x && x !== box && box.contains(x) ? x : null;
  }
  /**
   * hit() on made-up elements, for tests: path[0] is the clicked element ({tag, attrs: [names]}), then its parents; boxAt
   * is the index of the screen's box (null: the click is outside it). The index of the element hit, or null.
   */
  function hitPath(path, boxAt, sel) {
    var want = sel.replace(/^\[|\]$/g, '');
    var nodes = path.map(function (p, i) {
      return {i: i, attrs: p.attrs, closest: function (s) { var w = s.replace(/^\[|\]$/g, ''); for (var k = i; k < nodes.length; k++) if (nodes[k].attrs.indexOf(w) !== -1) return nodes[k]; return null; },
        contains: function (x) { return !!x && x.i <= i; }};
    });
    var box = boxAt === null ? {contains: function () { return false; }} : nodes[boxAt];
    var x = hit(box, nodes[0], '[' + want + ']');
    return x ? x.i : null;
  }
  /** Spec 421b: the height of a text box that shows all its text (no inner scroll bar), at least `min` lines. */
  function fitHeight(scrollHeight, lineHeight, padding, min) {
    return Math.max(Math.ceil(scrollHeight), Math.ceil(lineHeight * (min || 3) + padding * 2));
  }
  /** Sets every text box in `box` (or the one given) to its fitHeight. */
  // Amendment 421b-2: the text is measured in a hidden copy (same width, font and padding), never by shrinking the box
  // itself, so the page does not jump and the caret stays where it is while typing in a long text.
  var MIRROR_CSS = ['fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'letterSpacing', 'wordSpacing', 'lineHeight', 'textTransform', 'textIndent',
    'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'borderLeftWidth', 'borderRightWidth', 'boxSizing', 'whiteSpace', 'wordBreak', 'overflowWrap', 'tabSize'];
  var mirror = null;
  function measure(t, cs) {
    var w = t.getBoundingClientRect().width;
    if (!w) return null;
    var doc = t.ownerDocument;
    if (!mirror || mirror.ownerDocument !== doc || !mirror.isConnected) {
      mirror = doc.createElement('textarea');
      mirror.setAttribute('aria-hidden', 'true');
      mirror.setAttribute('data-fit-mirror', '');
      mirror.tabIndex = -1;
      doc.body.appendChild(mirror);
    }
    mirror.style.cssText = 'position:absolute;top:0;left:-99999px;visibility:hidden;pointer-events:none;height:0;min-height:0;max-height:none;overflow:hidden;border-style:solid;border-top-width:0;border-bottom-width:0;resize:none;';
    MIRROR_CSS.forEach(function (p) { mirror.style[p] = cs[p]; });
    mirror.style.width = w + 'px';
    mirror.value = t.value;
    return mirror.scrollHeight;
  }
  function fit(box) {
    var list = box && box.tagName === 'TEXTAREA' ? [box] : (box ? box.querySelectorAll('textarea[data-fit]') : []);
    Array.prototype.forEach.call(list, function (t) {
      var cs = window.getComputedStyle(t), lh = parseFloat(cs.lineHeight) || 20, pad = (parseFloat(cs.paddingTop) || 0);
      var sh = measure(t, cs);
      if (sh === null) return;
      var h = fitHeight(sh + (parseFloat(cs.borderTopWidth) || 0) + (parseFloat(cs.borderBottomWidth) || 0), lh, pad, +(t.dataset.fit || 3)) + 'px';
      if (t.style.height !== h) t.style.height = h;
    });
  }

  /**
   * Spec 421b (amendment 1 B): the list's column filters in the address (f_<name>=…, lists comma-joined) and back. The
   * site filters with the same names (PageSettingsScreen::filterPages).
   */
  var FILTERS = {active: 0, page_type: 0, type: 1, flow: 1, status: 0, product: 0, team: 1, today_min: 0, today_max: 0, by: 0, since: 0};
  function filterQuery(f) {
    var out = [];
    Object.keys(FILTERS).forEach(function (k) {
      var v = f && f[k];
      if (FILTERS[k] ? !(v && v.length) : (v === undefined || v === null || v === '')) return;
      out.push('f_' + k + '=' + (FILTERS[k] ? v.map(function (x) { return encodeURIComponent(String(x)); }).join(',') : encodeURIComponent(String(v))));
    });
    return out.join('&');
  }
  function filterRead(search) {
    var f = {};
    String(search || '').replace(/^\?/, '').split('&').forEach(function (part) {
      var at = part.indexOf('='), k = at > 0 ? part.slice(0, at) : part;
      if (k.indexOf('f_') !== 0 || !(k.slice(2) in FILTERS)) return;
      var raw = part.slice(at + 1), name = k.slice(2);
      // Amendment 421b-2: a filter with a broken % code is dropped; the list still opens.
      try {
        if (FILTERS[name]) f[name] = raw.split(',').filter(Boolean).map(function (x) { return decodeURIComponent(x); });
        else f[name] = decodeURIComponent(raw.replace(/\+/g, ' '));
      } catch (e) { delete f[name]; }
    });
    var out = {};
    Object.keys(FILTERS).forEach(function (k) { if (k in f && (FILTERS[k] ? f[k].length : f[k] !== '')) out[k] = f[k]; });
    return out;
  }

  root.CbUi = {previewDialog: previewDialog, historyDialog: historyDialog, previewHtml: previewHtml, historyHtml: historyHtml,
    pricingHistoryLink: pricingHistoryLink, pricingHistoryHtml: pricingHistoryHtml, pricingHistoryDialog: pricingHistoryDialog,esc: esc, ic: ic, D: D, fb: fb, btn: btn, avatar: avatar, botPill: botPill, statusCell: statusCell, SEV: SEV, sw: sw, cbx: cbx,
    ago: ago, plural: plural, makeApi: makeApi, dialog: dialog, dialogHead: dialogHead, toast: toast, copyText: copyText, menu: menu,
    closeMenus: closeMenus, diff: diff, diffHtml: diffHtml, isImageUrl: isImageUrl, pool: pool,
    hit: hit, hitPath: hitPath, fitHeight: fitHeight, fit: fit, FILTERS: FILTERS, filterQuery: filterQuery, filterRead: filterRead};
})(window);
