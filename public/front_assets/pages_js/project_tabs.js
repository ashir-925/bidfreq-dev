(() => {
    const workspace = document.querySelector('[data-project-workspace]');
    const list = workspace?.querySelector('[data-project-tabs]');
    if (!list) return;

    const tabs = [...list.querySelectorAll('[data-project-tab]')];
    const panelId = (tab) => tab.hash.slice(1);
    const panels = tabs.map((tab) => document.getElementById(panelId(tab)));
    if (!tabs.length || panels.some((panel) => !panel)) return;

    const sectionParameter = 'project_section';
    let activeIndex = -1;

    function hashTarget(hash) {
        const target = hash && document.getElementById(hash.slice(1));
        return target && workspace.contains(target) ? target : null;
    }

    function tabForTarget(target) {
        return panels.indexOf(target?.closest('[data-project-panel]'));
    }

    function select(index) {
        const previouslyFocusedPanel = document.activeElement?.closest('[data-project-panel]');
        tabs.forEach((tab, position) => {
            const selected = position === index;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            panels[position].hidden = !selected;
            panels[position].tabIndex = selected ? 0 : -1;
        });
        activeIndex = index;
        if (previouslyFocusedPanel?.hidden) tabs[index].focus({ preventScroll: true });
    }

    function bringTabIntoView(tab) {
        const bounds = tab.getBoundingClientRect();
        const visible = list.getBoundingClientRect();
        if (bounds.left < visible.left) list.scrollLeft += bounds.left - visible.left;
        if (bounds.right > visible.right) list.scrollLeft += bounds.right - visible.right;
    }

    function restoreLocation() {
        const url = new URL(location.href);
        const target = hashTarget(url.hash);
        const linkedIndex = tabForTarget(target);
        const preferredIndex = tabs.findIndex((tab) => panelId(tab) === url.searchParams.get(sectionParameter));
        const index = linkedIndex >= 0 ? linkedIndex : Math.max(0, preferredIndex);
        select(index);
        url.searchParams.set(sectionParameter, panelId(tabs[index]));
        if (url.href !== location.href) history.replaceState(history.state, '', url);
        bringTabIntoView(tabs[index]);
        if (linkedIndex >= 0) requestAnimationFrame(() => target.scrollIntoView({ block: 'start' }));
    }

    function navigate(index, focusTab, target = null) {
        const tab = tabs[index];
        const url = new URL(location.href);
        url.searchParams.set(sectionParameter, panelId(tab));
        url.hash = target ? target.id : '';
        if (url.href !== location.href) history.pushState(history.state, '', url);
        select(index);
        if (focusTab) tab.focus({ preventScroll: true });
        bringTabIntoView(tab);
        const panel = panels[index];
        if (target || panel.getBoundingClientRect().top < list.getBoundingClientRect().bottom) {
            (target ?? panel).scrollIntoView({ block: 'start' });
        }
    }

    list.setAttribute('role', 'tablist');
    tabs.forEach((tab, index) => {
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', panels[index].id);
        panels[index].setAttribute('role', 'tabpanel');
        panels[index].setAttribute('aria-labelledby', tab.id);
    });

    workspace.addEventListener('click', (event) => {
        const link = event.target.closest('[data-project-tab], [data-project-jump]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const target = hashTarget(link.hash);
        const index = tabForTarget(target);
        if (index < 0) return;

        event.preventDefault();
        const isTab = link.matches('[data-project-tab]');
        navigate(index, isTab, isTab ? null : target);
        if (!isTab) panels[index].focus({ preventScroll: true });
    });

    list.addEventListener('keydown', (event) => {
        if (!event.target.matches('[data-project-tab]')) return;
        const index = tabs.indexOf(event.target);
        const next = matchKey(event.key, index);
        if (next === null) return;
        event.preventDefault();
        if (next !== activeIndex) navigate(next, true);
    });

    function matchKey(key, index) {
        switch (key) {
            case 'ArrowRight': return (index + 1) % tabs.length;
            case 'ArrowLeft': return (index + tabs.length - 1) % tabs.length;
            case 'Home': return 0;
            case 'End': return tabs.length - 1;
            default: return null;
        }
    }

    window.addEventListener('popstate', restoreLocation);
    window.addEventListener('hashchange', restoreLocation);
    restoreLocation();
    new ResizeObserver(() => bringTabIntoView(tabs[activeIndex])).observe(list);
})();
