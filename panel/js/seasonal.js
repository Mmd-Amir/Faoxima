(function () {
    'use strict';

    if (window.__fxSnowReady) return;
    window.__fxSnowReady = true;

    var LAYERS = [
        { id: 'fxSnow', cls: 'fx-snow', count: [84, 36], size: [2, 6], speed: [15, 20], slow: 7, opacity: [0.35, 0.78] },
        { id: 'fxSnowFront', cls: 'fx-snow fx-snow--front', count: [28, 12], size: [1.5, 3.2], speed: [11, 15], slow: 3, opacity: [0.2, 0.42] }
    ];
    var CURSOR_STYLE_ID = 'fxSnowCursorMap';
    var reduceMq = null;
    var narrowMq = null;
    var fineMq = null;

    try {
        if (window.matchMedia) {
            reduceMq = window.matchMedia('(prefers-reduced-motion: reduce)');
            narrowMq = window.matchMedia('(max-width: 640px)');
            fineMq = window.matchMedia('(any-hover: hover) and (any-pointer: fine)');
        }
    } catch (e) {
        reduceMq = null;
        narrowMq = null;
        fineMq = null;
    }

    function rand(min, max) {
        return min + Math.random() * (max - min);
    }

    function removeLayer(id) {
        var layer = document.getElementById(id);
        if (layer && layer.parentNode) layer.parentNode.removeChild(layer);
    }

    function makeFlake(cfg) {
        var flake = document.createElement('span');
        var size = rand(cfg.size[0], cfg.size[1]);
        var depth = (size - cfg.size[0]) / (cfg.size[1] - cfg.size[0]);
        var duration = rand(cfg.speed[0], cfg.speed[1]) - depth * cfg.slow;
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

    function renderLayer(cfg, narrow) {
        var layer = document.getElementById(cfg.id);
        if (!layer) {
            layer = document.createElement('div');
            layer.id = cfg.id;
            layer.className = cfg.cls;
            layer.setAttribute('aria-hidden', 'true');
            document.body.appendChild(layer);
        }

        var count = cfg.count[narrow ? 1 : 0];
        if (layer.childNodes.length === count) return;

        var frag = document.createDocumentFragment();
        for (var i = 0; i < count; i++) {
            frag.appendChild(makeFlake(cfg));
        }
        while (layer.firstChild) layer.removeChild(layer.firstChild);
        layer.appendChild(frag);
    }

    function render() {
        if (!document.body) return;
        var still = !!(reduceMq && reduceMq.matches);
        var narrow = !!(narrowMq && narrowMq.matches);
        for (var i = 0; i < LAYERS.length; i++) {
            if (still) removeLayer(LAYERS[i].id);
            else renderLayer(LAYERS[i], narrow);
        }
    }

    var CAP_ROOTS = '#main-content, .kb-page, .skb-shell, body.login-page';
    var CAP_HOST_CLASS = 'fx-snowcap-host';
    var CAP_LIFT_CLASS = 'fx-snowcap-host--lift';
    var CAP_ROUND_CLASS = 'fx-snowcap-round';
    var CAP_ROUND_BOTTOM_CLASS = 'fx-snowcap-round-b';
    var CAP_MAX_HOSTS = 16;
    var CAP_LANDER_BUDGET = 24;
    var CAP_MIN_WIDTH = 160;
    var CAP_MIN_HEIGHT = 44;
    var CAP_MAX_DEPTH = 7;
    var CAP_SCAN_LIMIT = 800;
    var SKIP_TAGS = {
        SCRIPT: 1, STYLE: 1, LINK: 1, META: 1, TEMPLATE: 1, NOSCRIPT: 1, SVG: 1, CANVAS: 1, IMG: 1, VIDEO: 1, IFRAME: 1,
        TABLE: 1, THEAD: 1, TBODY: 1, TFOOT: 1, TR: 1, TD: 1, TH: 1, UL: 1, OL: 1, LI: 1,
        INPUT: 1, BUTTON: 1, SELECT: 1, TEXTAREA: 1, OPTION: 1, LABEL: 1, PRE: 1, CODE: 1
    };
    var capObserver = null;
    var capRejected = typeof window.WeakSet === 'function' ? new WeakSet() : null;
    var resizeTimer = 0;

    function colorAlpha(value) {
        if (!value || value === 'transparent') return 0;
        var m = /rgba?\(([^)]+)\)/i.exec(value);
        if (!m) return 1;
        var parts = m[1].split(/[\s,\/]+/).filter(function (p) { return p !== ''; });
        if (parts.length < 4) return 1;
        var a = parts[3];
        return a.indexOf('%') > -1 ? parseFloat(a) / 100 : parseFloat(a);
    }

    function isFramedBox(el, cs) {
        if (cs.position === 'fixed' || cs.position === 'sticky' || cs.position === 'absolute') return false;
        if (cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0 && !el.classList.contains('observe-in')) return false;
        if (el.offsetWidth < CAP_MIN_WIDTH || el.offsetHeight < CAP_MIN_HEIGHT) return false;
        var filled = colorAlpha(cs.backgroundColor) > 0.05 || (cs.backgroundImage && cs.backgroundImage !== 'none');
        if (!filled) return false;
        var bordered = parseFloat(cs.borderTopWidth) >= 0.5 && cs.borderTopStyle !== 'none' && cs.borderTopStyle !== 'hidden' && colorAlpha(cs.borderTopColor) > 0.02;
        var shadowed = !!cs.boxShadow && cs.boxShadow !== 'none';
        var rounded = (parseFloat(cs.borderTopLeftRadius) || 0) >= 6;
        return bordered || shadowed || rounded;
    }

    function collectHosts(root, depth, out) {
        for (var el = root.firstElementChild; el; el = el.nextElementSibling) {
            if (out.length >= CAP_MAX_HOSTS) return;
            if (SKIP_TAGS[el.tagName.toUpperCase()]) continue;
            if (el.classList.contains('fx-snow') || el.classList.contains('fx-snowcap')) continue;
            if (el.hidden) continue;
            var cs = window.getComputedStyle(el);
            if (cs.display === 'none') continue;
            if (cs.position === 'fixed' || cs.position === 'absolute' || cs.position === 'sticky') continue;
            if (isFramedBox(el, cs)) {
                out.push({ el: el, cs: cs });
                continue;
            }
            if (depth < CAP_MAX_DEPTH) collectHosts(el, depth + 1, out);
        }
    }

    function findHosts() {
        var out = [];
        var roots = document.querySelectorAll(CAP_ROOTS);
        for (var i = 0; i < roots.length && out.length < CAP_MAX_HOSTS; i++) {
            collectHosts(roots[i], 0, out);
        }
        return out;
    }

    function isScroller(cs) {
        return /(auto|scroll|overlay)/.test(cs.overflowX + ' ' + cs.overflowY);
    }

    function isClipped(cs) {
        return /(hidden|clip)/.test(cs.overflowX + ' ' + cs.overflowY) || /paint|strict|content/.test(cs.contain || '');
    }

    function paints(cs) {
        return colorAlpha(cs.backgroundColor) > 0.01
            || (cs.backgroundImage && cs.backgroundImage !== 'none')
            || (cs.boxShadow && cs.boxShadow !== 'none')
            || (parseFloat(cs.borderTopWidth) > 0 && colorAlpha(cs.borderTopColor) > 0.01);
    }

    function boxNeedsClip(left, top, width, height, cw, ch, radius, cs) {
        if (!isFinite(left) || !isFinite(top) || !isFinite(width) || !isFinite(height)) return true;
        if (cs.transform && cs.transform !== 'none') return true;
        if (cs.filter && cs.filter !== 'none') return true;
        if (left < -0.5 || top < -0.5 || left + width > cw + 0.5 || top + height > ch + 0.5) return true;
        if (!paints(cs) || radius <= 0) return false;
        var nearLeft = left < radius;
        var nearRight = left + width > cw - radius;
        var nearTop = top < radius;
        var nearBottom = top + height > ch - radius;
        return (nearTop || nearBottom) && (nearLeft || nearRight);
    }

    function decorNeedsClip(host, cs) {
        var cw = host.clientWidth;
        var ch = host.clientHeight;
        var radius = Math.max(0, (parseFloat(cs.borderTopLeftRadius) || 0) - (parseFloat(cs.borderTopWidth) || 0));
        var pseudos = ['::before', '::after'];
        for (var i = 0; i < pseudos.length; i++) {
            var pcs = window.getComputedStyle(host, pseudos[i]);
            if (!pcs || pcs.display === 'none') continue;
            if (pcs.content === 'none' || pcs.content === 'normal' || pcs.content === '') continue;
            if (pcs.position === 'fixed') return true;
            if (pcs.position !== 'absolute') continue;
            if (boxNeedsClip(parseFloat(pcs.left), parseFloat(pcs.top), parseFloat(pcs.width), parseFloat(pcs.height), cw, ch, radius, pcs)) return true;
        }
        if (cs.position === 'static') return false;
        var hr = host.getBoundingClientRect();
        var originX = hr.left + (parseFloat(cs.borderLeftWidth) || 0);
        var originY = hr.top + (parseFloat(cs.borderTopWidth) || 0);
        var nodes = host.getElementsByTagName('*');
        var limit = Math.min(nodes.length, CAP_SCAN_LIMIT);
        for (var n = 0; n < limit; n++) {
            var node = nodes[n];
            if (node.offsetParent !== host) continue;
            var ncs = window.getComputedStyle(node);
            if (ncs.position !== 'absolute') continue;
            var r = node.getBoundingClientRect();
            if (r.width === 0 && r.height === 0) continue;
            if (boxNeedsClip(r.left - originX, r.top - originY, r.width, r.height, cw, ch, radius, ncs)) return true;
        }
        return false;
    }

    function staticHostIsSafe(host) {
        var nodes = host.getElementsByTagName('*');
        var limit = Math.min(nodes.length, CAP_SCAN_LIMIT);
        for (var i = 0; i < limit; i++) {
            var node = nodes[i];
            var op = node.offsetParent;
            if (op && op !== host && host.contains(op)) continue;
            if (window.getComputedStyle(node).position !== 'absolute') continue;
            if (op) return false;
            var anchored = false;
            for (var up = node.parentElement; up && up !== host; up = up.parentElement) {
                if (window.getComputedStyle(up).position !== 'static') { anchored = true; break; }
            }
            if (!anchored) return false;
        }
        return true;
    }

    function spaceAbove(host) {
        var top = host.getBoundingClientRect().top;
        var el = host;
        for (var guard = 0; el && guard < 8; guard++) {
            for (var prev = el.previousElementSibling; prev; prev = prev.previousElementSibling) {
                if (prev.offsetWidth === 0 && prev.offsetHeight === 0) continue;
                var r = prev.getBoundingClientRect();
                if (r.height === 0) continue;
                if (r.bottom <= top + 1) return Math.max(0, top - r.bottom);
            }
            el = el.parentElement;
            if (!el || el === document.body) break;
            var pr = el.getBoundingClientRect();
            if (top - pr.top > 1) return Math.max(0, top - pr.top);
        }
        return 40;
    }

    function capSpan(cls) {
        var el = document.createElement('span');
        el.className = cls;
        return el;
    }

    function boxSnapshot(el) {
        if (!el) return '';
        var c = window.getComputedStyle(el);
        var a = window.getComputedStyle(el, '::after');
        var b = window.getComputedStyle(el, '::before');
        return [
            c.display, c.marginTop, c.marginBottom, c.paddingTop, c.paddingBottom,
            c.borderTopWidth, c.borderTopStyle, c.borderBottomWidth, c.borderBottomStyle,
            a.content, a.display, b.content, b.display
        ].join('|');
    }

    function childrenSnapshot(list) {
        var out = [];
        for (var i = 0; i < list.length; i++) out.push(boxSnapshot(list[i]));
        return out.join('#');
    }

    function edgeChildren(host, fromEnd, count) {
        var list = [];
        var el = fromEnd ? host.lastElementChild : host.firstElementChild;
        while (el && list.length < count) {
            if (!el.classList.contains('fx-snowcap')) list.push(el);
            el = fromEnd ? el.previousElementSibling : el.nextElementSibling;
        }
        return list;
    }

    function placeCap(host, cap) {
        var tail = edgeChildren(host, true, 2);
        var tailBefore = childrenSnapshot(tail);
        host.appendChild(cap);
        if (childrenSnapshot(tail) === tailBefore) return true;
        host.removeChild(cap);
        var head = edgeChildren(host, false, 6);
        var headBefore = childrenSnapshot(head);
        host.insertBefore(cap, host.firstElementChild);
        if (childrenSnapshot(head) === headBefore) return true;
        host.removeChild(cap);
        return false;
    }

    function roundEdgeChild(host, cs, child, top) {
        if (!child || child.classList.contains('fx-snowcap')) return;
        var hr = host.getBoundingClientRect();
        var cr = child.getBoundingClientRect();
        var gap = top
            ? cr.top - hr.top - (parseFloat(cs.borderTopWidth) || 0)
            : hr.bottom - (parseFloat(cs.borderBottomWidth) || 0) - cr.bottom;
        if (gap > 1) return;
        var ccs = window.getComputedStyle(child);
        if (ccs.position === 'absolute' || ccs.position === 'fixed') return;
        if (!paints(ccs)) return;
        child.classList.add(top ? CAP_ROUND_CLASS : CAP_ROUND_BOTTOM_CLASS);
    }

    function clearHost(host) {
        host.classList.remove(CAP_HOST_CLASS);
        host.classList.remove(CAP_LIFT_CLASS);
        var rounded = host.querySelectorAll(':scope > .' + CAP_ROUND_CLASS + ', :scope > .' + CAP_ROUND_BOTTOM_CLASS);
        for (var i = 0; i < rounded.length; i++) {
            rounded[i].classList.remove(CAP_ROUND_CLASS);
            rounded[i].classList.remove(CAP_ROUND_BOTTOM_CLASS);
        }
    }

    function makeCap(entry, lite, still, landerMax) {
        var host = entry.el;
        var cs = entry.cs;
        if (isScroller(cs)) return false;
        if (cs.position === 'static' && !staticHostIsSafe(host)) return false;

        var clipped = isClipped(cs);
        var inset = /paint|strict|content/.test(cs.contain || '') || (clipped && decorNeedsClip(host, cs));

        var radius = parseFloat(cs.borderTopLeftRadius) || 0;
        var gap = inset ? 0 : spaceAbove(host);
        var fall = Math.min(36, Math.max(0, gap - 2));
        var maxH = inset ? 6 : Math.max(3, Math.min(8, gap));

        var cap = capSpan(inset ? 'fx-snowcap fx-snowcap--inset' : 'fx-snowcap');
        cap.setAttribute('aria-hidden', 'true');
        cap.style.setProperty('--fx-cap-r', Math.max(10, Math.min(radius, 28)).toFixed(1) + 'px');
        cap.style.setProperty('--fx-fall', fall.toFixed(1) + 'px');
        cap.appendChild(capSpan('fx-snowcap__base'));

        var width = host.offsetWidth;
        var patchCount = Math.max(2, Math.min(lite ? 3 : 7, Math.round(width / 110)));
        var landerCount = (still || inset || fall < 10) ? 0 : Math.min(landerMax, patchCount);
        var patches = [];
        for (var i = 0; i < patchCount; i++) {
            var patch = capSpan('fx-snowcap__patch');
            var duration = rand(48, 90);
            var hMin = Math.min(3, maxH);
            var spec = {
                p: ((i + rand(0.15, 0.85)) / patchCount).toFixed(3),
                w: (lite ? rand(16, 34) : rand(18, 46)).toFixed(1) + 'px',
                h: rand(hMin, maxH).toFixed(1) + 'px'
            };
            patch.style.setProperty('--fx-p', spec.p);
            patch.style.setProperty('--fx-w', spec.w);
            patch.style.setProperty('--fx-h', spec.h);
            patch.style.setProperty('--fx-d', duration.toFixed(2) + 's');
            patch.style.setProperty('--fx-delay', (-rand(0, duration)).toFixed(2) + 's');
            patches.push(spec);
            cap.appendChild(patch);
        }

        for (var j = 0; j < landerCount; j++) {
            var target = patches[(j * 2 + 1) % patchCount];
            var lander = capSpan('fx-snowcap__lander');
            var cycle = rand(12, 20);
            lander.style.setProperty('--fx-p', target.p);
            lander.style.setProperty('--fx-w', target.w);
            lander.style.setProperty('--fx-h', target.h);
            lander.style.setProperty('--fx-s', rand(3, 4.5).toFixed(2) + 'px');
            lander.style.setProperty('--fx-dx', rand(-6, 6).toFixed(1) + 'px');
            lander.style.setProperty('--fx-d', cycle.toFixed(2) + 's');
            lander.style.setProperty('--fx-delay', (-rand(0, cycle)).toFixed(2) + 's');
            cap.appendChild(lander);
        }

        var lift = clipped && !inset;
        host.classList.add(CAP_HOST_CLASS);
        if (lift) {
            host.classList.add(CAP_LIFT_CLASS);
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
        var caps = document.querySelectorAll('.' + CAP_HOST_CLASS + ' > .fx-snowcap');
        for (var i = 0; i < caps.length; i++) {
            var host = caps[i].parentNode;
            host.removeChild(caps[i]);
            clearHost(host);
        }
    }

    function ensureObserver() {
        if (capObserver || typeof window.IntersectionObserver !== 'function') return;
        capObserver = new IntersectionObserver(function (entries) {
            for (var i = 0; i < entries.length; i++) {
                var cap = entries[i].target.querySelector(':scope > .fx-snowcap');
                if (!cap) continue;
                if (entries[i].isIntersecting) cap.classList.remove('fx-snowcap--idle');
                else cap.classList.add('fx-snowcap--idle');
            }
        }, { rootMargin: '80px 0px' });
    }

    function renderCaps() {
        if (!document.body) return;
        var lite = !!(narrowMq && narrowMq.matches);
        var still = !!(reduceMq && reduceMq.matches);
        if (!still) ensureObserver();
        var existing = document.querySelectorAll('.' + CAP_HOST_CLASS + ' > .fx-snowcap').length;
        var hosts = findHosts();
        var fresh = [];
        for (var i = 0; i < hosts.length; i++) {
            var el = hosts[i].el;
            if (capRejected && capRejected.has(el)) continue;
            if (el.classList.contains(CAP_HOST_CLASS)) {
                if (el.querySelector(':scope > .fx-snowcap')) continue;
                clearHost(el);
            }
            fresh.push(hosts[i]);
        }
        var room = Math.max(0, CAP_MAX_HOSTS - existing);
        fresh = fresh.slice(0, room);
        if (!fresh.length) return;
        var total = existing + fresh.length;
        var landerMax = Math.max(1, Math.min(lite ? 1 : 3, Math.floor(CAP_LANDER_BUDGET / total)));
        for (var k = 0; k < fresh.length; k++) {
            if (!makeCap(fresh[k], lite, still, landerMax) && capRejected) capRejected.add(fresh[k].el);
        }
    }

    function pointerSelectors() {
        var found = [];
        var seen = {};
        function addSelector(sel) {
            sel = sel.trim();
            if (!sel || seen[sel]) return;
            seen[sel] = 1;
            if (/::|:(before|after|first-line|first-letter|placeholder|selection|marker)\b|::-webkit/i.test(sel)) return;
            try {
                document.querySelector(':where(' + sel + ')');
            } catch (e) {
                return;
            }
            found.push(sel);
        }
        function walk(rules) {
            if (!rules) return;
            for (var i = 0; i < rules.length; i++) {
                var rule = rules[i];
                if (rule.cssRules && !rule.selectorText) {
                    walk(rule.cssRules);
                    continue;
                }
                if (!rule.selectorText || !rule.style) continue;
                if (String(rule.style.getPropertyValue('cursor')).trim() !== 'pointer') continue;
                var whole = rule.selectorText;
                if (!/::|:(before|after)\b/i.test(whole)) {
                    addSelector(whole);
                } else {
                    var parts = whole.split(',');
                    for (var p = 0; p < parts.length; p++) addSelector(parts[p]);
                }
            }
        }
        var sheets = document.styleSheets;
        for (var s = 0; s < sheets.length; s++) {
            var sheet = sheets[s];
            if (sheet.ownerNode && sheet.ownerNode.id === CURSOR_STYLE_ID) continue;
            var rules = null;
            try { rules = sheet.cssRules; } catch (e) { rules = null; }
            walk(rules);
        }
        return found;
    }

    function cursorBase() {
        var links = document.querySelectorAll('link[rel="stylesheet"][href*="seasonal.css"]');
        var href = links.length ? links[0].href : '';
        if (!href) return '';
        return href.replace(/css\/seasonal\.css.*$/, 'img/');
    }

    function renderCursorMap() {
        if (!document.body) return;
        var base = cursorBase();
        if (!base) return;
        var list = pointerSelectors();
        var style = document.getElementById(CURSOR_STYLE_ID);
        if (!list.length) {
            if (style && style.parentNode) style.parentNode.removeChild(style);
            return;
        }
        var group = ':where(' + list.join(', ') + ')';
        var hover = 'url("' + base + 'xmas-tree-cursor-hover.svg") 12 1, pointer';
        var css = '@media (any-hover: hover) and (any-pointer: fine) { :where(html) ' + group + ', :where(html) ' + group + ' :where(*) { cursor: ' + hover + ' !important; } }';
        if (!style) {
            style = document.createElement('style');
            style.id = CURSOR_STYLE_ID;
        }
        if (style.textContent !== css) style.textContent = css;
        document.body.appendChild(style);
    }

    function refresh() {
        render();
        removeCaps();
        if (capRejected) capRejected = new WeakSet();
        renderCaps();
    }

    function scheduleCaps() {
        if (resizeTimer) clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
            resizeTimer = 0;
            renderCaps();
        }, 400);
    }

    function watch(mq, handler) {
        if (!mq) return;
        if (typeof mq.addEventListener === 'function') {
            mq.addEventListener('change', handler);
        } else if (typeof mq.addListener === 'function') {
            mq.addListener(handler);
        }
    }

    function onLoad() {
        renderCaps();
        renderCursorMap();
    }

    function init() {
        render();
        renderCaps();
        renderCursorMap();
        watch(reduceMq, refresh);
        watch(narrowMq, refresh);
        watch(fineMq, renderCursorMap);
        window.addEventListener('load', onLoad);
        window.addEventListener('resize', scheduleCaps);
        document.addEventListener('click', scheduleCaps, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
