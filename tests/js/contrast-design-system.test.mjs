import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const tiers = readFileSync(new URL('../../app/Services/GoalProbabilityService.php', import.meta.url), 'utf8');
const floating = readFileSync(new URL('../../resources/views/partials/flying-quote.blade.php', import.meta.url), 'utf8');
const contact = readFileSync(new URL('../../resources/views/contact.blade.php', import.meta.url), 'utf8');

function rgb(hex) {
    return [1, 3, 5].map((offset) => parseInt(hex.slice(offset, offset + 2), 16) / 255);
}
function luminance(hex) {
    const channels = rgb(hex).map((value) => value <= 0.04045
        ? value / 12.92
        : Math.pow((value + 0.055) / 1.055, 2.4));
    return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
}
function contrast(foreground, background) {
    const first = luminance(foreground);
    const second = luminance(background);
    return (Math.max(first, second) + 0.05) / (Math.min(first, second) + 0.05);
}

test('shared foreground and surface palettes meet normal-text contrast requirements', () => {
    const pairs = [
        ['#14213a', '#ffffff'],
        ['#566579', '#eef2f6'],
        ['#566579', '#f1f5f9'],
        ['#854d0e', '#eef2f6'],
        ['#854d0e', '#f8fafc'],
        ['#be123c', '#fff1f2'],
        ['#047857', '#e8f4f1'],
        ['#0369a1', '#f8fafc'],
        ['#0e7490', '#f8fafc'],
        ['#6d28d9', '#f8fafc'],
        ['#ffffff', '#0f766e'],
        ['#ffffff', '#b45309'],
        ['#ffffff', '#be123c'],
    ];
    for (const [foreground, background] of pairs) {
        assert.ok(contrast(foreground, background) >= 4.5,
            `${foreground} on ${background} is only ${contrast(foreground, background).toFixed(2)}:1`);
    }
});

test('light-theme rules cover residual surfaces, accent variants, and modals', () => {
    assert.match(css, /--chrono-bg:\s*#ffffff/);
    assert.match(css, /\[class\*="bg-slate-800"\]\s*\{\s*background-color:\s*#eef2f6/);
    assert.match(css, /\[class\*="text-yellow-500"\]\s*\{\s*color:\s*#854d0e/);
    assert.match(css, /\.bg-rose-500\s*\{\s*background-color:\s*#be123c/);
    assert.match(css, /\[class\*="text-rose-400"\]/);
    assert.match(css, /\[class\*="text-teal-200"\]/);
    assert.match(css, /\[class\*="text-slate-200"\]/);
    assert.doesNotMatch(css, /#0d1420|#121d2d|#101925|#172230|#112237|#233147|#263449/);
});

test('inline goal tiers and floating timer use the accessible light palette', () => {
    for (const color of ['#047857', '#0369a1', '#854d0e', '#b45309', '#be123c']) {
        assert.ok(tiers.includes(`'hex' => '${color}'`), `Missing accessible tier ${color}`);
    }
    assert.match(floating, /background:\s*rgba\(255, 255, 255, 0\.96\)/);
    assert.match(floating, /background:\s*#f8fafc/);
    assert.match(floating, /color:\s*var\(--app-ink\)/);
    assert.match(floating, /color:\s*#854d0e/);
    assert.doesNotMatch(floating, /background:\s*rgba\(8, 13, 26|background:\s*rgba\(15, 23, 42/);
});

test('contact form uses a fictional phone example and keeps category chips readable', () => {
    assert.ok(contact.includes('placeholder="12345 8765"'));
    assert.ok(!contact.includes('+91 98765 43210'));
    assert.ok(!contact.includes('opacity-50'));
    assert.ok(contact.includes('peer-checked:ring-[var(--app-line)]'));
});

test('navigation CTA selectors override inherited muted text', () => {
    assert.match(css, /\.app-shell \.app-nav-cta\s*\{[^}]*color:\s*#ffffff/);
    assert.match(css, /\.app-shell \.app-nav-cta:hover\s*\{[^}]*color:\s*#ffffff/);
    assert.match(css, /\.landing-shell \.landing-button-primary\s*\{[^}]*color:\s*#ffffff/);
    assert.match(css, /\.landing-shell \.landing-button-primary:hover\s*\{[^}]*color:\s*#ffffff/);
});
