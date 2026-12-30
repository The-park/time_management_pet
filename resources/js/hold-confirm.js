/**
 * Hold-to-confirm destructive actions (design micro-interaction 07).
 *
 * Opt in by adding data-hold-confirm="message" to a <form> whose submit
 * button should require intent. Pressing and holding the button for 1.2 s
 * fills it with a progress tint (transform-only, compositor friendly) and
 * submits the form; releasing early cancels and shows a toast hint.
 * Keyboard users can hold Space/Enter for the same effect.
 *
 * Progressive-enhancement contract:
 * - The form keeps its original inline guard, written as
 *     onsubmit="return this.dataset.holdConfirmed === '1' || confirm(…)"
 *   so users WITHOUT JavaScript still get the native confirm() dialog.
 * - With JS, plain clicks are intercepted (preventDefault + hint toast) so
 *   the hold is the single, deliberate submit path — no double dialogs.
 * - Only <button type="submit"> is enhanced; input[type=submit] cannot host
 *   the fill layer and falls back to the native confirm().
 */
(() => {
    const HOLD_MS = 1200;
    const HINT = 'Press and hold to confirm';

    const enhance = (form) => {
        if (!(form instanceof HTMLFormElement) || form.dataset.holdEnhanced === '1') return;
        const button = form.querySelector('button[type="submit"]');
        if (!button) return;
        form.dataset.holdEnhanced = '1';

        let timer = null;
        let fill = null;
        let completed = false;

        const start = () => {
            if (timer || completed) return;
            fill = document.createElement('span');
            fill.className = 'hold-fill';
            fill.setAttribute('aria-hidden', 'true');
            button.appendChild(fill);
            // Force layout so the scaleX transition runs from 0.
            void fill.offsetWidth;
            button.classList.add('hold-target', 'is-holding');
            timer = setTimeout(finish, HOLD_MS);
        };

        const finish = () => {
            timer = null;
            completed = true;
            form.dataset.holdConfirmed = '1';
            if (typeof form.requestSubmit === 'function') form.requestSubmit();
            else form.submit();
        };

        const cancel = () => {
            if (timer) { clearTimeout(timer); timer = null; }
            button.classList.remove('is-holding');
            fill?.remove();
            fill = null;
        };

        const hint = () => {
            if (window.showToast) window.showToast(HINT, { tone: 'warn', duration: 2400 });
        };

        button.addEventListener('pointerdown', (e) => {
            if (e.pointerType === 'mouse' && e.button !== 0) return;
            start();
        });
        button.addEventListener('pointerup', cancel);
        button.addEventListener('pointercancel', cancel);
        button.addEventListener('pointerleave', cancel);
        button.addEventListener('blur', cancel);

        // Swallow stray clicks: after a completed hold (requestSubmit already
        // fired) and after a canceled hold (show the hint instead of a dialog).
        button.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            if (!completed) hint();
        });

        // Keyboard: hold Space/Enter. preventDefault stops the native click /
        // page-scroll activation so only a completed hold submits.
        button.addEventListener('keydown', (e) => {
            if (e.key !== ' ' && e.key !== 'Enter') return;
            e.preventDefault();
            if (!e.repeat) start();
        });
        button.addEventListener('keyup', (e) => {
            if (e.key !== ' ' && e.key !== 'Enter') return;
            if (!completed) { cancel(); hint(); }
        });
    };

    const scan = (root) => (root || document).querySelectorAll('form[data-hold-confirm]').forEach(enhance);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => scan());
    } else {
        scan();
    }

    const observer = new MutationObserver((mutations) => {
        for (const m of mutations) {
            for (const node of m.addedNodes) {
                if (!(node instanceof Element)) continue;
                if (node.matches?.('form[data-hold-confirm]')) enhance(node);
                else scan(node);
            }
        }
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
})();