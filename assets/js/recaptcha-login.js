/**
 * reCAPTCHA v3 on the protected sign-in and registration forms.
 *
 * Standalone like passkey-login.js: the login page loads no React bundle. On submit it
 * asks Google for a fresh token for the form's own action, writes it into the hidden
 * field PHP printed, and submits. Without Google, or without an answer within
 * `timeoutMs`, the form is submitted without a token and the server decides. A token is
 * never fetched on page load: it expires two minutes after it is issued.
 *
 * Forms are bound on load whether or not they are visible, so one a page reveals later
 * (WooCommerce's checkout login reminder) is covered. A configured selector may name a
 * control rather than the form — WooCommerce's own nonce field, which a theme's copy of
 * the login template keeps even where it drops the hooks that print our field — and the
 * control's form is bound; the token field is created on submit where PHP printed none.
 * The programmatic submit leaves the clicked button out of the request, and WooCommerce
 * acts on a form only when that button's name is posted (`login`, `register`), so its
 * name and value travel in a hidden field instead.
 *
 * `window.tmRecaptcha.execute(action)` is the handshake with shop-login.js, which owns the
 * submit of the shop's login forms (it stops their submit event at the document, so the
 * listener bound here never sees one) and needs a fresh token before each of its
 * pre-checks: it answers a promise of the token, `''` when none could be had in time, and
 * never rejects.
 */
(function () {
    var config = window.tmRecaptcha;
    if (!config || !config.siteKey) return;

    var TOKEN_FIELD = 'tm_recaptcha_token';
    var timeoutMs   = config.timeoutMs > 0 ? config.timeoutMs : 5000;
    var bound       = [];

    function bind(form, action) {
        if (!form || form.tagName !== 'FORM' || form.tmRecaptchaBound || !action) return;
        form.tmRecaptchaBound = true;
        bound.push(form);
        carryLinkToken(form, action);
        form.addEventListener('submit', function (event) { onSubmit(event, form, action); });
    }

    // The email link's token, for a sign-in form whose template printed no field for it:
    // without it the visitor the link was sent to is refused again on the same form.
    function carryLinkToken(form, action) {
        var link = config.link;
        if (!link || !link.field || !link.token || link.action !== action) return;
        var input = field(form, link.field);
        input.value = link.token;
    }

    // A form a selector matched directly, or the form a matched control belongs to.
    function formOf(element) {
        if (!element) return null;
        return element.tagName === 'FORM' ? element : element.form || null;
    }

    function field(form, name) {
        var input = form.querySelector('input[name="' + name + '"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            form.appendChild(input);
        }
        return input;
    }

    function submitButtons(form) {
        return form.querySelectorAll('button[type="submit"], input[type="submit"]');
    }

    // The button that submitted the form: the clicked one, else the form's default button,
    // which is what an implicit submission (Enter in a field) uses.
    function submitter(event, form) {
        var button = event.submitter;
        if (button && button.form === form) return button;
        var buttons = submitButtons(form);
        return buttons.length ? buttons[0] : null;
    }

    function carrySubmitter(form, button) {
        if (!button || !button.name) return;
        var input = form.tmRecaptchaSubmitter;
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            form.appendChild(input);
            form.tmRecaptchaSubmitter = input;
        }
        input.name = button.name;
        input.value = button.value;
    }

    function setDisabled(form, disabled) {
        var buttons = submitButtons(form);
        for (var i = 0; i < buttons.length; i++) buttons[i].disabled = disabled;
    }

    // HTMLFormElement.prototype.submit, never form.submit: a control named "submit"
    // (core's own submit button is one) shadows the method.
    function submitNow(form) {
        HTMLFormElement.prototype.submit.call(form);
    }

    function onSubmit(event, form, action) {
        event.preventDefault();
        if (form.tmRecaptchaSubmitting) return;
        form.tmRecaptchaSubmitting = true;
        carrySubmitter(form, submitter(event, form));
        setDisabled(form, true);

        var token = field(form, TOKEN_FIELD);
        token.value = '';

        requestToken(action, function (value) {
            if (value) token.value = value;
            submitNow(form);
        });
    }

    // Asks Google for a token for `action` and calls `done` exactly once: with the token,
    // or with '' when Google is missing, fails, or does not answer within `timeoutMs`.
    function requestToken(action, done) {
        var answered = false;
        function finish(value) {
            if (answered) return;
            answered = true;
            done(value);
        }

        var grecaptcha = window.grecaptcha;
        if (!grecaptcha || typeof grecaptcha.ready !== 'function') {
            finish('');
            return;
        }

        var timer = window.setTimeout(function () { finish(''); }, timeoutMs);

        try {
            grecaptcha.ready(function () {
                var pending;
                try {
                    pending = grecaptcha.execute(config.siteKey, { action: action });
                } catch (e) {
                    window.clearTimeout(timer);
                    finish('');
                    return;
                }
                if (!pending || typeof pending.then !== 'function') {
                    window.clearTimeout(timer);
                    finish('');
                    return;
                }
                pending.then(function (value) {
                    window.clearTimeout(timer);
                    finish(typeof value === 'string' ? value : '');
                }, function () {
                    window.clearTimeout(timer);
                    finish('');
                });
            });
        } catch (e) {
            window.clearTimeout(timer);
            finish('');
        }
    }

    if (typeof window.Promise === 'function') {
        config.execute = function (action) {
            return new window.Promise(function (resolve) {
                requestToken(action, resolve);
            });
        };
    }

    var forms = config.forms || [];
    for (var i = 0; i < forms.length; i++) {
        if (!forms[i] || !forms[i].selector) continue;
        var matched = document.querySelectorAll(forms[i].selector);
        for (var j = 0; j < matched.length; j++) {
            bind(formOf(matched[j]), forms[i].action);
        }
    }

    // A form the selectors missed (a theme renaming the form) still carries the field.
    var fields = document.querySelectorAll('input[name="' + TOKEN_FIELD + '"][data-tm-action]');
    for (var k = 0; k < fields.length; k++) {
        bind(fields[k].form, fields[k].getAttribute('data-tm-action'));
    }

    // A page restored from the back/forward cache keeps the state of the submit it left on.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        for (var n = 0; n < bound.length; n++) {
            bound[n].tmRecaptchaSubmitting = false;
            setDisabled(bound[n], false);
        }
    });
})();
