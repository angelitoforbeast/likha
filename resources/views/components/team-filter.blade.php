{{--
    Spec 419 amendment 2: the "Team" filter of a screen scoped by team. Shown only to a person whose pages on the screen
    span two or more teams (TeamFilter::teamsFor). "All teams" (the default) is the screen as before; picking teams narrows
    it to their pages (the server only narrows: TeamScope::picked / pickedIds).

    Props: screen (the key the choice is remembered under), scope ('chart' = TeamScope::byChart, 'signed-in' =
    TeamScope::signedIn) or visible (the page names the person sees on the screen, null for every page), stacked (label
    above the control, as the CPP filters), dark (for a dark toolbar, as the Marketing Summary's), label-class (the screen's
    own filter label classes).

    The choice is remembered in this browser per person per screen (localStorage `team-filter:<user id>:<screen>`) and
    sent with the screen's requests: `teams[]=<team id>` on page loads and GET forms, the X-Team-Filter header on the
    screen's own calls (fetch, XMLHttpRequest). Names are set as text only.
--}}
@props(['screen', 'scope' => 'chart', 'visible' => '__scope__', 'stacked' => false, 'dark' => false, 'labelClass' => null])
@php
    $tfUser = auth()->user();
    $tfVisible = $visible === '__scope__'
        ? ($scope === 'signed-in' ? \App\Support\OrgChart\TeamScope::signedIn() : \App\Support\OrgChart\TeamScope::byChart())
        : $visible;
    $tfTeams = $tfUser ? \App\Support\OrgChart\TeamFilter::teamsFor($tfUser, $tfVisible) : [];
    $tfAsked = \App\Support\OrgChart\TeamFilter::requested();
    $tfPicked = array_values(array_filter($tfTeams, fn ($t) => in_array($t['id'], $tfAsked, true)));
    $tfLabel = match (true) {
        $tfPicked === [] => 'All teams',
        count($tfPicked) <= 2 => implode(', ', array_column($tfPicked, 'name')),
        default => count($tfPicked) . ' teams',
    };
