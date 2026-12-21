// Spec 421 Generate: the product form, the AI's Was / New per field with a tick each, Regenerate per field and
// "Use N selected" into the editor's draft (nothing is saved until Save). Bulk Generate from the list starts one page at
// a time and links each result to its editor (?generate=<token>). The work runs on the server (PageGenerate); this
// screen starts it and reads its state every few seconds. Plain script: one name on the page, CbGenerate.
(function () {
  'use strict';
  var U = function () { return window.CbUi; };
  var POLL_MS = 2500, MAX_POLLS = 160;
  var GROUPS = [['product', 'Product'], ['messages', 'Messages'], ['followups', 'Follow-ups'], ['after_order', 'After order'], ['comments', 'Comments'], ['ai', 'AI'], ['overview', 'Other']];

  /**
   * The form from a page's values (saved or draft). Spec 424: an Appointments page's form is the business (its name,
   * services, location, hours), the services filled from the page's booking services when the field is empty.
   */
  function formFrom(val, page, offer) {
    if (page && page.page_type === 'appointments') {
      var bs = (page.booking_services || []).map(function (s) { return s.name + ' - ' + s.minutes + ' min' + (s.price ? ' - ' + s.price : ''); }).join('\n');
      return {appointments: true, business_name: val('gen_business_name') || '', services: val('gen_business_services') || bs, location: val('gen_business_location') || '',
        hours: val('gen_business_hours') || '', selling_points: val('selling_points') || '', language: 'Taglish'};
    }
    // Spec 456: the last Generate's form (saved with the page as gen_inputs) is where the next one starts.
    var saved = inputsFrom(val('gen_inputs'));
    var photos = String(val('product_photos') || '').split('\n').filter(function (l) { return l.trim(); });
    var f = {
      product_name: val('product_name') || saved.product_name || titleCase(val('item_name_in_jnt_dashboard')),
      item_name: val('item_name_in_jnt_dashboard') || saved.item_name || '',
      product_photos: photos.length ? photos : (saved.product_photos || []),
      selling_points: val('selling_points') || saved.selling_points || '', who_buys: val('who_buys') || saved.who_buys || '', language: saved.language || 'Taglish',
      price_mode: saved.price_mode || 'current',
      // Amendment 456-8: the page's saved price is the all-in COD (item + shipping), so it is never the item price (the
      // fee would be added twice); without a saved form the price fields start empty, the saved price shown as a hint.
      current: obj(saved.current, {per_piece: '', min_qty: (String(val('quantity') || '').match(/\d+/) || ['1'])[0], shipping_fee: '', offer: ''}),
      flexible: obj(saved.flexible, {item_price: '', shipping_fee: '', quantity: '', offer: ''}),
      pure: obj(saved.pure, {promo_price: '', quantity: '1', offer: val('promo') || '', bundle: '', per_piece: '', qty_rule: '', selling_line: ''}),
      regular_price: saved.regular_price || '', page_price: codOf(val('price')),
      // Where the shipping fee first shows: the saved choice, else the company's default (the site decides when unknown).
      shipping_show: saved.shipping_show || (offer ? offer.default_show : ''),
      vars: obj(saved.vars, {}), ai_details: !!saved.ai_details, images: obj(saved.images, {}), steps: stepsFrom(val)
    };
    if (offer && (offer.choices || []).indexOf(f.shipping_show) === -1) f.shipping_show = offer.default_show;
    return f;
  }
  /**
   * Amendment 456-6: the fee step once the company's steps arrive: the saved step if the company may pick it, else the
   * company's default (Loop 3 for a company that may hold the fee back, Main Flow otherwise). Never the read-only
   * Main Flow the form shows while the steps are unknown.
   */
  function arrivedShow(saved, offer) {
    return (offer.choices || []).indexOf(saved) !== -1 ? saved : offer.default_show;
  }
  /** Amendment 456-8: the COD of a price value as SHOP DETAILS reads it (its first amount, "₱139"), or ''. */
  function codOf(v) {
    var s = String(v || '').split(/\r?\n/)[0].trim().replace(/^(₱|PHP|P)/i, '').replace(/\s+/g, '');
    var m = s.match(/^\d[\d,]*(?:\.\d+)?/);
    return m ? '₱' + m[0] : '';
  }
  /** Amendment 456-8: the review's COD before and after (from the price row), or null when Generate wrote no price. */
  function codChange(fields) {
    var f = (fields || []).filter(function (x) { return x.key === 'price' && !x.error && x.new; })[0];
    if (!f) return null;
    var was = codOf(f.was), now = codOf(f.new);
    return {was: was, new: now, changed: was !== now};
  }
  /** Spec 456: the saved form (gen_inputs JSON), or {} when there is none or it cannot be read. */
  function inputsFrom(text) {
    try { var v = JSON.parse(String(text || '')); return v && typeof v === 'object' && !Array.isArray(v) ? v : {}; } catch (e) { return {}; }
  }
  function obj(v, dflt) {
    var out = {}, k;
    for (k in dflt) out[k] = dflt[k];
    if (v && typeof v === 'object' && !Array.isArray(v)) for (k in v) if (v[k] != null) out[k] = typeof v[k] === 'boolean' ? v[k] : String(v[k]);
    return out;
  }
  /** The follow-ups the page uses (as the site counts them): the last step with a text or picture, else 8. */
  function stepsFrom(val) {
    var n = 0;
    for (var i = 1; i <= 20; i++) if (String(val('seq_' + i) || '').trim() || String(val('seq_img_' + i) || '').trim()) n = i;
    return n || 8;
  }
  /** Spec 456: whether the form has the price its mode needs (bulk Generate skips a page without it). */
  function hasPrice(f) {
    var o = f[f.price_mode] || {};
    if (f.price_mode === 'pure') return /^₱?(\d{1,3}(,\d{3})+|\d+)(\.\d{1,2})?$/.test(String(o.promo_price || '').replace(/\s+/g, '')) && !/^₱?0+(\.0+)?$/.test(String(o.promo_price || '').replace(/\s+/g, ''));
    if (f.price_mode === 'flexible') return o.item_price !== '' && o.shipping_fee !== '' && o.quantity !== '';
    return o.per_piece !== '' && o.min_qty !== '' && o.shipping_fee !== '';
  }
  /**
   * Spec 456: the rows of a result to show: every field Generate wrote (an unchanged one too, marked), never an empty
   * or failed one. Select all ticks every one of them.
   */
  function listed(fields) {
    return (fields || []).filter(function (f) { return f.new !== '' && f.new != null && !f.error; });
  }
  /**
   * Spec 450: the price options of a Price value, in either shape: "label - 499" (typed) or "₱499 - label" (what
   * Generate writes, the shape SHOP DETAILS reads). A part with no label and amount is left out.
   */
  function pricesFrom(text) {
    var first = function (p) { var m = p.match(/^\s*(?:₱|PHP|P)?\s*([0-9][0-9.,]*)\s*[-=:]\s*(.*\S)\s*$/i); return m ? {label: m[2].trim(), price: m[1]} : null; };
    var last = function (p) { var m = p.match(/^(.*?)\s*[-=:]\s*(?:₱|PHP|P)?\s*([0-9][0-9.,]*)\s*$/i); return m && m[1].trim() ? {label: m[1].trim(), price: m[2]} : null; };
    return String(text || '').split(/\s*\/\s*/).map(function (p) {
      // A part that starts with the peso sign is Generate's shape ("₱499 - 1"), whatever its label ends with.
      return /^\s*(?:₱|PHP)/i.test(p) ? first(p) || last(p) : last(p) || first(p);
    }).filter(Boolean);
  }

  /**
   * Spec 450: one change of Save: the value and the value the editor loaded, and the Generate token when the value is
   * still exactly what that Generate result put in (the site then marks it as written by Generate).
   */
  function changeFor(value, was, gen) {
    var c = {value: value, was: was};
    if (gen && gen.token && gen.value === value) c.generate = gen.token;
    return c;
  }

  /** Spec 450: the question before Use replaces values written by hand. */
  function handAsk(labels) {
    return 'Replace ' + labels.length + (labels.length === 1 ? ' value' : ' values') + ' written by hand (' + labels.join(', ') + ') with what Generate wrote?';
  }

  function titleCase(s) { return String(s || '').toLowerCase().replace(/\b\w/g, function (c) { return c.toUpperCase(); }); }
  function money(c) {
    if (!c || c.usd == null) return null;
    return (c.php != null ? '₱' + Number(c.php).toFixed(2) + ' ' : '') + '($' + Number(c.usd).toFixed(4) + ')';
  }

  /**
   * Amendment 421-4: whether a Generate result (its page and page ID, from the server) is for this open page: by page ID when
   * both have one, else by the page's name (case and spaces aside).
   */
  function samePage(result, page) {
    if (!result || !page) return false;
    var norm = function (s) { return String(s == null ? '' : s).trim().replace(/\s+/g, ' ').toLowerCase(); };
    if (result.page_id && page.page_id) return String(result.page_id) === String(page.page_id);
    return norm(result.page) !== '' && norm(result.page) === norm(page.page);
  }

  /** Reads a started Generate until it is done or failed. */
  function poll(api, token, onState) {
    var n = 0, stopped = false;
    var tick = function () {
      if (stopped) return;
      api('generate-status', 'GET', {token: token}).then(function (r) {
        if (stopped) return;
        if (!r.ok) { onState({state: 'failed', error: r.data.error || 'The result could not be read.'}); return; }
        onState(r.data);
        if (r.data.state === 'running' && ++n < MAX_POLLS) setTimeout(tick, POLL_MS);
        else if (r.data.state === 'running') onState({state: 'failed', error: 'Generate is taking too long. Try again.'});
      });
    };
    setTimeout(tick, 600);
    return function () { stopped = true; };
  }

  /**
   * The Generate dialog of one page. ctx: the editor (st, set, render, api, F, val, cfg). opts.only: Regenerate of these
   * fields; opts.token: open on a result started elsewhere (bulk Generate).
   */
  function open(ctx, opts) {
    opts = opts || {};
    var u = U(), esc = u.esc, ic = u.ic, D = u.D, pg = ctx.st.data.page;
    // Spec 456: the steps this company may pick and the form's variables come with the estimate (asked when the dialog
    // opens); until then the saved step is kept and the form shows the Main Flow, read-only.
    var offer = null, OFFER0 = {modes: {current: 'Current Setup', flexible: 'Flexible Offer', pure: 'Pure Selling'}, steps: {main_flow: 'Main Flow'}, choices: ['main_flow'], default_show: 'main_flow', business: [], details: []};
    var form = formFrom(ctx.val, pg, null), appt = !!form.appointments, result = null, state = opts.token ? 'running' : 'form', error = '', estimate = null, off = {}, filter = 'all', stopPoll = null, regen = {};
    var d = u.dialog('<div class="flex items-center gap-3 px-4 sm:px-6 h-16 border-b border-gray-200 shrink-0">'
      + '<span class="w-9 h-9 rounded-lg bg-gradient-to-br from-violet-600 to-blue-600 grid place-items-center text-white text-lg" aria-hidden="true">✨</span>'
      + '<div class="min-w-0"><h2 class="text-base font-semibold">Generate page content</h2><p class="truncate text-[13px] text-gray-500">' + esc(pg.page) + ' · fill in the ' + (appt ? 'business' : 'product') + ', AI writes every field, you pick what to keep.</p></div>'
      + '<button type="button" data-close aria-label="Close" class="ml-auto w-9 h-9 grid place-items-center rounded-lg text-gray-500 hover:bg-gray-100">' + ic(D.x, 'w-5 h-5') + '</button></div>'
      + '<div class="flex flex-col lg:flex-row flex-1 min-h-0 overflow-y-auto lg:overflow-hidden"><div data-gform class="w-full lg:w-[400px] shrink-0 lg:border-r border-b lg:border-b-0 border-gray-200 bg-gray-50/60 lg:overflow-y-auto p-4 sm:p-6 space-y-4"></div>'
      + '<div data-gres class="flex-1 min-w-0 flex flex-col min-h-[420px]"></div></div>'
      + '<div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 sm:px-6 py-3 sm:h-16 border-t border-gray-200 bg-white shrink-0"><span data-gcost class="text-[13px] text-gray-500"></span>'
      + '<span class="hidden md:inline ml-auto text-[13px] text-gray-500">Nothing is saved until you press Save on the page.</span>'
      + '<button type="button" data-close class="' + u.btn.ghost + ' ml-auto md:ml-0">Cancel</button><button type="button" data-guse class="' + u.btn.primary + '" disabled>' + ic(D.check) + 'Use selected</button></div>',
      {width: 'max-w-[1320px]', height: 'h-[100dvh] sm:h-[min(836px,94vh)]', beforeClose: function () { if (stopPoll) stopPoll(); return true; }});
    var box = d.box;

    var field = function (label, inner, id) { return '<div><label ' + (id ? 'for="' + id + '" ' : '') + 'class="block text-[13px] font-medium text-gray-700 mb-1.5">' + label + '</label>' + inner + '</div>'; };
    var input = function (name, v, id) { return '<input id="' + id + '" data-gf="' + name + '" value="' + esc(v) + '" class="w-full h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">'; };
    var area = function (name, v, rows, id) { return '<textarea id="' + id + '" data-gf="' + name + '" rows="' + rows + '" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm leading-relaxed focus:outline-none focus:ring-2 focus:ring-blue-500/30">' + esc(v) + '</textarea>'; };
    function paintForm() {
      var busy = state === 'running';
      if (appt) { paintBusiness(busy); return; }
      box.querySelector('[data-gform]').innerHTML = '<div class="text-xs font-semibold uppercase tracking-wide text-gray-400">Your product</div>'
        + field('Product name', input('product_name', form.product_name, 'g-name'), 'g-name')
        + field('Item name in J&amp;T', input('item_name', form.item_name, 'g-item'), 'g-item')
        + offerFields()
        + field('Product photos', '<div class="flex flex-wrap gap-2">' + form.product_photos.map(function (p, i) {
          return '<div class="relative"><img src="' + esc(p) + '" alt="Product photo ' + (i + 1) + '" class="w-16 h-16 rounded-lg object-cover ring-1 ring-black/10"><button type="button" data-gphdel="' + i + '" aria-label="Remove photo ' + (i + 1) + '" class="absolute -top-1.5 -right-1.5 w-5 h-5 grid place-items-center rounded-full bg-white text-gray-500 shadow ring-1 ring-gray-200">' + ic(D.x, 'w-3 h-3') + '</button></div>';
        }).join('') + (form.product_photos.length < 5 ? '<button type="button" data-gphadd aria-label="Upload a product photo" class="w-16 h-16 rounded-lg border-2 border-dashed border-gray-300 grid place-items-center text-gray-400 hover:border-gray-400">' + ic(D.plus) + '</button>' : '') + '</div>')
        + pictureFields()
        + field('Selling points', area('selling_points', form.selling_points, 3, 'g-sp'), 'g-sp')
        + field('Who buys', area('who_buys', form.who_buys, 2, 'g-who'), 'g-who')
        + field('Language', '<select id="g-lang" data-gf="language" class="w-full h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm">' + ['Taglish', 'English', 'Filipino'].map(function (l) { return '<option' + (l === form.language ? ' selected' : '') + '>' + l + '</option>'; }).join('') + '</select>', 'g-lang')
        + varFields()
        + '<p data-gerr class="text-[13px] text-red-600">' + esc(error) + '</p>'
        + '<button type="button" data-grun class="' + (result ? u.btn.ghost : u.btn.gen) + ' w-full justify-center" ' + (busy ? 'disabled' : '') + '>' + (result ? ic(D.refresh) + 'Generate again' : '<span aria-hidden="true">✨</span>Generate') + '</button>';
    }

    var known = function () { return offer || OFFER0; };
    var sel = function (attr, v, options, id, disabled) {
      return '<select id="' + id + '" ' + attr + ' ' + (disabled ? 'disabled' : '') + ' class="w-full h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm disabled:bg-gray-100 disabled:text-gray-500">'
        + options.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(v) ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select>';
    };
    var minput = function (path, v, id, ph) { return '<input id="' + id + '" data-gm="' + path + '" value="' + esc(v) + '" placeholder="' + esc(ph || '') + '" class="w-full h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">'; };
    // Spec 456: the price mode and its amounts; where the shipping fee first shows (as this company allows).
    function offerFields() {
      var offer = known();
      var m = form.price_mode, o = form[m] || {}, modes = Object.keys(offer.modes).map(function (k) { return [k, offer.modes[k]]; });
      var inputs = {
        current: [['per_piece', 'Price per piece', '59'], ['min_qty', 'Minimum quantity', '2'], ['shipping_fee', 'Shipping fee', '80'], ['offer', 'Offer name (optional)', '2 PCS PROMO']],
        flexible: [['item_price', 'Item price (the whole offer)', '299'], ['quantity', 'Quantity', '3'], ['shipping_fee', 'Shipping fee', '80'], ['offer', 'Offer name (optional)', 'Buy 2 Take 1']],
        // Amendment 456-7 (1, 2): the promo price is an amount; the quantity per order its own field (the bundle is words).
        pure: [['promo_price', 'Promo price, an amount (what the customer pays)', '299'], ['quantity', 'Quantity per order', '1'], ['offer', 'Offer', 'BUY 1 TAKE 1'], ['bundle', 'Bundle (optional)', '2 pcs'], ['per_piece', 'Price per piece (optional)', ''], ['qty_rule', 'Quantity rule (optional)', ''], ['selling_line', 'Selling line (optional)', '']]
      }[m] || [];
      var choices = (offer.choices || ['main_flow']).map(function (k) { return [k, offer.steps[k] || k]; });
      var fixed = choices.length < 2;
      return field('Price mode', sel('data-gf="price_mode"', m, modes, 'g-mode'), 'g-mode')
        + '<div class="grid grid-cols-2 gap-3">' + inputs.map(function (x) { return field(esc(x[1]), minput(m + '.' + x[0], o[x[0]] || '', 'g-' + m + '-' + x[0], x[2]), 'g-' + m + '-' + x[0]); }).join('') + '</div>'
        + (form.page_price ? '<p data-gpageprice class="rounded-lg bg-blue-50 px-3 py-2 text-[13px] text-blue-800">' + 'Current price on this page: ' + esc(form.page_price) + ' (all-in, used as COD). Type the item price and the shipping fee: the COD becomes their total.' + '</p>' : '')
        + field('Regular price (shown crossed out, optional)', input('regular_price', form.regular_price, 'g-reg'), 'g-reg')
        + field('Shipping fee first shows in', sel('data-gf="shipping_show"', fixed ? 'main_flow' : form.shipping_show, choices, 'g-ship', fixed || m === 'pure')
          + '<p class="mt-1 text-xs text-gray-500">' + (m === 'pure' ? 'Pure Selling is free shipping.' : fixed ? 'This company shows the shipping fee in the Main Flow (set by the platform).' : 'Before this step no text states the fee amount; from it on every part does. The Loop 3 Form total always shows it.') + '</p>', 'g-ship');
    }
    // Spec 456: the photo of the Main Flow picture and of each follow-up: none by default.
    function pictureFields() {
      var opts = [['', 'None']].concat(form.product_photos.map(function (p, i) { return [String(i), 'Photo ' + (i + 1)]; }));
      var keys = [['picture', 'Main Flow']];
      for (var i = 1; i <= (form.steps || 8); i++) keys.push(['seq_' + i, 'Seq ' + i]);
      return '<details class="rounded-lg border border-gray-200 bg-white"><summary class="cursor-pointer px-3 py-2 text-[13px] font-medium text-gray-700">Pictures (' + keys.filter(function (k) { return (form.images || {})[k[0]]; }).length + ' picked)</summary>'
        + '<div class="grid grid-cols-2 gap-2 p-3 pt-0">' + keys.map(function (k) { return field(esc(k[1]), sel('data-gi="' + k[0] + '"', (form.images || {})[k[0]] || '', opts, 'g-img-' + k[0]), 'g-img-' + k[0]); }).join('') + '</div></details>';
    }
    // Spec 456: every variable of the templates: the product details (the AI may fill the empty ones) and the business rules.
    function varFields() {
      var offer = known();
      var v = form.vars || {};
      var details = (offer.details || []).map(function (d) { return field(esc(d.label), '<textarea data-gv="' + esc(d.key) + '" id="g-v-' + esc(d.key) + '" rows="2" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm">' + esc(v[d.key] || '') + '</textarea>', 'g-v-' + esc(d.key)); }).join('');
      var groups = {};
      (offer.business || []).forEach(function (b) { (groups[b.group] = groups[b.group] || []).push(b); });
      var rules = Object.keys(groups).map(function (g) {
        return '<div class="text-[12px] font-semibold uppercase tracking-wide text-gray-400 pt-2">' + esc(g) + '</div>' + groups[g].map(function (b) {
          // Amendment 456-4: a rule this company has no default for is needed (the company's own words).
          return field(esc(b.label) + (b.required ? ' <span class="text-red-600">(needed)</span>' : ''), '<input data-gv="' + esc(b.key) + '"' + (b.required ? ' required placeholder="Your own rule"' : '') + ' id="g-v-' + esc(b.key) + '" value="' + esc(v[b.key] != null && v[b.key] !== '' ? v[b.key] : b.default) + '" class="w-full h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm">', 'g-v-' + esc(b.key));
        }).join('');
      }).join('');
      return '<details class="rounded-lg border border-gray-200 bg-white"><summary class="cursor-pointer px-3 py-2 text-[13px] font-medium text-gray-700">Product details</summary><div class="space-y-3 p-3 pt-0">'
        + '<label class="flex items-center gap-2 text-[13px] text-gray-700"><input type="checkbox" data-gcheck="ai_details" ' + (form.ai_details ? 'checked' : '') + '> Let the AI fill the empty details</label>' + details + '</div></details>'
        + '<details class="rounded-lg border border-gray-200 bg-white"' + ((offer.business || []).some(function (b) { return b.required; }) ? ' open' : '') + '><summary class="cursor-pointer px-3 py-2 text-[13px] font-medium text-gray-700">Business rules (payment, delivery, warranty, bot persona)</summary><div class="space-y-3 p-3 pt-0">' + rules + '</div></details>';
    }

    // Spec 424: the form of an Appointments page.
    function paintBusiness(busy) {
      box.querySelector('[data-gform]').innerHTML = '<div class="text-xs font-semibold uppercase tracking-wide text-gray-400">Your business</div>'
        + field('Business name', input('business_name', form.business_name, 'g-bname'), 'g-bname')
        + field('Services', area('services', form.services, 4, 'g-svc') + '<p class="mt-1 text-xs text-gray-500">One per line: name - minutes - price.' + ((pg.booking_services || []).length ? ' Filled from the booking setup.' : '') + '</p>', 'g-svc')
        + field('Location', input('location', form.location, 'g-loc'), 'g-loc')
        + field('Hours', input('hours', form.hours, 'g-hours'), 'g-hours')
        + field('Selling points', area('selling_points', form.selling_points, 3, 'g-sp'), 'g-sp')
        + field('Language', '<select id="g-lang" data-gf="language" class="w-full h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm">' + ['Taglish', 'English', 'Filipino'].map(function (l) { return '<option' + (l === form.language ? ' selected' : '') + '>' + l + '</option>'; }).join('') + '</select>', 'g-lang')
        + '<p data-gerr class="text-[13px] text-red-600">' + esc(error) + '</p>'
        + '<button type="button" data-grun class="' + (result ? u.btn.ghost : u.btn.gen) + ' w-full justify-center" ' + (busy ? 'disabled' : '') + '>' + (result ? ic(D.refresh) + 'Generate again' : '<span aria-hidden="true">✨</span>Generate') + '</button>';
    }

    // Spec 456: every field Generate wrote is listed, an unchanged one too (was: only the changed ones).
    var shown = function () { return listed(result && result.fields); };
    var changed = function () { return shown().filter(function (f) { return f.new !== f.was; }); };
    var picked = function () { return shown().filter(function (f) { return !off[f.key]; }); };
    function paintRes() {
      var el = box.querySelector('[data-gres]');
      if (state === 'form') {
        el.innerHTML = '<div class="flex-1 grid place-items-center p-8 text-center"><div class="max-w-sm"><div class="mx-auto w-12 h-12 rounded-2xl bg-gradient-to-br from-violet-100 to-blue-100 grid place-items-center text-2xl" aria-hidden="true">✨</div>'
          + '<h3 class="mt-4 text-[15px] font-semibold text-gray-900">' + (opts.only ? 'Regenerate ' + esc(opts.only.map(function (k) { return (ctx.F(k) || {label: k}).label; }).join(', ')) : 'AI writes every field of this page') + '</h3>'
          + '<p class="mt-1.5 text-[13px] leading-relaxed text-gray-500">' + (estimate ? estimate.texts + ' texts and ' + estimate.images + ' pictures (made from your ' + (appt ? 'photos' : 'product photos') + '). You see each one next to what the page has now and pick what to keep.' : 'Fill in the ' + (appt ? 'business' : 'product') + ', then press Generate.') + '</p>'
          + (estimate && !estimate.image_host ? '<p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-[13px] text-amber-800">The pictures will not be uploaded: Image Host key missing. The texts are still written.</p>' : '') + '</div></div>';
        return;
      }
      if (state === 'running') {
        el.innerHTML = '<div class="flex-1 grid place-items-center p-8 text-center" role="status"><div><div class="mx-auto w-10 h-10 rounded-full border-4 border-blue-100 border-t-blue-600 animate-spin"></div><p class="mt-4 text-sm font-medium text-gray-800">Writing the page…</p><p class="mt-1 text-[13px] text-gray-500">This takes about a minute. You can keep this open.</p></div></div>';
        return;
      }
      if (state === 'failed') {
        el.innerHTML = '<div class="flex-1 grid place-items-center p-8"><p class="max-w-md rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">' + esc(error || 'Generate did not finish.') + '</p></div>';
        return;
      }
      var all = shown(), texts = all.filter(function (f) { return f.kind === 'text'; }), imgs = all.filter(function (f) { return f.kind === 'image'; });
      var failed = (result.fields || []).filter(function (f) { return f.error; });
      var list = filter === 'text' ? texts : filter === 'image' ? imgs : all;
      var seg = function (k, l, n) { return '<button type="button" data-gfilter="' + k + '" class="rounded-md px-2.5 py-1 ' + (filter === k ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100') + '">' + l + ' ' + n + '</button>'; };
      var allOn = all.length && all.every(function (f) { return !off[f.key]; }), cod = codChange(result.fields);
      var html = '<div class="flex flex-wrap items-center gap-3 px-4 sm:px-5 py-3 border-b border-gray-200">'
        + '<button type="button" data-gall class="flex items-center gap-2 text-sm font-medium">' + u.cbx(allOn, !allOn && picked().length > 0) + 'Select all</button>'
        + '<span class="text-sm text-gray-500">' + u.plural(all.length, 'field') + ' · ' + changed().length + ' changed</span>'
        + '<div class="flex rounded-lg border border-gray-200 p-0.5 text-xs font-medium">' + seg('all', 'All', all.length) + seg('text', 'Text', texts.length) + seg('image', 'Images', imgs.length) + '</div>'
        + '<div class="ml-auto hidden xl:flex items-center gap-3 text-xs text-gray-500"><span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-red-100 ring-1 ring-red-200"></span>Removed</span><span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-green-100 ring-1 ring-green-200"></span>Added</span></div></div>'
        // Amendment 456-8: the order's COD before and after, above the rows, so a change is seen before Save.
        + (cod ? '<div data-gcod class="px-4 sm:px-5 py-2.5 border-b text-[13px] font-medium ' + (cod.changed ? 'bg-amber-50 border-amber-200 text-amber-900' : 'bg-emerald-50 border-emerald-100 text-emerald-800') + '" role="status">'
          + (cod.changed ? 'The COD changes from ' + esc(cod.was) + ' to ' + esc(cod.new) + '. Check the price before you Save.' : 'COD stays ' + esc(cod.new) + '.') + '</div>' : '')
        + '<div class="hidden md:grid grid-cols-[20px_150px_1fr_1fr_32px] gap-4 px-5 py-2 text-[11px] font-semibold uppercase tracking-wide text-gray-400 border-b border-gray-200"><span></span><span>Field</span><span>Was</span><span>New</span><span></span></div>'
        + '<div class="flex-1 lg:overflow-y-auto">';
      var groupNames = (ctx.st.data && ctx.st.data.groups) || {};
      GROUPS.forEach(function (g) {
        var rows = list.filter(function (f) { return (f.group || 'overview') === g[0]; });
        if (!rows.length) return;
        html += '<div class="sticky top-0 z-[1] bg-gray-50 px-4 sm:px-5 py-1.5 text-[11px] font-semibold uppercase tracking-wide text-gray-500 border-b border-gray-100">' + esc(g[0] === 'overview' ? g[1] : groupNames[g[0]] || g[1]) + ' <span class="font-medium normal-case tracking-normal text-gray-400">· ' + u.plural(rows.length, 'field') + '</span></div>' + rows.map(row).join('');
      });
      if (!list.length) html += '<p class="px-5 py-8 text-sm text-gray-500">Generate wrote no field here.</p>';
      if (failed.length) {
        html += '<div class="px-4 sm:px-5 py-3 border-t border-gray-100"><div class="text-[12px] font-semibold uppercase tracking-wide text-gray-500">Not done</div>' + failed.map(function (f) {
          return '<div class="mt-1 text-[13px]"><span class="font-medium text-gray-800">' + esc(f.label) + ':</span> <span class="text-red-600">' + esc(f.error) + '</span></div>';
        }).join('') + '</div>';
      }
      el.innerHTML = html + '</div>';
    }
    function cell(f, side) {
      var v = side === 'was' ? f.was : f.new;
      // Spec 456: the saved form is the form on the left, not a text to read here.
      if (f.key === 'gen_inputs') return '<span class="text-gray-500">' + (side === 'was' ? (v ? '(the last Generate form)' : '(none)') : '(this form)') + '</span>';
      if (f.kind === 'image') return v ? '<button type="button" data-genlarge="' + esc(v) + '" class="block"><img src="' + esc(v) + '" alt="" loading="lazy" class="w-24 h-24 rounded-lg object-cover ring-1 ring-black/10 ' + (side === 'was' ? 'opacity-70' : '') + '"></button>' : '<span class="text-gray-300">(none)</span>';
      return u.diffHtml(u.diff(f.was, f.new), side) || '<span class="text-gray-300">(empty)</span>';
    }
    function row(f) {
      var on = !off[f.key], busy = !!regen[f.key];
      return '<div class="grid grid-cols-[20px_1fr_32px] md:grid-cols-[20px_150px_1fr_1fr_32px] gap-x-4 gap-y-1.5 items-start px-4 sm:px-5 py-3 border-b border-gray-100 ' + (on ? '' : 'opacity-55') + '">'
        + '<button type="button" data-gpick="' + esc(f.key) + '" aria-pressed="' + on + '" aria-label="Use ' + esc(f.label) + '" class="pt-0.5">' + u.cbx(on) + '</button>'
        + '<div class="text-[13px] font-medium text-gray-900">' + esc(f.label) + (f.hand ? '<div class="mt-0.5 text-[12px] font-normal text-amber-700">Written by hand: tick to replace</div>' : '')
        + (f.new === f.was ? '<div class="mt-0.5 text-[12px] font-normal text-gray-500">Same as now</div>' : '') + '</div>'
        + '<button type="button" data-gregen="' + esc(f.key) + '" ' + (busy ? 'disabled' : '') + ' title="Regenerate" aria-label="Regenerate ' + esc(f.label) + '" class="md:order-last w-8 h-8 -mt-1 grid place-items-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-700 disabled:animate-spin">' + ic(D.refresh) + '</button>'
        + '<div class="col-start-2 md:col-start-auto text-[13px] leading-[1.5] text-gray-500 whitespace-pre-wrap max-h-40 overflow-y-auto">' + cell(f, 'was') + '</div>'
        + '<div class="col-start-2 md:col-start-auto text-[13px] leading-[1.5] text-gray-800 whitespace-pre-wrap max-h-40 overflow-y-auto">' + cell(f, 'new') + '</div></div>';
    }
    function paintFoot() {
      var c = result && result.cost;
      box.querySelector('[data-gcost]').innerHTML = c && money(c) ? 'AI cost ' + money(c) + ' <span class="text-gray-400">· ' + esc(c.model || '') + '</span>'
        : estimate && estimate.usd != null ? 'AI cost about ' + money(estimate) + ' per page <span class="text-gray-400">(estimated)</span>' : '';
      var n = picked().length, b = box.querySelector('[data-guse]');
      b.disabled = !n || state !== 'done';
      b.innerHTML = ic(D.check) + 'Use ' + n + ' selected';
    }
    var paint = function () { paintForm(); paintRes(); paintFoot(); };

    var read = function () {
      // Amendment 456-6: until the company's steps arrive the fee step select is a read-only placeholder: not read.
      box.querySelectorAll('[data-gf]').forEach(function (e) { if (!offer && e.dataset.gf === 'shipping_show') return; form[e.dataset.gf] = e.value; });
      // Spec 456: the price mode's amounts, the variables, the photo picks and the ticks.
      box.querySelectorAll('[data-gm]').forEach(function (e) { var p = e.dataset.gm.split('.'); (form[p[0]] = form[p[0]] || {})[p[1]] = e.value; });
      box.querySelectorAll('[data-gv]').forEach(function (e) { (form.vars = form.vars || {})[e.dataset.gv] = e.value; });
      box.querySelectorAll('[data-gi]').forEach(function (e) { (form.images = form.images || {})[e.dataset.gi] = e.value; });
      box.querySelectorAll('[data-gcheck]').forEach(function (e) { form[e.dataset.gcheck] = e.checked; });
    };
    var payload = function (only) { return {page: pg.page_id || pg.page, form: form, only: only || null}; };
    // run(only, false): a whole run (only: Regenerate opened from one field); run([key], true): one row again.
    function run(only, again) {
      read();
      error = '';
      if (!again) { state = 'running'; off = {}; paint(); }
      ctx.api('generate', 'POST', payload(only)).then(function (r) {
        if (!r.ok) {
          if (again) { only.forEach(function (k) { delete regen[k]; }); paintRes(); u.toast(r.data.error || 'Regenerate did not start.', 'error'); return; }
          state = result ? 'done' : 'form'; error = r.data.error || 'Generate did not start.';
          if (r.data.errors) error = Object.keys(r.data.errors).map(function (k) { return r.data.errors[k]; }).join(' ');
          paint(); return;
        }
        follow(r.data.token, again ? only : null);
      });
    }
    function follow(token, only) {
      if (stopPoll && !only) stopPoll();
      var stop = poll(ctx.api, token, function (s) {
        if (s.state === 'running') return;
        // Spec 450: each field keeps the token of the result that wrote it (Save sends it to mark the value).
        (s.fields || []).forEach(function (f) { f.token = token; });
        if (only) {
          only.forEach(function (k) { delete regen[k]; });
          if (s.state === 'done' && result) {
            (s.fields || []).forEach(function (nf) {
              var i = result.fields.findIndex(function (f) { return f.key === nf.key; });
              if (i === -1) result.fields.push(nf); else result.fields[i] = nf;
              // Spec 450: a value written by hand stays unticked after Regenerate too.
              if (nf.ticked === false) off[nf.key] = true; else delete off[nf.key];
            });
            if (s.cost && s.cost.usd != null && result.cost) result.cost.usd = (result.cost.usd || 0) + s.cost.usd, result.cost.php = (result.cost.php || 0) + (s.cost.php || 0);
          } else if (s.state !== 'done') u.toast(s.error || 'Regenerate did not finish.', 'error');
          paintRes(); paintFoot();
          return;
        }
        // Amendment 421-4: a result opened by its link (?generate=) is for this page only; another page's is not put in.
        if (opts.token && !samePage(s, ctx.st.data && ctx.st.data.page)) { state = 'failed'; error = 'This Generate result is for another page, so nothing was put in. Open it from that page.'; result = null; paint(); return; }
        // Amendment 421b-2: a field the site sends unticked (the company's own field that has a value) starts unticked.
        // Spec 456: the product details the AI filled go into the form, so the person sees and can change them.
        if (s.state === 'done') {
          result = s; state = 'done'; (s.fields || []).forEach(function (f) { if (f.ticked === false) off[f.key] = true; });
          Object.keys(s.details || {}).forEach(function (k) { form.vars = form.vars || {}; if (!form.vars[k]) form.vars[k] = s.details[k]; });
          if (s.notes && s.notes.length) u.toast(s.notes.join(' '), 'error');
        } else { state = 'failed'; error = s.error || 'Generate did not finish.'; result = result || (s.fields ? s : null); }
        paint();
      });
      if (!only) stopPoll = stop;
    }

    var FORM_INPUTS = '[data-gf],[data-gm],[data-gv],[data-gi],[data-gcheck]';
    box.addEventListener('input', function (e) { if (e.target.matches(FORM_INPUTS)) read(); });
    box.addEventListener('change', function (e) {
      if (!e.target.matches(FORM_INPUTS)) return;
      read();
      // Spec 456: another price mode has its own amounts.
      if (e.target.matches('[data-gf="price_mode"]')) paintForm();
    });
    box.addEventListener('click', function (e) {
      var x, t = e.target;
      if (t.closest('[data-grun]')) { run(!result && opts.only ? opts.only : null, false); return; }
      if ((x = t.closest('[data-gphdel]'))) {
        read();
        var gone = +x.dataset.gphdel;
        form.product_photos.splice(gone, 1);
        // Spec 456: the picks follow their photo; a pick of the removed one is none.
        Object.keys(form.images || {}).forEach(function (k) { var p = form.images[k]; if (p === '') return; p = +p; form.images[k] = p === gone ? '' : String(p > gone ? p - 1 : p); });
        paintForm(); return;
      }
      if (t.closest('[data-gphadd]')) { read(); ctx.pick('product_photos', function (url) { form.product_photos.push(url); paintForm(); }); return; }
      if ((x = t.closest('[data-gfilter]'))) { filter = x.dataset.gfilter; paintRes(); return; }
      // Spec 456 (was 450: Select all left the values written by hand as they are): Select all ticks every field but the
      // team's own values Generate never wrote (amendment 456-4, as 421b-2: each one is ticked by itself); Use still asks
      // before it replaces a value written by hand.
      if (t.closest('[data-gall]')) { var mass = shown().filter(function (f) { return !f.keep; }), allOn = mass.every(function (f) { return !off[f.key]; }); mass.forEach(function (f) { if (allOn) off[f.key] = true; else delete off[f.key]; }); paintRes(); paintFoot(); return; }
      if ((x = t.closest('[data-gpick]'))) { var k = x.dataset.gpick; if (off[k]) delete off[k]; else off[k] = true; paintRes(); paintFoot(); return; }
      if ((x = t.closest('[data-gregen]'))) { regen[x.dataset.gregen] = true; paintRes(); run([x.dataset.gregen], true); return; }
      if ((x = t.closest('[data-genlarge]'))) { u.dialog('<div class="relative bg-gray-900"><button type="button" data-close aria-label="Close" class="absolute top-3 right-3 w-9 h-9 grid place-items-center rounded-lg bg-white/90 text-gray-700">' + ic(D.x, 'w-5 h-5') + '</button><img src="' + esc(x.dataset.genlarge) + '" alt="" class="max-h-[85vh] w-full object-contain"></div>', {width: 'max-w-[900px]'}); return; }
    });
    box.querySelector('[data-guse]').addEventListener('click', function () {
      var list = picked();
      // Spec 450: replacing values written by hand is asked once more.
      var hand = list.filter(function (f) { return f.hand; });
      if (hand.length && !window.confirm(handAsk(hand.map(function (f) { return f.label; })))) return;
      list.forEach(function (f) { ctx.set(f.key, f.new); if (ctx.mark) ctx.mark(f.key, f.new, f.token); });
      if (stopPoll) stopPoll();
      d.close();
      ctx.render();
      u.toast(u.plural(list.length, 'field') + ' put in the page. Press Save to keep them.');
    });

    paint();
    ctx.api('generate-estimate', 'POST', payload(opts.only)).then(function (r) {
      if (!r.ok) return;
      estimate = r.data;
      // Spec 456: the company's steps and the variables: the form is painted again with them.
      if (r.data.generate_offer && !offer && !form.appointments) {
        var show = form.shipping_show;
        if (state === 'form') read();
        offer = r.data.generate_offer;
        form.shipping_show = arrivedShow(show, offer);
        if (state === 'form') paintForm();
      }
      paintRes(); paintFoot();
    });
    if (opts.token) follow(opts.token, null);
    else if (opts.only) { state = 'form'; paint(); }
    return d;
  }

  /**
   * Bulk Generate from the list: each ticked page with its saved product (name and price), one at a time; each result
   * opens in its page's editor to pick and Save.
   */
  /**
   * Amendment 456-7 (6): why bulk Generate skips a page ('' when it can go). An Orders page starts from its saved
   * Generate form (gen_inputs); without one its price mode is unknown and the site would refuse it, so it is skipped.
   */
  function bulkSkip(form, values) {
    if (form.appointments) return !form.business_name || !form.services ? 'Fill in the business name and services first (open the page, then Generate).' : '';
    if (!inputsFrom((values || {}).gen_inputs).price_mode) return 'Open Generate on this page once to set its price mode.';
    return !form.product_name || !hasPrice(form) ? 'Fill in the product name and price first (open the page, then Generate).' : '';
  }

  function bulk(api, pages, editorUrl) {
    var u = U(), esc = u.esc, ic = u.ic, D = u.D;
    var rows = pages.map(function (p) { return {p: p, state: 'waiting', note: '', token: null}; });
    var stopped = false;
    var d = u.dialog(u.dialogHead('<span aria-hidden="true">✨</span>', 'Generate ' + u.plural(pages.length, 'page'), 'From each page\'s saved product. Nothing is saved: open each result to pick what to keep.', 'bg-gradient-to-br from-violet-600 to-blue-600 text-white')
      + '<div data-brows class="flex-1 min-h-0 overflow-y-auto divide-y divide-gray-100"></div>'
      + '<div class="flex items-center gap-3 px-6 h-16 border-t border-gray-200 shrink-0"><span data-bnote class="text-[13px] text-gray-500"></span><button type="button" data-close class="' + u.btn.ghost + ' ml-auto">Close</button></div>',
      {width: 'max-w-[720px]', height: 'max-h-[85vh]', beforeClose: function () { stopped = true; return true; }});
    var paint = function () {
      d.box.querySelector('[data-brows]').innerHTML = rows.map(function (r) {
        var badge = {waiting: ['bg-gray-100 text-gray-600', 'Waiting'], running: ['bg-blue-50 text-blue-700', 'Writing…'], done: ['bg-emerald-50 text-emerald-700', 'Done'], failed: ['bg-red-50 text-red-700', 'Not done'], skipped: ['bg-amber-50 text-amber-800', 'Skipped']}[r.state];
        return '<div class="flex items-center gap-3 px-6 py-3">' + u.avatar(r.p.page, 'w-8 h-8 text-[11px] rounded-lg') + '<div class="min-w-0 flex-1"><div class="truncate text-[14px] font-medium text-gray-900">' + esc(r.p.page) + '</div>'
          + (r.note ? '<div class="truncate text-[12.5px] ' + (r.state === 'done' ? 'text-gray-500' : 'text-red-600') + '">' + esc(r.note) + '</div>' : '') + '</div>'
          + '<span class="rounded-full px-2 py-0.5 text-[12px] font-medium ' + badge[0] + '">' + badge[1] + '</span>'
          + (r.state === 'done' ? '<a href="' + esc(editorUrl(r.p) + '?generate=' + r.token) + '" class="' + u.btn.ghost + ' h-8">Review' + ic(D.right) + '</a>' : '') + '</div>';
      }).join('');
      var cost = rows.reduce(function (s, r) { return s + (r.usd || 0); }, 0);
      d.box.querySelector('[data-bnote]').textContent = rows.filter(function (r) { return r.state === 'done'; }).length + ' of ' + rows.length + ' done' + (cost ? ' · AI cost $' + cost.toFixed(4) : '');
    };
    var next = function (i) {
      if (stopped || i >= rows.length) return;
      var r = rows[i];
      api('values', 'GET', {page: r.p.page_id || r.p.page}).then(function (v) {
        if (!v.ok) { r.state = 'failed'; r.note = v.data.error || 'The page could not be read.'; paint(); next(i + 1); return; }
        var form = formFrom(function (k) { return (v.data.values || {})[k] || ''; }, r.p);
        var why = bulkSkip(form, v.data.values || {});
        if (why) { r.state = 'skipped'; r.note = why; paint(); next(i + 1); return; }
        r.state = 'running'; paint();
        api('generate', 'POST', {page: r.p.page_id || r.p.page, form: form}).then(function (s) {
          if (!s.ok) { r.state = 'failed'; r.note = s.data.error || 'Generate did not start.'; paint(); next(i + 1); return; }
          r.token = s.data.token;
          poll(api, r.token, function (st) {
            if (st.state === 'running') return;
            if (st.state === 'done') {
              var n = (st.fields || []).filter(function (f) { return f.new !== f.was && f.new && !f.error; }).length;
              r.state = 'done'; r.usd = st.cost && st.cost.usd || 0; r.note = u.plural(n, 'field') + ' changed' + ((st.fields || []).some(function (f) { return f.error; }) ? ' · some not done' : '');
            } else { r.state = 'failed'; r.note = st.error || 'Generate did not finish.'; }
            paint(); next(i + 1);
          });
        });
      });
    };
    paint();
    next(0);
  }

  window.CbGenerate = {open: open, bulk: bulk, bulkSkip: bulkSkip, codOf: codOf, codChange: codChange, formFrom: formFrom, arrivedShow: arrivedShow, samePage: samePage, pricesFrom: pricesFrom, changeFor: changeFor, handAsk: handAsk,
    inputsFrom: inputsFrom, hasPrice: hasPrice, listed: listed};
})();
