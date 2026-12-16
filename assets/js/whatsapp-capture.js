(function () {
    'use strict';

    var cfg = window.BosWhatsApp || {};
    var leadCfg = window.SkelstemLeadForm || {};
    if (!cfg.number) return;

    // Upgrade existing hard-coded links to the agency's own number (page-builder
    // buttons, footers) so those taps are captured too. Their look is unchanged.
    if (cfg.upgradeLinks) {
        var page = cfg.page || {};
        Array.prototype.forEach.call(document.querySelectorAll('a[href*="wa.me/"], a[href*="api.whatsapp.com/send"], a[href*="whatsapp://send"]'), function (a) {
            if (a.hasAttribute('data-bos-whatsapp')) return;
            var digits = (a.getAttribute('href').match(/(?:wa\.me\/|phone=)(\d{8,15})/) || [])[1];
            if (digits !== cfg.number) return; // only the agency's own number; never share links (wa.me/?text=)
            a.setAttribute('data-bos-whatsapp', '');
            a.setAttribute('data-property-id', page.id || 0);
            a.setAttribute('data-property-title', page.title || '');
            a.setAttribute('data-property-url', page.url || '');
        });
    }

    var dialog = document.querySelector('[data-bos-whatsapp-dialog]');
    var form = dialog && dialog.querySelector('[data-bos-whatsapp-form]');
    var activeButton = null;

    function format(template, value) { return String(template || '').replace('%s', value).replace('%d', value); }

    function isPhone() {
        return /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent || '');
    }

    function buildMessage(button, name, ref) {
        var title = button ? button.getAttribute('data-property-title') : '';
        var url = button ? button.getAttribute('data-property-url') : '';
        var lines = [title ? format(cfg.textHello, title) : cfg.textGeneral];
        if (url) lines.push(url);
        if (name) lines.push(format(cfg.textName, name));
        if (ref) lines.push(format(cfg.textRef, ref));
        return lines.join('\n');
    }

    function waUrl(message) {
        return 'https://wa.me/' + cfg.number + '?text=' + encodeURIComponent(message);
    }

    function countTap(propertyId) {
        if (!cfg.tapEndpoint || !navigator.sendBeacon) return;
        var data = new FormData();
        data.append('property_id', propertyId || '0');
        var ts = form && form.elements.namedItem('sk_ts');
        var sig = form && form.elements.namedItem('sk_sig');
        if (ts && sig) { data.append('sk_ts', ts.value); data.append('sk_sig', sig.value); }
        try { navigator.sendBeacon(cfg.tapEndpoint, data); } catch (e) {}
    }

    function openWhatsApp(url, preopened) {
        if (preopened && !preopened.closed) { preopened.location.href = url; return; }
        if (isPhone()) { window.location.href = url; return; }
        var w = window.open(url, '_blank', 'noopener');
        if (!w) window.location.href = url;
    }

    function freshToken() {
        if (!leadCfg.tokenEndpoint) return Promise.resolve();
        return window.fetch(leadCfg.tokenEndpoint, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (t) {
                if (!t) return;
                form.elements.namedItem('sk_ts').value = t.sk_ts;
                form.elements.namedItem('sk_sig').value = t.sk_sig;
            })
            .catch(function () {});
    }

    function randomId() {
        if (!window.crypto || !window.crypto.getRandomValues) return '';
        var b = new Uint8Array(16), s = '';
        window.crypto.getRandomValues(b);
        for (var i = 0; i < b.length; i++) s += b[i].toString(16).padStart(2, '0');
        return s;
    }

    // Tap on any WhatsApp button.
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-bos-whatsapp]');
        if (!button) return;
        var propertyId = button.getAttribute('data-property-id') || '0';
        countTap(propertyId);

        // No dialog (details step off, or unsupported): let the link open WhatsApp directly.
        if (!cfg.ask || !dialog || !form) return;

        event.preventDefault();
        activeButton = button;
        form.reset();
        form.elements.namedItem('property_id').value = propertyId;
        form.elements.namedItem('submission_id').value = randomId();
        var label = dialog.querySelector('[data-bos-whatsapp-property]');
        if (label) label.textContent = button.getAttribute('data-property-title') || '';
        var skip = dialog.querySelector('[data-bos-whatsapp-skip]');
        if (skip) skip.href = waUrl(buildMessage(button, '', 0));
        var status = dialog.querySelector('[data-bos-whatsapp-status]');
        if (status) status.textContent = '';
        if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
        var nameField = form.elements.namedItem('name');
        if (nameField) nameField.focus();
    });

    if (!dialog || !form) return;

    function closeDialog() {
        if (typeof dialog.close === 'function') dialog.close(); else dialog.removeAttribute('open');
    }

    dialog.addEventListener('click', function (event) {
        if (event.target.closest('[data-bos-whatsapp-close]')) { closeDialog(); return; }
        if (event.target.closest('[data-bos-whatsapp-skip]')) { setTimeout(closeDialog, 50); return; }
        if (event.target === dialog) closeDialog(); // click on the backdrop
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        var status = dialog.querySelector('[data-bos-whatsapp-status]');
        var name = (form.elements.namedItem('name').value || '').trim();
        var phone = (form.elements.namedItem('phone').value || '').trim();
        if (!name || !phone) {
            if (status) status.textContent = 'Please enter your name and phone number, or skip this step.';
            return;
        }
        var button = form.querySelector('button[type="submit"]');
        if (button) button.disabled = true;
        if (status) status.textContent = 'Opening WhatsApp…';

        // Desktop: open the tab now, inside the click, so pop-up blockers allow it.
        var preopened = isPhone() ? null : window.open('', '_blank');

        var data = {};
        new FormData(form).forEach(function (value, key) { data[key] = value; });

        freshToken()
            .then(function () {
                data.sk_ts = form.elements.namedItem('sk_ts').value;
                data.sk_sig = form.elements.namedItem('sk_sig').value;
                return window.fetch(leadCfg.endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify(data)
                });
            })
            .then(function (r) { return r.json().catch(function () { return {}; }); })
            .catch(function () { return {}; })
            .then(function (result) {
                // Whatever happened to the lead, never stop the visitor reaching the agency.
                openWhatsApp(waUrl(buildMessage(activeButton, name, result && result.id)), preopened);
                if (button) button.disabled = false;
                closeDialog();
            });
    });
}());
