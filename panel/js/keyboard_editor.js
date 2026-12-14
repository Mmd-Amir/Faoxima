(function () {
    'use strict';


    var rows = [];
    var saveTimer = null;
    var dragSrc = null;
    var editing = null;

    var textbotMap = {};
    var primaryKeys = [];
    var customMenuEnabled = false;
    var customMenuError = '';

    var rowsEl, modalEl, modalSelectEl, modalCustomWrapEl, modalCustomTextEl,
        modalColorEls, toastEl, formEl, modalTitleText,
        kindEls, builtinWrapEl, builtinErrorEl, linkWrapEl, linkLabelEl, linkUrlEl, linkErrorEl, rowWrapEl, rowSelectEl,
        routesModalEl, routesListEl, routesSearchEl, routesNavEl;

    var routeData = { bot: '', areas: {}, items: [], unavailable: {}, reasons: {}, lists: {} };
    var csrfToken = '';
    var mode = 'builtin';
    var STYLES = ['none', 'primary', 'success', 'danger'];
    var LINK_ID = /^lnk_[a-f0-9]{8,16}$/;
    var LABEL_MAX = 64;
    var URL_MAX = 512;
    var ROW_MAX = 8;
    var TOTAL_MAX = 100;


    var CUSTOM_OPT = '__custom__';


    document.addEventListener('DOMContentLoaded', function () {
        rowsEl            = document.getElementById('kb-rows');
        modalEl           = document.getElementById('kb-modal');
        modalSelectEl     = document.getElementById('kb-edit-select');
        modalCustomWrapEl = document.getElementById('kb-custom-wrap');
        modalCustomTextEl = document.getElementById('kb-edit-text');
        toastEl           = document.getElementById('kb-toast');
        formEl            = document.getElementById('kb-edit-form');
        modalTitleText    = document.getElementById('kb-modal-title-text');
        modalColorEls     = document.querySelectorAll('input[name="kb-color"]');
        kindEls           = document.querySelectorAll('input[name="kb-kind"]');
        builtinWrapEl     = document.getElementById('kb-builtin-wrap');
        builtinErrorEl    = document.getElementById('kb-builtin-error');
        linkWrapEl        = document.getElementById('kb-link-wrap');
        linkLabelEl       = document.getElementById('kb-link-label');
        linkUrlEl         = document.getElementById('kb-link-url');
        linkErrorEl       = document.getElementById('kb-link-error');
        rowWrapEl         = document.getElementById('kb-row-wrap');
        rowSelectEl       = document.getElementById('kb-row-select');
        routesModalEl     = document.getElementById('kb-routes-modal');
        routesListEl      = document.getElementById('kb-routes-list');
        routesSearchEl    = document.getElementById('kb-routes-search');
        routesNavEl       = document.getElementById('kb-routes-nav');

        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

        try {
            var initialEl = document.getElementById('kb-initial');
            customMenuEnabled = initialEl.dataset.customMenuEnabled === '1';
            customMenuError = initialEl.dataset.customMenuError || '';
            var initial = JSON.parse(initialEl.textContent || '{}');
            rows = Array.isArray(initial.keyboard) ? initial.keyboard : [];
            rows = rows.map(function (row) {
                if (!Array.isArray(row)) return [];
                return row.map(normalizeButton);
            });
        } catch (e) { rows = []; }

        try {
            var routesEl = document.getElementById('kb-routes');
            var parsedRoutes = routesEl ? JSON.parse(routesEl.textContent || '{}') : {};
            if (parsedRoutes && typeof parsedRoutes === 'object') {
                routeData = {
                    bot: String(parsedRoutes.bot || ''),
                    areas: parsedRoutes.areas || {},
                    items: Array.isArray(parsedRoutes.items) ? parsedRoutes.items : [],
                    unavailable: parsedRoutes.unavailable || {},
                    reasons: parsedRoutes.reasons || {},
                    lists: parsedRoutes.lists || {}
                };
            }
        } catch (e) {}

        try {
            textbotMap = JSON.parse(document.getElementById('kb-textbot').textContent || '{}');
            if (typeof textbotMap !== 'object' || textbotMap === null) textbotMap = {};
        } catch (e) { textbotMap = {}; }

        try {
            primaryKeys = JSON.parse(document.getElementById('kb-primary-keys').textContent || '[]');
            if (!Array.isArray(primaryKeys)) primaryKeys = [];
        } catch (e) { primaryKeys = []; }

        populateSelect();
        render();


        document.getElementById('kb-add-row').addEventListener('click', function () {
            rows.push([]);
            render();
            scheduleSave();
        });


        document.getElementById('kb-cancel').addEventListener('click', closeModal);
        document.getElementById('kb-save').addEventListener('click', function (ev) {
            ev.preventDefault();
            commitEdit();
        });
        modalEl.addEventListener('click', function (ev) {
            if (ev.target === modalEl) closeModal();
        });
        formEl.addEventListener('submit', function (ev) {
            ev.preventDefault();
            commitEdit();
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && modalEl.classList.contains('open')) closeModal();
        });
        modalSelectEl.addEventListener('change', function () {

            modalCustomWrapEl.style.display = (modalSelectEl.value === CUSTOM_OPT) ? 'block' : 'none';
            if (modalSelectEl.value === CUSTOM_OPT) {
                setTimeout(function () { modalCustomTextEl.focus(); }, 50);
            }
        });

        kindEls.forEach(function (r) {
            r.addEventListener('change', function () { if (r.checked) setMode(r.value); });
        });

        var saveRetry = document.getElementById('kb-save-retry');
        if (saveRetry) saveRetry.addEventListener('click', function () { doSave(true); });

        var routesOpen = document.getElementById('kb-routes-open');
        if (routesOpen) routesOpen.addEventListener('click', openRoutes);
        var routesClose = document.getElementById('kb-routes-close');
        if (routesClose) routesClose.addEventListener('click', closeRoutes);
        routesModalEl.addEventListener('click', function (ev) {
            if (ev.target === routesModalEl) closeRoutes();
        });
        routesSearchEl.addEventListener('input', function () { renderRoutes(true); });
        routesNavEl.addEventListener('click', function (ev) {
            var filter = ev.target.closest('[data-route-area]');
            if (!filter) return;
            routeArea = filter.getAttribute('data-route-area');
            renderRoutes(true);
        });
        routesListEl.addEventListener('click', onRoutesClick);
        routesListEl.addEventListener('change', onRoutesChange);
        routesListEl.addEventListener('input', onRoutesInput);
        routesModalEl.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') {
                ev.preventDefault();
                closeRoutes();
            } else if (ev.key === 'Tab') {
                var controls = routesModalEl.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled)');
                var first = controls[0];
                var last = controls[controls.length - 1];
                if ((ev.shiftKey && document.activeElement === first) || (!ev.shiftKey && document.activeElement === last)) {
                    ev.preventDefault();
                    (ev.shiftKey ? last : first).focus();
                }
            }
        });
    });


    function normalizeButton(btn) {
        if (typeof btn === 'string') return { text: btn };
        if (btn && typeof btn === 'object') {
            if (btn.type === 'link') {
                var link = {
                    text: LINK_ID.test(String(btn.text || '')) ? String(btn.text) : newLinkId(),
                    type: 'link',
                    label: String(btn.label || ''),
                    url: String(btn.url || '')
                };
                if (btn.style && STYLES.indexOf(btn.style) !== -1) link.style = btn.style;
                return link;
            }
            var out = { text: String(btn.text || '') };
            if (btn.style && STYLES.indexOf(btn.style) !== -1) {
                out.style = btn.style;
            }
            return out;
        }
        return { text: '' };
    }

    function newLinkId() {
        var bytes = new Uint8Array(5);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
        }
        var hex = '';
        for (var j = 0; j < bytes.length; j++) hex += ('0' + bytes[j].toString(16)).slice(-2);
        return 'lnk_' + hex;
    }

    function validateLink(label, url) {
        if (!label || label.length > LABEL_MAX || /[\u0000-\u001f\u007f]/.test(label)) return 'نام دکمه باید بین ۱ تا ۶۴ نویسه و تک‌خطی باشد.';
        if (/^(lnk_|text_)/i.test(label)) return 'نام دکمه نمی‌تواند با text_ یا lnk_ شروع شود.';
        if (!url || url.length > URL_MAX || /\s/.test(url)) return 'آدرس لینک را کامل و بدون فاصله وارد کنید.';
        var parsed;
        try { parsed = new URL(url); } catch (e) { return 'آدرس لینک معتبر نیست.'; }
        if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') return 'فقط آدرس‌های http و https مجاز هستند.';
        if (!parsed.hostname || parsed.hostname.indexOf('.') === -1 || parsed.username || parsed.password) return 'آدرس لینک معتبر نیست.';
        return '';
    }

    function labelConflict(label, ignoreId) {
        var wanted = normalizeLabel(label);
        for (var i = 0; i < rows.length; i++) {
            for (var j = 0; j < rows[i].length; j++) {
                var b = rows[i][j];
                if (b.type === 'link') {
                    if (b.text !== ignoreId && normalizeLabel(b.label) === wanted) return true;
                } else if (normalizeLabel(resolveLabel(b.text)) === wanted) {
                    return true;
                }
            }
        }
        return false;
    }

    function normalizeLabel(s) {
        return String(s || '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    function totalButtons() {
        return rows.reduce(function (sum, r) { return sum + r.length; }, 0);
    }


    function populateSelect() {
        modalSelectEl.innerHTML = '';


        if (primaryKeys.length > 0) {
            var grpA = document.createElement('optgroup');
            grpA.label = 'دکمه‌های اصلی ربات';
            primaryKeys.forEach(function (k) {
                if (textbotMap[k]) grpA.appendChild(makeOption(k, textbotMap[k]));
            });
            if (grpA.children.length) modalSelectEl.appendChild(grpA);
        }
    }
    function makeOption(key, label) {
        var o = document.createElement('option');
        o.value = key;
        o.textContent = label + '   —   ' + key;
        return o;
    }


    function render() {
        if (rows.length === 0) {
            rowsEl.innerHTML = ''
                + '<div class="kb-empty">'
                + iconSvg('keyboard', 'svg-icon svg-2xl')
                + '<div>هنوز هیچ ردیفی اضافه نشده.</div>'
                + '<div style="font-size:12px;margin-top:4px;">روی «افزودن ردیف جدید» کلیک کنید تا شروع کنید.</div>'
                + '</div>';
            return;
        }

        var html = '';
        for (var i = 0; i < rows.length; i++) {
            html += renderRow(i, rows[i]);
        }
        rowsEl.innerHTML = html;
        wireRowEvents();
    }

    function renderRow(rowIdx, row) {
        var btnsHtml = '';
        for (var j = 0; j < row.length; j++) {
            btnsHtml += renderBtn(rowIdx, j, row[j]);
        }
        btnsHtml += ''
            + '<button class="kb-add-btn" data-action="add-btn" data-row="' + rowIdx + '" type="button">'
            +   iconSvg('plus', 'svg-icon svg-sm')
            +   '<span>افزودن دکمه</span>'
            + '</button>';

        return ''
          + '<div class="kb-row" data-row="' + rowIdx + '" draggable="true">'
          +   '<div class="kb-row__handle" data-action="row-handle" title="کشیدن برای جابجایی ردیف">'
          +     iconSvg('grip-vertical', 'svg-icon svg-md')
          +   '</div>'
          +   '<div class="kb-row__btns">' + btnsHtml + '</div>'
          +   '<div class="kb-row__actions">'
          +     '<button class="kb-icon-btn danger" data-action="delete-row" data-row="' + rowIdx + '" type="button" title="حذف ردیف" aria-label="حذف ردیف">'
          +       iconSvg('trash', 'svg-icon svg-sm')
          +     '</button>'
          +   '</div>'
          + '</div>';
    }

    function renderBtn(rowIdx, btnIdx, btn) {
        var styleAttr = btn.style ? ' data-style="' + escapeHtml(btn.style) + '"' : '';
        var isLink = btn.type === 'link';
        var label = isLink ? (btn.label || '(خالی)') : resolveLabel(btn.text);
        var linkAttr = isLink ? ' data-kind="link" title="' + escapeHtml(btn.url || '') + '"' : '';
        return ''
          + '<button class="kb-btn" data-action="edit-btn" data-row="' + rowIdx + '" data-btn="' + btnIdx + '" type="button" draggable="true"' + styleAttr + linkAttr + '>'
          +   (isLink ? iconSvg('link', 'svg-icon svg-sm') : '')
          +   '<span class="kb-btn__label">' + escapeHtml(label) + '</span>'
          +   '<span class="kb-btn__remove" data-action="delete-btn" data-row="' + rowIdx + '" data-btn="' + btnIdx + '" role="button" tabindex="0" title="حذف">'
          +     iconSvg('xmark', 'svg-icon')
          +   '</span>'
          + '</button>';
    }

    function resolveLabel(text) {
        if (!text) return '(خالی)';
        if (Object.prototype.hasOwnProperty.call(textbotMap, text)) {
            return textbotMap[text];
        }
        return text;
    }


    function wireRowEvents() {
        rowsEl.onclick = function (ev) {
            var t = ev.target.closest('[data-action]');
            if (!t) return;
            var action = t.dataset.action;
            var rowIdx = t.dataset.row != null ? parseInt(t.dataset.row, 10) : null;
            var btnIdx = t.dataset.btn != null ? parseInt(t.dataset.btn, 10) : null;

            if (action === 'delete-btn') {
                ev.stopPropagation();
                rows[rowIdx].splice(btnIdx, 1);
                render();
                scheduleSave();
            } else if (action === 'delete-row') {
                if (rows[rowIdx].length === 0 || confirm('این ردیف و دکمه‌هایش حذف شود؟')) {
                    rows.splice(rowIdx, 1);
                    render();
                    scheduleSave();
                }
            } else if (action === 'add-btn') {
                openModal(rowIdx, null);
            } else if (action === 'edit-btn') {
                openModal(rowIdx, btnIdx);
            }
        };


        var rowEls = rowsEl.querySelectorAll('.kb-row');
        rowEls.forEach(function (el) {
            el.addEventListener('dragstart', function (ev) {
                if (ev.target.closest('.kb-btn')) return;
                dragSrc = { type: 'row', rowIdx: parseInt(el.dataset.row, 10) };
                el.classList.add('dragging');
                try { ev.dataTransfer.effectAllowed = 'move'; ev.dataTransfer.setData('text/plain', el.dataset.row); } catch (e) {}
            });
            el.addEventListener('dragend', function () {
                el.classList.remove('dragging');
                rowsEl.querySelectorAll('.drag-over').forEach(function (e) { e.classList.remove('drag-over'); });
                dragSrc = null;
            });
            el.addEventListener('dragover', function (ev) {
                if (!dragSrc) return;
                ev.preventDefault();
                if (dragSrc.type === 'row') el.classList.add('drag-over');
            });
            el.addEventListener('dragleave', function () { el.classList.remove('drag-over'); });
            el.addEventListener('drop', function (ev) {
                ev.preventDefault();
                el.classList.remove('drag-over');
                if (!dragSrc) return;
                var targetIdx = parseInt(el.dataset.row, 10);
                if (dragSrc.type === 'row' && dragSrc.rowIdx !== targetIdx) {
                    var moved = rows.splice(dragSrc.rowIdx, 1)[0];
                    rows.splice(targetIdx, 0, moved);
                    render();
                    scheduleSave();
                } else if (dragSrc.type === 'btn') {
                    var btn = rows[dragSrc.rowIdx].splice(dragSrc.btnIdx, 1)[0];
                    rows[targetIdx].push(btn);
                    render();
                    scheduleSave();
                }
            });
        });


        var btnEls = rowsEl.querySelectorAll('.kb-btn');
        btnEls.forEach(function (b) {
            b.addEventListener('dragstart', function (ev) {
                ev.stopPropagation();
                dragSrc = { type: 'btn', rowIdx: parseInt(b.dataset.row, 10), btnIdx: parseInt(b.dataset.btn, 10) };
                b.classList.add('dragging');
                try { ev.dataTransfer.effectAllowed = 'move'; ev.dataTransfer.setData('text/plain', 'btn'); } catch (e) {}
            });
            b.addEventListener('dragend', function () { b.classList.remove('dragging'); dragSrc = null; });
            b.addEventListener('dragover', function (ev) {
                if (!dragSrc || dragSrc.type !== 'btn') return;
                ev.preventDefault(); ev.stopPropagation();
            });
            b.addEventListener('drop', function (ev) {
                if (!dragSrc || dragSrc.type !== 'btn') return;
                ev.preventDefault(); ev.stopPropagation();
                var dr = parseInt(b.dataset.row, 10);
                var dbi = parseInt(b.dataset.btn, 10);
                if (dragSrc.rowIdx === dr && dragSrc.btnIdx === dbi) return;
                var moved = rows[dragSrc.rowIdx].splice(dragSrc.btnIdx, 1)[0];
                var targetIdx = dbi;
                if (dragSrc.rowIdx === dr && dragSrc.btnIdx < dbi) targetIdx -= 1;
                rows[dr].splice(targetIdx, 0, moved);
                render();
                scheduleSave();
            });
        });

        bindPointerDrag(rowsEl);
    }

    function bindPointerDrag(rowsEl) {
        rowsEl.querySelectorAll('.kb-btn').forEach(function (b) {
            b.addEventListener('pointerdown', function (ev) { startPointerDrag(ev, rowsEl, b, 'btn'); });
        });
        rowsEl.querySelectorAll('.kb-row__handle').forEach(function (h) {
            h.addEventListener('pointerdown', function (ev) { startPointerDrag(ev, rowsEl, h.closest('.kb-row'), 'row'); });
        });
    }

    function startPointerDrag(ev, rowsEl, el, type) {
        if (ev.pointerType === 'mouse') return;
        if (ev.target.closest('.kb-btn__remove')) return;
        if (!el) return;
        var startX = ev.clientX, startY = ev.clientY, pointerId = ev.pointerId;
        var active = false, ghost = null, lastTarget = null;
        var src = (type === 'row')
            ? { type: 'row', rowIdx: parseInt(el.dataset.row, 10) }
            : { type: 'btn', rowIdx: parseInt(el.dataset.row, 10), btnIdx: parseInt(el.dataset.btn, 10) };
        function cleanup() {
            document.removeEventListener('pointermove', onMove);
            document.removeEventListener('pointerup', onUp);
            document.removeEventListener('pointercancel', onUp);
            el.classList.remove('dragging');
            if (ghost) { ghost.remove(); ghost = null; }
            if (lastTarget) { lastTarget.classList.remove('drag-over'); lastTarget = null; }
        }
        function begin() {
            if (active) return;
            active = true;
            el.classList.add('dragging');
            if (navigator.vibrate) { try { navigator.vibrate(12); } catch (e) {} }
            ghost = el.cloneNode(true);
            ghost.classList.add('kb-drag-ghost');
            ghost.style.cssText += ';position:fixed;z-index:5000;pointer-events:none;opacity:.92;margin:0;width:' + el.offsetWidth + 'px;box-shadow:0 12px 30px rgba(0,0,0,.4);transform:rotate(1.5deg);';
            document.body.appendChild(ghost);
            moveGhost(startX, startY);
        }
        function moveGhost(x, y) {
            if (!ghost) return;
            ghost.style.left = (x - ghost.offsetWidth / 2) + 'px';
            ghost.style.top = (y - 20) + 'px';
        }
        function highlight(x, y) {
            if (ghost) ghost.style.visibility = 'hidden';
            var under = document.elementFromPoint(x, y);
            if (ghost) ghost.style.visibility = '';
            if (lastTarget) { lastTarget.classList.remove('drag-over'); lastTarget = null; }
            if (!under) return;
            var t = (src.type === 'btn') ? (under.closest('.kb-btn') || under.closest('.kb-row')) : under.closest('.kb-row');
            if (t) { t.classList.add('drag-over'); lastTarget = t; }
        }
        function onMove(e) {
            if (e.pointerId !== pointerId) return;
            if (!active) {
                if (Math.abs(e.clientX - startX) + Math.abs(e.clientY - startY) <= 8) return;
                begin();
            }
            e.preventDefault();
            moveGhost(e.clientX, e.clientY);
            highlight(e.clientX, e.clientY);
        }
        function onUp(e) {
            if (e.pointerId !== pointerId) return;
            var target = lastTarget, wasActive = active;
            cleanup();
            if (wasActive) {
                var swallow = function (ce) { ce.stopPropagation(); ce.preventDefault(); document.removeEventListener('click', swallow, true); };
                document.addEventListener('click', swallow, true);
                setTimeout(function () { document.removeEventListener('click', swallow, true); }, 350);
            }
            if (!wasActive || !target) return;
            if (src.type === 'row') {
                var ti = parseInt(target.dataset.row, 10);
                if (!isNaN(ti) && ti !== src.rowIdx) {
                    var movedRow = rows.splice(src.rowIdx, 1)[0];
                    rows.splice(ti, 0, movedRow);
                    render(); scheduleSave();
                }
            } else {
                if (target.classList.contains('kb-btn')) {
                    var dr = parseInt(target.dataset.row, 10), dbi = parseInt(target.dataset.btn, 10);
                    if (!(dr === src.rowIdx && dbi === src.btnIdx)) {
                        var movedBtn = rows[src.rowIdx].splice(src.btnIdx, 1)[0];
                        var idx = dbi;
                        if (src.rowIdx === dr && src.btnIdx < dbi) idx -= 1;
                        rows[dr].splice(idx, 0, movedBtn);
                        render(); scheduleSave();
                    }
                } else if (target.dataset && target.dataset.row !== undefined) {
                    var drr = parseInt(target.dataset.row, 10);
                    if (drr !== src.rowIdx) {
                        var mv = rows[src.rowIdx].splice(src.btnIdx, 1)[0];
                        rows[drr].push(mv);
                        render(); scheduleSave();
                    }
                }
            }
        }
        document.addEventListener('pointermove', onMove, { passive: false });
        document.addEventListener('pointerup', onUp);
        document.addEventListener('pointercancel', onUp);
    }


    function setMode(next) {
        mode = next === 'link' ? 'link' : 'builtin';
        kindEls.forEach(function (r) { r.checked = (r.value === mode); });
        builtinWrapEl.style.display = mode === 'builtin' ? 'block' : 'none';
        linkWrapEl.style.display = mode === 'link' ? 'block' : 'none';
        linkErrorEl.textContent = '';
    }

    function fillRowSelect() {
        rowSelectEl.innerHTML = '';
        for (var i = 0; i < rows.length; i++) {
            var o = document.createElement('option');
            o.value = String(i);
            o.textContent = 'ردیف ' + (i + 1);
            rowSelectEl.appendChild(o);
        }
        var fresh = document.createElement('option');
        fresh.value = 'new';
        fresh.textContent = 'ردیف جدید (انتهای کیبورد)';
        rowSelectEl.appendChild(fresh);
        rowSelectEl.value = rows.length ? String(rows.length - 1) : 'new';
    }

    function openModal(rowIdx, btnIdx, prefill) {
        builtinErrorEl.textContent = '';
        editing = { rowIdx: rowIdx, btnIdx: btnIdx };
        modalTitleText.textContent = btnIdx !== null ? 'ویرایش دکمه' : 'افزودن دکمه';

        var current = btnIdx !== null ? rows[rowIdx][btnIdx] : { text: '', style: undefined };
        editing.linkId = current.type === 'link' ? current.text : null;

        rowWrapEl.style.display = rowIdx === null ? 'block' : 'none';
        if (rowIdx === null) fillRowSelect();

        if (prefill && prefill.url) {
            setMode('link');
            linkLabelEl.value = prefill.label || '';
            linkUrlEl.value = prefill.url;
        } else if (current.type === 'link') {
            setMode('link');
            linkLabelEl.value = current.label || '';
            linkUrlEl.value = current.url || '';
        } else {
            setMode('builtin');
            linkLabelEl.value = '';
            linkUrlEl.value = '';
        }


        var key = current.text || '';
        if (key && current.type !== 'link' && Object.prototype.hasOwnProperty.call(textbotMap, key)) {
            modalSelectEl.value = key;
            modalCustomWrapEl.style.display = 'none';
            modalCustomTextEl.value = '';
        } else {

            if (primaryKeys.length > 0 && textbotMap[primaryKeys[0]]) {
                modalSelectEl.value = primaryKeys[0];
            }
            modalCustomWrapEl.style.display = 'none';
            modalCustomTextEl.value = '';
        }

        var curStyle = current.style && current.style !== 'default' ? current.style : 'none';
        modalColorEls.forEach(function (r) { r.checked = (r.value === curStyle); });
        modalEl.classList.add('open');
        setTimeout(function () {
            if (mode === 'link') {
                linkLabelEl.focus();
            } else if (modalSelectEl.value === CUSTOM_OPT) {
                modalCustomTextEl.focus();
                modalCustomTextEl.select();
            } else {
                modalSelectEl.focus();
            }
        }, 100);
    }

    function closeModal() {
        modalEl.classList.remove('open');
        editing = null;
    }

    function commitEdit() {
        if (!editing) return;

        var style = 'none';
        modalColorEls.forEach(function (r) { if (r.checked) style = r.value; });

        var btn;
        if (mode === 'link') {
            var label = linkLabelEl.value.trim();
            var url = linkUrlEl.value.trim();
            var problem = validateLink(label, url);
            if (!problem && labelConflict(label, editing.linkId)) {
                problem = 'نام دکمه با دکمه دیگری در کیبورد یکسان است؛ نام متفاوتی انتخاب کنید.';
            }
            if (problem) {
                linkErrorEl.textContent = problem;
                return;
            }
            btn = { text: editing.linkId || newLinkId(), type: 'link', label: label, url: url };
        } else {
            var existing = editing.rowIdx === null || editing.btnIdx === null ? null : rows[editing.rowIdx][editing.btnIdx];
            if (modalSelectEl.value === 'text_custom_menu' && !customMenuEnabled && (!existing || existing.text !== 'text_custom_menu')) {
                builtinErrorEl.textContent = customMenuError;
                return;
            }
            builtinErrorEl.textContent = '';
            btn = { text: modalSelectEl.value };
        }
        if (style !== 'default') btn.style = style;

        var rowIdx = editing.rowIdx;
        var startsNewRow = false;
        if (rowIdx === null) {
            if (rowSelectEl.value === 'new' || rows.length === 0) {
                startsNewRow = true;
            } else {
                rowIdx = parseInt(rowSelectEl.value, 10);
            }
        }
        var isNew = editing.btnIdx === null;
        var targetLength = startsNewRow ? 0 : rows[rowIdx].length;
        if (isNew && (targetLength >= ROW_MAX || totalButtons() >= TOTAL_MAX)) {
            var limitMsg = 'تعداد دکمه‌ها از حد مجاز تلگرام بیشتر می‌شود.';
            if (mode === 'link') linkErrorEl.textContent = limitMsg; else showToast(limitMsg, 'error');
            return;
        }
        if (startsNewRow) {
            rows.push([]);
            rowIdx = rows.length - 1;
        }

        if (!isNew) {
            rows[rowIdx][editing.btnIdx] = btn;
        } else {
            rows[rowIdx].push(btn);
        }
        closeModal();
        render();
        scheduleSave();
    }


    var rev = 0;
    var savedRev = 0;
    var inFlight = false;
    var saveAgain = false;

    function scheduleSave() {
        rev++;
        if (saveTimer) clearTimeout(saveTimer);
        saveTimer = setTimeout(function () {
            saveTimer = null;
            doSave();
        }, 500);
    }

    function saveError(status, body, kind) {
        var err = new Error('save_failed');
        err.kind = kind;
        err.detail = body && body.message ? String(body.message) : '';
        err.status = status;
        return err;
    }

    function refreshCsrfToken() {
        return fetch('keyboard.php?ajax=csrf', {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            redirect: 'manual',
            cache: 'no-store'
        }).then(function (r) {
            if (r.type === 'opaqueredirect' || r.status === 0 || r.status === 401) {
                throw saveError(r.status, null, 'session');
            }
            if (!r.ok) throw saveError(r.status, null, 'server');
            return r.json();
        }).then(function (body) {
            if (!body || body.ok !== true || typeof body.token !== 'string' || !body.token) {
                throw saveError(0, null, 'malformed');
            }
            csrfToken = body.token;
        });
    }

    function doSave(refreshToken) {
        if (inFlight) {
            saveAgain = true;
            return;
        }
        inFlight = true;
        var sentRev = rev;
        var layout = JSON.stringify(rows);
        showToast('در حال ذخیره...', '');
        var ready = refreshToken ? refreshCsrfToken() : Promise.resolve();
        ready.then(function () {
            return fetch('keyboard.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': csrfToken
                },
                body: layout,
                credentials: 'same-origin',
                redirect: 'manual'
            });
        })
        .then(function (r) {
            if (r.type === 'opaqueredirect' || r.status === 0) throw saveError(0, null, 'session');
            return r.text().then(function (t) {
                var body = null;
                try { body = JSON.parse(t); } catch (e) { body = null; }
                if (r.status === 401) throw saveError(r.status, body, 'session');
                if (r.status === 403) throw saveError(r.status, body, 'csrf');
                if (body === null || typeof body !== 'object') throw saveError(r.status, null, 'malformed');
                if (!r.ok || body.ok !== true) throw saveError(r.status, body, r.status >= 500 ? 'server' : 'validation');
                return true;
            });
        })
        .then(function () {
            savedRev = Math.max(savedRev, sentRev);
            return null;
        }, function (e) { return e; })
        .then(function (failure) {
            inFlight = false;
            if (failure) {
                saveAgain = false;
                showSaveFailure(failure);
                return;
            }
            if (rev !== savedRev || saveAgain) {
                saveAgain = false;
                doSave();
                return;
            }
            hideSaveFailure();
            showToast('ذخیره شد', 'success');
        });
    }

    function showSaveFailure(e) {
        var messages = {
            session: 'نشست شما منقضی شده است. وارد شوید و سپس دوباره ذخیره کنید؛ تغییرات شما در همین صفحه حفظ شده است.',
            csrf: 'توکن امنیتی منقضی یا نامعتبر است. «تلاش مجدد» را بزنید تا توکن تازه دریافت شود؛ تغییرات شما حفظ شده است.',
            validation: e.detail || 'چیدمان معتبر نیست و ذخیره نشد.',
            server: 'خطای سرور رخ داد و تغییرات ذخیره نشد. دوباره تلاش کنید.',
            malformed: 'پاسخ نامعتبر از سرور دریافت شد؛ ذخیره‌شدن تغییرات تأیید نشد. دوباره تلاش کنید.'
        };
        var bar = document.getElementById('kb-save-bar');
        var text = document.getElementById('kb-save-bar-text');
        if (text) text.textContent = messages[e.kind] || 'ذخیره انجام نشد.';
        if (bar) bar.classList.add('show');
        showToast('ذخیره نشد', 'error');
    }

    function hideSaveFailure() {
        var bar = document.getElementById('kb-save-bar');
        if (bar) bar.classList.remove('show');
    }

    window.addEventListener('beforeunload', function (ev) {
        if (rev !== savedRev) {
            ev.preventDefault();
            ev.returnValue = '';
        }
    });


    var routePick = {};
    var routePanels = {};
    var routeDays = {};
    var routeArea = '';
    var routeAreaIcons = {
        navigation: 'compass',
        store: 'bag',
        services: 'layers',
        wallet: 'wallet',
        support: 'headset',
        help: 'book',
        other: 'more'
    };

    function openRoutes() {
        routesSearchEl.value = '';
        routeArea = '';
        var filters = [['', 'همهٔ مسیرها', 'grid']];
        Object.keys(routeData.areas).forEach(function (area) {
            filters.push([area, routeData.areas[area], routeAreaIcons[area] || 'more']);
        });
        routesNavEl.innerHTML = filters.map(function (filter) {
            return '<button type="button" class="kb-routes-nav__item" data-route-area="' + escapeHtml(filter[0]) + '" aria-pressed="false">'
                + iconSvg(filter[2]) + '<span>' + escapeHtml(filter[1]) + '</span></button>';
        }).join('');
        document.getElementById('kb-routes-bot').textContent = routeData.bot ? '@' + routeData.bot : '';
        routesModalEl.classList.add('open');
        renderRoutes(true);
        var initialFocus = window.matchMedia('(pointer: coarse)').matches
            ? document.getElementById('kb-routes-close') : routesSearchEl;
        initialFocus.focus({ preventScroll: true });
    }

    function closeRoutes(restoreFocus) {
        routesModalEl.classList.remove('open');
        if (restoreFocus !== false) document.getElementById('kb-routes-open').focus();
    }

    function routeItem(id) {
        for (var i = 0; i < routeData.items.length; i++) {
            if (routeData.items[i].id === id) return routeData.items[i];
        }
        return null;
    }

    function routePayload(item) {
        var value = routePick[item.id];
        if (item.kind !== 'fixed' && (!value || !/^[A-Za-z0-9_-]{1,64}$/.test(value))) return null;
        var payload = item.kind === 'fixed' ? item.payload : String(item.format || '').replace('%s', value);
        var panel = routePanels[item.id];
        if (item.panel && panel) {
            payload += '_panel_' + panel;
            if (item.duration && routeDays[item.id]) payload += '_days_' + routeDays[item.id];
        }
        if (payload === '') return payload;
        return /^[A-Za-z0-9_-]{1,64}$/.test(payload) ? payload : null;
    }

    function routeLink(item) {
        var payload = routePayload(item);
        if (payload === null || !routeData.bot) return '';
        return 'https://t.me/' + routeData.bot + (payload ? '?start=' + payload : '');
    }

    var routePickLabels = {};
    var productQuery = '';
    var productTimer = null;
    var loadedProductQuery = '';
    var productRequestId = 0;

    function routeOptionsHtml(it, list) {
        var html = '<option value="">' + (list.length ? 'انتخاب کنید...' : 'موردی وجود ندارد') + '</option>';
        var found = false;
        list.forEach(function (pair) {
            var selected = routePick[it.id] === String(pair[0]);
            if (selected) found = true;
            html += '<option value="' + escapeHtml(pair[0]) + '"' + (selected ? ' selected' : '') + '>' + escapeHtml(pair[1]) + '</option>';
        });
        if (routePick[it.id] && !found && routePickLabels[it.id]) {
            html += '<option value="' + escapeHtml(routePick[it.id]) + '" selected>' + escapeHtml(routePickLabels[it.id]) + '</option>';
        }
        return html;
    }

    function fetchProducts(reset) {
        var query = productQuery;
        if (!reset && loadedProductQuery !== query) return;
        var requestId = ++productRequestId;
        var offset = reset ? 0 : (routeData.lists.product || []).length;
        fetch('keyboard.php?ajax=products&q=' + encodeURIComponent(query) + '&offset=' + offset, {
            credentials: 'same-origin',
            redirect: 'manual',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
        .then(function (r) {
            if (r.type === 'opaqueredirect' || !r.ok) throw new Error('search_failed');
            return r.json();
        })
        .then(function (body) {
            if (requestId !== productRequestId) return;
            if (!body || body.ok !== true || !Array.isArray(body.items)) throw new Error('search_failed');
            routeData.lists.product = reset ? body.items : (routeData.lists.product || []).concat(body.items);
            routeData.lists.product_more = !!body.more;
            loadedProductQuery = query;
            var focused = document.activeElement && document.activeElement.hasAttribute('data-route-search');
            var caret = focused ? document.activeElement.selectionStart : null;
            renderRoutes();
            if (focused) {
                var box = routesListEl.querySelector('[data-route-search]');
                if (box) { box.focus(); if (caret !== null) box.setSelectionRange(caret, caret); }
            }
        })
        .catch(function () {
            if (requestId === productRequestId) {
                showToast('جستجوی محصول انجام نشد؛ دوباره وارد شوید یا تلاش کنید.', 'error');
            }
        });
    }

    function onRoutesInput(ev) {
        var box = ev.target.closest('[data-route-search]');
        if (!box) return;
        var query = box.value.trim();
        if (query === productQuery) return;
        productQuery = query;
        loadedProductQuery = null;
        productRequestId++;
        if (productTimer) clearTimeout(productTimer);
        productTimer = setTimeout(function () { fetchProducts(true); }, 300);
    }

    function routePickLabel(item) {
        if (routePickLabels[item.id] && routePick[item.id]) return routePickLabels[item.id];
        var list = routeData.lists[item.picker] || [];
        for (var i = 0; i < list.length; i++) {
            if (String(list[i][0]) === routePick[item.id]) return String(list[i][1]);
        }
        return '';
    }

    function durationLabel(days) {
        return days === '0' ? 'نامحدود' : Number(days).toLocaleString('fa-IR') + ' روزه';
    }

    function scopeSelect(item, field, label, placeholder, choices, selected) {
        var options = '<option value="">' + placeholder + '</option>';
        choices.forEach(function (pair) {
            options += '<option value="' + escapeHtml(pair[0]) + '"' + (selected === pair[0] ? ' selected' : '') + '>'
                + escapeHtml(pair[1]) + '</option>';
        });
        return '<select class="kb-route__field" aria-label="' + label + '" data-route-scope="' + field
            + '" data-route="' + escapeHtml(item.id) + '">' + options + '</select>';
    }

    function renderRoutes(resetScroll) {
        var q = routesSearchEl.value.trim().toLowerCase();
        var warn = document.getElementById('kb-routes-warn');
        if (warn) warn.style.display = routeData.bot ? 'none' : 'block';
        routesNavEl.querySelectorAll('[data-route-area]').forEach(function (button) {
            button.setAttribute('aria-pressed', String(button.getAttribute('data-route-area') === routeArea));
        });
        var html = '';
        var count = 0;
        var areaKeys = Object.keys(routeData.areas);
        areaKeys.forEach(function (area) {
            if (routeArea && area !== routeArea) return;
            var items = routeData.items.filter(function (it) {
                if (it.area !== area) return false;
                if (!q) return true;
                var hay = [it.label, it.command || '', (it.aliases || []).join(' '), it.payload || '', it.format || '', routeLink(it)].join(' ').toLowerCase();
                return hay.indexOf(q) !== -1;
            });
            if (!items.length) return;
            count += items.length;
            html += '<section class="kb-route-group"><h3 class="kb-route-group__title">' + escapeHtml(routeData.areas[area]) + '</h3>';
            items.forEach(function (it) { html += renderRouteItem(it); });
            html += '</section>';
        });
        document.getElementById('kb-routes-count').textContent = count ? count.toLocaleString('fa-IR') + ' مسیر' : '';
        routesListEl.innerHTML = html || '<div class="kb-routes-empty">' + iconSvg('search') + '<span>مسیری پیدا نشد.</span></div>';
        if (resetScroll) routesListEl.parentElement.scrollTop = 0;
    }

    function renderRouteItem(it) {
        var reasonKey = routeData.unavailable && routeData.unavailable[it.id];
        var badge = reasonKey ? '<span class="kb-route__badge">غیرفعال: ' + escapeHtml(routeData.reasons[reasonKey] || 'قابل استفاده نیست') + '</span>' : '';
        var picker = '';
        var panel = routePanels[it.id];
        if (it.panel && (routeData.lists.panel || []).length) {
            picker += scopeSelect(it, 'panel', 'پنل مقصد', 'انتخاب پنل توسط کاربر', routeData.lists.panel, panel);
            var durations = it.duration && panel ? (routeData.lists.panel_durations || {})[panel] || [] : [];
            if (durations.length) {
                picker += scopeSelect(it, 'days', 'مدت سرویس', 'بدون فیلتر مدت', durations.map(function (days) {
                    return [days, durationLabel(days)];
                }), routeDays[it.id]);
            }
        }
        if (it.kind === 'param') {
            var list = routeData.lists[it.picker] || [];
            var searchBox = it.picker === 'product'
                ? '<input type="search" class="kb-route__field" data-route-search="' + escapeHtml(it.id) + '" aria-label="جستجوی محصول" placeholder="نام یا شناسهٔ محصول…" value="' + escapeHtml(productQuery) + '" autocomplete="off">'
                : '';
            picker += searchBox + '<select class="kb-route__field" aria-label="' + escapeHtml(it.label) + '" data-route-pick="' + escapeHtml(it.id) + '">'
                + routeOptionsHtml(it, list) + '</select>'
                + (it.picker === 'product' && routeData.lists.product_more ? '<button type="button" class="kb-route__more" data-act="more-products" data-route="' + escapeHtml(it.id) + '">نتایج بیشتر</button>' : '');
        }
        var link = routeLink(it);
        var ready = link !== '' && !reasonKey;
        var key = escapeHtml(it.id);
        var commandText = [it.command].concat(it.aliases || []).join(' · ');
        var command = it.command && !panel
            ? '<div class="kb-route__command"><code dir="ltr">' + escapeHtml(commandText) + '</code>'
                + '<button type="button" class="kb-route__copy" data-act="copy-command" data-route="' + key + '" aria-label="کپی دستور" title="کپی دستور"' + (reasonKey ? ' disabled' : '') + '>'
                + iconSvg('copy') + '</button></div>'
            : '';
        var placeholder = reasonKey ? 'لینک در دسترس نیست' : it.kind === 'param' && !routePick[it.id] ? 'برای ساخت لینک یک گزینه انتخاب کنید' : 'لینک در دسترس نیست';
        var disabled = ready ? '' : ' disabled';
        var linkLine = '<div class="kb-route__line">' + iconSvg('link')
            + (ready ? '<code dir="ltr">' + escapeHtml(link) + '</code>' : '<span class="kb-route__placeholder">' + placeholder + '</span>')
            + '<button type="button" class="kb-route__copy" data-act="copy-link" data-route="' + key + '"' + disabled + '>'
            + iconSvg('copy') + '<span>کپی لینک</span></button></div>';
        var add = '<button type="button" class="btn btn-primary btn-sm kb-route__add" data-act="add" data-route="' + key + '"' + disabled + '>'
            + iconSvg('plus') + '<span>افزودن به کیبورد</span></button>';
        return '<article class="kb-route">'
            + '<div class="kb-route__head"><h4 class="kb-route__name">' + escapeHtml(it.label) + '</h4>' + command + badge + '</div>'
            + (picker ? '<div class="kb-route__picker">' + picker + '</div>' : '')
            + '<div class="kb-route__actions">' + linkLine + add + '</div></article>';
    }

    function onRoutesChange(ev) {
        var scope = ev.target.closest('[data-route-scope]');
        if (scope) {
            var id = scope.getAttribute('data-route');
            var field = scope.getAttribute('data-route-scope');
            if (field === 'panel') {
                routePanels[id] = scope.value;
                delete routeDays[id];
            } else {
                routeDays[id] = scope.value;
            }
            renderRoutes();
            var currentScope = routesListEl.querySelector('[data-route-scope="' + field + '"][data-route="' + CSS.escape(id) + '"]');
            if (currentScope) currentScope.focus({ preventScroll: true });
            return;
        }
        var sel = ev.target.closest('[data-route-pick]');
        if (!sel) return;
        var pickId = sel.getAttribute('data-route-pick');
        routePick[pickId] = sel.value;
        routePickLabels[pickId] = sel.value && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex].textContent : '';
        renderRoutes();
        var next = routesListEl.querySelector('[data-route-pick="' + CSS.escape(pickId) + '"]');
        if (next) next.focus({ preventScroll: true });
    }

    function onRoutesClick(ev) {
        var t = ev.target.closest('[data-act]');
        if (!t || t.disabled) return;
        var item = routeItem(t.getAttribute('data-route'));
        if (!item) return;
        var act = t.getAttribute('data-act');
        if (act === 'more-products') {
            fetchProducts(false);
        } else if (act === 'copy-command') {
            copyText(item.command);
        } else if (act === 'copy-link') {
            copyText(routeLink(item));
        } else if (act === 'add') {
            var link = routeLink(item);
            if (!link) return;
            var label = item.kind === 'param' ? routePickLabel(item) : item.label;
            if (routeDays[item.id]) label = 'پلن‌های ' + durationLabel(routeDays[item.id]);
            var panel = (routeData.lists.panel || []).find(function (entry) { return entry[0] === routePanels[item.id]; });
            if (panel) label += ' · ' + panel[1];
            closeRoutes(false);
            openModal(null, null, { label: label.slice(0, LABEL_MAX), url: link });
        }
    }

    function copyText(text) {
        if (!text) return;
        var done = function () { showToast('کپی شد', 'success'); };
        var fallback = function () {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
            if (ok) done(); else showToast('کپی انجام نشد', 'error');
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            fallback();
        }
    }


    var toastTimer = null;
    function showToast(msg, kind) {
        toastEl.className = 'kb-toast' + (kind ? ' ' + kind : '');
        var iconName = kind === 'success' ? 'circle-check' : kind === 'error' ? 'circle-exclamation' : 'sparkles';
        toastEl.innerHTML = iconSvg(iconName, 'svg-icon svg-sm') + '<span>' + escapeHtml(msg) + '</span>';
        toastEl.classList.add('show');
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.classList.remove('show'); }, 1800);
    }


    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    var SVG_PATHS = {
        'search':       '<circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/>',
        'grid':         '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'compass':      '<circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5 5-2Z"/>',
        'bag':          '<path d="M4 8h16l1 12H3L4 8Z"/><path d="M8 9V7a4 4 0 0 1 8 0v2"/>',
        'layers':       '<path d="m12 3 9 5-9 5-9-5 9-5Zm9 9-9 5-9-5m18 4-9 5-9-5"/>',
        'wallet':       '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M21 10h-5a2 2 0 0 0 0 4h5m-5-2h.01"/>',
        'headset':      '<path d="M4 13v-2a8 8 0 1 1 16 0v2m0 3v1a3 3 0 0 1-3 3h-3"/><rect x="3" y="11" width="4" height="6" rx="1"/><rect x="17" y="11" width="4" height="6" rx="1"/>',
        'book':         '<path d="M12 5v15m0-15C8 3 5 3 3 4v14c3-1 6-1 9 2 3-3 6-3 9-2V4c-2-1-5-1-9 1Z"/>',
        'more':         '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>',
        'plus':         '<line x1="12" y1="5"  x2="12" y2="19"/><line x1="5"  y1="12" x2="19" y2="12"/>',
        'link':         '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'copy':         '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'xmark':        '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6"  y1="6" x2="18" y2="18"/>',
        'trash':        '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-2 14a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"/>',
        'grip-vertical':'<circle cx="9" cy="6"  r="1"/><circle cx="9" cy="12" r="1"/><circle cx="9" cy="18" r="1"/><circle cx="15" cy="6"  r="1"/><circle cx="15" cy="12" r="1"/><circle cx="15" cy="18" r="1"/>',
        'keyboard':     '<rect x="2" y="4" width="20" height="16" rx="2" ry="2"/><line x1="6"  y1="8" x2="6.01" y2="8"/><line x1="10" y1="8" x2="10.01" y2="8"/><line x1="14" y1="8" x2="14.01" y2="8"/><line x1="18" y1="8" x2="18.01" y2="8"/><line x1="7"  y1="16" x2="17" y2="16"/>',
        'sparkles':     '<path d="M12 3l1.9 5.8a2 2 0 0 0 1.3 1.3L21 12l-5.8 1.9a2 2 0 0 0-1.3 1.3L12 21l-1.9-5.8a2 2 0 0 0-1.3-1.3L3 12l5.8-1.9a2 2 0 0 0 1.3-1.3L12 3z"/>',
        'circle-check': '<circle cx="12" cy="12" r="10"/><polyline points="9 12 12 15 16 10"/>',
        'circle-exclamation':'<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
    };
    function iconSvg(name, cls) {
        var path = SVG_PATHS[name] || '<circle cx="12" cy="12" r="3"/>';
        return '<svg class="' + (cls || 'svg-icon') + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + path + '</svg>';
    }
})();

