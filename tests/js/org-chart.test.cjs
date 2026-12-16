// Spec 413: the org chart canvas rules (public/js/org-chart-lib.js), as the bot's spec 104 test/builder/org-canvas.test.mjs:
// layout, moves, rights, levels, the team pages picker. Run by tests/Feature/Org413/OrgChartCanvasTest.php with node --test.
'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
// The library is a plain browser script (the page loads it with a script tag): run it with a window of its own.
const win = {};
new Function('window', require('node:fs').readFileSync(require('node:path').join(__dirname, '../../public/js/org-chart-lib.js'), 'utf8'))(win);
const L = win.OrgChartLib;

const b = (id, parent_id = null, user_id = null) => ({id, parent_id, user_id, title: id.toUpperCase()});
// A > B > (C > D), E
const tree = [b('a'), b('b', 'a'), b('c', 'b'), b('d', 'c'), b('e', 'b')];

const org = {
    version: 7,
    levels: [{id: 'ceo', name: 'CEO'}, {id: 'manager', name: 'Manager'}, {id: 'team-leader', name: 'Team Leader'}, {id: 'staff', name: 'Marketing Staff'}],
    team_level: 'team-leader',
    roles: {CEO: 'ceo', Marketing: 'staff', Admin: null},
    boxes: {
        a: {level: 'ceo', team: null},
        b: {level: 'manager', team: null},
        c: {level: 'team-leader', team: {name: 'Glow', pages: ['Glow Skin PH', 'Pet Haven']}},
        e: {level: 'team-leader', team: {name: 'Kusina', pages: 'all'}},
    },
};
const ceo = {boxes: 'all', org: 'all', levels: true, below: null, level: 'ceo'};
const manager = {boxes: 'below', org: 'below', levels: false, below: 'b', level: 'manager'};
const admin = {boxes: 'all', org: 'none', levels: false, below: null, level: null};

const overlaps = (p, q) => p.x < q.x + L.NODE_W && q.x < p.x + L.NODE_W && p.y < q.y + L.NODE_H && q.y < p.y + L.NODE_H;

test('413 layout: top-down, each box below its parent and centred over its children', () => {
    const at = L.layoutChart(tree);
    assert.equal(at.a.y, 0);
    assert.ok(at.b.y > at.a.y && at.c.y > at.b.y && at.d.y > at.c.y);
    assert.equal(at.c.y, at.e.y, 'siblings share a row');
    assert.ok(at.c.x < at.e.x, 'in the order the chart gives');
    assert.equal(at.b.x + L.NODE_W / 2, (at.c.x + at.e.x + L.NODE_W) / 2, 'a parent is centred over its children');
});

test('413 layout: ~100 boxes, no two boxes overlap, and a wide team of leaves is stacked in one column', () => {
    const boxes = [b('top')];
    for (let m = 0; m < 4; m++) {
        boxes.push(b(`m${m}`, 'top'));
        for (let t = 0; t < 3; t++) {
            boxes.push(b(`t${m}${t}`, `m${m}`));
            for (let s = 0; s < 6; s++) boxes.push(b(`s${m}${t}${s}`, `t${m}${t}`));
        }
    }
    assert.ok(boxes.length >= 85);
    const at = L.layoutChart(boxes);
    const list = Object.entries(at);
    assert.equal(list.length, boxes.length, 'every box placed');
    for (let i = 0; i < list.length; i++) {
        for (let j = i + 1; j < list.length; j++) assert.ok(!overlaps(list[i][1], list[j][1]), `${list[i][0]} overlaps ${list[j][0]}`);
    }
    assert.equal(at.s000.x, at.s005.x, 'six leaves under one box stack in one column');
    assert.ok(at.s005.y > at.s000.y);
    assert.equal(at.s000.stacked, true);
    assert.equal(at.t00.stacked, false);
    const width = Math.max(...list.map(([, p]) => p.x)) + L.NODE_W;
    assert.ok(width <= 12 * (L.NODE_W + 40 + 32), `the chart stays readable: ${width}px wide`);
    // Three leaves stay side by side (stacking starts at four).
    const three = L.layoutChart([b('p'), b('x', 'p'), b('y', 'p'), b('z', 'p')]);
    assert.equal(three.x.y, three.z.y);
    assert.equal(three.x.stacked, false);
});

