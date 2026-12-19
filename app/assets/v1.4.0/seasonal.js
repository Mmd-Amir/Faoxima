const LAYERS = [
    { id: 'fxSnow', cls: 'fx-snow', count: [60, 36], size: [2, 5.5], speed: [14, 19], slow: 6, opacity: [0.35, 0.78] },
    { id: 'fxSnowFront', cls: 'fx-snow fx-snow--front', count: [20, 12], size: [1.5, 3], speed: [10, 14], slow: 3, opacity: [0.2, 0.42] },
];

const ROOT_SELECTOR = '#view';
const HOST_CLASS = 'fx-snowcap-host';
const LIFT_CLASS = 'fx-snowcap-host--lift';
const ROUND_TOP_CLASS = 'fx-snowcap-round';
const ROUND_BOTTOM_CLASS = 'fx-snowcap-round-b';
const ON_CLASS = 'fx-snow-on';
const MAX_HOSTS = 14;
const LANDER_BUDGET = 18;
const MIN_WIDTH = 140;
const MIN_HEIGHT = 44;
const MAX_DEPTH = 8;
const SCAN_LIMIT = 600;
const SKIP_TAGS = new Set([
    'SCRIPT', 'STYLE', 'LINK', 'META', 'TEMPLATE', 'NOSCRIPT', 'SVG', 'CANVAS', 'IMG', 'VIDEO', 'IFRAME',
    'TABLE', 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TD', 'TH', 'UL', 'OL', 'LI',
    'INPUT', 'BUTTON', 'SELECT', 'TEXTAREA', 'OPTION', 'LABEL', 'PRE', 'CODE',
]);

let enabled = readInitialState();
let running = false;
let reduceMq = null;
let narrowMq = null;
let mediaBound = false;
let viewObserver = null;
let capObserver = null;
let rejected = new WeakSet();
let scheduleTimer = 0;

try {
    if (window.matchMedia) {
        reduceMq = window.matchMedia('(prefers-reduced-motion: reduce)');
        narrowMq = window.matchMedia('(max-width: 480px)');
    }
} catch (_) {
    reduceMq = null;
    narrowMq = null;
}

function readInitialState() {
    try {
        const brand = (window.__APP_CONFIG__ || {}).brand || {};
        if (brand.snow === false || brand.snow === 0 || brand.snow === '0') return false;
    } catch (_) {  }
    return true;
}

function rand(min, max) {
    return min + Math.random() * (max - min);
}

function isStill() {
    return !!(reduceMq && reduceMq.matches);
}

function isNarrow() {
    return !!(narrowMq && narrowMq.matches);
}

function colorAlpha(value) {
    if (!value || value === 'transparent') return 0;
    const m = /rgba?\(([^)]+)\)/i.exec(value);
    if (!m) return 1;
    const parts = m[1].split(/[\s,/]+/).filter((p) => p !== '');
    if (parts.length < 4) return 1;
    const a = parts[3];
    return a.indexOf('%') > -1 ? parseFloat(a) / 100 : parseFloat(a);
}

function paints(cs) {
    return colorAlpha(cs.backgroundColor) > 0.01
        || (cs.backgroundImage && cs.backgroundImage !== 'none')
        || (cs.boxShadow && cs.boxShadow !== 'none')
        || (parseFloat(cs.borderTopWidth) > 0 && colorAlpha(cs.borderTopColor) > 0.01);
}

function makeFlake(cfg) {
    const flake = document.createElement('span');
    const size = rand(cfg.size[0], cfg.size[1]);
    const depth = (size - cfg.size[0]) / (cfg.size[1] - cfg.size[0]);
    const duration = rand(cfg.speed[0], cfg.speed[1]) - depth * cfg.slow;
    flake.className = 'fx-snow__flake';
    flake.style.setProperty('--fx-x', rand(0, 100).toFixed(2) + '%');
    flake.style.setProperty('--fx-s', size.toFixed(2) + 'px');
    flake.style.setProperty('--fx-d', duration.toFixed(2) + 's');
    flake.style.setProperty('--fx-delay', (-rand(0, duration)).toFixed(2) + 's');
    flake.style.setProperty('--fx-o', (cfg.opacity[0] + depth * (cfg.opacity[1] - cfg.opacity[0])).toFixed(2));
    flake.style.setProperty('--fx-dx', rand(4, 14).toFixed(1) + 'px');
    flake.style.setProperty('--fx-sw', rand(3, 6).toFixed(2) + 's');
    return flake;
}

