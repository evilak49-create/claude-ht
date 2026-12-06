(() => {
    const initializedTabs = new WeakSet();
    const initializedSearch = new WeakSet();

    function readTabs(key) {
        try {
            const tabs = JSON.parse(sessionStorage.getItem(key) || '[]');
            return Array.isArray(tabs) ? tabs.filter(tab => tab && typeof tab.url === 'string' && typeof tab.label === 'string') : [];
        } catch {
            return [];
        }
    }

    function samePage(url) {
        try {
            const parsed = new URL(url, location.origin);
            return parsed.origin === location.origin && (parsed.pathname === '/admin' || parsed.pathname.startsWith('/admin/'))
                ? parsed : null;
        } catch {
            return null;
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest?.('a[data-ops-navigate]');
        if (!link || link.target || link.hasAttribute('download') || !samePage(link.href)
            || event.defaultPrevented || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
            || !window.Livewire?.navigate) return;
        event.preventDefault();
        if (link.href !== location.href) window.Livewire.navigate(link.href);
    });

    function initializeTabs(nav) {
        if (initializedTabs.has(nav)) return;
        initializedTabs.add(nav);
        const list = nav.querySelector('[data-ops-tab-list]');
        const homeLink = nav.querySelector('.ops-home-tab');
        const closeAll = nav.querySelector('[data-ops-close-all-tabs]');
        const home = samePage(nav.dataset.home);
        const key = 'rental-admin-workspace:' + nav.dataset.account;
        const current = location.pathname;
        const label = document.querySelector('.fi-header-heading')?.textContent.trim() || nav.dataset.page;
        const lifecycle = new AbortController();
        let tabs = readTabs(key).filter(tab => samePage(tab.url));

        function save() {
            try { sessionStorage.setItem(key, JSON.stringify(tabs)); } catch { /* tab history is optional */ }
        }

        function render() {
            list.replaceChildren();
            if (closeAll) closeAll.hidden = tabs.length === 0;
            for (const tab of tabs) {
                const target = samePage(tab.url);
                const entry = document.createElement('div');
                entry.className = 'ops-tab';
                const active = target.pathname === current;
                if (active) entry.classList.add('is-current');

                const link = document.createElement('a');
                link.href = target.href;
                link.dataset.opsNavigate = '';
                link.textContent = tab.label;
                link.title = tab.label;
                if (active) link.setAttribute('aria-current', 'page');

                const close = document.createElement('button');
                close.type = 'button';
                close.textContent = '×';
                close.setAttribute('aria-label', '关闭' + tab.label);
                close.addEventListener('click', () => {
                    const index = tabs.indexOf(tab);
                    tabs = tabs.filter(item => item !== tab);
                    save();
                    if (active) {
                        const url = samePage(tabs[Math.max(0, index - 1)]?.url)?.href || home?.href || '/admin';
                        if (window.Livewire?.navigate) window.Livewire.navigate(url);
                        else location.assign(url);
                    } else {
                        render();
                        list.children[Math.min(index, tabs.length - 1)]?.querySelector('button')?.focus();
                    }
                });
                entry.append(link, close);
                list.append(entry);
                if (active) requestAnimationFrame(() => {
                    const bounds = list.getBoundingClientRect();
                    const tabBounds = entry.getBoundingClientRect();
                    if (tabBounds.left < bounds.left) list.scrollLeft -= bounds.left - tabBounds.left;
                    else if (tabBounds.right > bounds.right) list.scrollLeft += tabBounds.right - bounds.right;
                });
            }
        }

        closeAll?.addEventListener('click', () => {
            tabs = [];
            save();
            render();
            homeLink.focus({preventScroll: true});
            if (current !== home?.pathname) homeLink.click();
        });

        function rememberCurrentPage() {
            if (home && current === home.pathname) {
                homeLink.setAttribute('aria-current', 'page');
                return;
            }
            const url = location.pathname + location.search;
            const existing = tabs.find(tab => samePage(tab.url)?.pathname === current);
            if (existing) Object.assign(existing, {url, label});
            else tabs.push({url, label});
        }
        rememberCurrentPage();
        save();
        render();

        function rememberCurrentUrl() {
            if (!nav.isConnected || location.pathname !== current) return;
            const latest = readTabs(key);
            const active = latest.find(tab => samePage(tab.url)?.pathname === current);
            if (!active) return;
            active.url = location.pathname + location.search;
            tabs = latest;
            save();
        }
        window.addEventListener('pagehide', rememberCurrentUrl, {signal: lifecycle.signal});
        document.addEventListener('livewire:navigating', () => {
            rememberCurrentUrl();
            lifecycle.abort();
        }, {signal: lifecycle.signal});

        window.addEventListener('pageshow', event => {
            if (!event.persisted || !nav.isConnected) return;
            tabs = readTabs(key).filter(tab => samePage(tab.url));
            rememberCurrentPage();
            save();
            render();
        }, {signal: lifecycle.signal});
    }

    function initializeSearch(root) {
        if (initializedSearch.has(root)) return;
        initializedSearch.add(root);
        const button = root.querySelector('[data-ops-search-open]');
        const dialog = root.querySelector('dialog');
        const query = root.querySelector('[data-ops-search-query]');
        const results = [...root.querySelectorAll('[data-ops-search-result]')];
        const open = () => {
            if (!dialog.open) dialog.showModal();
            query.focus();
        };
        button.addEventListener('click', open);
        root.querySelector('[data-ops-search-close]').addEventListener('click', () => dialog.close());
        dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
        query.addEventListener('input', () => {
            const text = query.value.trim().toLocaleLowerCase();
            for (const result of results) result.hidden = !result.textContent.toLocaleLowerCase().includes(text);
            root.querySelector('[data-ops-search-empty]').hidden = results.some(result => !result.hidden);
        });
        query.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                results.find(result => !result.hidden)?.querySelector('a')?.click();
            }
        });
        document.addEventListener('keydown', event => {
            if (!root.isConnected || event.key.toLowerCase() !== 'k' || !(event.ctrlKey || event.metaKey)) return;
            event.preventDefault();
            open();
        });
    }

    function openActiveGroup() {
        const sidebar = window.Alpine?.store('sidebar');
        const active = document.querySelector('.fi-main-sidebar .fi-sidebar-group.fi-active[data-group-label]');
        const label = active?.dataset.groupLabel;
        if (label && sidebar?.groupIsCollapsed(label)) sidebar.toggleCollapsedGroup(label);
    }

    function initialize() {
        openActiveGroup();
        document.querySelectorAll('[data-ops-tabs]').forEach(initializeTabs);
        document.querySelectorAll('[data-ops-search]').forEach(initializeSearch);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize);
    else initialize();
    document.addEventListener('livewire:navigated', initialize);
    document.addEventListener('alpine:initialized', openActiveGroup);
})();
