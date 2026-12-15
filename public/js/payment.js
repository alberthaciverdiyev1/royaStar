(function () {
    'use strict';

    var bound = false;

    function root() {
        return document.querySelector('[data-payment-root]');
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
        hide(el);
    }

    /**
     * The warning is dismissible for the current page view and appears again
     * after a refresh; the blocking modal cannot be dismissed by the user.
     */
    function init() {
        var el = root();
        if (!el) return;

        if (isRestricted(el)) {
            show(el);
        } else {
            show(el);
        }

        if (bound) return;
        bound = true;

        // The schedule can be changed by an admin while this page is open.
        // Recheck the server state so a stale blocking modal clears promptly.
        window.setInterval(refreshCurrentStatus, 15000);
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) refreshCurrentStatus();
        });
        window.addEventListener('focus', refreshCurrentStatus);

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

    function refreshCurrentStatus() {
        var el = root();
        if (!el || !window.fetch) return;

        var url = el.getAttribute('data-check-url');
        if (!url) return;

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
            if (!data) return;

            var stillNeedsModal = data.has_setting && data.is_active
                && ['warning', 'due', 'overdue'].indexOf(data.state) !== -1;

            if (!stillNeedsModal || data.state !== el.getAttribute('data-state')
                || String(data.restricted ? 1 : 0) !== el.getAttribute('data-restricted')) {
                window.location.reload();
                return;
            }

            el.setAttribute('data-due-date', data.due_date || '');

            var debt = el.querySelector('[data-payment-debt]');
            var overdue = el.querySelector('[data-payment-overdue]');
            var dueDate = el.querySelector('[data-payment-due-date]');
            var daysLeft = el.querySelectorAll('[data-payment-days-left]');

            if (debt) debt.textContent = Number(data.total_debt || 0).toFixed(2) + ' AZN';
            if (overdue) overdue.textContent = (data.overdue_days || 0) + ' gün';
            if (dueDate && data.due_date) {
                var parts = data.due_date.split('-');
                dueDate.textContent = parts.length === 3 ? parts[2] + '.' + parts[1] + '.' + parts[0] : data.due_date;
            }
            if (data.days_left !== null) {
                daysLeft.forEach(function (item) {
                    item.textContent = data.days_left + ' gün';
                });
            }
        }).catch(function () {
            // A temporary network error should not dismiss or block the modal.
        });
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
