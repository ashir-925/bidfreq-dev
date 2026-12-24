(() => {
    const app = document.getElementById('app');
    const navToggle = document.getElementById('navToggle');

    navToggle.addEventListener('click', () => {
        const mobile = window.matchMedia('(max-width: 860px)').matches;
        app.classList.toggle(mobile ? 'is-nav-open' : 'is-collapsed');
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            app.classList.remove('is-nav-open');
        }
    });
})();
