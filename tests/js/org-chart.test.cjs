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

test('413 layout: ~100 boxes, no two boxes overlap; spec 419b: leaves hang side by side in one row, never stacked', () => {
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
    assert.equal(at.s000.y, at.s005.y, 'six leaves under one box: one row');
    assert.ok(at.s005.x > at.s000.x);
    assert.ok(Object.values(at).every((p) => !p.stacked), 'nothing is stacked (spec 419b)');
    const three = L.layoutChart([b('p'), b('x', 'p'), b('y', 'p'), b('z', 'p')]);
    assert.equal(three.x.y, three.z.y);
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
    assert.deepEqual(L.underChoices(boxes, 'b', people), [{id: '', label: 'Not connected'}, {id: 'a', label: 'A (Ana Reyes)'}], 'never itself or below it');
    assert.deepEqual(L.underChoices(boxes, 'd', people).map((c) => c.label), ['Not connected', 'A (Ana Reyes)', 'B', 'C'], 'a box whose person left: its title');
    assert.deepEqual(L.unplaced(people, boxes).map((p) => p.name), ['Ben Ong', 'Cara Lim']);
    assert.match(L.newAddKey((a) => a.fill(171)), /^(ab){16}$/);
});

test('413 opening view (as the bot 104): fit while box text stays 12 px or more on screen, else the top box at that zoom', () => {
    assert.equal(L.READABLE_TEXT, 12);
    assert.equal(L.SMALLEST_BOX_TEXT, 14);
    assert.equal(L.READABLE_ZOOM, 12 / 14);
    assert.equal(L.FIT_MAX_ZOOM, 1);
    assert.equal(L.NODE_W, 216, "spec 419b: the person card's width (the mockup's)");
    const P = (x, y) => ({x, y, stacked: false});

    // One box on a big canvas: fitted, never above 100%, centred.
    const one = L.openingView({a: P(0, 0)}, 1000, 700);
    assert.deepEqual(one, {x: 1000 / 2 - (L.NODE_W / 2), y: 700 / 2 - (L.NODE_H / 2), z: 1, fit: true});

    // Fits at READABLE_ZOOM or more: still a fit (the canvas less 15% on each side).
    const mid = L.openingView({a: P(226, 0), b: P(0, 200), c: P(452, 200)}, 900, 600);
    assert.equal(mid.fit, true);
    assert.equal(mid.z, Math.min(1, 900 * 0.7 / (452 + L.NODE_W), 600 * 0.7 / (200 + L.NODE_H)));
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

test('417 Make team (spec 419b: only a box of the team level), in no team, with no team below', () => {
    const withC = {...org417, boxes: {...org417.boxes, c: {level: 'team-leader', team: null}}};
    assert.equal(L.canMakeTeam(withC, chart417, 'c'), true);
    assert.equal(L.canMakeTeam(org417, chart417, 'c'), false, 'spec 419b: no level is not the team level (even when its person\'s role is)');
    assert.equal(L.canMakeTeam(org417, chart417, 'a'), false, 'has a team');
    assert.equal(L.canMakeTeam(org417, chart417, 'a1'), false, 'in a team');
    assert.equal(L.canMakeTeam(org417, chart417, 'ceo'), false, 'another level');
    const teamLevelCeo = {...org417, boxes: {...org417.boxes, ceo: {level: 'team-leader', team: null}}};
    assert.equal(L.canMakeTeam(teamLevelCeo, chart417, 'ceo'), false, 'a team below');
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

// ---- A chart with people (spec 417 amendment 1 drew each team as one card; spec 419 draws every box again). ----
const people417 = {11: 'Ana', 12: 'Bea', 21: 'Mia', 22: 'Ben', 23: 'Kai', 24: 'Ria'};
const cardChart = [
    {...t('ceo'), user_id: null}, {...t('a', 'ceo'), user_id: 11}, {...t('a1', 'a'), user_id: 21}, {...t('a2', 'a1'), user_id: 22},
    {...t('b', 'ceo'), user_id: 12}, {...t('b1', 'b'), user_id: 23}, {...t('b2', 'b'), user_id: null}, {...t('c', 'ceo'), user_id: 24},
];
const nameOf417 = (box) => (box.user_id === null || box.user_id === undefined ? null : people417[box.user_id] || null);

test('417-1 the layout gives a box of its own size its place and never stacks it', () => {
    const boxes = [t('m'), t('t1', 'm'), t('t2', 'm'), t('t3', 'm'), t('t4', 'm')];
    const sizes = {t1: {w: 300, h: 260}, t2: {w: 300, h: 300}, t3: {w: 300, h: 260}, t4: {w: 300, h: 260}};
    const places = L.layoutChart(boxes, sizes);
    const row = L.NODE_H + L.GAP_Y;
    assert.deepEqual(['t1', 't2', 't3', 't4'].map((id) => places[id].y), [row, row, row, row], 'side by side under the Manager');
    assert.equal(places.t2.x - places.t1.x, 300 + L.GAP_X);
    assert.deepEqual([places.t2.w, places.t2.h], [300, 300]);
    assert.equal(L.layoutChart(boxes).t2.stacked, undefined, 'spec 419b: boxes never stack');
});

// ---- Spec 419 (the bot's 108): the org chart made easy. The same cases as the bot's library. ----

test('419 a Team Leader box shows its team: up to 3 pages, then "+N more"; "All pages"; "No pages yet"', () => {
    assert.equal(L.BOX_PAGES, 3);
    assert.equal(L.teamPagesLine({name: 'Glow', pages: ['Alpha FB', 'Beta FB']}), 'Alpha FB, Beta FB');
    assert.equal(L.teamPagesLine({name: 'Glow', pages: ['P1', 'P2', 'P3', 'P4', 'P5']}), 'P1, P2, P3 +2 more');
    assert.equal(L.teamPagesLine({name: 'Glow', pages: 'all'}), 'All pages');
    assert.equal(L.teamPagesLine({name: 'Glow', pages: []}), 'No pages yet');
    assert.equal(L.teamPagesLine(null), null);
    // Every box of the team is drawn (no team card): the leader boxes hold the team, the boxes under them are in it.
    assert.deepEqual(L.heldTeam(org417, chart417, 'b'), org417.teams[0], 'a joined Team Leader box holds the team too');
    assert.equal(L.heldTeam(org417, chart417, 'a1'), null);
    assert.equal(L.memberCount(org417, chart417, 'a'), 3, 'a1, a2 and b1: the boxes under both Team Leader boxes');
    assert.equal(L.MAX_STAFF, 6);
    assert.equal(L.canvasBoxes, undefined, 'spec 417 amendment 1 card drawing is gone');
});

test('419 "Not connected" boxes come from the server', () => {
    assert.equal(L.isUnconnected({unconnected: ['x']}, 'x'), true);
    assert.equal(L.isUnconnected({unconnected: ['x']}, 'y'), false);
    assert.equal(L.isUnconnected({}, 'x'), false, 'an answer from before 419');
    assert.equal(L.isUnconnected(null, 'x'), false);
    assert.deepEqual(L.childrenIds(chart417, 'ceo'), ['a', 'b', 'c']);
});

test('419 the box panel: one form, one Save with only the changed fields', () => {
    const box = {id: 'a1', parent_id: 'a', title: 'Staff', user_id: 21};
    const now = L.boxForm(box, 'staff', '21');
    assert.deepEqual(now, {title: 'Staff', parent: 'a', level: 'staff', person: '21'});
    assert.deepEqual(L.saveBody(now, now), {}, 'nothing changed: no Save');
    assert.deepEqual(L.saveBody({...now, title: ' Staff '}, now), {}, 'the title is compared trimmed');
    assert.deepEqual(L.saveBody({...now, title: ' Senior Staff '}, now), {title: 'Senior Staff'});
    assert.deepEqual(L.saveBody({...now, parent: ''}, now), {parent_id: null}, 'Not connected');
    assert.deepEqual(L.saveBody({...now, parent: 'b', level: '', person: ''}, now), {parent_id: 'b', level: null, user_id: null});
    assert.deepEqual(L.saveBody({...now, person: '30'}, now), {user_id: 30});
    assert.deepEqual(L.saveBody({...now, level: 'ceo'}, now, false), {}, 'no levels: the level is never sent');
    assert.deepEqual(L.boxForm({id: 'x', parent_id: null, title: 'X'}, null, ''), {title: 'X', parent: '', level: '', person: ''});
});

test('419 the Person choices: the current person, people in no box, then people in other boxes, and the move hint', () => {
    const people = {...people417, 30: 'Zed', 31: 'Abe'};
    const {current, choices} = L.personChoices(cardChart, 'a1', people);
    assert.equal(current, '21');
    assert.deepEqual(choices.map((c) => c.label), ['Mia', 'Abe', 'Zed', 'Ana (in A)', 'Bea (in B)', 'Ben (in A2)', 'Kai (in B1)', 'Ria (in C)']);
    assert.equal(L.personMoveHint(choices, '24'), 'Ria moves here; C becomes vacant.');
    assert.equal(L.personMoveHint(choices, '30'), null, 'someone in no box');
    assert.equal(L.personMoveHint(choices, ''), null, 'Vacant');
    // A vacant box: no current person. Boxes this person may not change are left out; someone who left is never offered.
    const vacant = L.personChoices(cardChart, 'b2', people, (box) => box.id !== 'c');
    assert.equal(vacant.current, '');
    assert.ok(!vacant.choices.some((c) => c.value === '24'));
    const left = L.personChoices([{id: 'p', parent_id: null, title: 'P', user_id: 99}, {id: 'q', parent_id: 'p', title: 'Q', user_id: 98}], 'p', {});
    assert.deepEqual(left, {current: '99', choices: [{value: '99', label: 'Left the company', name: 'Left the company', from: null}]});
});

test('419 Remove the box (spec 419b: a box with a person can go): the contract\'s question', () => {
    // CEO > (A > (A1 > A2), B > B1, C); team Glow on A and B (joined). A1 holds Mia.
    const people = {21: 'Mia'};
    const withMia = chart417.map((box) => (box.id === 'a1' ? {...box, user_id: 21} : box));
    assert.deepEqual(L.removeQuestion(org417, withMia, 'a1', people),
        {title: 'Remove the box?', text: 'Mia goes back to People not on the chart; the boxes under it move up to A.'});
    assert.deepEqual(L.removeQuestion(org417, chart417, 'a1', people), {title: 'Remove the box?', text: 'The boxes under it move up to A.'});
    assert.deepEqual(L.removeQuestion(org417, chart417, 'ceo', people), {title: 'Remove the box?', text: 'The boxes under it become not connected.'});
    assert.deepEqual(L.removeQuestion(org417, chart417, 'c', people), {title: 'Remove the box?', text: ''});
    const ria = [...chart417.filter((box) => box.id !== 'c'), {...t('c', 'ceo'), user_id: 24}];
    assert.equal(L.removeQuestion(org417, ria, 'c', {24: 'Ria'}).text, 'Ria goes back to People not on the chart.');
    assert.equal(L.removeQuestion(org417, chart417, 'a', people).text, 'The boxes under it move up to CEO. The team Glow stays with the other Team Leader.');
    const alone = {...org417, boxes: {...org417.boxes, b: {level: 'team-leader', team: null}}, teams: [{...org417.teams[0], leaders: ['a']}]};
    assert.equal(L.removeQuestion(alone, chart417, 'a', people).text, 'The boxes under it move up to CEO. The team Glow is removed and its pages become unassigned.');
});

test('419 Delete line: its question; the line bar sits at the middle of the line', () => {
    assert.deepEqual(L.deleteLineQuestion('Chief Executive Officer', 'Design Lead'), {
        title: 'Delete the line above Design Lead?',
        text: 'Design Lead is no longer under Chief Executive Officer. It stays on the chart, not connected, and sees no pages until it is connected again.',
    });
    assert.deepEqual(L.lineMiddle(100, 112, 300, 200, false), {x: 200, y: 156});
    assert.deepEqual(L.lineMiddle(20, 112, 40, 260, true), {x: 30, y: 260}, 'a stacked box: the middle of its line in');
    assert.equal(L.leaderLabel({title: 'Team Leader'}, 'Ana Reyes'), 'Ana Reyes');
    assert.equal(L.leaderLabel({title: 'Team Leader'}, null), 'Team Leader', 'a vacant Team Leader box: its title');
});

test('419 the roles panel: every role with "Sees all pages"; only the changed ticks are sent', () => {
    const view = {roles: {CEO: 'ceo', Marketing: 'staff'}, roles_see_all: [
        {role: 'Owner', sees_all: true, fixed: true}, {role: 'CEO', sees_all: true, fixed: true},
        {role: 'Admin', sees_all: true, fixed: false}, {role: 'Marketing Staff 1', sees_all: false, fixed: false}]};
    assert.deepEqual(L.roleNames(view), ['Owner', 'CEO', 'Admin', 'Marketing Staff 1', 'Marketing']);
    assert.deepEqual(L.roleNames({roles: {CEO: 'ceo'}}), ['CEO'], 'an answer from before 419');
    assert.deepEqual(L.seeAllChanges(view.roles_see_all, {}), {});
    assert.deepEqual(L.seeAllChanges(view.roles_see_all, {Admin: true, 'Marketing Staff 1': true, CEO: false}), {'Marketing Staff 1': true},
        'unchanged and fixed roles are never sent');
    assert.deepEqual(L.seeAllChanges(view.roles_see_all, {Admin: false}), {Admin: false});
});

test('419 the History: the filter in order, its address, the change and the time', () => {
    assert.deepEqual(L.HISTORY_KINDS.map((k) => [k.kind, k.label]), [['', 'All changes'], ['chart', 'Chart'], ['role', 'Roles'],
        ['switch', 'Page access'], ['role_access', 'Sees all pages']]);
    assert.equal(L.historyUrl(''), '/org-chart/history');
    assert.equal(L.historyUrl('role_access'), '/org-chart/history?kind=role_access');
    assert.equal(L.historyChange({before: 'Off', after: 'On'}), 'Off -> On');
    assert.equal(L.historyChange({before: null, after: 'Mae Ramos'}), 'Mae Ramos');
    assert.equal(L.historyChange({before: 'Liza Tan', after: ''}), 'Liza Tan');
    assert.equal(L.historyChange({before: null, after: null}), null);
    assert.equal(L.historyTime('2026-12-17T01:40:00+00:00', 'Asia/Manila'), 'Dec 17, 2026, 9:40 AM');
});

// ---- Spec 419b (the bot's 108b): the networking look, free placement, the people panel. ----
// CEO > (M1 > TL (Team 1) > S1..S4, M2 > TL0 (team level, no team yet)), as the owner's mockup.
const o = (id, parent_id = null, user_id = null, title = id.toUpperCase()) => ({id, parent_id, user_id, title});
const chart419b = [o('ceo', null, 1, 'Chief Executive Officer'), o('m1', 'ceo', null, 'Manager 1'), o('m2', 'ceo', null, 'Manager 2'),
    o('tl', 'm1', 2, 'Marketing - OIC'), o('s1', 'tl', 3, 'Marketing Staff 1'), o('s2', 'tl', 4, 'Marketing Staff 2'), o('s3', 'tl', 5, 'Marketing Staff 3'),
    o('s4', 'tl', 6, 'Marketing Staff 4'), o('tl0', 'm2', null, 'Team Leader')];
const people419b = {1: 'Angelito Forbes', 2: 'Vanessa Lopez', 3: 'Xander Quinitio', 4: 'Rey Claveria', 5: 'Franz Villanueva', 6: 'Francis Avila', 7: 'Kristine Bautista'};
const org419b = {
    levels: [{id: 'ceo', name: 'CEO'}, {id: 'manager', name: 'Manager'}, {id: 'team-leader', name: 'Team Leader'}, {id: 'staff', name: 'Marketing Staff'}],
    team_level: 'team-leader',
    roles: {},
    boxes: {
        ceo: {level: 'ceo', team: null}, m1: {level: 'manager', team: null}, m2: {level: 'manager', team: null},
        tl: {level: 'team-leader', team: {name: 'Team 1', pages: 'all'}}, tl0: {level: 'team-leader', team: null},
        s1: {level: 'staff', team: null}, s2: {level: 'staff', team: null}, s3: {level: 'staff', team: null}, s4: {level: 'staff', team: null},
    },
    teams: [{box_id: 'tl', name: 'Team 1', leaders: ['tl'], commission: null}],
    leader_boxes: ['tl', 'tl0'],
    layout: {},
};
const rectsOverlap = (p, q) => p.x < q.x + q.w && q.x < p.x + p.w && p.y < q.y + q.h && q.y < p.y + p.h;

test('419b team members hang as ONE horizontal row under the Team Leader, inside the tinted team area', () => {
    const at = L.chartPlaces(org419b, chart419b);
    const staff = ['s1', 's2', 's3', 's4'];
    assert.deepEqual(new Set(staff.map((id) => at[id].y)).size, 1, 'one row');
    staff.slice(1).forEach((id, i) => assert.equal(at[id].x, at[staff[i]].x + L.NODE_W + L.GAP_X, 'side by side, in chart order'));
    assert.ok(Object.values(at).every((p) => !p.stacked), 'no vertical side stack');
    assert.equal(at.tl.h, L.NODE_H + L.HEAD_H, 'a Team Leader card has the team header');
    assert.equal(at.tl0.h, L.NODE_H + L.HEAD_H, 'a team-level box with no team: "No team yet" header');
    assert.equal(at.m1.h, L.NODE_H);
    assert.equal(at.tl.x + L.NODE_W / 2, (at.s1.x + at.s4.x + L.NODE_W) / 2, 'the leader is centred over its members');
    assert.equal(at.s1.y, at.tl.y + at.tl.h + L.GAP_Y + L.TEAM_GAP);
    assert.equal(at.tl.y, at.tl0.y, 'siblings of a row share their top');

    const areas = L.teamAreas(org419b, chart419b, at);
    assert.equal(areas.length, 1);
    const area = areas[0];
    assert.equal(area.lead, 'tl');
    assert.equal(area.label, 'Team 1 \u00b7 4 of 6 staff');
    assert.equal(area.full, false);
    assert.deepEqual(area.color, L.TEAM_COLORS[0]);
    for (const id of staff) assert.ok(at[id].x >= area.x && at[id].x + at[id].w <= area.x + area.w && at[id].y >= area.y && at[id].y + at[id].h <= area.y + area.h, id + ' inside');
    assert.ok(area.y > at.tl.y + at.tl.h, 'the leader card sits above the area');
    const boxes = Object.entries(at);
    for (const [id, p] of boxes) if (!staff.includes(id)) assert.ok(!rectsOverlap(p, area), id + ' is outside the team area');
    for (let i = 0; i < boxes.length; i++) for (let j = i + 1; j < boxes.length; j++) assert.ok(!rectsOverlap(boxes[i][1], boxes[j][1]), boxes[i][0] + ' / ' + boxes[j][0]);

    // A team with no staff yet: an empty area under its leader (for "+ Add member").
    const empty = L.teamAreas(org419b, chart419b.filter((box) => !staff.includes(box.id)), L.chartPlaces(org419b, chart419b.filter((box) => !staff.includes(box.id))));
    assert.equal(empty[0].label, 'Team 1 \u00b7 0 of 6 staff');
    assert.ok(empty[0].w >= L.NODE_W);
    // Six staff: full ("+ Add member" hides).
    const six = [...chart419b, o('s5', 'tl'), o('s6', 's1')];
    assert.equal(L.teamAreas(org419b, six, L.chartPlaces(org419b, six))[0].full, true);
    assert.equal(L.teamLabel('Glow', 1), 'Glow \u00b7 1 of 6 staff');
});

test('419b two Team Leaders: side by side at the top of the team, both leaders\' members in the one row below', () => {
    const two = [...chart419b, o('tl2', 'm1', 7, 'Marketing - OIC'), o('s5', 'tl2')];
    const org = {...org419b, boxes: {...org419b.boxes, tl2: {level: 'team-leader', team: {name: 'Team 1', pages: 'all', with: 'tl'}}, s5: {level: 'staff', team: null}},
        teams: [{box_id: 'tl', name: 'Team 1', leaders: ['tl', 'tl2'], commission: null}], leader_boxes: ['tl', 'tl0', 'tl2']};
    const at = L.chartPlaces(org, two);
    assert.equal(at.tl2.y, at.tl.y);
    assert.equal(at.tl2.x, at.tl.x + L.NODE_W + L.GAP_X, 'right beside the first leader');
    assert.deepEqual(new Set(['s1', 's2', 's3', 's4', 's5'].map((id) => at[id].y)).size, 1);
    assert.ok(at.s5.x > at.s4.x, "the second leader's staff after the first's");
    const area = L.teamAreas(org, two, at)[0];
    assert.equal(area.label, 'Team 1 \u00b7 5 of 6 staff');
    assert.ok(at.s5.x + at.s5.w <= area.x + area.w);
    // A joined box above or below the first leader is never drawn beside it (no loop).
    const below = [...chart419b, o('tl3', 's1')];
    const orgBelow = {...org, boxes: {...org.boxes, tl3: {level: 'team-leader', team: {name: 'Team 1', pages: 'all', with: 'tl'}}}, teams: [{box_id: 'tl', name: 'Team 1', leaders: ['tl', 'tl3'], commission: null}]};
    assert.ok(L.chartPlaces(orgBelow, below).tl3.y > L.chartPlaces(orgBelow, below).s1.y);
});

test('419b bus lines: down from the parent\'s "+", across, down into each child\'s top; siblings share the bus', () => {
    assert.equal(L.busPath(100, 100, 300, 200), 'M100,100 V' + (200 - L.BUS_DROP) + ' H300 V200');
    assert.equal(L.busPath(100, 100, 100, 200), 'M100,100 V200', 'straight down');
    assert.equal(L.busPath(100, 100, 300, 110), 'M100,100 V105 H300 V110', 'a child close below: the middle');
    const at = L.chartPlaces(org419b, chart419b);
    const bus = (id) => L.busPath(at.tl.x + at.tl.w / 2, at.tl.y + at.tl.h, at[id].x + at[id].w / 2, at[id].y).split(' ')[1];
    assert.equal(bus('s1'), bus('s4'), 'one bus for a row');
});

test('419b free placement: a saved place wins over the automatic layout; Tidy up is no saved places', () => {
    const auto = L.chartPlaces(org419b, chart419b);
    const moved = L.chartPlaces({...org419b, layout: {s2: {x: 900, y: -50}, gone: {x: 1, y: 1}}}, chart419b);
    assert.deepEqual([moved.s2.x, moved.s2.y, moved.s2.free], [900, -50, true]);
    assert.deepEqual([moved.s2.auto.x, moved.s2.auto.y], [auto.s2.x, auto.s2.y], 'where Tidy up puts it back');
    for (const id of ['ceo', 'm1', 'tl', 's1', 's3']) assert.deepEqual([moved[id].x, moved[id].y, !!moved[id].free], [auto[id].x, auto[id].y, false], id + ' stays');
    assert.equal(moved.gone, undefined);
    assert.deepEqual(L.positionBody('s2', 12.6, -3.2), {positions: {s2: {x: 13, y: -3}}});
    assert.deepEqual(L.positionBody('s2', 250000, -250000), {positions: {s2: {x: 100000, y: -100000}}});
    assert.equal(L.TIDY_QUESTION.title, 'Tidy up?');
    assert.equal(L.TIDY_QUESTION.text, 'Every box goes back to the automatic layout.');
    assert.deepEqual(L.chartPlaces({...org419b, layout: undefined}, chart419b), auto, 'an answer from before 419b');
});

test('419b collapse a branch: the boxes under it are not drawn; "N under" still counts them; remembered per user', () => {
    const at = L.chartPlaces(org419b, chart419b, new Set(['m1']));
    assert.ok(at.m1);
    for (const id of ['tl', 's1', 's4']) assert.equal(at[id], undefined, id + ' hidden');
    assert.deepEqual([...L.hiddenBoxes(chart419b, ['m1'])].sort(), ['s1', 's2', 's3', 's4', 'tl']);
    assert.equal(L.teamAreas(org419b, chart419b, at).length, 0, 'no team area while its leader is hidden');
    assert.equal(L.teamAreas(org419b, chart419b, L.chartPlaces(org419b, chart419b, ['tl'])).length, 0, 'nor while its members are folded');
    assert.equal(L.underCount(chart419b, 'm1'), 5);
    assert.equal(L.underCount(chart419b, 'ceo'), 8);
    assert.equal(L.underCount(chart419b, 's1'), 0);
    assert.equal(L.collapsedKey(7), 'org-chart-collapsed:7');
    assert.deepEqual(L.readCollapsed('["m1","x"]', chart419b), ['m1'], 'only boxes still in the chart');
    assert.deepEqual(L.readCollapsed('not json', chart419b), []);
});

test('419b the person card: initials on a colour per person, level badge "L<n>"', () => {
    assert.equal(L.initials('Angelito Forbes'), 'AF');
    assert.equal(L.initials('  mylene  de la garcia '), 'MG');
    assert.equal(L.initials('Kris'), 'K');
    assert.equal(L.initials(''), '?');
    assert.equal(L.avatarColor(12), L.avatarColor(12), 'stable');
    assert.ok(L.AVATAR_COLORS.includes(L.avatarColor(12)));
    assert.notEqual(L.avatarColor(1), L.avatarColor(2));
    assert.equal(L.levelBadge(org419b, 'm1'), 'L2');
    assert.equal(L.levelBadge(org419b, 's1'), 'L4');
    assert.equal(L.levelBadge(org419b, 'nope'), null);
    assert.equal(L.zoomLabel(0.9), '90%');
    assert.equal(L.zoomLabel(0.564), '56%');
});

test('419b Make team shows only on a team-level box with no team, not inside a team (the live "Marketing Staff" bug)', () => {
    assert.equal(L.canMakeTeam(org419b, chart419b, 'tl0'), true);
    assert.equal(L.canMakeTeam(org419b, chart419b, 'tl'), false, 'leads a team');
    assert.equal(L.canMakeTeam(org419b, chart419b, 's1'), false, 'a staff box');
    // The live case: a box under a Team Leader with no level (made before 419b) whose person's role is on the team level.
    const live = {...org419b, boxes: {...org419b.boxes, s1: {level: null, team: null}}, leader_boxes: ['tl', 'tl0', 's1']};
    assert.equal(L.canMakeTeam(live, chart419b, 's1'), false);
    // Even a box set to the team level is not offered inside a team.
    const inside = {...org419b, boxes: {...org419b.boxes, s1: {level: 'team-leader', team: null}}};
    assert.equal(L.canMakeTeam(inside, chart419b, 's1'), false);
    assert.equal(L.canMakeTeam(org419b, chart419b, 'm1'), false, 'a manager');
    // Join an existing team is offered beside Make team (Team 1 for TL0).
    assert.deepEqual(L.joinChoices(org419b, chart419b, 'tl0').map((c) => c.box_id), ['tl']);
});

test('419b dragging: what a drop does, in words', () => {
    // A box dragged over another box.
    assert.equal(L.boxDropLabel(org419b, chart419b, 'm2', people419b), 'Drop to put under Manager 2');
    assert.equal(L.boxDropLabel(org419b, chart419b, 'ceo', people419b), 'Drop to put under Angelito Forbes');
    assert.equal(L.boxDropLabel(org419b, chart419b, 'tl', people419b), 'Drop to add as a member of Team 1 (5 of 6)');
    assert.equal(L.boxDropLabel(org419b, chart419b, null, people419b), 'Drop on a box to put it under it');
    // A person from the side panel: a vacant box is filled; on a Team Leader, a new member box; else nothing.
    assert.deepEqual(L.personDrop(org419b, chart419b, 'm2', people419b), {action: 'fill', label: 'Drop to put in Manager 2'});
    assert.deepEqual(L.personDrop(org419b, chart419b, 'tl', people419b), {action: 'add', label: 'Drop to add to Team 1 (member 5 of 6)'});
    assert.deepEqual(L.personDrop(org419b, chart419b, 's1', people419b), {action: null, label: 'Drop on a vacant box or a Team Leader'});
    const six = [...chart419b, o('s5', 'tl'), o('s6', 'tl', 9)];
    assert.deepEqual(L.personDrop(org419b, six, 'tl', people419b), {action: 'add', label: 'Team 1 has 6 of 6 staff'});
    // A box whose person left: vacant.
    const left = chart419b.map((box) => (box.id === 's1' ? {...box, user_id: 99} : box));
    assert.equal(L.personDrop(org419b, left, 's1', people419b).action, 'fill');
});

test('419b People not on the chart: in no box, by name, searched', () => {
    const list = [{id: 7, name: 'Kristine Bautista', role: 'Marketing Staff 1'}, {id: 8, name: 'Paolo Mendoza', role: 'Order Checker'},
        {id: 3, name: 'Xander Quinitio', role: 'Marketing Staff 1'}, {id: 9, name: 'carlo Ramirez', role: null}];
    assert.deepEqual(L.peopleRows(list, chart419b, '').map((p) => p.id), [9, 7, 8], 'in no box, by name');
    assert.deepEqual(L.peopleRows(list, chart419b, '  KRIS ').map((p) => p.id), [7]);
    assert.deepEqual(L.peopleRows(list, chart419b, 'zzz'), []);
    assert.deepEqual(L.peopleRows(list, chart419b, '')[1], {id: 7, name: 'Kristine Bautista', role: 'Marketing Staff 1', initials: 'KB', color: L.avatarColor(7)});
});
test('419b amendment 1: a box dropped on a Team Leader: co-leader on the team level (up to 2), else a member (up to 6)', () => {
    const roles = {8: 'Marketing - OIC', 9: 'Marketing Staff 1'};
    const org = {...org419b, roles: {'Marketing - OIC': 'team-leader', 'Marketing Staff 1': 'staff'},
        boxes: {...org419b.boxes, loose: {level: null, team: null}, st: {level: 'staff', team: null}}};
    const people = {...people419b, 8: 'Olive Reyes', 9: 'Sam Cruz'};
    const chart = [...chart419b, o('loose', null, 8, 'Second OIC'), o('st', null, 9, 'Marketing Staff 5'), o('plain', null, null, 'Helper')];
    // Co-leader: a team-level box (its own level, else its person's role's); named by first name, else the box title.
    assert.deepEqual(L.boxDrop(org, chart, 'tl', people, 'tl0', roles), {action: 'coleader', label: 'Drop to make Team Leader a co-leader of Team 1'});
    assert.deepEqual(L.boxDrop(org, chart, 'tl', people, 'loose', roles), {action: 'coleader', label: 'Drop to make Olive a co-leader of Team 1'});
    assert.equal(L.onTeamLevel(org, chart, 'loose', roles), true);
    assert.equal(L.onTeamLevel(org, chart, 'loose', {}), false, 'no role known: not a Team Leader box');
    // A member: a staff box or a box with no level; n = the members after the drop.
    assert.deepEqual(L.boxDrop(org, chart, 'tl', people, 'st', roles), {action: 'member', label: 'Drop to add as a member of Team 1 (5 of 6)'});
    assert.deepEqual(L.boxDrop(org, chart, 'tl', people, 'plain', roles), {action: 'member', label: 'Drop to add as a member of Team 1 (5 of 6)'});
    assert.deepEqual(L.boxDrop(org, chart, 'tl', people, 's1', roles).label, 'Drop to add as a member of Team 1 (4 of 6)', 'already a member: the count stays');
    // Over the joined leader: the same team. A third leader is refused; a 7th member too (no drop).
    const two = {...org, boxes: {...org.boxes, tl0: {level: 'team-leader', team: {with: 'tl'}}}, teams: [{box_id: 'tl', name: 'Team 1', leaders: ['tl', 'tl0'], commission: null}]};
    assert.deepEqual(L.boxDrop(two, chart, 'tl0', people, 'loose', roles), {action: null, label: 'Team 1 already has 2 leaders.'});
    assert.equal(L.leadersFull('Team 1'), 'Team 1 already has 2 leaders.');
    const six = [...chart, o('s5', 'tl'), o('s6', 'tl')];
    assert.deepEqual(L.boxDrop(org, six, 'tl', people, 'plain', roles), {action: null, label: 'Team 1 has 6 of 6 staff'});
    assert.equal(L.boxDrop(org, six, 'tl', people, 'loose', roles).action, 'coleader', 'leaders do not count toward the 6');
    // Not a Team Leader box: under it.
    assert.deepEqual(L.boxDrop(org, chart, 'm2', people, 'tl0', roles), {action: 'under', label: 'Drop to put under Manager 2'});
    assert.deepEqual(L.boxDrop(org, chart, null, people, 'tl0', roles), {action: null, label: 'Drop on a box to put it under it'});
    // The question before the drop.
    assert.deepEqual(L.coLeaderQuestion(org, chart, 'loose', 'tl', people), {title: 'Make Olive a co-leader of Team 1?',
        text: 'It joins Team 1 beside Vanessa Lopez: the same team and pages. Its line goes to the same box as theirs.'});
});

test('419b amendment 1: Delete line keeps the box where it is; the line end and the top dot start the box drag', () => {
    assert.deepEqual(L.unlinkBody('s2', {x: 120.4, y: -33.6, w: 216, h: 86}), {save: true, parent_id: null, position: {x: 120, y: -34}});
    assert.deepEqual(L.unlinkBody('s2', undefined), {save: true, parent_id: null});
    assert.deepEqual(L.unlinkBody('s2', {x: 2e6, y: 0}).position, {x: 100000, y: 0});
    const place = {x: 100, y: 300};
    assert.equal(L.onLineEnd({x: 208, y: 290}, place, 216), true, 'just above the top dot');
    assert.equal(L.onLineEnd({x: 208, y: 300 - L.BUS_DROP - 1}, place, 216), false, 'higher up: the line (choose it)');
    assert.equal(L.onLineEnd({x: 240, y: 290}, place, 216), false, 'beside the line');
    assert.equal(L.onLineEnd({x: 208, y: 290}, undefined, 216), false);
});

test('419b amendment 1: the team colours start with the mockup teal, the same list as the bot', () => {
    assert.deepEqual(L.TEAM_COLORS[0], {band: '#0D9488', line: '#14B8A6', tint: '#F0FDFA', border: '#99F6E4', text: '#0F766E'});
    assert.equal(L.TEAM_COLORS.length, 8);
    for (const c of L.TEAM_COLORS) assert.deepEqual(Object.keys(c), ['band', 'line', 'tint', 'border', 'text']);
    assert.equal(new Set(L.TEAM_COLORS.map((c) => c.band)).size, 8);
});
test('419b amendment 1: a team with 2 leaders has both leader cards at the top of its area (as the bot); with 1, the leader stays above it', () => {
    const inside = (p, a) => p.x >= a.x && p.y >= a.y && p.x + p.w <= a.x + a.w && p.y + p.h <= a.y + a.h;
    const one = L.chartPlaces(org419b, chart419b);
    const [single] = L.teamAreas(org419b, chart419b, one);
    assert.ok(single.y > one.tl.y + one.tl.h, 'one leader: above the area');
    const two = {...org419b, boxes: {...org419b.boxes, tl0: {level: 'team-leader', team: {with: 'tl'}}},
        teams: [{box_id: 'tl', name: 'Team 1', leaders: ['tl', 'tl0'], commission: null}]};
    const chart = chart419b.map((box) => (box.id === 'tl0' ? {...box, parent_id: 'm1'} : box));
    const at = L.chartPlaces(two, chart);
    const [area] = L.teamAreas(two, chart, at);
    assert.equal(at.tl.y, at.tl0.y, 'side by side');
    assert.equal(area.y, at.tl.y - L.LEADERS_TOP, 'the area starts just above the leader cards');
    for (const id of ['tl', 'tl0', 's1', 's2', 's3', 's4']) assert.ok(inside(at[id], area), id + ' inside the area');
    assert.equal(area.y + area.h, Math.max(...['s1', 's2', 's3', 's4'].map((id) => at[id].y + at[id].h)) + L.TEAM_FOOT, 'the footer under the members');
    // 2 leaders and no members yet: the area holds the two leader cards, the footer under them.
    const bare = chart.filter((box) => !/^s\d$/.test(box.id));
    const atBare = L.chartPlaces(two, bare);
    const [empty] = L.teamAreas(two, bare, atBare);
    for (const id of ['tl', 'tl0']) assert.ok(inside(atBare[id], empty), id + ' inside');
    assert.equal(empty.count, 0);
});
// ---- Amendment 419b-2 ----
const roles2 = {8: 'Marketing - OIC', 3: 'Marketing Staff 1', 9: 'Marketing Staff 1'};
const org2 = {...org419b, roles: {'Marketing - OIC': 'team-leader', 'Marketing Staff 1': 'staff'},
    boxes: {...org419b.boxes, oic: {level: null, team: null}, s1: {level: null, team: null}}};
const chart2 = [...chart419b, o('oic', 'm2', 8, 'Marketing - OIC 2'), o('kid', 'oic', 9, 'Staff under the OIC')];

test('419b-2 B1: Make team on a box with no level whose person\'s role is on the team level', () => {
    assert.equal(L.canMakeTeam(org2, chart2, 'oic', roles2), true, 'a no-level OIC box keeps Make team');
    assert.equal(L.canMakeTeam(org2, chart2, 'oic', {}), false, 'no role known');
    assert.equal(L.canMakeTeam(org2, chart2, 's1', roles2), false, 'a staff role under a leader (no level): no');
    const oicInTeam = chart2.map((box) => (box.id === 's1' ? {...box, user_id: 8} : box)).filter((box) => box.id !== 'oic' && box.id !== 'kid');
    assert.equal(L.canMakeTeam(org2, oicInTeam, 's1', roles2), false, 'still hidden inside a team');
    const teamBelow = {...org2, boxes: {...org2.boxes, kid: {level: 'team-leader', team: {name: 'Below', pages: []}}}};
    assert.equal(L.canMakeTeam(teamBelow, chart2, 'oic', roles2), false, 'a team below it');
    assert.equal(L.canMakeTeam(org419b, chart419b, 'tl0'), true, 'a box of the team level, as before');
});

test('419b-2 B2: no co-leader drop for someone who may not change teams', () => {
    assert.deepEqual(L.boxDrop(org419b, chart419b, 'tl', people419b, 'tl0', {}, false), {action: null, label: L.TEAM_RIGHTS});
    assert.equal(L.TEAM_RIGHTS, "Only the CEO, Owner or the branch's editor can change teams.");
    assert.equal(L.boxDrop(org419b, chart419b, 'tl', people419b, 'tl0', {}, true).action, 'coleader');
    const plain = [...chart419b, o('plain', null, null, 'Helper')];
    assert.equal(L.boxDrop(org419b, plain, 'tl', people419b, 'plain', {}, false).action, 'member', 'a member drop is a plain move');
});

test('419b-2 B7: the remove confirm says the person loses the pages when page access follows the chart', () => {
    const people = {21: 'Mia Cruz'};
    const withMia = chart417.map((box) => (box.id === 'a1' ? {...box, user_id: 21} : box));
    const on = {...org417, page_access_by_chart: true};
    assert.equal(L.removeQuestion(on, withMia, 'a1', people).text,
        'Mia Cruz goes back to People not on the chart; the boxes under it move up to A. Mia Cruz loses the pages this box gave.');
    assert.equal(L.removeQuestion({...org417, page_access_by_chart: false}, withMia, 'a1', people).text,
        'Mia Cruz goes back to People not on the chart; the boxes under it move up to A.', 'switch off');
    assert.equal(L.removeQuestion(on, chart417, 'a1', people).text, 'The boxes under it move up to A.', 'a vacant box');
});
// ---- Spec 435: the Team box, one box with slots for 2 Team Leaders and 6 members ----
// A > M > North (a Team box: Ana in a leader slot, Mia and a vacant member slot), and a box "H" left hanging under it.
const org435 = {
    levels: org.levels, team_level: 'team-leader', roles: {CEO: 'ceo', Marketing: 'staff'},
    boxes: {
        a: {level: 'ceo', team: null}, m: {level: 'manager', team: null},
        t: {level: 'team-leader', team: {name: 'North', pages: ['Beta FB']}, kind: 'team'},
        l1: {level: 'team-leader', team: null, slot: 'leader', team_box: 't'},
        s1: {level: 'staff', team: null, slot: 'member', team_box: 't'},
        s2: {level: 'staff', team: null, slot: 'member', team_box: 't'},
        old: {level: 'team-leader', team: {name: 'Old', pages: []}},
    },
    teams: [{box_id: 't', name: 'North', leaders: ['l1'], commission: {active: false, rules: []}, kind: 'team',
        slots: {leaders: [{box_id: 'l1', user_id: 11}], members: [{box_id: 's1', user_id: 21}, {box_id: 's2', user_id: null}]}, max_leaders: 2, max_members: 6},
        {box_id: 'old', name: 'Old', leaders: ['old'], commission: {active: false, rules: []}}],
};
const chart435 = [b('a'), b('m', 'a'), b('t', 'm'), b('l1', 't', 11), b('s1', 't', 21), b('s2', 't'), b('h', 't', 31), b('old', 'm'), b('tl', 'm')];
const people435 = {11: 'Ana Oic', 21: 'Mia Staff', 31: 'Enzo Staff', 41: 'Joy Staff'};

test('435-2 a Team box is one card of its own size; its slots are inside it and the boxes under it hang below', () => {
    assert.equal(L.CARD_W, 456);
    assert.equal(L.CARD_H, 310);
    const at = L.chartPlaces(org435, chart435, []);
    assert.deepEqual([at.t.w, at.t.h], [L.CARD_W, L.CARD_H]);
    for (const slot of ['l1', 's1', 's2']) assert.equal(at[slot], undefined, slot + ' is drawn inside the card');
    assert.ok(at.h.y >= at.t.y + L.CARD_H + L.GAP_Y, 'a box under the Team box hangs below the card');
    assert.equal(at.t.x + L.CARD_W / 2, at.h.x + L.NODE_W / 2, 'centred over it');
    assert.deepEqual(L.teamAreas(org435, chart435, at).map((a) => a.lead), ['old'], 'no team area around a Team box');
    assert.deepEqual(L.cardChildren(org435, chart435, 't'), ['h']);
    assert.equal(L.isTeamCard(org435, 't'), true);
    assert.equal(L.isTeamCard(org435, 'old'), false);
    assert.deepEqual(L.slotOf(org435, 's1'), {team: 't', role: 'member'});
    assert.equal(L.slotOf(org435, 'h'), null);
});

test('435-2 the card: header, "Team Leaders · n of 2" with 2 slots, "Members · n of 6" with 6 slots, empty slots to add', () => {
    const card = L.cardView(org435, chart435, 't', people435);
    assert.deepEqual([card.name, card.pagesShort, card.pages], ['North', '1 page', 'Beta FB']);
    assert.equal(card.leadersLabel, 'Team Leaders · 1 of 2');
    assert.equal(card.membersLabel, 'Members · 2 of 6');
    assert.equal(card.leaders.length, 2);
    assert.equal(card.members.length, 6);
    assert.deepEqual([card.leaders[0].name, card.leaders[0].initials, card.leaders[0].box_id], ['Ana Oic', 'AO', 'l1']);
    assert.deepEqual([card.leaders[1].label, card.leaders[1].box_id], ['+ Add leader', null]);
    assert.deepEqual(card.members.map((s) => s.label), ['Mia Staff', '+ Add member', '+ Add member', '+ Add member', '+ Add member', '+ Add member']);
    assert.equal(card.members[1].box_id, 's2', 'a vacant slot box is an empty slot that keeps its box');
    assert.equal(card.color, L.TEAM_COLORS[0]);
    assert.equal(card.leadersFull, false);
    assert.equal(card.membersFull, false, '3 of 6 counted: 2 member slots and the box under it');
});

test('435-1 "Add a box" asks Person or Team; a Team box is named "Team <n>" with no pages', () => {
    const kinds = (rights, parent) => L.addKinds(org435, chart435, rights, parent).map((k) => [k.kind, k.label, k.disabled, k.why]);
    assert.deepEqual(kinds(ceo, 'm'), [['person', 'Person', false, null], ['team', 'Team', false, null]]);
    assert.deepEqual(kinds(ceo, 'h')[1], ['team', 'Team', true, L.TEAM_NESTED], 'teams don\'t nest');
    assert.deepEqual(kinds({...manager, below: 'm'}, 'm')[1], ['team', 'Team', false, null], 'a branch editor under their own box');
    assert.deepEqual(kinds({...manager, below: 'm'}, 'a')[1], ['team', 'Team', true, L.TEAM_RIGHTS]);
    assert.deepEqual(kinds(admin, 'm')[1], ['team', 'Team', true, L.TEAM_RIGHTS], 'an Admin: no team rights');
    assert.equal(L.defaultTeamName(org435, chart435), 'Team 3');
    assert.deepEqual(L.teamBoxBody(' Team 3 ', 'm', 'k'), {kind: 'team', title: 'Team 3', parent_id: 'm', add_key: 'k', team: {name: 'Team 3', pages: []}});
});

test('435-3 a slot: who sits there, the people in no box, and its one write', () => {
    assert.deepEqual(L.slotChoices(chart435, 'l1', people435), [{value: '11', label: 'Ana Oic'}, {value: '41', label: 'Joy Staff'}]);
    assert.deepEqual(L.slotChoices(chart435, null, people435), [{value: '41', label: 'Joy Staff'}]);
    assert.deepEqual(L.slotBody('member', null, '41'), {slot: {role: 'member', box_id: null, user_id: 41}});
    assert.deepEqual(L.slotBody('leader', 'l1', null), {slot: {role: 'leader', box_id: 'l1', user_id: null}});
    assert.deepEqual(L.slotRemoveQuestion(org435, chart435, 't', 'l1', people435),
        {title: 'Remove Ana Oic from North?', text: 'Ana Oic goes back to People not on the chart. The slot is empty again.'});
});

test('435-5/7 drops on a Team box, the limits, and removing it', () => {
    assert.deepEqual(L.boxDrop(org435, chart435, 't', people435, 'tl', {}, true), {action: null, label: L.IN_SLOTS});
    assert.deepEqual(L.personDrop(org435, chart435, 't', people435), {action: 'slot', role: 'member', label: 'Drop to add as a member of North (3 of 6)'});
    const full = [...chart435, b('x1', 't'), b('x2', 't'), b('x3', 't')];
    assert.deepEqual(L.personDrop(org435, full, 't', people435), {action: null, label: 'North already has 6 members.'});
    assert.equal(L.cardView(org435, full, 't', people435).membersFull, true);
    assert.deepEqual(L.removeQuestion(org435, chart435, 't', people435), {title: 'Remove the box?',
        text: 'Ana Oic, Mia Staff go back to People not on the chart. The boxes under it move up to M. The team North is removed and its pages become unassigned.'});
    assert.deepEqual(L.joinChoices(org435, chart435, 'tl').map((c) => c.box_id), ['old'], 'a Team box is never joined');
});

test('435-8 an old-style team draws as before', () => {
    const at = L.chartPlaces(org435, chart435, []);
    assert.deepEqual([at.old.w, at.old.h], [L.NODE_W, L.NODE_H_HEAD]);
    assert.equal(L.removeQuestion(org435, chart435, 'old', people435).text, 'The team Old is removed and its pages become unassigned.');
});
test('435-2 a filled slot shows the role or title under the name, as a Person box; an empty slot none', () => {
    const card = L.cardView(org435, chart435, 't', people435);
    assert.deepEqual([card.leaders[0].label, card.leaders[0].sub], ['Ana Oic', 'L1'], "the slot box's title");
    assert.equal(card.members[0].sub, 'S1');
    assert.equal(card.members[1].sub, null, 'a vacant slot box: no second line');
    assert.equal(card.leaders[1].sub, null, 'an empty slot: no second line');
    const untitled = chart435.map((box) => (box.id === 'l1' ? {...box, title: ' '} : box));
    assert.equal(L.cardView(org435, untitled, 't', people435, {11: 'Marketing - OIC'}).leaders[0].sub, 'Marketing - OIC', 'no title: the person\'s role');
    assert.equal(L.cardView(org435, untitled, 't', people435).leaders[0].sub, null, 'neither: none');
    assert.deepEqual([L.CARD_W, L.CARD_H, L.SLOT_H], [456, 310, 44], 'the two lines (18 + 16 px) fit the 44 px slot: the card keeps its size');
});
test('435-10 the team\'s own Team Leader adds people not on the chart as members and removes members; nothing else', () => {
    const may = (role, slotBox, me, organize) => L.slotRights(org435, chart435, 't', role, slotBox, me, organize, people435);
    assert.equal(L.ledCard(org435, chart435, 11), 't', 'Ana sits in a leader slot of North');
    assert.equal(L.ledCard(org435, chart435, 21), null, 'Mia is a member');
    assert.equal(L.ledCard(org435, chart435, 31), null, 'Enzo is in a box under it, not a slot');
    // Ana, without the rights of a team change.
    assert.deepEqual(may('member', null, 11, false), {pick: true, remove: false, choices: [{value: '41', label: 'Joy Staff'}], hint: null}, 'an empty member slot: only people not on the chart');
    assert.deepEqual(may('member', 's2', 11, false), {pick: true, remove: false, choices: [{value: '41', label: 'Joy Staff'}], hint: null}, 'a vacant member slot box too');
    assert.deepEqual(may('member', 's1', 11, false), {pick: false, remove: true, choices: [{value: '21', label: 'Mia Staff'}], hint: L.LEADER_MEMBERS_ONLY}, 'a member: remove, never swap');
    assert.deepEqual(may('leader', 'l1', 11, false), {pick: false, remove: false, choices: [{value: '11', label: 'Ana Oic'}], hint: L.LEADER_MEMBERS_ONLY}, 'a leader slot: read only');
    assert.deepEqual(may('leader', null, 11, false), {pick: false, remove: false, choices: [], hint: L.LEADER_MEMBERS_ONLY});
    // Not this team's Team Leader: read only.
    assert.deepEqual(may('member', null, 21, false), {pick: false, remove: false, choices: [], hint: L.TEAM_RIGHTS}, 'a member');
    const other = [...chart435, b('t2', 'm'), b('l2', 't2', 51)];
    const org2 = {...org435, boxes: {...org435.boxes, t2: {level: 'team-leader', team: {name: 'South', pages: []}, kind: 'team'}, l2: {level: 'team-leader', team: null, slot: 'leader', team_box: 't2'}}};
    assert.equal(L.ledCard(org2, other, 51), 't2');
    assert.deepEqual(L.slotRights(org2, other, 't', 'member', 's1', 51, false, people435), {pick: false, remove: false, choices: [{value: '21', label: 'Mia Staff'}], hint: L.TEAM_RIGHTS}, 'another team\'s leader');
    // The rights of a team change: everything, as before.
    assert.deepEqual(may('leader', 'l1', 1, true), {pick: true, remove: true, choices: L.slotChoices(chart435, 'l1', people435), hint: null});
    assert.equal(L.LEADER_AVAILABLE_ONLY, 'A Team Leader can only add people who are not on the chart yet.');
});
// ---- Spec 439: the title of a Team box slot (the second line under the name) ----
test('439-1/3 a filled slot\'s Title: who may change it, and its one write', () => {
    const named = (role, slotBox, me, organize) => L.slotTitle(org435, chart435, 't', role, slotBox, me, organize);
    assert.equal(L.MAX_TITLE, 80);
    assert.equal(L.LEADER_TITLES_MEMBERS, 'A Team Leader can only change the titles of members.');
    // The rights of a team change: any filled slot.
    assert.deepEqual(named('leader', 'l1', 1, true), {show: true, edit: true, value: 'L1', hint: null});
    assert.deepEqual(named('member', 's1', 1, true), {show: true, edit: true, value: 'S1', hint: null});
    // Only a filled slot has a Title: an empty slot, and a vacant slot box, none.
    assert.equal(named('member', null, 1, true).show, false);
    assert.equal(named('member', 's2', 1, true).show, false);
    // The team's own Team Leader: its member slots, not a leader slot (their own neither).
    assert.deepEqual(named('member', 's1', 11, false), {show: true, edit: true, value: 'S1', hint: null});
    assert.deepEqual(named('leader', 'l1', 11, false), {show: true, edit: false, value: 'L1', hint: L.LEADER_TITLES_MEMBERS});
    // Anyone else: read only.
    assert.deepEqual(named('member', 's1', 21, false), {show: true, edit: false, value: 'S1', hint: L.TEAM_RIGHTS}, 'a member');
    const other = [...chart435, b('t2', 'm'), b('l2', 't2', 51)];
    const org2 = {...org435, boxes: {...org435.boxes, t2: {level: 'team-leader', team: {name: 'South', pages: []}, kind: 'team'}, l2: {level: 'team-leader', team: null, slot: 'leader', team_box: 't2'}}};
    assert.deepEqual(L.slotTitle(org2, other, 't', 'member', 's1', 51, false), {show: true, edit: false, value: 'S1', hint: L.TEAM_RIGHTS}, 'another team\'s leader');
    // The write: PATCH the Team box with {slot: {role, box_id, title}}, trimmed; "" for none.
    assert.deepEqual(L.slotTitleBody('member', 's1', '  Closer  '), {slot: {role: 'member', box_id: 's1', title: 'Closer'}});
    assert.deepEqual(L.slotTitleBody('leader', 'l1', '   '), {slot: {role: 'leader', box_id: 'l1', title: ''}});
});
test('439-2 a slot with no title shows the person\'s role, never a blank line', () => {
    const none = chart435.map((box) => (box.id === 's1' ? {...box, title: ''} : box));
    assert.equal(L.slotTitle(org435, none, 't', 'member', 's1', 1, true).value, '', 'the field is empty');
    assert.equal(L.cardView(org435, none, 't', people435, {21: 'Marketing Staff 1'}).members[0].sub, 'Marketing Staff 1');
    assert.equal(L.cardView(org435, none, 't', people435, {}).members[0].sub, null, 'no role either: no second line');
    const titled = chart435.map((box) => (box.id === 's1' ? {...box, title: 'Closer'} : box));
    assert.equal(L.cardView(org435, titled, 't', people435, {21: 'Marketing Staff 1'}).members[0].sub, 'Closer', 'a title wins over the role');
});