function removeLayers() {
    LAYERS.forEach((cfg) => {
        const layer = document.getElementById(cfg.id);
        if (layer && layer.parentNode) layer.parentNode.removeChild(layer);
    });
}

function renderLayers() {
    if (!document.body) return;
    if (!running || isStill()) {
        removeLayers();
        return;
    }
    const narrow = isNarrow();
    LAYERS.forEach((cfg) => {
        let layer = document.getElementById(cfg.id);
        if (!layer) {
            layer = document.createElement('div');
            layer.id = cfg.id;
            layer.className = cfg.cls;
            layer.setAttribute('aria-hidden', 'true');
            document.body.appendChild(layer);
        }
        const count = cfg.count[narrow ? 1 : 0];
        if (layer.childNodes.length === count) return;
        const frag = document.createDocumentFragment();
        for (let i = 0; i < count; i++) frag.appendChild(makeFlake(cfg));
        while (layer.firstChild) layer.removeChild(layer.firstChild);
        layer.appendChild(frag);
    });
}

function isFramedBox(el, cs) {
    if (cs.position === 'fixed' || cs.position === 'sticky' || cs.position === 'absolute') return false;
    if (cs.visibility === 'hidden') return false;
    if (el.offsetWidth < MIN_WIDTH || el.offsetHeight < MIN_HEIGHT) return false;
    const filled = colorAlpha(cs.backgroundColor) > 0.05 || (cs.backgroundImage && cs.backgroundImage !== 'none');
    if (!filled) return false;
    const bordered = parseFloat(cs.borderTopWidth) >= 0.5 && cs.borderTopStyle !== 'none' && cs.borderTopStyle !== 'hidden';
    const shadowed = !!cs.boxShadow && cs.boxShadow !== 'none';
    const rounded = (parseFloat(cs.borderTopLeftRadius) || 0) >= 6;
    return bordered || shadowed || rounded;
}

function collectHosts(root, depth, out) {
    for (let el = root.firstElementChild; el; el = el.nextElementSibling) {
        if (out.length >= MAX_HOSTS) return;
        if (SKIP_TAGS.has(el.tagName.toUpperCase())) continue;
        if (el.classList.contains('fx-snow') || el.classList.contains('fx-snowcap')) continue;
        if (el.hidden) continue;
        const cs = window.getComputedStyle(el);
        if (cs.display === 'none') continue;
        if (cs.position === 'fixed' || cs.position === 'absolute' || cs.position === 'sticky') continue;
        if (isFramedBox(el, cs)) {
            out.push({ el, cs });
            continue;
        }
        if (depth < MAX_DEPTH) collectHosts(el, depth + 1, out);
    }
}

function findHosts() {
    const out = [];
    document.querySelectorAll(ROOT_SELECTOR).forEach((root) => {
        if (out.length < MAX_HOSTS) collectHosts(root, 0, out);
    });
    return out;
}

function isScroller(cs) {
    return /(auto|scroll|overlay)/.test(cs.overflowX + ' ' + cs.overflowY);
}

function isClipped(cs) {
    return /(hidden|clip)/.test(cs.overflowX + ' ' + cs.overflowY);
}

function containsPaint(cs) {
    return /paint|strict|content/.test(cs.contain || '');
}

function boxNeedsClip(left, top, width, height, cw, ch, radius, cs) {
    if (![left, top, width, height].every((v) => Number.isFinite(v))) return true;
    if (cs.transform && cs.transform !== 'none') return true;
    if (cs.filter && cs.filter !== 'none') return true;
    if (left < -0.5 || top < -0.5 || left + width > cw + 0.5 || top + height > ch + 0.5) return true;
    if (!paints(cs) || radius <= 0) return false;
    const nearLeft = left < radius;
    const nearRight = left + width > cw - radius;
    const nearTop = top < radius;
    const nearBottom = top + height > ch - radius;
    return (nearTop || nearBottom) && (nearLeft || nearRight);
}

