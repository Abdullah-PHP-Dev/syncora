/*
 * AppDialog: the one alert / confirm modal for the whole app (styles: public/assets/css/app-dialog.css).
 *
 *   AppDialog.alert({ type: 'error', title: 'Could not save', message: 'Try again.' })   -> Promise<void>
 *   AppDialog.confirm({ title, message, confirmText, cancelText, danger: true })          -> Promise<boolean>
 *   AppDialog.prompt({ title, message, value, placeholder, multiline, maxlength, inputType }) -> Promise<string|null>
 *   AppDialog.success(message, title?) / .error / .warning / .info                       -> Promise<void>
 *
 * Options: type (success|error|warning|info|confirm), title, message, items (array, shown as a list),
 * confirmText, cancelText, danger. Text is always inserted as text, never as HTML.
 *
 * Declarative confirms (no inline JS needed), delegated from document so Vue re-mounts can't drop them:
 *   <form data-confirm="Delete this list?" data-confirm-danger data-confirm-title="..." data-confirm-ok="Delete">
 *   <button type="submit" name="action" value="send_now" data-confirm="Send now?">   (keeps name/value)
 *   <a href="/x" data-confirm="Leave?">  |  <a href="#" data-confirm="..." data-confirm-submit="form-id">
 *
 * window.alert is routed here too, so any remaining or third-party alert() gets the same modal.
 */
