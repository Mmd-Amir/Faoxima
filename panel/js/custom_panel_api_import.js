(function () {
    'use strict';
    const picker = document.getElementById('customApiImportFile');
    const exportButton = document.getElementById('customApiExportFile');
    const form = document.getElementById('customApiEditor');
    const status = document.getElementById('customApiImportStatus');
    if (!picker || !form || !status) return;

    const format = 'faoxima-custom-panel-api';
    const confirmations = /(?:^contract_confirm$|^upstream_replay_confirm$|\[replay_safe\]$)/;
    const excluded = new Set(['api_key', 'login[username]', 'edit_code', '_csrf', 'debug']);
    const jsonControls = new Set(['create_json', 'renew_json', 'login[constants]', 'login[refresh_constants]']);
    const controls = new Map(Array.from(form.elements)
        .filter(el => ['INPUT', 'SELECT', 'TEXTAREA'].includes(el.tagName) && el.name
            && !['hidden', 'password', 'file'].includes(el.type) && !excluded.has(el.name) && !confirmations.test(el.name))
        .map(el => [el.name, el]));
    const container = value => value !== null && typeof value === 'object' && !Array.isArray(value);
    function fail(message) { throw new Error(message); }

    function announce(message, ok) {
        status.hidden = false;
        status.className = 'alert ' + (ok ? 'alert-success' : 'alert-error');
        status.textContent = message;
    }

    function stage(settings) {
        const changes = [];
        function visit(values, parent = '', depth = 0) {
            if (!container(values) || depth > 4) fail('ساختار تنظیمات فایل معتبر نیست.');
            for (const [part, value] of Object.entries(values)) {
                if (!/^[a-z][a-z0-9_]*$/.test(part)) fail('فایل، یک نام فیلد نامعتبر دارد.');
                const name = parent ? parent + '[' + part + ']' : part;
                const field = controls.get(name);
                if (!field) {
                    if (container(value) && [...controls.keys()].some(key => key.startsWith(name + '['))) {
                        visit(value, name, depth + 1);
                        continue;
                    }
                    fail('این فیلد در قالب مجاز نیست: ' + name);
                }
                let normalized;
                if (field.type === 'checkbox') {
                    if (typeof value !== 'boolean') fail('برای ' + name + ' از true یا false استفاده کنید.');
                    normalized = value;
                } else if (jsonControls.has(name)) {
                    if (!container(value)) fail('مقدار ' + name + ' باید شیء JSON باشد.');
                    normalized = JSON.stringify(value, null, 2);
                } else if (field.type === 'number') {
                    if (!(Number.isSafeInteger(value) || value === '')) fail('مقدار ' + name + ' باید عدد صحیح باشد.');
                    normalized = String(value);
                    if (value !== '' && ((field.min !== '' && value < Number(field.min)) || (field.max !== '' && value > Number(field.max)))) {
                        fail('عدد ' + name + ' خارج از بازه است.');
                    }
                } else {
                    if (typeof value !== 'string') fail('مقدار ' + name + ' باید متن باشد.');
                    normalized = value;
                }
                if (field.tagName === 'SELECT' && !Array.from(field.options).some(option => option.value === normalized)) {
                    fail('گزینهٔ ' + name + ' معتبر نیست.');
                }
                const limit = field.maxLength > 0 ? field.maxLength : (jsonControls.has(name) ? 8192 : 1000);
                if (typeof normalized === 'string' && normalized.length > limit) fail('مقدار ' + name + ' بیش از حد طولانی است.');
                if (field.readOnly && field.value !== normalized) fail('فایل با فیلد ثابت ' + name + ' در پنل فعلی سازگار نیست. آن را در فرم اتصال جدید وارد کنید.');
                if (!field.readOnly) changes.push([field, normalized]);
            }
        }
        visit(settings);
        if (!changes.length) fail('فایل تنظیمی برای پر کردن فرم ندارد.');
        return changes;
    }

    function exportSettings() {
        const settings = Object.create(null);
        const sensitive = /(?:password|passwd|passphrase|secret|token|apikey|privatekey|authorization|cookie|credential)/i;
        let omitted = false;
        function removeCredentials(key, value) {
            if (sensitive.test(key.replace(/[_-]/g, ''))) {
                omitted = true;
                return undefined;
            }
            return value;
        }
        for (const [name, field] of controls) {
            let value = field.type === 'checkbox' ? field.checked : field.value;
            if (jsonControls.has(name)) {
                try { value = JSON.parse(field.value.trim() || '{}'); }
                catch { fail('پیش از دانلود، JSON فیلد ' + name + ' را اصلاح کنید.'); }
                if (!container(value)) fail('مقدار ' + name + ' باید شیء JSON باشد.');
                value = JSON.parse(JSON.stringify(value, removeCredentials));
            } else if (field.type === 'number' && value !== '') {
                value = Number(value);
            } else if (typeof value === 'string') {
                if (/^https?:\/\/[^/\s]*@/i.test(value) || /[?&](?:access_token|token|api[_-]?key|password|secret)=/i.test(value)) {
                    omitted = true;
                    continue;
                }
            }
            const parts = name.split(/[\[\]]+/).filter(Boolean);
            const key = parts.pop();
            let target = settings;
            for (const part of parts) {
                target = target[part] ??= Object.create(null);
            }
            target[key] = value;
        }
        stage(settings);
        return {settings, omitted};
    }

    exportButton?.addEventListener('click', () => {
        try {
            const {settings, omitted} = exportSettings();
            const file = new Blob([JSON.stringify({format, version: 1, settings}, null, 2) + '\n'], {
                type: 'application/json;charset=utf-8'
            });
            if (file.size > 65536) fail('حجم قالب بیشتر از ۶۴ کیلوبایت است. متن‌های طولانی فرم را کوتاه کنید.');
            const url = URL.createObjectURL(file);
            const link = document.createElement('a');
            link.href = url;
            link.download = 'custom-panel.faoxima.json';
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
            announce(omitted ? 'خروجی آماده شد. اطلاعات ورود و فیلدهای حساس از فایل کنار گذاشته شدند.'
                : 'خروجی فرم آماده شد. تنظیمات فعلی را می‌توانید دوباره وارد کنید.', true);
        } catch (error) {
            announce(error.message || 'ساخت خروجی ممکن نشد.', false);
        }
    });

    let selection = 0;
    picker.addEventListener('change', async () => {
        const file = picker.files[0];
        const turn = ++selection;
        if (!file) return;
        try {
            if (!/\.json$/i.test(file.name) || file.size > 65536) fail('یک فایل JSON با حجم حداکثر ۶۴ کیلوبایت انتخاب کنید.');
            const raw = await file.text();
            if (turn !== selection) return;
            let data;
            try { data = JSON.parse(raw.replace(/^\uFEFF/, '')); }
            catch { fail('فایل JSON معتبر نیست. متن یا نشانه‌های Markdown را از فایل بردارید.'); }
            if (!container(data) || data.format !== format || data.version !== 1
                || !container(data.settings) || Object.keys(data).some(key => !['format', 'version', 'settings'].includes(key))) {
                fail('فایل باید قالب faoxima-custom-panel-api نسخهٔ ۱ داشته باشد.');
            }
            const changes = stage(data.settings);
            for (const [field, value] of changes) {
                if (field.type === 'checkbox') field.checked = value;
                else field.value = value;
            }
            for (const el of form.elements) {
                if (el.name === 'api_key') el.value = '';
                if (el.type === 'checkbox' && confirmations.test(el.name)) el.checked = false;
            }
            announce('فیلدهای فایل در فرم قرار گرفتند. مسیرها و تیک‌ها را بررسی کنید، اطلاعات ورود را وارد کنید و تست اتصال را بزنید.', true);
        } catch (error) {
            if (turn === selection) announce(error.message || 'خواندن فایل ممکن نشد.', false);
        } finally {
            if (turn === selection) picker.value = '';
        }
    });
})();
