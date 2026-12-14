(function () {
    'use strict';

    var root = document.getElementById('qaRoot');
    if (!root) {
        return;
    }

    function showFailure(message) {
        var failure = document.getElementById('qaFailure');
        var text = document.getElementById('qaErrorText');
        var status = document.getElementById('qaStatus');
        if (text && message) {
            text.textContent = message;
        }
        if (status) {
            status.hidden = true;
        }
        if (failure) {
            failure.hidden = false;
        }
    }

    function readToken() {
        var hash = window.location.hash || '';
        var match = /(?:^#|&)t=([A-Za-z0-9_-]{43})(?:&|$)/.exec(hash);
        return match ? match[1] : '';
    }

    function clearLocation() {
        try {
            window.history.replaceState(null, '', window.location.pathname);
        } catch (e) {
        }
    }

    function browserFlow() {
        var form = document.getElementById('qaLinkForm');
        if (!form) {
            return;
        }
        var token = readToken();
        var input = form.querySelector('input[name="token"]');
        if (!token || !input) {
            clearLocation();
            showFailure(root.getAttribute('data-link-error'));
            return;
        }

        function signInWhenVisible() {
            if (document.visibilityState === 'hidden' || document.prerendering) {
                return;
            }
            document.removeEventListener('visibilitychange', signInWhenVisible);
            document.removeEventListener('prerenderingchange', signInWhenVisible);
            input.value = token;
            clearLocation();
            form.submit();
        }

        document.addEventListener('visibilitychange', signInWhenVisible);
        document.addEventListener('prerenderingchange', signInWhenVisible);
        signInWhenVisible();
    }

    function telegramFlow() {
        if (!document.getElementById('qaStatus')) {
            return;
        }
        var webApp = window.Telegram && window.Telegram.WebApp ? window.Telegram.WebApp : null;
        var initData = webApp && typeof webApp.initData === 'string' ? webApp.initData : '';
        if (webApp) {
            try {
                webApp.ready();
                webApp.expand();
            } catch (e) {
            }
        }
        if (!initData) {
            showFailure(root.getAttribute('data-launch-error'));
            return;
        }

        var body = new URLSearchParams();
        body.append('_csrf', root.getAttribute('data-csrf') || '');
        body.append('action', 'telegram');
        body.append('init_data', initData);

        fetch('quick_access.php?via=telegram', {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: body.toString()
        }).then(function (response) {
            return response.json().catch(function () {
                return null;
            });
        }).then(function (data) {
            if (data && data.ok === true && data.redirect === 'index.php') {
                window.location.replace('index.php');
                return;
            }
            showFailure(data && typeof data.message === 'string' ? data.message : root.getAttribute('data-launch-error'));
        }).catch(function () {
            showFailure(root.getAttribute('data-launch-error'));
        });
    }

    if (root.getAttribute('data-mode') === 'telegram') {
        telegramFlow();
    } else {
        browserFlow();
    }
})();
