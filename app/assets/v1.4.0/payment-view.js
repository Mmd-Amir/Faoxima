import { escapeHtml, fmtPrice, rialCopyValue, toast } from './utils.js?v=0.0.53';
import { icon } from './icons.js?v=0.0.52';
import { call } from './api.js?v=0.0.53';

const cancellationRequests = new Set();

export async function cardHandoffUrl(checkoutId = '') {
    const response = await call('payment_init', { method: 'POST', body: { method: 'carttocart_pv', handoff: true, checkout_id: checkoutId } });
    if (response?.obj?.kind === 'active_invoice') {
        throw Object.assign(new Error(response.obj.message), { data: response });
    }
    return response?.obj?.url || '';
}

export async function confirmInvoiceCancellation(mode, warning = '') {
    const abandon = mode === 'abandon';
    const message = warning || {
        abandon: 'لینک قبلی ممکن است همچنان قابل استفاده باشد. اگر پرداخت قبلی بعداً تأیید شود، مبلغ سفارش به کیف پول اضافه می‌شود.',
        deposit: 'اگر مبلغ را واریز کرده‌اید، بازگردید و وضعیت پرداخت را بررسی کنید یا رسید را از مسیر همان فاکتور ارسال کنید. این اقدام درخواست پرداخت را در فاکسیما می‌بندد.',
        provider_deposit: 'درخواست لغو به درگاه ارسال می‌شود. اگر مبلغ را واریز کرده‌اید، بازگردید و وضعیت پرداخت یا رسید را بررسی کنید.',
        local: 'این تلاش پرداخت در فاکسیما بسته می‌شود. اگر پرداخت کرده‌اید، بازگردید و وضعیت پرداخت را بررسی کنید.',
    }[mode];
    if (!message) return false;
    const label = abandon ? 'بله، انصراف می‌دهم' : 'بله، فاکتور لغو شود';
    const dialog = document.createElement('dialog');
    dialog.className = 'card-section';
    dialog.innerHTML = `<form method="dialog" class="stack">
        <p>${escapeHtml(message)}</p>
        <div class="row-spread stack-on-mobile">
            <button type="submit" class="btn btn-ghost" value="back" autofocus>بازگشت</button>
            <button type="submit" class="btn btn-primary" value="confirm">${label}</button>
        </div></form>`;
    if (typeof dialog.showModal !== 'function') return window.confirm(message);
    document.body.append(dialog);
    return new Promise(resolve => {
        dialog.addEventListener('close', () => {
            const confirmed = dialog.returnValue === 'confirm';
            dialog.remove();
            resolve(confirmed);
        }, { once: true });
        dialog.showModal();
    });
}

export async function cancelInvoice(button, orderId, mode, opts = {}) {
    if (button.disabled || cancellationRequests.has(orderId)) return false;
    cancellationRequests.add(orderId);
    button.disabled = true;
    try {
        if (!await confirmInvoiceCancellation(mode, opts.warning)) return false;
        const body = { order_id: orderId };
        if (opts.checkoutId) body.checkout_id = opts.checkoutId;
        const response = await call('crypto_cancel_invoice', { method: 'POST', body });
        const outcome = response?.obj;
        if (outcome?.kind !== 'cancelled') {
            throw new Error(outcome?.message || 'لغو فاکتور تأیید نشد. وضعیت پرداخت را بررسی کنید.');
        }
        toast(outcome.message || 'فاکتور لغو شد', 'success', 3500);
        return true;
    } catch (err) {
        toast(err.message || 'لغو فاکتور انجام نشد', 'error', 4500);
        return false;
    } finally {
        button.disabled = false;
        cancellationRequests.delete(orderId);
    }
}

