(function () {
    'use strict';
    const picker = document.getElementById('cpgImportFile');
    const importForm = document.getElementById('cpgImportForm');
    const importField = document.getElementById('cpgImportJson');
    const status = document.getElementById('cpgImportStatus');

    function announce(message, ok) {
        if (!status) return;
        status.hidden = false;
        status.className = 'alert ' + (ok ? 'alert-success' : 'alert-error');
        status.textContent = message;
    }

    if (picker && importForm && importField) {
        picker.addEventListener('change', async () => {
            const file = picker.files[0];
            if (!file) return;
            try {
                if (!/\.json$/i.test(file.name) || file.size > 65536) {
                    announce('یک فایل JSON با حجم حداکثر ۶۴ کیلوبایت انتخاب کنید.', false);
                    return;
                }
                importField.value = await file.text();
                announce('فایل برای بررسی روی سرور ارسال می‌شود…', true);
                importForm.submit();
            } catch (error) {
                announce('خواندن فایل ممکن نشد.', false);
            } finally {
                picker.value = '';
            }
        });
    }

    document.querySelectorAll('[data-copy]').forEach((button) => {
        button.addEventListener('click', async () => {
            const source = document.getElementById(button.getAttribute('data-copy'));
            if (!source) return;
            const text = source.textContent.trim();
            const label = button.textContent;
            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const area = document.createElement('textarea');
                    area.value = text;
                    area.setAttribute('readonly', '');
                    area.style.position = 'fixed';
                    area.style.opacity = '0';
                    document.body.append(area);
                    area.select();
                    document.execCommand('copy');
                    area.remove();
                }
                button.textContent = 'کپی شد';
            } catch (error) {
                button.textContent = 'کپی نشد';
            }
            setTimeout(() => { button.textContent = label; }, 1600);
        });
    });
})();