test('413 layout: a box whose parent is gone sits at the top; a loop is drawn, not followed forever', () => {
    const at = L.layoutChart([b('a'), b('x', 'gone')]);
    assert.equal(at.x.y, 0);
    assert.ok(at.x.x > at.a.x);
    assert.deepEqual(Object.keys(L.layoutChart([b('p', 'q'), b('q', 'p')])), []);
});

test('413 move: never under itself or a box under it, and only as a change', () => {
    assert.deepEqual([...L.descendantsOf(tree, 'b')].sort(), ['c', 'd', 'e']);
    assert.equal(L.canMoveUnder(tree, 'c', 'e'), true);
    assert.equal(L.canMoveUnder(tree, 'b', 'd'), false, 'under a box below it');
    assert.equal(L.canMoveUnder(tree, 'b', 'b'), false);
    assert.equal(L.canMoveUnder(tree, 'c', 'b'), false, 'already there: snaps back');
    assert.equal(L.canMoveUnder(tree, 'c', null), true, 'to the top');
    assert.equal(L.canMoveUnder(tree, 'c', 'nope'), false);
});

test('413 drop: the box under the dragged box centre, never itself', () => {
    const rects = [{id: 'a', x: 0, y: 0, w: 100, h: 50}, {id: 'b', x: 200, y: 0, w: 100, h: 50}];
    assert.equal(L.boxAt({x: 250, y: 25}, rects, 'a'), 'b');
    assert.equal(L.boxAt({x: 50, y: 25}, rects, 'a'), null);
    assert.equal(L.boxAt({x: 150, y: 25}, rects, 'a'), null);
});

test('413 rights: all, strictly below the own box, or none', () => {
    assert.equal(L.inScope('all', null, tree, 'a'), true);
    assert.equal(L.inScope('below', 'b', tree, 'c'), true);
    assert.equal(L.inScope('below', 'b', tree, 'b'), false, 'not their own box');
    assert.equal(L.inScope('below', 'b', tree, 'a'), false);
    assert.equal(L.inScope('none', null, tree, 'c'), false);
    assert.equal(L.canAddUnder(manager, tree, 'b'), true, 'a Manager adds under their own box');
    assert.equal(L.canAddUnder(manager, tree, 'd'), true);
    assert.equal(L.canAddUnder(manager, tree, 'a'), false);
    assert.equal(L.canAddUnder(manager, tree, null), false);
    assert.equal(L.canAddUnder(ceo, tree, null), true);
    assert.equal(L.canAddUnder(admin, tree, null), true, 'an Admin manages every box');
    assert.equal(L.inScope(admin.org, admin.below, tree, 'c'), false, 'but no levels or teams');
});

test('413 levels: a Manager gives only levels below their own; team boxes', () => {
    assert.deepEqual(L.levelChoices(org, manager).map((l) => l.id), ['team-leader', 'staff']);
    assert.equal(L.levelChoices(org, ceo).length, 4);
    assert.deepEqual(L.levelChoices(org, Object.assign({}, manager, {level: null})), [], 'a role with no level gives none');
    assert.equal(L.isTeamBox(org, 'c'), true);
    assert.equal(L.isTeamBox(org, 'd'), false);
    assert.equal(L.isTeamBox(null, 'c'), false);
    assert.equal(L.levelName(org, 'staff'), 'Marketing Staff');
    assert.equal(L.levelName(org, null), null);
});

test('413 levels panel: rows, reorder, body with new levels without id, used levels', () => {
    const rows = L.levelRows(org);
    assert.deepEqual(rows[2], {id: 'team-leader', name: 'Team Leader', team: true});
    assert.deepEqual(L.moveRow(rows, 1, 1).map((r) => r.id), ['ceo', 'team-leader', 'manager', 'staff']);
    assert.equal(L.moveRow(rows, 0, -1), rows, 'unchanged at an end');
    assert.deepEqual(L.levelsBody([...rows, {id: null, name: '  Supervisor ', team: false}]), [
        {id: 'ceo', name: 'CEO'}, {id: 'manager', name: 'Manager'}, {id: 'team-leader', name: 'Team Leader', team: true},
        {id: 'staff', name: 'Marketing Staff'}, {name: 'Supervisor'},
    ]);
    assert.deepEqual([...L.usedLevels(org)].sort(), ['ceo', 'manager', 'staff', 'team-leader']);
});