@endphp
@if ($tfUser && count($tfTeams) >= 2)
@php(\App\Support\OrgChart\TeamFilter::markDrawn())
@once
<script>
// Spec 419 amendment 2: the Team filter (resources/views/components/team-filter.blade.php).
window.teamFilterInit = window.teamFilterInit || function (root) {
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';
    var key = 'team-filter:' + root.dataset.user + ':' + root.dataset.screen;
    var boxes = Array.prototype.slice.call(root.querySelectorAll('.tf-team'));
    var all = root.querySelector('.tf-all');
    var btn = root.querySelector('.tf-btn');
    var panel = root.querySelector('.tf-panel');
    var known = boxes.map(function (b) { return b.value; });
    var valid = function (ids) {
        var out = [];
        (ids || []).forEach(function (id) { id = String(id); if (known.indexOf(id) >= 0 && out.indexOf(id) < 0) out.push(id); });
        return out;
    };
    var read = function () {
        try { var v = JSON.parse(localStorage.getItem(key) || '[]'); return Array.isArray(v) ? v : []; } catch (e) { return []; }
    };
    var write = function (ids) {
        try { if (ids.length) localStorage.setItem(key, JSON.stringify(ids)); else localStorage.removeItem(key); } catch (e) {}
    };
    var fromUrl = function (u) {
        var raw = u.searchParams.getAll('teams[]').concat(u.searchParams.getAll('teams'));
        var out = [];
        raw.forEach(function (v) { String(v).split(',').forEach(function (s) { s = s.trim(); if (s) out.push(s); }); });
        return out;
    };
    var setUrl = function (u, ids) {
        u.searchParams.delete('teams[]');
        u.searchParams.delete('teams');
        ids.forEach(function (id) { u.searchParams.append('teams[]', id); });
        return u;
    };

    var here = new URL(location.href);
    var hasParam = here.searchParams.has('teams[]') || here.searchParams.has('teams');
    var ids;
    if (hasParam) {
        ids = valid(fromUrl(here));
        write(ids);
    } else {
        ids = valid(read());
        write(ids);
        // The page was loaded without the remembered teams: load it again with them (the server narrows by the query).
        if (ids.length) { location.replace(setUrl(here, ids).toString()); return; }
    }

    // The screen's own calls carry the choice in a header; GET forms in a hidden field.
    window.TeamFilter = {
        ids: function () { return ids.slice(); },
        addTo: function (u) { var url = u instanceof URL ? u : new URL(String(u), location.href); return setUrl(url, ids); },
    };
    var sameOrigin = function (u) { try { return new URL(String(u), location.href).origin === location.origin; } catch (e) { return false; } };
    if (ids.length) {
        var header = ids.join(',');
        if (window.fetch) {
            var realFetch = window.fetch;
            window.fetch = function (input, init) {
                var u = input && typeof input === 'object' && 'url' in input ? input.url : input;
                if (!sameOrigin(u)) return realFetch.apply(this, arguments);
                init = Object.assign({}, init || {});
                var h = new Headers(init.headers || (input && typeof input === 'object' && input.headers) || {});
                h.set('X-Team-Filter', header);
                init.headers = h;
                return realFetch.call(this, input, init);
            };
        }
        var open = XMLHttpRequest.prototype.open, send = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.open = function (method, u) { this._tfSame = sameOrigin(u); return open.apply(this, arguments); };
        XMLHttpRequest.prototype.send = function () { if (this._tfSame) { try { this.setRequestHeader('X-Team-Filter', header); } catch (e) {} } return send.apply(this, arguments); };
        // GET forms of this screen (same address): the teams as hidden fields, also for a script's form.submit().
        var tagForm = function (f) {
            if (!(f instanceof HTMLFormElement) || (f.getAttribute('method') || 'get').toLowerCase() !== 'get') return;
            var to;
            try { to = new URL(f.action || location.href, location.href); } catch (e) { return; }
            if (to.origin !== location.origin || to.pathname !== location.pathname) return;
            f.querySelectorAll('input[data-tf-added]').forEach(function (i) { i.remove(); });
            ids.forEach(function (id) {
                var i = document.createElement('input');
                i.type = 'hidden'; i.name = 'teams[]'; i.value = id; i.setAttribute('data-tf-added', '1');
                f.appendChild(i);
            });
        };
        var tagAll = function () { Array.prototype.forEach.call(document.forms, tagForm); };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', tagAll); else tagAll();
        document.addEventListener('submit', function (e) { tagForm(e.target); }, true);
    }

    var label = function () {
        var picked = boxes.filter(function (b) { return b.checked; });
        var names = picked.map(function (b) { return b.closest('label').querySelector('.tf-name').textContent; });
        root.querySelector('.tf-text').textContent = !picked.length ? 'All teams' : (picked.length <= 2 ? names.join(', ') : picked.length + ' teams');
    };
    var show = function (ids2) {
        boxes.forEach(function (b) { b.checked = ids2.indexOf(b.value) >= 0; });
        all.checked = !ids2.length;
        label();
    };
    show(ids);
    var toggle = function (open2) {
        panel.classList.toggle('hidden', !open2);
        panel.style.left = '';
        if (open2) { var r = panel.getBoundingClientRect(); if (r.right > innerWidth - 8) panel.style.left = Math.round(innerWidth - 8 - r.right) + 'px'; }
        btn.setAttribute('aria-expanded', open2 ? 'true' : 'false');
        if (!open2) show(ids);
    };
    btn.addEventListener('click', function () { toggle(panel.classList.contains('hidden')); });
    document.addEventListener('click', function (e) { if (!root.contains(e.target)) toggle(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.classList.contains('hidden')) { toggle(false); btn.focus(); } });
    all.addEventListener('change', function () { if (all.checked) boxes.forEach(function (b) { b.checked = false; }); else if (!boxes.some(function (b) { return b.checked; })) all.checked = true; });
    boxes.forEach(function (b) { b.addEventListener('change', function () { all.checked = !boxes.some(function (x) { return x.checked; }); }); });
    root.querySelector('.tf-apply').addEventListener('click', function () {
        var next = all.checked ? [] : boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
        write(next);
        location.assign(setUrl(new URL(location.href), next).toString());
    });
};
</script>
@endonce
<div {{ $attributes->class(['team-filter relative', 'inline-flex items-center gap-2' => !$stacked]) }} data-team-filter data-screen="{{ $screen }}" data-user="{{ $tfUser->id }}">
    <span class="tf-label {{ $labelClass ?? ($stacked ? 'block font-semibold mb-1' : ($dark ? 'text-[11px] font-semibold text-slate-400' : 'text-sm font-semibold text-gray-700')) }}">Team</span>
    <button type="button" class="tf-btn inline-flex w-48 max-w-full items-center justify-between gap-2 rounded-md border px-3 py-1.5 text-left text-sm shadow-sm {{ $dark ? 'border-slate-600 bg-slate-900 text-slate-200 hover:bg-slate-800' : 'border-gray-300 bg-white text-gray-800 hover:bg-gray-50' }}"
            aria-haspopup="true" aria-expanded="false" title="Show the pages of one or more teams">
        <span class="tf-text truncate">{{ $tfLabel }}</span>
        <span class="text-xs text-gray-400" aria-hidden="true">&#9662;</span>
    </button>
    <div class="tf-panel absolute left-0 top-full z-50 mt-1 hidden w-64 max-w-[calc(100vw-2rem)] rounded-lg border border-gray-200 bg-white p-2 text-left text-sm font-normal text-gray-800 shadow-lg" role="group" aria-label="Team">
        <label class="flex cursor-pointer items-center gap-2 rounded px-2 py-1.5 font-semibold hover:bg-gray-50">
            <input type="checkbox" class="tf-all h-4 w-4 accent-blue-600" @checked($tfPicked === [])>
            <span>All teams</span>
        </label>
        <div class="my-1 border-t border-gray-100"></div>
        <div class="max-h-64 overflow-auto">
            @foreach ($tfTeams as $tfTeam)
                <label class="flex cursor-pointer items-center gap-2 rounded px-2 py-1.5 hover:bg-gray-50">
                    <input type="checkbox" class="tf-team h-4 w-4 shrink-0 accent-blue-600" value="{{ $tfTeam['id'] }}" @checked(in_array($tfTeam['id'], array_column($tfPicked, 'id'), true))>
                    <span class="tf-name min-w-0 flex-1 truncate">{{ $tfTeam['name'] }}</span>
                    <span class="shrink-0 text-xs text-gray-400">{{ count($tfTeam['pages']) }} {{ count($tfTeam['pages']) === 1 ? 'page' : 'pages' }}</span>
                </label>
            @endforeach
        </div>
        <div class="mt-2 flex items-center gap-2 border-t border-gray-100 pt-2">
            <span class="flex-1 text-xs text-gray-500">One team: its pages. Several: together.</span>
            <button type="button" class="tf-apply rounded bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-700">Apply</button>
        </div>
    </div>
</div>
<script>window.teamFilterInit(document.currentScript.previousElementSibling);</script>
@endif
