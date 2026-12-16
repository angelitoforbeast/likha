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

// ---- Spec 417 / 107: Make team. The same cases run on the site's library and the bot's. ----
const t = (id, parent_id = null, title = id.toUpperCase()) => ({id, parent_id, title, user_id: null});
// CEO > (A > (A1 > A2), B > B1, C)
const chart417 = [t('ceo'), t('a', 'ceo'), t('a1', 'a'), t('a2', 'a1'), t('b', 'ceo'), t('b1', 'b'), t('c', 'ceo')];
const rule = {from: '2026-12-17', base: 'prof_profit', team: 5, leaders: 2.5, members: 2.5, member_divisor: 6};
const org417 = {
    version: 3,
    levels: [{id: 'ceo', name: 'CEO'}, {id: 'team-leader', name: 'Team Leader'}, {id: 'staff', name: 'Staff'}],
    team_level: 'team-leader',
    roles: {},
    boxes: {
        ceo: {level: 'ceo', team: null},
        a: {level: 'team-leader', team: {name: 'Glow', pages: ['P1']}},
        b: {level: 'team-leader', team: {name: 'Glow', pages: ['P1'], with: 'a'}},
        b1: {level: 'staff', team: null},
    },
    teams: [{box_id: 'a', name: 'Glow', leaders: ['a', 'b'], commission: {active: false, rules: [rule]}}],
    leader_boxes: ['a', 'b', 'c'],
};

test('417 a team is the Team Leader boxes and every box under them, one colour each', () => {
    assert.equal(L.leadOf(org417, 'a'), 'a');
    assert.equal(L.leadOf(org417, 'b'), 'a', 'a joined box: the team\'s first box');
    assert.equal(L.leadOf(org417, 'a1'), null);
    assert.deepEqual(['ceo', 'a', 'a1', 'a2', 'b', 'b1', 'c'].map((id) => L.teamOf(org417, chart417, id)), [null, 'a', 'a', 'a', 'a', 'a', null]);
    assert.equal(L.teamOf(org417, chart417, null), null);
    assert.deepEqual(L.teamColor(org417, chart417, 'a'), L.TEAM_COLORS[0]);
    assert.equal(L.teamColor(org417, chart417, null), null);
    assert.deepEqual([...L.teamMembers(org417, chart417, 'a')].sort(), ['a', 'a1', 'a2', 'b', 'b1']);
    // Two teams, two colours, in chart order.
    const two = {...org417, boxes: {...org417.boxes, c: {level: 'team-leader', team: {name: 'Kusina', pages: 'all'}}},
        teams: [...org417.teams, {box_id: 'c', name: 'Kusina', leaders: ['c'], commission: null}]};
    assert.deepEqual(L.teamColor(two, chart417, 'c'), L.TEAM_COLORS[1]);
});

test('417 an answer from before 417 (no teams list, no Team Leader boxes) reads the teams from the boxes', () => {
    const old = {...org417, teams: undefined, leader_boxes: undefined};
    assert.deepEqual(L.teamList(old, chart417), [{box_id: 'a', name: 'Glow', leaders: ['a', 'b'], commission: null}]);
    assert.equal(L.isLeaderBox(old, 'a'), true);
    assert.equal(L.isLeaderBox(old, 'c'), false, 'no level: not a Team Leader box without the list');
    assert.equal(L.isLeaderBox(org417, 'c'), true);
    assert.equal(L.isLeaderBox(null, 'a'), false);
});

test('417 Make team: a box with no level or the team level, in no team, with no team below', () => {
    assert.equal(L.canMakeTeam(org417, chart417, 'c'), true);
    assert.equal(L.canMakeTeam(org417, chart417, 'a'), false, 'has a team');
    assert.equal(L.canMakeTeam(org417, chart417, 'a1'), false, 'in a team');
    assert.equal(L.canMakeTeam(org417, chart417, 'ceo'), false, 'another level');
    const noLevel = {...org417, boxes: {...org417.boxes, ceo: {level: null, team: null}}};
    assert.equal(L.canMakeTeam(noLevel, chart417, 'ceo'), false, 'a team below');
    assert.equal(L.canMakeTeam(null, chart417, 'c'), false);
});

