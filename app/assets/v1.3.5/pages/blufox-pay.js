import { call } from '../api.js?v=0.0.53';
import { escapeHtml, toast, copyToClipboard } from '../utils.js?v=0.0.53';
import { icon } from '../icons.js?v=0.0.52';
import { hapticImpact, hapticNotify } from '../telegram.js?v=0.0.52';
import { getToken } from '../state.js';

const POLL_INTERVAL_MS = 6000;
const SERVICE_READY_POLL_MS = 3000;
const SERVICE_READY_MAX_TRIES = 40;
const FAIL_PHASES = ['expired', 'canceled', 'rejected'];
const BUTTON_CLASSES = {
    primary: 'btn-primary',
    success: 'bfx-action-success',
    danger: 'bfx-action-danger',
    none: 'btn-ghost',
};

function buttonClass(view, role) {
    const style = view.button_styles?.[role] ?? (role === 'check_status' ? 'primary' : 'none');
    return 'btn ' + (Object.prototype.hasOwnProperty.call(BUTTON_CLASSES, style) ? BUTTON_CLASSES[style] : BUTTON_CLASSES.none);
}

function pad2(n) { return n < 10 ? '0' + n : String(n); }

function fmtClock(totalSec) {
    const s = Math.max(0, Math.floor(totalSec));
    const hours = Math.floor(s / 3600);
    const minutes = Math.floor((s % 3600) / 60);
    const secs = s % 60;
    return hours > 0 ? pad2(hours) + ':' + pad2(minutes) + ':' + pad2(secs) : pad2(minutes) + ':' + pad2(secs);
}

function fmtNum(n) {
    return Number(n || 0).toLocaleString('en-US');
}

function rememberBlufoxName(name) {
    if (!name) return;
    try { window.localStorage.setItem('faoxima_blufox_name', String(name)); } catch (_) {}
}

function failTitle(phase) {
    if (phase === 'canceled') return 'فاکتور لغو شد';
    if (phase === 'rejected') return 'پرداخت تأیید نشد';
    return 'مهلت فاکتور به پایان رسید';
}