test('413 team: summary, keys, picker rows with who holds each page, and the body', () => {
    assert.equal(L.teamSummary(org.boxes.c.team), 'Glow · 2 pages');
    assert.equal(L.teamSummary(org.boxes.e.team), 'Kusina · All pages');
    assert.equal(L.teamSummary({name: 'X', pages: ['a']}), 'X · 1 page');
    assert.equal(L.teamSummary(null), null);
    assert.equal(L.pageKey('  Glow   Skin PH '), 'glow skin ph');

    const pages = [
        {key: 'pet haven', name: 'Pet Haven', facebook_page_id: '5007', team_box_id: 'c'},
        {key: 'kusina express', name: 'Kusina Express', facebook_page_id: '5002', team_box_id: 'e'},
        {key: 'lakad shoes', name: 'Lakad Shoes', facebook_page_id: null, team_box_id: null},
        {key: 'glow skin ph', name: 'Glow Skin PH', facebook_page_id: '5001', team_box_id: 'c'},
    ];
    assert.deepEqual([...L.teamKeys(org.boxes.c.team, pages)], ['glow skin ph', 'pet haven']);
    assert.equal(L.teamKeys(org.boxes.e.team, pages).size, 0);
    const picked = new Set(['pet haven', 'kusina express']);
    assert.deepEqual(L.pageRows(pages, '', 'c', picked, L.teamNames(org)).map((r) => [r.page.name, r.selected, r.heldBy]), [
        ['Glow Skin PH', false, null], ['Kusina Express', true, 'Kusina'], ['Lakad Shoes', false, null], ['Pet Haven', true, null],
    ]);
    assert.deepEqual(L.pageRows(pages, 'LAKAD', 'c', picked, L.teamNames(org)).map((r) => r.page.key), ['lakad shoes']);
    assert.deepEqual(L.heldElsewhere(pages, picked, 'c').map((p) => p.key), ['kusina express']);
    assert.deepEqual(L.teamBody(' Glow ', false, new Set(['pet haven', 'kusina express'])), {name: 'Glow', pages: ['kusina express', 'pet haven']});
    assert.deepEqual(L.teamBody('Glow', true, picked), {name: 'Glow', pages: 'all'});

    // After a write the holders come from the answer's org.pages, by name.
    const next = L.withHolders(pages, {pages: [{name: 'Pet Haven', page_ids: [], team_box_id: null}, {name: 'Lakad Shoes', page_ids: [], team_box_id: 'e'}]});
    assert.deepEqual(next.map((p) => p.team_box_id), [null, 'e', 'e', 'c']);
});

test('413 people: holder, labels, where a box can go, who can fill a box', () => {
    const people = {'7': 'Ana Reyes', '9': 'Ben Ong', '11': 'Cara Lim'};
    const boxes = [b('a', null, 7), b('b', 'a', 99), b('c', 'b'), b('d', 'c')];
    assert.deepEqual(L.holderOf(boxes[0], people), {left: false, name: 'Ana Reyes'});
    assert.deepEqual(L.holderOf(boxes[1], people), {left: true, name: null}, 'a person no longer active');
    assert.equal(L.holderOf(boxes[2], people), null);
    assert.equal(L.boxLabel(boxes[0], people), 'A (Ana Reyes)');
    assert.equal(L.boxLabel(boxes[2], people), 'C (vacant)');
    assert.deepEqual(L.parentChoices(boxes, 'b', people).map((c) => c.id), [null, 'a'], 'never itself or below it');
    assert.deepEqual(L.parentChoices(boxes, null, people).map((c) => c.id), [null, 'a', 'b', 'c', 'd']);
    assert.deepEqual(L.unplaced(people, boxes).map((p) => p.name), ['Ben Ong', 'Cara Lim']);
    assert.match(L.newAddKey((a) => a.fill(171)), /^(ab){16}$/);
});

