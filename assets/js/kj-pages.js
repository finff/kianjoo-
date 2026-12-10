/* KJPages — page-module registry, route lifecycle and feed dispatch.
 *
 * One file per hub lives in assets/js/pages/<hub>.js and calls
 *   KJPages.register('<hub>', { title, perm, defaultSub, subs, routes, shell,
 *                               methods, enter, mount, unmount, onFeed })
 * The dc-runtime app (app.js) calls KJPages.install(Component) once, right
 * after the class definition, so each module's legacy `methods` become
 * Component methods (same `this`, same state). componentDidMount calls
 * KJPages.boot(app); fetchFeed calls KJPages.dispatchFeed(data, app) on every
 * 5 s poll. Contract + redirect table: docs/plan/SPA_ARCHITECTURE.md.
 *
 * Load order (blocking <script> tags in the dc.html head, after support.js):
 *   kj-router.js → kj-pages.js → kj-shell.js → pages/*.js
 */
(function () {
  'use strict';

  var mods = {};
  var order = [];
  var methodOwner = {};
  var listeners = { route: [], feed: [] };
  var S = { app: null, active: null, mounted: null, mountedEl: null, listening: false };
  var STAFF_ROLES = ['operator', 'viewer', 'user'];

  function warn() { try { console.warn.apply(console, ['[KJPages]'].concat([].slice.call(arguments))); } catch (e) { /* ignore */ } }
  function safe(fn, self, args) {
    if (typeof fn !== 'function') return undefined;
    try { return fn.apply(self, args || []); } catch (e) { try { console.error('[KJPages]', e); } catch (x) { /* ignore */ } return undefined; }
  }
  function esc(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function ico(name, cls) { return (window.KJIcon && window.KJIcon.svg) ? window.KJIcon.svg(name, cls) : ''; }

  /* ── identity / RBAC (from window.TMNS injected by index.php) ───────────── */
  function me() { return (window.TMNS && window.TMNS.user) || null; }
  function role() { var u = me(); return String((u && u.role) || '').toLowerCase(); }
  function can(perm) {
    if (!perm) return true;
    var u = me();
    if (!u || !u.perms) return true;          // no session context (preview/editor): don't hide anything
    return !!u.perms[perm];
  }
  function isStaff() { return STAFF_ROLES.indexOf(role()) >= 0; }
  /** Landing route per role (REVAMP_PLAN §1). */
  function defaultPath() {
    if (isStaff()) return 'app-home';
    if (role() === 'supervisor') return 'attendance';
    return 'dashboard';
  }
  function allowed(hub, sub) {
    var m = mods[hub];
    if (!m || !can(m.perm)) return false;
    if (sub == null) return true;
    var sd = m.subs[sub];
    return !!sd && can(sd.perm);
  }
  /** Visible tab subs of a hub (hidden subs like cameras/view excluded). */
  function visibleSubs(hub) {
    var m = mods[hub]; if (!m) return [];
    return Object.keys(m.subs).filter(function (k) { return !m.subs[k].hidden && can(m.subs[k].perm); })
      .map(function (k) { return { key: k, label: m.subs[k].label || k, icon: m.subs[k].icon || '', path: window.KJRouter.format(api, hub, k, []).slice(1) }; });
  }

  /* ── registry ──────────────────────────────────────────────────────────── */
  function register(id, def) {
    if (!id || !def) return;
    if (mods[id]) warn('re-registering page "' + id + '"');
    var m = {};
    Object.keys(def).forEach(function (k) { m[k] = def[k]; });
    m.id = id;
    m.subs = def.subs || {};
    m.routes = def.routes || {};
    m.shell = def.shell || 'desktop';
    m.perm = def.perm == null ? 'view' : def.perm;
    m.title = def.title || id;
    if (!m.defaultSub || !m.subs[m.defaultSub]) m.defaultSub = Object.keys(m.subs)[0] || '';
    if (!mods[id]) order.push(id);
    mods[id] = m;
    api._ver++;
  }
  function list() { return order.map(function (id) { return mods[id]; }); }
  function get(id) { return mods[id] || null; }

  /** Mix every module's legacy `methods` class body into the app component. */
  function install(Component) {
    if (!Component || !Component.prototype) return;
    var proto = Component.prototype;
    list().forEach(function (m) {
      if (typeof m.methods !== 'function' || !m.methods.prototype) return;
      var mp = m.methods.prototype;
      Object.getOwnPropertyNames(mp).forEach(function (n) {
        if (n === 'constructor') return;
        if (Object.prototype.hasOwnProperty.call(proto, n) && methodOwner[n] !== m.id) {
          warn('method "' + n + '" from page "' + m.id + '" collides with ' + (methodOwner[n] ? 'page "' + methodOwner[n] + '"' : 'app.js') + ' — skipped');
          return;
        }
        Object.defineProperty(proto, n, Object.getOwnPropertyDescriptor(mp, n));
        methodOwner[n] = m.id;
      });
    });
  }

  /* ── hosts ─────────────────────────────────────────────────────────────── */
  function desktopHost() {
    var el = document.getElementById('kj-page-host');
    if (!el) {
      el = document.createElement('div');
      el.id = 'kj-page-host';
      el.className = 'kj-page-host';
      (document.querySelector('.c73') || document.body).appendChild(el);
    }
    return el;
  }
  function hostFor(m) {
    if (m && m.shell === 'staff' && window.KJShell) return window.KJShell.staffMain();
    return desktopHost();
  }

  /* ── routing ───────────────────────────────────────────────────────────── */
  function resolveAllowed(input, o) {
    o = o || {};
    var R = window.KJRouter;
    var r = R.resolve(api, input, { legacyFirst: !!o.legacyFirst, fallback: defaultPath() });
    if (!r.hub) return r;
    if (!allowed(r.hub)) {
      var denied = mods[r.hub];
      var d = R.resolve(api, defaultPath(), {});
      d.modal = r.modal; d.redirected = true; d.denied = denied ? denied.title : r.hub;
      return d;
    }
    if (!allowed(r.hub, r.sub)) {
      var subs = visibleSubs(r.hub);
      var name = (mods[r.hub].subs[r.sub] || {}).label || r.sub;
      var d2 = subs.length ? R.resolve(api, subs[0].path, {}) : R.resolve(api, defaultPath(), {});
      d2.modal = r.modal; d2.redirected = true; d2.denied = name;
      return d2;
    }
    return r;
  }
  function writeHash(r, push) {
    var target = window.KJRouter.withModal(r);
    if (!target || target === location.hash) return;
    try { history[push ? 'pushState' : 'replaceState']({ kj: r.key }, '', target); } catch (e) { /* ignore */ }
  }
  function toastDenied(r) {
    if (r && r.denied && window.KJModal && window.KJModal.toast) window.KJModal.toast('You don\'t have access to ' + r.denied, 'warn');
  }
  function unmountCurrent() {
    if (!S.mounted) return;
    var m = mods[S.mounted.hub];
    safe(m && m.unmount, m, [S.mountedEl, S.mounted, S.app]);
    if (S.mountedEl) { S.mountedEl.innerHTML = ''; S.mountedEl.classList.remove('is-active'); }
    S.mounted = null; S.mountedEl = null;
  }
  function transition(r, force) {
    if (!r || !r.hub) return;
    if (!force && S.active && S.active.key === r.key) { S.active.modal = r.modal; return; }
    var m = mods[r.hub], sd = m.subs[r.sub] || {}, app = S.app;
    if (S.mounted && S.mounted.key !== r.key) unmountCurrent();
    S.active = r;
    if (window.KJShell) window.KJShell.setMode(m.shell);
    if (sd.legacy) {
      desktopHost().classList.remove('is-active');
      safe(sd.prepare, sd, [r, app]);
      if (app && app.applyPage) app.applyPage(sd.legacy);
    } else {
      var el = hostFor(m);
      el.classList.add('is-active');
      el.setAttribute('data-kj-page', r.hub + '/' + r.sub);
      if (app && app.setState) app.setState({ page: 'kj:' + r.hub + '/' + r.sub, kjTitle: [m.title, sd.label || ''] });
      if (typeof m.mount === 'function') safe(m.mount, m, [el, r, app]);
      else placeholder(el, { title: m.title, text: 'This page is being rebuilt.' });
      S.mounted = r; S.mountedEl = el;
    }
    if (window.KJShell) window.KJShell.render(r);
    emit('route', r);
  }
  function emit(evt, payload) {
    (listeners[evt] || []).slice().forEach(function (fn) { safe(fn, null, [payload, S.app]); });
  }

  /** Navigate by hub path ('detections/fire', 'app-home', '#people'). Pushes history. */
  function go(path, o) {
    o = o || {};
    var r = resolveAllowed(path, o);
    if (!r.hub) return null;
    if (!o.keepModal) r.modal = '';
    writeHash(r, !o.replace);
    toastDenied(r);
    transition(r, false);
    return r;
  }
  /** Navigate by legacy page name (app.setPage('cameras') = Camera Fleet). */
  function goLegacy(page, o) { o = o || {}; o.legacyFirst = true; return go(page, o); }

  function onLocation() {
    var r = resolveAllowed(location.hash, {});
    if (!r.hub) return;
    if (r.redirected) writeHash(r, false);
    toastDenied(r);
    transition(r, false);
  }

  function boot(app) {
    S.app = app;
    if (!S.listening) {
      window.addEventListener('popstate', onLocation);
      window.addEventListener('hashchange', onLocation);
      S.listening = true;
    }
    if (window.KJShell) window.KJShell.boot();
    var r = resolveAllowed(location.hash, {});
    if (!r.hub) return;
    writeHash(r, false);
    toastDenied(r);
    transition(r, true);
  }
  function stop() {
    unmountCurrent();
    window.removeEventListener('popstate', onLocation);
    window.removeEventListener('hashchange', onLocation);
    S.listening = false; S.active = null; S.app = null;
  }

  /** Legacy page activation hook — app.applyPage(p) calls this after setState({page:p}). */
  function enterLegacy(app, page) {
    var owner = window.KJRouter.tables(api).legacy[page];
    var m = owner && mods[owner.hub];
    if (m) safe(m.enter, m, [app, page]);
  }
  function legacyOwner(page) { var o = window.KJRouter.tables(api).legacy[page]; return o ? { hub: o.hub, sub: o.sub } : null; }

  /** Every 5 s feed payload → active page's onFeed + shell badges + 'feed' listeners. */
  function dispatchFeed(data, app) {
    app = app || S.app;
    var r = S.active, m = r && mods[r.hub];
    if (m) safe(m.onFeed, m, [data, app, r]);
    if (window.KJShell) safe(window.KJShell.onFeed, window.KJShell, [data, app]);
    emit('feed', data);
  }

  function on(evt, fn) { if (listeners[evt] && typeof fn === 'function') listeners[evt].push(fn); return function () { off(evt, fn); }; }
  function off(evt, fn) { var l = listeners[evt]; if (!l) return; var i = l.indexOf(fn); if (i >= 0) l.splice(i, 1); }

  /* ── shared render helpers for host-mounted pages ─────────────────────── */
  /** Action button that navigates: {label, path, icon, primary, href}. */
  function actionBtn(a) {
    var cls = 'kj-btn ' + (a.primary ? 'kj-btn-primary' : 'kj-btn-secondary');
    var inner = (a.icon ? ico(a.icon) : '') + '<span>' + esc(a.label) + '</span>';
    if (a.href) return '<a class="' + cls + '" href="' + esc(a.href) + '">' + inner + '</a>';
    if (a.modal) return '<button type="button" class="' + cls + '" data-kj-modal="' + esc(a.modal) + '">' + inner + '</button>';
    return '<button type="button" class="' + cls + '" data-kj-nav="' + esc(a.path) + '">' + inner + '</button>';
  }
  /** Empty state with at least one way forward — no dead ends. */
  function emptyState(o) {
    return '<div class="kj-empty">' +
      '<div class="kj-empty-ico">' + ico(o.icon || 'sparkles') + '</div>' +
      '<div class="kj-empty-title">' + esc(o.title || '') + '</div>' +
      (o.text ? '<div class="kj-empty-text">' + esc(o.text) + '</div>' : '') +
      ((o.actions && o.actions.length) ? '<div class="kj-row-wrap kj-empty-actions">' + o.actions.map(actionBtn).join('') + '</div>' : '') +
      '</div>';
  }
  function placeholder(el, o) {
    el.innerHTML = '<div class="kj-page">' +
      (o.heading !== false ? '<div class="kj-page-head"><div><h2 class="kj-page-title">' + esc(o.title || '') + '</h2>' +
        (o.sub ? '<p class="kj-page-sub">' + esc(o.sub) + '</p>' : '') + '</div></div>' : '') +
      emptyState(o) + '</div>';
  }

  /**
   * Location name of a camera (Settings → camera points, e.g. CAM09 → "Conventional Oven Exit"),
   * matched by its Vision AI / SenseStudio key (cam09) or its live-video key (hcpkjcam9); '' when unmapped.
   */
  function camLoc(cam) {
    var k = String(cam || '').toLowerCase().replace(/[^a-z0-9]+/g, ''); if (!k) return '';
    var st = (S.app && S.app.state) || (window.KJApp && window.KJApp.state) || {};
    var locs = (st.appCfg && st.appCfg.cam_locations) || (window.TMNS && window.TMNS.camLocs) || {};
    var v = locs[k];
    if (!v) {
      var f = (st.fleet || []).find(function (c) { return [c.stream, c.serial, c.did, c.name].some(function (x) { return x != null && String(x).toLowerCase().replace(/[^a-z0-9]+/g, '') === k; }); });
      if (f) v = locs[String(f.stream || '').toLowerCase()] || locs[String(f.serial || '').toLowerCase()];
    }
    v = String(v || '');
    return v && v.toLowerCase().replace(/[^a-z0-9]+/g, '') !== k ? v : '';
  }
  /** What to show for a camera: its location name, else the camera id. */
  function camLabel(cam) { return camLoc(cam) || String(cam || ''); }

  /**
   * Camera identity — the ONE place that knows a camera goes by several ids: its live-video
   * stream label (hcpkjcam6), its Vision AI serial / device name (CAM06, what detections are
   * stored under), its SenseStudio device id, and the CAMnn form of the stream's trailing number.
   * camKeys(cam[, stream]) → every such id, upper-cased. `cam` is a camera row (fleet / live pool)
   * or a bare id, which is resolved against the device registry first.
   */
  function camUp(v) { return String(v == null ? '' : v).trim().toUpperCase(); }
  function camFind(id) {
    var k = camUp(id); if (!k) return null;
    var a = S.app || window.KJApp || null, st = (a && a.state) || {};
    var pool = (st.fleet || []).concat(a && Array.isArray(a.camPool) ? a.camPool : []);
    return pool.find(function (c) { return c && [c.stream, c.serial, c.did, c.id, c.name].some(function (x) { return x != null && camUp(x) === k; }); }) || null;
  }
  function camKeys(cam, stream) {
    var c = cam && typeof cam === 'object' ? cam : null;
    var id = c ? '' : String(cam == null ? '' : cam);
    if (!c && id) c = camFind(id);
    var out = [];
    function add(x) { x = camUp(x); if (x && out.indexOf(x) < 0) out.push(x); }
    [stream, id, c && c.stream, c && c.serial, c && c.did, c && c.id, c && c.name, c && c.fleetName].forEach(add);
    var m = /(?:^|\D)(\d{1,3})$/.exec(String(stream || (c && c.stream) || id || '').trim());
    if (m) add('CAM' + (m[1].length < 2 ? '0' : '') + m[1]);
    return out;
  }
  /** Does a detection's camera field (CAM06 / cam06 / hcpkjcam6 …) belong to this camera (row, id or camKeys() list)? */
  function camMatch(eventCamera, cam) {
    var k = camUp(eventCamera); if (!k) return false;
    return (Array.isArray(cam) ? cam : camKeys(cam)).indexOf(k) >= 0;
  }

  var api = {
    _ver: 0,
    camLoc: camLoc, camLabel: camLabel, camKeys: camKeys, camMatch: camMatch, camFind: camFind,
    register: register, get: get, list: list, install: install,
    boot: boot, stop: stop, go: go, goLegacy: goLegacy,
    current: function () { return S.active; },
    mounted: function () { return S.mounted; },
    app: function () { return S.app; },
    enterLegacy: enterLegacy, legacyOwner: legacyOwner, dispatchFeed: dispatchFeed,
    on: on, off: off,
    can: can, role: role, isStaff: isStaff, me: me, defaultPath: defaultPath, allowed: allowed, visibleSubs: visibleSubs,
    methodOwner: function (n) { return n == null ? Object.assign({}, methodOwner) : (methodOwner[n] || null); },
    resolve: function (input, o) { return resolveAllowed(input, o); },
    h: { esc: esc, ico: ico, actionBtn: actionBtn, emptyState: emptyState, placeholder: placeholder }
  };
  window.KJPages = api;
})();

/* KJImgFallback — one global "image unavailable" placeholder for the whole SPA.
 *
 * Detection / attachment photos can disappear (data purge, retention, an expired
 * Vision AI URL). Instead of the browser's broken-image icon on a black box, any
 * <img> that fails to load is swapped to an inline SVG placeholder and tagged
 * .kj-img-missing (its parent gets .kj-has-missing-img for CSS hooks such as hiding
 * the detection bounding box). Opt out per image with data-no-fallback.
 *  - capture-phase 'error' listener on document: covers images inserted later
 *    (modals, page mounts, dc-runtime re-renders) — error events don't bubble;
 *  - capture-phase 'load': an image whose src is later swapped to a working URL
 *    (kj-modal.js swapMain) drops the missing state again;
 *  - never loops: an error on the placeholder itself is ignored;
 *  - images that failed before this ran (complete && naturalWidth 0) are caught by
 *    the init scan and the throttled DOM-mutation rescan;
 *  - CSS background-image tiles (app.js `url('…') center/cover`) fire no events, so
 *    their URLs are probed once (cached) and tiles whose every url() layer fails get
 *    .kj-bg-missing (neutral background + icon, see kj-components.css).
 * Two variants: icon + "Image unavailable" when the box is large, icon only for
 * thumbnails. Styles: kj-components.css "Missing image placeholder". */
(function () {
  'use strict';
  if (window.KJImgFallback) return;
  var MSG = 'Image no longer available';
  var C = '#8A94A8';
  var ICON = '<g fill="none" stroke="' + C + '" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' +
    '<line x1="2" x2="22" y1="2" y2="22"/><path d="M10.41 10.41a2 2 0 1 1-2.83-2.83"/><line x1="13.5" x2="6" y1="13.5" y2="21"/>' +
    '<line x1="18" x2="21" y1="12" y2="15"/><path d="M3.59 3.59A1.99 1.99 0 0 0 3 5v14a2 2 0 0 0 2 2h14c.55 0 1.052-.22 1.41-.59"/>' +
    '<path d="M21 15V5a2 2 0 0 0-2-2H9"/></g>';
  function uri(svg) { return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg); }
  var SMALL = uri('<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">' + ICON + '</svg>');
  var LARGE = uri('<svg xmlns="http://www.w3.org/2000/svg" width="168" height="76" viewBox="0 0 168 76">' +
    '<g transform="translate(66 4) scale(1.5)">' + ICON + '</g>' +
    '<text x="84" y="66" text-anchor="middle" fill="' + C + '" font-family="Inter,Segoe UI,Roboto,Helvetica,Arial,sans-serif" font-size="13" font-weight="500">Image unavailable</text></svg>');
  var PREFIX = 'data:image/svg+xml;charset=utf-8,';

  function isPlaceholder(src) { return String(src || '').indexOf(PREFIX) === 0; }
  function optedOut(img) { return img.hasAttribute('data-no-fallback') || (img.closest && img.closest('[data-no-fallback]')); }
  function isLarge(img) { return img.clientWidth >= 150 && img.clientHeight >= 90; }

  function mark(img) {
    var src = img.getAttribute('src');
    if (!src || isPlaceholder(src) || optedOut(img)) return;
    var lg = isLarge(img);
    img.setAttribute('data-kj-failed-src', src);
    if (img.hasAttribute('srcset')) img.removeAttribute('srcset');
    img.classList.add('kj-img-missing');
    img.classList.toggle('is-lg', lg);
    if (img.parentNode && img.parentNode.classList) img.parentNode.classList.add('kj-has-missing-img');
    img.alt = MSG; img.title = MSG;
    img.src = lg ? LARGE : SMALL;
  }
  function unmark(img) {
    if (!img.classList.contains('kj-img-missing') || isPlaceholder(img.getAttribute('src'))) return;
    img.classList.remove('kj-img-missing', 'is-lg');
    img.removeAttribute('data-kj-failed-src');
    if (img.title === MSG) img.removeAttribute('title');
    if (img.parentNode && img.parentNode.classList && !img.parentNode.querySelector(':scope > img.kj-img-missing')) img.parentNode.classList.remove('kj-has-missing-img');
  }
  function onError(ev) { var t = ev.target; if (t && t.tagName === 'IMG') mark(t); }
  function onLoad(ev) { var t = ev.target; if (t && t.tagName === 'IMG') unmark(t); }

  function scanImgs(root) {
    var imgs = (root || document).getElementsByTagName('img');
    for (var i = 0; i < imgs.length; i++) {
      var im = imgs[i], s = im.getAttribute('src');
      if (s && im.complete && im.naturalWidth === 0 && !isPlaceholder(s) && !/\.svg(\?|#|$)/i.test(s)) mark(im);
    }
  }

  /* ── background-image tiles ─────────────────────────────────────────── */
  var probe = {}, probeN = 0, timer = 0;
  var URL_RE = /url\(\s*(['"]?)([^'")]+)\1\s*\)/g;
  function bgState(u) {
    if (probe[u]) return probe[u];
    if (probeN > 600) { probe = {}; probeN = 0; }
    probe[u] = 'pending'; probeN++;
    var im = new Image();
    im.onload = function () { probe[u] = 'ok'; };
    im.onerror = function () { probe[u] = 'fail'; schedule(); };
    im.src = u;
    return 'pending';
  }
  function scanBgs() {
    var els = document.querySelectorAll('[style*="url("]');
    for (var i = 0; i < els.length; i++) {
      var el = els[i], st = el.getAttribute('style') || '', m, n = 0, bad = 0;
      if (el.closest && el.closest('[data-no-fallback]')) continue;
      URL_RE.lastIndex = 0;
      while ((m = URL_RE.exec(st))) {
        var u = m[2];
        if (/^data:/i.test(u)) continue;
        n++;
        if (bgState(u) === 'fail') bad++;
      }
      var miss = n > 0 && bad === n;
      if (miss !== el.classList.contains('kj-bg-missing')) {
        el.classList.toggle('kj-bg-missing', miss);
        if (miss) el.classList.toggle('is-lg', el.clientWidth >= 200 && el.clientHeight >= 120);
        else el.classList.remove('is-lg');
      }
    }
  }
  function run() { timer = 0; try { scanImgs(); scanBgs(); } catch (e) { /* never break the page */ } }
  function schedule() { if (!timer) timer = setTimeout(run, 1000); }

  document.addEventListener('error', onError, true);
  document.addEventListener('load', onLoad, true);
  function init() {
    run();
    if (window.MutationObserver && document.body) {
      new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'src'] });
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  window.KJImgFallback = { scan: run, mark: mark, SMALL: SMALL, LARGE: LARGE };
})();
