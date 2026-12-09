/**
 * The public unsubscribe form (src/Notifications/NotificationUnsubscribePage.php): asks the
 * site to mail a removal code to the address entered, then sends the code back to confirm.
 *
 * Printed by hand as the last element of the page's body, so the form is in place when it
 * runs; the page holds no inline script and works under a strict Content Security Policy.
 * Its settings are data attributes of the page's <main> element, escaped by the page for that
 * context: the two route addresses and the translated texts, since the translation build
 * extracts no strings from this directory.
 *
 * Both requests carry the site's cookies: a visitor who passed a challenge is known only by
 * its cookie. The next step and the success message follow only an answer that is a JSON
 * object, so a challenge page or any other HTML answer is shown as the generic error.
 *
 * Standalone, with no build step beyond minification: a public page loads no bundle.
 */
(function () {
	const main = document.querySelector('main[data-request-url]');
	if (!main) return;
	const config = {
		requestUrl: main.getAttribute('data-request-url') || '',
		verifyUrl: main.getAttribute('data-verify-url') || '',
		error: main.getAttribute('data-error') || '',
		codeError: main.getAttribute('data-code-error') || '',
		codeIntro: main.getAttribute('data-code-intro') || '',
		success: main.getAttribute('data-success') || ''
	};
	let address = '';
	let pending = false;
	const error = document.getElementById('error');
	const emailForm = document.getElementById('email-form');
	const codeForm = document.getElementById('code-form');
	if (!error || !emailForm || !codeForm || !config.requestUrl || !config.verifyUrl) return;
	const emailButton = emailForm.querySelector('button[type="submit"]');
	const codeButton = codeForm.querySelector('button[type="submit"]');
	const digits = Array.from(codeForm.querySelectorAll('.code-digit'));
	function step(name) {
		document.getElementById('email-step').hidden = name !== 'email';
		document.getElementById('code-step').hidden = name !== 'code';
		document.getElementById('success-step').hidden = name !== 'success';
		error.textContent = '';
	}
	// The address goes in through a function: a replacement string would read `$&`, `$'` and
	// the like in the address as patterns.
	function withAddress(text) {
		return text.replace('%s', function () { return address; });
	}
	async function post(url, body) {
		let response;
		try {
			response = await fetch(url, {
				method: 'POST', credentials: 'same-origin',
				headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)
			});
		} catch (e) {
			throw new Error(config.error);
		}
		const data = await response.json().catch(function () { return null; });
		const isObject = data !== null && typeof data === 'object' && !Array.isArray(data);
		if (!response.ok || !isObject) {
			throw new Error(isObject && typeof data.message === 'string' && data.message ? data.message : config.error);
		}
		return data;
	}
	function clearCode() {
		digits.forEach(function (input) { input.value = ''; });
	}
	function fillCode(start, entered) {
		const values = entered.slice(0, digits.length - start).split('');
		values.forEach(function (digit, offset) { digits[start + offset].value = digit; });
		digits[Math.min(start + values.length, digits.length - 1)].focus();
	}
	async function requestCode(button) {
		error.textContent = '';
		pending = true; button.disabled = true;
		try {
			await post(config.requestUrl, {email: address});
			document.getElementById('code-intro').textContent = withAddress(config.codeIntro);
			clearCode(); step('code'); digits[0].focus();
		} catch (e) { error.textContent = e.message || config.error; }
		finally { pending = false; button.disabled = false; }
	}
	emailForm.addEventListener('submit', function (event) {
		event.preventDefault(); if (pending) return;
		address = document.getElementById('email').value.trim(); requestCode(emailButton);
	});
	document.getElementById('resend').addEventListener('click', function () {
		if (!pending) requestCode(this);
	});
	document.getElementById('back').addEventListener('click', function () {
		if (pending) return;
		clearCode(); step('email'); document.getElementById('email').focus();
	});
	digits.forEach(function (input, index) {
		input.addEventListener('focus', function () { input.select(); });
		input.addEventListener('input', function (event) {
			// One typed digit replaces the box's content, so retyping never spreads two digits.
			if ('insertText' === event.inputType && /^\d$/.test(event.data || '')) {
				input.value = event.data;
				if (index < digits.length - 1) digits[index + 1].focus();
				return;
			}
			const entered = input.value.replace(/\D/g, '');
			if (entered.length > 1) {
				// An autofilled or dictated code arrives whole in one field.
				const start = entered.length >= digits.length ? 0 : index;
				if (start === 0) clearCode();
				fillCode(start, entered);
				return;
			}
			input.value = entered;
			if (entered && index < digits.length - 1) digits[index + 1].focus();
		});
		input.addEventListener('keydown', function (event) {
			if (event.key === 'Backspace' && !input.value && index > 0) {
				event.preventDefault(); digits[index - 1].value = ''; digits[index - 1].focus();
			}
			if (event.key === 'ArrowLeft' && index > 0) { event.preventDefault(); digits[index - 1].focus(); }
			if (event.key === 'ArrowRight' && index < digits.length - 1) { event.preventDefault(); digits[index + 1].focus(); }
		});
		input.addEventListener('paste', function (event) {
			const pasted = (event.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, 6);
			if (!pasted) return;
			event.preventDefault(); clearCode(); fillCode(0, pasted);
		});
	});
	codeForm.addEventListener('submit', async function (event) {
		event.preventDefault(); if (pending) return;
		const code = digits.map(function (input) { return input.value; }).join('');
		if (!/^\d{6}$/.test(code)) { error.textContent = config.codeError; return; }
		pending = true; codeButton.disabled = true; error.textContent = '';
		try {
			await post(config.verifyUrl, {email: address, code: code});
			document.getElementById('success-text').textContent = withAddress(config.success);
			step('success');
		} catch (e) { error.textContent = e.message || config.error; }
		finally { pending = false; codeButton.disabled = false; }
	});
}());