test('417 Join an existing team offers the teams none of whose Team Leader boxes is above or below the box', () => {
    assert.deepEqual(L.joinChoices(org417, chart417, 'c'), [{box_id: 'a', label: 'Glow (A, B)'}]);
    assert.deepEqual(L.joinChoices(org417, chart417, 'a'), [], 'already a Team Leader box of it');
    assert.deepEqual(L.joinChoices(org417, chart417, 'a2'), [], 'under one of its Team Leader boxes');
    assert.deepEqual(L.joinChoices(org417, chart417, 'ceo'), [], 'above them');
});

test('417 the commission rule in words: OICs split, staff over the fixed 6, from its date', () => {
    assert.deepEqual(L.commissionLines([rule], 2), [
        "Team: 5% of Prof.Profit of the team's pages",
        'Marketing OICs: 2.5%, split between 2 OICs (1.25% each)',
        'Each marketing staff: 2.5% \u00f7 6 = 0.4167%, whatever the number of staff',
        'From Dec 17, 2026',
    ]);
    assert.equal(L.commissionLines([rule], 1)[1], 'Marketing OIC: 2.5%');
    assert.equal(L.commissionLines(null, 1)[3], 'Dated when the team is saved', 'no rule yet: the default, undated');
    const later = {...rule, from: '2027-02-01', team: 6};
    assert.equal(L.commissionLines([rule, later], 1)[0], "Team: 6% of Prof.Profit of the team's pages", 'the latest rule');
});

test('417 a move says what it does to the box\'s team', () => {
    assert.equal(L.moveTeamNote(org417, chart417, 'c', 'a'), 'It joins the team "Glow".', 'a box with no team of its own joins the team it goes under');
    const plain = {...org417, leader_boxes: []};
    assert.equal(L.moveTeamNote(plain, chart417, 'a2', 'ceo'), 'It leaves the team "Glow".');
    assert.equal(L.moveTeamNote(plain, chart417, 'a2', 'b1'), null, 'the same team');
    assert.equal(L.moveTeamNote(plain, chart417, 'a', 'c'), null, 'a Team Leader box takes its team with it');
    const two = {...org417, boxes: {...org417.boxes, c: {level: 'team-leader', team: {name: 'Kusina', pages: 'all'}}},
        teams: [...org417.teams, {box_id: 'c', name: 'Kusina', leaders: ['c'], commission: null}]};
    assert.equal(L.moveTeamNote(two, chart417, 'a2', 'c'), 'It moves from the team "Glow" to the team "Kusina".');
    const ceoKid = [...chart417, t('x', 'ceo')];
    assert.equal(L.moveTeamNote(two, ceoKid, 'x', 'a1'), 'It joins the team "Glow".');
});

// ---- Spec 417 amendment 1: each team is one card (its OICs, its staff, its pages). ----
const people417 = {11: 'Ana', 12: 'Bea', 21: 'Mia', 22: 'Ben', 23: 'Kai', 24: 'Ria'};
const cardChart = [
    {...t('ceo'), user_id: null}, {...t('a', 'ceo'), user_id: 11}, {...t('a1', 'a'), user_id: 21}, {...t('a2', 'a1'), user_id: 22},
    {...t('b', 'ceo'), user_id: 12}, {...t('b1', 'b'), user_id: 23}, {...t('b2', 'b'), user_id: null}, {...t('c', 'ceo'), user_id: 24},
];
const nameOf417 = (box) => (box.user_id === null || box.user_id === undefined ? null : people417[box.user_id] || null);

test('417-1 the canvas draws each team as one card: its first box stands for every box of the team', () => {
    assert.deepEqual(L.canvasBoxes(org417, cardChart).map((b) => b.id), ['ceo', 'a', 'c']);
    assert.deepEqual([...L.teamBoxIds(org417, cardChart, 'a')].sort(), ['a', 'a1', 'a2', 'b', 'b1', 'b2']);
    assert.equal(L.canvasBoxes(null, cardChart).length, 8);
});

