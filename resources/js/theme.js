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
 * As the wave dissolves, the page settles in with a staggered entrance:
 * header, main content (gliding in from the side), admin sidebar, footer,
 * and the floating last-log timer each glide into place one after another,
 * so text and layout never pop in half-rendered. Entrance animations are
 * registered on the wave, so a rapid re-toggle cancels them cleanly.
 *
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
    // Paced slowly with an ease-in-out rhythm so the theme change is felt
    // as a deliberate moment rather than a flash.
    const WAVE = { cover: 560, reveal: 680 };
    const WAVE_COVER_EASE = 'cubic-bezier(0.65, 0, 0.35, 1)';
    const WAVE_REVEAL_EASE = 'cubic-bezier(0.45, 0.05, 0.35, 1)';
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

    // Post-swap entrance choreography: while the wave dissolves, each
    // region glides into place in sequence (transform/opacity only, so the
    // compositor handles every frame). "backwards" fill holds the hidden
    // start state through the stagger delay, then releases each element
    // back to its natural CSS state — nothing lingers after the entrance.
    const CONTENT_REVEAL = {
        duration: 480,
        easing: 'cubic-bezier(0.22, 1, 0.36, 1)',
        targets: [
            // App sticky header / landing nav / admin mobile header.
            { selector: 'header', delay: 60, from: { opacity: 0, transform: 'translateY(-10px)' } },
            // App + admin main content slides in gently from the side.
            { selector: 'main', delay: 200, from: { opacity: 0, transform: 'translateX(16px)' } },
            // Guest shell has no <main>; its content wrapper gets the same move.
            { selector: '.guest-main', delay: 200, from: { opacity: 0, transform: 'translateX(16px)' } },
            // Admin sidebar arrives from the left.
            { selector: 'aside', delay: 200, from: { opacity: 0, transform: 'translateX(-16px)' } },
            // Floating last-log timer rises into place. It is centered with
            // translateX(-50%), so both keyframes must preserve that shift —
            // a plain 'none' end state would yank it to the page edge during
            // the animation and snap it back to center when the animation ends.
            {
                selector: '.chrono-last-log-timer',
                delay: 320,
                from: { opacity: 0, transform: 'translateX(-50%) translateY(14px)' },
                to: { opacity: 1, transform: 'translateX(-50%)' },
            },
            { selector: 'footer', delay: 400, from: { opacity: 0, transform: 'translateY(10px)' } },
        ],
    };

    const animateContentIn = (wave) => {
        const doc = document.documentElement;
        // The side-slide would briefly overflow the viewport to the right;
        // clip it for the duration so no scrollbar flashes.
        const prevOverflowX = doc.style.overflowX;
        doc.style.overflowX = 'hidden';
        let restored = false;
        const restore = () => {
            if (restored) return;
            restored = true;
            doc.style.overflowX = prevOverflowX;
        };

        let longest = 0;
        CONTENT_REVEAL.targets.forEach(({ selector, delay, from, to }) => {
            document.querySelectorAll(selector).forEach((el) => {
                try {
                    const anim = el.animate(
                        [from, to || { opacity: 1, transform: 'none' }],
                        {
                            duration: CONTENT_REVEAL.duration,
                            delay,
                            easing: CONTENT_REVEAL.easing,
                            fill: 'backwards',
                        },
                    );
                    wave.anims.push(anim);
                    longest = Math.max(longest, delay + CONTENT_REVEAL.duration);
                } catch {}
            });
        });
        window.setTimeout(restore, longest + 80);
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
            // Regions settle in one-by-one as the wave dissolves.
            animateContentIn(wave);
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