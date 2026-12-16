import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../../resources/views/dashboard.blade.php', import.meta.url), 'utf8');
const selectSource = source.slice(
    source.indexOf('const activityLabelSelect ='),
    source.indexOf('const saveBtn = document.getElementById'),
);
const chipSource = source.slice(
    source.indexOf('const activityLabelChipFor ='),
    source.indexOf('// ── Copy-to-clipboard'),
);
const escapeHtml = (str) => String(str ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[c]));

function selection(selectValue, options = []) {
    const select = { value: selectValue, selectedOptions: options };
    const window = { ChronoDashboardConfig: { activityLabels: [
        { id: 2, name: 'Study', category: 'productive', color: '#123456' },
        { id: 3, name: 'Reels', category: 'wasted', color: '#be123c' },
    ] } };
    const document = { getElementById: () => select };
    const factory = new Function('document', 'window', `${selectSource}; return getActivityLabelSelection;`);
    return factory(document, window);
}

test('activity label selection returns the selected label metadata', () => {
    const selected = selection('2')();
    assert.equal(selected.id, 2);
    assert.equal(selected.name, 'Study');
    assert.equal(selected.category, 'productive');
    assert.equal(selected.color, '#123456');
});

test('empty activity label selection clears label fields', () => {
    const selected = selection('')();
    assert.deepEqual(selected, { id: null, name: null, category: null, color: null });
});

test('activity label chip renders the name and color safely', () => {
    const window = { ChronoDashboardConfig: { activityLabels: [
        { id: 2, name: 'Study', category: 'productive', color: '#123456' },
    ] } };
    const factory = new Function('window', 'escapeHtml', `${chipSource}; return activityLabelChipFor;`);
    const chip = factory(window, escapeHtml)({ customLabelId: 2, customLabelName: 'Study' });
    assert.match(chip, /#123456/);
    assert.match(chip, /Study/);
    assert.match(chip, /title="Activity label: Study"/);
});

test('activity label chip is empty for unlabeled blocks', () => {
    const factory = new Function('window', 'escapeHtml', `${chipSource}; return activityLabelChipFor;`);
    assert.equal(factory({}, escapeHtml)({ category: 'productive' }), '');
});