test('417-1 a card: OICs, staff (vacant places counted), pages, and its height from its rows', () => {
    const card = L.teamCard(org417, cardChart, 'a', nameOf417);
    assert.deepEqual(card.oics.map((p) => p.name), ['Ana', 'Bea']);
    assert.deepEqual(card.staff.map((p) => p.name), ['Mia', 'Ben', 'Kai']);
    assert.equal(card.vacant, 1);
    assert.deepEqual(card.text, {oics: 'Ana and Bea', staff: ['Mia, Ben, Kai,', '1 vacant place'], pagesTitle: 'Facebook Pages assigned to Glow', pages: ['P1']});
    assert.equal(L.cardHeight(card), 204 + 2 * 20 + 1 * 20);
    assert.deepEqual(L.cardSizes(org417, cardChart, nameOf417), {a: {w: L.CARD_W, h: 264}});
    const many = {...org417, boxes: {...org417.boxes, a: {level: 'team-leader', team: {name: 'Glow', pages: ['P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'P7']}}}};
    assert.deepEqual(L.teamCard(many, cardChart, 'a', nameOf417).text.pages, ['P1', 'P2', 'P3', 'P4', 'P5', 'and 2 more']);
    const all = {...org417, boxes: {...org417.boxes, a: {level: 'team-leader', team: {name: 'Glow', pages: 'all'}}}};
    assert.deepEqual(L.teamCard(all, cardChart, 'a', nameOf417).text.pages, ['All pages']);
    assert.equal(L.andList(['Ana']), 'Ana');
    assert.equal(L.andList(['Ria', 'Luis', 'Joy']), 'Ria, Luis and Joy');
});

test('417-1 the layout gives a card its own size and never stacks cards', () => {
    const boxes = [t('m'), t('t1', 'm'), t('t2', 'm'), t('t3', 'm'), t('t4', 'm')];
    const sizes = {t1: {w: 300, h: 260}, t2: {w: 300, h: 300}, t3: {w: 300, h: 260}, t4: {w: 300, h: 260}};
    const places = L.layoutChart(boxes, sizes);
    assert.deepEqual(['t1', 't2', 't3', 't4'].map((id) => places[id].y), [200, 200, 200, 200], 'side by side under the Manager');
    assert.equal(places.t2.x - places.t1.x, 300 + 32);
    assert.deepEqual([places.t2.w, places.t2.h], [300, 300]);
    assert.equal(L.layoutChart(boxes).t2.stacked, true, 'boxes still stack');
});

test('417-1 the form: 1 or 2 OICs, up to 6 staff, nobody twice; the body the server takes', () => {
    assert.equal(L.rosterProblem('Team A', [11], [21, 22]), null);
    assert.equal(L.rosterProblem(' ', [11], []), 'Give the team a name.');
    assert.equal(L.rosterProblem('A', [], []), 'Choose 1 or 2 Marketing OICs.');
    assert.equal(L.rosterProblem('A', [1, 2, 3], []), 'Choose 1 or 2 Marketing OICs.');
    assert.equal(L.rosterProblem('A', [1], [2, 3, 4, 5, 6, 7, 8]), 'A team has up to 6 marketing staff. Take one out first.');
    assert.equal(L.rosterProblem('A', [1], [1]), 'A person can be in the team only once.');
    assert.deepEqual(L.rosterBody('Team A', false, new Set(['p1']), ['11'], [21], true), {name: 'Team A', pages: ['p1'], oics: [11], staff: [21], under: true});
    assert.deepEqual(L.rosterBody('Team A', true, new Set(), [11], [], false), {name: 'Team A', pages: 'all', oics: [11], staff: []});
});

test('417-1 the people offered say where each one is now', () => {
    const rows = L.rosterPeople(org417, cardChart, {...people417, 30: 'Zed'}, 'a');
    assert.deepEqual(rows.map((r) => [r.name, r.where]), [['Ana', null], ['Bea', null], ['Ben', null], ['Kai', null], ['Mia', null], ['Ria', 'in C'], ['Zed', null]]);
    assert.equal(L.rosterPeople(org417, cardChart, people417, null).find((r) => r.name === 'Ana').where, 'in Glow');
});
