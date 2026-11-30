/**
 * Two-factor authentication on WooCommerce's login forms, inside the form itself.
 *
 * Standalone ES5 like passkey-login.js: the shop's pages load no React bundle. A shop
 * login form is any form carrying WooCommerce's `woocommerce-login-nonce` field with
 * `username` and `password` — My Account, the checkout login reminder, a theme's header or
 * off-canvas popup, a page builder's widget — and one listener on the document, in the
 * capture phase, sees the submit of every one of them, including forms added after load.
 *
 * On submit the form is held and its fields are posted to the sign-in pre-check, which runs
 * the server's whole sign-in chain without signing anyone in. The answer decides:
 * - `login`: the form is submitted as it is, carrying the pre-check's proof when it has one
 *   (a checked code, a passed reCAPTCHA check), so WooCommerce signs the account in itself;
 * - `two_factor`: a code field replaces the form's own fields, inside the same form; its
 *   submit runs the pre-check again with the code, and a wrong code is shown beside it;
 * - `enroll`: the browser leaves for the enrolment steps;
 * - a refusal: shown in WooCommerce's notice markup at the top of the form.
 * Any other answer — the route missing, REST blocked by another plugin, the per-IP throttle's
 * bare 429 — leaves the form to its own submit, where the server's gates decide; on the code
 * step the throttle's 429 is shown beside the field instead, since that submit cannot carry
 * the code.
 *
 * The submit event is stopped at the document, so no handler on the form submits it behind
 * the pre-check's back — recaptcha-login.js's included. That script is asked for a fresh
 * token before every pre-check instead, through `window.tmRecaptcha.execute(action)`, and
 * the pre-checks of the code step also present the proof of the reCAPTCHA pass the first
 * one earned, so a visitor who passed only by the email link is not refused at the code.
 * Messages from the server are rendered as HTML: they carry the reset-password link the
 * login form's own errors do, and the server reduces them to inline markup before sending.
 *
 * reCAPTCHA on demand: the server's footer enqueue loads Google's script and
 * recaptcha-login.js only on My Account and the checkout reminder. With `config.recaptcha`
 * present (reCAPTCHA renders here), this script loads both itself, once, as soon as a shop
 * login form is known to be on the page: at once when one is in the document at load —
 * the footer enqueue's own timing — else on the first `focusin` or `pointerdown` inside
 * one injected later, which precedes typing the credentials by seconds, and at its submit
 * at the latest. A page without such a form loads nothing. A page the footer enqueue
 * already served (`window.tmRecaptcha` or its script tag present) is not loaded twice.
 * Each pre-check waits for `window.tmRecaptcha.execute` — and for Google's script, when
 * injected here — within the configured `timeoutMs`; without either in time it posts no
 * token and the server decides.
 */
