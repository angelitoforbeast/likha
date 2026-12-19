// Paste values sa /chatbot/pages: ang pagbasa ng TSV na kinopya sa Google Sheets o Excel (at ang pagsulat nito pabalik
// para sa Copy), at ang plano kung aling value ang mapupunta sa aling page at field. Purong function lang ang narito:
// walang DOM at walang tawag sa server, kaya napapatakbo rin ito ng node para sa mga test.
// Plain na script ito, hindi module: iisang pangalan lang ang inilalagay nito sa page, ang ChatbotPaste.
(function (root) {
  'use strict';

  // TSV gaya ng sa Sheets: tab ang hati ng cell, line break ang hati ng row. Ang cell na may line break, tab o " ay
  // nasa loob ng "…" at doble ang " sa loob. Ang cell na nagsisimula sa " pero hindi ganoon ang ayos (hal. "Hi" po)
  // ay binabasa nang buo, gaya ng nakasulat. CRLF = isang line break; ang huling line break ay walang dagdag na row.
  function parseTsv(text) {
    var s = String(text == null ? '' : text), n = s.length, rows = [], row = [], i = 0;
    if (!n) return rows;
    function endOfCell(j) { return j >= n || s[j] === '\t' || s[j] === '\n' || s[j] === '\r'; }
    while (true) {
      var cell = '', start = i, quoted = false;
      if (s[i] === '"') {
        var j = i + 1, buf = '';
        while (j < n) {
          if (s[j] === '"') {
            if (s[j + 1] === '"') { buf += '"'; j += 2; continue; }
            break;
          }
          buf += s[j++];
        }
        if (j < n && endOfCell(j + 1)) { cell = buf; i = j + 1; quoted = true; }
      }
      if (!quoted) {
        i = start;
        while (!endOfCell(i)) cell += s[i++];
      }
      row.push(cell);
      if (i >= n) { rows.push(row); break; }
      if (s[i] === '\t') { i++; continue; }
      i += s[i] === '\r' && s[i + 1] === '\n' ? 2 : 1;
      rows.push(row); row = [];
      if (i >= n) break; // ang huling line break
    }
    return rows;
  }

  function toTsv(rows) {
    return (rows || []).map(function (r) {
      return r.map(function (v) {
        v = v == null ? '' : String(v);
        return /[\t\n\r"]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
      }).join('\t');
    }).join('\n');
  }

  // Ang pangalan ng field nang walang laki ng titik, espasyo at bantas: "Main Flow", "main_flow" at "MAIN FLOW" ay iisa.
  function norm(v) { return String(v == null ? '' : v).toLowerCase().replace(/[^a-z0-9]+/g, ''); }

  var RESERVED = ['active', 'flow'];

  // Spec 427: the names of the staff's own page sheet, for Page settings > Paste a row only (option sheet): "Seq 2a",
  // "Seq Img 2a", "Follow-up text 2", "Follow-up 2 image" (any case or spacing, a or b at the end) and the page columns.
  var SHEET_NAMES = {page: '_page', pagename: '_page', pageid: '_page_id', qty: 'quantity'};
  function sheetKey(name) {
    var n = norm(name), m = /^(seq|sequence|followup)(img|image|text)?(\d+)(img|image|text)?[ab]?$/.exec(n);
    if (SHEET_NAMES[n]) return SHEET_NAMES[n];
    if (!m || (m[2] && m[4])) return null;
    return (/^im/.test(m[2] || m[4] || '') ? 'seq_img_' : 'seq_') + (+m[3]);
  }

  /**
   * Spec 427, the old Seq order rule (spec 152) on a row without header: when the position order puts an IMAGE link
   * in a follow-up text, the follow-up cells go by what they are, in sheet order: image links to Seq Img n, n+1, …
   * and everything else (a shop link too) to Seq n, n+1, …, n = the first follow-up column's number; blanks get no
   * field. keys: the position field per cell; the answer is the keys to use (the same keys when the order fits).
   */
  var SEQ = /^seq_(img_)?(\d+)$/;
  // An image link: http(s), one word, ending in .jpg/.jpeg/.png/.webp/.gif (a query or # after it is fine) or a botcake.pro/i/ link.
  // Spec 433: also the rule of the editor's "Use a link" (Replace), so a typed link and a pasted one are judged alike.
  function isImageValue(v) {
    v = String(v == null ? '' : v).trim();
    return /^https?:\/\/\S+$/i.test(v) && (/\.(jpe?g|png|webp|gif)([?#]\S*)?$/i.test(v) || /^https?:\/\/(www\.)?botcake\.pro\/i\//i.test(v));
  }
  function seqByContent(cells, keys, columns) {
    var known = Object.create(null), at = [];
    columns.forEach(function (c) { known[c.key] = true; });
    keys.forEach(function (k, i) { if (k && SEQ.test(k)) at.push(i); });
    var val = function (i) { return String(cells[i] == null ? '' : cells[i]).trim(); };
    var misfit = at.some(function (i) { return !SEQ.exec(keys[i])[1] && isImageValue(val(i)); });
    if (!misfit) return keys;
    var n = +SEQ.exec(keys[at[0]])[2], next = {img: n, text: n}, out = keys.slice();
    at.forEach(function (i) {
      if (val(i) === '') { out[i] = null; return; }
      var kind = isImageValue(val(i)) ? 'img' : 'text', k = (kind === 'img' ? 'seq_img_' : 'seq_') + next[kind]++;
      out[i] = known[k] ? k : null;
    });
    return out;
  }

  // The column a header name stands for (its key or label, any case or spacing; with sheet also the staff's names), or null.
  function namer(columns, sheet) {
    var byNorm = Object.create(null), byKey = Object.create(null);
    columns.forEach(function (c) { byNorm[norm(c.key)] = c; byNorm[norm(c.label)] = c; byKey[c.key] = c; });
    return function (v) {
      var c = byNorm[norm(v)];
      if (c) return c;
      var k = sheet ? sheetKey(v) : null;
      return k && byKey[k] ? byKey[k] : null;
    };
  }

  // Ang link ng larawan: http(s), may host, walang espasyo o letrang hindi ASCII (gaya ng tinatanggap ng server).
  function isImageLink(v) {
    return /^https?:\/\/[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d+)?([\/?#][\x21-\x7e]*)?$/i.test(v);
  }

  // Ang value na link lang (isang http(s) URL) sa text column: malamang larawan na nailagay sa maling column.
  function isLinkOnly(v) {
    return /^https?:\/\/\S+$/i.test(String(v).trim());
  }

  // Ang babala para sa link sa text column; ang image column na katapat (Seq 11 -> Seq Img 11) ay pinapangalanan kung meron.
  function linkWarning(c, columns) {
    const img = c.key.replace(/^(seq|after_order)_(\d+)$/, '$1_img_$2'), m = img !== c.key && columns.find(x => x.key === img);
    return c.label + ' is ' + (m ? 'an image link: put it in ' + m.label : 'a link: this column needs text') + '. You can still save it.';
  }

  // Header kapag kalahati man lang ng may laman sa unang linya ay pangalan ng field (kasama ang ACTIVE at FLOW).
  // sheet (spec 427): the staff's sheet names count too (Page settings > Paste a row).
  function isHeader(first, columns, sheet) {
    var named = first.filter(function (v) { return norm(v) !== ''; }), find = namer(columns, sheet);
    var hits = named.filter(function (v) { return find(v) || RESERVED.indexOf(norm(v)) !== -1; }).length;
    return hits > 0 && hits * 2 >= named.length;
  }

  // Ang ipapadala sa AI (Edit ng isang page): ang unang data row, at ang header line bilang hint lang kung mayroon.
  // null kapag walang value na may laman: walang tawag.
  function aiRow(text, columns, sheet) {
    var rows = parseTsv(text);
    if (!rows.length) return null;
    var header = isHeader(rows[0], columns || [], sheet) ? rows[0] : null, cells = rows[header ? 1 : 0];
    if (!cells || !cells.some(function (v) { return v.trim() !== ''; })) return null;
    return { cells: cells, header: header };
  }

  // Ang hula ayon sa ayos ng sheet, kada cell ng row para sa AI: ang pangalan sa header kung mayroon, kung wala ay ang
  // ayos mula sa "Starting at field" (gaya ng plan). null = walang field (hindi kilalang header, lampas sa huling field).
  function positionKeys(text, columns, startKey, sheet) {
    var rows = parseTsv(text);
    if (!rows.length) return [];
    var find = namer(columns, sheet);
    var header = isHeader(rows[0], columns, sheet) ? rows[0] : null, cells = rows[header ? 1 : 0] || [];
    var start = 0;
    columns.forEach(function (c, i) { if (c.key === startKey) start = i; });
    var keys = [];
    cells.forEach(function (_, i) {
      var c = header ? find(header[i]) : columns[start + i];
      // Spec 427 (sheet): only the first column named for a field gets it, as in plan.
      keys.push(c && !(sheet && header && keys.indexOf(c.key) !== -1) ? c.key : null);
    });
    return sheet && !header ? seqByContent(cells, keys, columns) : keys;
  }

  /**
   * Spec 427: the old grid's AI mapping (POST paste-map: the AI's field per cell, then the Seq order rule) as the Page
   * settings preview. input: { cells, mapping: [{cell, key, confidence, note}], fields: [{key, label, editable, secret}],
   * current: {key: value}, blanksEmpty }. Each cell goes to its field exactly as pasted (applyMapping), blanks kept
   * unless blanksEmpty; a field two cells point at takes the first and is named in conflicts. Answer: { changes:
   * [{key, label, old, value, note}], same, conflicts: [label] }; note: "Not sure: check this" (low) or the AI's note.
   */
  function aiChanges(input) {
    var fields = Object.create(null), cur = input.current || {}, cells = input.cells || [], keys = [], conf = [], notes = [];
    (input.fields || []).forEach(function (f) { if (f.editable && !f.secret && f.key !== 'shop_details') fields[f.key] = f; });
    (input.mapping || []).forEach(function (m) {
      if (m && fields[m.key] && keys.indexOf(m.key) === -1) { keys[m.cell] = m.key; conf[m.cell] = m.confidence; notes[m.cell] = m.note || ''; }
    });
    var out = { changes: [], same: 0, conflicts: [] };
    (input.mapping || []).forEach(function (m) {
      if (m && fields[m.key] && keys[m.cell] !== m.key && String(cells[m.cell] == null ? '' : cells[m.cell]).trim() !== '' && out.conflicts.indexOf(fields[m.key].label) === -1) out.conflicts.push(fields[m.key].label);
    });
    var at = {};
    keys.forEach(function (k, i) { if (k) at[k] = i; });
    applyMapping(cells.map(function (_, i) { return keys[i] ? cells[i] : ''; }), cells.map(function (_, i) { return keys[i] || null; }), !!input.blanksEmpty).changes.forEach(function (c) {
      var old = String(cur[c.key] == null ? '' : cur[c.key]), i = at[c.key];
      if (c.value === old) { out.same++; return; }
      out.changes.push({ key: c.key, label: fields[c.key].label, old: old, value: c.value, note: conf[i] === 'low' ? 'Not sure: check this' : notes[i] });
    });
    return out;
  }

  // Ang mga Seq na walang column pa (missing ng paste-map): ang linya sa preview, ang pangalan ng button at ang mga
  // pangalang gagawin ng "+ Column". null kapag wala.
  function missingText(missing) {
    if (!missing || !missing.length) return null;
    var groups = [['text', 'Seq '], ['image', 'Seq Img ']].map(function (g) {
      var list = missing.filter(function (m) { return (m.key.indexOf('seq_img_') === 0) === (g[0] === 'image'); });
      var nums = list.map(function (m) { return +m.key.replace(/\D+/g, ''); }).sort(function (a, b) { return a - b; });
      return { kind: g[0], prefix: g[1], labels: nums.map(function (n) { return g[1] + n; }), nums: nums };
    }).filter(function (g) { return g.labels.length; });
    return {
      text: groups.map(function (g) {
        return g.labels.length + ' more follow-up ' + g.kind + (g.labels.length === 1 ? '' : 's') + ': no ' + g.labels.join(', ') + ' column.';
      }).join(' '),
      button: 'Add ' + groups.map(function (g) {
        return g.nums.length === 1 ? g.labels[0] : g.prefix + g.nums[0] + '–' + g.nums[g.nums.length - 1];
      }).join(', '),
      names: groups.reduce(function (all, g) { return all.concat(g.labels); }, [])
    };
  }

  // Ang item ng paste laban sa item ng page (ITEM NAME IN JNT DASHBOARD): ang cell na nasa field na iyon, walang salitang
  // magkapareho (maliit na titik, 3+ letra, walang "s" sa dulo) = ibang item. null kapag pareho o walang maihahambing.
  function itemMismatch(cells, keys, pageItem) {
    var i = keys.indexOf('item_name_in_jnt_dashboard'), pasted = i === -1 ? '' : String(cells[i] == null ? '' : cells[i]).trim();
    var page = String(pageItem == null ? '' : pageItem).trim();
    function words(v) {
      return v.toLowerCase().split(/[^a-z0-9]+/).filter(function (w) { return w.length >= 3; })
        .map(function (w) { return w.length > 3 ? w.replace(/s$/, '') : w; });
    }
    var mine = words(page);
    if (!pasted || !mine.length || words(pasted).some(function (w) { return mine.indexOf(w) !== -1; })) return null;
    return { pasted: pasted, page: page };
  }

  // Kada cell: true kapag may ibang cell na sa parehong field (ang None ay hindi kailanman).
  function mapConflicts(keys) {
    return keys.map(function (k, i) { return !!k && keys.some(function (o, j) { return j !== i && o === k; }); });
  }

  // Ang Apply ng AI mapping: bawat napiling field ay makakatanggap ng cell nito nang eksakto gaya ng na-paste. Laktaw ang
  // None, at ang blangko maliban kung "Paste blanks as empty". Hindi tuloy kapag dalawang cell ang nasa iisang field.
  function applyMapping(cells, keys, blanksEmpty) {
    if (mapConflicts(keys).some(Boolean)) return { error: 'Two values go to the same field: choose a different field or "None" for one of them.', changes: [] };
    var changes = [];
    keys.forEach(function (k, i) {
      var v = String(cells[i] == null ? '' : cells[i]);
      if (!k || (v.trim() === '' && !blanksEmpty)) return;
      changes.push({ key: k, value: v.trim() === '' ? '' : v });
    });
    return { error: null, changes: changes };
  }

  /**
   * Ang plano ng isang paste. input: { text, columns: [{key, label, kind}] (ang mga botfield na puwedeng i-paste, sa
   * ayos ng grid), targets: [{page, cells: {key: value}}] (sa ayos ng grid), startKey (para sa ayon sa ayos; default
   * ang unang column), blanksEmpty, firstRowOnly (isang page lang: ang unang data row lang ang ginagamit), sheet (spec 427: the
   * header may use the staff's sheet names; Page settings only) }.
   * Sagot: { error, byName, ignored (mga header na hindi kilala), reserved (may ACTIVE o FLOW), dropped (mga value na
   * lampas sa huling column), extraRows (mga row na hindi ginamit dahil sa firstRowOnly), changes: [{page, key, label, value, old, status}] }. Status: changed, unchanged, blank
   * (walang binabago dahil hindi naka-tick ang "Paste blanks as empty") o flagged (hindi link sa column ng larawan).
   */
  function plan(input) {
    var columns = input.columns || [], targets = input.targets || [];
    var out = { error: null, byName: false, ignored: [], reserved: false, dropped: 0, extraRows: 0, changes: [] };
    var rows = parseTsv(input.text);
    if (!targets.length) { out.error = 'Tick at least one page.'; return out; }
    if (!rows.length) { out.error = 'Paste a block copied from Google Sheets.'; return out; }

    var find = namer(columns, input.sheet);

    var first = rows[0];
    var map = []; // index ng pasted na column => column (o null = laktaw)
    var header = isHeader(first, columns, input.sheet);
    if (header) rows = rows.slice(1);
    if (input.firstRowOnly && rows.length > 1) { out.extraRows = rows.length - 1; rows = rows.slice(0, 1); }
    if (header) {
      out.byName = true;
      first.forEach(function (v, i) {
        var k = norm(v);
        if (RESERVED.indexOf(k) !== -1) { out.reserved = true; map[i] = null; }
        // Spec 427 (sheet): a second column for a field already named ("Seq 1b" after "Seq 1a") is listed, not used.
        else if (find(v) && !(input.sheet && map.indexOf(find(v)) !== -1)) map[i] = find(v);
        else { map[i] = null; if (k !== '') out.ignored.push(String(v).trim()); }
      });
      if (!rows.length) { out.error = 'Only a header line was pasted: add the values under it.'; return out; }
    } else {
      var start = 0;
      columns.forEach(function (c, i) { if (c.key === input.startKey) start = i; });
      var width = 0;
      rows.forEach(function (r) { width = Math.max(width, r.length); });
      for (var i = 0; i < width; i++) map[i] = columns[start + i] || null;
      rows.forEach(function (r) { r.forEach(function (v, i) { if (!map[i] && v.trim() !== '') out.dropped++; }); });
      // Spec 427: Page settings' one row goes by the old Seq order rule when the position order does not fit it.
      if (input.sheet && rows.length === 1) {
        var byKey = Object.create(null);
        columns.forEach(function (c) { byKey[c.key] = c; });
        map = seqByContent(rows[0], map.map(function (c) { return c ? c.key : null; }), columns).map(function (k) { return k ? byKey[k] : null; });
      }
    }

    if (rows.length !== 1 && rows.length !== targets.length) {
      out.error = 'The paste has ' + rows.length + ' rows but ' + targets.length + (targets.length === 1 ? ' page is' : ' pages are')
        + ' selected. Paste 1 row (for every page) or ' + targets.length + ' rows (one per page, in the order shown).';
      return out;
    }

    targets.forEach(function (t, ti) {
      var r = rows.length === 1 ? rows[0] : rows[ti], seen = {};
      map.forEach(function (c, i) {
        if (!c || seen[c.key]) return;
        seen[c.key] = true;
        var value = String(r[i] == null ? '' : r[i]).trim(), old = String((t.cells || {})[c.key] == null ? '' : t.cells[c.key]);
        var status;
        if (value === '' && !input.blanksEmpty) status = 'blank';
        else if (value === old) status = 'unchanged';
        else if (value !== '' && c.kind === 'image' && !isImageLink(value)) status = 'flagged';
        else status = 'changed';
        out.changes.push({ page: t.page, key: c.key, label: c.label, value: value, old: old, status: status });
      });
    });
    return out;
  }

  // ---- Copy ng mga value ng isang page o ad group (spec 343) ----
  // Ang kopya: ang marka, saka JSON na {"v":1,"values":{"<field>":"<value>"}} sa isang linya. Ang blangko ay "" at
  // binubura ang field sa paste; ang field na wala sa kopya ay hindi ginagalaw.
  var COPY_MARK = '[[CHATBOT-VALUES-COPY]]'; // gaya ng ChatbotFields::COPY_MARKER
  var COPY_VERSION = 1;
  var COPY_MAX = 5000000; // letra: higit sa laman ng kahit anong totoong page
  var COPY_ONLY = 'This is a copy of page or ad group values. Paste it in the paste box at the top of the Edit window.';
  // Ang espasyo at di-nakikitang character (hex, mula-hanggang), gaya ng ChatbotFields::INVISIBLE. Nakapirming listahan
  // (Unicode 17), hindi \p{…}: iba-iba ang Unicode ng PHP at ng bawat browser. Ang kalahating surrogate (d800-dfff) ay
  // gaya ng sirang byte sa server.
  var INVISIBLE = '0-20 7f-a0 ad 300-36f 483-489 591-5bd 5bf 5c1-5c2 5c4-5c5 5c7 600-605 610-61a 61c 64b-65f 670 6d6-6dd 6df-6e4 6e7-6e8 6ea-6ed 70f 711 730-74a 7a6-7b0 7eb-7f3 7fd 816-819 81b-823 825-827 829-82d 859-85b 890-891 897-89f 8ca-903 93a-93c 93e-94f 951-957 962-963 981-983 9bc 9be-9c4 9c7-9c8 9cb-9cd 9d7 9e2-9e3 9fe a01-a03 a3c a3e-a42 a47-a48 a4b-a4d a51 a70-a71 a75 a81-a83 abc abe-ac5 ac7-ac9 acb-acd ae2-ae3 afa-aff b01-b03 b3c b3e-b44 b47-b48 b4b-b4d b55-b57 b62-b63 b82 bbe-bc2 bc6-bc8 bca-bcd bd7 c00-c04 c3c c3e-c44 c46-c48 c4a-c4d c55-c56 c62-c63 c81-c83 cbc cbe-cc4 cc6-cc8 cca-ccd cd5-cd6 ce2-ce3 cf3 d00-d03 d3b-d3c d3e-d44 d46-d48 d4a-d4d d57 d62-d63 d81-d83 dca dcf-dd4 dd6 dd8-ddf df2-df3 e31 e34-e3a e47-e4e eb1 eb4-ebc ec8-ece f18-f19 f35 f37 f39 f3e-f3f f71-f84 f86-f87 f8d-f97 f99-fbc fc6 102b-103e 1056-1059 105e-1060 1062-1064 1067-106d 1071-1074 1082-108d 108f 109a-109d 115f-1160 135d-135f 1680 1712-1715 1732-1734 1752-1753 1772-1773 17b4-17d3 17dd 180b-180f 1885-1886 18a9 1920-192b 1930-193b 1a17-1a1b 1a55-1a5e 1a60-1a7c 1a7f 1ab0-1add 1ae0-1aeb 1b00-1b04 1b34-1b44 1b6b-1b73 1b80-1b82 1ba1-1bad 1be6-1bf3 1c24-1c37 1cd0-1cd2 1cd4-1ce8 1ced 1cf4 1cf7-1cf9 1dc0-1dff 2000-200f 2028-202f 205f-2064 2066-206f 20d0-20f0 2cef-2cf1 2d7f 2de0-2dff 3000 302a-302f 3099-309a 3164 a66f-a672 a674-a67d a69e-a69f a6f0-a6f1 a802 a806 a80b a823-a827 a82c a880-a881 a8b4-a8c5 a8e0-a8f1 a8ff a926-a92d a947-a953 a980-a983 a9b3-a9c0 a9e5 aa29-aa36 aa43 aa4c-aa4d aa7b-aa7d aab0 aab2-aab4 aab7-aab8 aabe-aabf aac1 aaeb-aaef aaf5-aaf6 abe3-abea abec-abed fb1e fe00-fe0f fe20-fe2f feff ffa0 fff9-fffb 101fd 102e0 10376-1037a 10a01-10a03 10a05-10a06 10a0c-10a0f 10a38-10a3a 10a3f 10ae5-10ae6 10d24-10d27 10d69-10d6d 10eab-10eac 10efa-10eff 10f46-10f50 10f82-10f85 11000-11002 11038-11046 11070 11073-11074 1107f-11082 110b0-110ba 110bd 110c2 110cd 11100-11102 11127-11134 11145-11146 11173 11180-11182 111b3-111c0 111c9-111cc 111ce-111cf 1122c-11237 1123e 11241 112df-112ea 11300-11303 1133b-1133c 1133e-11344 11347-11348 1134b-1134d 11357 11362-11363 11366-1136c 11370-11374 113b8-113c0 113c2 113c5 113c7-113ca 113cc-113d0 113d2 113e1-113e2 11435-11446 1145e 114b0-114c3 115af-115b5 115b8-115c0 115dc-115dd 11630-11640 116ab-116b7 1171d-1172b 1182c-1183a 11930-11935 11937-11938 1193b-1193e 11940 11942-11943 119d1-119d7 119da-119e0 119e4 11a01-11a0a 11a33-11a39 11a3b-11a3e 11a47 11a51-11a5b 11a8a-11a99 11b60-11b67 11c2f-11c36 11c38-11c3f 11c92-11ca7 11ca9-11cb6 11d31-11d36 11d3a 11d3c-11d3d 11d3f-11d45 11d47 11d8a-11d8e 11d90-11d91 11d93-11d97 11ef3-11ef6 11f00-11f01 11f03 11f34-11f3a 11f3e-11f42 11f5a 13430-13440 13447-13455 1611e-1612f 16af0-16af4 16b30-16b36 16f4f 16f51-16f87 16f8f-16f92 16fe4 16ff0-16ff1 1bc9d-1bc9e 1bca0-1bca3 1cf00-1cf2d 1cf30-1cf46 1d165-1d169 1d16d-1d182 1d185-1d18b 1d1aa-1d1ad 1d242-1d244 1da00-1da36 1da3b-1da6c 1da75 1da84 1da9b-1da9f 1daa1-1daaf 1e000-1e006 1e008-1e018 1e01b-1e021 1e023-1e024 1e026-1e02a 1e08f 1e130-1e136 1e2ae 1e2ec-1e2ef 1e4ec-1e4ef 1e5ee-1e5ef 1e6e3 1e6e6 1e6ee-1e6ef 1e6f5 1e8d0-1e8d6 1e944-1e94a e0001 e0020-e007f e0100-e01ef';
  var VISIBLE = new RegExp('[^' + (INVISIBLE + ' d800-dfff').replace(/[0-9a-f]+/g, '\\u{$&}').replace(/ /g, '') + ']', 'u');

  /** Nasa simula ba ng text ang marka (hindi bilang ang di-nakikita). */
  function startsCopy(text) {
    var s = String(text == null ? '' : text), at = s.indexOf(COPY_MARK);
    return at !== -1 && !VISIBLE.test(s.slice(0, at));
  }

  /**
   * Kopya ba ang value (gaya ng ChatbotFields::isCopy): nasa simula ang marka, o sinusundan ito ng "{" saanman; hindi
   * binibilang ang di-nakikita sa unahan o sa pagitan. Bawat bahagi ay isang beses lang binabasa.
   */
  function isCopy(text) {
    var s = String(text == null ? '' : text);
    if (s.indexOf(COPY_MARK) === -1) return false;
    return startsCopy(s) || s.split(COPY_MARK).slice(1).some(function (part) {
      var at = part.indexOf('{');
      return at !== -1 && !VISIBLE.test(part.slice(0, at));
    });
  }

  /** May kopya ba sa text ng paste box: ang buong text, o ang isang cell nito. */
  function hasCopy(text) {
    var s = String(text == null ? '' : text);
    return s.indexOf(COPY_MARK) !== -1 && (isCopy(s) || hasCopyCell(parseTsv(s)));
  }

  function hasCopyCell(rows) { return rows.some(function (r) { return r.some(function (v) { return isCopy(v); }); }); }

  function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
  /** Ang text ng field, kung ang row mismo ang may hawak nito (hindi ang "constructor" at iba pa ng bawat object). */
  function ownText(o, k) { return o != null && own(o, k) && o[k] != null ? String(o[k]) : ''; }
  function isObject(o) { return !!o && typeof o === 'object' && !Array.isArray(o); }

  /** Ang kopya ng mga field na ito lang, maliban sa leaveOut; null kapag walang natira o sobrang laki. */
  function makeCopy(fields, values, leaveOut) {
    var out = Object.create(null), n = 0;
    fields.forEach(function (k) {
      if (leaveOut.indexOf(k) !== -1) return;
      out[k] = ownText(values, k);
      n++;
    });
    var text = COPY_MARK + JSON.stringify({ v: COPY_VERSION, values: out });
    return n && text.length <= COPY_MAX ? text : null;
  }

  /**
   * Ang laman ng isang kopya: { values } (walang prototype), o { error }. Eksakto ang anyo: ang putol, may dagdag, may
   * ulit na key, o may value na hindi text ay tinatanggihan nang buo.
   */
  function readCopy(text) {
    var broken = { error: 'This copy is broken or cut off. Press Copy again, then paste all of it.' };
    var s = String(text == null ? '' : text);
    if (s.length > COPY_MAX) return { error: 'This copy is too large.' };
    var body = s.slice(s.indexOf(COPY_MARK) + COPY_MARK.length).trim(), data;
    try { data = JSON.parse(body); } catch (e) { return broken; }
    if (!isObject(data) || !own(data, 'v')) return broken;
    if (data.v !== COPY_VERSION) return { error: 'This copy was made by a different version of this page. Reload both pages, press Copy again, then paste.' };
    if (Object.keys(data).length !== 2 || !own(data, 'values') || !isObject(data.values) || JSON.stringify(data) !== body) return broken;
    var keys = Object.keys(data.values), values = Object.create(null);
    if (!keys.length) return broken;
    for (var i = 0; i < keys.length; i++) {
      if (!/^[a-z0-9_]{1,100}$/.test(keys[i]) || typeof data.values[keys[i]] !== 'string') return broken;
      values[keys[i]] = data.values[keys[i]];
    }
    return { values: values };
  }

  /**
   * Sa paste: ang mga value na ilalagay (paste), at ang mga lalaktawan (skip: key => 'secret' o 'unsure'). Ang secret o
   * hindi tiyak na field ng pinagpe-paste-an ay laging nilalaktawan, anuman ang laman ng kopya.
   */
  function splitCopyForPaste(values, secret, unsure) {
    var out = { paste: Object.create(null), skip: Object.create(null) };
    Object.keys(values).forEach(function (k) {
      if (secret.indexOf(k) !== -1) out.skip[k] = 'secret';
      else if (unsure.indexOf(k) !== -1) out.skip[k] = 'unsure';
      else out.paste[k] = values[k];
    });
    return out;
  }

  /** Sa Save: ang mga na-paste na field na naging secret o hindi na tiyak pagkatapos ng paste. Kahit isa: walang sine-save. */
  function pastedFieldsNowLocked(pasted, secret, unsure) {
    return pasted.filter(function (k) { return secret.indexOf(k) !== -1 || unsure.indexOf(k) !== -1; });
  }

  /**
   * Amendment 421-4, "Starting at field" Auto: where a pasted row starts. The old Sheets layout puts the page's name,
   * its page ID, the bot and FLOW before the bot fields: a first cell that is one of the pages' names starts at the page
   * name (_page), one of their page IDs at the page ID (_page_id). Anything else starts at the first bot field (PRICE),
   * as the old grid's paste did. pages: [{page, page_id}]; columns: the paste's columns (page columns first or not).
   */
  var PAGE_COLUMNS = ['_page', '_page_id', '_active', 'flow'];
  function autoStart(text, pages, columns) {
    var rows = parseTsv(text), first = rows.length ? String(rows[0][0] == null ? '' : rows[0][0]).trim() : '';
    var field = (columns || []).filter(function (c) { return PAGE_COLUMNS.indexOf(c.key) === -1; })[0];
    if (first !== '') {
      for (var i = 0; i < (pages || []).length; i++) {
        var p = pages[i] || {};
        if (p.page && first.toLowerCase() === String(p.page).trim().toLowerCase()) return '_page';
        if (p.page_id && first === String(p.page_id).trim()) return '_page_id';
      }
    }
    return field ? field.key : null;
  }

  /**
   * The same rule for a paste whose columns are the bot fields only (the old grid's Table view): the page columns that
   * Auto finds are cut off each row, and it starts at the first bot field. { text, startKey, cut: the cells cut }.
   */
  function autoRows(text, pages, fieldColumns) {
    var at = autoStart(text, pages, fieldColumns), cut = at === '_page' ? 4 : at === '_page_id' ? 3 : 0;
    var startKey = fieldColumns && fieldColumns.length ? fieldColumns[0].key : null;
    if (!cut) return { text: String(text == null ? '' : text), startKey: startKey, cut: 0 };
    return { text: toTsv(parseTsv(text).map(function (r) { return r.slice(cut); })), startKey: startKey, cut: cut };
  }
  root.ChatbotPaste = { parseTsv: parseTsv, toTsv: toTsv, plan: plan, autoStart: autoStart, autoRows: autoRows, isImageLink: isImageLink, isImageValue: isImageValue, isLinkOnly: isLinkOnly, linkWarning: linkWarning,
    aiRow: aiRow, aiChanges: aiChanges, sheetKey: sheetKey, mapConflicts: mapConflicts, applyMapping: applyMapping, positionKeys: positionKeys, missingText: missingText, itemMismatch: itemMismatch,
    COPY_MARK: COPY_MARK, COPY_MAX: COPY_MAX, COPY_ONLY: COPY_ONLY, INVISIBLE: INVISIBLE, startsCopy: startsCopy, isCopy: isCopy, hasCopy: hasCopy, hasCopyCell: hasCopyCell, makeCopy: makeCopy, readCopy: readCopy,
    ownText: ownText, splitCopyForPaste: splitCopyForPaste, pastedFieldsNowLocked: pastedFieldsNowLocked };
})(typeof self !== 'undefined' ? self : globalThis);
