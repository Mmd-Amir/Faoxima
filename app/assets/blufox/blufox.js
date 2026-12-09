(function () {
    'use strict';

    var tg = window.Telegram && window.Telegram.WebApp ? window.Telegram.WebApp : null;
    var root = document.getElementById('bfx-app');
    var API = new URL('../../api/blufox.php', window.location.href).toString();
    var FA = new Intl.NumberFormat('fa-IR');
    var state = {
        data: null,
        tab: 'home',
        busy: false,
        offset: 0,
        recent: { filter: 'all', page: 0, rows: [], total: 0, pageSize: 5, loaded: false, loading: false },
        deposits: { filter: 'all', page: 0, rows: [], total: 0, pageSize: 5, loaded: false, loading: false },
        accounts: null,
        cards: null,
        cardsNote: '',
        pickedDeposit: '',
        pickedCard: '',
        otp: false,
        showLogin: false,
        test: null,
        form: null,
        linkStatus: null,
        refreshTimer: null,
        refreshing: false,
        stateRequest: 0
    };

    var ICONS = {
        home: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg>',
        list: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01"/></svg>',
        plug: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 2v5M15 2v5M6 7h12v4a6 6 0 0 1-12 0zM12 17v5"/></svg>',
        gear: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.6 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.6-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>',
        refresh: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></svg>'
    };

    function icon(path) {
        return '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' + path + '</svg>';
    }

    ICONS.wallet = icon('<rect x="3" y="6" width="18" height="14" rx="3"/><path d="m5 6 11-3 1 3m0 6h4v4h-4a2 2 0 0 1 0-4Z"/>');
    ICONS.incoming = icon('<path d="M16 4v11m-4-4 4 4 4-4M4 11v6a3 3 0 0 0 3 3h11"/><path d="M4 7h4"/>');
    ICONS.check = icon('<circle cx="12" cy="12" r="8.5"/><path d="m8.5 12 2.3 2.3 4.7-4.7"/>');
    ICONS.review = icon('<path d="M9 3h6m-3 9V8m0 8h.01"/><circle cx="12" cy="12" r="8.5"/>');
    ICONS.bank = icon('<path d="M3 9h18l-9-6-9 6Zm2 11h14M7 10v7m5-7v7m5-7v7"/>');
    ICONS.card = icon('<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18m-14 5h3"/>');
    ICONS.receipt = icon('<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Zm3 5h6m-6 4h6"/>');
    ICONS.arrow = icon('<path d="M20 12H5m6-6-6 6 6 6"/>');

    var STATUS_CLASS = {
        connected: 'ok',
        stale_sync: 'warn',
        otp_required: 'warn',
        reauth_required: 'warn',
        disconnected: 'warn',
        account_missing: 'warn',
        reconnect_required: 'warn',
        proxy_failure: 'bad',
        gateway_failure: 'bad',
        setup_required: 'bad',
        route_invalid: 'bad',
        sync_incomplete: 'warn',
        sync_backlog: 'bad',
        sync_failed: 'bad'
    };

    var STATUS_HELP = {
        stale_sync: 'آخرین همگام‌سازی موفق قدیمی است. کرون «همگام‌سازی بلو فاکس» را بررسی کنید.',
        reconnect_required: 'نشست قبلی بلو روی این سرور قابل استفاده نیست؛ از بخش اتصال دوباره وارد حساب شوید.',
        otp_required: 'برای ادامه، کد تأیید ارسال‌شده از طرف بلو را در بخش اتصال وارد کنید.',
        reauth_required: 'نشست بلو منقضی شده است؛ از بخش اتصال دوباره وارد شوید.',
        disconnected: 'هنوز وارد حساب بلو نشده‌اید یا نشست بسته شده است.',
        account_missing: 'حساب و کارت دریافت را از بخش اتصال انتخاب کنید.',
        proxy_failure: 'اتصال از طریق پراکسی SOCKS5 برقرار نشد. تنظیمات پراکسی را بررسی و تست کنید.',
        gateway_failure: 'سرور به درگاه بلو دسترسی ندارد. مسیر اتصال (مستقیم یا SOCKS5) را تست کنید.',
        setup_required: 'PHP این سرور پیش‌نیازهای اتصال به بلو را ندارد؛ فهرست کامل در بخش تنظیمات آمده است.',
        route_invalid: 'مسیر SOCKS5 ذخیره‌شده قابل استفاده نیست (پروکسی حذف شده یا نامعتبر است). حالت SOCKS5 همچنان انتخاب‌شده است.',
        sync_incomplete: 'پویش تراکنش‌ها کامل نشد و از نقطه ثبت‌شده ادامه می‌یابد؛ فاکتورهای باز در انتظار می‌مانند و منقضی نمی‌شوند.',
        sync_backlog: 'ادامه امن پویش ممکن نشد؛ فاکتورهای باز در انتظار می‌مانند. واریزهای دوره عقب‌مانده را در بخش واریزها و بررسی تلگرام کنترل کنید.',
        sync_failed: 'پاسخ بانک قابل خواندن نبود یا ذخیره تراکنش‌ها ناموفق بود؛ نقطه همگام‌سازی تغییر نکرد و فاکتورها در انتظار می‌مانند.'
    };

    var DEPOSIT_STATUS = {
        confirmed: ['تأیید شده', 'ok'],
        pending: ['در حال پردازش', 'info'],
        review: ['منتظر تأیید ادمین', 'warn'],
        unmatched: ['تطبیق‌نیافته', 'bad'],
        ambiguous: ['مبهم', 'warn'],
        late: ['دیرهنگام', 'warn'],
        dismissed: ['کنار گذاشته شده', 'muted'],
        ignored: ['نادیده', 'muted']
    };

    var FILTERS = [
        ['all', 'همه'],
        ['confirmed', 'تأییدشده'],
        ['review', 'نیازمند بررسی'],
        ['unmatched', 'تطبیق‌نیافته'],
        ['ambiguous', 'مبهم'],
        ['late', 'دیرهنگام']
    ];

    function esc(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function num(n) {
        if (n === null || n === undefined || n === '' || isNaN(Number(n))) return '—';
        return FA.format(Number(n));
    }

    function tomanFromRial(rial) {
        if (rial === null || rial === undefined || isNaN(Number(rial))) return '—';
        return FA.format(Math.floor(Number(rial) / 10));
    }

    function nowSec() {
        return Math.floor(Date.now() / 1000) + state.offset;
    }

    function dt(ts) {
        if (!ts) return '—';
        try {
            return new Intl.DateTimeFormat('fa-IR-u-ca-persian', {
                year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Tehran'
            }).format(new Date(ts * 1000));
        } catch (e) {
            return new Date(ts * 1000).toLocaleString('fa-IR');
        }
    }

    function ago(ts) {
        if (!ts) return 'هرگز';
        var d = Math.max(0, nowSec() - ts);
        if (d < 60) return 'لحظاتی پیش';
        if (d < 3600) return num(Math.floor(d / 60)) + ' دقیقه پیش';
        if (d < 86400) return num(Math.floor(d / 3600)) + ' ساعت پیش';
        return num(Math.floor(d / 86400)) + ' روز پیش';
    }

    function haptic(kind) {
        try {
            if (tg && tg.HapticFeedback) {
                if (kind === 'ok' || kind === 'bad') tg.HapticFeedback.notificationOccurred(kind === 'ok' ? 'success' : 'error');
                else tg.HapticFeedback.impactOccurred('light');
            }
        } catch (e) {}
    }

    var toastTimer = null;
    function toast(message, kind) {
        var old = document.querySelector('.bfx-toast');
        if (old) old.remove();
        if (!message) return;
        var el = document.createElement('div');
        el.className = 'bfx-toast' + (kind ? ' ' + kind : '');
        el.textContent = message;
        document.body.appendChild(el);
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { el.remove(); }, 3600);
        if (kind) haptic(kind);
    }

    function api(action, payload) {
        var body = Object.assign({ action: action }, payload || {});
        return fetch(API, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Telegram-Init-Data': tg ? tg.initData : ''
            },
            body: JSON.stringify(body),
            cache: 'no-store',
            credentials: 'omit',
            referrerPolicy: 'no-referrer'
        }).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (json) {
                if (!json) throw new Error('پاسخ سرور قابل خواندن نیست.');
                if (!json.ok) {
                    var err = new Error((json.error && json.error.message) || 'درخواست ناموفق بود.');
                    err.code = json.error && json.error.code;
                    err.status = res.status;
                    throw err;
                }
                return json;
            });
        });
    }

    function setBusy(on) {
        state.busy = on;
        var buttons = root.querySelectorAll('button[data-act]');
        for (var i = 0; i < buttons.length; i++) {
            if (buttons[i].getAttribute('data-keep') !== '1') buttons[i].disabled = on;
        }
    }

    function run(promise, okMessage) {
        setBusy(true);
        return promise.then(function (json) {
            if (okMessage !== false) toast(json.message || okMessage || 'انجام شد', 'ok');
            return json;
        }).catch(function (err) {
            toast(err.message, 'bad');
            throw err;
        }).finally(function () {
            setBusy(false);
        });
    }

    function load(silent, action) {
        var request = ++state.stateRequest;
        return api(action || 'state').then(function (json) {
            if (request !== state.stateRequest) return null;
            state.data = json.data;
            state.offset = Number(json.data.server_now || 0) - Math.floor(Date.now() / 1000);
            if (state.form === null) state.form = formFromRoute(json.data.settings.route);
            if (json.data.overview.auth === 'otp_required') state.otp = true;
            if (!state.recent.loading && state.recent.page === 0) {
                state.recent.rows = json.data.recent.slice(0, state.recent.pageSize);
                state.recent.total = Number(json.data.recent_total ?? json.data.recent.length);
                state.recent.loaded = true;
            }
            render();
            return json.data;
        }).catch(function (err) {
            if (request !== state.stateRequest) return null;
            if (err.status === 401 || err.status === 403) {
                gate(err.message);
                return;
            }
            if (!silent) toast(err.message, 'bad');
            if (!state.data) gate(err.message);
        });
    }

    function gate(message) {
        root.innerHTML = '<div class="bfx-gate"><div class="bfx-logo" aria-hidden="true"></div><h1>بلو فاکس</h1><p>' + esc(message) + '</p></div>';
    }

    function chip(label, cls) {
        return '<span class="bfx-chip ' + esc(cls) + '">' + esc(label) + '</span>';
    }

    function header() {
        return '<header class="bfx-header"><div class="bfx-logo" aria-hidden="true"></div><div><h1>بلو فاکس</h1><small>مدیریت پرداخت‌های کارت‌به‌کارت</small></div><button type="button" class="bfx-icon-btn" data-act="refresh" aria-label="به‌روزرسانی" title="به‌روزرسانی"' + (state.refreshing ? ' aria-busy="true" disabled' : '') + '>' + ICONS.refresh + '</button></header>';
    }

    function nav() {
        var items = [['home', 'داشبورد', ICONS.home], ['deposits', 'واریزها', ICONS.list], ['connect', 'اتصال', ICONS.plug], ['settings', 'تنظیمات', ICONS.gear]];
        var html = '<nav class="bfx-nav" aria-label="بخش‌های بلو فاکس"><div class="bfx-nav-inner">';
        items.forEach(function (it) {
            html += '<button type="button" data-act="tab" data-keep="1" data-tab="' + it[0] + '"' + (state.tab === it[0] ? ' class="active" aria-current="page"' : '') + '><span class="bfx-nav-icon">' + it[2] + '</span><span>' + it[1] + '</span></button>';
        });
        return html + '</div></nav>';
    }

    function depositRow(row) {
        var meta = DEPOSIT_STATUS[row.status] || DEPOSIT_STATUS.pending;
        var sub = [dt(row.bank_at)];
        if (row.reference) sub.push('مرجع ' + row.reference);
        var side = chip(meta[0], meta[1]);
        if (row.order_id) side += '<small>فاکتور ' + esc(row.order_id) + '</small>';
        if (row.reviewable) side += '<button type="button" class="bfx-link-btn" data-act="review" data-id="' + esc(row.id) + '">بررسی در تلگرام</button>';
        return '<div class="bfx-tx"><div class="bfx-tx-icon ' + meta[1] + '">' + ICONS.incoming + '</div><div class="bfx-tx-main"><b>' + tomanFromRial(row.amount_rial) + ' <span>تومان</span></b><small>' + esc(sub.join(' · ')) + '</small>' + (row.note_label ? '<small class="bfx-tx-note">' + esc(row.note_label) + '</small>' : '') + '</div><div class="bfx-tx-side">' + side + '</div></div>';
    }

    function cardTitle(label, symbol) {
        return '<h2 class="bfx-card-title"><span aria-hidden="true">' + ICONS[symbol] + '</span>' + label + '</h2>';
    }

    function stat(label, value, symbol) {
        return '<div class="bfx-stat"><div class="bfx-stat-icon">' + ICONS[symbol] + '</div><div><span>' + label + '</span><b>' + esc(value) + '</b></div></div>';
    }

    function emptyState(message, iconName) {
        return '<div class="bfx-empty">' + ICONS[iconName] + '<span>' + message + '</span></div>';
    }

    function pagination(list, name) {
        var pages = Math.ceil(list.total / list.pageSize);
        if (pages <= 1) return '';
        return '<nav class="bfx-pagination" aria-label="صفحه‌بندی واریزها"><button type="button" data-act="deposit-page" data-list="' + name + '" data-step="-1"' + (list.loading || list.page === 0 ? ' disabled' : '') + '>قبلی</button><span aria-live="polite">' + (list.loading ? 'در حال دریافت…' : 'صفحه ' + num(list.page + 1) + ' از ' + num(pages)) + '</span><button type="button" data-act="deposit-page" data-list="' + name + '" data-step="1"' + (list.loading || list.page >= pages - 1 ? ' disabled' : '') + '>بعدی</button></nav>';
    }

    function renderHome() {
        var d = state.data;
        var ov = d.overview;
        var acc = d.account;
        var bal = ov.balance || {};
        var cls = STATUS_CLASS[ov.code] || 'warn';
        var html = '<div class="bfx-overview"><section class="bfx-balance">';
        html += '<div class="bfx-balance-top"><span class="bfx-balance-label">' + ICONS.wallet + 'موجودی قابل برداشت</span>' + chip(ov.label, cls) + '</div>';
        html += '<div class="bfx-balance-amount">' + (bal.available_rial === null || bal.available_rial === undefined ? '—' : tomanFromRial(bal.available_rial) + ' <small>تومان</small>') + '</div>';
        html += '<div class="bfx-balance-sub">' + (bal.at ? 'بروزرسانی ' + esc(ago(bal.at)) : 'موجودی هنوز خوانده نشده است') + '</div>';
        html += '<div class="bfx-balance-card"><span>' + ICONS.card + esc(acc.ready ? (acc.card_holder || acc.owner || 'کارت دریافت') : 'حساب انتخاب نشده') + '</span><bdi class="bfx-pan" dir="ltr">' + esc(acc.card_masked || '•••• •••• •••• ••••') + '</bdi></div>';
        html += '</section>';
        var counts = d.counts;
        html += '<div class="bfx-grid">';
        html += stat('آخرین همگام‌سازی', ago(ov.last_sync_ok_at), 'refresh');
        html += stat('مسیر فعال', ov.route.label, 'plug');
        html += stat('تأییدشده', d.records_error ? '—' : num(counts.confirmed), 'check');
        html += stat('نیازمند بررسی', d.records_error ? '—' : num(Number(counts.review) + Number(counts.unmatched) + Number(counts.ambiguous) + Number(counts.late)), 'review');
        html += '</div></div>';
        if (!ov.healthy) {
            var extra = ov.code === 'setup_required' && ov.requirements ? ov.requirements.missing.join('، ') : (ov.code === 'route_invalid' ? ov.route.error_label : (ov.code === 'sync_backlog' && ov.backlog ? ov.backlog.reason_label + ' بازه: ' + dt(ov.backlog.from) + ' تا ' + dt(ov.backlog.until) : ov.last_sync_error_label));
            html += '<div class="bfx-banner ' + (cls === 'bad' ? 'bad' : 'warn') + '"><div><b>' + esc(ov.label) + '</b><span>' + esc(STATUS_HELP[ov.code] || '') + (extra ? ' — ' + esc(extra) : '') + '</span></div></div>';
        }
        if (d.settings.enabled && acc.ready && ov.new_invoices_paused) {
            html += '<div class="bfx-banner warn"><div><b>ساخت فاکتور جدید موقتاً متوقف است</b><span>بلو فاکس تا یک همگام‌سازی موفق تازه و بدون خطای بعدی از فهرست روش‌های پرداخت مشتریان پنهان می‌ماند. فاکتورهای باز همچنان بررسی و تطبیق می‌شوند.</span></div></div>';
        }
        if (!d.settings.enabled) {
            html += '<div class="bfx-banner info"><div><b>درگاه بلو فاکس برای مشتریان غیرفعال است</b><span>پس از اتصال و انتخاب حساب، از بخش تنظیمات آن را فعال کنید.</span></div></div>';
        }
        if (d.records_error) {
            html += '<div class="bfx-banner bad"><div><b>گزارش واریزها در دسترس نیست</b><span>' + esc(d.records_error) + '</span></div></div>';
        }
        html += '<div class="bfx-dashboard-details"><section class="bfx-card"><div class="bfx-card-head">' + cardTitle('آخرین واریزها', 'incoming') + '<button type="button" class="bfx-link-btn" data-act="tab" data-keep="1" data-tab="deposits">همه واریزها' + ICONS.arrow + '</button></div>';
        if (d.records_error) {
            html += emptyState('گزارش واریزها در دسترس نیست.', 'review');
        } else if (!state.recent.rows.length) {
            html += emptyState('هنوز واریزی ثبت نشده است.', 'incoming');
        } else {
            state.recent.rows.forEach(function (row) { html += depositRow(row); });
            html += pagination(state.recent, 'recent');
        }
        html += '</section><section class="bfx-card"><div class="bfx-card-head">' + cardTitle('وضعیت حساب', 'bank') + chip(ov.auth_label, ov.auth === 'connected' ? 'ok' : 'warn') + '</div>';
        html += kv('حساب دریافت', acc.deposit_number_masked || '—', true);
        html += kv('شبا', acc.iban || '—', true);
        html += kv('کارت مقصد', acc.card_masked || '—', true);
        html += kv('آخرین همگام‌سازی موفق', ov.last_sync_ok_at ? dt(ov.last_sync_ok_at) : 'هرگز');
        html += kv('واریزی امروز', tomanFromRial(d.counts.today_rial) + ' تومان');
        html += kv('فاکتورهای باز', num(acc.open_invoices));
        html += '</section></div>';
        return html;
    }

    function kv(label, value, ltr) {
        return '<div class="bfx-kv"><span>' + esc(label) + '</span><b' + (ltr ? ' class="bfx-ltr"' : '') + '>' + esc(value) + '</b></div>';
    }

    function renderDeposits() {
        var dep = state.deposits;
        var html = '<div class="bfx-filters">';
        FILTERS.forEach(function (f) {
            html += '<button type="button" class="bfx-filter ' + (dep.filter === f[0] ? 'active' : '') + '" aria-pressed="' + (dep.filter === f[0]) + '" data-act="filter" data-keep="1" data-filter="' + f[0] + '">' + f[1] + '</button>';
        });
        html += '</div><section class="bfx-card"><div class="bfx-card-head">' + cardTitle('واریزهای ورودی', 'incoming') + '<span class="bfx-count">' + num(dep.total) + ' مورد</span></div>';
        html += '<p class="bfx-hint">واریزهای تطبیق‌نیافته، مبهم، دیرهنگام یا منتظر تأیید در صف بررسی بلو فاکس (تلگرام: مالی و گزارشات ← 🦊 بلو فاکس) و تب «واریزی‌ها و تطبیق» پنل وب قرار می‌گیرند.</p>';
        if (dep.loading && !dep.loaded) {
            html += '<div class="bfx-empty">در حال دریافت…</div>';
        } else if (!dep.loaded) {
            html += emptyState('فهرست واریزها دریافت نشد.', 'review');
        } else if (!dep.rows.length) {
            html += emptyState('موردی برای این فیلتر وجود ندارد.', 'incoming');
        } else {
            dep.rows.forEach(function (row) { html += depositRow(row); });
            html += pagination(dep, 'deposits');
        }
        return html + '</section>';
    }

    function probeCard(title, r, extra) {
        if (!r) return '';
        var cls = r.ok ? (r.status === 'warn' ? 'warn' : 'ok') : (r.status === 'not_configured' || r.status === 'unknown' || r.status === 'login_required' || r.status === 'otp_required' ? 'warn' : 'fail');
        var detail = r.message || '';
        if (!r.ok && r.stage_label) detail = 'مرحله خطا: ' + r.stage_label + ' — ' + detail;
        if (r.ok && r.latency_ms) detail += ' (' + num(r.latency_ms) + ' میلی‌ثانیه)';
        return '<div class="bfx-probe ' + cls + '"><span class="bfx-probe-dot"></span><div><b>' + esc(title) + '</b><p>' + esc(detail) + '</p>' + (extra ? '<p>' + esc(extra) + '</p>' : '') + '</div></div>';
    }

    function renderTest(t, heading) {
        if (!t || !t.tested_at) return '';
        var html = '<div class="bfx-note">' + esc(heading) + ' — ' + esc(dt(t.tested_at)) + ' — مسیر آزموده‌شده: ' + esc(t.active_route_label || (t.active_route === 'socks5' ? 'SOCKS5' : 'مستقیم')) + '</div>';
        if (t.requirements && !t.requirements.ok) {
            html += '<div class="bfx-banner bad"><div><b>پیش‌نیاز سرور فراهم نیست</b><span>' + esc((t.requirements.missing || []).join('، ')) + '</span></div></div>';
        }
        html += probeCard('۱. اتصال مستقیم به بلو (TLS و HTTP/2)', t.direct);
        html += probeCard('۲. اتصال به بلو از طریق SOCKS5', t.socks5);
        html += probeCard('۳. دسترسی به حساب بانکی (درخواست فقط‌خواندنی)', t.account, t.account && t.account.accounts ? num(t.account.accounts) + ' حساب در دسترس' : '');
        return html;
    }

    function segment(act, current, options) {
        var html = '<div class="bfx-segment">';
        options.forEach(function (o) {
            html += '<button type="button" data-act="' + act + '" data-keep="1" data-value="' + esc(o[0]) + '" aria-pressed="' + (current === o[0]) + '" class="' + (current === o[0] ? 'active' : '') + '">' + esc(o[1]) + '</button>';
        });
        return html + '</div>';
    }

    function renderRoute(s, ov) {
        var f = state.form;
        var html = '<section class="bfx-card"><div class="bfx-card-head">' + cardTitle('مسیر اتصال به بلو', 'plug') + chip(ov.route.label || 'مستقیم', ov.route.error ? 'bad' : 'info') + '</div>';
        html += '<p class="bfx-hint">این مسیر فقط برای درخواست‌های بلو فاکس استفاده می‌شود و روی پروکسی پنل‌های سرویس اثری ندارد. همگام‌سازی زمان‌بندی‌شده هم از همین مسیر ذخیره‌شده استفاده می‌کند.</p>';
        html += segment('mode', f.mode, [['direct', 'مستقیم'], ['socks5', 'SOCKS5']]);
        if (f.mode === 'socks5') {
            html += segment('source', f.source, [['profile', 'پروکسی ذخیره‌شده'], ['custom', 'پروکسی اختصاصی']]);
            if (f.source === 'profile') {
                if (!s.proxy_profiles.length) {
                    html += '<p class="bfx-note">هیچ پروکسی در «تنظیمات پروکسی» پنل وب ثبت نشده است؛ یکی ثبت کنید یا پروکسی اختصاصی وارد کنید.</p>';
                } else {
                    html += '<label class="bfx-field"><span>پروکسی</span><select class="bfx-input" id="px-profile" data-act="pick-profile" data-keep="1"><option value="">انتخاب کنید</option>';
                    s.proxy_profiles.forEach(function (p) {
                        html += '<option value="' + esc(p.id) + '"' + (String(f.profile_id) === String(p.id) ? ' selected' : '') + '>' + esc(p.name + ' — ' + p.endpoint + (p.has_auth ? ' (با احراز هویت)' : '')) + '</option>';
                    });
                    html += '</select></label>';
                }
            } else {
                html += '<label class="bfx-field"><span>چسباندن لینک SOCKS5 (اختیاری)</span><input class="bfx-input ltr" id="px-link" autocomplete="off" placeholder="socks5://user:pass@host:port یا https://t.me/socks?…"></label>';
                html += '<button type="button" class="bfx-btn secondary" data-act="link-apply" data-keep="1">خواندن لینک</button>';
                if (state.linkStatus) html += '<p class="bfx-note">' + esc(state.linkStatus) + '</p>';
                html += '<div class="bfx-row bfx-more"><label class="bfx-field"><span>نام میزبان یا IP</span><input class="bfx-input ltr" id="px-host" autocomplete="off" value="' + esc(f.host) + '"></label>';
                html += '<label class="bfx-field"><span>پورت</span><input class="bfx-input ltr" id="px-port" inputmode="numeric" value="' + esc(f.port) + '"></label></div>';
                html += '<div class="bfx-row"><label class="bfx-field"><span>نام کاربری (اختیاری)</span><input class="bfx-input ltr" id="px-user" autocomplete="off" value="' + esc(f.username) + '"></label>';
                html += '<label class="bfx-field"><span>رمز عبور (اختیاری)</span><input class="bfx-input ltr" id="px-pass" type="password" autocomplete="new-password" value="' + esc(f.password) + '" placeholder="' + (f.has_password && !f.clear_password ? 'ذخیره شده؛ برای تغییر وارد کنید' : '') + '"></label></div>';
                if (f.has_password) html += '<label class="bfx-switch"><div><b>حذف رمز ذخیره‌شده پراکسی</b></div><input type="checkbox" id="px-clear"' + (f.clear_password ? ' checked' : '') + '></label>';
            }
            html += '<p class="bfx-note">در حالت SOCKS5 نام درگاه بلو روی خود پراکسی تبدیل می‌شود (socks5h)، مانند «تنظیمات پروکسی» پنل وب.</p>';
        }
        html += '<div class="bfx-more"><button type="button" class="bfx-btn" data-act="test">تست اتصال با مقادیر فعلی فرم</button>';
        html += '<button type="button" class="bfx-btn secondary" data-act="route-save">ذخیره مسیر اتصال</button></div>';
        html += '<p class="bfx-note">تست هیچ تنظیمی را ذخیره نمی‌کند و فقط درخواست‌های فقط‌خواندنی می‌فرستد؛ هیچ انتقال وجهی انجام نمی‌شود.</p>';
        html += renderTest(state.test || (ov.last_test && ov.last_test.tested_at ? ov.last_test : null), state.test ? 'نتیجه تست' : 'آخرین تست');
        return html + '</section>';
    }

    function renderConnect() {
        var d = state.data;
        var s = d.settings;
        var ov = d.overview;
        var html = renderRoute(s, ov);

        html += '<section class="bfx-card"><div class="bfx-card-head">' + cardTitle('حساب بلو', 'bank') + chip(ov.auth_label, ov.auth === 'connected' ? 'ok' : 'warn') + '</div>';
        if (state.otp) {
            html += '<p class="bfx-hint">کد تأییدی که بانک پیامک کرده است را وارد کنید.</p>';
            html += '<label class="bfx-field"><span>کد تأیید</span><input class="bfx-input ltr" id="bl-otp" inputmode="numeric" autocomplete="one-time-code" maxlength="8"></label>';
            html += '<button type="button" class="bfx-btn fox" data-act="otp">تأیید کد</button>';
            html += '<button type="button" class="bfx-btn secondary" data-act="login-show">ورود مجدد</button>';
        } else if (ov.auth !== 'connected' || state.showLogin) {
            html += '<p class="bfx-hint">نام کاربری و رمز فقط به سرور فاکسیما ارسال و به‌صورت رمزنگاری‌شده نگه‌داری می‌شوند تا نشست بانکی بدون گوشی ادمین تمدید شود؛ در مرورگر ذخیره نمی‌شوند.</p>';
            html += '<label class="bfx-field"><span>نام کاربری بلو</span><input class="bfx-input ltr" id="bl-user" autocomplete="username"></label>';
            html += '<label class="bfx-field"><span>رمز عبور</span><input class="bfx-input ltr" id="bl-pass" type="password" autocomplete="current-password"></label>';
            html += '<button type="button" class="bfx-btn fox" data-act="login">ورود به حساب بلو</button>';
        } else {
            html += '<p class="bfx-hint">نشست بلو فعال است و سرور بدون نیاز به گوشی ادمین تراکنش‌ها را می‌خواند.</p>';
            html += '<button type="button" class="bfx-btn secondary" data-act="login-show">اتصال مجدد</button>';
            html += '<button type="button" class="bfx-btn danger" data-act="logout">قطع اتصال حساب</button>';
        }
        html += '</section>';

        html += '<section class="bfx-card">' + cardTitle('حساب و کارت دریافت', 'card') + '<p class="bfx-hint">مشتریان به این کارت واریز می‌کنند و فقط تراکنش‌های ورودی همین حساب تطبیق داده می‌شوند.</p>';
        if (d.account.ready) {
            html += kv('حساب فعلی', d.account.deposit_number_masked, true);
            html += kv('کارت فعلی', d.account.card_masked, true);
        }
        html += '<button type="button" class="bfx-btn secondary" data-act="accounts">دریافت حساب‌ها از بلو</button>';
        if (state.accounts) {
            if (!state.accounts.length) html += '<div class="bfx-empty">حسابی پیدا نشد.</div>';
            html += '<div class="bfx-more">';
            state.accounts.forEach(function (a) {
                var active = state.pickedDeposit === a.deposit_number;
                html += '<label class="bfx-option' + (active ? ' active' : '') + '"><input type="radio" name="bfx-acc" data-act="pick-acc" data-keep="1" value="' + esc(a.deposit_number) + '"' + (active ? ' checked' : '') + '><div><b class="bfx-ltr">' + esc(a.deposit_number_masked) + '</b><small>' + esc((a.type || '') + (a.owner ? ' • ' + a.owner : '')) + '</small><small>موجودی: ' + tomanFromRial(a.available_rial) + ' تومان</small></div></label>';
            });
            html += '</div>';
        }
        if (state.pickedDeposit) {
            html += '<div class="bfx-more">';
            if (state.cards && state.cards.length) {
                state.cards.forEach(function (c) {
                    var active = state.pickedCard === c.card_number;
                    html += '<label class="bfx-option' + (active ? ' active' : '') + '"><input type="radio" name="bfx-card" data-act="pick-card" data-keep="1" value="' + esc(c.card_number) + '"' + (active ? ' checked' : '') + '><div><b class="bfx-ltr">' + esc(c.masked) + '</b><small>' + esc(c.valid ? 'کارت معتبر' : 'شماره کارت نامعتبر') + '</small></div></label>';
                });
            } else if (state.cards) {
                var keep = d.account.card_verified && d.account.deposit_number === state.pickedDeposit;
                html += '<p class="bfx-note">' + esc((state.cardsNote ? state.cardsNote + ' ' : '') + (keep ? 'بلو کارتی برای این حساب برنگرداند؛ با ذخیره، کارت تأییدشده قبلی حفظ می‌شود.' : 'بلو کارتی برای این حساب برنگرداند؛ کارت فقط پس از تأیید بلو ذخیره می‌شود. بعداً دوباره تلاش کنید.')) + '</p>';
            } else {
                html += '<div class="bfx-empty">در حال دریافت کارت‌ها…</div>';
            }
            html += '<label class="bfx-field"><span>نام صاحب کارت (نمایش به مشتری)</span><input class="bfx-input" id="acc-holder" value="' + esc(d.account.card_holder || '') + '"></label>';
            html += '<button type="button" class="bfx-btn" data-act="acc-save">ذخیره حساب دریافت</button></div>';
        }
        html += '</section>';
        return html;
    }

    function renderSettings() {
        var s = state.data.settings;
        var html = '<section class="bfx-card">' + cardTitle('درگاه پرداخت', 'wallet');
        html += '<label class="bfx-switch"><div><b>فعال بودن بلو فاکس</b><small>نمایش در فهرست روش‌های پرداخت ربات و مینی‌اپ</small></div><input type="checkbox" id="st-enabled"' + (s.enabled ? ' checked' : '') + '></label>';
        html += '<label class="bfx-switch"><div><b>تأیید خودکار</b><small>در صورت خاموش بودن، واریز تطبیق‌یافته منتظر تأیید ادمین می‌ماند.</small></div><input type="checkbox" id="st-auto"' + (s.auto_confirm ? ' checked' : '') + '></label>';
        html += '<label class="bfx-field"><span>نام نمایشی برای مشتریان</span><input class="bfx-input" id="st-name" maxlength="' + esc(s.display_name_max) + '" value="' + esc(s.display_name) + '"></label>';
        html += '</section><section class="bfx-card">' + cardTitle('رسید مشتری', 'receipt');
        html += '<label class="bfx-switch"><div><b>ارسال رسید</b><small>رسید فقط مدرک بررسی است و به‌تنهایی فاکتور را تسویه نمی‌کند.</small></div><input type="checkbox" id="st-receipt"' + (s.receipt_enabled ? ' checked' : '') + '></label>';
        html += '<label class="bfx-field"><span>تأخیر ارسال رسید (دقیقه پس از ساخت فاکتور، کمتر از مهلت پرداخت)</span><input class="bfx-input ltr" id="st-delay" inputmode="numeric" value="' + esc(s.receipt_delay_min) + '"></label>';
        html += '</section><section class="bfx-card">' + cardTitle('تطبیق واریز و بررسی', 'check');
        html += '<label class="bfx-field"><span>محدوده پیشنهاد تطبیق (± تومان)</span><input class="bfx-input ltr" id="st-range" inputmode="numeric" value="' + esc(s.suggest_range_toman) + '"></label>';
        html += '<label class="bfx-field"><span>واریز دارای اختلاف مبلغ</span><select class="bfx-input" id="st-mode"><option value="review"' + (s.match_mode !== 'auto' ? ' selected' : '') + '>بررسی ادمین</option><option value="auto"' + (s.match_mode === 'auto' ? ' selected' : '') + '>تأیید خودکار در محدوده</option></select></label>';
        html += '</section><section class="bfx-card">' + cardTitle('فاکتور و مبلغ', 'card');
        html += '<label class="bfx-field"><span>مهلت پرداخت فاکتور (دقیقه، ' + num(s.lifetime_bounds[0]) + ' تا ' + num(s.lifetime_bounds[1]) + ')</span><input class="bfx-input ltr" id="st-life" inputmode="numeric" value="' + esc(s.lifetime_min) + '"></label>';
        html += '<div class="bfx-row"><label class="bfx-field"><span>کمترین کارمزد شناسایی (تومان)</span><input class="bfx-input ltr" id="st-fmin" inputmode="numeric" value="' + esc(s.fee_min) + '"></label>';
        html += '<label class="bfx-field"><span>بیشترین کارمزد شناسایی (تومان)</span><input class="bfx-input ltr" id="st-fmax" inputmode="numeric" value="' + esc(s.fee_max) + '"></label></div>';
        html += '<div class="bfx-row"><label class="bfx-field"><span>حداقل مبلغ (تومان)</span><input class="bfx-input ltr" id="st-amin" inputmode="numeric" value="' + esc(s.amount_min) + '"></label>';
        html += '<label class="bfx-field"><span>حداکثر مبلغ (تومان)</span><input class="bfx-input ltr" id="st-amax" inputmode="numeric" value="' + esc(s.amount_max) + '"></label></div>';
        html += '<p class="bfx-note">مبلغ قابل پرداخت هر فاکتور = مبلغ سفارش + یک کارمزد شناسایی یکتا در این بازه، تا بین فاکتورهای فعال همین حساب تکراری نباشد.</p>';
        if (s.cashback) html += '</section>' + renderCashbackSettings(s.cashback, s.cashback_scope_options);
        html += '<div class="bfx-more"><button type="button" class="bfx-btn" data-act="settings-save">ذخیره تنظیمات</button></div></section>';
        var req = state.data.overview.requirements || { ok: true, items: [] };
        html += '<section class="bfx-card"><div class="bfx-card-head">' + cardTitle('پیش‌نیازهای سرور', 'gear') + chip(req.ok ? 'کامل' : 'ناقص', req.ok ? 'ok' : 'bad') + '</div>';
        html += '<p class="bfx-hint">بلو فاکس مستقیماً از PHP به بانک وصل می‌شود و به سرویس یا فرایند جداگانه نیاز ندارد.</p>';
        (req.items || []).forEach(function (item) {
            html += '<div class="bfx-kv"><span>' + esc(item.label) + '</span><b>' + chip(item.ok ? 'موجود' : 'ناموجود', item.ok ? 'ok' : 'bad') + '</b></div>';
        });
        html += '</section>';
        return html;
    }

    function renderCashbackSettings(config, scopeOptions) {
        var customDays = config.target.indexOf('custom:') === 0 ? config.target.slice(7) : '';
        var target = customDays ? 'custom' : config.target;
        var targets = { all: 'همهٔ کاربران', firstpurchase: 'فقط اولین خرید', custom: 'کاربران تازه‌ثبت‌نام‌شده' };
        var html = '<section class="bfx-card">' + cardTitle('کش‌بک بلو فاکس', 'wallet');
        html += '<p class="bfx-note">درصدی از مبلغ سفارش پس از تکمیل پرداخت به کیف پول مشتری اضافه می‌شود. صفر یعنی کش‌بک غیرفعال است.</p>';
        html += '<label class="bfx-field"><span>درصد کش‌بک</span><input class="bfx-input ltr" id="st-cashback-percent" inputmode="numeric" value="' + esc(config.percent) + '"></label>';
        html += '<label class="bfx-field"><span>جامعهٔ هدف</span><select class="bfx-input" id="st-cashback-target" data-act="cashback-target">';
        Object.keys(targets).forEach(function (key) {
            html += '<option value="' + key + '"' + (target === key ? ' selected' : '') + '>' + targets[key] + '</option>';
        });
        html += '</select></label><label class="bfx-field" id="st-cashback-days-field"' + (target === 'custom' ? '' : ' hidden') + '><span>حداکثر روز از ثبت‌نام</span><input class="bfx-input ltr" id="st-cashback-days" inputmode="numeric" value="' + esc(customDays) + '"></label>';
        html += '<fieldset class="bfx-cashback-scopes"><legend>پرداخت‌های مشمول</legend>';
        Object.keys(scopeOptions).forEach(function (key) {
            html += '<label><input type="checkbox" name="cashback-scope" value="' + esc(key) + '"' + (config.scopes.indexOf(key) >= 0 ? ' checked' : '') + '>' + esc(scopeOptions[key]) + '</label>';
        });
        return html + '</fieldset>';
    }

    function render() {
        if (!state.data) return;
        var body = state.tab === 'deposits' ? renderDeposits() : (state.tab === 'connect' ? renderConnect() : (state.tab === 'settings' ? renderSettings() : renderHome()));
        root.innerHTML = header() + '<main class="bfx-content bfx-page-' + state.tab + '">' + body + '</main>' + nav();
        if (tg && tg.BackButton) {
            try {
                if (state.tab === 'home') tg.BackButton.hide(); else tg.BackButton.show();
            } catch (e) {}
        }
    }

    function val(id) {
        var el = document.getElementById(id);
        return el ? String(el.value || '').trim() : '';
    }

    function checked(id) {
        var el = document.getElementById(id);
        return !!(el && el.checked);
    }

    function normalizeDigits(s) {
        return String(s || '').replace(/[۰-۹]/g, function (c) { return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c)); }).replace(/[٠-٩]/g, function (c) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(c)); });
    }

    function digits(s) {
        return normalizeDigits(s).replace(/\D+/g, '');
    }

    function formFromRoute(route) {
        return {
            mode: route.mode === 'socks5' ? 'socks5' : 'direct',
            source: route.source === 'profile' ? 'profile' : 'custom',
            profile_id: route.profile_id ? String(route.profile_id) : '',
            host: route.host || '',
            port: route.port ? String(route.port) : '',
            username: route.username || '',
            password: '',
            has_password: !!route.has_password,
            clear_password: false
        };
    }

    function syncForm() {
        var f = state.form;
        if (!f) return;
        var map = { 'px-host': 'host', 'px-port': 'port', 'px-user': 'username', 'px-profile': 'profile_id' };
        Object.keys(map).forEach(function (id) {
            var el = document.getElementById(id);
            if (el) f[map[id]] = String(el.value || '').trim();
        });
        var pass = document.getElementById('px-pass');
        if (pass) f.password = pass.value;
        var clear = document.getElementById('px-clear');
        if (clear) f.clear_password = clear.checked;
    }

    function routePayload() {
        syncForm();
        var f = state.form;
        return {
            route: {
                mode: f.mode,
                source: f.source,
                profile_id: Number(f.profile_id) || 0,
                host: f.host,
                port: digits(f.port),
                username: f.username,
                password: f.password,
                keep_password: f.has_password && !f.clear_password && f.password === '',
                clear_password: f.clear_password
            }
        };
    }

    function parseLink(raw) {
        var text = String(raw || '').trim();
        if (text === '') return { ok: false, error: 'ابتدا لینک SOCKS5 را در کادر بچسبانید.' };
        var host = '', port = '', user = '', pass = '';
        try {
            var tgm = text.match(/^https?:\/\/(?:www\.)?t\.me\/socks\/?\?([^#]*)(?:#.*)?$/i);
            var sk = text.match(/^socks5h?:\/\/([^\s]+)$/i);
            if (tgm) {
                var params = {};
                tgm[1].split('&').forEach(function (pair) {
                    if (pair === '') return;
                    var at = pair.indexOf('=');
                    var key = (at === -1 ? pair : pair.slice(0, at)).toLowerCase();
                    if (!Object.prototype.hasOwnProperty.call(params, key)) params[key] = decodeURIComponent(at === -1 ? '' : pair.slice(at + 1));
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
                    user = decodeURIComponent(colon === -1 ? userInfo : userInfo.slice(0, colon));
                    pass = colon === -1 ? '' : decodeURIComponent(userInfo.slice(colon + 1));
                }
                if (hostPort.charAt(0) === '[') {
                    var close = hostPort.indexOf(']');
                    if (close === -1 || hostPort.charAt(close + 1) !== ':') return { ok: false, error: 'آدرس IPv6 یا پورت در لینک socks5 درست نوشته نشده است.' };
                    host = hostPort.slice(1, close);
                    port = hostPort.slice(close + 2);
                } else {
                    var lastColon = hostPort.lastIndexOf(':');
                    if (lastColon === -1) return { ok: false, error: 'پورت در لینک socks5 مشخص نشده است؛ قالب درست: socks5://user:pass@host:port' };
                    host = hostPort.slice(0, lastColon);
                    port = hostPort.slice(lastColon + 1);
                }
            } else {
                return { ok: false, error: 'قالب لینک شناخته نشد؛ فقط لینک‌های https://t.me/socks?… و socks5://… پشتیبانی می‌شوند.' };
            }
        } catch (e) {
            return { ok: false, error: 'رمزگذاری درصدی (URL-encoding) لینک نامعتبر است.' };
        }
        if (host === '' || /[\s\/@]/.test(host)) return { ok: false, error: 'نام میزبان یا IP در لینک پیدا نشد یا نامعتبر است.' };
        if (!/^[0-9]{1,5}$/.test(port) || parseInt(port, 10) < 1 || parseInt(port, 10) > 65535) return { ok: false, error: 'پورت لینک باید عددی بین ۱ تا ۶۵۵۳۵ باشد.' };
        if (user === '' && pass !== '') return { ok: false, error: 'لینک رمز عبور دارد اما نام کاربری ندارد.' };
        return { ok: true, host: host, port: port, user: user, pass: pass };
    }

    async function loadDeposits(list, page, filter) {
        if (list.loading) return false;
        list.loading = true;
        render();
        try {
            var json = await api('deposits', { filter: filter, page: page });
            var size = Number(json.data.page_size) || list.pageSize;
            var last = Math.max(0, Math.ceil(json.data.total / size) - 1);
            if (page > last) {
                page = last;
                json = await api('deposits', { filter: filter, page: page });
            }
            list.page = page;
            list.pageSize = size;
            list.filter = filter;
            list.total = Number(json.data.total);
            list.rows = json.data.rows.slice(0, size);
            list.loaded = true;
            return true;
        } catch (err) {
            toast(err.message, 'bad');
            return false;
        } finally {
            list.loading = false;
            if (state.tab === (list === state.recent ? 'home' : 'deposits')) render();
        }
    }

    async function refresh() {
        if (state.refreshing) return;
        state.refreshing = true;
        render();
        try {
            var data = await load(false, 'refresh');
            if (!data) return;
            var depositsUpdated = state.tab === 'deposits'
                ? await loadDeposits(state.deposits, state.deposits.page, state.deposits.filter)
                : (state.tab !== 'home' || state.recent.page === 0 || await loadDeposits(state.recent, 0, 'all'));
            if (data.refresh_error) toast(data.refresh_error, 'bad');
            else if (depositsUpdated) toast('اطلاعات به‌روز شد.', 'ok');
        } finally {
            state.refreshing = false;
            var button = root.querySelector('[data-act="refresh"]');
            if (button) {
                button.disabled = state.busy;
                button.removeAttribute('aria-busy');
            }
        }
    }

    function onClick(ev) {
        var el = ev.target.closest('[data-act]');
        if (!el || !root.contains(el)) return;
        var act = el.getAttribute('data-act');
        if (state.busy && el.getAttribute('data-keep') !== '1') return;
        syncForm();
        if (act === 'tab') {
            state.tab = el.getAttribute('data-tab');
            haptic();
            render();
            if (state.tab === 'deposits' && !state.deposits.loaded) loadDeposits(state.deposits, 0, state.deposits.filter);
            window.scrollTo(0, 0);
            return;
        }
        if (act === 'refresh') {
            haptic();
            refresh();
            return;
        }
        if (act === 'filter') {
            loadDeposits(state.deposits, 0, el.getAttribute('data-filter'));
            return;
        }
        if (act === 'deposit-page') {
            var list = el.getAttribute('data-list') === 'recent' ? state.recent : state.deposits;
            var page = list.page + Number(el.getAttribute('data-step'));
            if (page >= 0 && page < Math.ceil(list.total / list.pageSize)) loadDeposits(list, page, list.filter);
            return;
        }
        if (act === 'review') {
            run(api('review_open', { deposit_id: Number(el.getAttribute('data-id')) }));
            return;
        }
        if (act === 'mode' || act === 'source') {
            state.form[act] = el.getAttribute('data-value');
            render();
            return;
        }
        if (act === 'link-apply') {
            var linkEl = document.getElementById('px-link');
            var parsed = parseLink(linkEl ? linkEl.value : '');
            if (linkEl) linkEl.value = '';
            if (!parsed.ok) {
                state.linkStatus = parsed.error;
            } else {
                state.form.host = parsed.host;
                state.form.port = parsed.port;
                state.form.username = parsed.user;
                state.form.password = parsed.pass;
                state.form.clear_password = false;
                state.linkStatus = 'لینک خوانده شد؛ مقادیر را بررسی و سپس تست یا ذخیره کنید.';
            }
            render();
            return;
        }
        if (act === 'test') {
            var testPayload = routePayload();
            run(api('test', testPayload), 'تست انجام شد').then(function (json) {
                state.test = json.data.test;
                return load(true);
            }).catch(function () {});
            return;
        }
        if (act === 'route-save') {
            var payload = routePayload();
            run(api('route_save', payload)).then(function (json) {
                state.form = formFromRoute(json.data.route);
                state.linkStatus = null;
                return load(true);
            }).catch(function () {});
            return;
        }
        if (act === 'login-show') {
            state.otp = false;
            state.showLogin = true;
            render();
            return;
        }
        if (act === 'login') {
            var userEl = document.getElementById('bl-user');
            var passInput = document.getElementById('bl-pass');
            var username = userEl ? userEl.value.trim() : '';
            var password = passInput ? passInput.value : '';
            if (passInput) passInput.value = '';
            if (!username || !password) {
                toast('نام کاربری و رمز عبور را وارد کنید.', 'bad');
                return;
            }
            run(api('login', { username: username, password: password })).then(function (json) {
                password = '';
                state.otp = !!json.data.otp_required;
                state.showLogin = false;
                return load(true);
            }).catch(function () { password = ''; });
            return;
        }
        if (act === 'otp') {
            var code = digits(val('bl-otp'));
            var otpEl = document.getElementById('bl-otp');
            if (otpEl) otpEl.value = '';
            run(api('otp', { code: code })).then(function () {
                state.otp = false;
                return load(true);
            }).catch(function () {});
            return;
        }
        if (act === 'logout') {
            if (!window.confirm('اتصال حساب بلو قطع شود؟ تا اتصال مجدد، واریزها خوانده نمی‌شوند و فاکتورهای باز در انتظار می‌مانند.')) return;
            run(api('logout')).then(function () {
                state.showLogin = false;
                return load(true);
            }).catch(function () {});
            return;
        }
        if (act === 'accounts') {
            run(api('accounts'), false).then(function (json) {
                state.accounts = json.data.accounts;
                state.pickedDeposit = '';
                state.cards = null;
                render();
            }).catch(function () {});
            return;
        }
        if (act === 'acc-save') {
            var hasCards = !!(state.cards && state.cards.length);
            var card = hasCards ? state.pickedCard : '';
            if (!state.pickedDeposit || !state.cards || (hasCards && !card)) {
                toast('حساب و کارت را انتخاب کنید.', 'bad');
                return;
            }
            run(api('select_account', { deposit_number: state.pickedDeposit, card_number: card, card_holder: val('acc-holder') })).then(function () {
                state.accounts = null;
                state.cards = null;
                state.pickedDeposit = '';
                state.pickedCard = '';
                return load(true);
            }).catch(function () {});
            return;
        }
        if (act === 'settings-save') {
            var settings = {
                display_name: val('st-name'),
                receipt_enabled: checked('st-receipt'),
                receipt_delay_min: Number(digits(val('st-delay'))),
                suggest_range_toman: Number(digits(val('st-range'))),
                match_mode: val('st-mode'),
                enabled: checked('st-enabled'),
                auto_confirm: checked('st-auto'),
                lifetime_min: Number(digits(val('st-life'))),
                fee_min: Number(digits(val('st-fmin'))),
                fee_max: Number(digits(val('st-fmax'))),
                amount_min: Number(digits(val('st-amin'))),
                amount_max: Number(digits(val('st-amax')))
            };
            if (state.data.settings.cashback) {
                var percent = normalizeDigits(val('st-cashback-percent'));
                var target = val('st-cashback-target');
                var days = normalizeDigits(val('st-cashback-days'));
                var scopes = Array.from(root.querySelectorAll('input[name="cashback-scope"]:checked'), function (input) { return input.value; });
                if (!/^\d+$/.test(percent) || Number(percent) > 100) {
                    toast('درصد کش‌بک باید یک عدد صحیح بین ۰ تا ۱۰۰ باشد.', 'bad');
                    return;
                }
                if (target === 'custom' && (!/^\d+$/.test(days) || Number(days) < 1 || Number(days) > 9999)) {
                    toast('تعداد روزها باید بین ۱ تا ۹۹۹۹ باشد.', 'bad');
                    return;
                }
                if (!scopes.length) {
                    toast('حداقل یک نوع پرداخت را برای کش‌بک انتخاب کنید.', 'bad');
                    return;
                }
                settings.cashback = { percent: Number(percent), target: target === 'custom' ? 'custom:' + Number(days) : target, scopes: scopes };
            }
            run(api('settings_save', settings)).then(function () { return load(true); }).catch(function () {});
        }
    }

    function onChange(ev) {
        var el = ev.target;
        if (!el || !el.getAttribute) return;
        var act = el.getAttribute('data-act');
        if (act === 'pick-acc') {
            state.pickedDeposit = el.value;
            state.pickedCard = '';
            state.cards = null;
            state.cardsNote = '';
            render();
            api('cards', { deposit_number: el.value }).then(function (json) {
                state.cards = json.data.cards || [];
                state.cardsNote = json.data.available ? '' : (json.data.message || '');
                if (state.cards.length === 1) state.pickedCard = state.cards[0].card_number;
                render();
            }).catch(function (err) {
                state.cards = [];
                state.cardsNote = err.message;
                render();
            });
        } else if (act === 'pick-card') {
            state.pickedCard = el.value;
            render();
        } else if (act === 'cashback-target') {
            document.getElementById('st-cashback-days-field').hidden = el.value !== 'custom';
        } else if (act === 'pick-profile' && state.form) {
            state.form.profile_id = el.value;
        }
    }

    function applyTheme() {
        try {
            if (tg.setHeaderColor) tg.setHeaderColor('#ffffff');
            if (tg.setBackgroundColor) tg.setBackgroundColor('#f3f7fc');
            if (tg.setBottomBarColor) tg.setBottomBarColor('#f3f7fc');
        } catch (e) {}
    }

    function start() {
        if (!tg || !tg.initData) {
            gate('این صفحه فقط از داخل ربات تلگرام و توسط مدیر قابل باز شدن است.');
            return;
        }
        try {
            tg.ready();
            tg.expand();
        } catch (e) {}
        applyTheme();
        try {
            tg.onEvent('themeChanged', applyTheme);
            tg.BackButton.onClick(function () {
                state.tab = 'home';
                render();
            });
        } catch (e) {}
        root.addEventListener('click', onClick);
        root.addEventListener('change', onChange);
        load(false);
        state.refreshTimer = setInterval(function () {
            if (document.visibilityState === 'visible' && state.tab === 'home' && !state.busy && !state.refreshing) load(true);
        }, 30000);
    }

    start();
})();
