// Ang mga button at quick reply ng Send message sa editor ng flow: ang mga patakaran ng Messenger na sinusunod ng form
// (ilan, saan, gaano kahaba) at ang default na payload, gaya ng FlowGraph sa server. Narito rin ang mga row ng Condition +
// Set field (ang id, mga port at buod), dahil pareho ang id nila. Purong function lang ang narito:
// walang DOM at walang tawag sa server, kaya napapatakbo rin ito ng node para sa mga test.
// Plain na script ito, hindi module: iisang pangalan lang ang inilalagay nito sa page, ang ChatbotButtons.
(function (root) {
  'use strict';

  var MAX_BUTTONS = 3, MAX_QUICK = 13, MAX_TITLE = 20, MAX_BUTTON_TEXT = 640;

  // Bilang ng letra gaya ng mb_strlen ng server (ang emoji ay isa, hindi dalawa).
  function chars(v) { return Array.from(String(v == null ? '' : v)).length; }
  function cut(v, n) { return Array.from(String(v == null ? '' : v)).slice(0, n).join(''); }
  function list(v) { return Array.isArray(v) ? v : []; }

  // Ang default na payload: naka-uppercase, bawat pagitan na hindi letra o numero ay _ ("Oo po!" → OO_PO).
  function payloadFor(title) {
    var p = String(title == null ? '' : title).toUpperCase().replace(/[^\p{L}\p{N}]+/gu, '_').replace(/^_+|_+$/g, '');
    return p !== '' ? cut(p, 1000) : 'BUTTON';
  }

  // Ang title habang tina-type: hanggang 20 letra.
  function clampTitle(v) { return cut(v, MAX_TITLE); }

  // Ang text ng item: hanggang 640 kapag may button, kung hindi ay gaya ng dati.
  function clampText(item, v) { return list(item && item.buttons).length ? cut(v, MAX_BUTTON_TEXT) : String(v == null ? '' : v); }

  // Puwede bang magdagdag ng button? {ok, why}. Text lang, hanggang 3, hindi kasabay ng quick reply, text hanggang 640.
  function canAddButton(item) {
    if (!item || item.type === 'image') return {ok: false, why: 'Buttons go on a Text message.'};
    if (list(item.quick_replies).length) return {ok: false, why: 'This message has quick replies: remove them to add buttons.'};
    if (list(item.buttons).length >= MAX_BUTTONS) return {ok: false, why: 'At most 3 buttons on a message.'};
    if (chars(item.value) > MAX_BUTTON_TEXT) return {ok: false, why: 'A message with buttons can have at most 640 characters.'};
    return {ok: true, why: ''};
  }

  // Puwede bang magdagdag ng quick reply sa item i? Huling item lang, hanggang 13, hindi kasabay ng button.
  function canAddQuick(items, i) {
    var item = list(items)[i];
    if (!item) return {ok: false, why: ''};
    if (i !== list(items).length - 1) return {ok: false, why: 'Quick replies only on the last message.'};
    if (list(item.buttons).length) return {ok: false, why: 'This message has buttons: remove them to add quick replies.'};
    if (list(item.quick_replies).length >= MAX_QUICK) return {ok: false, why: 'At most 13 quick replies on a message.'};
    return {ok: true, why: ''};
  }

  // May tap ba na dumarating bilang mensahe (postback o quick reply)? Ang link lang ay walang tap. Para sa paalala ng form:
  // ang button ay hindi nagbubukas ng Wait (spec 338).
  function needsWait(items) {
    return list(items).some(function (it) {
      return list(it && it.quick_replies).length > 0 || list(it && it.buttons).some(function (b) { return b && b.type === 'postback'; });
    });
  }

  // Ang Type ng item ay pinalitan: ang Image ay walang button (natatanggal, may sabi); ang quick reply ay naiiwan.
  function setType(item, type) {
    item.type = type === 'image' ? 'image' : 'text';
    if (item.type === 'image' && list(item.buttons).length) { delete item.buttons; return 'Buttons removed: an Image link can have quick replies only.'; }
    return '';
  }

  // Ang mga kulang ng item na hinaharang ng Publish, para makita agad sa form.
  function notes(items, i) {
    var item = list(items)[i], out = [];
    if (!item) return out;
    var taps = list(item.buttons).concat(list(item.quick_replies));
    if (!taps.length) return out;
    // Ang mensaheng walang text (o link ng larawan) ay hindi ipinapadala, kaya hindi rin makikita ang mga tap nito.
    var value = String(item.value || '').trim();
    if (item.type === 'image' ? !/^https?:\/\/\S+$/i.test(value) && value.indexOf('{' + '{') < 0 : value === '') out.push(item.type === 'image' ? 'Add the image link: the quick replies go with it.' : 'Add the text: the buttons or quick replies go with it.');
    if (list(item.quick_replies).length && i !== list(items).length - 1) out.push('Quick replies only on the last message: move them, or Publish is blocked.');
    var titles = {}, payloads = {}, dup = false;
    taps.forEach(function (t) {
      var title = String(t.title || '').trim().toLowerCase();
      if (title === '') { if (out.indexOf('Every button and quick reply needs a title.') < 0) out.push('Every button and quick reply needs a title.'); return; }
      if (titles[title]) dup = true;
      titles[title] = true;
      if (t.type === 'web_url') {
        // Gaya ng FlowGraph::httpsUrl: buong https:// na link, walang puwang at walang variable.
        if (!/^https:\/\/[^\s{}\/]+\.[^\s{}\/]+(\/[^\s{}]*)?$/i.test(String(t.url || ''))) out.push('"' + t.title + '": use a link that starts with https://');
      } else {
        var p = String(t.payload || '');
        if (p.trim() === '') out.push('"' + t.title + '" needs a payload.');
        else { if (payloads['=' + p]) dup = true; payloads['=' + p] = true; } // buo, gaya ng server
      }
    });
    if (dup) out.push('Two buttons or quick replies have the same title or payload.');
    return out;
  }

  // Ang id ng button o quick reply, gaya ng FlowGraph::TAP_ID: ang port nito ay tap_<id>. Hindi galing sa title o puwesto,
  // kaya ang pagpalit ng title o ang pagtanggal ng ibang button ay hindi nag-aalis ng wire.
  var ID = /^[a-z0-9]{6,16}$/, ID_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789';
  function idRule() { return ID.source; }
  function validId(v) { return typeof v === 'string' && ID.test(v); }

  // Bagong id: laging 8 letra, bawat isa ay pinili sa [a-z0-9] (hindi toString(36) ng numero, na minsan ay mas maikli).
  function newId() {
    var c = root.crypto, bytes = [], out = '';
    if (c && c.getRandomValues) bytes = Array.from(c.getRandomValues(new Uint8Array(8)));
    else for (var j = 0; j < 8; j++) bytes.push(Math.floor(Math.random() * 256));
    for (var i = 0; i < 8; i++) out += ID_CHARS.charAt(bytes[i] % ID_CHARS.length);
    return out;
  }

  // Bawat button at quick reply ng bawat Send, at bawat row ng Condition + Set field, ay may tamang id na hindi umuulit sa step
  // (ang kulang, sira o ulit ay pinapalitan).
  function withIds(graph) {
    list(graph && graph.nodes).forEach(function (n) {
      if (!n || (n.type !== 'send' && n.type !== 'condition_set') || !n.config) return;
      var seen = {};
      var fix = function (t) {
        if (!t || typeof t !== 'object') return;
        if (!validId(t.id) || seen['=' + t.id]) { do { t.id = newId(); } while (seen['=' + t.id]); }
        seen['=' + t.id] = true;
      };
      if (n.type === 'condition_set') { list(n.config.rows).forEach(fix); return; }
      list(n.config.items).forEach(function (it) {
        if (!it) return;
        list(it.buttons).concat(list(it.quick_replies)).forEach(fix);
      });
    });
    return graph;
  }

  // Ang mga port ng Condition + Set field, gaya ng FlowGraph::ports: ang mga sariling exit sa ayos ng mga row, ang "set" kapag
  // may row na nagse-set ng field, saka ang "no".
  function rowPorts(rows) {
    var out = [], sets = false;
    list(rows).forEach(function (r) {
      if (!r || typeof r !== 'object') return;
      if (r.then !== 'exit') sets = true;
      else if (validId(r.id) && out.indexOf('exit_' + r.id) < 0) out.push('exit_' + r.id);
    });
    return out.concat(sets ? ['set'] : [], ['no']);
  }

  // Ang buod ng Condition + Set field sa card: ilang row ang nagse-set ng bawat field, hanggang 4 na linya. Ang mga row na may
  // sariling exit ay nasa card na bilang mga exit nito.
  function rowSummary(rows) {
    if (!list(rows).length) return 'Add rows to check';
    var fields = [], byName = {};
    list(rows).forEach(function (r) {
      if (!r || r.then === 'exit') return;
      var name = String(r.field || '').replace(/[\s_]+/g, ' ').trim(), key = '=' + name.toLowerCase();
      if (!byName[key]) fields.push(byName[key] = {name: name === '' ? '? (no field name)' : String(r.field).trim(), rows: 0});
      byName[key].rows++;
    });
    var shown = fields.length > 4 ? fields.slice(0, 3) : fields;
    return shown.map(function (f) {
      return f.rows + (f.rows === 1 ? ' row sets ' : ' rows set ') + (chars(f.name) > 24 ? cut(f.name, 23) + '…' : f.name);
    }).concat(shown.length < fields.length ? ['+ ' + (fields.length - shown.length) + ' more fields'] : []).join('\n');
  }

  // Ang mga exit ng tap ng isang Send, sa ayos ng form, gaya ng FlowGraph::tapPorts: ang postback at quick reply na may id.
  function tapPorts(items) {
    var out = [], seen = {};
    list(items).forEach(function (it) {
      if (!it) return;
      list(it.buttons).concat(list(it.quick_replies)).forEach(function (t) {
        if (!t || (t.type || 'postback') !== 'postback' || !validId(t.id) || seen['=' + t.id]) return;
        seen['=' + t.id] = true;
        // Ang title na puro puwang ay walang title sa card.
        out.push({port: 'tap_' + t.id, title: blank(t.title) ? '' : String(t.title)});
      });
    });
    return out;
  }
  function blank(v) { return String(v == null ? '' : v).trim() === ''; }

  // Ang mga linya ng card ng isang Send (spec 338), sa ayos ng form: {port} ang totoong exit (may dugtungan), at {title, kind}
  // ang button, quick reply o link na walang exit ngayon (ipinapakita lang). ports = ang mga exit ng step: ang una ay nauuna
  // (reply o continue), saka ang mga button, saka ang iba (skipped).
  function cardRows(ports, items) {
    var tapPort = {}, rows = [];
    tapPorts(items).forEach(function (t) { if (list(ports).indexOf(t.port) >= 0) tapPort[t.port] = true; });
    list(items).forEach(function (it) {
      if (!it) return;
      var add = function (kind) {
        return function (t) {
          if (!t) return;
          var link = t.type === 'web_url', port = 'tap_' + t.id;
          if (!link && tapPort[port]) { delete tapPort[port]; rows.push({port: port}); return; }
          rows.push({title: blank(t.title) ? '(no title)' : String(t.title), kind: link ? 'link' : kind});
        };
      };
      list(it.buttons).forEach(add('button'));
      list(it.quick_replies).forEach(add('quick reply'));
    });
    var own = list(ports).filter(function (p) { return p.indexOf('tap_') !== 0; }).map(function (p) { return {port: p}; });
    return own.slice(0, 1).concat(rows, own.slice(1));
  }

  // Ang mga wire ng isang step na nawalan ng exit: keep = ang mga exit na natitira.
  function droppedWires(edges, from, keep) {
    return list(edges).filter(function (e) { return e.from === from && list(keep).indexOf(e.port) < 0; });
  }

  root.ChatbotButtons = {MAX_BUTTONS: MAX_BUTTONS, MAX_QUICK: MAX_QUICK, MAX_TITLE: MAX_TITLE, MAX_BUTTON_TEXT: MAX_BUTTON_TEXT,
    chars: chars, payloadFor: payloadFor, clampTitle: clampTitle, clampText: clampText, canAddButton: canAddButton, canAddQuick: canAddQuick,
    needsWait: needsWait, setType: setType, notes: notes, idRule: idRule, newId: newId, withIds: withIds, tapPorts: tapPorts,
    cardRows: cardRows, droppedWires: droppedWires, rowPorts: rowPorts, rowSummary: rowSummary};
})(typeof self !== 'undefined' ? self : this);
