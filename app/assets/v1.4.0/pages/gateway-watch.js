import { bankDestinationHtml, cancelInvoice } from '../payment-view.js?v=3';
import { call } from '../api.js?v=0.0.53';
import { copyToClipboard, escapeHtml, fmtNumber, fmtPrice, toast } from '../utils.js?v=0.0.53';
import { icon } from '../icons.js?v=0.0.52';
import { hapticImpact, hapticNotify, isDesktopPlatform } from '../telegram.js?v=0.0.52';

const DORNAPAL_TRACKING_GRACE_MS = 10 * 60 * 1000;

function openGatewayLink(url, opts) {
    const tg = window.Telegram && window.Telegram.WebApp;
    const u = String(url || '');
    if (!u) return;
    if (isDesktopPlatform()) {
        if (tg && typeof tg.openLink === 'function') {
            tg.openLink(u);
        } else {
            window.open(u, '_blank', 'noopener');
        }
        return;
    }
    const keepMiniAppOpen = !!(opts && opts.keepMiniAppOpen);
    const isTme = u.startsWith('https://t.me/') || u.startsWith('http://t.me/');
    if (!keepMiniAppOpen && tg && isTme && typeof tg.openTelegramLink === 'function') {
        tg.openTelegramLink(u);
    } else if (tg && typeof tg.openLink === 'function') {
        tg.openLink(u);
    } else {
        window.open(u, '_blank', 'noopener');
    }
}


function pad2(n) { return n < 10 ? '0' + n : String(n); }
function fmtMmSs(totalSec) {
    const s = Math.max(0, Math.floor(totalSec));
    return pad2(Math.floor(s / 60)) + ':' + pad2(s % 60);
}
function fmtHhMmSs(totalSec) {
    const s = Math.max(0, Math.floor(totalSec));
    const hours = Math.floor(s / 3600);
    const minutes = Math.floor((s % 3600) / 60);
    const secs = s % 60;
    return pad2(hours) + ':' + pad2(minutes) + ':' + pad2(secs);
}


function _gwGetActive() {
    return (typeof window !== 'undefined') ? window.__faoximaGatewayWatchCleanup : null;
}
function _gwSetActive(fn) {
    if (typeof window !== 'undefined') {
        window.__faoximaGatewayWatchCleanup = (typeof fn === 'function') ? fn : null;
    }
}


