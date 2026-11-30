(function () {
    if (window.self !== window.top) return;
    if (!window.performance) return;
    if (!window.tmRum || !window.tmRum.endpoint) return;

    var endpoint  = window.tmRum.endpoint;
    var requestId = typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID().replace(/-/g, '')
        : Array.from({length: 32}, function () { return Math.floor(Math.random() * 16).toString(16); }).join('');
    var sentLoad   = false;
    var sentVitals = false;

    // CLS session window state (groups shifts within 1s of each other, max 5s window)
    var clsValue = 0;
    var clsSessionValue = 0;
    var clsSessionEntries = [];

    var lcpEntry = null;
    var interactions = new Map();
    var worstInteraction = null;

    var location = window.location.href;
    var referrer = document.referrer || '';

    function send(payload) {
        var json = JSON.stringify(payload);
        var blob = new Blob([json], { type: 'application/json' });
        if (navigator.sendBeacon) {
            var sent = navigator.sendBeacon(endpoint, blob);
            if (sent) return;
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

    function observe(type, callback, options) {
        try {
            if (!PerformanceObserver.supportedEntryTypes || !PerformanceObserver.supportedEntryTypes.includes(type)) return;
            var obs = new PerformanceObserver(function (list) {
                callback(list.getEntries());
            });
            obs.observe(Object.assign({ type: type, buffered: true }, options || {}));
        } catch (e) {}
    }

    // CLS: session window algorithm — group layout shifts within 1s gaps, max 5s window.
    // Uses the maximum session value, not a running total (avoids inflating the score).
    observe('layout-shift', function (entries) {
        for (var i = 0; i < entries.length; i++) {
            var entry = entries[i];
            if (entry.hadRecentInput) continue;
            var last = clsSessionEntries[clsSessionEntries.length - 1];
            var first = clsSessionEntries[0];
            if (clsSessionValue &&
                last && entry.startTime - last.startTime < 1000 &&
                first && entry.startTime - first.startTime < 5000) {
                clsSessionValue += entry.value;
                clsSessionEntries.push(entry);
            } else {
                clsSessionValue = entry.value;
                clsSessionEntries = [entry];
            }
            if (clsSessionValue > clsValue) {
                clsValue = clsSessionValue;
            }
        }
    });

    // LCP: keep the last entry; the browser stops reporting after first user interaction.
    observe('largest-contentful-paint', function (entries) {
        if (entries.length > 0) {
            lcpEntry = entries[entries.length - 1];
        }
    });

    // INP: track per-interaction worst duration; durationThreshold=40 matches the spec.
    observe('event', function (entries) {
        for (var i = 0; i < entries.length; i++) {
            var entry = entries[i];
            if (!entry.interactionId) continue;
            var id = entry.interactionId;
            var duration = entry.duration;
            var prev = interactions.get(id);
            if (!prev || duration > prev.duration) {
                interactions.set(id, {
                    duration: duration,
                    element: entry.target
                });
                if (!worstInteraction || duration > worstInteraction.duration) {
                    worstInteraction = interactions.get(id);
                }
            }
        }
    }, { durationThreshold: 40 });

    function serializeElement(el) {
        if (!el || !el.tagName) return '';
        var s = el.tagName.toLowerCase();
        if (el.id) s += '#' + el.id;
        if (el.className && typeof el.className === 'string') {
            var classes = el.className.trim().split(/\s+/).slice(0, 2);
            if (classes.length > 0 && classes[0] !== '') s += '.' + classes.join('.');
        }
        return s.substring(0, 255);
    }

    function computeInp() {
        if (interactions.size === 0) return null;
        var durations = [];
        interactions.forEach(function (v) { durations.push(v.duration); });
        durations.sort(function (a, b) { return a - b; });
        // max for <50 interactions, p98 for ≥50 (high-traffic approximation)
        if (durations.length < 50) {
            return durations[durations.length - 1];
        }
        return durations[Math.ceil(durations.length * 0.98) - 1];
    }

    function getActivationStart() {
        var nav = (performance.getEntriesByType('navigation') || [])[0];
        return (nav && nav.activationStart) || 0;
    }

    function sendLoadEvent() {
        if (sentLoad) return;
        var entries = performance.getEntriesByType('navigation');
        if (!entries || entries.length === 0) return;
        var nav = entries[0];
        if (!nav.loadEventEnd || nav.loadEventEnd === 0) return;
        sentLoad = true;
        send({
            eventType: 1,
            requestId: requestId,
            location: location,
            referrer: referrer,
            timingsV2: {
                startTime: nav.startTime || 0,
                requestStart: nav.requestStart || 0,
                responseStart: nav.responseStart || 0,
                responseEnd: nav.responseEnd || 0,
                loadEventStart: nav.loadEventStart || 0,
                loadEventEnd: nav.loadEventEnd || 0,
                domInteractive: nav.domInteractive || 0,
                domContentLoadedEventStart: nav.domContentLoadedEventStart || 0,
                domContentLoadedEventEnd: nav.domContentLoadedEventEnd || 0,
                domComplete: nav.domComplete || 0,
                duration: nav.duration || 0,
                transferSize: nav.transferSize || 0,
                encodedBodySize: nav.encodedBodySize || 0,
                decodedBodySize: nav.decodedBodySize || 0
            }
        });
    }

    function sendVitalsEvent() {
        if (sentVitals) return;
        sentVitals = true;

        var payload = {
            eventType: 3,
            requestId: requestId
        };

        if (lcpEntry !== null) {
            var activationStart = getActivationStart();
            payload.lcp = {
                value: Math.max(lcpEntry.startTime - activationStart, 0),
                element: serializeElement(lcpEntry.element)
            };
        }

        payload.cls = { value: clsValue };

        var inpValue = computeInp();
        if (inpValue !== null) {
            payload.inp = {
                value: inpValue,
                element: worstInteraction ? serializeElement(worstInteraction.element) : ''
            };
        }

        send(payload);
    }

    window.addEventListener('load', function () {
        requestAnimationFrame(function () {
            setTimeout(sendLoadEvent, 0);
        });
    });

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            sendLoadEvent();
            sendVitalsEvent();
        }
    });

    window.addEventListener('pagehide', function () {
        sendLoadEvent();
        sendVitalsEvent();
    });
})();
