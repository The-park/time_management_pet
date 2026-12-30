/**
 * Live input feedback (design micro-interaction 04).
 *
 * Opt in a <form data-live-validate>. For every visible field inside:
 *  - required fields get a soft success tint (.field-ok) as soon as they
 *    hold a value, so users see progress while typing instead of after a
 *    failed submit;
 *  - fields with a maxlength get a live character counter (.char-counter)
 *    that warms up (amber) as the limit approaches.
 *
 * Server-side validation remains the source of truth: this module never
 * blocks submission and never renders errors — only positive feedback.
 * Password fields are owned by password-strength.js and are skipped here.
 */
(() => {
    const SKIP_TYPES = new Set([
        'password', 'hidden', 'submit', 'button', 'image', 'reset',
        'checkbox', 'radio', 'color', 'file', 'range',
    ]);

    const tintFor = (field) => {
        if (!field.required) return;
        const update = () => field.classList.toggle('field-ok', (field.value || '').trim().length > 0);
        field.addEventListener('input', update);
        update();
    };

    const counterFor = (field) => {
        const max = Number(field.getAttribute('maxlength'));
        if (!Number.isFinite(max) || max <= 0) return;
        const counter = document.createElement('div');
        counter.className = 'char-counter';
        const render = () => {
            const used = (field.value || '').length;
            counter.textContent = `${used}/${max}`;
            counter.classList.toggle('is-warm', used >= Math.ceil(max * 0.9) && used < max);
            counter.classList.toggle('is-full', used >= max);
        };
        field.addEventListener('input', render);
        field.insertAdjacentElement('afterend', counter);
        render();
    };

    const enhanceForm = (form) => {
        if (!(form instanceof HTMLFormElement) || form.dataset.liveValidated === '1') return;
        form.dataset.liveValidated = '1';
        form.querySelectorAll('input, textarea, select').forEach((field) => {
            if (SKIP_TYPES.has(field.type)) return;
            tintFor(field);
            counterFor(field);
        });
    };

    const scan = (root) => (root || document).querySelectorAll('form[data-live-validate]').forEach(enhanceForm);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => scan());
    } else {
        scan();
    }

    const observer = new MutationObserver((mutations) => {
        for (const m of mutations) {
            for (const node of m.addedNodes) {
                if (!(node instanceof Element)) continue;
                if (node.matches?.('form[data-live-validate]')) enhanceForm(node);
                else scan(node);
            }
        }
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
})();