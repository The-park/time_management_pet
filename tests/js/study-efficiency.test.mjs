import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../../resources/views/dashboard.blade.php', import.meta.url), 'utf8');
const statsScript = source.indexOf('const GOAL_KEY_PREFIX');
const formatStart = source.indexOf('const formatHours = (ms) =>', statsScript);
const formatEnd = source.indexOf('const escapeHtml', formatStart);
const formatHoursSource = source.slice(formatStart, formatEnd);
const helperStart = source.indexOf('const STUDY_LABEL_IDS');
const helperEnd = source.indexOf('const updatePeriod', helperStart);
const helperSource = source.slice(helperStart, helperEnd);
assert.ok(formatHoursSource.includes('const formatHours'));
assert.ok(helperSource.includes('const updateStudyEfficiency'));

function harness(studyLabelIds = [1]) {
    const factory = new Function(
        'cfg', 'formatHours',
        `${helperSource}; return { studyMsFor, updateStudyEfficiency };`,
    );
    const formatFactory = new Function(`${formatHoursSource}; return formatHours;`);
    return factory({ studyLabelIds }, formatFactory());
}

function panel() {
    const fields = {
        ratio: { textContent: '' },
        study: { textContent: '' },
        nonstudy: { textContent: '' },
        note: { textContent: '' },
    };
    return {
        fields,
        querySelector(selector) {
            return {
                '[data-study-ratio]': fields.ratio,
                '[data-study-hours]': fields.study,
                '[data-study-nonstudy]': fields.nonstudy,
                '[data-study-note]': fields.note,
            }[selector] ?? null;
        },
    };
}

function block(customLabelId, durationMs, overrides = {}) {
    return { status: 'completed', customLabelId, durationMs, category: 'productive', ...overrides };
}

test('study efficiency uses only study labels and keeps homestuff out', () => {
    const api = harness([1, 2]);
    const blocks = [
        block(1, 2 * 3600000),
        block(3, 2 * 3600000), // productive-life homestuff
        block(null, 3600000, { category: 'wasted' }),
        block(2, 5 * 3600000, { status: 'paused' }),
    ];
    const target = panel();
    api.updateStudyEfficiency(target, blocks, 6 * 3600000);

    assert.equal(api.studyMsFor(blocks), 2 * 3600000);
    assert.equal(target.fields.ratio.textContent, '33%');
    assert.equal(target.fields.study.textContent, '2.0h');
    assert.equal(target.fields.nonstudy.textContent, '4.0h');
    assert.match(target.fields.note.textContent, /independently of life classification/);
});

test('neutral time cannot inflate study efficiency and focus area is classification-independent', () => {
    const api = harness(['7']);
    const blocks = [
        block('7', 2 * 3600000, { category: 'neutral' }),
        block(99, 4 * 3600000, { category: 'neutral' }),
    ];
    const target = panel();
    api.updateStudyEfficiency(target, blocks, 6 * 3600000);

    assert.equal(target.fields.ratio.textContent, '33%');
    assert.equal(target.fields.study.textContent, '2.0h');
    assert.equal(target.fields.nonstudy.textContent, '4.0h');
});

test('zero awake time and missing study labels show an unavailable ratio', () => {
    const zeroAwake = panel();
    harness([1]).updateStudyEfficiency(zeroAwake, [block(1, 3600000)], 0);
    assert.equal(zeroAwake.fields.ratio.textContent, '—');
    assert.equal(zeroAwake.fields.study.textContent, '1.0h');

    const noTracking = panel();
    harness([]).updateStudyEfficiency(noTracking, [block(1, 3600000)], 6 * 3600000);
    assert.equal(noTracking.fields.ratio.textContent, '—');
    assert.equal(noTracking.fields.study.textContent, '—');
    assert.equal(noTracking.fields.nonstudy.textContent, '—');
    assert.match(noTracking.fields.note.textContent, /Add a label marked Study/);
});
