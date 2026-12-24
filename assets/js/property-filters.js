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

    // A price range only means something once the visitor picks buy, rent or lease:
    // sale prices and rents are different kinds of number. The server applies the
    // same rule, so this is a hint, not the only guard.
    var guarded = document.querySelectorAll('[data-bos-price-guard]');
    Array.prototype.forEach.call(guarded, function (form) {
        var purpose = form.querySelector('[name="bos_property_purpose"]');
        var prices = form.querySelectorAll('[name="bos_property_min_price"], [name="bos_property_max_price"]');
        var period = form.querySelector('[name="bos_property_price_period"]');
        if (!purpose) return;
        function sync() {
            var none = !purpose.value;
            Array.prototype.forEach.call(prices, function (input) {
                if (input.getAttribute('data-placeholder') === null) input.setAttribute('data-placeholder', input.placeholder || '');
                input.disabled = none;
                input.placeholder = none ? 'Choose buy or rent first' : input.getAttribute('data-placeholder');
            });
            if (period) period.disabled = purpose.value === 'sale';
        }
        purpose.addEventListener('change', sync);
        sync();
    });
}());