function decorNeedsClip(host, cs) {
    const cw = host.clientWidth;
    const ch = host.clientHeight;
    const radius = Math.max(0, (parseFloat(cs.borderTopLeftRadius) || 0) - (parseFloat(cs.borderTopWidth) || 0));
    for (const pseudo of ['::before', '::after']) {
        const pcs = window.getComputedStyle(host, pseudo);
        if (!pcs || pcs.display === 'none') continue;
        if (pcs.content === 'none' || pcs.content === 'normal' || pcs.content === '') continue;
        if (pcs.position === 'fixed') return true;
        if (pcs.position !== 'absolute') continue;
        if (boxNeedsClip(parseFloat(pcs.left), parseFloat(pcs.top), parseFloat(pcs.width), parseFloat(pcs.height), cw, ch, radius, pcs)) return true;
    }
    if (cs.position === 'static') return false;
    const hr = host.getBoundingClientRect();
    const originX = hr.left + (parseFloat(cs.borderLeftWidth) || 0);
    const originY = hr.top + (parseFloat(cs.borderTopWidth) || 0);
    const nodes = host.getElementsByTagName('*');
    const limit = Math.min(nodes.length, SCAN_LIMIT);
    for (let i = 0; i < limit; i++) {
        const node = nodes[i];
        if (node.offsetParent !== host) continue;
        const ncs = window.getComputedStyle(node);
        if (ncs.position !== 'absolute') continue;
        const r = node.getBoundingClientRect();
        if (r.width === 0 && r.height === 0) continue;
        if (boxNeedsClip(r.left - originX, r.top - originY, r.width, r.height, cw, ch, radius, ncs)) return true;
    }
    return false;
}

function staticHostIsSafe(host) {
    const nodes = host.getElementsByTagName('*');
    const limit = Math.min(nodes.length, SCAN_LIMIT);
    for (let i = 0; i < limit; i++) {
        const node = nodes[i];
        const op = node.offsetParent;
        if (op && op !== host && host.contains(op)) continue;
        if (window.getComputedStyle(node).position !== 'absolute') continue;
        if (op) return false;
        let anchored = false;
        for (let up = node.parentElement; up && up !== host; up = up.parentElement) {
            if (window.getComputedStyle(up).position !== 'static') { anchored = true; break; }
        }
        if (!anchored) return false;
    }
    return true;
}

function spaceAbove(host) {
    const top = host.getBoundingClientRect().top;
    let el = host;
    for (let guard = 0; el && guard < 8; guard++) {
        for (let prev = el.previousElementSibling; prev; prev = prev.previousElementSibling) {
            if (prev.offsetWidth === 0 && prev.offsetHeight === 0) continue;
            const r = prev.getBoundingClientRect();
            if (r.height === 0) continue;
            if (r.bottom <= top + 1) return Math.max(0, top - r.bottom);
        }
        el = el.parentElement;
        if (!el || el === document.body) break;
        const pr = el.getBoundingClientRect();
        if (top - pr.top > 1) return Math.max(0, top - pr.top);
    }
    return 40;
}

function capSpan(cls) {
    const el = document.createElement('span');
    el.className = cls;
    return el;
}

function boxSnapshot(el) {
    if (!el) return '';
    const c = window.getComputedStyle(el);
    const a = window.getComputedStyle(el, '::after');
    const b = window.getComputedStyle(el, '::before');
    return [
        c.display, c.marginTop, c.marginBottom, c.paddingTop, c.paddingBottom,
        c.borderTopWidth, c.borderTopStyle, c.borderBottomWidth, c.borderBottomStyle,
        a.content, a.display, b.content, b.display,
    ].join('|');
}

function edgeChildren(host, fromEnd, count) {
    const list = [];
    let el = fromEnd ? host.lastElementChild : host.firstElementChild;
    while (el && list.length < count) {
        if (!el.classList.contains('fx-snowcap')) list.push(el);
        el = fromEnd ? el.previousElementSibling : el.nextElementSibling;
    }
    return list;
}

function snapshotAll(list) {
    return list.map(boxSnapshot).join('#');
}

function placeCap(host, cap) {
    const tail = edgeChildren(host, true, 2);
    const tailBefore = snapshotAll(tail);
    host.appendChild(cap);
    if (snapshotAll(tail) === tailBefore) return true;
    host.removeChild(cap);
    const head = edgeChildren(host, false, 6);
    const headBefore = snapshotAll(head);
    host.insertBefore(cap, host.firstElementChild);
    if (snapshotAll(head) === headBefore) return true;
    host.removeChild(cap);
    return false;
}

