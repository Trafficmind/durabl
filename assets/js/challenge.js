/**
 * The WAF challenge page (src/Waf/templates/challenge.php): starts the ALTCHA
 * widget on the same-origin worker, exchanges the solution for the challenge
 * cookie and returns the visitor to the page they asked for.
 *
 * A classic script printed after the widget's module script. The module is
 * deferred and this script is not, so the `load` listener below is in place
 * before the widget mounts. The page's values come from the widget's data
 * attributes, which the template escapes for that context.
 */
(function () {
    var widget = document.getElementById('altcha');
    var status = document.getElementById('status');
    if (!widget || !status) return;

    // ALTCHA solves with WebCrypto, which a browser offers only in a secure context.
    // Its own message for that case is fixed English text inside the widget, so the
    // widget is hidden and the page says it instead. Nothing is started.
    if (window.isSecureContext === false) {
        widget.classList.add('is-failed');
        status.textContent = 'A secure HTTPS connection is required';
        return;
    }

    // Second lock on the redirect. WafErrorPage::safe_return_url() already put the
    // value through wp_validate_redirect(), but the value started life as
    // $_SERVER['REQUEST_URI'], the widget starts on its own and the navigation
    // below needs no click. Resolved against this page, a same-origin path stays a
    // path and anything else falls back to reloading the current page.
    var returnUrl = (function (candidate) {
        try {
            var target = new URL(candidate || window.location.href, window.location.href);
            return target.origin === window.location.origin
                ? target.href
                : window.location.href;
        } catch (e) {
            return window.location.href;
        }
    })(widget.dataset.returnUrl);
    var verifyUrl = widget.dataset.verifyUrl;

    // Solve on a same-origin worker, not ALTCHA's built-in `blob:` ones: a CSP such
    // as `default-src *` with no `worker-src` refuses `blob:`, the error arrives
    // asynchronously so ALTCHA's `data:` fallback never runs, and the challenge
    // cannot pass. Hence no auto="onload" either: it could start solving before the
    // override below. `load` is dispatched only once the widget has mounted, i.e.
    // after the module registered its own factories (ours then replaces them) and
    // once `verify()` exists on the element. ALTCHA reads the registry on every
    // verify(), so a manual retry solves on this worker too. A worker URL on another
    // origin (CDN rewrite of plugins_url, domain mapping) cannot be started by
    // `new Worker()` at all, so that case keeps ALTCHA's own factory.
    widget.addEventListener('load', function () {
        var workerUrl  = widget.dataset.workerUrl;
        var sameOrigin = false;
        try {
            sameOrigin = new URL(workerUrl, window.location.href).origin === window.location.origin;
        } catch (e) {
            sameOrigin = false;
        }

        if (sameOrigin) {
            globalThis.$altcha.algorithms.set('SHA-256', function () {
                return new Worker(workerUrl);
            });
        } else {
            console.warn('Durabl challenge: worker URL is not same-origin; using the bundled worker.');
        }

        // ALTCHA 3 reads its labels from its language table, never from the
        // `configuration` attribute, and the bundle ships English only. The
        // widget re-reads the table when it changes, so this applies to the
        // label it shows while solving below.
        var i18n = globalThis.$altcha.i18n;
        if (i18n && typeof i18n.set === 'function' && typeof i18n.get === 'function') {
            i18n.set('en', Object.assign({}, i18n.get('en'), { verifying: 'Verifying\u2026' }));
        }

        widget.verify();
    }, { once: true });

    widget.addEventListener('statechange', function (ev) {
        // A solve that cannot run (workers refused by the site's CSP, the worker
        // file missing, no WebCrypto) ends here. ALTCHA's own error popover closes
        // on the first click anywhere and leaves a bare checkbox that fails the same
        // way on every click, which reads as a manual captcha nobody can pass. Hide
        // the widget and say so for good: the later states ALTCHA moves to are
        // ignored, and a reload fetches a fresh challenge. Fixed text only, no
        // payload or error detail.
        if (ev.detail.state === 'error') {
            widget.classList.add('is-failed');
            status.textContent = 'Automatic verification could not be completed in this browser. Please reload the page. If the problem persists, contact the site administrator.';
            console.error('Durabl challenge: ALTCHA could not solve the challenge.');
            return;
        }

        if (ev.detail.state !== 'verified') {
            return;
        }

        status.textContent = 'Verified. Redirecting\u2026';

        fetch(verifyUrl, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ payload: ev.detail.payload })
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.ok) {
                status.textContent = 'Verification failed. Please refresh and try again.';
                return;
            }
            var expires = data.ttl ? '; max-age=' + data.ttl : '';
            var secure  = window.location.protocol === 'https:' ? '; Secure' : '';
            document.cookie = '__tm_at=' + data.token + '; path=/' + expires + '; SameSite=Lax' + secure;
            window.location.href = returnUrl;
        })
        .catch(function () {
            status.textContent = 'Network error. Please refresh and try again.';
        });
    });
})();
