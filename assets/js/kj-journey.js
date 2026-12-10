/* ==========================================================================
 * Movement journey — KJModal type "journey" (assets/js/kj-journey.js)
 *
 *   KJModal.open('journey', personId[@YYYY-MM-DD], {name, staffId, photo, days})
 *   (app.openJourney(p) in assets/js/pages/attendance.js opens it; that file also
 *   loads this script + assets/css/kj-journey.css on demand.)
 *
 * One person's chronological camera-point visits (GET /attendance/person):
 *   Map view   — the factory floor plan(s) (GET /floorplans, pins x/y % per camera) with
 *                each stop's capture placed on its camera pin, numbered in visit order,
 *                joined by a dashed arrowed path; several stops at one camera fan out on
 *                hover / tap; plan tabs when the visits span plans; cross-plan hand-offs
 *                tagged; stops at cameras with no pin in a "Not on a floor plan" strip.
 *   Table view — # · Photo · Location · Arrived · Left · Dwell · Captures · Type.
 * Window: Today (calendar day) · Last 24 h · 7 days · 30 days. Visits never span midnight
 * (server rule, EventStore::movementJourney). Last chosen view is remembered per browser.
 * ES5 only.
 * ========================================================================== */
(function () {
  'use strict';

  var VIEW_KEY = 'kj.journey.view';
  var PLAN_TTL = 60000;
  var planCache = null;   // {at, p}

  function M() { return window.KJModal; }
  function H() { return M().h; }
  function esc(v) { return H().esc(v); }
  function ico(n) { return H().ico(n); }
  function N(v) { return Number(v) || 0; }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  function todayStr() { return ymd(new Date()); }
  var WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  var MO = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function dayOf(ts) { return String(ts || '').slice(0, 10); }
  function hmOf(ts) { return String(ts || '').slice(11, 16) || '—'; }
  function dayLabel(day) {
    var p = String(day).split('-'), d = new Date(+p[0], +p[1] - 1, +p[2]);
    if (isNaN(d)) return String(day || '');
    return WD[d.getDay()] + ' ' + d.getDate() + ' ' + MO[d.getMonth()] + (d.getFullYear() !== new Date().getFullYear() ? ' ' + d.getFullYear() : '');
  }
  function dwellTxt(min) {
    min = N(min); if (min < 1) return '—';
    if (min < 60) return min + ' min';
    return Math.floor(min / 60) + ' h ' + pad(min % 60) + ' min';
  }
  function lsGet(k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { window.localStorage.setItem(k, v); } catch (e) { /* private mode */ } }
  function seed(o) { return " data-kj-seed='" + esc(JSON.stringify(o)) + "'"; }
  function imgModal(url, label) { return url ? ' data-kj-modal="' + esc(M().spec('image', url)) + '"' + seed({ label: label }) : ''; }

  /** One key for every name a camera goes by (cam06 / CAM6 / hcpkjcam6 → cam6) — same rule as Floorplans::camKey. */
  function camKey(id) {
    var s = String(id == null ? '' : id).toLowerCase().replace(/[^a-z0-9]+/g, '');
    var m = /cam0*(\d+)$/.exec(s);
    return m ? 'cam' + m[1] : s;
  }
  function norm(s) { return String(s == null ? '' : s).toLowerCase().replace(/[^a-z0-9]+/g, ''); }
  function camName(cam) {
    var P = window.KJPages;
    return P && P.camLabel ? P.camLabel(cam) : String(cam || '');
  }

  /* ── data ────────────────────────────────────────────────── */
  function loadPlans() {
    if (planCache && Date.now() - planCache.at < PLAN_TTL) return planCache.p;
    var p = H().api('/floorplans').then(function (d) {
      if (!d || d.ok === false || !d.floorplans) { planCache = null; return { err: (d && (d.error || d.msg)) || 'Floor plans are not available for your account.' }; }
      return { plans: d.floorplans.filter(function (f) { return f.active !== false; })
        .sort(function (a, b) { return N(a.sort_order) - N(b.sort_order) || N(a.id) - N(b.id); }) };
    }).catch(function () { planCache = null; return { err: 'Could not load the floor plans.' }; });
    planCache = { at: Date.now(), p: p };
    return p;
  }

  /** Attach each visit to a floor-plan pin: camera id first (prefer the previous stop's plan), then location name. */
  function placeStops(visits, plans) {
    var byCam = {}, byLoc = {};
    (plans || []).forEach(function (pl) {
      (pl.pins || []).forEach(function (pin) {
        var ent = { plan: pl, pin: pin };
        if (pin.camera_id) { var k = camKey(pin.camera_id); (byCam[k] = byCam[k] || []).push(ent); }
        [pin.location, pin.label].forEach(function (l) { var n = norm(l); if (n && !byLoc[n]) byLoc[n] = []; if (n && byLoc[n].indexOf(ent) < 0) byLoc[n].push(ent); });
      });
    });
    var prevPlan = null;
    return visits.map(function (v, i) {
      var cams = (v.cameras && v.cameras.length ? v.cameras : [v.camera]).filter(Boolean);
      var cands = [];
      cams.forEach(function (c) { (byCam[camKey(c)] || []).forEach(function (e) { if (cands.indexOf(e) < 0) cands.push(e); }); });
      if (!cands.length && v.source !== 'kiosk') cands = byLoc[norm(v.location)] || [];
      var hit = null;
      cands.forEach(function (e) { if (!hit || (prevPlan && e.plan.id === prevPlan && hit.plan.id !== prevPlan)) hit = e; });
      if (hit) prevPlan = hit.plan.id;
      var loc = v.location && norm(v.location) !== norm(v.camera) ? v.location : camName(v.camera) || v.location || '—';
      return { i: i, n: i + 1, v: v, loc: loc, plan: hit ? hit.plan : null, pin: hit ? hit.pin : null };
    });
  }

  /* ── view pieces ─────────────────────────────────────────── */
  function stopLabel(s, multiDay) {
    var v = s.v, t = (multiDay ? dayLabel(dayOf(v.arrive)) + ' ' : '') + hmOf(v.arrive) + (v.depart && v.depart !== v.arrive ? '–' + hmOf(v.depart) : '');
    return '#' + s.n + ' ' + s.loc + ' · ' + t;
  }
  function thumb(url, cls) {
    return url ? '<img class="' + cls + '" src="' + esc(url) + '" alt="" loading="lazy" draggable="false">'
      : '<span class="' + cls + ' is-empty">' + ico('user-round') + '</span>';
  }

  function tableHtml(stops, multiDay) {
    var rows = '', day = '';
    stops.forEach(function (s) {
      var v = s.v, d = dayOf(v.arrive);
      if (multiDay && d !== day) { day = d; rows += '<tr class="jn-day-row"><td colspan="8">' + ico('calendar-days') + esc(dayLabel(d)) + '</td></tr>'; }
      var dw = N(v.dwellMin) >= 1, last = s.i === stops.length - 1;
      var camTxt = (v.cameras && v.cameras.length ? v.cameras : [v.camera]).filter(Boolean).join(' · ');
      rows += '<tr class="' + (last ? 'is-latest' : '') + '"' + imgModal(v.image, stopLabel(s, multiDay)) + '>' +
        '<td class="jn-c-n"><span class="jn-num' + (last ? ' is-latest' : '') + '">' + s.n + '</span></td>' +
        '<td class="jn-c-ph">' + thumb(v.image, 'jn-tthumb') + '</td>' +
        '<td><div class="jn-t-loc">' + esc(s.loc) + (last ? ' <span class="kj-chip is-primary jn-latest-chip">Latest</span>' : '') + '</div>' +
          (camTxt ? '<div class="jn-t-sub">' + esc(camTxt) + (s.plan ? ' · ' + esc(s.plan.name) : '') + '</div>' : '') + '</td>' +
        '<td class="jn-c-t">' + esc(hmOf(v.arrive)) + '</td>' +
        '<td class="jn-c-t">' + esc(v.depart && v.depart !== v.arrive ? hmOf(v.depart) : '—') + '</td>' +
        '<td class="jn-c-t' + (N(v.dwellMin) >= 10 ? ' is-long' : '') + '">' + esc(dwellTxt(v.dwellMin)) + '</td>' +
        '<td class="kj-num">' + N(v.captures || 1) + '</td>' +
        '<td>' + (dw ? '<span class="kj-chip is-warn">Dwell</span>' : '<span class="kj-chip">Passing</span>') + '</td></tr>';
    });
    return '<div class="kj-table-wrap jn-table-wrap"><table class="kj-table jn-table"><thead><tr>' +
      '<th>#</th><th>Photo</th><th>Location</th><th>Arrived</th><th>Left</th><th>Dwell</th><th class="kj-num">Captures</th><th>Type</th>' +
      '</tr></thead><tbody>' + rows + '</tbody></table></div>';
  }

  function mapHtml(st) {
    var stops = st.stops, multiDay = st.multiDay;
    if (st.plansErr || !st.plansAll.length) {
      return '<div class="jn-map-empty">' + H().empty('map', st.plansErr ? 'Floor plan unavailable' : 'No floor plans yet',
        st.plansErr || 'An administrator needs to upload the factory floor plan and place the cameras on it.', false) +
        '<button type="button" class="kj-btn kj-btn-secondary" data-kj-action="jn-view" data-v="table">' + ico('table-2') + 'Show as table</button></div>';
    }
    var plans = st.plans;   // only plans that hold stops
    var off = stops.filter(function (s) { return !s.plan; });
    var out = '';
    if (!plans.length) {
      out += '<div class="jn-map-empty">' + H().empty('map-pin-off', 'None of these cameras is on a floor plan',
        'Place the cameras on the floor plan (Movement → Floor plan → Edit) to see this journey on the map.', false) + '</div>';
    } else {
      var plan = plans.filter(function (p) { return p.id === st.planId; })[0] || plans[0];
      if (plans.length > 1) {
        out += '<div class="kj-tabs jn-plan-tabs" role="tablist">' + plans.map(function (p) {
          var c = stops.filter(function (s) { return s.plan && s.plan.id === p.id; }).length;
          return '<button type="button" class="kj-tab" role="tab" data-kj-action="jn-plan" data-p="' + p.id + '" aria-selected="' + (p.id === plan.id) + '">' +
            ico('map') + esc(p.name) + ' <span class="jn-tab-n">' + c + '</span></button>';
        }).join('') + '</div>';
      }
      out += planHtml(plan, stops, multiDay);
    }
    if (off.length) {
      out += '<div class="jn-off"><div class="jn-off-h">' + ico('map-pin-off') + 'Not on a floor plan · ' + off.length + '</div><div class="jn-off-list">' +
        off.map(function (s) {
          return '<button type="button" class="jn-off-item' + (s.i === stops.length - 1 ? ' is-latest' : '') + '"' + imgModal(s.v.image, stopLabel(s, multiDay)) + ' title="' + esc(stopLabel(s, multiDay)) + '">' +
            '<span class="jn-num">' + s.n + '</span>' + thumb(s.v.image, 'jn-off-thumb') +
            '<span class="jn-off-txt"><b>' + esc(s.loc) + '</b><span>' + esc((multiDay ? dayLabel(dayOf(s.v.arrive)) + ' ' : '') + hmOf(s.v.arrive)) + '</span></span></button>';
        }).join('') + '</div></div>';
    }
    return out;
  }

  function planHtml(plan, stops, multiDay) {
    var W = Math.max(1, N(plan.width_px) || 1600), Hh = Math.max(1, N(plan.height_px) || 900);
    var sw = Math.max(W, Hh) / 260;   // stroke in plan pixels (the overlay scales uniformly with the image)
    var latestIdx = stops.length - 1;
    function xy(s) { return [N(s.pin.x_pct) * W / 100, N(s.pin.y_pct) * Hh / 100]; }
    function on(s) { return s && s.plan && s.plan.id === plan.id; }

    // path: consecutive stops both on this plan, at different pins
    var segs = '';
    for (var i = 0; i < stops.length - 1; i++) {
      var a = stops[i], b = stops[i + 1];
      if (!on(a) || !on(b) || a.pin.id === b.pin.id) continue;
      var p = xy(a), q = xy(b), mx = (p[0] + q[0]) / 2, my = (p[1] + q[1]) / 2;
      var d = 'M' + p[0].toFixed(1) + ' ' + p[1].toFixed(1) + ' L' + mx.toFixed(1) + ' ' + my.toFixed(1) + ' L' + q[0].toFixed(1) + ' ' + q[1].toFixed(1);
      var last = i + 1 === latestIdx;
      segs += '<path class="jn-seg-case" d="' + d + '" stroke-width="' + (sw * 1.9).toFixed(2) + '"/>' +
        '<path class="jn-seg' + (last ? ' is-last' : '') + '" d="' + d + '" stroke-width="' + sw.toFixed(2) + '" stroke-dasharray="' + (sw * 2.6).toFixed(1) + ' ' + (sw * 1.6).toFixed(1) + '" marker-mid="url(#jn-arrow' + (last ? '-last' : '') + ')"/>';
    }
    var defs = '<defs>' +
      '<marker id="jn-arrow" viewBox="0 0 10 10" refX="5" refY="5" markerWidth="3.4" markerHeight="3.4" orient="auto" markerUnits="strokeWidth"><path class="jn-arrow-head" d="M1 1 L9 5 L1 9 z"/></marker>' +
      '<marker id="jn-arrow-last" viewBox="0 0 10 10" refX="5" refY="5" markerWidth="3.4" markerHeight="3.4" orient="auto" markerUnits="strokeWidth"><path class="jn-arrow-head is-last" d="M1 1 L9 5 L1 9 z"/></marker></defs>';

    // markers: one per pin, holding every stop made there (in order)
    var groups = [], byPin = {};
    stops.forEach(function (s) {
      if (!on(s)) return;
      var g = byPin[s.pin.id];
      if (!g) { g = byPin[s.pin.id] = { pin: s.pin, stops: [] }; groups.push(g); }
      g.stops.push(s);
    });
    var planName = function (s) { return s && s.plan ? s.plan.name : 'off-plan camera'; };
    var marks = groups.map(function (g) {
      var hasLatest = g.stops.some(function (s) { return s.i === latestIdx; });
      var lead = hasLatest ? stops[latestIdx] : g.stops[g.stops.length - 1];
      var many = g.stops.length > 1;
      var nums = g.stops.map(function (s) { return s.n; });
      var numTxt = nums.length > 3 ? nums[0] + '…' + nums[nums.length - 1] : nums.join(',');
      // cross-plan hand-offs for stops at this pin
      var tags = '';
      g.stops.forEach(function (s) {
        var prev = stops[s.i - 1], next = stops[s.i + 1];
        if (prev && !on(prev)) tags += '<button type="button" class="jn-xfer is-in"' + (prev.plan ? ' data-kj-action="jn-plan" data-p="' + prev.plan.id + '"' : '') + ' title="' + esc('#' + prev.n + ' ' + prev.loc + ' (' + planName(prev) + ') → #' + s.n) + '">' + ico('log-in') + esc('from ' + planName(prev) + ' #' + prev.n) + '</button>';
        if (next && !on(next)) tags += '<button type="button" class="jn-xfer is-out"' + (next.plan ? ' data-kj-action="jn-plan" data-p="' + next.plan.id + '"' : '') + ' title="' + esc('#' + s.n + ' → #' + next.n + ' ' + next.loc + ' (' + planName(next) + ')') + '">' + ico('log-out') + esc('to ' + planName(next) + ' #' + next.n) + '</button>';
      });
      var title = g.stops.map(function (s) { return stopLabel(s, multiDay); }).join('\n');
      var main = '<button type="button" class="jn-mk-btn"' + (many ? ' data-kj-action="jn-fan" aria-expanded="false"' : imgModal(lead.v.image, stopLabel(lead, multiDay))) +
        ' title="' + esc(title) + '" aria-label="' + esc(title) + '">' + thumb(lead.v.image, 'jn-mk-img') +
        '<span class="jn-mk-num' + (hasLatest ? ' is-latest' : '') + '">' + esc(numTxt) + '</span>' +
        (many ? '<span class="jn-mk-count">×' + g.stops.length + '</span>' : '') + '</button>';
      var fan = many ? '<div class="jn-fan" role="group" aria-label="' + esc(g.stops[0].loc) + '">' + g.stops.map(function (s) {
        return '<button type="button" class="jn-fan-item' + (s.i === latestIdx ? ' is-latest' : '') + '"' + imgModal(s.v.image, stopLabel(s, multiDay)) + '>' +
          '<span class="jn-num' + (s.i === latestIdx ? ' is-latest' : '') + '">' + s.n + '</span>' + thumb(s.v.image, 'jn-fan-img') +
          '<span class="jn-fan-t">' + esc((multiDay ? dayLabel(dayOf(s.v.arrive)) + ' ' : '') + hmOf(s.v.arrive)) +
          (N(s.v.dwellMin) >= 1 ? ' · ' + esc(dwellTxt(s.v.dwellMin)) : '') + '</span></button>';
      }).join('') + '</div>' : '';
      return '<div class="jn-mk' + (hasLatest ? ' is-latest' : '') + (many ? ' is-many' : '') + '" style="left:' + N(g.pin.x_pct).toFixed(3) + '%;top:' + N(g.pin.y_pct).toFixed(3) + '%">' +
        main + '<span class="jn-mk-lbl">' + esc(g.stops[0].loc) + (hasLatest ? ' · latest' : '') + '</span>' +
        (tags ? '<span class="jn-xfers">' + tags + '</span>' : '') + fan + '</div>';
    }).join('');

    // other pins of this plan, faint, for orientation
    var used = {};
    groups.forEach(function (g) { used[g.pin.id] = 1; });
    var ghosts = (plan.pins || []).filter(function (p) { return !used[p.id]; }).map(function (p) {
      return '<span class="jn-ghost" style="left:' + N(p.x_pct).toFixed(3) + '%;top:' + N(p.y_pct).toFixed(3) + '%" title="' + esc(p.label || p.location || p.camera_id || 'Camera') + '"></span>';
    }).join('');

    return '<div class="jn-canvas" style="aspect-ratio:' + W + ' / ' + Hh + '">' +
      '<img class="jn-plan-img" src="' + esc(planUrl(plan.image_url)) + '" alt="' + esc(plan.name) + ' floor plan" draggable="false">' +
      '<svg class="jn-trail" viewBox="0 0 ' + W + ' ' + Hh + '" preserveAspectRatio="none" aria-hidden="true">' + defs + segs + '</svg>' +
      ghosts + marks + '</div>';
  }
  function planUrl(p) {
    if (!p || /^https?:\/\//i.test(p)) return p || '';
    var base = (window.TMNS && window.TMNS.api) || '/api', tok = (window.TMNS && window.TMNS.token) || '';
    var rel = String(p).replace(/^\/api(?=\/)/, '');
    return base + rel + (tok ? (rel.indexOf('?') >= 0 ? '&' : '?') + 'token=' + encodeURIComponent(tok) : '');
  }

  /* ── modal type ──────────────────────────────────────────── */
  var WINS = [['today', 'Today'], ['1', 'Last 24 h'], ['7', '7 days'], ['30', '30 days']];

  function parseId(id) {
    var parts = String(id == null ? '' : id).split('@');
    var date = /^\d{4}-\d{2}-\d{2}$/.test(parts[1] || '') ? parts[1] : '';
    return { pid: parts[0], date: date };
  }

  function register() {
    M().register('journey', {
      kicker: 'Movement journey', icon: 'route', size: 'lg', skeleton: 'media',
      load: function (ctx) {
        var x = parseId(ctx.id), d = ctx.data || {};
        if (!d.win) d.win = x.date ? (x.date === todayStr() ? 'today' : 'd:' + x.date) : String([1, 7, 30].indexOf(N(d.days)) >= 0 ? N(d.days) : 1);
        ctx.data = d;
        var q = { person_id: x.pid };
        if (d.win === 'today') q.date = todayStr();
        else if (d.win.indexOf('d:') === 0) q.date = d.win.slice(2);
        else q.days = d.win;
        return Promise.all([H().api('/attendance/person', q), loadPlans()]).then(function (r) {
          var j = r[0];
          if (!j || j.ok === false) throw new Error((j && (j.error || j.msg)) || 'Could not load the journey');
          return { pid: x.pid, j: j, plans: r[1] || {} };
        });
      },
      render: function (ctx, x) {
        var d = ctx.data, prof = x.j.profile || {}, jr = x.j.journey || {};
        var visits = jr.visits || [], steps = jr.steps || [];
        var name = d.name || prof.name || ('Person #' + x.pid);
        var staffId = d.staffId || prof.staffId || '';
        var photo = d.photo || prof.photo || d.lastImage || '';
        var plansAll = x.plans.plans || [];
        var stops = placeStops(visits, plansAll);
        var days = {};
        stops.forEach(function (s) { days[dayOf(s.v.arrive)] = 1; });
        var multiDay = Object.keys(days).length > 1;
        var plans = plansAll.filter(function (p) { return stops.some(function (s) { return s.plan && s.plan.id === p.id; }); });
        var latestOn = null;
        for (var i = stops.length - 1; i >= 0 && !latestOn; i--) if (stops[i].plan) latestOn = stops[i].plan.id;
        var view = lsGet(VIEW_KEY) === 'table' ? 'table' : 'map';
        var st = { stops: stops, multiDay: multiDay, plans: plans, plansAll: plansAll, plansErr: x.plans.err || '', planId: latestOn, view: view };
        ctx.jn = st;

        var winLbl = d.win === 'today' ? 'Today · ' + dayLabel(todayStr())
          : d.win.indexOf('d:') === 0 ? dayLabel(d.win.slice(2))
          : d.win === '1' ? 'Last 24 hours' : 'Last ' + d.win + ' days';
        var sub = (staffId ? 'Staff ID ' + staffId + ' · ' : '') + 'tracked #' + x.pid + ' · ' + winLbl;
        var latest = stops[stops.length - 1];
        var summary = visits.length
          ? visits.length + ' camera-point visit' + (visits.length === 1 ? '' : 's') + ' · ' + steps.length + ' detection' + (steps.length === 1 ? '' : 's') +
            ' · latest known location: ' + latest.loc + ' (' + (multiDay ? dayLabel(dayOf(latest.v.arrive)) + ' ' : '') + hmOf(latest.v.depart || latest.v.arrive) + ')'
          : '';
        var wins = WINS.slice();
        if (d.win.indexOf('d:') === 0) wins.unshift([d.win, dayLabel(d.win.slice(2))]);

        var body =
          '<div class="kj-hero jn-hero">' + H().avatar(photo, name, 'kj-avatar-lg') +
            '<div class="kj-hero-main"><div class="kj-hero-name">' + esc(name) + '</div>' +
            '<div class="jn-sub">' + esc(sub) + '</div>' + (summary ? '<div class="jn-sum">' + esc(summary) + '</div>' : '') + '</div></div>' +
          '<div class="jn-bar">' +
            '<div class="kj-tabs" role="tablist" aria-label="Time window">' + wins.map(function (w) {
              return '<button type="button" class="kj-tab" role="tab" data-kj-action="jn-win" data-w="' + esc(w[0]) + '" aria-selected="' + (w[0] === d.win) + '">' + esc(w[1]) + '</button>';
            }).join('') + '</div>' +
            '<div class="kj-tabs jn-seg" role="tablist" aria-label="View">' +
              '<button type="button" class="kj-tab" role="tab" data-kj-action="jn-view" data-v="map" aria-selected="' + (view === 'map') + '">' + ico('map') + 'Map</button>' +
              '<button type="button" class="kj-tab" role="tab" data-kj-action="jn-view" data-v="table" aria-selected="' + (view === 'table') + '">' + ico('table-2') + 'Table</button>' +
            '</div></div>' +
          '<div class="jn-note">Captured only at the predefined camera points — not continuous tracking. A visit never runs past midnight.</div>' +
          '<div data-jn-slot></div>';

        return {
          title: name, kicker: 'Movement journey — chronological detections at predefined camera points', icon: 'route',
          body: body,
          foot: H().btn('jn-person', 'Person profile', 'user-round') + (visits.length ? H().btn('jn-movement', 'Open in Movement', 'external-link', 'kj-btn-primary') : ''),
          mount: function (c) { c.modal.classList.add('jn-modal'); paintSlot(c); },
          actions: {
            'jn-view': function (c, el) {
              c.jn.view = el.getAttribute('data-v') === 'table' ? 'table' : 'map';
              lsSet(VIEW_KEY, c.jn.view);
              [].forEach.call(c.body.querySelectorAll('[data-kj-action="jn-view"]'), function (b) {
                if (b.closest('.jn-seg')) b.setAttribute('aria-selected', String(b.getAttribute('data-v') === c.jn.view));
              });
              paintSlot(c);
            },
            'jn-plan': function (c, el) { c.jn.planId = N(el.getAttribute('data-p')); paintSlot(c); },
            'jn-fan': function (c, el) {
              var mk = el.closest('.jn-mk'), open = !mk.classList.contains('is-open');
              [].forEach.call(c.body.querySelectorAll('.jn-mk.is-open'), function (m) { m.classList.remove('is-open'); var b = m.querySelector('.jn-mk-btn'); if (b) b.setAttribute('aria-expanded', 'false'); });
              mk.classList.toggle('is-open', open); el.setAttribute('aria-expanded', String(open));
            },
            'jn-win': function (c, el) { c.data.win = el.getAttribute('data-w'); c.reload(); },
            'jn-person': function () { M().open('person', x.pid, { name: name, photo: photo }); },
            'jn-movement': function () {
              M().closeAll();
              var P = window.KJPages, m = P && P.get ? P.get('movement') : null;
              var day = latest ? dayOf(latest.v.arrive) : undefined;
              if (m && m.showPerson) m.showPerson({ person_id: String(x.pid), name: name }, { date: day });
              else if (P && P.go) P.go('movement');
            }
          }
        };
      }
    });
  }

  function paintSlot(c) {
    var slot = c.body.querySelector('[data-jn-slot]'), st = c.jn;
    if (!slot || !st) return;
    if (!st.stops.length) {
      slot.innerHTML = H().empty('route', 'No detections in this window', 'This person was not seen at any camera point in the selected time window — try a longer window.', false);
      return;
    }
    slot.innerHTML = st.view === 'table' ? tableHtml(st.stops, st.multiDay) : mapHtml(st);
  }

  if (window.KJModal && window.KJModal.register) register();
  else (window.KJModalInit = window.KJModalInit || []).push(register);
})();
