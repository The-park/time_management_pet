import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const blade = readFileSync(new URL('../../resources/views/layouts/app.blade.php', import.meta.url), 'utf8');
const marker = '// Hydrate the local cache before page-specific scripts run.';
const start = blade.indexOf('(() => {', blade.indexOf(marker));
const end = blade.indexOf('</script>', start);
assert.ok(start >= 0 && end > start);
const template = blade.slice(start, end);

function hydrate({ server, revision, deletions = [], blocks = '{}', sync = null, failWrites = false }) {
    const values = new Map();
    if (blocks !== null) values.set('chrono.timeBlocks.v1', JSON.stringify(blocks));
    if (sync) values.set('chrono.timeBlocksSync.v2', JSON.stringify(sync));
    const localStorage = {
        get length() { return values.size; },
        key(index) { return [...values.keys()][index] ?? null; },
        getItem(key) { return values.has(key) ? values.get(key) : null; },
        setItem(key, value) {
            if (failWrites) throw new Error('writes disabled');
            values.set(key, String(value));
        },
        removeItem(key) {
            if (failWrites) throw new Error('writes disabled');
            values.delete(key);
        },
    };
    const window = {};
    const source = template
        .replace('@json($serverBlocks)', JSON.stringify(server))
        .replace('@json((int) $serverRevision)', String(revision))
        .replace('@json($serverDeletions)', JSON.stringify(deletions))
        .replace('@json((string) auth()->id())', '"1"')
        .replace('@json(auth()->user()?->created_at?->toIso8601String())', '"2020-01-01T00:00:00+00:00"');
    new Function('window', 'localStorage', source)(window, localStorage);
    return {
        window,
        blocks: JSON.parse(values.get('chrono.timeBlocks.v1') || '[]'),
        sync: JSON.parse(values.get('chrono.timeBlocksSync.v2') || 'null'),
    };
}

function block(id, status = 'completed') {
    return { id, status, date: '2026-12-14', start: '09:00', end: '10:00', durationMs: 3600000 };
}

test('hydration applies tombstones and pending operations while preserving live timers', () => {
    const result = hydrate({
        server: [block('a'), block('d')], revision: 5, deletions: ['d'],
        blocks: [block('a'), block('live', 'active'), block('legacy')],
        sync: { revision: 4, pending: [
            { type: 'delete', id: 'a' },
            { type: 'upsert', block: block('pending') },
        ] },
    });

    assert.equal(result.window.ChronoBlocksHydrated, true);
    assert.deepEqual(result.blocks.map((item) => item.id).sort(), ['legacy', 'live', 'pending']);
    assert.equal(result.sync.revision, 4, 'pending work must retain its original base revision');
});

test('clean hydration adopts the server revision', () => {
    const result = hydrate({ server: [block('a')], revision: 6, blocks: [block('a')], sync: { revision: 2, pending: [] } });
    assert.equal(result.window.ChronoBlocksHydrated, true);
    assert.equal(result.sync.revision, 6);
});

test('failed storage verification disables outgoing sync', () => {
    const result = hydrate({ server: [], revision: 0, blocks: null, failWrites: true });
    assert.equal(result.window.ChronoBlocksHydrated, false);
    assert.match(result.window.ChronoHydrationError, /storage is unavailable/i);
});
