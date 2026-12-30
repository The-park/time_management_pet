/**
 * Night mode (design micro-interaction 01 — click-origin theme switching).
 *
 * Storage key "chrono.theme.v1" holds "dark" | "light". When absent the
 * system prefers-color-scheme wins and keeps winning on change events.
 * The <html data-theme="dark"> attribute is applied pre-paint by the tiny
 * inline boot script in each layout (no flash); this module owns the
 * toggle buttons, persistence, meta theme-color, and cross-tab sync.
 *
 * The toggle animates with the View Transitions API: a circular clip-path
 * reveal expanding from the exact click coordinates. Browsers without
 * startViewTransition (or users preferring reduced motion) simply swap
 * themes instantly — every dark style is scoped to the attribute, so the
 * swap is always correct even without the animation.
 */
(() => {
    const KEY = 'chrono.theme.v1';
    const root = document.documentElement;
    const systemDark = window.matchMedia('(prefers-color-scheme: dark)');
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    const readStored = () => {
        try { return localStorage.getItem(KEY); } catch { return null; }
    };

    const isDark = () => root.getAttribute('data-theme') === 'dark';

    const syncMeta = () => {
        let meta = document.querySelector('meta[name="theme-color"]');
        if (!meta) {
            meta = document.createElement('meta');
            meta.setAttribute('name', 'theme-color');
            document.head.appendChild(meta);
        }
        meta.setAttribute('content', isDark() ? '#0b1220' : '#f5f7fa');
    };

    const apply = (mode) => {
        const dark = mode === 'dark';
        if (dark) root.setAttribute('data-theme', 'dark');
        else root.removeAttribute('data-theme');
        syncMeta();
        document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
            btn.setAttribute('aria-label', dark ? 'Switch to light mode' : 'Switch to dark mode');
            btn.setAttribute('title', dark ? 'Light mode' : 'Night mode');
        });
    };

    const setTheme = (mode, store = true) => {
        apply(mode);
        if (store) {
            try { localStorage.setItem(KEY, mode); } catch {}
        }
    };

    const toggle = (event) => {
        const next = isDark() ? 'light' : 'dark';
        // Click origin for the circular reveal; keyboard activation falls
        // back to the top-right corner where the toggle usually lives.
        const x = Number.isFinite(event?.clientX) && event.clientX > 0 ? event.clientX : window.innerWidth - 40;
        const y = Number.isFinite(event?.clientY) && event.clientY > 0 ? event.clientY : 28;
        const commit = () => setTheme(next);

        if (!reduceMotion.matches && typeof document.startViewTransition === 'function') {
            const transition = document.startViewTransition(commit);
            transition.ready.then(() => {
                const radius = Math.hypot(
                    Math.max(x, window.innerWidth - x),
                    Math.max(y, window.innerHeight - y),
                );
                root.animate(
                    { clipPath: [`circle(0px at ${x}px ${y}px)`, `circle(${radius}px at ${x}px ${y}px)`] },
                    { duration: 480, easing: 'cubic-bezier(0.22, 1, 0.36, 1)', pseudoElement: '::view-transition-new(root)' },
                );
            }).catch(() => {});
        } else {
            commit();
        }
    };

    const bind = () => {
        document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
            if (btn.dataset.themeToggleBound === '1') return;
            btn.dataset.themeToggleBound = '1';
            btn.addEventListener('click', toggle);
        });
    };

    // The inline head script already applied the attribute pre-paint; this
    // just syncs labels, meta, and bindings.
    apply(isDark() ? 'dark' : 'light');
    bind();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    }

    // Follow the system only while the user has not chosen explicitly.
    const onSystemChange = (event) => {
        if (!readStored()) setTheme(event.matches ? 'dark' : 'light', false);
    };
    if (typeof systemDark.addEventListener === 'function') {
        systemDark.addEventListener('change', onSystemChange);
    }

    // Keep multiple tabs consistent.
    window.addEventListener('storage', (event) => {
        if (event.key !== KEY) return;
        apply(event.newValue === 'dark' ? 'dark' : 'light');
    });
})();