(() => {
    document.querySelector('[data-estimate-print]')?.addEventListener('click', () => window.print());

    document.querySelectorAll('[data-open-estimate-modal]').forEach((button) => {
        const dialog = document.getElementById(button.dataset.openEstimateModal);
        if (!dialog) return;
        button.setAttribute('aria-haspopup', 'dialog');
        button.addEventListener('click', () => {
            if (dialog.open) return;
            dialog.showModal();
            dialog.querySelector('input:not([type="hidden"]), textarea')?.focus();
        });
        dialog.addEventListener('close', () => button.focus());
        dialog.querySelectorAll('[data-close-estimate-modal]').forEach((close) => {
            close.addEventListener('click', () => dialog.close());
        });
    });

    document.querySelector('[data-open-on-load]')?.click();

    const preview = document.getElementById('estimate-evidence-preview');
    if (!preview) return;

    let opener;
    const image = preview.querySelector('[data-evidence-image]');
    const unavailable = preview.querySelector('[data-evidence-unavailable]');
    document.querySelectorAll('[data-estimate-evidence]').forEach((link) => {
        link.setAttribute('aria-haspopup', 'dialog');
        link.addEventListener('click', (event) => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || typeof preview.showModal !== 'function') return;
            event.preventDefault();
            opener = link;
            preview.querySelector('h2').textContent = link.dataset.fileLabel;
            preview.querySelector('[data-evidence-name]').textContent = link.dataset.fileName;
            preview.querySelector('[data-evidence-download]').href = link.dataset.fileDownload;
            image.alt = link.dataset.fileLabel + ' from the estimate request';
            image.hidden = false;
            unavailable.hidden = true;
            image.src = link.href;
            preview.showModal();
        });
    });
    image.addEventListener('error', () => {
        image.hidden = true;
        unavailable.hidden = false;
    });
    preview.addEventListener('close', () => {
        image.removeAttribute('src');
        opener?.focus({ preventScroll: true });
    });
})();
