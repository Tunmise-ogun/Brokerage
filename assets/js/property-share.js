(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var openButton = event.target.closest('[data-bos-share-open]');
        if (openButton) {
            var dialog = document.getElementById(openButton.getAttribute('aria-controls'));
            if (!dialog) return;
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else dialog.setAttribute('open', '');
            return;
        }

        var closeButton = event.target.closest('[data-bos-share-close]');
        if (closeButton) {
            var closeDialog = closeButton.closest('[data-bos-share-dialog]');
            if (closeDialog && typeof closeDialog.close === 'function') closeDialog.close();
            else if (closeDialog) closeDialog.removeAttribute('open');
            return;
        }

        var copyButton = event.target.closest('[data-bos-share-copy]');
        if (!copyButton) return;

        var shareDialog = copyButton.closest('[data-bos-share-dialog]');
        var status = shareDialog && shareDialog.querySelector('[data-bos-share-status]');
        var url = copyButton.getAttribute('data-share-url') || window.location.href;
        function announce(message) { if (status) status.textContent = message; }
        function legacyCopy() {
            var field = document.createElement('textarea');
            field.value = url;
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();
            var copied = false;
            try { copied = document.execCommand('copy'); } catch (error) {}
            field.remove();
            announce(copied ? 'Property link copied.' : 'Copy the link from your browser address bar.');
        }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(url).then(function () {
                announce('Property link copied.');
            }).catch(legacyCopy);
        } else {
            legacyCopy();
        }
    });
}());
