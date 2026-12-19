// Spec 413: the org chart canvas on /org-chart, the same screen as the bot's spec 104 (its resources/js/lib/org-canvas.ts):
// the layout of the boxes, who may change which box, levels, teams and the team pages picker. Pure functions only (no
// DOM), so the page and tests/js/org-chart.test.cjs share them. The server decides every change; these only choose which
// controls to show. Text from the chart is never turned into HTML here or on the page.
(function (root) {
    'use strict';

    // Spec 419b (the owner's mockup): a person card, its team header, the gaps between rows and cards, the team area.
    const NODE_W = 216;
    const NODE_H = 86;
    /** The coloured header on a Team Leader card ("Team 1 · All pages") or a team-level box with no team ("No team yet"). */
    const HEAD_H = 26;
    const GAP_X = 24;
    const GAP_Y = 72;
    /** More room above a team's members: the team area's top and its bus line sit there. */
    const TEAM_GAP = 24;
    /** The team area around its members: the sides, above them, and its footer ("Team 1 · 4 of 6 staff", "+ Add member"). */
    const TEAM_PAD = 24;
    const TEAM_PAD_TOP = 48;
    const TEAM_FOOT = 64;
    /** The width of the area of a team with no staff yet. */
    const EMPTY_TEAM_W = 300;
    /** How far above a child's top the bus line runs across. */
    const BUS_DROP = 28;
    /** A saved place is within this many canvas units of 0 (the server clamps too). */
    const MAX_POSITION = 100000;
    /** Spec 413: kept for an answer that still asks; spec 419b never stacks. */
    const STACK_FROM = Infinity;

    const sum = (list) => list.reduce((a, b) => a + b, 0);

    /** The children of each box, in the order given; a box whose parent is not in the list is at the top (key ''). */
    function childrenOf(boxes) {
        const ids = new Set(boxes.map((box) => box.id));
        const children = new Map();
        for (const box of boxes) {
            const parent = box.parent_id !== null && ids.has(box.parent_id) ? box.parent_id : '';
            if (!children.has(parent)) children.set(parent, []);
            children.get(parent).push(box.id);
        }
        return children;
    }

    /** Every box under a folded box (not the folded boxes themselves), by the boxes' own lines. */
    function hiddenBoxes(boxes, collapsed) {
        const out = new Set();
        for (const id of collapsed || []) for (const below of descendantsOf(boxes, id)) out.add(below);
        return out;
    }

    /**
     * Top-down positions {x, y, w, h} (top-left corners) of every box shown: each box centred over the boxes under it,
     * subtrees side by side, top boxes side by side, every row of children side by side (spec 419b: never stacked).
     * `sizes` {id: {w, h}}: a box of its own size. `opts`:
     * - collapsed: the folded boxes; the boxes under them are not placed;
     * - partners: {first box: [joined boxes]}: a team's second Team Leader box stands right beside its first, and the
     *   boxes under both hang in one row below them (never when it is above or below the first);
     * - teams: the first boxes of the teams: their members get the team area's room around and above them;
     * - positions: {id: {x, y}}: where a box was dragged; it wins over the automatic place (kept as `auto`).
     */
    function layoutChart(boxes, sizes, opts) {
        opts = opts || {};
        const hidden = hiddenBoxes(boxes, opts.collapsed);
        const shown = boxes.filter((box) => !hidden.has(box.id));
        const children = childrenOf(shown);
        const ids = new Set(shown.map((box) => box.id));
        const folded = new Set(opts.collapsed || []);
        const teams = new Set(opts.teams || []);
        // A joined Team Leader box beside its team's first box: never when one is above or below the other (a loop).
        const partnerOf = new Map();
        for (const [lead, list] of Object.entries(opts.partners || {})) {
            if (!ids.has(lead) || partnerOf.has(lead)) continue;
            const below = descendantsOf(shown, lead);
            for (const id of list) {
                if (id === lead || !ids.has(id) || partnerOf.has(id) || below.has(id) || descendantsOf(shown, id).has(lead)) continue;
                partnerOf.set(id, lead);
            }
        }
        const unit = (id) => [id, ...[...partnerOf.entries()].filter(([, lead]) => lead === id).map(([p]) => p)];
        const kids = (id) => unit(id).flatMap((u) => (folded.has(u) ? [] : children.get(u) || [])).filter((k) => !partnerOf.has(k));
        const ownW = (id) => (sizes && sizes[id] && sizes[id].w) || NODE_W;
        const ownH = (id) => (sizes && sizes[id] && sizes[id].h) || NODE_H;
        const unitW = (id) => sum(unit(id).map(ownW)) + GAP_X * (unit(id).length - 1);
        const unitH = (id) => Math.max(...unit(id).map(ownH));
        const isTeam = (id) => teams.has(id) && !folded.has(id);
        const rowW = (list) => sum(list.map(width)) + GAP_X * Math.max(0, list.length - 1);
        const widths = new Map();
        const seen = new Set();

        function width(id) {
            if (widths.has(id)) return widths.get(id);
            if (seen.has(id)) return unitW(id); // a cycle never comes from the site; drawn as a leaf rather than looping
            seen.add(id);
            const list = kids(id);
            let w = Math.max(unitW(id), rowW(list));
            if (isTeam(id)) w = Math.max(w, (list.length ? rowW(list) : EMPTY_TEAM_W) + 2 * TEAM_PAD);
            widths.set(id, w);
            return w;
        }

        const placed = {};
        const place = (id, left, top) => {
            if (placed[id]) return;
            const w = width(id);
            let x = left + (w - unitW(id)) / 2;
            for (const m of unit(id)) {
                placed[m] = {x, y: top, w: ownW(m), h: ownH(m)};
                x += ownW(m) + GAP_X;
            }
            const list = kids(id);
            const below = top + unitH(id) + GAP_Y + (isTeam(id) ? TEAM_GAP : 0);
            let cx = left + (w - rowW(list)) / 2;
            for (const child of list) {
                place(child, cx, below);
                cx += width(child) + GAP_X;
            }
        };

        let left = 0;
        for (const root of (children.get('') || []).filter((id) => !partnerOf.has(id))) {
            place(root, left, 0);
            left += width(root) + GAP_X * 2;
        }
        // Spec 419b: a box dragged to a place of its own stays there.
        for (const [id, p] of Object.entries(opts.positions || {})) {
            if (!placed[id] || !p || !Number.isFinite(p.x) || !Number.isFinite(p.y)) continue;
            placed[id] = Object.assign({}, placed[id], {x: p.x, y: p.y, free: true, auto: {x: placed[id].x, y: placed[id].y}});
        }
        return placed;
    }

    /** Spec 419b: a box that carries the team header (a Team Leader box, or a box of the team level with no team yet). */
    const hasHeader = (org, id) => !!org && (metaOf(org, id).level === org.team_level || leadOf(org, id) !== null);

    /**
     * Spec 419b: the chart's places as the page draws them: the header boxes taller, a team's second Team Leader beside
     * its first, the team areas' room, the folded branches left out, and the saved places (`org.layout`).
     */
    function chartPlaces(org, boxes, collapsed) {
        const sizes = {}, partners = {};
        // Spec 435: a Team box is one card of its own size; its slot boxes are drawn inside it, so they get no place.
        const shown = boxes.filter((box) => slotOf(org, box.id) === null);
        for (const box of shown) {
            if (isTeamCard(org, box.id)) sizes[box.id] = {w: CARD_W, h: CARD_H};
            else if (hasHeader(org, box.id)) sizes[box.id] = {w: NODE_W, h: NODE_H + HEAD_H};
        }
        const list = teamList(org, boxes).filter((team) => !isTeamCard(org, team.box_id));
        for (const team of list) if (team.leaders.length > 1) partners[team.box_id] = team.leaders.slice(1);
        return layoutChart(shown, sizes, {collapsed: collapsed || [], partners, teams: list.map((team) => team.box_id),
            positions: (org && org.layout) || {}});
    }

    /** Spec 419b: a bus line: down from the parent's "+" (sx, sy), across BUS_DROP above the child, down into its top. */
    function busPath(sx, sy, tx, ty) {
        const r = (n) => Math.round(n * 100) / 100;
        if (Math.abs(sx - tx) < 1) return `M${r(sx)},${r(sy)} V${r(ty)}`;
        const mid = ty - BUS_DROP > sy + BUS_DROP / 2 ? ty - BUS_DROP : (sy + ty) / 2;
        return `M${r(sx)},${r(sy)} V${r(mid)} H${r(tx)} V${r(ty)}`;
    }

    /** Every box under `id` (not `id` itself). */
    function descendantsOf(boxes, id) {
        const children = childrenOf(boxes);
        const out = new Set();
        const walk = (at) => {
            for (const child of children.get(at) || []) {
                if (!out.has(child)) { out.add(child); walk(child); }
            }
        };
        walk(id);
        return out;
    }

    /** Whether `id` may go under `parent` (null: the top): a change, and never under itself or a box under it. */
    function canMoveUnder(boxes, id, parent) {
        const box = boxes.find((b) => b.id === id);
        if (!box || box.parent_id === parent || parent === id) return false;
        return parent === null || (boxes.some((b) => b.id === parent) && !descendantsOf(boxes, id).has(parent));
    }

    /** The box under a point (a dragged box's centre), leaving out `skip` (the dragged box itself). */
    function boxAt(point, rects, skip) {
        const hit = rects.find((r) => r.id !== skip && point.x >= r.x && point.x <= r.x + r.w && point.y >= r.y && point.y <= r.y + r.h);
        return hit ? hit.id : null;
    }

    /** Whether the person may change box `id` in `scope` ('all' | 'below' | 'none'; with 'below': strictly under `below`). */
    function inScope(scope, below, boxes, id) {
        if (scope === 'all') return true;
        if (scope === 'none' || below === null) return false;
        return descendantsOf(boxes, below).has(id);
    }

    /** Whether the person may add a box under `parent` (null: the top). A Manager adds under their own box too. */
    function canAddUnder(rights, boxes, parent) {
        if (rights.boxes === 'all') return true;
        if (rights.boxes === 'none' || parent === null) return false;
        return parent === rights.below || inScope('below', rights.below, boxes, parent);
    }

    const metaOf = (org, id) => (org && org.boxes && org.boxes[id]) || {level: null, team: null};
    const levelName = (org, id) => (id && org && (org.levels.find((level) => level.id === id) || {}).name) || null;
    /** A box on the team level: it can hold a team. */
    const isTeamBox = (org, id) => !!org && metaOf(org, id).level === org.team_level;

    /** The levels a box may be given by this person: a Manager gives only levels below the level of their role. */
    function levelChoices(org, rights) {
        if (rights.org !== 'below') return org.levels;
        const own = org.levels.findIndex((level) => level.id === rights.level);
        return own < 0 ? [] : org.levels.slice(own + 1);
    }

    /** The words of a team on its box: "Glow · 3 pages", "Likha · All pages". */
    function teamSummary(team) {
        if (!team) return null;
        const pages = team.pages === 'all' ? 'All pages' : team.pages.length === 1 ? '1 page' : team.pages.length + ' pages';
        return team.name + ' \u00b7 ' + pages;
    }

    /** The team names by their box id (for "in team X" in the picker). */
    function teamNames(org) {
        const names = new Map();
        for (const [id, meta] of Object.entries((org && org.boxes) || {})) if (meta.team) names.set(id, meta.team.name);
        return names;
    }

    /** The site's key of a page name: lower case, trimmed, spaces collapsed (Company::pageKey). */
    const pageKey = (name) => String(name).trim().replace(/\s+/g, ' ').toLowerCase();

    /** The keys of a team's pages as stored (names): the key the page list gives that name, else its own key; none for "all pages". */
    function teamKeys(team, pages) {
        const byName = new Map((pages || []).map((page) => [page.name, page.key]));
        return new Set(team && team.pages !== 'all' ? team.pages.map((name) => byName.get(name) || pageKey(name)) : []);
    }

    /** The picker's pages with who holds each now, from a write's answer (`org.pages`, by name). */
    function withHolders(pages, org) {
        const holder = new Map(((org && org.pages) || []).map((p) => [p.name, p.team_box_id]));
        return pages.map((page) => (holder.has(page.name) ? Object.assign({}, page, {team_box_id: holder.get(page.name)}) : page));
    }

    /** The picker's rows: the pages whose name has the search, by name, each with whether it is picked and who holds it. */
    function pageRows(pages, query, boxId, picked, teams) {
        const q = String(query).trim().toLowerCase();
        return pages
            .filter((page) => q === '' || page.name.toLowerCase().includes(q))
            .slice()
            .sort((a, b) => a.name.localeCompare(b.name))
            .map((page) => ({
                page,
                selected: picked.has(page.key),
                heldBy: page.team_box_id !== null && page.team_box_id !== boxId ? (teams.get(page.team_box_id) || 'another team') : null,
            }));
    }

    /** The picked pages that another team holds now: saving them asks to move them. */
    const heldElsewhere = (pages, picked, boxId) =>
        pages.filter((page) => picked.has(page.key) && page.team_box_id !== null && page.team_box_id !== boxId);

    /** The body of a team change (spec 411: pages by key). */
    const teamBody = (name, all, picked) => ({name: String(name).trim(), pages: all ? 'all' : [...picked].sort()});

    const levelRows = (org) => org.levels.map((level) => ({id: level.id, name: level.name, team: level.id === org.team_level}));

    /** The body of a levels change: highest first; `team` on the one team level; no id on a new level. */
    const levelsBody = (rows) => rows.map((row) => Object.assign(row.id === null ? {} : {id: row.id}, {name: row.name.trim()}, row.team ? {team: true} : {}));

    /** The list with item `index` moved one place up (-1) or down (+1); unchanged at an end. */
    function moveRow(list, index, delta) {
        const to = index + delta;
        if (to < 0 || to >= list.length) return list;
        const next = list.slice();
        [next[index], next[to]] = [next[to], next[index]];
        return next;
    }

    /** The levels used by a box or a role (they can't be removed until those get another level). */
    const usedLevels = (org) => new Set([...Object.values(org.boxes || {}).map((meta) => meta.level), ...Object.values(org.roles || {})].filter((id) => id));

    /** The person in a box: their name, "left" (a person no longer active), or null (vacant). */
    function holderOf(box, people) {
        if (box.user_id === null || box.user_id === undefined) return null;
        const name = people[String(box.user_id)];
        return name === undefined ? {left: true, name: null} : {left: false, name};
    }

    /** A box's label in a list: "Title (Person)", "Title (vacant)". */
    function boxLabel(box, people) {
        const h = holderOf(box, people);
        return box.title + ' (' + (h === null ? 'vacant' : h.left ? 'vacant, left' : h.name) + ')';
    }

    /** The boxes in tree order (each box, then the boxes under it), with their depth. */
    function treeRows(boxes) {
        const byId = new Map(boxes.map((b) => [b.id, b]));
        const children = childrenOf(boxes);
        const out = [];
        const seen = new Set();
        const walk = (id, depth) => {
            for (const child of children.get(id) || []) {
                if (seen.has(child)) continue;
                seen.add(child);
                out.push({box: byId.get(child), depth});
                walk(child, depth + 1);
            }
        };
        walk('', 0);
        return out;
    }

    /** The company's active people in no box, by name (who can fill a vacant box). */
    function unplaced(people, boxes) {
        const placed = new Set(boxes.map((box) => String(box.user_id)));
        return Object.entries(people).filter(([id]) => !placed.has(id)).map(([id, name]) => ({id: Number(id), name}))
            .sort((a, b) => a.name.localeCompare(b.name));
    }

    /** A new key per add, so a double submit adds one box. */
    function newAddKey(random) {
        const bytes = new Uint8Array(16);
        random(bytes);
        return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    // The bot's 104 (lib/org-canvas.ts): the chart opens, and a chosen box is centred, where box text reads.
    /** The smallest text in a box (the level badge, the team line), in px at zoom 1; the page's CSS uses the same. */
    const SMALLEST_BOX_TEXT = 14;
    /** Box text is never under this on screen when the chart opens or a box is chosen. */
    const READABLE_TEXT = 12;
    /** The zoom at which the smallest box text is READABLE_TEXT px on screen. */
    const READABLE_ZOOM = READABLE_TEXT / SMALLEST_BOX_TEXT;
    /** Fit to screen never zooms in past this. */
    const FIT_MAX_ZOOM = 1;
    const FIT_PADDING = 0.15;
    /** Room above the top box when the chart opens zoomed in (the buttons over the canvas). */
    const TOP_ROOM = 72;

    /**
     * Where the chart opens on a canvas of this size: the whole chart fitted, when its box text is still READABLE_TEXT px
     * or more on screen at that zoom; otherwise at READABLE_ZOOM with the top box centred across and near the top.
     * `places` {id: {x, y}} from layoutChart. Answer {x, y, z, fit}.
     */
    function openingView(places, w, h) {
        const all = Object.values(places || {});
        if (all.length === 0 || !(w > 0) || !(h > 0)) return {x: 0, y: 0, z: FIT_MAX_ZOOM, fit: false};

        const left = Math.min(...all.map((p) => p.x)), right = Math.max(...all.map((p) => p.x + (p.w || NODE_W)));
        const top = Math.min(...all.map((p) => p.y)), bottom = Math.max(...all.map((p) => p.y + (p.h || NODE_H)));
        const fit = Math.min(FIT_MAX_ZOOM, (w * (1 - 2 * FIT_PADDING)) / (right - left), (h * (1 - 2 * FIT_PADDING)) / (bottom - top));
        if (fit >= READABLE_ZOOM) return {x: w / 2 - ((left + right) / 2) * fit, y: h / 2 - ((top + bottom) / 2) * fit, z: fit, fit: true};

        // The top box: of the boxes on the first row, the one nearest the middle of the chart.
        const middle = (left + right) / 2;
        const first = all.filter((p) => p.y === top)
            .sort((a, b) => Math.abs(a.x + NODE_W / 2 - middle) - Math.abs(b.x + NODE_W / 2 - middle))[0];

        return {x: w / 2 - (first.x + NODE_W / 2) * READABLE_ZOOM, y: TOP_ROOM - first.y * READABLE_ZOOM, z: READABLE_ZOOM, fit: false};
    }

    /** The zoom when a box is chosen and centred: the current one, raised to READABLE_ZOOM if under it. */
    function focusZoom(z) {
        return Math.max(z, READABLE_ZOOM);
    }
    // Spec 413b: the view moves as the bot's (React Flow over d3-zoom): 150 ms, cubic in and out, along d3's zoom path.
    /** How long zoom in, zoom out, Fit to screen and centring a chosen box take, in ms (none with reduced motion). */
    const VIEW_MS = 150;
    /** d3's cubic in-and-out easing (React Flow's default for view moves). */
    function ease(t) {
        return ((t *= 2) <= 1 ? t * t * t : (t -= 2) * t * t + 2) / 2;
    }
    // d3-interpolate's interpolateZoom (van Wijk and Nuij, rho = sqrt 2), on [centre x, centre y, width in view].
    const RHO = Math.SQRT2;
    const cosh = (x) => ((x = Math.exp(x)) + 1 / x) / 2, sinh = (x) => ((x = Math.exp(x)) - 1 / x) / 2, tanh = (x) => ((x = Math.exp(2 * x)) - 1) / (x + 1);
    function zoomPath(p0, p1) {
        const [ux0, uy0, w0] = p0, [ux1, uy1, w1] = p1, dx = ux1 - ux0, dy = uy1 - uy0, d2 = dx * dx + dy * dy;
        if (d2 < 1e-12) {
            const S = Math.log(w1 / w0) / RHO;
            return (t) => [ux0 + t * dx, uy0 + t * dy, w0 * Math.exp(RHO * t * S)];
        }
        const d1 = Math.sqrt(d2), b0 = (w1 * w1 - w0 * w0 + 4 * d2) / (2 * w0 * 2 * d1), b1 = (w1 * w1 - w0 * w0 - 4 * d2) / (2 * w1 * 2 * d1);
        const r0 = Math.log(Math.sqrt(b0 * b0 + 1) - b0), r1 = Math.log(Math.sqrt(b1 * b1 + 1) - b1), S = (r1 - r0) / RHO;
        return (t) => {
            const s = t * S, u = w0 / (2 * d1) * (cosh(r0) * tanh(RHO * s + r0) - sinh(r0));
            return [ux0 + u * dx, uy0 + u * dy, w0 * cosh(r0) / cosh(RHO * s + r0)];
        };
    }
    /**
     * The view {x, y, z} at time t (0..1, not yet eased) of a move from `from` to `to` on a canvas w x h, as d3-zoom
     * moves it: the canvas centre's point and the width in view follow the zoom path.
     */
    function viewAt(from, to, w, h, t) {
        if (t <= 0) return {x: from.x, y: from.y, z: from.z};
        if (t >= 1) return {x: to.x, y: to.y, z: to.z};
        const px = w / 2, py = h / 2, size = Math.max(w, h);
        const at = (v) => [(px - v.x) / v.z, (py - v.y) / v.z, size / v.z];
        const l = zoomPath(at(from), at(to))(ease(t)), z = size / l[2];
        return {x: px - l[0] * z, y: py - l[1] * z, z};
    }
    // ---- Spec 417 (the bot's 107): Make team on a Team Leader box; every box under it is in the team ----

    /** One colour per team on the canvas: the line on the left of its boxes, their tint, and the team name's text. */
    // Spec 419b amendment 1: the same list as the bot, the first one the mockup's teal. A team's colour is its place in the
    // team list (chart order) modulo 8. band: the Team Leader card's header; line: the team's lines and the footer dot;
    // tint and border: the team area; text: the footer and "Add member".
    const TEAM_COLORS = [
        {band: '#0D9488', line: '#14B8A6', tint: '#F0FDFA', border: '#99F6E4', text: '#0F766E'},
        {band: '#4F46E5', line: '#6366F1', tint: '#EEF2FF', border: '#C7D2FE', text: '#4338CA'},
        {band: '#D97706', line: '#F59E0B', tint: '#FFFBEB', border: '#FDE68A', text: '#B45309'},
        {band: '#DB2777', line: '#EC4899', tint: '#FDF2F8', border: '#FBCFE8', text: '#BE185D'},
        {band: '#2563EB', line: '#3B82F6', tint: '#EFF6FF', border: '#BFDBFE', text: '#1D4ED8'},
        {band: '#16A34A', line: '#22C55E', tint: '#F0FDF4', border: '#BBF7D0', text: '#15803D'},
        {band: '#9333EA', line: '#A855F7', tint: '#FAF5FF', border: '#E9D5FF', text: '#7E22CE'},
        {band: '#DC2626', line: '#EF4444', tint: '#FEF2F2', border: '#FECACA', text: '#B91C1C'},
    ];

    /** The default rule when the team has none dated yet (OrgChart::defaultCommission). */
    const DEFAULT_COMMISSION = {from: null, base: 'prof_profit', team: 5, leaders: 2.5, members: 2.5, member_divisor: 6};

    /** The team box (its first box) of a box that holds or joined a team; null for any other box. */
    function leadOf(org, id) {
        const team = metaOf(org, id).team;
        return team ? (team.with || id) : null;
    }

    /** Every team once, in chart order: the server's list, or (a chart answer before 417) one per box with a team. */
    function teamList(org, boxes) {
        if (!org) return [];
        if (Array.isArray(org.teams)) return org.teams;
        const out = [];
        for (const box of boxes) {
            const team = metaOf(org, box.id).team;
            if (team && !team.with) out.push({box_id: box.id, name: team.name, leaders: [box.id], commission: null});
        }
        for (const box of boxes) {
            const team = metaOf(org, box.id).team;
            const entry = team && team.with ? out.find((t) => t.box_id === team.with) : undefined;
            if (entry) entry.leaders.push(box.id);
        }
        return out;
    }

    /** The team a box is in: the first box of the team held by the nearest box at or above it; null for none. */
    function teamOf(org, boxes, id) {
        const parent = new Map(boxes.map((box) => [box.id, box.parent_id]));
        const seen = new Set();
        for (let at = id; at !== null && at !== undefined && !seen.has(at); at = parent.has(at) ? parent.get(at) : null) {
            seen.add(at);
            const lead = leadOf(org, at);
            if (lead !== null) return lead;
        }
        return null;
    }

    /** A team's colour, by its place in the team list. */
    function teamColor(org, boxes, lead) {
        const index = lead === null ? -1 : teamList(org, boxes).findIndex((team) => team.box_id === lead);
        return index < 0 ? null : TEAM_COLORS[index % TEAM_COLORS.length];
    }

    /** A Team Leader box: the server's list; from an answer before 417, a box on the team level. */
    function isLeaderBox(org, id) {
        if (!org) return false;
        return Array.isArray(org.leader_boxes) ? org.leader_boxes.includes(id) : metaOf(org, id).level === org.team_level;
    }

    /**
     * Whether a box can make or join a team. Spec 419b: only a box of the team level (a box with no level, even one whose
     * person's role is on the team level, is not offered it), in no team and with no team below it (teams don't nest).
     */
    function canMakeTeam(org, boxes, id, roles) {
        // Spec 419b-2 B1: a box with no level of its own goes by its person's role's level (as the co-leader rule).
        if (!org || !onTeamLevel(org, boxes, id, roles)) return false;
        return teamOf(org, boxes, id) === null && ![...descendantsOf(boxes, id)].some((below) => leadOf(org, below) !== null);
    }

    /** The teams a box can join: none of their Team Leader boxes above or below it. Labelled "Glow (Team Leader A, Team Leader B)". */
    function joinChoices(org, boxes, id) {
        const below = descendantsOf(boxes, id);
        const above = new Set();
        const parent = new Map(boxes.map((box) => [box.id, box.parent_id]));
        for (let at = parent.has(id) ? parent.get(id) : null; at !== null && at !== undefined && !above.has(at); at = parent.has(at) ? parent.get(at) : null) above.add(at);
        const title = (box) => (boxes.find((b) => b.id === box) || {title: 'a box'}).title;
        // Spec 435: a Team box takes its leaders in its slots, never a joined box.
        return teamList(org, boxes)
            .filter((team) => !isTeamCard(org, team.box_id))
            .filter((team) => !team.leaders.includes(id) && team.leaders.every((leader) => !below.has(leader) && !above.has(leader)))
            .map((team) => ({box_id: team.box_id, label: team.name + ' (' + team.leaders.map(title).join(', ') + ')'}));
    }

    /** Every box in a team: its Team Leader boxes and every box under them. */
    function teamMembers(org, boxes, lead) {
        const out = new Set();
        for (const box of boxes) if (teamOf(org, boxes, box.id) === lead) out.add(box.id);
        return out;
    }

    const percent = (n) => Number.parseFloat(n.toFixed(4)) + '%';
    const DATE = new Intl.DateTimeFormat('en-US', {month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC'});

    /**
     * The commission rule in words (read-only; it is off): the team's share of Prof.Profit, the Team Leaders' share split
     * between the Team Leader boxes, each member's share over the fixed divisor, and from when. The latest dated rule.
     */
    function commissionLines(rules, leaders) {
        const rule = rules && rules.length > 0 ? rules[rules.length - 1] : DEFAULT_COMMISSION;
        const count = Math.max(1, leaders);
        return [
            'Team: ' + percent(rule.team) + " of Prof.Profit of the team's pages",
            count === 1 ? 'Marketing OIC: ' + percent(rule.leaders)
                : 'Marketing OICs: ' + percent(rule.leaders) + ', split between ' + count + ' OICs (' + percent(rule.leaders / count) + ' each)',
            'Each marketing staff: ' + percent(rule.members) + ' ÷ ' + rule.member_divisor + ' = ' + percent(rule.members / rule.member_divisor) + ', whatever the number of staff',
            rule.from === null ? 'Dated when the team is saved' : 'From ' + DATE.format(new Date(rule.from + 'T00:00:00Z')),
        ];
    }

    // ---- Spec 419 (the bot's 108): the org chart made easy. Members are the boxes under the Team Leader's box. ----

    /** A team has up to this many boxes under its Team Leader box (its marketing staff); the server refuses a 7th. */
    const MAX_STAFF = 6;
    /** Page names shown on a Team Leader box before "+N more". */
    const BOX_PAGES = 3;

    /** The pages line on a Team Leader box: up to 3 page names then "+N more"; "All pages"; "No pages yet". */
    function teamPagesLine(team) {
        if (!team) return null;
        if (team.pages === 'all') return 'All pages';
        if (team.pages.length === 0) return 'No pages yet';
        const more = team.pages.length - BOX_PAGES;
        return team.pages.slice(0, BOX_PAGES).join(', ') + (more > 0 ? ' +' + more + ' more' : '');
    }

    /** A box drawn "Not connected": the server's list (no box above it, not the real top). */
    const isUnconnected = (org, id) => !!(org && Array.isArray(org.unconnected) && org.unconnected.includes(id));

    /** The boxes directly under a box. */
    const childrenIds = (boxes, id) => boxes.filter((box) => box.parent_id === id).map((box) => box.id);

    /** "Under": "Not connected" ('') and every box that is not this box or below it, as "title (person)". */
    function underChoices(boxes, id, people) {
        const below = descendantsOf(boxes, id);
        return [{id: '', label: 'Not connected'}].concat(treeRows(boxes)
            .filter((row) => row.box.id !== id && !below.has(row.box.id))
            .map((row) => {
                const h = holderOf(row.box, people);
                return {id: row.box.id, label: h !== null && !h.left ? row.box.title + ' (' + h.name + ')' : row.box.title};
            }));
    }

    /**
     * "Person": the current person, the people in no box, then the people in other boxes as "<Name> (in <box title>)".
     * `people` {id: name} (the company's active people); `may(box)` whether this person may take someone out of that box.
     * Answer {current: '' | id, choices: [{value, label, name, from: {id, title} | null}]}.
     */
    function personChoices(boxes, id, people, may) {
        const here = boxes.find((box) => box.id === id);
        const current = here && here.user_id !== null && here.user_id !== undefined ? String(here.user_id) : '';
        const choices = [];
        if (current !== '') {
            const h = holderOf(here, people);
            const name = h.left ? 'Left the company' : h.name;
            choices.push({value: current, label: name, name, from: null});
        }
        const seen = new Set(choices.map((c) => c.value));
        for (const person of unplaced(people, boxes)) {
            if (seen.has(String(person.id))) continue;
            seen.add(String(person.id));
            choices.push({value: String(person.id), label: person.name, name: person.name, from: null});
        }
        const placed = [];
        for (const box of boxes) {
            if (box.id === id || box.user_id === null || box.user_id === undefined || seen.has(String(box.user_id))) continue;
            const name = people[String(box.user_id)];
            if (name === undefined || (may && !may(box))) continue; // someone who left, or a box this person can't change
            seen.add(String(box.user_id));
            placed.push({value: String(box.user_id), label: name + ' (in ' + box.title + ')', name, from: {id: box.id, title: box.title}});
        }
        placed.sort((a, b) => a.name.localeCompare(b.name));
        return {current, choices: choices.concat(placed)};
    }

    /** The hint under "Person" when someone from another box is picked; null otherwise. */
    function personMoveHint(choices, value) {
        const picked = choices.find((c) => c.value === value);
        return picked && picked.from ? picked.name + ' moves here; ' + picked.from.title + ' becomes vacant.' : null;
    }

    /** The fields of the box panel's one form, as the box is now ('' : not connected, no level, vacant). */
    const boxForm = (box, level, person) => ({title: box.title, parent: box.parent_id || '', level: level || '', person});

    /** The one Save's body: only the fields that differ from the box (the title compared trimmed). Empty: no Save button. */
    function saveBody(form, now, withLevel) {
        const body = {};
        if (form.title.trim() !== now.title.trim()) body.title = form.title.trim();
        if (form.parent !== now.parent) body.parent_id = form.parent === '' ? null : form.parent;
        if (withLevel !== false && form.level !== now.level) body.level = form.level === '' ? null : form.level;
        if (form.person !== now.person) body.user_id = form.person === '' ? null : Number(form.person);
        return body;
    }

    /** The team a box holds as one of its Team Leader boxes (its own or joined), or null. */
    function heldTeam(org, boxes, id) {
        const lead = leadOf(org, id);
        return lead === null ? null : (teamList(org, boxes).find((team) => team.box_id === lead) || null);
    }

    /**
     * "Remove the box?": its question (spec 419b contract). A person in it goes back to People not on the chart; the boxes
     * directly under it move up to its boss (or become not connected); a team it holds alone is removed (its pages
     * unassigned), a team with a second Team Leader stays with that one. `people` {id: name}.
     */
    function removeQuestion(org, boxes, id, people) {
        if (isTeamCard(org, id)) return cardRemoveQuestion(org, boxes, id, people);
        const box = boxes.find((b) => b.id === id);
        const h = box ? holderOf(box, people || {}) : null;
        const boss = box && box.parent_id ? boxes.find((b) => b.id === box.parent_id) : undefined;
        const person = h !== null && !h.left ? h.name + ' goes back to People not on the chart' : null;
        const under = childrenIds(boxes, id).length === 0 ? null
            : boss ? 'the boxes under it move up to ' + boss.title : 'the boxes under it become not connected';
        const first = person && under ? person + '; ' + under + '.' : person ? person + '.' : under ? under[0].toUpperCase() + under.slice(1) + '.' : '';
        const lines = first ? [first] : [];
        // Spec 419b-2 B7: with "Page access follows the org chart" on, the person loses what the box gave.
        if (person && org && org.page_access_by_chart === true) lines.push(h.name + ' loses the pages this box gave.');
        const team = heldTeam(org, boxes, id);
        if (team) {
            lines.push(team.leaders.some((leader) => leader !== id && boxes.some((b) => b.id === leader))
                ? 'The team ' + team.name + ' stays with the other Team Leader.'
                : 'The team ' + team.name + ' is removed and its pages become unassigned.');
        }
        return {title: 'Remove the box?', text: lines.join(' ')};
    }

    /** "Delete line": its question, for the line above `lower` (from `upper`). */
    const deleteLineQuestion = (upper, lower) => ({
        title: 'Delete the line above ' + lower + '?',
        text: lower + ' is no longer under ' + upper + '. It stays on the chart, not connected, and sees no pages until it is connected again.',
    });

    /** The Team Leader shown on the team form: the leader box's person, else its title. */
    const leaderLabel = (box, person) => person || box.title;

    /** "Members: <n> boxes under this box": every box under the team's Team Leader boxes. */
    function memberCount(org, boxes, lead) {
        const entry = teamList(org, boxes).find((team) => team.box_id === lead);
        const leaders = entry ? entry.leaders : [lead];
        const out = new Set();
        for (const leader of leaders) for (const below of descendantsOf(boxes, leader)) if (!leaders.includes(below)) out.add(below);
        return out.size;
    }

    /** The roles panel's rows: every role of `roles_see_all`, then any role of the role map it does not list. */
    function roleNames(org) {
        const rows = Array.isArray(org.roles_see_all) ? org.roles_see_all.map((row) => row.role) : [];
        return [...new Set(rows.concat(Object.keys(org.roles || {})))];
    }

    /** The changed "Sees all pages" of the roles panel (only those that differ; the fixed roles never). */
    function seeAllChanges(rows, ticked) {
        const out = {};
        for (const row of rows || []) {
            if (!row.fixed && ticked[row.role] !== undefined && ticked[row.role] !== row.sees_all) out[row.role] = ticked[row.role];
        }
        return out;
    }

    /** The History filter, in the contract's order: label and the `kind` sent ('' : every kind). */
    const HISTORY_KINDS = [
        {kind: '', label: 'All changes'},
        {kind: 'chart', label: 'Chart'},
        {kind: 'role', label: 'Roles'},
        {kind: 'switch', label: 'Page access'},
        {kind: 'role_access', label: 'Sees all pages'},
    ];

    /** The History's address for a filter. */
    const historyUrl = (kind) => '/org-chart/history' + (kind ? '?kind=' + encodeURIComponent(kind) : '');

    /** "<before> -> <after>", a missing side left out; null when both are missing. */
    function historyChange(row) {
        const sides = [row.before, row.after].filter((side) => side !== null && side !== undefined && side !== '');
        if (sides.length === 0) return null;
        return sides.length === 2 ? row.before + ' -> ' + row.after : sides[0];
    }

    /** A history row's time, as the bot's: "Dec 17, 2026, 9:40 AM" (in `timeZone`, else the browser's). */
    function historyTime(iso, timeZone) {
        const options = {day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit'};
        let text;
        try {
            text = new Intl.DateTimeFormat('en', Object.assign({}, options, timeZone ? {timeZone} : {})).format(new Date(iso));
        } catch (e) {
            text = new Intl.DateTimeFormat('en', options).format(new Date(iso));
        }
        return text.replace(/[\u202f\u00a0]/g, ' '); // newer browsers put a narrow space before AM/PM
    }

    /** Where a line's "Delete line" bar sits: the middle of the line (as the bot's smooth-step label). */
    const lineMiddle = (sx, sy, tx, ty, stacked) => (stacked ? {x: (sx + tx) / 2, y: ty} : {x: (sx + tx) / 2, y: (sy + ty) / 2});

    /** What a move does to the box's team, for the move's question; null when its team stays the same. */
    function moveTeamNote(org, boxes, id, parent) {
        if (leadOf(org, id) !== null) return null; // a Team Leader box takes its team with it
        const name = (lead) => (teamList(org, boxes).find((team) => team.box_id === lead) || {name: ''}).name;
        const before = teamOf(org, boxes, id), after = teamOf(org, boxes, parent);
        if (before === after) return null;
        if (before === null) return 'It joins the team "' + name(after) + '".';
        return after === null ? 'It leaves the team "' + name(before) + '".' : 'It moves from the team "' + name(before) + '" to the team "' + name(after) + '".';
    }

    // ---- Spec 419b (the bot's 108b): the networking look, free placement, the people panel ----

    /** "Team 1 · 4 of 6 staff": a team area's footer. */
    /** Spec 419b amendment 1: the room above the leader cards when a team area holds its 2 leaders (the bot's LEADERS_TOP). */
    const LEADERS_TOP = 16;

    const teamLabel = (name, count) => name + ' · ' + count + ' of ' + MAX_STAFF + ' staff';

    /**
     * The tinted area of each team shown: around its members (the boxes under its Team Leader boxes) with room for the
     * footer; under the leader when it has no staff yet; none while its leader or its members are folded away.
     * Answer [{lead, name, count, full, label, color, x, y, w, h}].
     */
    function teamAreas(org, boxes, places) {
        const out = [];
        for (const team of teamList(org, boxes)) {
            if (isTeamCard(org, team.box_id)) continue; // spec 435: a Team box is its own card, with no area around
            const leaders = team.leaders.filter((id) => places[id]);
            if (leaders.length === 0) continue;
            const members = new Set();
            for (const leader of team.leaders) for (const below of descendantsOf(boxes, leader)) if (!team.leaders.includes(below)) members.add(below);
            const shown = [...members].filter((id) => places[id]);
            if (members.size > 0 && shown.length === 0) continue;
            // Spec 419b amendment 1 (as the bot): a team with 2 leaders shown has both leader cards at the top of its area.
            const heads = leaders.map((id) => places[id]), multi = heads.length > 1, cards = shown.map((id) => places[id]);
            let x0, y0, x1, y1;
            if (cards.length > 0 || multi) {
                const span = [...cards, ...(multi ? heads : [])];
                x0 = Math.min(...span.map((p) => p.x)) - TEAM_PAD;
                x1 = Math.max(...span.map((p) => p.x + p.w)) + TEAM_PAD;
                y0 = multi ? Math.min(...heads.map((p) => p.y)) - LEADERS_TOP : Math.min(...cards.map((p) => p.y)) - TEAM_PAD_TOP;
                y1 = Math.max(...(cards.length > 0 ? cards : heads).map((p) => p.y + p.h)) + TEAM_FOOT;
            } else {
                const ls = leaders.map((id) => places[id]);
                const mid = (Math.min(...ls.map((p) => p.x)) + Math.max(...ls.map((p) => p.x + p.w))) / 2;
                x0 = mid - EMPTY_TEAM_W / 2;
                x1 = mid + EMPTY_TEAM_W / 2;
                y0 = Math.max(...ls.map((p) => p.y + p.h)) + GAP_Y + TEAM_GAP - TEAM_PAD_TOP;
                y1 = y0 + TEAM_FOOT + 8;
            }
            out.push({lead: team.box_id, name: team.name, count: members.size, full: members.size >= MAX_STAFF, label: teamLabel(team.name, members.size),
                color: teamColor(org, boxes, team.box_id), x: x0, y: y0, w: x1 - x0, h: y1 - y0});
        }
        return out;
    }

    /** "<N> under": every box below a box. */
    const underCount = (boxes, id) => descendantsOf(boxes, id).size;

    /** The level badge "L<n>" (its place in the company's list, from the top), or null. */
    function levelBadge(org, id) {
        const level = metaOf(org, id).level;
        const i = org && level ? org.levels.findIndex((l) => l.id === level) : -1;
        return i < 0 ? null : 'L' + (i + 1);
    }

    /** A person's initials for the round avatar: the first letters of the first and the last word. */
    function initials(name) {
        const words = String(name || '').trim().split(/\s+/).filter(Boolean);
        if (words.length === 0) return '?';
        const first = words[0][0], last = words.length > 1 ? words[words.length - 1][0] : '';
        return (first + last).toUpperCase();
    }

    /** The avatar colours (white initials read on each). */
    const AVATAR_COLORS = ['#4F46E5', '#2563EB', '#DB2777', '#D97706', '#9333EA', '#0891B2', '#16A34A', '#DC2626', '#7C3AED', '#CA8A04', '#0D9488', '#1D4ED8'];

    /** A person's avatar colour, always the same for the same person (by their id). */
    function avatarColor(key) {
        const s = String(key);
        const n = /^\d+$/.test(s) ? Number(s) : [...s].reduce((a, c) => (a * 31 + c.charCodeAt(0)) >>> 0, 7);
        return AVATAR_COLORS[n % AVATAR_COLORS.length];
    }

    const zoomLabel = (z) => Math.round(z * 100) + '%';

    /** The body of a dragged box's new place: whole canvas units within MAX_POSITION. */
    function positionBody(id, x, y) {
        const c = (n) => Math.max(-MAX_POSITION, Math.min(MAX_POSITION, Math.round(n)));
        return {positions: {[id]: {x: c(x), y: c(y)}}};
    }

    /** "Tidy up": its question. */
    const TIDY_QUESTION = {title: 'Tidy up?', text: 'Every box goes back to the automatic layout.'};

    /** Where the folded branches are remembered, per person. */
    const collapsedKey = (userId) => 'org-chart-collapsed:' + userId;

    /** The folded boxes as remembered: only boxes still in the chart. */
    function readCollapsed(json, boxes) {
        let list;
        try { list = JSON.parse(json); } catch (e) { return []; }
        const ids = new Set(boxes.map((box) => box.id));
        return Array.isArray(list) ? list.filter((id) => typeof id === 'string' && ids.has(id)) : [];
    }

    /** What a box or a person is called on a drop: the person in it, else its title. */
    function dropName(box, people) {
        const h = holderOf(box, people || {});
        return h !== null && !h.left ? h.name : box.title;
    }

    /** "Drop to add to Team 1 (member 5 of 6)", or the team is full. */
    function joinLabel(org, boxes, target) {
        const lead = leadOf(org, target);
        const team = teamList(org, boxes).find((t) => t.box_id === lead) || {name: ''};
        const n = memberCount(org, boxes, lead);
        return n >= MAX_STAFF ? team.name + ' has ' + MAX_STAFF + ' of ' + MAX_STAFF + ' staff' : 'Drop to add to ' + team.name + ' (member ' + (n + 1) + ' of ' + MAX_STAFF + ')';
    }

    /**
     * Spec 419b amendment 1: a box on the team level: its own level, else its person's role's (`roles`: person id => role;
     * the org's role map gives the level).
     */
    function onTeamLevel(org, boxes, id, roles) {
        if (!org) return false;
        const level = metaOf(org, id).level;
        if (level) return level === org.team_level;
        const box = boxes.find((b) => b.id === id);
        const role = box && box.user_id !== null && box.user_id !== undefined ? (roles || {})[String(box.user_id)] : undefined;
        return role !== undefined && role !== null && (org.roles || {})[role] === org.team_level;
    }

    /**
     * What dropping box `dragged` on box `target` does (both screens, the server decides the same): on a Team Leader box of
     * a team, a box on the team level joins it as co-leader (refused at 2 leaders), any other box becomes a member (refused
     * at 6); on any other box it goes under it. Answer {action: 'coleader' | 'member' | 'under' | null (no drop), label}.
     */
    function boxDrop(org, boxes, target, people, dragged, roles, canTeam) {
        const nothing = {action: null, label: 'Drop on a box to put it under it'};
        if (target === null || target === undefined) return nothing;
        const box = boxes.find((b) => b.id === target);
        if (!box) return nothing;
        // Spec 435: nothing is dropped into a Team box (its people go in through its slots).
        if (isTeamCard(org, target) || slotOf(org, target) !== null) return {action: null, label: IN_SLOTS};
        const lead = org ? leadOf(org, target) : null;
        if (lead === null) return {action: 'under', label: 'Drop to put under ' + dropName(box, people)};
        const team = teamList(org, boxes).find((t) => t.box_id === lead) || {name: '', leaders: [lead]};
        const moving = dragged === null || dragged === undefined ? null : boxes.find((b) => b.id === dragged);
        if (moving && onTeamLevel(org, boxes, moving.id, roles) && !team.leaders.includes(moving.id)) {
            // Spec 419b-2 B2: no co-leader drop for someone who may not change these teams (the server's refusal).
            if (canTeam === false) return {action: null, label: TEAM_RIGHTS};
            if (team.leaders.length >= MAX_LEADERS) return {action: null, label: leadersFull(team.name)};
            return {action: 'coleader', label: 'Drop to make ' + firstName(moving, people) + ' a co-leader of ' + team.name};
        }
        const members = new Set();
        for (const leader of team.leaders) for (const below of descendantsOf(boxes, leader)) if (!team.leaders.includes(below)) members.add(below);
        if (moving) { members.add(moving.id); for (const below of descendantsOf(boxes, moving.id)) members.add(below); } else members.add(null);
        const n = members.size;
        if (n > MAX_STAFF) return {action: null, label: team.name + ' has ' + MAX_STAFF + ' of ' + MAX_STAFF + ' staff'};
        return {action: 'member', label: 'Drop to add as a member of ' + team.name + ' (' + n + ' of ' + MAX_STAFF + ')'};
    }

    /** The words under a box being dragged: over a Team Leader box, over another box, or over nothing. */
    const boxDropLabel = (org, boxes, target, people, dragged, roles) => boxDrop(org, boxes, target, people, dragged, roles).label;

    const MAX_LEADERS = 2;
    /** Spec 419b-2 B2: the server's refusal of a team change by someone without team rights (OrgChartStore::TEAM_RIGHTS). */
    const TEAM_RIGHTS = "Only the CEO, Owner or the branch's editor can change teams.";
    /** The server's refusal of a third leader (OrgChart::leadersFull). */
    const leadersFull = (name) => name + ' already has ' + MAX_LEADERS + ' leaders.';
    /** The first name of the box's person, else the box's title. */
    function firstName(box, people) {
        const h = holderOf(box, people || {});
        return h !== null && !h.left ? String(h.name).trim().split(/\s+/)[0] : box.title;
    }

    /** The question before a drop on a Team Leader box makes the dragged box a co-leader. */
    function coLeaderQuestion(org, boxes, id, target, people) {
        const lead = leadOf(org, target), box = boxes.find((b) => b.id === id);
        const team = teamList(org, boxes).find((t) => t.box_id === lead) || {name: ''};
        const first = boxes.find((b) => b.id === lead);
        return {title: 'Make ' + (box ? firstName(box, people) : 'this box') + ' a co-leader of ' + team.name + '?',
            text: 'It joins ' + team.name + ' beside ' + (first ? dropName(first, people) : 'its leader') + ': the same team and pages. Its line goes to the same box as theirs.'};
    }

    /** Spec 419b amendment 1: the pointer is on the end of a box's line (just above its top dot): dragging there moves the box. */
    function onLineEnd(point, place, w) {
        return !!place && Math.abs(point.x - (place.x + w / 2)) <= 14 && point.y >= place.y - BUS_DROP && point.y <= place.y + 6;
    }

    /** "Delete line" keeping the box where it is drawn: its top-left, as PUT layout rounds and clamps it. */
    function unlinkBody(id, place) {
        return Object.assign({save: true, parent_id: null}, place ? {position: positionBody(id, place.x, place.y).positions[id]} : {});
    }

    /**
     * A person from "People not on the chart" dropped on a box: a vacant box (or one whose person left) is filled; on a
     * Team Leader box a new member box is added with them; on any other box nothing. Answer {action, label}.
     */
    function personDrop(org, boxes, target, people) {
        const box = boxes.find((b) => b.id === target);
        const none = {action: null, label: 'Drop on a vacant box or a Team Leader'};
        if (!box) return none;
        // Spec 435: on a Team box, a new member slot with them (refused at 6 members).
        if (isTeamCard(org, target)) {
            const card = cardView(org, boxes, target, people);
            return card.membersFull ? {action: null, label: membersFull(card.name)}
                : {action: 'slot', role: 'member', label: 'Drop to add as a member of ' + card.name + ' (' + (card.memberCount + 1) + ' of ' + MAX_MEMBERS + ')'};
        }
        const h = holderOf(box, people || {});
        if (h === null || h.left) return {action: 'fill', label: 'Drop to put in ' + box.title};
        if (org && leadOf(org, target) !== null) return {action: 'add', label: joinLabel(org, boxes, target)};
        return none;
    }

    /** "People not on the chart": the people in no box whose name has the search, by name, with their avatar. */
    function peopleRows(list, boxes, query) {
        const placed = new Set(boxes.map((box) => String(box.user_id)));
        const q = String(query || '').trim().toLowerCase();
        return (list || []).filter((p) => !placed.has(String(p.id)) && (q === '' || p.name.toLowerCase().includes(q)))
            .slice().sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id)
            .map((p) => ({id: p.id, name: p.name, role: p.role === undefined ? null : p.role, initials: initials(p.name), color: avatarColor(p.id)}));
    }

    // ---- Spec 435: the Team box, one box with slots for 2 Team Leaders and 6 members ----
    // Stored as the server keeps it: the Team box holds the team (`kind: "team"`, no person); each filled slot is a box
    // under it (`slot: "leader" | "member"`, `team_box`). A box hanging under a Team box is drawn below it as before.

    /** The card: 2 columns of slots, a header, "Team Leaders · n of 2" and one row, "Members · n of 6" and 3 rows. */
    const SLOT_W = 210;
    const SLOT_H = 44;
    const SLOT_GAP = 12;
    const SLOT_ROW_GAP = 8;
    const CARD_PAD = 12;
    const CARD_HEAD = 34;
    const SLOT_LABEL = 18;
    const CARD_W = CARD_PAD * 2 + SLOT_W * 2 + SLOT_GAP;
    const CARD_H = CARD_HEAD + CARD_PAD + (SLOT_LABEL + 6 + SLOT_H) + CARD_PAD + (SLOT_LABEL + 6 + SLOT_H * 3 + SLOT_ROW_GAP * 2) + CARD_PAD;
    const MAX_MEMBERS = 6;
    /** The server's refusals (OrgChart::IN_SLOTS, OrgChart::membersFull). */
    const IN_SLOTS = 'Add people to a Team box in its slots.';
    const membersFull = (name) => name + ' already has ' + MAX_MEMBERS + ' members.';
    const TEAM_NESTED = "A team can't be inside another team.";

    /** A Team box. */
    const isTeamCard = (org, id) => metaOf(org, id).kind === 'team';
    /** A slot box: {team: its Team box, role: 'leader' | 'member'}; null for any other box. */
    function slotOf(org, id) {
        const meta = metaOf(org, id);
        return meta.slot ? {team: meta.team_box, role: meta.slot} : null;
    }
    /** A Team box's slot boxes by role, in chart order. */
    function cardSlots(org, boxes, card) {
        const out = {leaders: [], members: []};
        for (const box of boxes) {
            const s = slotOf(org, box.id);
            if (s && box.parent_id === card) out[s.role === 'leader' ? 'leaders' : 'members'].push(box.id);
        }
        return out;
    }

    /**
     * What the card shows (the bot draws the same): its header (team name, pages chip "1 page" and the pages line), the
     * labels "Team Leaders · n of 2" and "Members · n of 6", and 2 + 6 slots: {role, index, box_id (null: an empty slot),
     * user_id, name, left, initials, color, label ("+ Add leader" / "+ Add member" when empty), sub (a filled slot's
     * second line: the slot box's title, else the person's role from `roles` {person id: role}; null when empty)}. Full: no new slot of
     * that role (the boxes left under the Team box count as members, as the server counts them).
     */
    function cardView(org, boxes, card, people, roles) {
        const team = metaOf(org, card).team;
        const s = cardSlots(org, boxes, card);
        const seat = (role, index, id) => {
            const box = id ? boxes.find((b) => b.id === id) : null;
            const h = box ? holderOf(box, people || {}) : null;
            const name = h && !h.left ? h.name : null;
            // The second line under the name, as on a Person box: the slot box's title, else the person's role.
            const role2 = name === null ? null : String(box.title || '').trim() || (roles || {})[String(box.user_id)] || null;
            return {role, index, box_id: id || null, user_id: box ? box.user_id : null, name, left: !!(h && h.left), initials: name ? initials(name) : null,
                color: name ? avatarColor(box.user_id) : null, label: name !== null ? name : h && h.left ? 'Left the company' : role === 'leader' ? '+ Add leader' : '+ Add member',
                sub: role2};
        };
        const hanging = [...descendantsOf(boxes, card)].filter((id) => !s.leaders.includes(id)).length;
        const name = team ? team.name : '';
        return {box_id: card, name, pages: teamPagesLine(team), pagesShort: !team ? null : team.pages === 'all' ? 'All pages' : team.pages.length === 1 ? '1 page' : team.pages.length + ' pages',
            color: teamColor(org, boxes, card), leaders: [0, 1].map((i) => seat('leader', i, s.leaders[i])), members: [0, 1, 2, 3, 4, 5].map((i) => seat('member', i, s.members[i])),
            leaderCount: s.leaders.length, memberCount: s.members.length,
            leadersLabel: 'Team Leaders · ' + s.leaders.length + ' of ' + MAX_LEADERS, membersLabel: 'Members · ' + s.members.length + ' of ' + MAX_MEMBERS,
            leadersFull: s.leaders.length >= MAX_LEADERS, membersFull: hanging >= MAX_MEMBERS};
    }

    /** The boxes left hanging under a Team box (not its slots): drawn below the card with a line from it. */
    const cardChildren = (org, boxes, card) => childrenIds(boxes, card).filter((id) => slotOf(org, id) === null);

    /** "Add a box" asks for its kind: Person (as before) or Team, greyed with why when a Team box can't go there. */
    function addKinds(org, boxes, rights, parent) {
        let why = null;
        if (!org) why = 'Teams need the levels of the chart.';
        else if (!(rights.org === 'all' || (rights.org === 'below' && parent !== null && (parent === rights.below || inScope(rights.org, rights.below, boxes, parent))))) why = TEAM_RIGHTS;
        else if (parent !== null && teamOf(org, boxes, parent) !== null) why = TEAM_NESTED;
        return [{kind: 'person', label: 'Person', disabled: false, why: null}, {kind: 'team', label: 'Team', disabled: why !== null, why}];
    }

    /** A new Team box's name: "Team <n>", n one more than the teams there are (or the next name no team has), as the server. */
    function defaultTeamName(org, boxes) {
        const names = new Set(teamList(org, boxes).map((team) => String(team.name).toLowerCase()));
        let n = names.size + 1;
        while (names.has('team ' + n)) n++;
        return 'Team ' + n;
    }

    /** The body of "Add a box" as a Team box: kind team, its title and its team (no pages yet: as Make team). */
    const teamBoxBody = (name, parent, key) => ({kind: 'team', title: name.trim(), parent_id: parent, add_key: key, team: {name: name.trim(), pages: []}});

    /** A slot's "Person": who sits there now, then the people in no box (someone in a box is taken out of it first). */
    function slotChoices(boxes, slotBox, people) {
        const here = slotBox ? boxes.find((b) => b.id === slotBox) : null;
        const out = [];
        if (here && here.user_id !== null && here.user_id !== undefined) {
            const h = holderOf(here, people);
            out.push({value: String(here.user_id), label: h.left ? 'Left the company' : h.name});
        }
        for (const person of unplaced(people, boxes)) out.push({value: String(person.id), label: person.name});
        return out;
    }

    /** A slot's write: PATCH on the Team box with {slot: {role, box_id, user_id}} (user_id null: Remove from team). */
    const slotBody = (role, slotBox, userId) => ({slot: {role, box_id: slotBox || null, user_id: userId === null || userId === '' ? null : Number(userId)}});

    /** "Remove from team?": its question. */
    function slotRemoveQuestion(org, boxes, card, slotBox, people) {
        const box = boxes.find((b) => b.id === slotBox), name = box ? dropName(box, people) : 'This person';
        const team = metaOf(org, card).team;
        return {title: 'Remove ' + name + ' from ' + (team ? team.name : 'the team') + '?', text: name + ' goes back to People not on the chart. The slot is empty again.'};
    }

    /** "Remove the box?" on a Team box: its people back in People not on the chart, the boxes under it up, its team gone. */
    function cardRemoveQuestion(org, boxes, card, people) {
        const s = cardSlots(org, boxes, card);
        const names = [...s.leaders, ...s.members].map((id) => holderOf(boxes.find((b) => b.id === id), people || {})).filter((h) => h && !h.left).map((h) => h.name);
        const box = boxes.find((b) => b.id === card), boss = box && box.parent_id ? boxes.find((b) => b.id === box.parent_id) : undefined;
        const lines = [];
        if (names.length > 0) lines.push(names.join(', ') + (names.length === 1 ? ' goes' : ' go') + ' back to People not on the chart.');
        if (cardChildren(org, boxes, card).length > 0) lines.push(boss ? 'The boxes under it move up to ' + boss.title + '.' : 'The boxes under it become not connected.');
        const team = metaOf(org, card).team;
        lines.push('The team ' + (team ? team.name : '') + ' is removed and its pages become unassigned.');
        return {title: 'Remove the box?', text: lines.join(' ')};
    }

    /** The server's refusals of a Team Leader (OrgChartStore::LEADER_MEMBERS_ONLY, LEADER_AVAILABLE_ONLY). */
    const LEADER_MEMBERS_ONLY = 'A Team Leader can only add or remove members.';
    const LEADER_AVAILABLE_ONLY = 'A Team Leader can only add people who are not on the chart yet.';

    /** The Team box this person leads (they sit in one of its leader slots), or null. */
    function ledCard(org, boxes, me) {
        const mine = boxes.find((b) => b.user_id !== null && b.user_id !== undefined && Number(b.user_id) === Number(me));
        const s = mine ? slotOf(org, mine.id) : null;
        return s !== null && s.role === 'leader' ? s.team : null;
    }

    /**
     * What one slot's panel offers: {pick (choose a person and add or save), remove (Remove from team), choices, hint}.
     * With the rights of a team change (`organize`) everything. The owner's rule for a Team Leader of this Team box
     * without them: fill an empty member slot with someone not on the chart (the picker lists only them), or remove a
     * member; a leader slot, and a filled member slot's person, read only (remove, then add someone else). Else read only.
     */
    function slotRights(org, boxes, card, role, slotBox, me, organize, people) {
        if (organize) return {pick: true, remove: slotBox !== null, choices: slotChoices(boxes, slotBox, people), hint: null};
        const here = slotBox ? boxes.find((b) => b.id === slotBox) : null;
        const filled = !!here && here.user_id !== null && here.user_id !== undefined;
        const current = filled ? slotChoices(boxes, slotBox, people).slice(0, 1) : [];
        if (ledCard(org, boxes, me) !== card) return {pick: false, remove: false, choices: current, hint: TEAM_RIGHTS};
        if (role !== 'member') return {pick: false, remove: false, choices: current, hint: LEADER_MEMBERS_ONLY};
        if (filled) return {pick: false, remove: true, choices: current, hint: LEADER_MEMBERS_ONLY};
        return {pick: true, remove: false, choices: unplaced(people, boxes).map((p) => ({value: String(p.id), label: p.name})), hint: null};
    }

    // ---- Spec 439: the title of a Team box slot (the line under the person's name; none: the person's role) ----
    /** A box title's longest (OrgChart::MAX_TITLE). */
    const MAX_TITLE = 80;
    /** The server's refusal of a Team Leader's leader slot title (OrgChartStore::LEADER_TITLES_MEMBERS). */
    const LEADER_TITLES_MEMBERS = 'A Team Leader can only change the titles of members.';

    /**
     * A slot panel's Title: {show (a filled slot only), edit, value (its title now; '' for none), hint}. With the rights
     * of a team change any slot; the team's own Team Leader without them its member slots only; anyone else read only.
     */
    function slotTitle(org, boxes, card, role, slotBox, me, organize) {
        const here = slotBox ? boxes.find((b) => b.id === slotBox) : null;
        const show = !!here && here.user_id !== null && here.user_id !== undefined;
        const value = here ? String(here.title || '') : '';
        if (organize) return {show, edit: show, value, hint: null};
        if (ledCard(org, boxes, me) !== card) return {show, edit: false, value, hint: TEAM_RIGHTS};
        if (role !== 'member') return {show, edit: false, value, hint: LEADER_TITLES_MEMBERS};
        return {show, edit: show, value, hint: null};
    }

    /** A slot's title write: PATCH on the Team box with {slot: {role, box_id, title}}, trimmed ('' for none). */
    const slotTitleBody = (role, slotBox, title) => ({slot: {role, box_id: slotBox, title: String(title || '').trim()}});

    const lib = {
        SLOT_W, SLOT_H, CARD_W, CARD_H, CARD_HEAD, MAX_MEMBERS, IN_SLOTS, membersFull, TEAM_NESTED, isTeamCard, slotOf, cardSlots, cardView, cardChildren,
        addKinds, defaultTeamName, teamBoxBody, slotChoices, slotBody, slotRemoveQuestion, cardRemoveQuestion,
        LEADER_MEMBERS_ONLY, LEADER_AVAILABLE_ONLY, ledCard, slotRights, MAX_TITLE, LEADER_TITLES_MEMBERS, slotTitle, slotTitleBody,
        NODE_H_HEAD: NODE_H + HEAD_H, HEAD_H, GAP_X, GAP_Y, TEAM_GAP, TEAM_PAD, TEAM_PAD_TOP, TEAM_FOOT, BUS_DROP, MAX_POSITION, LEADERS_TOP,
        hiddenBoxes, hasHeader, chartPlaces, busPath, teamLabel, teamAreas, underCount, levelBadge, initials, AVATAR_COLORS, avatarColor,
        zoomLabel, positionBody, TIDY_QUESTION, collapsedKey, readCollapsed, boxDropLabel, personDrop, peopleRows,
        onTeamLevel, boxDrop, MAX_LEADERS, TEAM_RIGHTS, leadersFull, firstName, coLeaderQuestion, onLineEnd, unlinkBody,
        TEAM_COLORS, DEFAULT_COMMISSION, leadOf, teamList, teamOf, teamColor, isLeaderBox, canMakeTeam, joinChoices, teamMembers, commissionLines, moveTeamNote,
        MAX_STAFF, BOX_PAGES, teamPagesLine, isUnconnected, childrenIds, underChoices, personChoices, personMoveHint, boxForm, saveBody, heldTeam,
        removeQuestion, deleteLineQuestion, leaderLabel, memberCount, roleNames, seeAllChanges, HISTORY_KINDS, historyUrl, historyChange, historyTime, lineMiddle,
        VIEW_MS, ease, viewAt,
        SMALLEST_BOX_TEXT, READABLE_TEXT, READABLE_ZOOM, FIT_MAX_ZOOM, openingView, focusZoom,
        NODE_W, NODE_H, STACK_FROM, childrenOf, layoutChart, descendantsOf, canMoveUnder, boxAt, inScope, canAddUnder, metaOf,
        levelName, isTeamBox, levelChoices, teamSummary, teamNames, pageKey, teamKeys, withHolders, pageRows, heldElsewhere,
        teamBody, levelRows, levelsBody, moveRow, usedLevels, holderOf, boxLabel, treeRows, unplaced, newAddKey,
    };
    root.OrgChartLib = lib;
})(typeof window !== 'undefined' ? window : globalThis);
