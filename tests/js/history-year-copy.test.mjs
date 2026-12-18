import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../../resources/views/history/index.blade.php', import.meta.url), 'utf8');
const exportSource = source.slice(
    source.indexOf('const pad = (n)'),
    source.indexOf('const aggregateYearOverview'),
);
assert.ok(exportSource.includes('const buildYearCsv = (year) =>'));

function fixedDate(now) {
    return class extends Date {
        constructor(...args) {
            super(...(args.length > 0 ? args : [now.getTime()]));
        }

        static now() {
            return now.getTime();
        }
    };
}

function harness(blocks = [], now = new Date(2026, 11, 18, 12)) {
    const values = new Map([['chrono.timeBlocks.v1', JSON.stringify(blocks)]]);
    const localStorage = {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, String(value)),
        removeItem: (key) => values.delete(key),
    };
    const window = { ChronoHistoryConfig: {} };
    const factory = new Function(
        'window', 'localStorage', 'Date', 'cfg', 'BLOCKS_KEY',
        `${exportSource}; return { buildMonthCsv, buildYearCsv, monthCopyEndDay };`,
    );
    return factory(window, localStorage, fixedDate(now), window.ChronoHistoryConfig, 'chrono.timeBlocks.v1');
}

function block(date, overrides = {}) {
    return {
        id: `${date}-${overrides.start || '09:00'}`,
        status: 'completed',
        date,
        start: '09:00',
        end: '10:00',
        durationMs: 3600000,
        label: 'Study',
        customLabelName: 'Mathematics',
        category: 'productive',
        ...overrides,
    };
}

const header = 'Date,Start,End,Duration,Reason,Activity Label,Category';

test('history exposes year copy without removing month or day copy actions', () => {
    const daySource = readFileSync(new URL('../../resources/views/history/day.blade.php', import.meta.url), 'utf8');
    assert.match(source, /data-copy-year-csv/);
    assert.match(source, /Copy year/);
    assert.match(source, /data-copy-month-csv/);
    assert.match(source, /Copy month/);
    assert.match(daySource, /id="day_copy_csv"/);
    assert.match(daySource, /Copy to CSV/);
});

test('completed leap year exports 366 elapsed days in one seven-column CSV', () => {
    const api = harness([
        block('2024-01-01'),
        block('2024-02-29', { start: '13:00', end: '14:30', durationMs: 5400000, label: 'Physics', customLabelName: 'Physics', category: 'neutral' }),
        block('2024-12-31', { start: '23:00', end: '23:30', durationMs: 1800000, label: 'Revision', category: 'wasted' }),
        block('2024-12-31', { status: 'active', label: 'Must not export' }),
        block('2025-01-01', { label: 'Other year' }),
    ], new Date(2026, 11, 18, 12));

    const payload = api.buildYearCsv(2024);
    const lines = payload.csv.split('\n');
    assert.equal(payload.days, 366);
    assert.equal(payload.blockRows, 3);
    assert.equal(payload.emptyDayRows, 363);
    assert.equal(lines.length, 367, 'one header plus one row per elapsed day/block');
    assert.equal(lines[0], header);
    assert.equal(lines.filter((line) => line === header).length, 1);
    assert.ok(payload.csv.includes('2024-02-29,1:00 PM,2:30 PM,1h 30m,Physics,Physics,Neutral'));
    assert.ok(payload.csv.includes('2024-12-31,11:00 PM,11:30 PM,30m,Revision,Mathematics,Wasted'));
    assert.ok(!payload.csv.includes('Other year'));
    assert.ok(!payload.csv.includes('Must not export'));
});

test('current year stops at today and a future year has no exportable days', () => {
    const api = harness([
        block('2026-12-18', { label: 'Today' }),
        block('2026-12-19', { label: 'Future' }),
    ]);

    const current = api.buildYearCsv(2026);
    assert.equal(current.days, 352);
    assert.equal(current.blockRows, 1);
    assert.equal(current.emptyDayRows, 351);
    assert.ok(current.csv.includes('2026-12-18'));
    assert.ok(!current.csv.includes('2026-12-19'));
    assert.equal(api.buildMonthCsv(2026, 12).days, 18, 'month copy keeps its existing elapsed-day behavior');

    const future = api.buildYearCsv(2027);
    assert.deepEqual(future, { csv: '', blockRows: 0, emptyDayRows: 0, days: 0 });
});

test('past non-leap year exports all 365 days including empty-day rows', () => {
    const api = harness([], new Date(2026, 11, 18, 12));
    const payload = api.buildYearCsv(2025);
    assert.equal(payload.days, 365);
    assert.equal(payload.blockRows, 0);
    assert.equal(payload.emptyDayRows, 365);
    assert.equal(payload.csv.split('\n').length, 366);
    assert.ok(payload.csv.startsWith(`${header}\n2025-01-01,,,,No blocks logged,,`));
    assert.ok(payload.csv.endsWith('2025-12-31,,,,No blocks logged,,'));
});

test('year export retains month CSV quoting for commas quotes and newlines', () => {
    const api = harness([
        block('2025-01-01', { label: 'Deep "focus",\nrevision' }),
    ], new Date(2026, 11, 18, 12));
    const payload = api.buildYearCsv(2025);
    assert.ok(payload.csv.includes('2025-01-01,9:00 AM,10:00 AM,1h,"Deep ""focus"",\nrevision",Mathematics,Productive'));
});
