(function () {
  'use strict';

  document.querySelectorAll('.bos-property-detail').forEach(function (detail) {
    var gallery = detail.querySelector('.bos-property-gallery');
    var dialog = detail.querySelector('[data-bos-gallery-dialog]');
    if (!gallery || !dialog) return;

    var triggers = Array.prototype.slice.call(gallery.querySelectorAll('[data-bos-gallery-open]'));
    var image = dialog.querySelector('[data-gallery-image]');
    var caption = dialog.querySelector('[data-gallery-caption]');
    var count = dialog.querySelector('[data-gallery-count]');
    var active = 0;

    function show(index) {
      active = (index + triggers.length) % triggers.length;
      var trigger = triggers[active];
      image.src = trigger.getAttribute('data-gallery-full');
      image.alt = trigger.getAttribute('data-gallery-alt') || '';
      caption.textContent = trigger.getAttribute('data-gallery-caption') || '';
      count.textContent = 'Photo ' + (active + 1) + ' of ' + triggers.length;
      dialog.querySelector('[data-gallery-previous]').hidden = triggers.length < 2;
      dialog.querySelector('[data-gallery-next]').hidden = triggers.length < 2;
    }

    triggers.forEach(function (trigger) {
      trigger.addEventListener('click', function () {
        show(parseInt(trigger.getAttribute('data-gallery-index'), 10) || 0);
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
      });
    });

    dialog.querySelector('[data-gallery-close]').addEventListener('click', function () {
      if (typeof dialog.close === 'function') dialog.close();
      else dialog.removeAttribute('open');
    });
    dialog.querySelector('[data-gallery-previous]').addEventListener('click', function () { show(active - 1); });
    dialog.querySelector('[data-gallery-next]').addEventListener('click', function () { show(active + 1); });
    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
      }
    });
    dialog.addEventListener('keydown', function (event) {
      if (triggers.length < 2) return;
      if (event.key === 'ArrowRight') { event.preventDefault(); show(active + 1); }
      if (event.key === 'ArrowLeft') { event.preventDefault(); show(active - 1); }
    });
  });
}());
