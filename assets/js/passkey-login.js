/**
 * Passkey sign-in on wp-login.php and on WooCommerce's login form (My Account and the
 * checkout login reminder), where the block carries `data-tm-context="shop"`.
 *
 * Deliberately standalone: the login page loads no React bundle and no build step
 * runs over it, so the two base64url helpers here are a copy of the ones in
 * `frontend/src/lib/webauthn.js` rather than an import. That duplication is the price
 * of not shipping a 700KB vendor chunk to a page whose job is a form — but it is a
 * copy, so a change to the encoding has to be made in both places.
 *
 * The button is hidden by the markup and revealed here, because only this code can
 * tell whether the browser can run a ceremony at all.
 *
 * Every block on the page is bound on its own, to its own form: a themed page can hold
 * several shop login forms (a header or off-canvas one beside My Account's), so the shop's
 * block carries no ids and is found by its class. wp-login.php's block has the same
 * classes, and its ids besides.
 */
(function () {
    var config = window.tmPasskeyLogin;
    if (!config || !config.begin || !config.complete) return;

    var supported = !!window.PublicKeyCredential
        && !!(window.navigator.credentials && window.navigator.credentials.get);

    // A browser that cannot do this is shown nothing at all; one that could if the page
    // were secure is told so, because that is a fixable configuration and not a dead end.
    if (!supported) return;

    var containers = document.querySelectorAll('.tm-passkey-login');
    for (var i = 0; i < containers.length; i++) setUp(containers[i]);

    function setUp(container) {
        if (container.tmPasskeyBound) return;
        var button  = container.querySelector('.tm-passkey-login__button');
        var message = container.querySelector('.tm-passkey-login__message');
        if (!button) return;
        container.tmPasskeyBound = true;

        var form = container.closest ? container.closest('form') : null;
        var shop = 'shop' === container.getAttribute('data-tm-context');

        moveBelowSubmit(container, form);

        if (!window.isSecureContext) {
            container.hidden = false;
            button.disabled = true;
            say(message, config.i18n.insecure);
            return;
        }

        container.hidden = false;

        button.addEventListener('click', function () {
            signIn(button, message, form, shop);
        });
    }

    // `login_form` fires between the password field and the "Remember Me"/submit
    // row, so PHP can only print the block *into* the form's controls, splitting
    // them. It belongs under the submit row, and this is the first code that runs
    // once core has printed the rest of the form — so the move happens here.
    // A theme that replaced the submit row leaves the block where it was printed.
    function moveBelowSubmit(container, form) {
        var submitRow = findSubmitRow(container, form);
        if (submitRow && submitRow.parentNode) {
            submitRow.parentNode.insertBefore(container, submitRow.nextSibling);
        }
    }

    // Core's form has `p.submit`; WooCommerce's puts its submit button in a plain
    // `p.form-row` (or a theme's own wrapper), so the row is the one around the button.
    function findSubmitRow(container, form) {
        if (!form) return null;

        var row = form.querySelector('p.submit');
        if (row) return row;

        var submit = form.querySelector('button[name="login"], button[type="submit"], input[type="submit"]');
        row = submit && submit.parentNode;

        return row && row !== form && form.contains(row) && !row.contains(container) ? row : null;
    }

    function say(message, text) {
        if (message) message.textContent = text || '';
    }

    function fromBase64Url(value) {
        var padded = String(value).replace(/-/g, '+').replace(/_/g, '/');
        var binary = window.atob(padded + '='.repeat((4 - (padded.length % 4)) % 4));
        var bytes  = new Uint8Array(binary.length);
        for (var i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
        return bytes;
    }

    function toBase64Url(buffer) {
        var bytes  = new Uint8Array(buffer);
        var binary = '';
        for (var i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
        return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function post(url, body) {
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (response.ok) return data;
                // 429 is the throttle and says something a person can act on; every
                // other refusal is deliberately one sentence — the server will not say
                // whether a credential is known here, and neither may this. The exception
                // is a refusal the server wrote for the verified account holder, already
                // reduced to inline markup there.
                var error = new Error('request failed');
                error.status = response.status;
                if ('durabl_sign_in_refused' === data.code && data.message) error.html = String(data.message);
                throw error;
            });
        });
    }

    function failureText(error) {
        if (error && 429 === error.status) return config.i18n.rateLimited;
        if (error && error.status) return config.i18n.failed;
        return config.i18n.unreachable;
    }

    // Whatever the form was asked to return to — wp-login.php's `redirect_to`,
    // WooCommerce's `redirect` (checkout) — and the "Remember Me" box if the form has
    // one: the two things the form itself would have carried. The shop's My Account
    // form names no target; the page it is on is where the person was.
    function redirectTarget(form, shop) {
        var field = form
            ? (form.querySelector('input[name="redirect_to"]') || form.querySelector('input[name="redirect"]'))
            : null;
        if (field && field.value) return field.value;
        return shop ? window.location.href : '';
    }

    function remembered(form) {
        var box = form
            ? (form.querySelector('#rememberme') || form.querySelector('input[name="rememberme"]'))
            : null;
        return !!(box && box.checked);
    }

    function busy(button, isBusy) {
        button.disabled = isBusy;
        button.textContent = isBusy ? config.i18n.working : config.i18n.button;
    }

    function signIn(button, message, form, shop) {
        say(message, '');
        busy(button, true);

        post(config.begin, {}).then(function (ceremony) {
            var options = ceremony.options || {};

            return window.navigator.credentials.get({
                publicKey: {
                    challenge: fromBase64Url(options.challenge),
                    rpId: options.rpId,
                    timeout: options.timeout,
                    userVerification: options.userVerification,
                    allowCredentials: []
                }
            }).then(function (assertion) {
                if (!assertion) throw new Error('no assertion');

                var body = {
                    token: ceremony.token,
                    remember: remembered(form),
                    redirect_to: redirectTarget(form, shop),
                    credential: {
                        id: assertion.id,
                        rawId: toBase64Url(assertion.rawId),
                        type: assertion.type,
                        response: {
                            clientDataJSON: toBase64Url(assertion.response.clientDataJSON),
                            authenticatorData: toBase64Url(assertion.response.authenticatorData),
                            signature: toBase64Url(assertion.response.signature),
                            userHandle: assertion.response.userHandle
                                ? toBase64Url(assertion.response.userHandle)
                                : ''
                        }
                    }
                };
                // Chooses the wording of a refusal and the shop's notices, nothing else.
                if (shop) body.context = 'shop';

                return post(config.complete, body);
            }).catch(function (error) {
                // A dismissed prompt raises NotAllowedError and needs no sentence: the
                // person who closed the dialog knows they closed it.
                if (error && 'NotAllowedError' === error.name) throw null;
                throw error;
            });
        }).then(function (result) {
            window.location.assign(result && result.redirect ? result.redirect : config.admin);
        }).catch(function (error) {
            busy(button, false);
            if (null === error) return;
            if (error && error.html) {
                if (message) message.innerHTML = error.html;
                return;
            }
            say(message, failureText(error));
        });
    }
})();
