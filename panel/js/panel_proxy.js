(function () {
    'use strict';

    var page = document.getElementById('ppPage');
    if (!page) {
        return;
    }

    var API = page.getAttribute('data-api') || 'panel_proxy_api.php';
    var CSRF = page.getAttribute('data-csrf') || '';
    var ERROR_TEXT = {
        auth: 'نشست شما منقضی شده است؛ دوباره وارد پنل شوید.',
        forbidden: 'دسترسی غیرمجاز؛ فقط مدیر کل می‌تواند پروکسی‌ها را ذخیره، حذف یا تست کند.',
        csrf_invalid: 'توکن امنیتی معتبر نیست؛ صفحه را دوباره باز کنید.',
        migration_required: 'جدول‌های پروکسی در پایگاه داده ساخته نشده‌اند؛ یک‌بار به‌روزرسانی جداول (table.php) را اجرا کنید.',
        not_found: 'این پروکسی پیدا نشد؛ ممکن است حذف شده باشد. فهرست به‌روزرسانی شد.',
        invalid: 'مقادیر واردشده را بررسی و اصلاح کنید.',
        duplicate_name: 'پروکسی دیگری با همین نام وجود دارد؛ نام دیگری انتخاب کنید.',
        panel_invalid: 'پنل انتخاب‌شده معتبر نیست یا حذف شده است؛ صفحه را دوباره باز کنید.',
        confirm_required: 'حذف بدون تأیید انجام نمی‌شود.',
        throttled: 'تعداد تست‌ها در یک دقیقه زیاد است؛ کمی صبر کنید و دوباره تلاش کنید.',
        method: 'درخواست نامعتبر است.',
        unknown_action: 'درخواست ناشناخته است.',
        server: 'خطای سرور رخ داد؛ دوباره تلاش کنید.',
        network: 'ارتباط با سرور پنل برقرار نشد؛ دوباره تلاش کنید.'
    };

    var state = {
        page: 1,
        pages: 1,
        total: 0,
        profiles: [],
        panels: [],
        editing: null,
        passwordTouched: false,
        pendingConflicts: [],
        deleting: null,
        busy: false,
        testing: false,
        runSeq: 0,
        lastFocus: null
    };

    var el = function (id) { return document.getElementById(id); };
    var listState = el('ppState');
    var listBox = el('ppList');
    var foot = el('ppFoot');
    var info = el('ppInfo');
    var prevBtn = el('ppPrev');
    var nextBtn = el('ppNext');
    var addBtn = el('ppAdd');
    var modal = el('ppModal');
    var modalTitle = el('ppModalTitle');
    var form = el('ppForm');
    var nameInput = el('ppName');
    var linkInput = el('ppLink');
    var linkApply = el('ppLinkApply');
    var linkStatus = el('ppLinkStatus');
    var hostInput = el('ppHost');
    var portInput = el('ppPort');
    var userInput = el('ppUser');
    var passInput = el('ppPass');
    var passToggle = el('ppPassToggle');
    var clearWrap = el('ppClearWrap');
    var clearInput = el('ppClear');
    var panelFilter = el('ppPanelFilter');
    var panelsBox = el('ppPanels');
    var panelsError = el('ppPanelsError');
    var conflictBox = el('ppConflict');
    var conflictList = el('ppConflictList');
    var conflictConfirm = el('ppConflictConfirm');
    var conflictCancel = el('ppConflictCancel');
    var testBtn = el('ppTest');
    var testSummary = el('ppTestSummary');
    var resultsBox = el('ppResults');
    var formError = el('ppFormError');
    var saveBtn = el('ppSave');
    var deleteModal = el('ppDelete');
    var deleteLead = el('ppDeleteLead');
    var deleteList = el('ppDeleteList');
    var deleteError = el('ppDeleteError');
    var deleteConfirm = el('ppDeleteConfirm');

    var fieldInputs = { name: nameInput, host: hostInput, port: portInput, username: userInput, password: passInput };
    var fieldErrors = {
        name: el('ppNameError'),
        host: el('ppHostError'),
        port: el('ppPortError'),
        username: el('ppUserError'),
        password: el('ppPassError'),
        panels: panelsError
    };

    function faNum(n) {
        try { return Number(n).toLocaleString('fa-IR'); } catch (e) { return String(n); }
    }

    function icon(id) {
        var tpl = el(id);
        var span = document.createElement('span');
        if (tpl && tpl.content) {
            span.appendChild(tpl.content.cloneNode(true));
        }
        return span;
    }

    function errorText(code) {
        return ERROR_TEXT[code] || ERROR_TEXT.server;
    }

    function parseResponse(response) {
        var type = response.headers.get('Content-Type') || '';
        if (type.indexOf('application/json') === -1) {
            return Promise.resolve({ ok: false, error: response.status === 403 ? 'forbidden' : (response.redirected || response.status === 200 ? 'auth' : 'server'), payload: {} });
        }
        return response.json().catch(function () { return null; }).then(function (payload) {
            if (!response.ok || !payload || payload.ok !== true) {
                return { ok: false, error: payload && payload.error ? payload.error : 'server', payload: payload || {} };
            }
            return payload;
        });
    }

    function apiGet(action, params) {
        var url = API + '?action=' + encodeURIComponent(action);
        Object.keys(params || {}).forEach(function (key) {
            url += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(params[key]);
        });
        return fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(parseResponse, function () { return { ok: false, error: 'network', payload: {} }; });
    }

    function apiPost(action, data, timeoutMs) {
        var body = new URLSearchParams();
        body.append('_csrf', CSRF);
        Object.keys(data || {}).forEach(function (key) {
            var value = data[key];
            body.append(key, value === null || value === undefined ? '' : String(value));
        });
        var ctrl = window.AbortController ? new AbortController() : null;
        var timer = ctrl && timeoutMs ? window.setTimeout(function () { ctrl.abort(); }, timeoutMs) : null;
        return fetch(API + '?action=' + encodeURIComponent(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': CSRF,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: body.toString(),
            signal: ctrl ? ctrl.signal : undefined
        }).then(parseResponse, function () {
            return { ok: false, error: 'network', payload: {} };
        }).then(function (result) {
            if (timer) window.clearTimeout(timer);
            return result;
        });
    }

    function setListState(kind, text) {
        listState.className = 'pp-state' + (kind ? ' is-visible is-' + kind : '');
        listState.textContent = '';
        if (!kind) {
            return;
        }
        if (kind === 'empty') {
            listState.appendChild(icon('ppIconEmpty'));
            var strong = document.createElement('strong');
            strong.textContent = 'هنوز پروکسی‌ای ذخیره نشده است';
            listState.appendChild(strong);
            var p = document.createElement('span');
            p.textContent = 'با «افزودن پروکسی» یک پروفایل SOCKS5 بسازید و پنل‌هایی را که باید از آن استفاده کنند انتخاب کنید. تا آن زمان همهٔ پنل‌ها مستقیم متصل می‌شوند.';
            listState.appendChild(p);
            return;
        }
        listState.textContent = text || '';
    }

    function loadList(targetPage, notice) {
        setListState('loading', 'در حال بارگذاری پروکسی‌ها…');
        listBox.setAttribute('aria-busy', 'true');
        return apiGet('list', { page: targetPage || 1 }).then(function (res) {
            listBox.setAttribute('aria-busy', 'false');
            if (!res.ok) {
                listBox.textContent = '';
                foot.hidden = true;
                setListState('error', errorText(res.error));
                return;
            }
            state.page = res.page;
            state.pages = res.pages;
            state.total = res.total;
            state.profiles = res.profiles || [];
            state.panels = res.panels || [];
            renderList();
            if (notice && state.profiles.length) {
                setListState('visible', notice);
            } else if (notice) {
                var extra = document.createElement('span');
                extra.textContent = notice;
                listState.appendChild(extra);
            }
        });
    }

    function renderList() {
        listBox.textContent = '';
        if (!state.profiles.length) {
            setListState('empty');
            foot.hidden = true;
            return;
        }
        setListState('');
        state.profiles.forEach(function (profile) {
            var card = document.createElement('article');
            card.className = 'pp-card';
            card.setAttribute('aria-label', 'پروکسی ' + profile.name);

            var top = document.createElement('div');
            top.className = 'pp-card__top';
            var title = document.createElement('h3');
            title.className = 'pp-card__name';
            title.textContent = profile.name;
            var badge = document.createElement('span');
            badge.className = 'pp-badge' + (profile.panels.length ? ' is-active' : '');
            badge.textContent = profile.panels.length ? faNum(profile.panels.length) + ' پنل' : 'بدون پنل';
            top.appendChild(title);
            top.appendChild(badge);

            var endpoint = document.createElement('div');
            endpoint.className = 'pp-card__endpoint';
            var label = document.createElement('span');
            label.textContent = 'آدرس و پورت:';
            var code = document.createElement('code');
            code.textContent = profile.endpoint;
            endpoint.appendChild(label);
            endpoint.appendChild(code);

            var panelsWrap;
            if (profile.panels.length) {
                panelsWrap = document.createElement('ul');
                panelsWrap.className = 'pp-card__panels';
                panelsWrap.setAttribute('aria-label', 'پنل‌های متصل');
                profile.panels.forEach(function (panel) {
                    var li = document.createElement('li');
                    li.textContent = panel.name;
                    panelsWrap.appendChild(li);
                });
            } else {
                panelsWrap = document.createElement('span');
                panelsWrap.className = 'pp-card__none';
                panelsWrap.textContent = 'هنوز پنلی به این پروکسی متصل نیست.';
            }

            var actions = document.createElement('div');
            actions.className = 'pp-card__actions';
            var editBtn = document.createElement('button');
            editBtn.type = 'button';
            editBtn.className = 'pp-icon-btn';
            editBtn.setAttribute('aria-label', 'ویرایش ' + profile.name);
            editBtn.title = 'ویرایش';
            editBtn.appendChild(icon('ppIconEdit'));
            editBtn.addEventListener('click', function () { openEdit(profile.id, editBtn); });
            var delBtn = document.createElement('button');
            delBtn.type = 'button';
            delBtn.className = 'pp-icon-btn is-danger';
            delBtn.setAttribute('aria-label', 'حذف ' + profile.name);
            delBtn.title = 'حذف';
            delBtn.appendChild(icon('ppIconDelete'));
            delBtn.addEventListener('click', function () { openDelete(profile, delBtn); });
            actions.appendChild(editBtn);
            actions.appendChild(delBtn);

            card.appendChild(top);
            card.appendChild(endpoint);
            card.appendChild(panelsWrap);
            card.appendChild(actions);
            listBox.appendChild(card);
        });
        foot.hidden = state.pages <= 1 && state.total <= state.profiles.length;
        info.textContent = 'صفحه ' + faNum(state.page) + ' از ' + faNum(state.pages) + ' · ' + faNum(state.total) + ' پروکسی';
        prevBtn.disabled = state.page <= 1;
        nextBtn.disabled = state.page >= state.pages;
    }

    function trapFocus(container, event) {
        if (event.key !== 'Tab') {
            return;
        }
        var nodes = Array.prototype.filter.call(container.querySelectorAll('button, input, select, textarea, a[href], [tabindex]:not([tabindex="-1"])'), function (node) {
            return !node.disabled && !node.hidden && node.offsetParent !== null;
        });
        if (!nodes.length) {
            return;
        }
        var first = nodes[0];
        var last = nodes[nodes.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    function clearErrors() {
        Object.keys(fieldErrors).forEach(function (key) {
            fieldErrors[key].textContent = '';
            if (fieldInputs[key]) fieldInputs[key].removeAttribute('aria-invalid');
        });
        formError.hidden = true;
        formError.className = 'pp-form-error';
        formError.textContent = '';
    }

    function showErrors(errors) {
        var first = null;
        Object.keys(errors || {}).forEach(function (key) {
            if (!fieldErrors[key] || !errors[key]) return;
            fieldErrors[key].textContent = String(errors[key]);
            if (fieldInputs[key]) {
                fieldInputs[key].setAttribute('aria-invalid', 'true');
                if (!first) first = fieldInputs[key];
            }
        });
        if (first) first.focus();
    }

    function showFormError(text, success) {
        formError.hidden = false;
        formError.className = 'pp-form-error' + (success ? ' is-success' : '');
        formError.textContent = text;
    }

    function hideConflict() {
        conflictBox.hidden = true;
        conflictList.textContent = '';
        state.pendingConflicts = [];
    }

    function selectedPanelIds() {
        return Array.prototype.map.call(panelsBox.querySelectorAll('input[type="checkbox"]:checked'), function (input) {
            return parseInt(input.value, 10);
        });
    }

    function renderPanels(selected) {
        var keep = {};
        (selected || []).forEach(function (id) { keep[String(id)] = true; });
        Array.prototype.forEach.call(panelsBox.querySelectorAll('.pp-panel, .pp-panels-empty'), function (node) { node.remove(); });
        if (!state.panels.length) {
            var empty = document.createElement('span');
            empty.className = 'pp-panels-empty';
            empty.textContent = 'هنوز هیچ پنلی ثبت نشده است؛ می‌توانید پروکسی را ذخیره و بعداً پنل‌ها را متصل کنید.';
            panelsBox.appendChild(empty);
            return;
        }
        var editingId = state.editing ? state.editing.id : null;
        state.panels.forEach(function (panel) {
            var row = document.createElement('label');
            row.className = 'pp-panel';
            row.setAttribute('data-name', (panel.name + ' ' + panel.type_label).toLowerCase());
            var input = document.createElement('input');
            input.type = 'checkbox';
            input.value = String(panel.id);
            input.checked = !!keep[String(panel.id)];
            input.addEventListener('change', hideConflict);
            var text = document.createElement('span');
            text.className = 'pp-panel__text';
            var name = document.createElement('span');
            name.className = 'pp-panel__name';
            name.textContent = panel.name;
            var meta = document.createElement('span');
            meta.className = 'pp-panel__meta';
            meta.textContent = panel.type_label;
            text.appendChild(name);
            text.appendChild(meta);
            if (panel.profile_id !== null && panel.profile_id !== editingId) {
                var owner = document.createElement('span');
                owner.className = 'pp-panel__owner';
                owner.textContent = 'متصل به «' + panel.profile_name + '»';
                text.appendChild(owner);
            }
            row.appendChild(input);
            row.appendChild(text);
            panelsBox.appendChild(row);
        });
        filterPanels();
    }

    function filterPanels() {
        var q = panelFilter.value.trim().toLowerCase();
        Array.prototype.forEach.call(panelsBox.querySelectorAll('.pp-panel'), function (row) {
            row.hidden = q !== '' && (row.getAttribute('data-name') || '').indexOf(q) === -1;
        });
    }

    function resetForm() {
        state.runSeq++;
        form.reset();
        clearErrors();
        hideConflict();
        linkStatus.textContent = '';
        linkStatus.className = 'pp-link-status';
        resultsBox.textContent = '';
        testSummary.textContent = '';
        passInput.type = 'password';
        passToggle.setAttribute('aria-pressed', 'false');
        passToggle.setAttribute('aria-label', 'نمایش رمز عبور');
        passInput.disabled = false;
        passInput.placeholder = '';
        clearWrap.hidden = true;
        state.passwordTouched = false;
        panelFilter.value = '';
    }

    function openModal(trigger) {
        state.lastFocus = trigger || document.activeElement;
        modal.hidden = false;
        document.body.classList.add('pp-modal-open');
        window.setTimeout(function () { nameInput.focus(); }, 30);
    }

    function closeModal(force) {
        if (state.busy && !force) {
            return;
        }
        modal.hidden = true;
        document.body.classList.remove('pp-modal-open');
        state.editing = null;
        state.testing = false;
        if (state.lastFocus && document.body.contains(state.lastFocus)) {
            state.lastFocus.focus();
        } else {
            addBtn.focus();
        }
    }

    function openAdd(trigger) {
        state.editing = null;
        resetForm();
        modalTitle.textContent = 'افزودن پروکسی';
        renderPanels([]);
        openModal(trigger);
    }

    function openEdit(id, trigger) {
        apiGet('get', { id: id }).then(function (res) {
            if (!res.ok) {
                loadList(state.page, errorText(res.error));
                return;
            }
            var profile = res.profile;
            state.editing = { id: profile.id, has_password: !!profile.has_password };
            resetForm();
            modalTitle.textContent = 'ویرایش پروکسی «' + profile.name + '»';
            nameInput.value = profile.name;
            hostInput.value = profile.host;
            portInput.value = profile.port ? String(profile.port) : '';
            userInput.value = profile.username || '';
            if (profile.has_password) {
                passInput.placeholder = 'رمز ذخیره‌شده حفظ می‌شود؛ برای تغییر، رمز جدید وارد کنید';
                clearWrap.hidden = false;
            }
            renderPanels(profile.panel_ids || []);
            openModal(trigger);
        });
    }

    function keepPassword() {
        return state.editing && state.editing.has_password && !state.passwordTouched && !clearInput.checked && passInput.value === '' ? '1' : '0';
    }

    function payload() {
        return {
            id: state.editing ? state.editing.id : '',
            name: nameInput.value,
            host: hostInput.value,
            port: portInput.value,
            username: userInput.value,
            password: clearInput.checked ? '' : passInput.value,
            keep_password: keepPassword()
        };
    }

    function decodePart(value) {
        return decodeURIComponent(value);
    }

    function parseLink(raw) {
        var text = String(raw || '').trim();
        if (text === '') {
            return { ok: false, error: 'ابتدا لینک SOCKS5 را در کادر بچسبانید.' };
        }
        var host = '';
        var port = '';
        var user = '';
        var pass = '';
        try {
            var tg = text.match(/^https?:\/\/(?:www\.)?t\.me\/socks\/?\?([^#]*)(?:#.*)?$/i);
            var sk = text.match(/^socks5h?:\/\/([^\s]+)$/i);
            if (tg) {
                var params = {};
                tg[1].split('&').forEach(function (pair) {
                    if (pair === '') return;
                    var at = pair.indexOf('=');
                    var key = (at === -1 ? pair : pair.slice(0, at)).toLowerCase();
                    var value = at === -1 ? '' : pair.slice(at + 1);
                    if (!Object.prototype.hasOwnProperty.call(params, key)) {
                        params[key] = decodePart(value);
                    }
                });
                host = (params.server || '').trim();
                port = (params.port || '').trim();
                user = params.user || '';
                pass = params.pass || '';
            } else if (sk) {
                var rest = sk[1].replace(/[\/?#].*$/, '');
                var atSign = rest.lastIndexOf('@');
                var hostPort = rest;
                if (atSign !== -1) {
                    var userInfo = rest.slice(0, atSign);
                    hostPort = rest.slice(atSign + 1);
                    var colon = userInfo.indexOf(':');
                    user = decodePart(colon === -1 ? userInfo : userInfo.slice(0, colon));
                    pass = colon === -1 ? '' : decodePart(userInfo.slice(colon + 1));
                }
                if (hostPort.charAt(0) === '[') {
                    var close = hostPort.indexOf(']');
                    if (close === -1 || hostPort.charAt(close + 1) !== ':') {
                        return { ok: false, error: 'آدرس IPv6 یا پورت در لینک socks5 درست نوشته نشده است.' };
                    }
                    host = hostPort.slice(1, close);
                    port = hostPort.slice(close + 2);
                } else {
                    var lastColon = hostPort.lastIndexOf(':');
                    if (lastColon === -1) {
                        return { ok: false, error: 'پورت در لینک socks5 مشخص نشده است؛ قالب درست: socks5://user:pass@host:port' };
                    }
                    host = hostPort.slice(0, lastColon);
                    port = hostPort.slice(lastColon + 1);
                }
            } else {
                return { ok: false, error: 'قالب لینک شناخته نشد؛ فقط لینک‌های https://t.me/socks?… و socks5://… پشتیبانی می‌شوند.' };
            }
        } catch (e) {
            return { ok: false, error: 'رمزگذاری درصدی (URL-encoding) لینک نامعتبر است.' };
        }
        if (host === '' || /[\s\/@]/.test(host)) {
            return { ok: false, error: 'نام میزبان یا IP در لینک پیدا نشد یا نامعتبر است.' };
        }
        if (!/^[0-9]{1,5}$/.test(port) || parseInt(port, 10) < 1 || parseInt(port, 10) > 65535) {
            return { ok: false, error: 'پورت لینک باید عددی بین ۱ تا ۶۵۵۳۵ باشد.' };
        }
        if (user === '' && pass !== '') {
            return { ok: false, error: 'لینک رمز عبور دارد اما نام کاربری ندارد.' };
        }
        return { ok: true, host: host, port: port, user: user, pass: pass };
    }

    function applyLink() {
        var parsed = parseLink(linkInput.value);
        if (!parsed.ok) {
            linkStatus.className = 'pp-link-status is-error';
            linkStatus.textContent = parsed.error + ' مقادیر فعلی فرم تغییری نکرد.';
            linkInput.setAttribute('aria-invalid', 'true');
            return false;
        }
        linkInput.removeAttribute('aria-invalid');
        hostInput.value = parsed.host;
        portInput.value = parsed.port;
        userInput.value = parsed.user;
        passInput.value = parsed.pass;
        passInput.disabled = false;
        clearInput.checked = false;
        state.passwordTouched = true;
        ['host', 'port', 'username', 'password'].forEach(function (key) {
            fieldErrors[key].textContent = '';
            fieldInputs[key].removeAttribute('aria-invalid');
        });
        linkStatus.className = 'pp-link-status is-ok';
        linkStatus.textContent = parsed.user !== ''
            ? 'لینک خوانده شد؛ میزبان، پورت، نام کاربری و رمز پر شدند. برای ذخیره، «ذخیره» را بزنید.'
            : 'لینک خوانده شد؛ میزبان و پورت پر شدند و نام کاربری و رمز قبلی پاک شد. برای ذخیره، «ذخیره» را بزنید.';
        return true;
    }

    function setBusy(on) {
        state.busy = on;
        saveBtn.disabled = on;
        testBtn.disabled = on;
        conflictConfirm.disabled = on;
        form.setAttribute('aria-busy', on ? 'true' : 'false');
    }

    function save(reassignIds) {
        if (state.busy) return;
        clearErrors();
        var data = payload();
        data.panel_ids = selectedPanelIds().join(',');
        data.reassign_ids = (reassignIds || []).join(',');
        setBusy(true);
        saveBtn.setAttribute('aria-label', 'در حال ذخیره…');
        apiPost('save', data, 30000).then(function (res) {
            setBusy(false);
            saveBtn.removeAttribute('aria-label');
            if (res.ok) {
                hideConflict();
                var created = !!res.created;
                var moved = res.reassigned && res.reassigned.length ? ' پنل‌های منتقل‌شده: ' + res.reassigned.join('، ') + '.' : '';
                var targetPage = created ? 1 : state.page;
                state.busy = false;
                closeModal();
                loadList(targetPage, (created ? 'پروکسی ذخیره شد.' : 'تغییرات پروکسی ذخیره شد و برای همهٔ پنل‌های متصل اعمال می‌شود.') + moved);
                return;
            }
            var p = res.payload || {};
            if (res.error === 'invalid') {
                showErrors(p.errors || {});
                showFormError(errorText('invalid'));
            } else if (res.error === 'duplicate_name') {
                showErrors({ name: errorText('duplicate_name') });
            } else if (res.error === 'conflict') {
                state.pendingConflicts = (p.conflicts || []).map(function (c) { return c.panel_id; });
                conflictList.textContent = '';
                (p.conflicts || []).forEach(function (c) {
                    var li = document.createElement('li');
                    li.textContent = '«' + c.panel_name + '» — اکنون متصل به «' + c.profile_name + '»';
                    conflictList.appendChild(li);
                });
                conflictBox.hidden = false;
                conflictConfirm.focus();
            } else if (res.error === 'shared_address') {
                var groups = (p.groups || []).map(function (g) { return g.join('، '); }).join(' | ');
                showFormError('این پنل‌ها آدرس API یکسانی دارند و باید پروکسی یکسانی داشته باشند؛ همه را با هم انتخاب یا از همه حذف کنید: ' + groups);
            } else if (res.error === 'not_found') {
                state.busy = false;
                closeModal();
                loadList(state.page, errorText('not_found'));
            } else {
                showFormError(errorText(res.error));
            }
        });
    }

    function resultRow(name) {
        var li = document.createElement('li');
        li.className = 'pp-result';
        var iconWrap = document.createElement('span');
        iconWrap.className = 'pp-result__icon';
        iconWrap.setAttribute('aria-hidden', 'true');
        var spinner = document.createElement('span');
        spinner.className = 'pp-spinner';
        iconWrap.appendChild(spinner);
        var body = document.createElement('div');
        body.className = 'pp-result__body';
        var title = document.createElement('span');
        title.className = 'pp-result__title';
        title.textContent = name;
        var detail = document.createElement('span');
        detail.className = 'pp-result__meta';
        detail.textContent = 'در حال تست…';
        body.appendChild(title);
        body.appendChild(document.createTextNode(' '));
        body.appendChild(detail);
        li.appendChild(iconWrap);
        li.appendChild(body);
        resultsBox.appendChild(li);
        return {
            done: function (kind, text, meta) {
                li.className = 'pp-result is-' + kind;
                iconWrap.textContent = '';
                iconWrap.appendChild(icon(kind === 'ok' ? 'ppIconOk' : 'ppIconFail'));
                detail.textContent = text + (meta ? ' · ' + meta : '');
            }
        };
    }

    function runTests() {
        if (state.busy) return;
        clearErrors();
        hideConflict();
        var ids = selectedPanelIds();
        if (hostInput.value.trim() === '' || portInput.value.trim() === '') {
            showErrors({ host: hostInput.value.trim() === '' ? 'برای تست، نام میزبان یا IP پروکسی را وارد کنید.' : '', port: portInput.value.trim() === '' ? 'برای تست، پورت را وارد کنید.' : '' });
            return;
        }
        if (!ids.length) {
            panelsError.textContent = 'برای تست، دست‌کم یک پنل انتخاب کنید.';
            return;
        }
        var base = payload();
        var queue = ids.slice();
        var passed = 0;
        var failed = 0;
        resultsBox.textContent = '';
        setBusy(true);
        state.testing = true;
        var runId = state.runSeq;
        testSummary.textContent = 'در حال تست ' + faNum(ids.length) + ' پنل…';

        function next() {
            if (runId !== state.runSeq) {
                setBusy(false);
                state.testing = false;
                return;
            }
            if (!queue.length || !state.testing) {
                setBusy(false);
                state.testing = false;
                testSummary.textContent = 'تست تمام شد: ' + faNum(passed) + ' موفق، ' + faNum(failed) + ' ناموفق از ' + faNum(ids.length) + ' پنل. چیزی ذخیره نشد.';
                return;
            }
            var id = queue.shift();
            var panel = null;
            state.panels.forEach(function (p) { if (p.id === id) panel = p; });
            var row = resultRow(panel ? panel.name : '#' + id);
            var data = {};
            Object.keys(base).forEach(function (k) { data[k] = base[k]; });
            data.panel_id = id;
            apiPost('test', data, 45000).then(function (res) {
                if (!res.ok) {
                    failed++;
                    var p = res.payload || {};
                    if (res.error === 'invalid' && p.errors) {
                        showErrors(p.errors);
                        queue = [];
                    }
                    row.done('fail', errorText(res.error), '');
                    if (res.error === 'auth' || res.error === 'forbidden' || res.error === 'csrf_invalid' || res.error === 'throttled') {
                        queue = [];
                    }
                } else if (res.passed) {
                    passed++;
                    row.done('ok', res.detail || 'اتصال موفق بود.', 'از طریق ' + res.endpoint + ' · ' + faNum(res.duration_ms) + ' میلی‌ثانیه');
                } else if (res.status === 'no_api' || res.status === 'unsupported' || res.status === 'skipped') {
                    row.done('neutral', (res.label ? res.label + ': ' : '') + (res.detail || ''), '');
                } else {
                    failed++;
                    var meta = [];
                    if (res.http) meta.push('HTTP ' + res.http);
                    meta.push(faNum(res.duration_ms) + ' میلی‌ثانیه');
                    row.done('fail', (res.label ? res.label + ': ' : '') + (res.detail || ''), meta.join(' · '));
                }
                next();
            });
        }
        next();
    }

    function openDelete(profile, trigger) {
        state.deleting = profile;
        state.lastFocus = trigger;
        deleteError.hidden = true;
        deleteError.textContent = '';
        deleteList.textContent = '';
        if (profile.panels.length) {
            deleteLead.textContent = 'با حذف «' + profile.name + '»، این پنل‌ها پروکسی خود را از دست می‌دهند و مستقیم متصل می‌شوند:';
            profile.panels.forEach(function (panel) {
                var li = document.createElement('li');
                li.textContent = panel.name;
                deleteList.appendChild(li);
            });
        } else {
            deleteLead.textContent = 'پروکسی «' + profile.name + '» به هیچ پنلی متصل نیست. حذف شود؟';
        }
        deleteModal.hidden = false;
        document.body.classList.add('pp-modal-open');
        window.setTimeout(function () { deleteConfirm.focus(); }, 30);
    }

    function closeDelete() {
        if (state.busy) return;
        deleteModal.hidden = true;
        document.body.classList.remove('pp-modal-open');
        state.deleting = null;
        if (state.lastFocus && document.body.contains(state.lastFocus)) {
            state.lastFocus.focus();
        } else {
            addBtn.focus();
        }
    }

    function confirmDelete() {
        if (!state.deleting || state.busy) return;
        var profile = state.deleting;
        state.busy = true;
        deleteConfirm.disabled = true;
        apiPost('delete', { id: profile.id, confirm: '1' }, 30000).then(function (res) {
            state.busy = false;
            deleteConfirm.disabled = false;
            if (!res.ok && res.error !== 'not_found') {
                deleteError.hidden = false;
                deleteError.textContent = errorText(res.error);
                return;
            }
            closeDelete();
            var notice = res.ok
                ? 'پروکسی «' + profile.name + '» حذف شد.' + (res.released && res.released.length ? ' پنل‌های ' + res.released.join('، ') + ' اکنون مستقیم متصل می‌شوند.' : '')
                : errorText('not_found');
            var targetPage = state.profiles.length <= 1 && state.page > 1 ? state.page - 1 : state.page;
            loadList(targetPage, notice);
        });
    }

    addBtn.addEventListener('click', function () { openAdd(addBtn); });
    prevBtn.addEventListener('click', function () { if (state.page > 1) loadList(state.page - 1); });
    nextBtn.addEventListener('click', function () { if (state.page < state.pages) loadList(state.page + 1); });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        save([]);
    });
    testBtn.addEventListener('click', runTests);
    conflictConfirm.addEventListener('click', function () { save(state.pendingConflicts.slice()); });
    conflictCancel.addEventListener('click', function () { hideConflict(); saveBtn.focus(); });

    linkApply.addEventListener('click', applyLink);
    linkInput.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            applyLink();
        }
    });
    linkInput.addEventListener('paste', function () {
        window.setTimeout(function () {
            if (linkInput.value.trim() !== '') applyLink();
        }, 0);
    });

    passInput.addEventListener('input', function () { state.passwordTouched = true; });
    passToggle.addEventListener('click', function () {
        var show = passInput.type === 'password';
        passInput.type = show ? 'text' : 'password';
        passToggle.setAttribute('aria-pressed', show ? 'true' : 'false');
        passToggle.setAttribute('aria-label', show ? 'پنهان کردن رمز عبور' : 'نمایش رمز عبور');
    });
    clearInput.addEventListener('change', function () {
        if (clearInput.checked) {
            passInput.value = '';
        }
        passInput.disabled = clearInput.checked;
    });
    panelFilter.addEventListener('input', filterPanels);

    Array.prototype.forEach.call(modal.querySelectorAll('[data-pp-close]'), function (node) {
        node.addEventListener('click', function () {
            var wasTesting = state.testing;
            state.testing = false;
            closeModal(wasTesting);
        });
    });
    Array.prototype.forEach.call(deleteModal.querySelectorAll('[data-pp-delete-close]'), function (node) {
        node.addEventListener('click', closeDelete);
    });
    deleteConfirm.addEventListener('click', confirmDelete);

    document.addEventListener('keydown', function (event) {
        if (!deleteModal.hidden) {
            if (event.key === 'Escape') { event.preventDefault(); closeDelete(); }
            else trapFocus(deleteModal, event);
            return;
        }
        if (!modal.hidden) {
            if (event.key === 'Escape') {
                event.preventDefault();
                var wasTesting = state.testing;
                state.testing = false;
                closeModal(wasTesting);
            }
            else trapFocus(modal, event);
        }
    });

    loadList(1);
})();
