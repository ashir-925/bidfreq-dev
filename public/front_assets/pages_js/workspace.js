(() => {
    const app = document.getElementById('app');
    const toggle = document.getElementById('navToggle');
    const sidebar = document.getElementById('panel-navigation');
    if (!app || !toggle || !sidebar) return;

    const narrow = window.matchMedia('(max-width: 860px)');
    const open = () => app.classList.contains('is-nav-open');
    const sync = () => {
        const mobile = narrow.matches;
        toggle.setAttribute('aria-expanded', String(mobile ? open() : !app.classList.contains('is-collapsed')));
        sidebar.inert = mobile && !open();
    };
    function dismiss() {
        app.classList.remove('is-nav-open');
        sync();
        if (getComputedStyle(toggle).display !== 'none') toggle.focus();
    }
    toggle.addEventListener('click', () => {
        if (narrow.matches && open()) {
            dismiss();
            return;
        }
        app.classList.toggle(narrow.matches ? 'is-nav-open' : 'is-collapsed');
        sync();
        if (narrow.matches) sidebar.querySelector('.nav-item')?.focus();
    });
    narrow.addEventListener('change', () => {
        app.classList.remove('is-nav-open');
        sync();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && open() && !document.querySelector('dialog[open], .modal-overlay.is-open')) dismiss();
    });
    document.addEventListener('click', (event) => {
        if (open() && !sidebar.contains(event.target) && !toggle.contains(event.target)) dismiss();
    });
    document.addEventListener('submit', (event) => {
        const prompt = event.submitter?.dataset.confirm ?? event.target.dataset.confirm;
        if (prompt && !window.confirm(prompt)) event.preventDefault();
    }, true);
    sync();
})();