test('413 opening view (as the bot 104): fit while box text stays 12 px or more on screen, else the top box at that zoom', () => {
    assert.equal(L.READABLE_TEXT, 12);
    assert.equal(L.SMALLEST_BOX_TEXT, 14);
    assert.equal(L.READABLE_ZOOM, 12 / 14);
    assert.equal(L.FIT_MAX_ZOOM, 1);
    assert.equal(L.NODE_W, 264, "the bot's box width");
    const P = (x, y) => ({x, y, stacked: false});

    // One box on a big canvas: fitted, never above 100%, centred.
    const one = L.openingView({a: P(0, 0)}, 1000, 700);
    assert.deepEqual(one, {x: 1000 / 2 - (L.NODE_W / 2), y: 700 / 2 - (120 / 2), z: 1, fit: true});

    // Fits at READABLE_ZOOM or more: still a fit (the canvas less 15% on each side).
    const mid = L.openingView({a: P(226, 0), b: P(0, 200), c: P(452, 200)}, 900, 600);
    assert.equal(mid.fit, true);
    assert.equal(mid.z, Math.min(1, 900 * 0.7 / (452 + L.NODE_W), 600 * 0.7 / 320));
    assert.ok(mid.z >= L.READABLE_ZOOM);

    // The bot's 20-box chart (about 2000 px wide), wide or on a phone: READABLE_ZOOM on the top box, centred across,
    // 72 px from the top. With two boxes on the first row, the one nearest the chart's middle.
    const big = {a: P(852, 0), x: P(0, 0), b: P(0, 200), c: P(1952, 200)};
    for (const w of [1128, 358]) {
        const v = L.openingView(big, w, 600);
        assert.equal(v.fit, false);
        assert.equal(v.z, L.READABLE_ZOOM);
        assert.ok(Math.abs(v.x + (852 + L.NODE_W / 2) * v.z - w / 2) < 1e-9);
        assert.equal(v.y, 72);
    }

    // No boxes, or a canvas not laid out yet.
    assert.deepEqual(L.openingView({}, 1000, 700), {x: 0, y: 0, z: 1, fit: false});
    assert.deepEqual(L.openingView({a: P(0, 0)}, 0, 0), {x: 0, y: 0, z: 1, fit: false});
});

test('413 choosing a box: centred at READABLE_ZOOM or more, never zoomed out', () => {
    assert.equal(L.focusZoom(0.2), L.READABLE_ZOOM);
    assert.equal(L.focusZoom(L.READABLE_ZOOM), L.READABLE_ZOOM);
    assert.equal(L.focusZoom(1.2), 1.2);
});
test('413b moves of the view (as the bot 104): 150 ms, eased, by the zoom path of the flow builder', () => {
    assert.equal(L.VIEW_MS, 150, "the bot's duration for zoom in, zoom out, fit and a chosen box");
    // Eased in and out (d3's cubic), as the bot's canvas.
    assert.equal(L.ease(0), 0);
    assert.equal(L.ease(1), 1);
    assert.equal(L.ease(0.5), 0.5);
    assert.ok(L.ease(0.25) < 0.25 && L.ease(0.75) > 0.75);

    const w = 1100, h = 700, from = {x: 40, y: 30, z: 0.5}, to = {x: -300, y: -120, z: 1.2};
    const same = (a, b) => ['x', 'y', 'z'].forEach((k) => assert.ok(Math.abs(a[k] - b[k]) < 1e-9, `${k}: ${a[k]} vs ${b[k]}`));
    same(L.viewAt(from, to, w, h, 0), from);
    same(L.viewAt(from, to, w, h, 1), to);
    // In between: the zoom moves one way only.
    const zs = [0.1, 0.3, 0.5, 0.7, 0.9].map((t) => L.viewAt(from, to, w, h, t).z);
    zs.reduce((a, b) => (assert.ok(b > a, `${b} after ${a}`), b), from.z);

    // Zooming about the canvas centre keeps the point under it where it is.
    const centre = (v) => ({x: (w / 2 - v.x) / v.z, y: (h / 2 - v.y) / v.z});
    const z1 = {x: 100, y: 50, z: 1};
    const z2 = {x: w / 2 - (w / 2 - z1.x) * 1.2, y: h / 2 - (h / 2 - z1.y) * 1.2, z: 1.2};
    for (const t of [0.2, 0.5, 0.8]) {
        const c = centre(L.viewAt(z1, z2, w, h, t));
        assert.ok(Math.abs(c.x - centre(z1).x) < 1e-6 && Math.abs(c.y - centre(z1).y) < 1e-6);
    }
});
