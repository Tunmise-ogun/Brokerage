(function () {
    'use strict';

    // On narrow screens, tuck the advanced catalogue filters behind a "More filters"
    // button so visitors reach the listings without scrolling past the whole form.
    // Without JavaScript every filter stays visible.
    var forms = document.querySelectorAll('[data-bos-filters]');
    Array.prototype.forEach.call(forms, function (form) {
        var toggle = form.querySelector('[data-bos-filters-toggle]');
        if (!toggle) return;
        var active = form.hasAttribute('data-bos-filters-active');

        form.setAttribute('data-bos-filters-collapsible', '');
        toggle.hidden = false;

        function setExpanded(expanded) {
            form.classList.toggle('is-expanded', expanded);
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            toggle.textContent = expanded ? 'Fewer filters' : (active ? 'More filters (in use)' : 'More filters');
        }

        setExpanded(active);
        toggle.addEventListener('click', function () {
            setExpanded(!form.classList.contains('is-expanded'));
        });
    });
}());
