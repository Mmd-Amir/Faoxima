import { durationCardsHtml, bindDurationCards, customPriceSummaryHtml, updateCustomPriceSummary } from '../custom-duration.js?v=1';
import { call } from '../api.js?v=0.0.53';
import {
    escapeHtml, fmtPrice, fmtGb, fmtDays, fmtIpLimit, fmtSymbolicLimit, skeletonList, emptyState, toast, fmtNumber,
} from '../utils.js?v=0.0.52';
import { hapticImpact, hapticNotify, showConfirm, getInitDataUnsafe } from '../telegram.js?v=0.0.52';
import { getBuyDraft, setBuyDraft, clearBuyDraft } from '../state.js';
import { icon } from '../icons.js?v=0.0.52';
import { showVerifyPending } from '../card-verify.js?v=0.0.10';
import {
    fmtNum, renderMethodCard, handleInitResult, resolveWalletChoice, walletBreakdownHtml, inlinePaymentSummaryHtml,
} from '../payment-ui.js?v=0.0.84';


let _successModulePromise = null;
function loadSuccessModule() {
    if (_successModulePromise) return _successModulePromise;
    const cfg = (typeof window !== 'undefined' && window.__APP_CONFIG__) || {};
    const ver = (cfg.version || cfg.cacheBust || Date.now()).toString();
    try {
        const url = new URL('./service-success.js', import.meta.url);
        url.searchParams.set('v', `${ver}-0.0.3`);
        _successModulePromise = import(url.href).catch((err) => {
            console.warn('[buy] dynamic import of service-success.js with cache-bust failed, retrying plain', err);
            _successModulePromise = null;
            return import('./service-success.js');
        });
    } catch (e) {
        _successModulePromise = import('./service-success.js');
    }
    return _successModulePromise;
}


function renderFallbackSuccess(view, res) {
    const u = String(res?.service?.username || '—');
    const id = String(res?.order_id || res?.service?.id || '—');
    view.innerHTML = `
        <article class="card card-window card-bare">
            <header class="card-window-bar">
                <span class="dots"><span></span><span></span><span></span></span>
                <span class="window-url">faoxima/buy/success</span>
            </header>
            <div class="card-body" style="text-align:center">
                <div style="font-size:48px;line-height:1;color:var(--green);margin:8px 0">
                    ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                </div>
                <h2 style="margin:8px 0;font-size:20px">سرویس شما با موفقیت ساخته شد</h2>
                <p class="muted">جزئیات و کانفیگ سرویس برای شما در تلگرام ارسال شد.</p>
                <div class="kv mt-md">
                    <span class="kv-label">کد پیگیری</span>
                    <span class="kv-value mono gold">${escapeHtml(id)}</span>
                </div>
                <div class="kv">
                    <span class="kv-label">نام کاربری</span>
                    <span class="kv-value mono">${escapeHtml(u)}</span>
                </div>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/services/${encodeURIComponent(u)}" class="btn btn-primary btn-block" style="flex:1">مشاهده سرویس</a>
                    <a href="#/" class="btn btn-ghost btn-block" style="flex:1">خانه</a>
                </div>
            </div>
        </article>`;
}

const STEPS = [
    { key: 'panel',     label: 'موقعیت' },
    { key: 'category',  label: 'دسته‌بندی' },
    { key: 'time',      label: 'زمان' },
    { key: 'product',   label: 'سرویس' },
    { key: 'confirm',   label: 'تایید' },
];

const FA_NUMS = ['۱', '۲', '۳', '۴', '۵'];
const STEP_DETAILS = [
    { title: 'از اینجا، متصل شو.', text: 'موقعیت دلخواهت را انتخاب کن؛ بعد سرویس را متناسب با نیازت بساز.', ico: 'globe' },
    { title: 'انتخابی برای تو.', text: 'دسته‌بندی دلخواهت را پیدا کن یا همهٔ سرویس‌ها را ببین.', ico: 'fileText' },
    { title: 'مدت اشتراک تو.', text: 'مدت اشتراک را انتخاب کن تا سرویس‌های متناسب را ببینی.', ico: 'calendar' },
    { title: 'پلن مناسب تو.', text: 'حجم، مدت و قیمت را مقایسه کن و پلن مناسب خودت را بردار.', ico: 'box' },
    { title: 'یک قدم تا اتصال.', text: 'جزئیات انتخابت را بررسی کن و خرید را تکمیل کن.', ico: 'checkCircle' },
];

