import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const blade = readFileSync(new URL('../../resources/views/dashboard.blade.php', import.meta.url), 'utf8');
const start = blade.indexOf('const loadBlocks = () => {');
const end = blade.indexOf('// Migration / re-classification:', start);
assert.ok(start >= 0 && end > start, 'dashboard sync module boundaries must remain discoverable');
const syncSource = blade.slice(start, end);

function harness() {
    const values = new Map();
    let storageEnabled = true;
    const localStorage = {
        getItem(key) {
            if (!storageEnabled) throw new Error('storage disabled');
            return values.has(key) ? values.get(key) : null;
        },
        setItem(key, value) {
            if (!storageEnabled) throw new Error('storage disabled');
            values.set(key, String(value));
        },
        removeItem(key) {
            if (!storageEnabled) throw new Error('storage disabled');
            values.delete(key);
        },
    };
    const classList = { toggle() {} };
    const status = { classList, setAttribute() {}, textContent: '' };
    const blocksCount = { insertAdjacentElement() {} };
    const document = {
        createElement: () => ({ ...status, classList: { toggle() {} } }),
        querySelector: () => ({ content: 'csrf-test' }),
    };
    const window = {
        ChronoAuth: { isAuthenticated: true },
        ChronoBlocksHydrated: true,
        ChronoBlockSyncKey: 'chrono.timeBlocksSync.v2',
        ChronoServerBlockIds: new Set(),
        ChronoServerDeletionIds: new Set(),
        ChronoHydrationError: null,
        addEventListener() {},
        dispatchEvent() {},
        showToast() {},
    };
    const timers = new Map();
    let timerId = 0;
    const setTimeoutMock = (callback) => {
        timers.set(++timerId, callback);
        return timerId;
    };
    const clearTimeoutMock = (id) => timers.delete(id);
    const calls = [];
    const responses = [];
    const fetchMock = async (url, options) => {
        calls.push({ url, options });
        if (responses.length === 0) throw new Error('No mock response configured');
        const next = responses.shift();
        if (next instanceof Error) throw next;
        return next;
    };
    const factory = new Function(
        'BLOCKS_KEY', 'window', 'localStorage', 'blocksCount', 'document',
        'setTimeout', 'clearTimeout', 'CustomEvent', 'fetch',
        `${syncSource}; return { saveBlocks, pushServerSync, loadSyncState, loadBlocks, queueMutations };`,
    );
    const api = factory(
        'chrono.timeBlocks.v1', window, localStorage, blocksCount, document,
        setTimeoutMock, clearTimeoutMock, class CustomEvent {}, fetchMock,
    );
    return {
        ...api, calls, responses, timers, window, localStorage,
        disableStorage: () => { storageEnabled = false; },
    };
}

function block(id, status = 'completed') {
    return {
        id, date: '2026-12-14', start: '09:00', end: '10:00',
        durationMs: 3600000, label: id, category: 'productive', status,
    };
}

function response(status, payload) {
    return { ok: status >= 200 && status < 300, status, json: async () => payload };
}

test('completed mutations send incremental payloads and acknowledge revision', async () => {
    const h = harness();
    h.responses.push(response(200, { ok: true, revision: 1, changed: true }));
    assert.equal(h.saveBlocks([block('a')], [{ type: 'upsert', block: block('a') }]), true);

    await h.pushServerSync();

    assert.equal(h.calls.length, 1);
    const body = JSON.parse(h.calls[0].options.body);
    assert.equal(body.baseRevision, 0);
    assert.deepEqual(body.deletedIds, []);
    assert.deepEqual(body.blocks.map((item) => item.id), ['a']);
    assert.equal(h.loadSyncState().revision, 1);
    assert.equal(h.loadSyncState().pending.length, 0);
});

test('active and paused blocks stay local and are never uploaded', async () => {
    const h = harness();
    const live = [block('running', 'active'), block('paused', 'paused')];
    assert.equal(h.saveBlocks(live, []), true);

    await h.pushServerSync();

    assert.equal(h.calls.length, 0);
    assert.equal(h.loadSyncState().pending.length, 0);
    assert.deepEqual(h.loadBlocks().map((item) => item.status), ['active', 'paused']);
});

test('a conflict merges newer server blocks and retries only local mutations', async () => {
    const h = harness();
    h.saveBlocks([block('a')], [{ type: 'upsert', block: block('a') }]);
    h.responses.push(
        response(409, { ok: false, error: 'revision_conflict', revision: 1, blocks: [block('b')], deletions: [] }),
        response(200, { ok: true, revision: 2, changed: true }),
    );

    await h.pushServerSync();
    assert.deepEqual(h.loadBlocks().map((item) => item.id).sort(), ['a', 'b']);
    assert.equal(h.loadSyncState().revision, 1);

    await h.pushServerSync();
    const retry = JSON.parse(h.calls[1].options.body);
    assert.equal(retry.baseRevision, 1);
    assert.deepEqual(retry.blocks.map((item) => item.id), ['a']);
    assert.equal(h.loadSyncState().pending.length, 0);
    assert.deepEqual(h.loadBlocks().map((item) => item.id).sort(), ['a', 'b']);
});

test('a newer edit made during an in-flight request remains pending', async () => {
    const h = harness();
    let resolve;
    h.responses.push(new Promise((r) => { resolve = r; }));
    h.saveBlocks([block('a')], [{ type: 'upsert', block: block('a') }]);
    const inFlight = h.pushServerSync();
    await Promise.resolve();

    const edited = { ...block('a'), label: 'newer edit' };
    h.saveBlocks([edited], [{ type: 'upsert', block: edited }]);
    resolve(response(200, { ok: true, revision: 1, changed: true }));
    await inFlight;

    assert.equal(h.loadSyncState().pending.length, 1);
    assert.equal(h.loadSyncState().pending[0].block.label, 'newer edit');
});

test('deletions use deletedIds and storage failures stop outgoing sync', async () => {
    const h = harness();
    h.responses.push(response(200, { ok: true, revision: 1, changed: true }));
    h.saveBlocks([], [{ type: 'delete', id: 'a' }]);
    await h.pushServerSync();
    const body = JSON.parse(h.calls[0].options.body);
    assert.deepEqual(body.blocks, []);
    assert.deepEqual(body.deletedIds, ['a']);

    const before = h.calls.length;
    h.disableStorage();
    assert.equal(h.saveBlocks([block('b')], [{ type: 'upsert', block: block('b') }]), false);
    await h.pushServerSync();
    assert.equal(h.calls.length, before);
});
