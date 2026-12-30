/**
 * Night mode (design micro-interaction 01 — click-origin theme switching).
 *
 * Storage key "chrono.theme.v1" holds "dark" | "light". When absent the
 * system prefers-color-scheme wins and keeps winning on change events.
 * The <html data-theme="dark"> attribute is applied pre-paint by the tiny
 * inline boot script in each layout (no flash); this module owns the
 * toggle buttons, persistence, meta theme-color, and cross-tab sync.
 *
 * The toggle animates as a wave: a GPU-composited disc in the incoming
 * theme's colour expands from the exact click coordinates, the theme swaps
 * hidden behind it, then the disc dissolves to reveal the new palette. Only
 * transform/opacity animate (no page snapshots, no relayout), so the heavy
 * dashboard never freezes mid-wave — unlike the View Transitions API this
 * previously used, whose before/after snapshots stalled the first frames.
 * Users preferring reduced motion (or browsers without Web Animations)
 * simply swap themes instantly — every dark style is scoped to the
 * attribute, so the swap is always correct even without the animation.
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

    // Wave timing: cover phase expands the disc from the click origin,
    // reveal phase dissolves it to expose the freshly swapped theme.
    const WAVE = { cover: 320, reveal: 420 };
    const WAVE_COVER_EASE = 'cubic-bezier(0.32, 0.72, 0, 1)';
    const WAVE_REVEAL_EASE = 'cubic-bezier(0.22, 1, 0.36, 1)';
    let activeWave = null;

    // A rapid re-click cancels the wave in flight. The cancelled flag keeps
    // the aborted animations' finished handlers from swapping the theme or
    // removing the replacement wave by mistake.
    const cancelWave = () => {
        if (!activeWave) return;
        const wave = activeWave;
        activeWave = null;
        wave.cancelled = true;
        wave.anims.forEach((anim) => { try { anim.cancel(); } catch {} });
        try { wave.el.remove(); } catch {}
    };

    const waveToggle = (x, y, next) => {
        cancelWave();
        const dark = next === 'dark';
        const radius = Math.hypot(
            Math.max(x, window.innerWidth - x),
            Math.max(y, window.innerHeight - y),
        );
        const el = document.createElement('div');
        el.className = 'theme-wave';
        el.setAttribute('aria-hidden', 'true');
        el.style.left = `${x - radius}px`;
        el.style.top = `${y - radius}px`;
        el.style.width = `${radius * 2}px`;
        el.style.height = `${radius * 2}px`;
        // Match the meta theme-color palette so the browser chrome and the
        // wave agree on both themes' page colour.
        el.style.background = dark ? '#0b1220' : '#f5f7fa';
        document.body.appendChild(el);

        const wave = { el, anims: [], cancelled: false };
        activeWave = wave;

        const cover = el.animate(
            [{ transform: 'scale(0)' }, { transform: 'scale(1)' }],
            { duration: WAVE.cover, easing: WAVE_COVER_EASE, fill: 'forwards' },
        );
        wave.anims.push(cover);

        cover.finished.then(() => {
            if (wave.cancelled) return;
            // The disc fully covers the viewport here, so the restyle
            // (and its layout cost) happens invisibly behind the wave.
            setTheme(next);
            const reveal = el.animate(
                [
                    { opacity: 1, transform: 'scale(1)' },
                    { opacity: 0, transform: 'scale(1.08)' },
                ],
                { duration: WAVE.reveal, easing: WAVE_REVEAL_EASE, fill: 'forwards' },
            );
            wave.anims.push(reveal);
            reveal.finished.then(() => {
                if (wave.cancelled) return;
                if (activeWave === wave) activeWave = null;
                try { el.remove(); } catch {}
            }).catch(() => {});
        }).catch(() => {});
    };

    const toggle = (event) => {
        const next = isDark() ? 'light' : 'dark';
        // Click origin for the wave; keyboard activation falls back to the
        // top-right corner where the toggle usually lives.
        const x = Number.isFinite(event?.clientX) && event.clientX > 0 ? event.clientX : window.innerWidth - 40;
        const y = Number.isFinite(event?.clientY) && event.clientY > 0 ? event.clientY : 28;

        if (reduceMotion.matches || typeof document.documentElement.animate !== 'function') {
            setTheme(next);
            return;
        }
        waveToggle(x, y, next);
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