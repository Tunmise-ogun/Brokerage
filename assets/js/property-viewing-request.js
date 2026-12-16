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

    // Hide the phone action bar while the enquiry form itself is on screen,
    // so it never covers the fields or the Send button.
    var bar = document.querySelector('[data-bos-mobile-actions]');
    var form = document.getElementById('property-enquiry');
    if (bar && form && 'IntersectionObserver' in window) {
        new IntersectionObserver(function (entries) {
            bar.classList.toggle('is-hidden', entries[0].isIntersecting);
        }, { threshold: 0.15 }).observe(form);
    }
}());