function roundEdgeChild(host, cs, child, top) {
    if (!child || child.classList.contains('fx-snowcap')) return;
    const hr = host.getBoundingClientRect();
    const cr = child.getBoundingClientRect();
    const gap = top
        ? cr.top - hr.top - (parseFloat(cs.borderTopWidth) || 0)
        : hr.bottom - (parseFloat(cs.borderBottomWidth) || 0) - cr.bottom;
    if (gap > 1) return;
    const ccs = window.getComputedStyle(child);
    if (ccs.position === 'absolute' || ccs.position === 'fixed') return;
    if (!paints(ccs)) return;
    child.classList.add(top ? ROUND_TOP_CLASS : ROUND_BOTTOM_CLASS);
}

function clearHost(host) {
    host.classList.remove(HOST_CLASS, LIFT_CLASS);
    host.querySelectorAll(':scope > .' + ROUND_TOP_CLASS + ', :scope > .' + ROUND_BOTTOM_CLASS).forEach((c) => {
        c.classList.remove(ROUND_TOP_CLASS, ROUND_BOTTOM_CLASS);
    });
}

function makeCap(entry, lite, still, landerMax) {
    const host = entry.el;
    const cs = entry.cs;
    if (isScroller(cs)) return false;
    if (cs.position === 'static' && !staticHostIsSafe(host)) return false;

    const clipped = isClipped(cs);
    const inset = containsPaint(cs) || (clipped && decorNeedsClip(host, cs));
    const lift = clipped && !inset;

    const radius = parseFloat(cs.borderTopLeftRadius) || 0;
    const gap = inset ? 0 : spaceAbove(host);
    const fall = Math.min(32, Math.max(0, gap - 2));
    const maxH = inset ? 6 : Math.max(3, Math.min(8, gap));

    const cap = capSpan(inset ? 'fx-snowcap fx-snowcap--inset' : 'fx-snowcap');
    cap.setAttribute('aria-hidden', 'true');
    cap.style.setProperty('--fx-cap-r', Math.max(10, Math.min(radius, 28)).toFixed(1) + 'px');
    cap.style.setProperty('--fx-fall', fall.toFixed(1) + 'px');
    cap.appendChild(capSpan('fx-snowcap__base'));

    const patchCount = Math.max(2, Math.min(lite ? 4 : 6, Math.round(host.offsetWidth / 100)));
    const landerCount = (still || inset || fall < 10) ? 0 : Math.min(landerMax, patchCount);
    const patches = [];
    for (let i = 0; i < patchCount; i++) {
        const patch = capSpan('fx-snowcap__patch');
        const duration = rand(48, 90);
        const spec = {
            p: ((i + rand(0.15, 0.85)) / patchCount).toFixed(3),
            w: (lite ? rand(16, 34) : rand(18, 44)).toFixed(1) + 'px',
            h: rand(Math.min(3, maxH), maxH).toFixed(1) + 'px',
        };
        patch.style.setProperty('--fx-p', spec.p);
        patch.style.setProperty('--fx-w', spec.w);
        patch.style.setProperty('--fx-h', spec.h);
        patch.style.setProperty('--fx-d', duration.toFixed(2) + 's');
        patch.style.setProperty('--fx-delay', (-rand(0, duration)).toFixed(2) + 's');
        patches.push(spec);
        cap.appendChild(patch);
    }

    for (let j = 0; j < landerCount; j++) {
        const target = patches[(j * 2 + 1) % patchCount];
        const lander = capSpan('fx-snowcap__lander');
        const cycle = rand(12, 20);
        lander.style.setProperty('--fx-p', target.p);
        lander.style.setProperty('--fx-w', target.w);
        lander.style.setProperty('--fx-h', target.h);
        lander.style.setProperty('--fx-s', rand(3, 4.5).toFixed(2) + 'px');
        lander.style.setProperty('--fx-dx', rand(-6, 6).toFixed(1) + 'px');
        lander.style.setProperty('--fx-d', cycle.toFixed(2) + 's');
        lander.style.setProperty('--fx-delay', (-rand(0, cycle)).toFixed(2) + 's');
        cap.appendChild(lander);
    }

    host.classList.add(HOST_CLASS);
    if (lift) {
        host.classList.add(LIFT_CLASS);
        roundEdgeChild(host, cs, host.firstElementChild, true);
        roundEdgeChild(host, cs, host.lastElementChild, false);
    }
    if (!placeCap(host, cap)) {
        clearHost(host);
        return false;
    }
    if (capObserver) capObserver.observe(host);
    return true;
}