export function showOpenInvoice(host, err, opts = {}) {
    const data = err?.data?.obj || err;
    const invoice = ['gateway_payment_pending', 'active_tetraminator_invoice'].includes(data?.code) ? data.invoice : null;
    if (!host || !invoice?.order_id) return false;
    const target = host.querySelector('#pay-result-host') || host;
    target.querySelector('[data-open-invoice]')?.remove();
    const box = document.createElement('section');
    box.className = 'pending-banner pending-payment';
    box.dataset.openInvoice = invoice.order_id;
    const watch = '#/watch/' + encodeURIComponent(invoice.order_id);
    box.innerHTML = `
        <div class="pending-banner-head">
            ${icon('hourglass', 'class="ico ico-leading"')}
            <strong>فاکتور باز ${escapeHtml(invoice.method_label)}</strong>
        </div>
        <div class="pending-banner-grid">
            <div><span class="muted">مبلغ</span><strong>${escapeHtml(fmtPrice(invoice.amount))}</strong></div>
            <div><span class="muted">کد پیگیری</span><strong class="mono" dir="ltr">${escapeHtml(invoice.order_id)}</strong></div>
        </div>
        <p class="muted">${escapeHtml(err.message || '')}</p>
        <div class="pending-banner-actions">
            <a class="btn btn-primary" href="${watch}">${invoice.resumable ? 'ادامه فاکتور قبلی' : 'بررسی وضعیت پرداخت'}</a>
            ${invoice.resumable && !invoice.cancel_eligible ? `<a class="btn btn-ghost" href="${watch}/status">بررسی وضعیت پرداخت</a>` : ''}
            ${invoice.cancel_eligible ? `<button type="button" class="btn btn-ghost" data-cancel-invoice>${invoice.cancel_mode === 'abandon' ? 'انصراف و پرداخت جدید' : 'لغو و دریافت فاکتور جدید'}</button>` : ''}
        </div>`;
    target.prepend(box);
    const button = box.querySelector('[data-cancel-invoice]');
    if (button) button.addEventListener('click', async () => {
        if (await cancelInvoice(button, invoice.order_id, invoice.cancel_mode, { checkoutId: data.checkout_id })) {
            box.remove();
            opts.onCancelled?.();
        }
    });
    return true;
}

export function bankDestinationHtml(number, holder, copyValue, label = 'کارت مقصد', numberId = '') {
    return `<div class="pay-bank-card"><div class="pay-bank-heading"><span>${icon('creditCard')} ${escapeHtml(label)}</span><span class="pay-bank-chip" aria-hidden="true"></span></div><div class="pay-bank-number-row"><b dir="ltr" ${numberId ? `id="${numberId}"` : ''} data-copy="${escapeHtml(copyValue)}">${escapeHtml(number)}</b><button type="button" class="pay-icon-copy copy-btn-cart" data-copy="${escapeHtml(copyValue)}" aria-label="کپی شماره کارت">${icon('copy')}</button></div><div class="pay-bank-holder"><span>به نام</span><strong>${escapeHtml(holder || '—')}</strong></div></div>`;
}

export function paymentAmountHtml(data) {
    return `<div class="pay-exact-amount"><span>${icon('wallet')} مبلغ دقیق واریز</span><strong>${escapeHtml(fmtPrice(Number(data.amount || 0)))}</strong><button type="button" class="btn btn-ghost copy-btn-amount" data-copy="${escapeHtml(rialCopyValue(data))}">${icon('copy')} <span>کپی مبلغ به ریال</span></button></div>`;
}

export function paymentResultHtml({ tone = 'pending', title, text = '', orderId = '', actions = [], iconName = '' }) {
    const states = { success: ['check', 'پرداخت تکمیل شد'], pending: ['hourglass', 'در انتظار تأیید'], receipt: ['send', 'رسید ثبت شد'], warning: ['alert', 'نیاز به پیگیری'], danger: ['xCircle', 'پرداخت تکمیل نشد'] };
    const state = states[tone] || states.pending;
    const links = actions.map((action, index) => action.recheck
        ? `<button type="button" class="btn ${index === 0 ? 'btn-primary' : 'btn-ghost'}" data-sbv-recheck>${escapeHtml(action.label)}</button>`
        : `<a href="${escapeHtml(action.href)}" class="btn ${index === 0 ? 'btn-primary' : 'btn-ghost'}">${escapeHtml(action.label)}</a>`).join('');
    return `<section class="payment-outcome" data-outcome="${states[tone] ? tone : 'pending'}" role="status"><div class="payment-result-symbol">${icon(iconName || state[0])}</div><span class="payment-result-kicker">${state[1]}</span><h2>${escapeHtml(title)}</h2>${text ? `<p class="payment-result-message">${escapeHtml(text)}</p>` : ''}${tone === 'receipt' ? '<div class="payment-receipt-status"><span></span>رسید دریافت شد<span></span>بررسی و تأیید پرداخت</div>' : ''}${orderId ? `<div class="payment-result-tracking"><span>کد پیگیری</span><b dir="ltr">${escapeHtml(orderId)}</b></div>` : ''}${links ? `<div class="payment-result-actions">${links}</div>` : ''}</section>`;
}
