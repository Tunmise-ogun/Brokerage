(function () {
    'use strict';

    function createSubmissionId() {
        if (!window.crypto || !window.crypto.getRandomValues) return '';
        var bytes = new Uint8Array(16);
        try {
            window.crypto.getRandomValues(bytes);
        } catch (error) {
            return '';
        }
        var id = '';
        for (var i = 0; i < bytes.length; i++) {
            id += bytes[i].toString(16).padStart(2, '0');
        }
        return id;
    }

    var pageLoadedAt = Date.now();

    /**
     * Pages can be served from a cache long after they were rendered, so the
     * embedded token may already be expired. Refresh it when the page has been
     * open a while, when the embedded timestamp looks old, or after a 403.
     */
    function tokenLooksStale(form, config) {
        var field = form.elements.namedItem('sk_ts');
        var maxAge = (config.tokenMaxAge || 1200) * 1000;
        if (!field || !field.value) return true;
        if (Date.now() - pageLoadedAt > maxAge) return true;
        return Date.now() - parseInt(field.value, 10) * 1000 > maxAge;
    }

    function refreshToken(form, config) {
        if (!config.tokenEndpoint) return Promise.resolve();
        return window.fetch(config.tokenEndpoint, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (response) { return response.ok ? response.json() : null; })
            .then(function (token) {
                if (!token || !token.sk_ts || !token.sk_sig) return;
                var ts = form.elements.namedItem('sk_ts');
                var sig = form.elements.namedItem('sk_sig');
                if (ts) ts.value = token.sk_ts;
                if (sig) sig.value = token.sk_sig;
                pageLoadedAt = Date.now();
            })
            .catch(function () {});
    }

    function send(form, config) {
        var data = {};
        new FormData(form).forEach(function (value, key) {
            data[key] = value;
        });
        return window.fetch(config.endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(data)
        }).then(function (response) {
            return response.text().then(function (text) {
                var body = {};
                try { body = JSON.parse(text); } catch (error) {}
                return { ok: response.ok, status: response.status, body: body };
            });
        });
    }

    function handleSubmit(event) {
        var form = event.target;
        if (!form || !form.matches('[data-bos-property-inquiry], [data-skelstem-form]')) return;
        event.preventDefault();
        if (form.dataset.skelstemSubmitting === '1') return;

        var config = window.SkelstemLeadForm || {};
        if (!config.endpoint || typeof window.fetch !== 'function') return;

        var status = form.querySelector('[data-bos-property-status], [data-skelstem-status]');
        var button = form.querySelector('button[type="submit"], input[type="submit"]');
        var submissionField = form.elements.namedItem('submission_id');
        if (submissionField && !submissionField.value) submissionField.value = createSubmissionId();

        form.dataset.skelstemSubmitting = '1';
        if (button) button.disabled = true;
        if (status) status.textContent = 'Sending…';

        var ready = tokenLooksStale(form, config) ? refreshToken(form, config) : Promise.resolve();
        ready
            .then(function () { return send(form, config); })
            .then(function (result) {
                if (result.status !== 403 || !result.body || result.body.code !== 'skelstem_invalid_token') return result;
                // One automatic retry with a fresh token; the submission_id keeps it idempotent.
                return refreshToken(form, config).then(function () { return send(form, config); });
            })
            .then(function (result) {
                if (result.ok) {
                    if (status) status.textContent = 'Thanks! Our team will be in touch shortly.';
                    form.reset();
                    // Hidden inputs survive reset(); clear the idempotency key so a
                    // second, different enquiry from this page is not dropped as a duplicate.
                    if (submissionField) submissionField.value = '';
                    return;
                }
                if (status) status.textContent = (result.body && result.body.message) || 'We could not send that enquiry. Please try again.';
            })
            .catch(function () {
                if (status) status.textContent = 'Network error. Please try again.';
            })
            .finally(function () {
                delete form.dataset.skelstemSubmitting;
                if (button) button.disabled = false;
            });
    }

    document.addEventListener('submit', handleSubmit, true);
}());