function removeCaps() {
    if (capObserver) capObserver.disconnect();
    document.querySelectorAll('.' + HOST_CLASS + ' > .fx-snowcap').forEach((cap) => {
        const host = cap.parentNode;
        host.removeChild(cap);
        clearHost(host);
    });
    document.querySelectorAll('.' + HOST_CLASS).forEach(clearHost);
}

function ensureCapObserver() {
    if (capObserver || typeof window.IntersectionObserver !== 'function') return;
    capObserver = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            const cap = entry.target.querySelector(':scope > .fx-snowcap');
            if (!cap) return;
            cap.classList.toggle('fx-snowcap--idle', !entry.isIntersecting);
        });
    }, { rootMargin: '80px 0px' });
}

function renderCaps() {
    if (!running || !document.body) return;
    const lite = isNarrow();
    const still = isStill();
    if (!still) ensureCapObserver();
    const existing = document.querySelectorAll('.' + HOST_CLASS + ' > .fx-snowcap').length;
    const fresh = [];
    findHosts().forEach((entry) => {
        const el = entry.el;
        if (rejected.has(el)) return;
        if (el.classList.contains(HOST_CLASS)) {
            if (el.querySelector(':scope > .fx-snowcap')) return;
            clearHost(el);
        }
        fresh.push(entry);
    });
    const room = Math.max(0, MAX_HOSTS - existing);
    const batch = fresh.slice(0, room);
    if (!batch.length) return;
    const total = existing + batch.length;
    const landerMax = Math.max(1, Math.min(lite ? 1 : 2, Math.floor(LANDER_BUDGET / total)));
    batch.forEach((entry) => {
        if (!makeCap(entry, lite, still, landerMax)) rejected.add(entry.el);
    });
}

function scheduleCaps() {
    if (!running) return;
    if (scheduleTimer) clearTimeout(scheduleTimer);
    scheduleTimer = setTimeout(() => {
        scheduleTimer = 0;
        renderCaps();
    }, 300);
}

function isOwnNode(node) {
    return node && node.nodeType === 1 && (node.classList.contains('fx-snowcap') || !!node.closest('.fx-snowcap'));
}

function onViewMutations(records) {
    for (const record of records) {
        if (isOwnNode(record.target)) continue;
        const nodes = [...record.addedNodes, ...record.removedNodes];
        if (nodes.length && nodes.every(isOwnNode)) continue;
        scheduleCaps();
        return;
    }
}

function refreshAll() {
    if (!running) return;
    renderLayers();
    removeCaps();
    rejected = new WeakSet();
    renderCaps();
}

function bindMedia() {
    if (mediaBound) return;
    mediaBound = true;
    [reduceMq, narrowMq].forEach((mq) => {
        if (!mq) return;
        if (typeof mq.addEventListener === 'function') mq.addEventListener('change', refreshAll);
        else if (typeof mq.addListener === 'function') mq.addListener(refreshAll);
    });
    window.addEventListener('resize', scheduleCaps);
    window.addEventListener('load', scheduleCaps);
}

function start() {
    if (running || !document.body) return;
    running = true;
    document.documentElement.classList.add(ON_CLASS);
    bindMedia();
    renderLayers();
    renderCaps();
    const view = document.querySelector(ROOT_SELECTOR);
    if (view && typeof window.MutationObserver === 'function') {
        viewObserver = new MutationObserver(onViewMutations);
        viewObserver.observe(view, { childList: true, subtree: true });
    }
}

function stop() {
    if (!running) return;
    running = false;
    if (scheduleTimer) { clearTimeout(scheduleTimer); scheduleTimer = 0; }
    if (viewObserver) { viewObserver.disconnect(); viewObserver = null; }
    removeLayers();
    removeCaps();
    rejected = new WeakSet();
    document.documentElement.classList.remove(ON_CLASS);
}

export function isSnowEnabled() {
    return enabled;
}

export function setSnowEnabled(on) {
    enabled = !!on;
    try {
        const cfg = window.__APP_CONFIG__;
        if (cfg && cfg.brand) cfg.brand.snow = enabled;
    } catch (_) {  }
    if (enabled) start();
    else stop();
}

export function initSeasonal() {
    if (!enabled) return;
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
}
