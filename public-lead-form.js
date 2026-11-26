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

        var data = {};
        new FormData(form).forEach(function (value, key) {
            data[key] = value;
        });

        form.dataset.skelstemSubmitting = '1';
        if (button) button.disabled = true;
        if (status) status.textContent = 'Sending…';

        window.fetch(config.endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(data)
        })
            .then(function (response) {
                return response.text().then(function (text) {
                    var body = {};
                    try { body = JSON.parse(text); } catch (error) {}
                    return { ok: response.ok, status: response.status, body: body };
                });
            })
            .then(function (result) {
                if (result.ok) {
                    if (status) status.textContent = 'Thanks! Our team will be in touch shortly.';
                    form.reset();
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
