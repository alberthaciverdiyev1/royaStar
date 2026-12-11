(function () {
    'use strict';

    var bound = false;

    function root() {
        return document.querySelector('[data-payment-root]');
    }

    function storageGet(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (e) {
            return null;
        }
    }

    function storageSet(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch (e) {
            // Private mode / storage disabled — the warning can show again.
        }
    }

    function lockBody(locked) {
        document.body.classList.toggle('rs-pay-locked', locked);
    }

    function show(el) {
        el.hidden = false;
        lockBody(true);

        var focusable = el.querySelector('[data-payment-check], [data-payment-close]');
        if (focusable) focusable.focus({ preventScroll: true });
    }

    function hide(el) {
        el.hidden = true;
        lockBody(false);
    }

    function isRestricted(el) {
        return el.getAttribute('data-restricted') === '1';
    }

    function closeWarning(el) {
        if (isRestricted(el)) return;

        var key = el.getAttribute('data-storage-key');
        var today = el.getAttribute('data-today');

        if (key && today) storageSet(key, today);

        hide(el);
    }

    /**
     * The warning is dismissible and shown at most once per day; the blocking
     * modal is always shown and cannot be dismissed by the user.
     */
    function init() {
        var el = root();
        if (!el) return;

        if (isRestricted(el)) {
            show(el);
        } else {
            var key = el.getAttribute('data-storage-key');
            var today = el.getAttribute('data-today');

            if (!key || storageGet(key) !== today) show(el);
        }

        if (bound) return;
        bound = true;

        document.addEventListener('click', function (event) {
            var current = root();
            if (!current) return;

            if (event.target.closest('[data-payment-close]')) {
                closeWarning(current);
                return;
            }

            if (event.target.closest('[data-payment-check]')) {
                checkStatus(current, event.target.closest('[data-payment-check]'));
            }
        });

        // A blocking modal must survive ESC and cannot be dismissed externally.
        document.addEventListener('keydown', function (event) {
            var current = root();
            if (!current || current.hidden) return;

            if (event.key === 'Escape' && !isRestricted(current)) {
                closeWarning(current);
            }
        }, true);

        document.addEventListener('keydown', function (event) {
            var current = root();
            if (!current || current.hidden || !isRestricted(current)) return;

            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);
    }

    function checkStatus(el, button) {
        var url = el.getAttribute('data-check-url');
        if (!url || !window.fetch) return;

        var original = button.innerHTML;
        button.disabled = true;
        button.textContent = 'Yoxlanılır...';

        fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (response) {
            return response.ok ? response.json() : null;
        }).then(function (payload) {
            var data = payload && payload.data ? payload.data : null;

            if (data && !data.restricted) {
                window.location.reload();
                return;
            }

            if (data) {
                var debt = el.querySelector('[data-payment-debt]');
                var overdue = el.querySelector('[data-payment-overdue]');

                if (debt) debt.textContent = Number(data.total_debt).toFixed(2) + ' AZN';
                if (overdue) overdue.textContent = (data.overdue_days || 0) + ' gün';
            }

            var feedback = el.querySelector('[data-payment-feedback]');
            if (feedback) feedback.hidden = false;
        }).catch(function () {
            var feedback = el.querySelector('[data-payment-feedback]');
            if (feedback) {
                feedback.textContent = 'Status yoxlanıla bilmədi. İnternet bağlantınızı yoxlayın.';
                feedback.hidden = false;
            }
        }).finally(function () {
            button.disabled = false;
            button.innerHTML = original;
        });
    }

    document.addEventListener('DOMContentLoaded', init);
    document.addEventListener('turbo:load', init);
})();