export function startBlufoxPay(view, orderId, opts = {}) {
    const { mode = 'recharge', onSuccess, onFail, onCancel, initialView = null } = opts;

    if (typeof window !== 'undefined' && typeof window.__faoximaBlufoxCleanup === 'function') {
        try { window.__faoximaBlufoxCleanup(); } catch (_) {}
    }

    let data = initialView;
    let offsetSec = 0;
    let signature = '';
    let pollTimer = null;
    let tickTimer = null;
    let stopped = false;
    let polling = false;
    let busy = false;
    let checking = false;
    let finishing = false;
    let uploading = false;

    function serverNow() {
        return Math.floor(Date.now() / 1000) + offsetSec;
    }

    function cleanup() {
        if (stopped) return;
        stopped = true;
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        if (tickTimer) { clearInterval(tickTimer); tickTimer = null; }
        document.removeEventListener('visibilitychange', onVisibility);
        if (typeof window !== 'undefined' && window.__faoximaBlufoxCleanup === cleanup) {
            window.__faoximaBlufoxCleanup = null;
        }
    }

    function frame(inner) {
        return `<article class="tpc-page bfx-page"><div class="tpc-body">${inner}</div></article>`;
    }

    function statusIcon(v) {
        if (v.phase === 'confirming' || v.phase === 'under_review' || v.phase === 'receipt_review' || v.phase === 'deadline_check') return icon('hourglass', 'class="ico ico-xxl ico-accent"');
        return icon('creditCard', 'class="ico ico-xxl ico-accent"');
    }

    function amountBlock(v) {
        const copy = v.phase === 'awaiting_payment' && /^[1-9][0-9]*$/.test(String(v.amount_copy_value || ''))
            ? `<button type="button" class="${buttonClass(v, 'copy_amount')}" id="bfx-copy-amount">${icon('copy')}<span>${escapeHtml((v.labels && v.labels.copy_amount) || 'کپی مبلغ به ریال')}</span></button>`
            : '';
        return `<section class="tpc-amount-card"><span class="pay-eyebrow">مبلغ دقیق قابل پرداخت</span><strong>${fmtNum(v.payable_rial)} <small>ریال</small></strong><div class="tpc-request-amount"><span>مبلغ ${mode === 'direct_buy' ? 'خرید' : 'شارژ'}</span><b>${fmtNum(v.request_amount)} تومان</b></div><div class="tpc-request-amount"><span>کارمزد شناسایی</span><b>${fmtNum(v.fee_toman)} تومان</b></div>${copy}</section>`;
    }

    function cardBlock(v) {
        if (v.phase !== 'awaiting_payment' || !v.card_complete) return '';
        const copy = /^[0-9]{16}$/.test(String(v.card_copy_value || ''))
            ? `<button type="button" class="${buttonClass(v, 'copy_card')} btn-block mt-sm" id="bfx-copy-card">${icon('copy')}<span>${escapeHtml((v.labels && v.labels.copy_card) || 'کپی شماره کارت')}</span></button>`
            : '';
        return `<section class="pay-bank-card"><div class="pay-bank-heading"><span>${icon('creditCard')} ${escapeHtml(v.bank_name || 'کارت مقصد')}</span><span class="pay-bank-chip" aria-hidden="true"></span></div><div class="pay-bank-number-row"><b dir="ltr">${escapeHtml(v.card_number_display || v.card_number)}</b></div>${copy}<div class="pay-bank-holder"><span>به نام</span><strong>${escapeHtml(v.card_name || '—')}</strong></div></section>`;
    }

    function timerBlock(v) {
        if (v.phase !== 'awaiting_payment' || !(v.deadline_at > 0)) return '';
        return `<div class="tpc-timer-card">${icon('hourglass')}<div><b>مهلت پرداخت فاکتور</b><span>تا پایان فرصت واریز</span></div><strong id="bfx-timer" dir="ltr">${fmtClock(Number(v.deadline_at) - serverNow())}</strong></div>`;
    }

    function receiptAvailable(v) {
        const receipt = v.receipt || {};
        const now = serverNow();
        return !!receipt.enabled && now >= Number(receipt.available_at || 0) && now < Number(v.deadline_at || 0);
    }

    function receiptBlock(v) {
        const receipt = v.receipt || {};
        if (!receipt.enabled) return '';
        const labels = v.labels || {};
        const open = receiptAvailable(v);
        const label = open ? (labels.receipt || 'ارسال رسید') : (labels.receipt_later || 'ارسال رسید');
        const hint = (v.messages && v.messages.receipt_hint) || '';
        return `<div class="tpc-actions"><input type="file" id="bfx-receipt-file" accept="image/*" hidden><div class="tpc-action-row"><button type="button" class="${buttonClass(v, 'send_receipt')}" id="bfx-receipt"${open ? '' : ' disabled'}>${icon('copy', 'class="ico ico-leading"')}<span>${escapeHtml(label)}</span></button></div>${hint ? `<p class="muted" style="font-size:12px">${escapeHtml(hint)}</p>` : ''}</div>`;
    }

    async function uploadReceipt(file) {
        if (uploading || stopped) return;
        if (file.size > 8 * 1024 * 1024) {
            toast('حجم تصویر باید کمتر از ۸ مگابایت باشد', 'error', 4000);
            return;
        }
        uploading = true;
        const $button = view.querySelector('#bfx-receipt');
        if ($button) $button.disabled = true;
        try {
            const body = new FormData();
            body.append('order_id', orderId);
            body.append('photo', file);
            const apiUrl = (window.__APP_CONFIG__ || {}).apiUrl || '';
            const res = await fetch(`${apiUrl}/miniapp.php?actions=payment_receipt`, {
                method: 'POST',
                headers: { 'Authorization': 'Bearer ' + (getToken() || '') },
                body,
            });
            let envelope = null;
            try { envelope = await res.json(); } catch (_) {}
            if (!res.ok || !envelope || !envelope.status) {
                throw new Error((envelope && envelope.msg) || 'ارسال رسید انجام نشد');
            }
            hapticNotify('success');
            toast((envelope.obj && envelope.obj.message) || 'رسید ثبت شد', 'success', 4500);
        } catch (err) {
            hapticNotify('error');
            toast((err && err.message) || 'ارسال رسید انجام نشد', 'error', 5000);
            if ($button) $button.disabled = false;
        } finally {
            uploading = false;
            await poll();
        }
    }

    function actionsBlock(v) {
        const labels = v.labels || {};
        const buttons = [];
        if (!FAIL_PHASES.includes(v.phase) && v.phase !== 'paid') {
            buttons.push(`<button type="button" class="${buttonClass(v, 'check_status')}" id="bfx-refresh">${icon('refresh', 'class="ico ico-leading"')}<span>${escapeHtml(labels.check || 'بررسی پرداخت')}</span></button>`);
        }
        if (v.can_cancel) {
            buttons.push(`<button type="button" class="${buttonClass(v, 'cancel_transaction')}" id="bfx-cancel">${icon('xCircle', 'class="ico ico-leading"')}<span>${escapeHtml(labels.cancel || 'لغو فاکتور')}</span></button>`);
        }
        return buttons.length ? `<div class="tpc-actions"><div class="tpc-action-row">${buttons.join('')}</div></div>` : '';
    }

    function render() {
        if (stopped || !data) return;
        const v = data;
        const messages = v.messages || {};
        view.innerHTML = frame(`
            <div class="tpc-heading">
                <span class="tpc-heading-icon">${statusIcon(v)}</span>
                <h2 style="margin:8px 0 4px;font-size:18px">${escapeHtml(v.gateway_title || 'بلو فاکس')}</h2>
                <p class="muted" style="font-size:13px;white-space:pre-line">${escapeHtml(messages.status || '')}</p>
            </div>
            ${amountBlock(v)}
            ${cardBlock(v)}
            ${v.phase === 'awaiting_payment' ? `<div class="tpc-notices"><p>${icon('alert')}<span>${escapeHtml(messages.amount_warning || '')}</span></p><p>${icon('info')}<span>${escapeHtml(messages.card_only_warning || '')}</span></p></div>` : ''}
            ${timerBlock(v)}
            ${receiptBlock(v)}
            ${actionsBlock(v)}
            <p class="tpc-tracking">شناسه پیگیری: <span class="mono gold" dir="ltr">${escapeHtml(v.tracking_code || orderId)}</span></p>`);
        bind();
    }

    function bind() {
        const $ = (sel) => view.querySelector(sel);
        const $amount = $('#bfx-copy-amount');
        if ($amount) $amount.addEventListener('click', async () => {
            hapticImpact('light');
            const ok = await copyToClipboard(String(data.amount_copy_value || ''));
            toast(ok ? 'مبلغ پرداخت کپی شد' : 'کپی انجام نشد', ok ? 'success' : 'error', 2000);
        });
        const $card = $('#bfx-copy-card');
        if ($card) $card.addEventListener('click', async () => {
            hapticImpact('light');
            const ok = await copyToClipboard(String(data.card_copy_value || ''));
            toast(ok ? 'شماره کارت کپی شد' : 'کپی انجام نشد', ok ? 'success' : 'error', 2000);
        });
        const $refresh = $('#bfx-refresh');
        if ($refresh) $refresh.addEventListener('click', async () => {
            if (checking) return;
            hapticImpact('light');
            $refresh.disabled = true;
            const $label = $refresh.querySelector('span');
            if ($label) $label.textContent = 'در حال بررسی بانک…';
            await liveCheck();
            const $again = $('#bfx-refresh');
            if ($again) {
                $again.disabled = false;
                const $againLabel = $again.querySelector('span');
                if ($againLabel) $againLabel.textContent = (data.labels && data.labels.check) || 'بررسی پرداخت';
            }
        });
        const $receipt = $('#bfx-receipt');
        const $receiptFile = $('#bfx-receipt-file');
        if ($receipt && $receiptFile) {
            $receipt.addEventListener('click', () => {
                hapticImpact('light');
                $receiptFile.click();
            });
            $receiptFile.addEventListener('change', () => {
                const file = $receiptFile.files && $receiptFile.files[0];
                if (file) uploadReceipt(file);
            });
        }
        const $cancel = $('#bfx-cancel');
        if ($cancel) $cancel.addEventListener('click', async () => {
            if (busy) return;
            if (!window.confirm((data.messages && data.messages.cancel_confirm) || 'آیا از لغو این فاکتور اطمینان دارید؟')) return;
            busy = true;
            $cancel.disabled = true;
            try {
                const res = await call('blufox_cancel', { method: 'POST', body: { order_id: orderId } });
                const next = res && res.obj && res.obj.view;
                if (next) applyView(next, true);
                if (typeof onCancel === 'function') {
                    cleanup();
                    onCancel();
                }
            } catch (err) {
                toast(err.message || 'لغو فاکتور انجام نشد', 'error', 4000);
                $cancel.disabled = false;
                await poll();
            } finally {
                busy = false;
            }
        });
    }

    function signatureOf(v) {
        const receipt = v.receipt || {};
        return [v.phase, v.payable_rial, v.can_cancel, v.card_number, v.deadline_at, receipt.enabled, receipt.submitted, v.gateway_title, JSON.stringify(v.button_styles), JSON.stringify(v.labels)].join('|');
    }

    function applyView(v, force) {
        if (!v || stopped) return;
        offsetSec = Number(v.now || 0) - Math.floor(Date.now() / 1000);
        const prevPhase = data ? data.phase : '';
        data = v;
        rememberBlufoxName(v.gateway_title);
        if (v.phase === 'paid') {
            finishPaid();
            return;
        }
        if (FAIL_PHASES.includes(v.phase)) {
            finishFail(v);
            return;
        }
        const next = signatureOf(v);
        if (force || next !== signature || prevPhase !== v.phase) {
            signature = next;
            render();
        }
    }

    async function poll() {
        if (polling || stopped) return;
        polling = true;
        try {
            const res = await call('blufox_view', { params: { order_id: orderId } });
            if (res && res.obj && res.obj.view) applyView(res.obj.view, false);
        } catch (err) {
            console.warn('[blufox] poll failed', err);
        } finally {
            polling = false;
        }
    }

    async function liveCheck() {
        if (checking || stopped) return;
        checking = true;
        try {
            const res = await call('blufox_check', { method: 'POST', body: { order_id: orderId } });
            const obj = (res && res.obj) || {};
            const check = obj.check || {};
            const outcome = String(check.outcome || '');
            if (check.message && outcome !== 'confirmed') {
                const type = outcome === 'processing' || outcome === 'review' ? 'success' : (outcome === 'unavailable' ? 'error' : 'info');
                toast(String(check.message), type, 4500);
            }
            if (obj.view) applyView(obj.view, true);
        } catch (err) {
            toast((err && err.message) || 'بررسی پرداخت انجام نشد', 'error', 4000);
        } finally {
            checking = false;
        }
    }

    function tick() {
        if (stopped || !data) return;
        const $receipt = view.querySelector('#bfx-receipt');
        if ($receipt && $receipt.disabled && !uploading && receiptAvailable(data)) {
            $receipt.disabled = false;
            const $label = $receipt.querySelector('span');
            if ($label) $label.textContent = (data.labels && data.labels.receipt) || 'ارسال رسید';
        }
        const $timer = view.querySelector('#bfx-timer');
        if (!$timer) return;
        const left = Number(data.deadline_at || 0) - serverNow();
        $timer.textContent = fmtClock(left);
        if (left <= 0 && data.phase === 'awaiting_payment') poll();
    }

    function onVisibility() {
        if (document.visibilityState === 'visible') poll();
    }

    function renderDone(statusObj) {
        const credited = fmtNum((statusObj && statusObj.amount) || (data && data.request_amount) || 0);
        view.innerHTML = frame(`
            <div class="payment-outcome" data-outcome="success">
                <div style="font-size:42px;line-height:1;color:var(--green);margin:4px 0 10px">${icon('checkCircle', 'class="ico ico-xxl ico-success"')}</div>
                <h2 style="margin:6px 0;font-size:18px">پرداخت با موفقیت تأیید شد</h2>
                <p class="muted">${mode === 'direct_buy' ? 'سرویس شما فعال شد.' : `مبلغ ${credited} تومان به کیف پول شما اضافه شد.`}</p>
                <div class="kv mt-md"><span class="kv-label">شناسه پیگیری</span><span class="kv-value mono gold">${escapeHtml((data && data.tracking_code) || orderId)}</span></div>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/account" class="btn btn-primary btn-block" style="flex:1">حساب من</a>
                    <a href="#/buy" class="btn btn-ghost btn-block" style="flex:1">خرید سرویس</a>
                </div>
            </div>`);
    }

    async function finishPaid() {
        if (finishing) return;
        finishing = true;
        cleanup();
        hapticNotify('success');
        view.innerHTML = frame(`
            <div style="text-align:center;padding:14px 0">
                ${icon('hourglass', 'class="ico ico-xxl ico-accent"')}
                <h2 style="margin:10px 0 4px;font-size:18px">پرداخت شما تأیید شد</h2>
                <p class="muted" style="font-size:13px">${mode === 'direct_buy' ? 'در حال ساخت سرویس…' : 'در حال نهایی‌سازی…'}</p>
            </div>`);
        let statusObj = {};
        for (let i = 0; i < SERVICE_READY_MAX_TRIES; i++) {
            try {
                const res = await call('payment_status', { params: { order_id: orderId } });
                statusObj = (res && res.obj) || {};
            } catch (_) {}
            if (mode !== 'direct_buy' || statusObj.is_service_ready) break;
            await new Promise((r) => setTimeout(r, SERVICE_READY_POLL_MS));
        }
        if (typeof onSuccess === 'function') {
            onSuccess(statusObj);
            return;
        }
        if (statusObj.is_service_ready && statusObj.service) {
            try {
                const mod = await import('./service-success.js');
                if (mod && typeof mod.renderServiceSuccess === 'function') {
                    mod.renderServiceSuccess(view, { order_id: statusObj.order_id, service: statusObj.service }, {
                        productName: statusObj.service.product_name || '',
                        panelName: statusObj.service.panel_name || '',
                    });
                    return;
                }
            } catch (_) {}
        }
        renderDone(statusObj);
    }

    function finishFail(v) {
        if (finishing) return;
        finishing = true;
        cleanup();
        hapticNotify('error');
        if (typeof onFail === 'function') {
            onFail({ status: v.phase, message: (v.messages && v.messages.status) || '' });
            return;
        }
        view.innerHTML = frame(`
            <div class="payment-outcome" data-outcome="fail">
                <div style="font-size:42px;line-height:1;margin:4px 0 10px">${icon('xCircle', 'class="ico ico-xxl ico-warn"')}</div>
                <h2 style="margin:6px 0;font-size:18px">${escapeHtml(failTitle(v.phase))}</h2>
                <p class="muted">${escapeHtml((v.messages && v.messages.status) || '')}</p>
                <div class="kv mt-md"><span class="kv-label">شناسه پیگیری</span><span class="kv-value mono gold">${escapeHtml(v.tracking_code || orderId)}</span></div>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/" class="btn btn-primary btn-block" style="flex:1">بازگشت</a>
                </div>
            </div>`);
    }

    window.__faoximaBlufoxCleanup = cleanup;
    document.addEventListener('visibilitychange', onVisibility);
    if (data) {
        applyView(data, true);
    } else {
        view.innerHTML = frame(`<div style="text-align:center;padding:24px 0">${icon('hourglass', 'class="ico ico-xxl ico-accent"')}<p class="muted">در حال بارگذاری فاکتور…</p></div>`);
        poll();
    }
    if (!stopped) {
        pollTimer = setInterval(poll, POLL_INTERVAL_MS);
        tickTimer = setInterval(tick, 1000);
    }
    return cleanup;
}