export function startGatewayWatch(view, opts) {
    const _prevCleanup = _gwGetActive();
    if (typeof _prevCleanup === 'function') {
        try { _prevCleanup(); } catch (_) {}
        _gwSetActive(null);
    }
    const {
        orderId,
        title = 'در انتظار تایید پرداخت…',
        subtitle = 'لطفاً صبر کنید. به‌محض تایید، صفحه آپدیت می‌شود.',
        gatewayUrl = '',
        dornapalInline = false,
        dornapalCard = null,
        paymentAmount = 0,
        paymentExpiresAtSec = 0,
        paymentDeadlineNotice = '',
        cancelMode = '',
        checkoutId = '',
        keepMiniAppOpen = false,
        isCrypto = false,
        cryptoCheck = false,
        mode = 'direct_buy',
        method = '',
        timeoutSec = 1800,
        expiresAtSec = 0,
        pollEverySec = 5,
        onSuccess,
        onFail,
        onTimeout,
        onCancel,
    } = opts || {};

    const fmtCountdown = (String(method || '').toLowerCase() === 'tonpay') ? fmtHhMmSs : fmtMmSs;
    const isTetraminator = String(method || '').toLowerCase() === 'tetraminator';
    const isRialit = String(method || '').toLowerCase() === 'rialit' || isTetraminator;
    const isDornapal = method === 'dornapal';
    const linkMeta = (o) => (isTetraminator ? (o && o.tetraminator) : (o && o.rialit)) || null;
    let currentCancelMode = cancelMode;
    const isAtlaspay = String(method || '').toLowerCase() === 'atlaspay';
    let currentGatewayUrl = gatewayUrl;
    let atlaspayReceiptUrl = '';
    let atlaspayReceiptExpiresAt = 0;


    const finalizingMessages = {
        direct_buy:      'پرداخت تایید شد — در حال ساخت سرویس…',
        recharge:        'پرداخت تایید شد — در حال شارژ کیف‌پول…',
        crypto_offline:  'پرداخت تایید شد — در حال نهایی‌سازی…',
    };
    const finalizingMsg = finalizingMessages[mode] || finalizingMessages.direct_buy;

    if (!orderId) {
        view.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>پارامتر نامعتبر</h3>
                <p class="muted">اطلاعات این پرداخت در دسترس نیست. از بخش حساب، پرداخت را دوباره باز کن.</p>
            </div>`;
        return () => {};
    }

    const startedAt = Date.now();
    const maxDeadline = startedAt + Number(timeoutSec) * 1000;
    const paymentDeadline = isDornapal ? Number(paymentExpiresAtSec) * 1000 : 0;
    const trackingExpiresAt = paymentDeadline > 0 ? paymentDeadline + DORNAPAL_TRACKING_GRACE_MS : Number(expiresAtSec) * 1000;
    const trackingDeadline = trackingExpiresAt > 0 ? Math.min(trackingExpiresAt, maxDeadline) : maxDeadline;
    const displayDeadline = isDornapal ? paymentDeadline : trackingDeadline;
    let pollTimer = null;
    let countdownTimer = null;
    let isPolling = false;
    let stopped = false;
    let serviceBuilding = false;
    let deadlineReached = trackingDeadline <= startedAt;
    let finalCheckInFlight = false;
    let holdDeadline = false;
    let cryptoCheckBusy = false;

    function html() {
        const now = Date.now();
        const checkCls = cryptoCheck ? 'btn btn-primary btn-block' : `btn btn-ghost btn-block${isDornapal ? '' : ' is-locked'}`;
        const checkLabel = cryptoCheck || isDornapal ? 'بررسی وضعیت پرداخت' : 'بررسی مجدد';
        const reopenBtn = gatewayUrl
            ? `<button type="button" class="btn ${dornapalInline ? 'btn-ghost' : 'btn-primary'} btn-block mt-sm" id="watch-reopen">
                    ${icon('arrowLeft', 'class="ico ico-leading"')}
                    <span>${dornapalInline ? 'باز کردن صفحهٔ درناپال' : 'بازکردن مجدد صفحه پرداخت'}</span>
               </button>`
            : '';

        view.innerHTML = `
            <article class="payment-flow gateway-page watch-card">
                <div class="gateway-body">
                    <span class="gateway-live">${icon('refresh')} پیگیری خودکار پرداخت</span>
                    ${dornapalInline ? '' : `<div class="watch-spinner-wrap" aria-hidden="true">
                        <svg class="watch-spinner-ring" viewBox="0 0 80 80">
                            <circle cx="40" cy="40" r="34" class="watch-spinner-track"/>
                            <circle cx="40" cy="40" r="34" class="watch-spinner-arc"/>
                        </svg>
                        <div class="watch-spinner-glyph">
                            ${icon('hourglass', 'class="ico"')}
                        </div>
                    </div>`}
                    <h2 style="margin:14px 0 4px;font-size:18px" id="watch-title">${escapeHtml(title)}</h2>
                    <p class="muted" id="watch-subtitle" style="font-size:13px">${escapeHtml(subtitle)}</p>
                    ${dornapalInline ? '<section class="mt-md" id="watch-dornapal-details" aria-label="جزئیات واریز درناپال"></section>' : ''}
                    ${isDornapal && paymentDeadlineNotice ? `<p class="muted mt-sm">${escapeHtml(paymentDeadlineNotice)}</p>` : ''}

                    <div class="watch-countdown mt-md" id="watch-countdown">
                        <span class="glyph">${icon('hourglass', 'class="ico"')}</span>
                        <span class="mono" id="watch-time">${countdownText(now)}</span>
                        <span class="muted" id="watch-countdown-label" style="font-size:12px">${countdownLabel(now)}</span>
                    </div>

                    <p class="gateway-tracking">
                        کد پیگیری: <span class="mono gold">${escapeHtml(orderId)}</span>
                    </p>

                    <div class="gateway-actions">
                        <button type="button" class="${checkCls}" id="watch-check" style="flex:1">
                            ${icon('refresh', 'class="ico ico-leading"')}
                            <span class="watch-check-label">${checkLabel}</span>
                        </button>
                        ${reopenBtn}
                    </div>

                    ${isAtlaspay ? `<div id="watch-atlaspay-receipt" class="mt-md" hidden>
                        <p class="muted" id="watch-atlaspay-receipt-note" style="font-size:12px;line-height:1.8;white-space:pre-line"></p>
                        <button type="button" class="btn btn-primary btn-block mt-sm" id="watch-send-receipt">📎 ارسال رسید</button>
                    </div>` : ''}
                    <button type="button" class="btn btn-ghost btn-block mt-sm" id="watch-cancel" style="display:none">
                        ${icon('xCircle', 'class="ico ico-leading"')}
                        <span>${isRialit ? 'انصراف و پرداخت جدید' : 'لغو فاکتور'}</span>
                    </button>
                </div>
            </article>`;
    }

    function renderDornapalDetails(card) {
        if (!$dornapalDetails) return;
        if (!card || Number(card.expires_at) * 1000 <= Date.now()) {
            $dornapalDetails.innerHTML = '<p class="muted">مبلغ دقیق و کارت مقصد را می‌توانید در صفحهٔ درناپال ببینید.</p>';
            return;
        }
        const expiresAt = new Intl.DateTimeFormat('fa-IR', { timeZone: 'Asia/Tehran', hour: '2-digit', minute: '2-digit' })
            .format(new Date(Number(card.expires_at) * 1000));
        const transfers = card.transfers.map(({ sequence, amount }) => `
            <div class="pay-exact-amount mt-sm">
                <span>مبلغ دقیق انتقال ${escapeHtml(sequence)}</span>
                <strong dir="ltr">${escapeHtml(fmtNumber(amount))} ریال</strong>
                <button type="button" class="btn btn-ghost copy-btn-amount" data-copy="${escapeHtml(amount)}">${icon('copy')} کپی مبلغ به ریال</button>
            </div>`).join('');
        const cards = card.cards.map(({ number, holder }) => bankDestinationHtml(number.replace(/(.{4})(?!$)/g, '$1 '), holder, number)).join('');
        $dornapalDetails.innerHTML = `
            <p class="muted">مبلغ سفارش ${escapeHtml(fmtPrice(paymentAmount))}</p>
            ${cards}
            ${transfers}
            <p class="muted mt-sm">مهلت واریز تا ${escapeHtml(expiresAt)} به وقت تهران</p>
            <p class="muted">مبلغ هر انتقال را دقیق و فقط یک‌بار واریز کنید. تأیید پرداخت خودکار است.</p>`;
    }

    function countdownText(now) {
        return displayDeadline > 0 ? fmtCountdown((displayDeadline - now) / 1000) : '—';
    }

    function countdownLabel(now) {
        if (!isDornapal) return 'تا پایان مهلت پیگیری';
        return dornapalPaymentExpired(now) ? 'مهلت واریز پایان یافت' : 'تا پایان مهلت واریز';
    }

    function dornapalPaymentExpired(now = Date.now()) {
        return paymentDeadline > 0 && paymentDeadline <= now;
    }

    function updateAtlaspayReceipt(obj) {
        if (!isAtlaspay) return;
        const receipt = obj.atlaspay_receipt;
        const url = String(receipt?.url || '');
        const expiresAt = Number(receipt?.expires_at || 0);
        atlaspayReceiptUrl = /^https:\/\/(?:t\.me|telegram\.me)\/atlaspaybot\?start=r_[A-Za-z0-9_-]+$/i.test(url)
            && !['paid', 'reject', 'cancelled', 'expire'].includes(String(obj.payment_status || ''))
            && expiresAt * 1000 > Date.now() ? url : '';
        atlaspayReceiptExpiresAt = expiresAt;
        const host = view.querySelector('#watch-atlaspay-receipt');
        if (host) host.hidden = !atlaspayReceiptUrl;
        const note = view.querySelector('#watch-atlaspay-receipt-note');
        if (note) note.textContent = String(receipt?.message || '');
    }

    function updateCountdown() {
        const now = Date.now();
        if (dornapalPaymentExpired(now)) {
            if ($dornapalDetails) $dornapalDetails.hidden = true;
            if ($reopen) $reopen.style.display = 'none';
            const label = view.querySelector('#watch-countdown-label');
            if (label) label.textContent = countdownLabel(now);
        }
        if (isAtlaspay && atlaspayReceiptExpiresAt * 1000 <= now) {
            atlaspayReceiptUrl = '';
            const receiptHost = view.querySelector('#watch-atlaspay-receipt');
            if (receiptHost) receiptHost.hidden = true;
        }
        const $time = view.querySelector('#watch-time');
        if (!$time) return;
        $time.textContent = countdownText(now);
        if (Math.floor((trackingDeadline - now) / 1000) <= 0 && !deadlineReached && !holdDeadline) {
            enterDeadlineState();
        }
    }

    function enterDeadlineState() {
        deadlineReached = true;

        if (isRialit) {
            if (countdownTimer) { clearInterval(countdownTimer); countdownTimer = null; }
            if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
            const subR = view.querySelector('#watch-subtitle');
            if (subR) subR.textContent = 'مهلت ورود به پرداخت تمام شده؛ در انتظار نتیجه';
            const timeR = view.querySelector('#watch-time');
            if (timeR) timeR.textContent = fmtCountdown(0);
            const reopenR = view.querySelector('#watch-reopen');
            if (reopenR) reopenR.remove();
            const checkR = view.querySelector('#watch-check');
            if (checkR) {
                checkR.classList.remove('is-locked', 'btn-ghost');
                checkR.classList.add('btn-primary');
                const labelR = checkR.querySelector('.watch-check-label');
                if (labelR) labelR.textContent = 'بررسی وضعیت';
            }
            pollOnce();
            pollTimer = setInterval(pollOnce, 60000);
            return;
        }


        if (pollTimer)      { clearInterval(pollTimer);      pollTimer = null; }
        if (countdownTimer) { clearInterval(countdownTimer); countdownTimer = null; }


        const $sub = view.querySelector('#watch-subtitle');
        if ($sub) $sub.textContent = 'زمان انتظار تمام شد — برای دریافت نتیجه قطعی روی «بررسی نهایی» بزنید.';

        const $time = view.querySelector('#watch-time');
        if ($time) $time.textContent = fmtCountdown(0);


        const $check = view.querySelector('#watch-check');
        if ($check) {
            $check.classList.remove('is-locked', 'btn-ghost');
            $check.classList.add('btn-primary');
            const $label = $check.querySelector('.watch-check-label');
            if ($label && !cryptoCheck) $label.textContent = 'بررسی نهایی';
        }
    }

    function setSubtitle(msg) {
        const $sub = view.querySelector('#watch-subtitle');
        if ($sub) $sub.textContent = msg;
    }

    function setTitle(msg) {
        const $title = view.querySelector('#watch-title');
        if ($title) $title.textContent = msg;
    }

    function applyCryptoView(obj) {
        const cry = isCrypto ? (obj && obj.crypto) : null;
        holdDeadline = false;
        if (!cry) return false;
        if (cry.state === 'under_admin_review') {
            holdDeadline = true;
            setTitle('در انتظار بررسی ادمین');
            setSubtitle(cry.message || '');
            return false;
        }
        if (cry.state === 'checking') {
            setTitle(title);
            setSubtitle(cry.message || subtitle);
            return false;
        }
        if (cry.state === 'rejected') {
            return true;
        }
        setTitle(title);
        setSubtitle(subtitle);
        return false;
    }

    async function runCryptoCheck() {
        if (cryptoCheckBusy || stopped) return;
        cryptoCheckBusy = true;
        const $check = view.querySelector('#watch-check');
        const $label = $check ? $check.querySelector('.watch-check-label') : null;
        const oldLabel = $label ? $label.textContent : '';
        if ($check) $check.disabled = true;
        if ($label) $label.textContent = 'در حال بررسی…';
        try {
            const res = await call('crypto_check_payment', { method: 'POST', body: { order_id: orderId } });
            const out = res?.obj || {};
            if (out.throttled) {
                toast(out.message || 'بررسی اخیراً انجام شده است. چند ثانیه دیگر دوباره تلاش کنید.', 'warn', 3500);
            } else if (out.state && out.state !== 'paid') {
                toast(out.message || 'هنوز واریز تاییدشده‌ای دیده نشد.', 'warn', 3500);
            }
        } catch (err) {
            hapticNotify('error');
            toast(err.message || 'خطا در بررسی وضعیت پرداخت', 'error', 4000);
        }
        cryptoCheckBusy = false;
        await pollOnce();
        if (!stopped) {
            const wait = 8000;
            setTimeout(() => {
                if ($check && !stopped) {
                    $check.disabled = false;
                    if ($label) $label.textContent = oldLabel || 'بررسی وضعیت پرداخت';
                }
            }, wait);
        }
    }

    async function pollOnce(includePaymentDetails = false) {
        if (isPolling || stopped) return;
        isPolling = true;
        try {
            const params = { order_id: orderId };
            if (includePaymentDetails) params.include_payment_details = 1;
            const res = await call('payment_status', { params });
            const obj = res?.obj || {};
            const status = String(obj.payment_status || '');
            updateInvoiceActions(obj);
            if (includePaymentDetails) renderDornapalDetails(obj.dornapal_card);
            updateAtlaspayReceipt(obj);
            if (applyCryptoView(obj) && status !== 'paid') {
                cleanup();
                hapticNotify('error');
                if (typeof onFail === 'function') {
                    onFail(Object.assign({}, obj, { reason: obj.crypto.message || obj.reason, order_id: obj.order_id || orderId }));
                }
                return;
            }
            const meta = linkMeta(obj);
            if (isRialit && meta && meta.link_available && obj.gateway_url) {
                currentGatewayUrl = String(obj.gateway_url);
                if (!view.querySelector('#watch-reopen')) {
                    const actions = view.querySelector('#watch-check')?.parentElement;
                    if (actions) {
                        const reopen = document.createElement('button');
                        reopen.type = 'button';
                        reopen.id = 'watch-reopen';
                        reopen.className = 'btn btn-primary btn-block mt-sm';
                        reopen.textContent = 'بازکردن مجدد صفحه پرداخت';
                        reopen.addEventListener('click', () => openGatewayLink(currentGatewayUrl, { keepMiniAppOpen }));
                        actions.appendChild(reopen);
                    }
                }
            }
            if (isRialit && meta && !meta.link_available) {
                const reopen = view.querySelector('#watch-reopen');
                if (reopen) reopen.remove();
                if (meta.awaiting_result && !deadlineReached) enterDeadlineState();
            }

            if (status === 'paid') {
                const fulfillmentState = String(obj.fulfillment_state || '');
                if (fulfillmentState === 'pending' || fulfillmentState === 'manual_review') {
                    serviceBuilding = true;
                    setSubtitle(obj.fulfillment_message || 'پرداخت تأیید شد؛ تکمیل سفارش در حال پیگیری است.');
                    return;
                }
                if (fulfillmentState === 'refunded') {
                    cleanup();
                    hapticNotify('error');
                    if (typeof onFail === 'function') {
                        onFail(Object.assign({}, obj, { reason: obj.fulfillment_message || obj.reason, order_id: obj.order_id || orderId }));
                    }
                    return;
                }
                if (isRialit && meta && !meta.fulfillment_done) {
                    serviceBuilding = true;
                    setSubtitle(finalizingMsg);
                    return;
                }

                if ((isDornapal && fulfillmentState === 'wallet_credit') || mode === 'recharge' || mode === 'pending_action') {
                    cleanup();
                    hapticNotify('success');
                    if (typeof onSuccess === 'function') onSuccess(obj);
                } else if (obj.is_service_ready) {
                    cleanup();
                    hapticNotify('success');
                    if (typeof onSuccess === 'function') onSuccess(obj);
                } else if (!serviceBuilding) {
                    serviceBuilding = true;
                    setSubtitle(finalizingMsg);
                }
            } else if (status === 'reject' || status === 'cancelled' || status === 'expire') {
                cleanup();
                hapticNotify('error');
                if (typeof onFail === 'function') onFail(obj);
            }
        } catch (err) {
            console.warn('[gateway-watch] poll failed', err);
        } finally {
            isPolling = false;
        }
    }


    async function runFinalCheck() {
        if (finalCheckInFlight || stopped) return;
        finalCheckInFlight = true;

        const $check = view.querySelector('#watch-check');
        const $label = $check ? $check.querySelector('.watch-check-label') : null;
        const oldLabel = $label ? $label.textContent : '';
        if ($check) $check.disabled = true;
        if ($label) $label.textContent = 'در حال بررسی…';

        try {
            const res = await call('payment_status', { params: { order_id: orderId } });
            const obj = res?.obj || {};
            const status = String(obj.payment_status || '');
            updateInvoiceActions(obj);
            updateAtlaspayReceipt(obj);

            const fulfillmentState = String(obj.fulfillment_state || '');
            const fulfillmentOpen = fulfillmentState === 'pending' || fulfillmentState === 'manual_review' || fulfillmentState === 'refunded';
            const isReady = !fulfillmentOpen
                && (!isRialit || !linkMeta(obj) || !!linkMeta(obj).fulfillment_done)
                && ((isDornapal && fulfillmentState === 'wallet_credit') || mode === 'recharge' || mode === 'pending_action' || !!obj.is_service_ready);
            if (status === 'paid' && fulfillmentOpen) {
                finalCheckInFlight = false;
                if ($check) $check.disabled = false;
                if ($label) $label.textContent = oldLabel || 'بررسی نهایی';
                toast(obj.fulfillment_message || 'پرداخت تأیید شد؛ تکمیل سفارش در حال پیگیری است.', 'warn', 6000);
                return;
            }
            if (status === 'paid' && isReady) {
                cleanup();
                hapticNotify('success');
                if (typeof onSuccess === 'function') onSuccess(obj);
                return;
            }

            if (status === 'paid' && !isReady) {
                finalCheckInFlight = false;
                if ($check) $check.disabled = false;
                if ($label) $label.textContent = oldLabel || 'بررسی نهایی';
                toast('پرداخت تایید شد ولی سرویس هنوز ساخته نشده — لطفاً با پشتیبانی تماس بگیرید.', 'warn', 5000);
                return;
            }

            if (status !== 'reject' && status !== 'cancelled' && status !== 'expire') {
                finalCheckInFlight = false;
                if ($check) $check.disabled = false;
                if ($label) $label.textContent = oldLabel || 'بررسی نهایی';
                toast('هنوز تایید نشده — ممکن است تایید نهایی از سمت درگاه کمی زمان ببرد. بعداً دوباره بررسی کنید.', 'warn', 5000);
                return;
            }


            const finalObj = Object.assign({}, obj, {
                reason: obj.reason || 'تراکنش تایید نشد',
                order_id: obj.order_id || orderId,
            });
            cleanup();
            hapticNotify('error');
            if (typeof onFail === 'function') onFail(finalObj);
        } catch (err) {
            console.warn('[gateway-watch] final check failed', err);
            hapticNotify('error');
            toast(err.message || 'خطا در بررسی نهایی', 'error', 4000);


            finalCheckInFlight = false;
            if ($check) $check.disabled = false;
            if ($label) $label.textContent = oldLabel || 'بررسی نهایی';
        }
    }

    function handleVisibility() {
        if (stopped) return;
        if (document.visibilityState === 'visible') {
            updateCountdown();
            pollOnce();
        }
    }

    function cleanup() {
        if (stopped) return;
        stopped = true;
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        if (countdownTimer) { clearInterval(countdownTimer); countdownTimer = null; }
        document.removeEventListener('visibilitychange', handleVisibility);
        if (_gwGetActive() === cleanup) _gwSetActive(null);
    }

    _gwSetActive(cleanup);

    html();
    const $dornapalDetails = view.querySelector('#watch-dornapal-details');
    if ($dornapalDetails) {
        $dornapalDetails.hidden = dornapalPaymentExpired();
        renderDornapalDetails(dornapalCard);
        $dornapalDetails.addEventListener('click', async (event) => {
            const button = event.target.closest('button[data-copy]');
            if (!button || stopped || dornapalPaymentExpired()) return;
            const copied = await copyToClipboard(button.dataset.copy);
            toast(copied ? 'کپی شد' : 'کپی ناموفق بود', copied ? 'success' : 'error');
        });
        const paymentView = view.firstElementChild;
        requestAnimationFrame(() => {
            if (!stopped && paymentView?.isConnected) {
                paymentView.scrollIntoView({ block: 'start', behavior: 'auto' });
            }
        });
    }

    const $receipt = view.querySelector('#watch-send-receipt');
    if ($receipt) {
        $receipt.addEventListener('click', () => {
            if (stopped || !atlaspayReceiptUrl || atlaspayReceiptExpiresAt * 1000 <= Date.now()) return;
            hapticImpact('light');
            openGatewayLink(atlaspayReceiptUrl, { keepMiniAppOpen: false });
        });
    }

    if (deadlineReached) {
        deadlineReached = false;
        enterDeadlineState();
    }

    const $check = view.querySelector('#watch-check');
    if ($check) {
        $check.addEventListener('click', () => {
            hapticImpact('light');
            if (cryptoCheck) {
                runCryptoCheck();
                return;
            }
            if (!deadlineReached) {
                if (isDornapal) {
                    pollOnce(dornapalInline);
                    return;
                }
                const waitMinutes = Math.max(1, Math.round(Number(timeoutSec) / 60));
                toast(`لطفاً تا پایان زمان انتظار (${waitMinutes} دقیقه) صبر کنید، سپس روی «بررسی نهایی» بزنید.`, 'warn', 4500);
                return;
            }
            runFinalCheck();
        });
    }

    const $reopen = view.querySelector('#watch-reopen');
    if ($reopen) {
        if (dornapalPaymentExpired()) $reopen.style.display = 'none';
        $reopen.addEventListener('click', () => {
            if (dornapalPaymentExpired()) return;
            hapticImpact('light');
            openGatewayLink(currentGatewayUrl, { keepMiniAppOpen });
        });
    }

    const $cancel = view.querySelector('#watch-cancel');
    function updateInvoiceActions(obj) {
        currentCancelMode = obj.cancel_mode || '';
        if ($cancel) $cancel.style.display = currentCancelMode ? '' : 'none';
        if ($dornapalDetails) {
            $dornapalDetails.hidden = dornapalPaymentExpired() || String(obj.payment_status).toLowerCase() !== 'unpaid';
        }
        if ($reopen && !isRialit) {
            currentGatewayUrl = String(obj.gateway_url || '');
            $reopen.style.display = currentGatewayUrl && !dornapalPaymentExpired() ? '' : 'none';
        }
    }
    if ($cancel) {
        $cancel.style.display = currentCancelMode ? '' : 'none';
        $cancel.addEventListener('click', async () => {
            if (!await cancelInvoice($cancel, orderId, currentCancelMode, { checkoutId })) return;
            cleanup();
            if (typeof onCancel === 'function') {
                onCancel();
            } else {
                window.location.hash = '#/';
            }
        });
    }

    pollOnce();
    if (isRialit && deadlineReached) {
        return cleanup;
    }
    pollTimer = setInterval(pollOnce, Math.max(2, pollEverySec) * 1000);
    countdownTimer = setInterval(updateCountdown, 500);
    document.addEventListener('visibilitychange', handleVisibility);

    return cleanup;
}