(function () {
    var config = window.tmShopLogin;
    if (!config || !config.precheck || !window.fetch || !window.FormData || typeof window.Promise !== 'function') return;

    var i18n    = config.i18n || {};
    var fields  = config.fields || {};
    var tracked = [];
    var counter = 0;

    var NONCE_FIELD = 'input[name="woocommerce-login-nonce"]';
    var POLL_MS     = 50;
    var REQUEST_TIMEOUT_MS = 15000;
    var recaptcha   = config.recaptcha && config.recaptcha.config && config.recaptcha.config.siteKey
        && config.recaptcha.api && config.recaptcha.script ? config.recaptcha : null;
    var loader      = { requested: false, injectedApi: false, apiSettled: false };

    document.addEventListener('submit', onSubmit, true);

    if (recaptcha) {
        if (pageHasShopLoginForm()) {
            loadRecaptcha();
        } else {
            document.addEventListener('focusin', onInteraction, true);
            document.addEventListener('pointerdown', onInteraction, true);
        }
    }

    // A page restored from the back/forward cache keeps the state of the submit it left on.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        for (var n = 0; n < tracked.length; n++) {
            var state = tracked[n].tmShopLogin;
            state.busy = false;
            closeChallenge(tracked[n], state);
            setBusy(tracked[n], state, false);
        }
    });

    function isShopLoginForm(form) {
        return !!form && form.tagName === 'FORM'
            && !!form.querySelector('input[name="woocommerce-login-nonce"]')
            && !!form.querySelector('[name="username"]')
            && !!form.querySelector('[name="password"]');
    }

    function pageHasShopLoginForm() {
        var nonces = document.querySelectorAll(NONCE_FIELD);
        for (var i = 0; i < nonces.length; i++) {
            if (isShopLoginForm(nonces[i].form)) return true;
        }
        return false;
    }

    // The form an event happened in: a control's own form, else the nearest form ancestor.
    function formAround(node) {
        if (node && node.form && node.form.tagName === 'FORM') return node.form;
        while (node && node.tagName !== 'FORM') node = node.parentNode;
        return node || null;
    }

    function onInteraction(event) {
        if (isShopLoginForm(formAround(event.target))) loadRecaptcha();
    }

    // Loads Google's script and recaptcha-login.js once, unless the footer enqueue did.
    function loadRecaptcha() {
        if (!recaptcha || loader.requested) return;
        loader.requested = true;
        document.removeEventListener('focusin', onInteraction, true);
        document.removeEventListener('pointerdown', onInteraction, true);

        if (window.tmRecaptcha || document.getElementById(recaptcha.script.id)) return;

        window.tmRecaptcha = copy(recaptcha.config);
        if (!document.getElementById(recaptcha.api.id)) {
            loader.injectedApi = true;
            inject(recaptcha.api, function () { loader.apiSettled = true; });
        }
        inject(recaptcha.script, null);
    }

    // A script tag carrying the optimisers' opt-out attributes, so none delays or combines it.
    function inject(asset, settled) {
        var script = document.createElement('script');
        var attributes = recaptcha.attributes || {};
        script.id = asset.id;
        for (var name in attributes) {
            if (Object.prototype.hasOwnProperty.call(attributes, name)) script.setAttribute(name, attributes[name]);
        }
        if (settled) {
            script.addEventListener('load', settled);
            script.addEventListener('error', settled);
        }
        script.src = asset.src;
        (document.head || document.documentElement).appendChild(script);
    }

    // recaptcha-login.js reads its configuration and adds `execute` to it: a copy keeps the
    // localized object unchanged.
    function copy(value) {
        return JSON.parse(JSON.stringify(value));
    }

    function stateOf(form) {
        if (!form.tmShopLogin) {
            form.tmShopLogin = { busy: false, submitter: null, challenge: null, token: '', proof: '' };
            tracked.push(form);
        }
        return form.tmShopLogin;
    }

    function onSubmit(event) {
        var form = event.target;
        if (!isShopLoginForm(form)) return;

        event.preventDefault();
        event.stopImmediatePropagation();

        var state = stateOf(form);
        if (state.busy) return;

        if (!state.challenge) {
            state.submitter = submitterOf(event, form);
            run(form, state, {});
            return;
        }

        var code = state.challenge.code.value.replace(/^\s+|\s+$/g, '');
        if (!code) {
            showError(form, state, escapeHtml(i18n.enterCode));
            state.challenge.code.focus();
            return;
        }
        run(form, state, { code: code });
    }

    // The button that submitted the form, else the one WooCommerce's handler needs posted
    // (`login`), else the form's first: a programmatic submit posts no button at all.
    function submitterOf(event, form) {
        var button = event.submitter;
        if (!button || button.form !== form || !button.name) {
            button = form.querySelector('[type="submit"][name="login"]')
                || form.querySelector('button[name], input[type="submit"][name]');
        }
        return button && button.name ? { name: button.name, value: button.value } : null;
    }

    function run(form, state, extra) {
        setBusy(form, state, true);
        clearNotices(form);
        if (state.challenge) {
            say(state.challenge.error, '');
            if (!extra.resend) say(state.challenge.status, '');
        }

        recaptchaToken().then(function (token) {
            state.token = token;
            // Dynamically injected forms may never have been bound by recaptcha-login.js.
            // Carry the email link before the pre-check consumes its one-use token.
            var current = window.tmRecaptcha;
            var link = current && current.link || recaptcha && recaptcha.config.link;
            if (link && link.field && link.token && link.action === config.recaptchaAction) {
                var linkField = hidden(form, link.field);
                linkField.value = link.token;
            }
            var data = new window.FormData(form);
            // The code step's pre-checks present the proof of the reCAPTCHA pass the first
            // one earned; a fresh token rides along for the server to fall back on.
            if (fields.proof) {
                data['delete'](fields.proof);
                if (state.proof) data.set(fields.proof, state.proof);
            }
            // The pre-check must not trigger WC_Form_Handler::process_login().
            data['delete']('login');
            data['delete']('woocommerce-login-nonce');
            data['delete']('_wpnonce');
            if (config.action) data.set('action', config.action);
            if (token && fields.recaptcha) data.set(fields.recaptcha, token);
            if (extra.code) data.set('code', extra.code);
            if (extra.resend) data.set('resend', '1');
            return post(data);
        }).then(function (reply) {
            answer(form, state, reply);
        }, function () {
            setBusy(form, state, false);
            showError(form, state, escapeHtml(i18n.unreachable));
        });
    }

    // A fresh reCAPTCHA token for this pre-check, or '' — never a rejection. Waits for
    // recaptcha-login.js (and Google's script, when injected here) within the timeout.
    function recaptchaToken() {
        loadRecaptcha();
        if (!window.tmRecaptcha) return window.Promise.resolve('');

        return new window.Promise(function (resolve) {
            var finished = false;
            var timer = window.setTimeout(function () { finish(''); }, timeoutMs());

            function finish(token) {
                if (finished) return;
                finished = true;
                window.clearTimeout(timer);
                resolve(typeof token === 'string' ? token : '');
            }

            (function attempt() {
                if (finished) return;
                if (!recaptchaReady()) {
                    window.setTimeout(attempt, POLL_MS);
                    return;
                }
                try {
                    window.Promise.resolve(window.tmRecaptcha.execute(config.recaptchaAction)).then(finish, function () {
                        finish('');
                    });
                } catch (e) {
                    finish('');
                }
            })();
        });
    }

    function recaptchaReady() {
        var current = window.tmRecaptcha;
        if (!current || typeof current.execute !== 'function') return false;
        return !loader.injectedApi || loader.apiSettled || !!window.grecaptcha;
    }

    function timeoutMs() {
        var current = window.tmRecaptcha;
        var value = current && current.timeoutMs > 0 ? current.timeoutMs
            : recaptcha && recaptcha.config.timeoutMs > 0 ? recaptcha.config.timeoutMs : 0;
        return value > 0 ? value : 5000;
    }

    // Bound fetch and body parsing together; late replies cannot submit or redirect.
    function post(data) {
        return new window.Promise(function (resolve, reject) {
            var finished = false;
            var controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
            var timer = window.setTimeout(function () {
                finish(false, new Error('Shop pre-check timed out'));
                if (controller) controller.abort();
            }, REQUEST_TIMEOUT_MS);

            function finish(ok, value) {
                if (finished) return;
                finished = true;
                window.clearTimeout(timer);
                if (ok) resolve(value);
                else reject(value);
            }

            var options = {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body: data
            };
            if (controller) options.signal = controller.signal;
            window.Promise.resolve().then(function () {
                return window.fetch(config.precheck, options);
            }).then(function (response) {
                return response.json().then(null, function () { return null; }).then(function (body) {
                    return { ok: response.ok, status: response.status, body: body };
                });
            }).then(function (reply) { finish(true, reply); }, function (error) { finish(false, error); });
        });
    }

    function answer(form, state, reply) {
        var body = reply.body && typeof reply.body === 'object' ? reply.body : {};

        if (reply.status === 404 && body.code === 'durabl_shop_precheck_unavailable') {
            release(form, state, '');
            return;
        }

        if (reply.ok && body.result === 'login') {
            release(form, state, typeof body.proof === 'string' ? body.proof : '');
            return;
        }
        if (reply.ok && body.result === 'enroll' && typeof body.url === 'string' && body.url) {
            window.location.assign(body.url);
            return;
        }

        setBusy(form, state, false);

        if (reply.ok && body.result === 'two_factor') {
            if (typeof body.proof === 'string' && body.proof) state.proof = body.proof;
            openChallenge(form, state, body);
            return;
        }
        // A refusal of this site's own: the sentence the login form would have printed.
        // This includes an account's own 429s (too many wrong codes, a resend too soon).
        if (!reply.ok && typeof body.message === 'string' && body.data && body.data.kind) {
            resetTurnstile(form);
            showError(form, state, body.message);
            return;
        }
        // The per-IP throttle answers 429 with no `data.kind`. Everyone behind one address
        // (a CDN, a carrier NAT) shares its bucket, so it must not stop the form: the native
        // submit leaves the decision to the server's own gates (login limiter, reCAPTCHA,
        // second factor). The code step is the exception: its submit cannot carry the code,
        // so the throttle sentence is shown beside the field instead.
        if (reply.status === 429 && state.challenge) {
            showError(form, state, escapeHtml(i18n.rateLimited));
            return;
        }

        release(form, state, '');
    }

    // Turnstile guarding wp-login.php spends its token in a refused pre-check, and the page
    // is not reloaded as after WooCommerce's own refusal; a reset fetches a fresh token without
    // asking the visitor. hCaptcha's check never runs in the pre-check, and its reset would.
    function resetTurnstile(form) {
        var turnstile = window.turnstile;
        if (!turnstile || typeof turnstile.reset !== 'function') return;
        var widgets = form.querySelectorAll('.cf-turnstile');
        for (var i = 0; i < widgets.length; i++) {
            try {
                turnstile.reset(widgets[i]);
            } catch (error) {
                // A container the widget never rendered into.
            }
        }
    }

    // Submits the form natively: WooCommerce's handler signs the account in. The proof
    // stands in for the spent reCAPTCHA token and the checked code; without one, the token
    // this run minted goes in the token field for the server to verify.
    function release(form, state, proof) {
        state.busy = true;
        if (proof) {
            hidden(form, fields.proof).value = proof;
        }
        if (fields.recaptcha) {
            var tokenField = form.querySelector('input[name="' + fields.recaptcha + '"]');
            if (!proof && state.token) tokenField = tokenField || hidden(form, fields.recaptcha);
            if (tokenField) tokenField.value = proof ? '' : state.token;
        }
        if (state.submitter) {
            if (!form.tmShopLoginSubmitter) form.tmShopLoginSubmitter = hidden(form, state.submitter.name, true);
            form.tmShopLoginSubmitter.name = state.submitter.name;
            form.tmShopLoginSubmitter.value = state.submitter.value;
        }
        // HTMLFormElement.prototype.submit, never form.submit: a control named "submit"
        // shadows the method. A native submit fires no submit event, so this listener
        // does not see it again.
        HTMLFormElement.prototype.submit.call(form);
    }

    function hidden(form, name, fresh) {
        var input = fresh ? null : form.querySelector('input[type="hidden"][name="' + name + '"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            form.appendChild(input);
        }
        return input;
    }

    function openChallenge(form, state, body) {
        var challenge = state.challenge || buildChallenge(form, state);
        var email = body.method === 'email';

        challenge.intro.textContent = email ? i18n.introEmail : i18n.introApp;
        challenge.resend.hidden = !email;
        challenge.remember.hidden = !body.remember;
        challenge.trust.disabled = !body.remember;
        if (!body.remember) challenge.trust.checked = false;

        var info = [];
        var errors = [];
        var notices = Array.isArray(body.notices) ? body.notices : [];
        for (var i = 0; i < notices.length; i++) {
            if (!notices[i] || typeof notices[i].message !== 'string') continue;
            (notices[i].type === 'error' ? errors : info).push(notices[i].message);
        }
        say(challenge.status, info.join('<br>'));
        say(challenge.error, errors.join('<br>'));

        form.className += /(^|\s)tm-shop-login--challenge(\s|$)/.test(form.className) ? '' : ' tm-shop-login--challenge';
        challenge.code.focus();
    }

    function buildChallenge(form, state) {
        var id = 'tm-shop-login-' + (++counter);
        var root = element('div', 'tm-shop-login__challenge');
        root.setAttribute('role', 'group');
        root.setAttribute('aria-labelledby', id + '-title');

        var title = element('p', 'tm-shop-login__title');
        title.id = id + '-title';
        var strong = document.createElement('strong');
        strong.textContent = i18n.title || '';
        title.appendChild(strong);

        var intro = element('p', 'tm-shop-login__intro');
        intro.id = id + '-intro';

        var status = element('p', 'tm-shop-login__status');
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');

        var row = element('p', 'woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide');
        var label = document.createElement('label');
        label.htmlFor = id + '-code';
        label.textContent = i18n.codeLabel || '';
        var code = element('input', 'woocommerce-Input woocommerce-Input--text input-text');
        code.type = 'text';
        code.id = id + '-code';
        code.setAttribute('autocomplete', 'one-time-code');
        code.setAttribute('autocapitalize', 'off');
        code.setAttribute('spellcheck', 'false');
        code.setAttribute('maxlength', '32');
        code.setAttribute('aria-describedby', id + '-intro ' + id + '-error');
        row.appendChild(label);
        row.appendChild(code);

        var error = element('p', 'tm-shop-login__error');
        error.id = id + '-error';
        error.setAttribute('role', 'alert');

        var remember = element('p', 'form-row tm-shop-login__remember');
        var rememberLabel = element('label', 'woocommerce-form__label woocommerce-form__label-for-checkbox');
        var trust = element('input', 'woocommerce-form__input woocommerce-form__input-checkbox');
        trust.type = 'checkbox';
        trust.name = fields.trust || '';
        trust.value = '1';
        var rememberText = document.createElement('span');
        rememberText.textContent = ' ' + (i18n.remember || '');
        rememberLabel.appendChild(trust);
        rememberLabel.appendChild(rememberText);
        remember.appendChild(rememberLabel);

        var actions = element('p', 'form-row tm-shop-login__actions');
        var verify = button('submit', i18n.verify, '');
        var resend = button('button', i18n.resend, 'tm-shop-login__resend');
        var cancel = button('button', i18n.cancel, 'tm-shop-login__cancel');
        actions.appendChild(verify);
        actions.appendChild(resend);
        actions.appendChild(cancel);

        root.appendChild(title);
        root.appendChild(intro);
        root.appendChild(status);
        root.appendChild(row);
        root.appendChild(error);
        root.appendChild(remember);
        root.appendChild(actions);
        form.appendChild(root);

        resend.addEventListener('click', function () {
            if (state.busy) return;
            run(form, state, { resend: true });
        });
        cancel.addEventListener('click', function () {
            if (state.busy) return;
            closeChallenge(form, state);
            var password = form.querySelector('[name="password"]');
            if (password && password.focus) password.focus();
        });

        state.challenge = {
            root: root, intro: intro, status: status, code: code, error: error,
            remember: remember, trust: trust, buttons: [verify, resend, cancel], resend: resend
        };
        return state.challenge;
    }

    function closeChallenge(form, state) {
        if (state.challenge && state.challenge.root.parentNode) {
            state.challenge.root.parentNode.removeChild(state.challenge.root);
        }
        state.challenge = null;
        state.proof = '';
        form.className = form.className.replace(/(^|\s)tm-shop-login--challenge(?=\s|$)/g, '').replace(/^\s+|\s+$/g, '');
        var proof = fields.proof ? form.querySelector('input[name="' + fields.proof + '"]') : null;
        if (proof) proof.value = '';
    }

    function element(tag, className) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        return node;
    }

    function button(type, text, extraClass) {
        var node = element('button', (config.buttonClass || 'woocommerce-button button') + (extraClass ? ' ' + extraClass : ''));
        node.type = type;
        node.textContent = text || '';
        return node;
    }

    function setBusy(form, state, busy) {
        state.busy = busy;
        if (busy) form.setAttribute('aria-busy', 'true');
        else form.removeAttribute('aria-busy');
        var buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
        for (var i = 0; i < buttons.length; i++) buttons[i].disabled = busy;
        if (state.challenge) {
            for (var j = 0; j < state.challenge.buttons.length; j++) state.challenge.buttons[j].disabled = busy;
        }
    }

    function say(node, html) {
        if (node) node.innerHTML = html || '';
    }

    // A refusal goes beside the code field while it is shown, else above the form.
    function showError(form, state, html) {
        if (state.challenge) {
            say(state.challenge.error, html);
            return;
        }
        clearNotices(form);
        var wrapper = element('div', 'woocommerce-notices-wrapper tm-shop-login__notices');
        var list = element('ul', 'woocommerce-error');
        list.setAttribute('role', 'alert');
        var item = document.createElement('li');
        item.innerHTML = html;
        list.appendChild(item);
        wrapper.appendChild(list);
        form.insertBefore(wrapper, form.firstChild);
    }

    function clearNotices(form) {
        var notices = form.querySelectorAll('.tm-shop-login__notices');
        for (var i = 0; i < notices.length; i++) notices[i].parentNode.removeChild(notices[i]);
    }

    function escapeHtml(text) {
        var node = document.createElement('div');
        node.textContent = text || '';
        return node.innerHTML;
    }
})();