export async function buy(view) {
    const draft = getBuyDraft();

    let step = computeStep(draft);

    function render() {
        const detail = STEP_DETAILS[step];
        view.innerHTML = `
            <article class="buy-shell" aria-label="خرید سرویس">
                <header class="buy-topline">
                    <span class="buy-eyebrow">${icon('plus')} خرید سرویس</span>
                    <span class="buy-step-count">مرحله ${FA_NUMS[step]} <span>از ${FA_NUMS[4]}</span></span>
                </header>
                <ol class="buy-steps" aria-label="مراحل خرید">
                    ${STEPS.map((s, i) => `<li class="${i < step ? 'is-done' : ''} ${i === step ? 'is-active' : ''}" ${i === step ? 'aria-current="step"' : ''}><span class="buy-step-dot">${i < step ? icon('check') : FA_NUMS[i]}</span><span>${escapeHtml(s.label)}</span></li>`).join('')}
                </ol>
                <section class="buy-hero">
                    <div class="buy-hero-copy"><span class="buy-hero-kicker">${step === 4 ? 'بررسی و تأیید سفارش' : 'انتخاب ' + escapeHtml(STEPS[step].label)}</span><h1>${detail.title}</h1><p>${detail.text}</p></div>
                    <div class="buy-orbit" aria-hidden="true"><span class="buy-orbit-ring"></span><span class="buy-orbit-core">${icon(detail.ico)}</span><span class="buy-orbit-spark">${icon('check')}</span></div>
                </section>
                ${draft.panel ? `<div class="buy-selection" aria-label="انتخاب‌های شما"><span>${icon('pin')} ${escapeHtml(draft.panel.name)}</span>${draft.timeDay ? `<span>${icon('calendar')} ${escapeHtml(fmtDays(draft.timeDay))}</span>` : ''}${draft.product ? `<span>${icon('box')} ${escapeHtml(fmtGb(draft.product.traffic_gb))}</span>` : ''}</div>` : ''}
                <div id="buy-step-host" class="buy-content" data-step="${STEPS[step].key}"></div>
            </article>
        `;

        const host = view.querySelector('#buy-step-host');

        if (step === 0) renderPanelStep(host);
        else if (step === 1) renderCategoryStep(host);
        else if (step === 2) renderTimeStep(host);
        else if (step === 3) renderProductStep(host);
        else if (step === 4) renderConfirmStep(host);
    }

    function back() {
        if (step === 0) return;


        let target = step - 1;


        while (target > 0) {
            if (target === 2 && draft.timeDay === '') {
                target--;
                continue;
            }
            if (target === 1 && draft.categoryId === '') {
                target--;
                continue;
            }
            break;
        }


        if (target <= 3) {
            delete draft.product;
            delete draft.customService;
        }
        if (target <= 2) delete draft.timeDay;
        if (target <= 1) delete draft.categoryId;
        if (target <= 0) delete draft.panel;

        setBuyDraft(draft);
        step = computeStep(draft);
        render();
    }

    function persistAndNext() {
        setBuyDraft(draft);
        step = computeStep(draft);
        render();
    }


    async function renderPanelStep(host) {
        host.innerHTML = `
            <div class="buy-list-heading"><h2>موقعیت‌های موجود</h2><span>برای ادامه، یک موقعیت انتخاب کن</span></div>
            <div id="panel-list" class="list mt-md">${skeletonList(4)}</div>
        `;
        try {
            const res = await call('countries');
            const list = Array.isArray(res?.obj) ? res.obj : [];
            const $list = host.querySelector('#panel-list');
            if (!list.length) {
                $list.innerHTML = emptyState('پنلی موجود نیست', 'در حال حاضر هیچ موقعیتی برای خرید فعال نیست.');
                return;
            }
            $list.innerHTML = list.map((p) => `
                <button class="plan" data-id="${escapeHtml(p.id)}" data-custom="${p.is_custom ? '1' : '0'}" data-username="${p.is_username ? '1' : '0'}" data-username-required="${p.is_username_required ? '1' : '0'}" data-username-random="${p.is_username_random ? '1' : '0'}" data-note="${p.is_note ? '1' : '0'}" data-name="${escapeHtml(p.name)}">
                    <span class="buy-location-icon" aria-hidden="true">${icon('globe')}</span>
                    <div class="plan-info">
                        <div class="plan-title">${escapeHtml(p.name)}</div>
                        <div class="plan-meta">
                            ${p.is_custom ? `<span>${icon('box')} حجم سفارشی</span>` : ''}
                            ${p.is_username ? `<span>${icon('user')} نام کاربری دلخواه${p.is_username_required ? ' (ضروری)' : ''}</span>` : ''}
                            ${!p.is_custom && !p.is_username ? '<span class="buy-location-caption">مشاهدهٔ پلن‌ها و تعرفه‌ها</span>' : ''}
                        </div>
                    </div>
                    <div class="plan-price">
                        <span class="buy-card-arrow">${icon('arrowLeft')}</span>
                    </div>
                </button>
            `).join('');

            $list.querySelectorAll('.plan').forEach((btn) => {
                btn.addEventListener('click', () => {
                    hapticImpact('light');
                    draft.panel = {
                        id: btn.dataset.id,
                        name: btn.dataset.name,
                        is_custom: btn.dataset.custom === '1',
                        is_username: btn.dataset.username === '1',
                        is_username_required: btn.dataset.usernameRequired === '1',
                        is_username_random: btn.dataset.usernameRandom === '1',
                        is_note: btn.dataset.note === '1',
                    };
                    persistAndNext();
                });
            });
        } catch (err) {
            host.querySelector('#panel-list').innerHTML = errorBlock(err);
        }
    }

    async function renderCategoryStep(host) {
        host.innerHTML = `
            ${backRow('بازگشت')}
            <div class="buy-list-heading"><h2>دسته‌بندی سرویس‌ها</h2><span>متناسب با استفادهٔ تو</span></div>
            <div id="cat-list" class="list mt-md">${skeletonList(3)}</div>
        `;
        wireBackBtn(host);

        try {
            const res = await call('categories', { params: { country_id: draft.panel.id } });
            const list = Array.isArray(res?.obj) ? res.obj : [];
            const $list = host.querySelector('#cat-list');


            if (!list.length) {
                draft.categoryId = '';
                persistAndNext();
                return;
            }


            $list.innerHTML = `
                <button class="plan" data-id=""><div class="plan-info"><div class="plan-title">همه دسته‌ها</div><div class="plan-meta">بدون فیلتر</div></div><div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div></button>
                ${list.map((c) => `
                    <button class="plan" data-id="${escapeHtml(c.id)}">
                        <div class="plan-info"><div class="plan-title">${escapeHtml(c.name)}</div></div>
                        <div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div>
                    </button>
                `).join('')}
            `;
            $list.querySelectorAll('.plan').forEach((btn) => {
                btn.addEventListener('click', () => {
                    hapticImpact('light');
                    draft.categoryId = btn.dataset.id || '';
                    persistAndNext();
                });
            });
        } catch (err) {
            host.querySelector('#cat-list').innerHTML = errorBlock(err);
        }
    }

    async function renderTimeStep(host) {
        host.innerHTML = `
            ${backRow('بازگشت')}
            <div class="buy-list-heading"><h2>مدت اشتراک</h2><span>زمان مناسب را انتخاب کن</span></div>
            <div id="time-list" class="list mt-md">${skeletonList(3)}</div>
        `;
        wireBackBtn(host);

        try {
            const res = await call('time_ranges', { params: { country_id: draft.panel.id } });
            const list = Array.isArray(res?.obj) ? res.obj : [];
            const $list = host.querySelector('#time-list');

            if (!list.length) {
                draft.timeDay = '';
                persistAndNext();
                return;
            }

            $list.innerHTML = `
                <button class="plan" data-day=""><div class="plan-info"><div class="plan-title">همه مدت‌ها</div><div class="plan-meta">بدون فیلتر</div></div><div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div></button>
                ${list.map((t) => `
                    <button class="plan" data-day="${escapeHtml(t.day)}">
                        <div class="plan-info"><div class="plan-title">${escapeHtml(t.name)}</div></div>
                        <div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div>
                    </button>
                `).join('')}
            `;
            $list.querySelectorAll('.plan').forEach((btn) => {
                btn.addEventListener('click', () => {
                    hapticImpact('light');
                    draft.timeDay = btn.dataset.day || '';
                    persistAndNext();
                });
            });
        } catch (err) {
            host.querySelector('#time-list').innerHTML = errorBlock(err);
        }
    }

    async function renderProductStep(host) {
        host.innerHTML = `
            ${backRow('بازگشت')}
            <div class="buy-list-heading"><h2>پلن‌های قابل انتخاب</h2><span>انتخاب کن و ادامه بده</span></div>
            ${draft.panel.is_custom ? `
                <div class="buy-mode-switch mt-md mb-md">
                    <button class="chip is-active" data-mode="catalog">${icon('fileText')} کاتالوگ</button>
                    <button class="chip" data-mode="custom">${icon('box')} حجم سفارشی</button>
                </div>
            ` : ''}
            <div id="prod-host"></div>
        `;
        wireBackBtn(host);

        const $prodHost = host.querySelector('#prod-host');

        let mode = 'catalog';
        if (draft.panel.is_custom) {
            host.querySelectorAll('[data-mode]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    host.querySelectorAll('[data-mode]').forEach((b) => b.classList.remove('is-active'));
                    btn.classList.add('is-active');
                    mode = btn.dataset.mode;
                    if (mode === 'catalog') renderCatalog($prodHost);
                    else renderCustom($prodHost);
                });
            });
        }

        renderCatalog($prodHost);

        async function renderCatalog(target) {
            target.innerHTML = `<div class="list mt-sm">${skeletonList(4)}</div>`;
            try {
                const params = { country_id: draft.panel.id };
                if (draft.categoryId) params.category_id = draft.categoryId;
                if (draft.timeDay)    params.time_range_day = draft.timeDay;
                const res = await call('services', { params });
                const list = Array.isArray(res?.obj) ? res.obj : [];
                if (!list.length) {
                    target.innerHTML = emptyState('سرویسی یافت نشد', 'با این تنظیمات هیچ سرویسی موجود نیست.');
                    return;
                }
                target.innerHTML = `
                    <div class="list mt-sm">
                        ${list.map((p) => `
                            <button class="plan" data-id="${escapeHtml(p.id)}" data-name="${escapeHtml(p.name)}" data-traffic="${escapeHtml(p.traffic_gb)}" data-time="${escapeHtml(p.time_days)}" data-price="${escapeHtml(p.price)}" data-iplimit="${escapeHtml(p.ip_limit || 0)}" data-ipguard="${p.ip_limit_guard_active ? '1' : '0'}" data-symlimit="${p.symbolic_limit_enabled ? '1' : '0'}" data-symlimitusers="${escapeHtml(p.symbolic_limit_users || 0)}" data-hwidlimit="${escapeHtml(p.hwid_limit || 0)}" data-hwidsupported="${p.hwid_limit_supported ? '1' : '0'}" data-fxquote="${escapeHtml(p.fx_quote || '')}" data-regular="${escapeHtml(p.regular_price || 0)}" data-discount="${escapeHtml(p.discount_percent || 0)}">
                                <div class="plan-info">
                                    <div class="plan-title">${escapeHtml(p.name)}</div>
                                    <div class="plan-meta">
                                        <span>${icon('box')} ${escapeHtml(fmtGb(p.traffic_gb))}</span>
                                        <span>${icon('calendar')} ${escapeHtml(fmtDays(p.time_days))}</span>
                                        ${fmtSymbolicLimit(p) ? `<span>${icon('users')} ${escapeHtml(fmtSymbolicLimit(p))}</span>` : (p.ip_limit_guard_active ? `<span>${icon('users')} ${escapeHtml(fmtIpLimit(p.ip_limit))}</span>` : '')}
                                    </div>
                                </div>
                                <div class="plan-price">
                                    ${Number(p.discount_percent) > 0 ? `<span class="plan-discount"><span class="plan-discount__pct">${escapeHtml(fmtNumber(p.discount_percent))}٪</span><del class="plan-discount__old">${escapeHtml(fmtNumber(p.regular_price))}</del></span>` : ''}
                                    <span class="amt">${escapeHtml(fmtPrice(p.price))}</span>
                                </div>
                            </button>
                        `).join('')}
                    </div>
                `;
                target.querySelectorAll('.plan').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        hapticImpact('medium');
                        draft.product = {
                            id: btn.dataset.id,
                            name: btn.dataset.name,
                            traffic_gb: Number(btn.dataset.traffic),
                            time_days: Number(btn.dataset.time),
                            price: Number(btn.dataset.price),
                            ip_limit: Number(btn.dataset.iplimit),
                            ip_limit_guard_active: btn.dataset.ipguard === '1',
                            symbolic_limit_enabled: btn.dataset.symlimit === '1',
                            symbolic_limit_users: Number(btn.dataset.symlimitusers),
                            hwid_limit: Number(btn.dataset.hwidlimit),
                            hwid_limit_supported: btn.dataset.hwidsupported === '1',
                            fx_quote: btn.dataset.fxquote || '',
                            regular_price: Number(btn.dataset.regular),
                            discount_percent: Number(btn.dataset.discount),
                            custom: false,
                        };
                        delete draft.customService;
                        persistAndNext();
                    });
                });
            } catch (err) {
                target.innerHTML = errorBlock(err);
            }
        }

        async function renderCustom(target) {
            target.innerHTML = `<div class="card" style="padding:14px">${skeletonList(2)}</div>`;
            try {
                const res = await call('custom_price', {
                    params: { country_id: draft.panel.id, traffic_gb: '0', time_days: '0' },
                });
                const obj = res?.obj || {};
                const tMin = Number(obj.traffic_min || 0);
                const tMax = Number(obj.traffic_max || tMin || 1);
                const dMin = Number(obj.time_min || 0);
                const dMax = Number(obj.time_max || dMin || 1);

                if (tMax <= 0 || dMax <= 0 || obj.price === false) {
                    target.innerHTML = emptyState('حجم سفارشی فعال نیست', 'این موقعیت امکان حجم سفارشی ندارد.');
                    return;
                }

                let trafficVal = tMin;
                const tariffs = Object.entries(obj.duration_tariffs || {});
                if (obj.duration_pricing && tariffs.length === 0) {
                    target.innerHTML = emptyState('تعرفه‌ای موجود نیست', 'برای مدت‌های مجاز تعرفه‌ای تعریف نشده است.');
                    return;
                }
                let timeVal = obj.duration_pricing ? Number(tariffs[0][0]) : dMin;

                target.innerHTML = `
                    <div class="card" style="padding:16px">
                        <div class="range-row">
                            <label>حجم (گیگابایت) <span class="v" id="t-val">${fmtNumber(trafficVal)}</span></label>
                            <input id="t-range" class="range-input" type="range" min="${tMin}" max="${tMax}" step="1" value="${trafficVal}" />
                            <div class="muted mono" style="font-size:11px">حداقل: ${fmtNumber(tMin)} GB · حداکثر: ${fmtNumber(tMax)} GB</div>
                        </div>
                        <div class="range-row mt-md">
                            <label>مدت زمان (روز) <span class="v" id="d-val">${fmtNumber(timeVal)}</span></label>
                            ${obj.duration_pricing ? durationCardsHtml(obj.duration_tariffs, timeVal) : `<input id="d-range" class="range-input" type="range" min="${dMin}" max="${dMax}" step="1" value="${timeVal}" />`}
                            <div class="muted mono" style="font-size:11px">حداقل: ${fmtNumber(dMin)} روز · حداکثر: ${fmtNumber(dMax)} روز</div>
                        </div>
                        ${customPriceSummaryHtml()}
                        <button class="btn btn-primary btn-block mt-md" id="pick-custom" disabled><span>تایید و ادامه</span><span class="arrow">${icon('select', 'class="ico"')}</span></button>
                    </div>
                `;
                const $tRange = target.querySelector('#t-range');
                const $dRange = target.querySelector('#d-range');
                const $tVal = target.querySelector('#t-val');
                const $dVal = target.querySelector('#d-val');
                const $summary = target.querySelector('[data-price-summary]');
                const $pick = target.querySelector('#pick-custom');
                let currentQuote = null;
                let priceFetchSeq = 0;
                async function recalc() {
                    trafficVal = Number($tRange.value);
                    if ($dRange) timeVal = Number($dRange.value);
                    const volume = trafficVal;
                    const days = timeVal;
                    $tVal.textContent = fmtNumber(volume);
                    $dVal.textContent = fmtNumber(days);
                    const seq = ++priceFetchSeq;
                    currentQuote = null;
                    $pick.disabled = true;
                    const knownTariff = obj.duration_pricing ? Number(obj.duration_tariffs?.[days]) : NaN;
                    updateCustomPriceSummary($summary, { volume, days, tariff: Number.isFinite(knownTariff) ? knownTariff : null });
                    try {
                        const r = await call('custom_price', {
                            params: { country_id: draft.panel.id, traffic_gb: String(volume), time_days: String(days) },
                        });
                        if (seq !== priceFetchSeq || !$summary.isConnected) return;
                        const quote = r?.obj;
                        if (!quote || quote.price === false || quote.price === null || quote.price === undefined || !Number.isFinite(quote.price) || Number(quote.price) < 0
                            || quote.price_per_gb === null || quote.price_per_gb === undefined || !Number.isFinite(quote.price_per_gb) || quote.price_per_gb < 0) {
                            throw new Error('قیمت معتبر دریافت نشد؛ دوباره تلاش کنید.');
                        }
                        currentQuote = { ...quote, volume, days };
                        updateCustomPriceSummary($summary, { volume, days, tariff: Number(quote.price_per_gb), total: Number(quote.price), state: 'ready' });
                        $pick.disabled = false;
                    } catch (err) {
                        if (seq !== priceFetchSeq || !$summary.isConnected) return;
                        currentQuote = null;
                        updateCustomPriceSummary($summary, { volume, days, state: 'error', message: err.message || 'خطا در محاسبه قیمت' });
                    }
                }
                $tRange.addEventListener('input', recalc);
                if ($dRange) $dRange.addEventListener('input', recalc);
                bindDurationCards(target, (days) => { timeVal = days; recalc(); });
                recalc();

                $pick.addEventListener('click', () => {
                    if ($pick.disabled || !currentQuote || currentQuote.volume !== Number($tRange.value) || currentQuote.days !== timeVal) return;
                    hapticImpact('medium');
                    const quote = currentQuote;
                    draft.product = {
                        id: 'customvolume',
                        name: 'سرویس سفارشی',
                        traffic_gb: quote.volume,
                        time_days: quote.days,
                        price: Number(quote.price),
                        fx_quote: quote.fx_quote || '',
                        regular_price: Number(quote.regular_price || 0),
                        discount_percent: Number(quote.discount_percent || 0),
                        price_per_gb: quote.price_per_gb,
                        duration_pricing: quote.duration_pricing,
                        custom: true,
                    };
                    draft.customService = { traffic_gb: quote.volume, time_days: quote.days };
                    persistAndNext();
                });
            } catch (err) {
                target.innerHTML = errorBlock(err);
            }
        }
    }

    async function renderConfirmStep(host) {
        const p = draft.product || {};
        const showUsername = !!draft.panel?.is_username;
        const usernameRequired = !!draft.panel?.is_username_required;
        const usernameRandom = !!draft.panel?.is_username_random;
        const showNote = !!draft.panel?.is_note;
        const autoDiscount = Number(p.discount_percent) > 0 && Number(p.regular_price) > Number(p.price);

        host.innerHTML = `
            ${backRow('بازگشت')}
            <div class="buy-list-heading"><h2>خلاصهٔ سفارش</h2><span>جزئیات سرویس انتخابی تو</span></div>

            <div class="card buy-order-card" style="padding:16px">
                <div class="kv"><span class="kv-label">${icon('pin')} موقعیت</span><span class="kv-value">${escapeHtml(draft.panel.name)}</span></div>
                <div class="kv"><span class="kv-label">${icon('fileText')} سرویس</span><span class="kv-value">${escapeHtml(p.name)}</span></div>
                <div class="kv"><span class="kv-label">${icon('box')} حجم</span><span class="kv-value">${escapeHtml(fmtGb(p.traffic_gb))}</span></div>
                <div class="kv"><span class="kv-label">${icon('calendar')} مدت زمان</span><span class="kv-value">${escapeHtml(fmtDays(p.time_days))}</span></div>
                ${fmtSymbolicLimit(p) ? `<div class="kv"><span class="kv-label">${icon('users')} تعداد کاربر مجاز</span><span class="kv-value">${escapeHtml(fmtSymbolicLimit(p))}</span></div>` : (p.ip_limit_guard_active ? `<div class="kv"><span class="kv-label">${icon('users')} تعداد کاربر مجاز</span><span class="kv-value">${escapeHtml(fmtIpLimit(p.ip_limit))}</span></div>` : '')}
                ${(p.hwid_limit_supported && Number(p.hwid_limit) > 0) ? `<div class="kv"><span class="kv-label">${icon('mobileDevice')} محدودیت دستگاه</span><span class="kv-value">${escapeHtml(String(p.hwid_limit))} دستگاه</span></div>` : ''}
                ${p.duration_pricing ? `<div class="kv"><span class="kv-label">تعرفه هر گیگابایت</span><span class="kv-value" id="buy-tariff">${fmtNumber(p.price_per_gb)} تومان/GB</span></div>` : ''}
                <div class="kv" id="buy-auto-base"${autoDiscount ? '' : ' hidden'}><span class="kv-label">${icon('note')} ${p.custom ? 'مبلغ عادی' : 'قیمت پایه'}</span><span class="kv-value"><del class="buy-price-old">${escapeHtml(fmtPrice(p.regular_price))}</del></span></div>
                <div class="kv" id="buy-auto-pct"${autoDiscount ? '' : ' hidden'}><span class="kv-label">${icon('gift')} تخفیف ویژه</span><span class="kv-value buy-discount-pct">${escapeHtml(fmtNumber(p.discount_percent))}٪</span></div>
                <div class="kv"><span class="kv-label">${icon('wallet')} مبلغ قابل پرداخت</span><span class="kv-value gold" id="buy-price">${escapeHtml(fmtPrice(p.price))}</span></div>
            </div>

            ${showUsername ? `
                <div class="form-row mt-md">
                    <label for="custom-username">نام کاربری دلخواه ${usernameRequired ? '<span style="color:#e74c3c">(ضروری)</span>' : '(اختیاری)'}</label>
                    <div style="display:flex;gap:8px;align-items:center">
                        <input id="custom-username" type="text" placeholder="مثلا alireza" maxlength="40" style="flex:1" ${usernameRequired ? 'required' : ''} />
                        ${usernameRandom ? '<button type="button" id="gen-random-username" class="btn btn-ghost" style="white-space:nowrap;padding:8px 14px;min-height:auto">🎲 رندوم</button>' : ''}
                    </div>
                    ${usernameRequired ? '<small class="muted" style="display:block;margin-top:4px;font-size:11px">⚠️ برای این پنل، انتخاب نام کاربری اجباری است و سرویس بدون نام ساخته نمی‌شود.</small>' : ''}
                </div>
            ` : ''}
            ${showNote ? `
                <div class="form-row">
                    <label for="custom-note">یادداشت (اختیاری)</label>
                    <input id="custom-note" type="text" placeholder="یادداشت کوتاه..." maxlength="120" />
                </div>
            ` : ''}

            <div class="form-row" id="buy-discount-row">
                <label for="buy-discount">کد تخفیف (اختیاری)</label>
                <input id="buy-discount" type="text" autocomplete="off" placeholder="در صورت داشتن کد تخفیف وارد کنید" maxlength="60" />
                ${autoDiscount ? '<small class="muted" style="display:block;margin-top:4px;font-size:11px">تخفیف ویژه به‌صورت خودکار اعمال شده است؛ کد تخفیف فقط در صورتی استفاده می‌شود که قیمت کمتری بدهد.</small>' : ''}
            </div>

            <button class="btn btn-primary btn-block mt-md" id="do-purchase">
                <span>پرداخت و ساخت سرویس</span>
                <span class="arrow">${icon('select', 'class="ico"')}</span>
            </button>
            <p class="muted mono mt-sm" style="font-size:11px;text-align:center">با کلیک روی دکمه بالا، مبلغ از کیف پول شما کسر خواهد شد.</p>

            <!-- Host containers used by the inline payment branch when
                 the wallet balance is short of the service price. They
                 stay empty until the server returns requires_payment=true. -->
            <div id="inline-pay-host" class="mt-md"></div>
        `;
        wireBackBtn(host);

        function paintAutoDiscount() {
            const active = Number(p.discount_percent) > 0 && Number(p.regular_price) > Number(p.price);
            const baseRow = host.querySelector('#buy-auto-base');
            const pctRow = host.querySelector('#buy-auto-pct');
            if (baseRow) {
                baseRow.hidden = !active;
                const old = baseRow.querySelector('.buy-price-old');
                if (old) old.textContent = fmtPrice(p.regular_price);
            }
            if (pctRow) {
                pctRow.hidden = !active;
                const pct = pctRow.querySelector('.buy-discount-pct');
                if (pct) pct.textContent = `${fmtNumber(p.discount_percent)}٪`;
            }
        }

        host.querySelector('#gen-random-username')?.addEventListener('click', () => {
            const $input = host.querySelector('#custom-username');
            if (!$input) return;
            const tgUser = getInitDataUnsafe()?.user || {};
            if (tgUser.username) {
                const suffix = String(Math.floor(Math.random() * 1000)).padStart(3, '0');
                $input.value = tgUser.username.toLowerCase().replace(/_/g, '-').slice(0, 28) + '-' + suffix;
            } else {
                const letters = Array.from({ length: 3 }, () => String.fromCharCode(97 + Math.floor(Math.random() * 26))).join('');
                $input.value = 'u' + (tgUser.id || '0') + '-' + letters;
            }
        });

        const $btn = host.querySelector('#do-purchase');
        $btn.addEventListener('click', async () => {
            const customUsername = host.querySelector('#custom-username')?.value?.trim() || '';
            const customNote = host.querySelector('#custom-note')?.value?.trim() || '';
            const discountCode = host.querySelector('#buy-discount')?.value?.trim() || '';

            if (usernameRequired && !customUsername) {
                toast('برای این پنل نام کاربری دلخواه ضروری است؛ لطفاً نام کاربری انتخاب کنید.', 'error');
                host.querySelector('#custom-username')?.focus();
                return;
            }
            if (usernameRequired && !/^[A-Za-z0-9_.-]{3,40}$/.test(customUsername)) {
                toast('نام کاربری معتبر نیست. فقط حروف انگلیسی، عدد، _ . - مجاز است (۳ تا ۴۰ کاراکتر).', 'error');
                host.querySelector('#custom-username')?.focus();
                return;
            }

            if (p.custom) {
                $btn.disabled = true;
                try {
                    const quoted = await call('custom_price', { params: {
                        country_id: draft.panel.id, traffic_gb: String(draft.customService.traffic_gb),
                        time_days: String(draft.customService.time_days), discount_code: discountCode,
                    } });
                    const previousDiscount = Number(p.discount_percent) || 0;
                    p.price = Number(quoted.obj.price);
                    p.fx_quote = quoted.obj.fx_quote || '';
                    p.regular_price = Number(quoted.obj.regular_price || 0);
                    p.discount_percent = Number(quoted.obj.discount_percent || 0);
                    p.price_per_gb = quoted.obj.price_per_gb;
                    if (previousDiscount !== p.discount_percent) setBuyDraft(draft);
                    paintAutoDiscount();
                    p.duration_pricing = quoted.obj.duration_pricing;
                    const shownPrice = host.querySelector('#buy-price');
                    if (shownPrice) shownPrice.textContent = fmtPrice(p.price);
                    const shownTariff = host.querySelector('#buy-tariff');
                    if (shownTariff) {
                        shownTariff.textContent = `${fmtNumber(p.price_per_gb)} تومان/GB`;
                        shownTariff.parentElement.hidden = !p.duration_pricing;
                    }
                } catch (err) {
                    toast(err.message || 'خطا در محاسبه قیمت', 'error');
                    return;
                } finally {
                    $btn.disabled = false;
                }
            }

            const autoActive = Number(p.discount_percent) > 0 && Number(p.regular_price) > Number(p.price);
            const ok = await showConfirm(`آیا از خرید «${p.name}» با مبلغ ${fmtPrice(p.price)}${autoActive ? ` (تخفیف ویژه ${fmtNumber(p.discount_percent)}٪)` : ''} مطمئن هستید؟${p.duration_pricing ? `\n${p.traffic_gb} GB · ${p.time_days} روز · ${fmtNumber(p.price_per_gb)} تومان/GB` : ''}`);
            if (!ok) return;

            $btn.disabled = true;
            $btn.innerHTML = `<span class="spinner"></span><span>در حال پردازش...</span>`;

            try {
                const body = {
                    country_id: draft.panel.id,
                };
                if (p.custom) {
                    body.custom_service = draft.customService;
                } else {
                    body.service_id = p.id;
                }
                if (customUsername) body.custom_username = customUsername;
                if (customNote)     body.custom_note     = customNote;
                if (discountCode)   body.discount_code   = discountCode;
                if (p.fx_quote)     body.fx_quote        = p.fx_quote;
                if (!p.custom && Number.isFinite(Number(p.price))) body.quoted_price = String(p.price);

                const confirmationInputs = JSON.stringify([body.country_id, body.service_id, body.custom_service,
                    body.custom_username, body.custom_note, body.discount_code]);
                if (draft.walletConfirmation?.inputs !== confirmationInputs) {
                    const bytes = crypto.getRandomValues(new Uint8Array(16));
                    const id = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
                    draft.walletConfirmation = { inputs: confirmationInputs, id };
                    setBuyDraft(draft);
                }
                body.operation_id = draft.walletConfirmation.id;

                const res = await call('purchase', { method: 'POST', body });


                if (res && res.requires_payment) {
                    hapticImpact('medium');
                    const $ckHost = host.querySelector('#inline-pay-host');
                    const ready = await resolveWalletChoice($ckHost, res, call);
                    if (!ready) {
                        if ($ckHost) $ckHost.innerHTML = '';
                        $btn.disabled = false;
                        $btn.innerHTML = `<span>پرداخت و ساخت سرویس</span><span class="arrow">${icon('select', 'class="ico"')}</span>`;
                        return;
                    }
                    renderInlinePayment(host, ready);


                    $btn.disabled = true;
                    $btn.innerHTML = `<span>در انتظار پرداخت کسری</span>`;
                    return;
                }


                hapticNotify('success');
                clearBuyDraft();

                try {
                    const mod = await loadSuccessModule();
                    if (mod && typeof mod.renderServiceSuccess === 'function') {
                        mod.renderServiceSuccess(view, res, {
                            productName: p.name,
                            panelName: draft.panel?.name || '',
                        });
                    } else {
                        renderFallbackSuccess(view, res);
                    }
                } catch (loadErr) {
                    console.warn('[buy] success module load failed, using fallback', loadErr);
                    renderFallbackSuccess(view, res);
                }
            } catch (err) {
                const msg = String(err.message || '');
                const data = err.data || {};

                const purchaseStatus = data.obj;
                if (purchaseStatus?.code === 'wallet_purchase_status') {
                    const state = purchaseStatus.purchase_state;
                    hapticNotify(state === 'ready' ? 'success' : 'warning');
                    const servicePath = state === 'ready' && purchaseStatus.username
                        ? `#/services/${encodeURIComponent(purchaseStatus.username)}` : '#/services';
                    const $status = host.querySelector('#inline-pay-host');
                    $status.innerHTML = `
                        <div class="card card-body mt-md" role="status">
                            <p>${escapeHtml(msg)}</p>
                            ${state !== 'refunded' ? `<a href="${servicePath}" class="btn btn-ghost">${state === 'ready' ? 'مشاهده اشتراک' : 'سرویس‌های من'}</a>` : ''}
                        </div>`;
                    if (state === 'refunded') {
                        delete draft.walletConfirmation;
                        setBuyDraft(draft);
                        $btn.disabled = false;
                        $btn.textContent = 'پرداخت و ساخت سرویس';
                    } else {
                        $btn.disabled = true;
                        $btn.textContent = state === 'pending' ? 'سفارش در حال بررسی است' : 'سفارش قبلاً ثبت شده است';
                    }
                    return;
                }

                hapticNotify('error');
                if (err.status === 409 && data.obj && data.obj.code === 'price_changed') {
                    p.price = Number(data.obj.price || 0);
                    p.fx_quote = data.obj.fx_quote || '';
                    if (data.obj.price_per_gb != null) p.price_per_gb = data.obj.price_per_gb;
                    if (data.obj.duration_pricing != null) p.duration_pricing = data.obj.duration_pricing;
                    if (data.obj.regular_price != null) p.regular_price = Number(data.obj.regular_price);
                    if (data.obj.discount_percent != null) p.discount_percent = Number(data.obj.discount_percent);
                    setBuyDraft(draft);
                    toast(`${msg} مبلغ جدید: ${fmtPrice(p.price)}`, 'warn', 7000);
                    renderConfirmStep(host);
                    return;
                }


                if (data && (data.requires_payment || (data.obj && data.obj.requires_payment))) {
                    hapticImpact('medium');
                    const payload = data.requires_payment ? data : data.obj;
                    const $ckHostErr = host.querySelector('#inline-pay-host');
                    const readyErr = await resolveWalletChoice($ckHostErr, payload, call);
                    if (!readyErr) {
                        if ($ckHostErr) $ckHostErr.innerHTML = '';
                        $btn.disabled = false;
                        $btn.innerHTML = `<span>پرداخت و ساخت سرویس</span><span class="arrow">${icon('select', 'class="ico"')}</span>`;
                        return;
                    }
                    renderInlinePayment(host, readyErr);
                    $btn.disabled = true;
                    $btn.innerHTML = `<span>در انتظار پرداخت کسری</span>`;
                    return;
                }

                const isInsufficient = err.status === 402 ||
                    msg.includes('موجود') || msg.includes('کافی') ||
                    msg.includes('insufficient') || msg.includes('Balance');

                if (isInsufficient) {


                    toast('موجودی شما کافی نیست — یک روش پرداخت انتخاب کنید', 'warn', 5000);
                    setTimeout(() => { window.location.hash = '#/recharge'; }, 800);
                    $btn.disabled = false;
                    $btn.innerHTML = `<span>پرداخت و ساخت سرویس</span><span class="arrow">${icon('select', 'class="ico"')}</span>`;
                    return;
                }

                toast(err.message || 'خطا در ساخت سرویس', 'error', 5000);
                $btn.disabled = false;
                $btn.innerHTML = `<span>پرداخت و ساخت سرویس</span><span class="arrow">${icon('select', 'class="ico"')}</span>`;
            }
        });
    }


    async function renderInlinePayment(host, pay) {
        const $inline = host.querySelector('#inline-pay-host');
        if (!$inline) return;

        const amountDue = Number(pay.amount_due || 0);
        const username = String(pay.username || '');
        const balance = Number(pay.balance || 0);
        const price = Number(pay.price || 0);

        $inline.innerHTML = `
            <div class="direct-checkout">
                ${inlinePaymentSummaryHtml(pay, { bannerHint: 'روش پرداخت را انتخاب کن؛ پس از تأیید پرداخت، سرویس به‌صورت خودکار ساخته می‌شود.' })}
                <div class="payment-methods" id="inline-pay-list">
                    ${skeletonList(3)}
                </div>

                <div id="pay-form-host"></div>
                <div id="pay-result-host"></div>
            </div>
        `;


        let methods = [];
        try {
            const r = await call('payment_methods');
            const data = r?.obj || {};
            methods = Array.isArray(data.methods) ? data.methods : [];
        } catch (err) {
            $inline.querySelector('#inline-pay-list').innerHTML = `
                <div class="empty">
                    ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                    <h3>خطا در دریافت روش‌های پرداخت</h3>
                    <p class="muted">${escapeHtml(err.message || '')}</p>
                </div>`;
            return;
        }

        if (!methods.length) {
            $inline.querySelector('#inline-pay-list').innerHTML = `
                <div class="empty">
                    ${icon('info', 'class="ico ico-xxl ico-muted"')}
                    <h3>روش پرداختی فعال نیست</h3>
                    <p class="muted">برای فعال‌سازی روش‌های پرداخت، با ادمین در تماس باشید.</p>
                </div>`;
            return;
        }

        const $list = $inline.querySelector('#inline-pay-list');
        $list.innerHTML = methods.map(renderMethodCard).join('');
        $list.addEventListener('click', async (e) => {
            const card = e.target.closest('[data-method]');
            if (!card) return;
            $list.querySelectorAll('.pay-card').forEach((c) => c.classList.remove('is-selected'));
            card.classList.add('is-selected');
            hapticImpact('light');

            const method = methods.find((m) => m.id === card.dataset.method);
            if (!method) return;


            if (method.kind === 'url' && method.url) {
                const tg = window.Telegram && window.Telegram.WebApp;
                const u = String(method.url || '');
                const isTme = u.startsWith('https://t.me/') || u.startsWith('http://t.me/');
                if (tg && isTme && typeof tg.openTelegramLink === 'function') {
                    tg.openTelegramLink(u);
                } else if (tg && typeof tg.openLink === 'function') {
                    tg.openLink(u);
                } else {
                    window.open(u, '_blank', 'noopener');
                }
                return;
            }


            const cryptoOfflineIds = ['crypto_offline', 'digitaltron'];
            if (method.kind === 'crypto_offline' || cryptoOfflineIds.includes(method.id)) {
                try {
                    const mod = await import( './crypto-offline.js?v=6');
                    if (mod && typeof mod.renderCryptoOffline === 'function') {
                        mod.renderCryptoOffline(view, {
                            amount: amountDue,
                            checkoutId: pay.checkout_id || '',
                            purchaseUsername: username,
                            onBack: () => render(),
                        });
                        return;
                    }
                } catch (loadErr) {
                    console.warn('[buy] crypto-offline import failed', loadErr);
                }
                toast('فلوی ارز آفلاین در دسترس نیست', 'error', 4000);
                return;
            }


            try {
                const r = await call('payment_init', {
                    method: 'POST',
                    body: {
                        method: method.id,
                        amount: amountDue,
                        purchase_username: username,
                        checkout_id: pay.checkout_id || '',
                    },
                });
                const obj = r?.obj || {};
                handleInitResult($inline, method.id, obj, {
                    rootView: view,
                    purchaseUsername: username,
                    successText: 'پس از تأیید پرداخت، سرویس شما به‌صورت خودکار ساخته می‌شود.',
                    successCta:  { href: '#/', label: 'بازگشت به خانه' },
                    onSuccess:   () => { clearBuyDraft(); },
                });
            } catch (err) {
                if (showVerifyPending($inline, err)) return;
                hapticNotify('error');
                toast(err.message || 'خطا در آغاز پرداخت', 'error', 4000);
            }
        });
    }

    function backRow(label = 'بازگشت') {
        return `
            <button class="page-back" id="back-btn" type="button">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>
                ${escapeHtml(label)}
            </button>
        `;
    }
    function wireBackBtn(host) {
        const b = host.querySelector('#back-btn');
        if (b) b.addEventListener('click', back);
    }

    function errorBlock(err) {
        return `
            <div class="empty">
                ${icon('alert')}
                <h3>خطا در دریافت اطلاعات</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
            </div>
        `;
    }

    render();

    return () => {

    };
}

function computeStep(d) {
    if (!d.panel) return 0;
    if (d.categoryId === undefined) return 1;
    if (d.timeDay === undefined) return 2;
    if (!d.product) return 3;
    return 4;
}
