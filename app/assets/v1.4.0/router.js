import { home } from './pages/home.js?v=0.0.93';
import { services as servicesPage } from './pages/services.js?v=0.0.54';

import { buy as buyPage } from './pages/buy.js?v=0.0.86';
import { account as accountPage } from './pages/account.js?v=0.0.56';
import { settings as settingsPage } from './pages/settings.js?v=0.0.54';
import { recharge as rechargePage } from './pages/recharge.js?v=0.0.86';
import { icon } from './icons.js?v=0.0.52';
import { dornapalRetryHref, methodLabel, handleInitResult, renderServicePaymentSuccess } from './payment-ui.js?v=0.0.91';
import { startVerifyTracker } from './card-verify.js?v=0.0.11';


let _watchModulePromise = null;
function loadWatchPage() {
    if (_watchModulePromise) return _watchModulePromise;
    _watchModulePromise = import('./pages/gateway-watch.js?v=9');
    return _watchModulePromise;
}


async function watchResumePage(view, encodedOrderId, statusRoute) {
    const statusOnly = statusRoute === 'status';
    const trackingHash = window.location.hash;
    const orderId = decodeURIComponent(encodedOrderId || '');
    const mod = await loadWatchPage();
    if (!mod || typeof mod.startGatewayWatch !== 'function') {
        view.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>عملیات در دسترس نیست</h3>
                <a href="#/" class="btn btn-primary mt-md">${icon('home', 'class="ico ico-leading"')}<span>خانه</span></a>
            </div>`;
        return;
    }


    let expiresAtSec = 0;
    let methodStr = '';
    let flowStr = '';
    let gatewayUrl = '';
    let paymentStatus = '';
    let statusObj = {};
    try {
        const statusResp = await import('./api.js?v=0.0.53').then(m => m.call('payment_status', {
            params: { order_id: orderId, include_payment_details: statusOnly ? 0 : 1 },
        }));
        const obj = statusResp?.obj || {};
        statusObj = obj;
        methodStr = String(obj.method_key || obj.method || '').toLowerCase();
        flowStr = String(obj.flow || '').toLowerCase();
        gatewayUrl = String(obj.gateway_url || '');
        paymentStatus = String(obj.payment_status || '');

        const WATCH_WINDOW_SEC = methodStr === 'dornapal' ? 4200 : (methodStr === 'cubepay' || methodStr === 'tetraminator' || methodStr === 'customgw') ? 3600 : (methodStr === 'atlaspay' ? 1200 : (methodStr === 'tonpay' ? 86400 : (methodStr === 'rialit' ? 1800 : 1800)));
        const nowSec = Math.floor(Date.now() / 1000);
        const hashAt = Number(obj.hash_at || 0);
        const expiresAtFromServer = Number(obj.expires_at || 0);

        if (hashAt > 0) {
            expiresAtSec = hashAt + WATCH_WINDOW_SEC;
        } else if (expiresAtFromServer > 0) {
            expiresAtSec = Math.min(expiresAtFromServer, nowSec + WATCH_WINDOW_SEC);
        } else {
            expiresAtSec = nowSec + WATCH_WINDOW_SEC;
        }
        if (statusObj.rialit && statusObj.rialit.awaiting_result) {
            expiresAtSec = nowSec;
        }
        if (statusObj.tetraminator && statusObj.tetraminator.awaiting_result) {
            expiresAtSec = nowSec;
        }
    } catch (_) {  }
    if (methodStr === 'blufox') {
        const blufox = await import('./pages/blufox-pay.js?v=0.0.5');
        return blufox.startBlufoxPay(view, orderId, { mode: flowStr });
    }
    if (statusObj.crypto_invoice && !statusOnly) {
        const crypto = await import('./pages/crypto-offline.js?v=7');
        return crypto.renderCryptoOffline(view, {
            amount: statusObj.amount,
            resumeInvoice: statusObj.crypto_invoice,
            onBack: () => { window.location.hash = '#/'; },
        });
    }
    if (statusObj.tonpay_custom) {
        const customMod = await import('./pages/tonpay-custom.js?v=0.0.11');
        return customMod.startTonpayCustom(view, orderId, {
            mode: flowStr === 'direct_buy' ? 'direct_buy' : 'recharge',
            initialView: statusObj.tonpay_custom,
        });
    }
    if (statusObj.atlaspay_custom) {
        const atlasMod = await import('./pages/atlaspay-custom.js?v=0.0.4');
        return atlasMod.startAtlaspayCustom(view, orderId, {
            mode: flowStr === 'direct_buy' ? 'direct_buy' : 'recharge',
            initialView: statusObj.atlaspay_custom,
        });
    }
    const isCardMethod = methodStr === 'cart to cart' || methodStr === 'carttocart_pv';
    if (isCardMethod && statusObj.card_resumable && !statusOnly) {
        view.innerHTML = `
            <article class="verify-payment-page">
                <div class="card-body">
                    <div id="pay-form-host"></div>
                    <div id="pay-result-host"></div>
                </div>
            </article>`;
        try {
            const api = await import('./api.js?v=0.0.53');
            const r = await api.call('payment_init', { method: 'POST', body: { method: 'carttocart', resume_order_id: orderId } });
            handleInitResult(view, 'carttocart', r?.obj || {}, { successCta: { href: '#/account', label: 'بازگشت به حساب' } });
        } catch (err) {
            const $res = view.querySelector('#pay-result-host');
            if ($res) {
                $res.innerHTML = `
                    <div class="empty">
                        ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                        <h3>${(err && err.message) ? String(err.message).replace(/[<>&"]/g, '') : 'این پرداخت دیگر قابل ادامه نیست.'}</h3>
                        <a href="#/" class="btn btn-primary mt-md">${icon('home', 'class="ico ico-leading"')}<span>خانه</span></a>
                    </div>`;
            }
        }
        return;
    }
    if (statusObj.verify && isCardMethod) {
        return startVerifyTracker(view, orderId, { flow: flowStr });
    }

    if (paymentStatus === 'reject' || paymentStatus === 'cancelled' || paymentStatus === 'expire') {
        const dornapalExpired = methodStr === 'dornapal' && paymentStatus === 'expire';
        const retryHref = dornapalExpired ? dornapalRetryHref(flowStr) : '#/recharge';
        const titleText = paymentStatus === 'cancelled'
            ? 'این فاکتور لغو شده است'
            : (paymentStatus === 'expire' ? 'فاکتور منقضی شده است' : 'پرداخت ناموفق بود');
        const failureNote = methodStr === 'dornapal' && paymentStatus === 'cancelled'
            ? 'اگر در مهلت واریز کرده‌اید، تأیید پرداخت همچنان پیگیری می‌شود.'
            : 'این فاکتور دیگر قابل پیگیری نیست. برای تلاش مجدد یک فاکتور جدید ایجاد کنید.';
        view.innerHTML = `
            <article class="payment-flow gateway-result payment-outcome" data-outcome="danger">
                <header class="card-window-bar"><span class="dots"><span></span><span></span><span></span></span><span class="window-url">faoxima/recharge/fail</span></header>
                <div class="card-body" style="text-align:center;padding:22px">
                    <div style="font-size:42px;line-height:1;color:var(--red);margin:4px 0 10px">${icon('xCircle', 'class="ico ico-xxl ico-warn"')}</div>
                    <h2 style="margin:6px 0;font-size:18px">${titleText}</h2>
                    <p class="muted">${escapeHtml(dornapalExpired ? statusObj.reason || statusObj.payment_deadline_notice : failureNote)}</p>
                    <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                        <a href="${retryHref}" class="btn btn-primary btn-block" style="flex:1">${dornapalExpired ? 'درخواست پرداخت جدید' : 'تلاش مجدد'}</a>
                        <a href="#/" class="btn btn-ghost btn-block" style="flex:1">خانه</a>
                    </div>
                </div>
            </article>`;
        return;
    }
    if (paymentStatus === 'paid' && methodStr === 'dornapal' && flowStr === 'pending_action'
        && statusObj.fulfillment_state === 'completed') {
        renderServicePaymentSuccess(view, statusObj);
        return;
    }
    if (paymentStatus === 'paid' && !statusObj.is_service_ready && flowStr !== 'direct_buy') {
        const fulfillmentState = String(statusObj.fulfillment_state || '');
        const fulfillmentOpen = fulfillmentState === 'pending' || fulfillmentState === 'manual_review' || fulfillmentState === 'refunded' || fulfillmentState === 'wallet_credit';
        const fulfillmentNote = fulfillmentOpen && statusObj.fulfillment_message
            ? `<p class="muted">${String(statusObj.fulfillment_message).replace(/[<>&"]/g, '')}</p>`
            : '';
        view.innerHTML = `
            <article class="payment-flow gateway-result payment-outcome" data-outcome="${fulfillmentOpen ? 'warning' : 'success'}">
                <header class="card-window-bar"><span class="dots"><span></span><span></span><span></span></span><span class="window-url">faoxima/recharge/done</span></header>
                <div class="card-body" style="text-align:center;padding:22px">
                    <div style="font-size:42px;line-height:1;color:var(${fulfillmentOpen ? '--yellow' : '--green'});margin:4px 0 10px">${icon(fulfillmentOpen ? 'clock' : 'checkCircle', 'class="ico ico-xxl ico-success"')}</div>
                    <h2 style="margin:6px 0;font-size:18px">${fulfillmentOpen ? 'پرداخت تأیید شد' : (fulfillmentState === 'completed' ? 'سفارش تکمیل شد' : 'پرداخت با موفقیت تایید شد')}</h2>
                    ${fulfillmentNote}
                    <div class="kv mt-md"><span class="kv-label">کد پیگیری</span><span class="kv-value mono gold">${orderId}</span></div>
                    <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                        <a href="#/account" class="btn btn-primary btn-block" style="flex:1">حساب من</a>
                        <a href="#/buy" class="btn btn-ghost btn-block" style="flex:1">خرید سرویس</a>
                    </div>
                </div>
            </article>`;
        return;
    }


    const isCryptoFlow = methodStr.includes('digital') || methodStr.includes('arze') || methodStr.includes('crypto');
    const isDirectBuy = flowStr === 'direct_buy';
    const isExternalBotGateway = methodStr === 'iranpay2' || methodStr === 'tonpay' || methodStr === 'rialit' || methodStr === 'tetraminator' || methodStr === 'cubepay' || methodStr === 'blupal' || methodStr === 'variza' || methodStr === 'abangateway' || methodStr === 'dornapal' || methodStr === 'atlaspay' || methodStr === 'customgw';
    const resolvedMode = isCryptoFlow && isDirectBuy ? 'crypto_offline' : (flowStr || 'recharge');
    const gatewayLabel = isCryptoFlow ? 'ارز آفلاین' : ((statusObj && statusObj.custom_gateway && statusObj.custom_gateway.gateway) ? String(statusObj.custom_gateway.gateway) : methodLabel(methodStr));
    const dornapalInline = Boolean(statusObj.dornapal_inline);
    return mod.startGatewayWatch(view, {
        orderId,
        title:    dornapalInline ? 'پرداخت با درناپال' : `بررسی پرداخت ${gatewayLabel}...`,
        subtitle: (!gatewayUrl && statusObj && statusObj.custom_gateway && statusObj.custom_gateway.message) ? String(statusObj.custom_gateway.message) : (dornapalInline ? 'وضعیت پرداخت به‌صورت خودکار بررسی می‌شود.' : 'به مینی‌اپ بازگشتید — وضعیت پرداخت در حال بررسی است.'),
        mode:     resolvedMode,
        method:   methodStr,
        isCrypto: isCryptoFlow,
        cryptoCheck: isCryptoFlow && !!(statusObj && statusObj.crypto && statusObj.crypto.mode === 'auto'),
        gatewayUrl,
        dornapalInline,
        dornapalCard: statusObj.dornapal_card,
        paymentAmount: statusObj.amount,
        paymentExpiresAtSec: methodStr === 'dornapal' ? Number(statusObj.expires_at || 0) : 0,
        paymentDeadlineNotice: statusObj.payment_deadline_notice,
        cancelMode: statusObj.cancel_mode,
        checkoutId: methodStr === 'dornapal' ? String(statusObj.checkout_id || '') : '',
        keepMiniAppOpen: isExternalBotGateway,
        expiresAtSec: methodStr === 'dornapal' && expiresAtSec > 0 ? expiresAtSec + 600 : expiresAtSec,
        timeoutSec: methodStr === 'dornapal' ? 4200 : (methodStr === 'cubepay' || methodStr === 'variza' || methodStr === 'tetraminator' || methodStr === 'customgw') ? 3600 : (methodStr === 'atlaspay' ? 1200 : (methodStr === 'tonpay' ? 86400 : (methodStr === 'rialit' ? 1800 : 1800))),
        pollEverySec: 5,
        onSuccess: (st) => {
            if (isDirectBuy && st.service) {
                import('./pages/service-success.js').then(({ renderServiceSuccess }) => {
                    if (window.location.hash === trackingHash) renderServiceSuccess(view, st);
                });
                return;
            }
            if (flowStr === 'pending_action') {
                if (methodStr === 'dornapal') {
                    renderServicePaymentSuccess(view, st);
                    return;
                }
                window.location.hash = '#/services';
                return;
            }
            const amount = Number(st.amount || 0).toLocaleString('en-US');
            view.innerHTML = `
                <article class="payment-flow gateway-result payment-outcome" data-outcome="success">
                    <header class="card-window-bar"><span class="dots"><span></span><span></span><span></span></span><span class="window-url">faoxima/recharge/done</span></header>
                    <div class="card-body" style="text-align:center;padding:22px">
                        <div style="font-size:42px;line-height:1;color:var(--green);margin:4px 0 10px">${icon('checkCircle', 'class="ico ico-xxl ico-success"')}</div>
                        <h2 style="margin:6px 0;font-size:18px">شارژ کیف پول موفق</h2>
                        <p class="muted">مبلغ ${amount} تومان به حساب شما اضافه شد.</p>
                        <div class="kv mt-md"><span class="kv-label">کد پیگیری</span><span class="kv-value mono gold">${st.order_id || '—'}</span></div>
                        <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                            <a href="#/account" class="btn btn-primary btn-block" style="flex:1">حساب من</a>
                            <a href="#/buy" class="btn btn-ghost btn-block" style="flex:1">خرید سرویس</a>
                        </div>
                    </div>
                </article>`;
        },
        onFail: (st) => {
            const dornapalExpired = methodStr === 'dornapal' && st?.payment_status === 'expire';
            const retryHref = dornapalExpired ? dornapalRetryHref(flowStr) : '#/recharge';
            view.innerHTML = `
                <article class="payment-flow gateway-result payment-outcome" data-outcome="danger">
                    <header class="card-window-bar"><span class="dots"><span></span><span></span><span></span></span><span class="window-url">faoxima/recharge/fail</span></header>
                    <div class="card-body" style="text-align:center;padding:22px">
                        <div style="font-size:42px;line-height:1;color:var(--red);margin:4px 0 10px">${icon('xCircle', 'class="ico ico-xxl ico-warn"')}</div>
                        <h2 style="margin:6px 0;font-size:18px">${dornapalExpired ? 'فاکتور منقضی شده است' : 'پرداخت ناموفق بود'}</h2>
                        <p class="muted">${escapeHtml((st && st.reason) || 'تراکنش تایید نشد')}</p>
                        <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                            <a href="${retryHref}" class="btn btn-primary btn-block" style="flex:1">${dornapalExpired ? 'درخواست پرداخت جدید' : 'تلاش مجدد'}</a>
                            <a href="#/" class="btn btn-ghost btn-block" style="flex:1">خانه</a>
                        </div>
                    </div>
                </article>`;
        },
        onCancel: () => { window.location.hash = '#/'; },
    });
}


let _serviceModulePromise = null;
function loadServicePage() {
    if (_serviceModulePromise) return _serviceModulePromise;
    const cfg = (typeof window !== 'undefined' && window.__APP_CONFIG__) || {};
    const hardR = (typeof location !== 'undefined') ? new URLSearchParams(location.search).get('_r') : null;
    const ver = (hardR || cfg.version || cfg.cacheBust || Date.now()).toString();


    const url = new URL('./pages/service.js', import.meta.url);
    url.searchParams.set('v', `${ver}-0.0.91`);
    _serviceModulePromise = import(url.href).catch((err) => {


        console.warn('[router] dynamic import of service.js with cache-bust failed, retrying plain', err);
        _serviceModulePromise = null;
        return import('./pages/service.js');
    });
    return _serviceModulePromise;
}


async function serviceDetailPage(view, ...params) {
    const mod = await loadServicePage();
    return mod.service(view, ...params);
}

let _usertestModulePromise = null;
function loadUsertestPage() {
    if (_usertestModulePromise) return _usertestModulePromise;
    _usertestModulePromise = import('./pages/usertest.js?v=0.0.72');
    return _usertestModulePromise;
}
async function usertestPage(view) {
    const mod = await loadUsertestPage();
    return mod.usertest(view);
}

let _ticketsModulePromise = null;
function loadTicketsPage() {
    if (_ticketsModulePromise) return _ticketsModulePromise;
    _ticketsModulePromise = import('./pages/tickets.js?v=3');
    return _ticketsModulePromise;
}
async function ticketsPage(view) {
    const mod = await loadTicketsPage();
    return mod.tickets(view);
}
async function ticketNewPage(view) {
    const mod = await loadTicketsPage();
    return mod.ticketNew(view);
}
async function ticketDetailPage(view, ...params) {
    const mod = await loadTicketsPage();
    return mod.ticketDetail(view, ...params);
}

let _historyModulePromise = null;
function loadHistoryPage() {
    if (_historyModulePromise) return _historyModulePromise;
    _historyModulePromise = import('./pages/history.js?v=3');
    return _historyModulePromise;
}
async function historyPage(view) {
    const mod = await loadHistoryPage();
    return mod.history(view);
}

let _transferModulePromise = null;
function loadTransferPage() {
    if (_transferModulePromise) return _transferModulePromise;
    _transferModulePromise = import('./pages/transfer.js?v=0.0.2');
    return _transferModulePromise;
}
async function transferPage(view) {
    const mod = await loadTransferPage();
    return mod.transfer(view);
}

const routes = [
    { pattern: /^\/?$/,                         render: home,              key: '/' },
    { pattern: /^\/services\/?$/,               render: servicesPage,      key: '/services' },
    { pattern: /^\/services\/([^/]+)\/?$/,      render: serviceDetailPage, key: '/services' },
    { pattern: /^\/buy\/?$/,                    render: buyPage,           key: '/buy' },
    { pattern: /^\/usertest\/?$/,                render: usertestPage,      key: '/buy' },
    { pattern: /^\/account\/?$/,                render: accountPage,       key: '/account' },
    { pattern: /^\/settings\/?$/,               render: settingsPage,      key: '/account' },
    { pattern: /^\/recharge\/?$/,               render: rechargePage,      key: '/account' },
    { pattern: /^\/tickets\/?$/,                render: ticketsPage,       key: '/account' },
    { pattern: /^\/tickets\/new\/?$/,           render: ticketNewPage,     key: '/account' },
    { pattern: /^\/tickets\/([^/]+)\/?$/,       render: ticketDetailPage,  key: '/account' },
    { pattern: /^\/watch\/([^/]+)(?:\/(status))?\/?$/,         render: watchResumePage,   key: '/account' },
    { pattern: /^\/history\/?$/,                render: historyPage,       key: '/account' },
    { pattern: /^\/transfer\/?$/,               render: transferPage,      key: '/account' },
];

let currentCleanup = null;


function readPath() {
    let raw = window.location.hash || '';
    if (raw.startsWith('#')) raw = raw.slice(1);

    if (raw.includes('tgWebApp')) {
        const idx = raw.indexOf('tgWebApp');
        let cut = idx;
        while (cut > 0 && (raw[cut - 1] === '&' || raw[cut - 1] === '?')) cut--;
        raw = raw.slice(0, cut);
    }

    raw = raw.split('?')[0].split('&')[0];
    if (!raw || raw === '/') return '/';
    if (!raw.startsWith('/')) raw = '/' + raw;
    return raw;
}

function notFound(view) {
    view.innerHTML = `
        <div class="empty">
            ${icon('xCircle', 'class="ico ico-xxl ico-muted"')}
            <h3>صفحه پیدا نشد</h3>
            <p class="muted">آدرس درخواستی موجود نیست.</p>
            <a href="#/" class="btn btn-primary mt-md">${icon('home', 'class="ico ico-leading"')}<span>بازگشت به خانه</span></a>
        </div>
    `;
}

async function dispatch() {
    const view = document.getElementById('view');
    if (!view) return;

    const path = readPath();

    if (typeof currentCleanup === 'function') {
        try { currentCleanup(); } catch (_) {}
        currentCleanup = null;
    }

    let matched = null;
    let params = [];
    for (const r of routes) {
        const m = path.match(r.pattern);
        if (m) {
            matched = r;
            params = m.slice(1);
            break;
        }
    }

    document.querySelectorAll('.tab').forEach((t) => {
        const isActive = matched && t.dataset.route === matched.key;
        t.classList.toggle('is-active', !!isActive);
    });

    if (!matched) {
        notFound(view);
        return;
    }

    try {
        const cleanup = await matched.render(view, ...params);
        if (typeof cleanup === 'function') currentCleanup = cleanup;
    } catch (err) {
        console.error('[route] render failed:', err);
        view.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در بارگذاری صفحه</h3>
                <p class="muted">${escapeHtml(err && err.message ? err.message : 'unknown')}</p>
                <button class="btn btn-ghost mt-md" onclick="location.reload()">${icon('refresh', 'class="ico ico-leading"')}<span>تلاش مجدد</span></button>
            </div>
        `;
    }

    try { window.scrollTo({ top: 0, behavior: 'instant' in window ? 'instant' : 'auto' }); } catch (_) {}
}

function escapeHtml(s) {
    const d = document.createElement('div');
    d.textContent = String(s);
    return d.innerHTML;
}

export function start() {
    window.addEventListener('hashchange', dispatch);
    dispatch();
}

export function navigate(path) {
    if (!path.startsWith('#')) path = '#' + (path.startsWith('/') ? path : '/' + path);
    if (window.location.hash !== path) {
        window.location.hash = path;
    } else {
        dispatch();
    }
}

export function refresh() {
    dispatch();
}