(function () {
    'use strict';
    if (window.AppDialog) return;

    var nativeAlert = window.alert ? window.alert.bind(window) : null;
    var ar = /^ar/i.test(document.documentElement.lang || '') || document.documentElement.dir === 'rtl';
    var L = ar
        ? { ok: 'حسناً', cancel: 'إلغاء', confirm: 'تأكيد', close: 'إغلاق', success: 'تم بنجاح', error: 'حدث خطأ', warning: 'تنبيه', info: 'معلومة', ask: 'هل أنت متأكد؟' }
        : { ok: 'OK', cancel: 'Cancel', confirm: 'Confirm', close: 'Close', success: 'Success', error: 'Something went wrong', warning: 'Please check', info: 'Notice', ask: 'Are you sure?' };

    var ICONS = {
        success: '<path d="M20 6 9 17l-5-5"/>',
        error: '<circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/>',
        warning: '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        info: '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4M12 8h.01"/>',
        confirm: '<circle cx="12" cy="12" r="9"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3M12 17h.01"/>'
    };

    var queue = [];
    var busy = false;

    function guessType(text) {
        if (/error|fail|could ?n.?t|unable|invalid|not allowed|denied|خطأ|فشل|تعذر/i.test(text)) return 'error';
        if (/success|saved|published|done|تم /i.test(text)) return 'success';
        if (/please|required|select|enter|fix|must|يرجى|الرجاء/i.test(text)) return 'warning';
        return 'info';
    }

    function normalize(opts, kind) {
        if (opts == null || typeof opts !== 'object') opts = { message: opts == null ? '' : String(opts) };
        var o = Object.assign({}, opts);
        o.kind = kind;
        o.message = o.message == null ? '' : String(o.message);
        o.type = ICONS[o.type] ? o.type : (kind === 'confirm' ? (o.danger ? 'warning' : 'confirm') : kind === 'prompt' ? 'info' : guessType(o.message + ' ' + (o.title || '')));
        if (kind === 'prompt' && (o.title == null || o.title === '') && o.message) { o.title = o.message; o.message = ''; }
        if (o.title == null || o.title === '') o.title = kind === 'confirm' ? L.ask : L[o.type === 'confirm' ? 'info' : o.type];
        return o;
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text != null) n.textContent = text;
        return n;
    }

    function render(o, resolve) {
        var previous = document.activeElement;
        var backdrop = el('div', 'app-dialog-backdrop');
        var box = el('div', 'app-dialog app-dialog--' + o.type);
        var id = 'app-dialog-' + Date.now();
        box.setAttribute('role', o.kind === 'alert' ? 'dialog' : 'alertdialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-labelledby', id + '-t');
        box.setAttribute('aria-describedby', id + '-m');
        if (document.documentElement.dir) box.setAttribute('dir', document.documentElement.dir);

        var close = el('button', 'app-dialog__close', '×');
        close.type = 'button';
        close.setAttribute('aria-label', L.close);
        var icon = el('div', 'app-dialog__icon');
        icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONS[o.type] + '</svg>';
        var title = el('h2', 'app-dialog__title', o.title);
        title.id = id + '-t';
        var msg = el('p', 'app-dialog__message', o.message);
        msg.id = id + '-m';
        box.append(close, icon, title, msg);
        if (Array.isArray(o.items) && o.items.length) {
            var list = el('ul', 'app-dialog__list');
            o.items.forEach(function (item) { list.appendChild(el('li', null, String(item))); });
            box.appendChild(list);
        }
        var input = null;
        if (o.kind === 'prompt') {
            input = document.createElement(o.multiline ? 'textarea' : 'input');
            input.className = 'app-dialog__input';
            if (!o.multiline) input.type = o.inputType || 'text';
            else input.rows = 4;
            input.value = o.value == null ? '' : String(o.value);
            if (o.placeholder) input.placeholder = o.placeholder;
            if (o.maxlength) input.maxLength = o.maxlength;
            input.setAttribute('aria-labelledby', id + '-t');
            box.appendChild(input);
        }
        var actions = el('div', 'app-dialog__actions');
        var cancel = null;
        if (o.kind !== 'alert') {
            cancel = el('button', 'app-dialog__btn app-dialog__btn--ghost', o.cancelText || L.cancel);
            cancel.type = 'button';
            actions.appendChild(cancel);
        }
        var ok = el('button', 'app-dialog__btn app-dialog__btn--primary' + (o.danger ? ' app-dialog__btn--danger' : ''), o.confirmText || (o.kind === 'alert' ? L.ok : L.confirm));
        ok.type = 'button';
        actions.appendChild(ok);
        box.appendChild(actions);
        backdrop.appendChild(box);
        document.body.appendChild(backdrop);
        document.body.classList.add('app-dialog-open');
        requestAnimationFrame(function () { backdrop.classList.add('is-open'); });
        if (input) { input.focus(); input.select(); } else (o.danger && cancel ? cancel : ok).focus();

        var done = false;
        function finish(result) {
            if (done) return;
            done = true;
            document.removeEventListener('keydown', onKey, true);
            backdrop.classList.remove('is-open');
            setTimeout(function () {
                backdrop.remove();
                if (!document.querySelector('.app-dialog-backdrop')) document.body.classList.remove('app-dialog-open');
                if (previous && typeof previous.focus === 'function' && document.contains(previous)) previous.focus();
                resolve(o.kind === 'prompt' ? (result === true ? input.value : null) : result);
            }, 160);
        }
        function onKey(e) {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); finish(false); }
            else if (e.key === 'Enter' && input && e.target === input && !o.multiline) { e.preventDefault(); finish(true); }
            else if (e.key === 'Tab') {
                var f = Array.prototype.slice.call(box.querySelectorAll('button, input, textarea'));
                var i = f.indexOf(document.activeElement);
                e.preventDefault();
                f[(i + (e.shiftKey ? -1 : 1) + f.length) % f.length].focus();
            }
        }
        document.addEventListener('keydown', onKey, true);
        ok.addEventListener('click', function () { finish(true); });
        close.addEventListener('click', function () { finish(false); });
        if (cancel) cancel.addEventListener('click', function () { finish(false); });
        backdrop.addEventListener('mousedown', function (e) { if (e.target === backdrop) finish(false); });
    }

    function next() {
        if (busy || !queue.length) return;
        if (!document.body) { document.addEventListener('DOMContentLoaded', next, { once: true }); return; }
        busy = true;
        var job = queue.shift();
        render(job.o, function (result) {
            busy = false;
            job.resolve(job.o.kind === 'confirm' ? result === true : job.o.kind === 'prompt' ? result : undefined);
            next();
        });
    }

    function open(opts, kind) {
        return new Promise(function (resolve) {
            queue.push({ o: normalize(opts, kind), resolve: resolve });
            next();
        });
    }

    function shorthand(type) {
        return function (message, title, extra) { return open(Object.assign({ type: type, message: message, title: title }, extra || {}), 'alert'); };
    }

    window.AppDialog = {
        alert: function (opts) { return open(opts, 'alert'); },
        confirm: function (opts) { return open(opts, 'confirm'); },
        prompt: function (opts) { return open(opts, 'prompt'); },
        success: shorthand('success'),
        error: shorthand('error'),
        warning: shorthand('warning'),
        info: shorthand('info'),
        nativeAlert: nativeAlert
    };

    window.alert = function (message) { window.AppDialog.alert({ message: message == null ? '' : String(message) }); };

    function optionsFrom(node) {
        var d = node.dataset;
        return {
            message: d.confirm,
            title: d.confirmTitle || undefined,
            confirmText: d.confirmOk || undefined,
            cancelText: d.confirmCancel || undefined,
            danger: d.confirmDanger !== undefined && d.confirmDanger !== 'false'
        };
    }

    // Forms: <form data-confirm>. A submit that already passed the dialog carries a one-time pass.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) return;
        if (form.__appDialogPass) { form.__appDialogPass = false; return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        var submitter = e.submitter || null;
        window.AppDialog.confirm(optionsFrom(form)).then(function (yes) {
            if (!yes) return;
            form.__appDialogPass = true;
            if (submitter && typeof form.requestSubmit === 'function') form.requestSubmit(submitter);
            else if (typeof form.requestSubmit === 'function') form.requestSubmit();
            else form.submit();
        });
    }, true);

    // Buttons and links: <button data-confirm> (keeps its name/value), <a href data-confirm>, data-confirm-submit="form-id".
    document.addEventListener('click', function (e) {
        var node = e.target.closest && e.target.closest('[data-confirm]:not(form)');
        if (!node || node.disabled) return;
        if (node.__appDialogPass) { node.__appDialogPass = false; return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        window.AppDialog.confirm(optionsFrom(node)).then(function (yes) {
            if (!yes) return;
            var target = node.dataset.confirmSubmit ? document.getElementById(node.dataset.confirmSubmit) : null;
            if (target) {
                if (typeof target.requestSubmit === 'function') { target.__appDialogPass = true; target.requestSubmit(); } else target.submit();
            } else if (node.tagName === 'A' && node.getAttribute('href') && node.getAttribute('href').charAt(0) !== '#' && !/^javascript:/i.test(node.getAttribute('href'))) {
                window.location.href = node.href;
            } else {
                var form = node.form;
                if (form && node.type === 'submit' && typeof form.requestSubmit === 'function') { form.__appDialogPass = form.hasAttribute('data-confirm'); form.requestSubmit(node); }
                else { node.__appDialogPass = true; node.click(); }
            }
        });
    }, true);
})();
