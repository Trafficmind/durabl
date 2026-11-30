/**
 * CSP learning mode's collector. While learning mode runs, the page carries a
 * Content-Security-Policy-Report-Only header with the policy's source directives and no
 * report address; this script reads the violations that header raises in the page and
 * posts the sources they name to the site's own report route.
 *
 * Printed first in the page's head, without async or defer, so it listens before the
 * page's own resources load. The report address comes from its own tag's data-endpoint
 * attribute: an inline script would be reported by the very policy it collects for.
 *
 * The packet carries no URL and no text a firewall rule reads as an anomaly:
 * { "p": "<hex>", "i": [ [ d, k, v, n ] ] }. p is the page path in lowercase hexadecimal;
 * d indexes DIRECTIVES, k indexes KINDS, v is the host in lowercase hexadecimal for a
 * host kind or an index into KEYWORDS or SCHEMES, and n is the port (0 for none). The
 * four lists are the server's (Hardening\CspLearningReport), in the same order, which a
 * PHP test pins; DIRECTIVES[RESERVED_DIRECTIVE] (default-src) is never sent. Extension,
 * about: and every other source a page cannot list is dropped here, and the server
 * checks everything again.
 *
 * Standalone, with no build step: a public page loads no bundle.
 */
(function () {
	var script = document.currentScript
		|| document.querySelector('script[data-endpoint][src*="csp-learning"]');
	var endpoint = script && script.getAttribute('data-endpoint');
	if (!endpoint || !window.addEventListener || !window.JSON) return;

	var MAX_ITEMS = 50;
	var MAX_PACKETS = 3;
	var MAX_BYTES = 8000;
	var SEND_DELAY = 2000;
	var MAX_PAGE = 191;
	var MAX_HOST = 253;
	var MAX_STORED = 500;
	var STORE_KEY = 'durabl-csp-learning';

	var DIRECTIVES = [
		'default-src', 'script-src', 'script-src-elem', 'script-src-attr',
		'style-src', 'style-src-elem', 'style-src-attr', 'img-src', 'font-src',
		'connect-src', 'media-src', 'object-src', 'manifest-src', 'frame-src',
		'child-src', 'worker-src', 'base-uri', 'form-action'
	];
	// default-src: its index stays reserved so the others keep their meaning, and the
	// server refuses it, since learning mode never allows a source into default-src.
	var RESERVED_DIRECTIVE = 0;
	var KINDS = ['https', 'http', 'wss', 'ws', 'keyword', 'scheme'];
	var KEYWORDS = ['unsafe-inline', 'unsafe-eval', 'wasm-unsafe-eval'];
	var SCHEMES = ['data', 'blob', 'filesystem', 'mediastream'];

	/** The keyword each name a report uses stands for. */
	var REPORTED = { 'inline': 'unsafe-inline', 'eval': 'unsafe-eval', 'wasm-eval': 'wasm-unsafe-eval' };
	var SCHEME = new RegExp('^(' + SCHEMES.join('|') + ')(:|$)', 'i');
	var HOSTS = /^(https?|wss?):$/;

	var page = window.location.pathname;
	if (typeof page !== 'string' || page.charAt(0) !== '/' || page.length > MAX_PAGE) return;

	var pageHex = hex(page);
	if (pageHex === null) return;

	var queued = [];
	var seen = {};
	var packets = 0;
	var stored = read();

	for (var i = 0; i < stored.length; i++) {
		seen[stored[i]] = true;
	}

	/** Printable ASCII in lowercase hexadecimal, or null for any other text. */
	function hex(text) {
		var out = '';
		for (var n = 0; n < text.length; n++) {
			var code = text.charCodeAt(n);
			if (code < 0x21 || code > 0x7e) return null;
			out += code.toString(16);
		}
		return out;
	}

	/**
	 * The item a violation names, [ d, k, v, n ], or null for one the policy cannot list.
	 */
	function item(directive, blocked) {
		var d = DIRECTIVES.indexOf(directive);
		if (d === -1 || d === RESERVED_DIRECTIVE) return null;
		if (typeof blocked !== 'string' || blocked === '') return null;

		if (Object.prototype.hasOwnProperty.call(REPORTED, blocked)) {
			return [d, KINDS.indexOf('keyword'), KEYWORDS.indexOf(REPORTED[blocked]), 0];
		}

		var scheme = SCHEME.exec(blocked);
		if (scheme) {
			return [d, KINDS.indexOf('scheme'), SCHEMES.indexOf(scheme[1].toLowerCase()), 0];
		}

		var url;
		try {
			url = new URL(blocked);
		} catch (e) {
			return null;
		}
		if (!HOSTS.test(url.protocol) || url.hostname === '' || url.hostname.length > MAX_HOST) return null;

		var host = hex(url.hostname.toLowerCase());
		if (host === null) return null;

		return [d, KINDS.indexOf(url.protocol.slice(0, -1)), host, url.port ? parseInt(url.port, 10) : 0];
	}

	/** The directive a violation is reported under. */
	function directiveOf(event) {
		if (event.effectiveDirective) return event.effectiveDirective;

		return String(event.violatedDirective || '').split(' ')[0];
	}

	/** The keys already sent from this page in this browser session. */
	function read() {
		try {
			var value = JSON.parse(window.sessionStorage.getItem(STORE_KEY) || '[]');
			return Array.isArray(value) ? value : [];
		} catch (e) {
			return [];
		}
	}

	function remember(keys) {
		try {
			var all = read().concat(keys);
			window.sessionStorage.setItem(STORE_KEY, JSON.stringify(all.slice(-MAX_STORED)));
		} catch (e) {
			// Storage refused (private mode, quota): the in-memory record still holds.
		}
	}

	function post(json) {
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(endpoint, new Blob([json], { type: 'application/json' }))) {
				return;
			}
		} catch (e) {
			// A browser refusing the body type: the fallback below sends it.
		}

		if (typeof fetch === 'function') {
			fetch(endpoint, {
				method: 'POST',
				body: json,
				keepalive: true,
				headers: { 'Content-Type': 'application/json' }
			}).catch(function () {});
		}
	}

	/**
	 * Send what is new since the last packet, while this view has packets left: at most
	 * MAX_ITEMS items in at most MAX_BYTES bytes; the rest waits for the next packet.
	 */
	function flush() {
		if (queued.length === 0 || packets >= MAX_PACKETS) return;

		// The packet is ASCII only, so its length is its size in bytes.
		var size = JSON.stringify({ p: pageHex, i: [] }).length;
		var count = 0;
		while (count < queued.length && count < MAX_ITEMS) {
			var grown = size + JSON.stringify(queued[count]).length + (count > 0 ? 1 : 0);
			if (grown > MAX_BYTES) break;
			size = grown;
			count++;
		}

		var batch = queued.splice(0, count);
		var keys = [];
		for (var j = 0; j < batch.length; j++) {
			keys.push(page + ' ' + batch[j].join(' '));
		}

		packets++;
		remember(keys);
		post(JSON.stringify({ p: pageHex, i: batch }));
	}

	document.addEventListener('securitypolicyviolation', function (event) {
		if (event.disposition !== 'report') return;

		var entry = item(directiveOf(event), event.blockedURI);
		if (!entry) return;

		var key = page + ' ' + entry.join(' ');
		if (seen[key]) return;

		seen[key] = true;
		queued.push(entry);
	});

	function later() {
		window.setTimeout(flush, SEND_DELAY);
	}

	if (document.readyState === 'complete') {
		later();
	} else {
		window.addEventListener('load', later);
	}

	window.addEventListener('pagehide', flush);
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') flush();
	});
})();
