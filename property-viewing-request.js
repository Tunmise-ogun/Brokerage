(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var link = event.target.closest('[data-bos-viewing-request]');
        if (!link) return;

        var target = document.querySelector(link.getAttribute('href'));
        var message = target && target.querySelector('textarea[name="message"]');
        if (!message || message.value.trim()) return;

        message.value = link.getAttribute('data-viewing-message') || '';
        message.dispatchEvent(new Event('input', { bubbles: true }));
    });
}());
