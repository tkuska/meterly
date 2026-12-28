import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/sw.js', import.meta.url), 'utf8');
const origin = 'https://meterly.site';
const navigation = { url: origin + '/readings', method: 'GET', mode: 'navigate' };

function worker(fetch, caches) {
    const handlers = {};
    const self = {
        location: { origin },
        clients: { claim() {} },
        addEventListener(name, handler) { handlers[name] = handler; },
    };
    class WorkerRequest extends Request {
        constructor(url, options) { super(new URL(url, origin), options); }
    }
    runInNewContext(source, { self, URL, Request: WorkerRequest, fetch, caches });

    return (event, request) => {
        let result;
        const capture = promise => { result = promise; };
        handlers[event]({ request, waitUntil: capture, respondWith: capture });
        return result;
    };
}

test('installation stores only the public page without cookies and activation preserves other caches', async () => {
    const stored = [];
    const deleted = [];
    let activeCache;
    const send = worker(assert.fail, {
        async open(name) {
            activeCache = name;
            return { add: request => stored.push(request) };
        },
        keys: async () => [activeCache, 'meterly-offline-old', 'unrelated'],
        delete: name => deleted.push(name),
    });
    await send('install');
    assert.equal(stored.length, 1);
    assert.equal(stored[0].url, origin + '/offline.html');
    assert.equal(stored[0].credentials, 'omit');
    assert.equal(stored[0].redirect, 'error');
    await send('activate');
    assert.deepEqual(deleted, ['meterly-offline-old']);
});

test('uploads, photos, API calls and other origins bypass the worker', () => {
    const send = worker(assert.fail, {});
    for (const change of [
        { method: 'POST' },
        { url: origin + '/readings/1/photo', mode: 'no-cors' },
        { mode: 'same-origin' },
        { url: 'https://example.org/' },
    ]) {
        assert.equal(send('fetch', { ...navigation, ...change }), undefined);
    }
});

test('navigation passes through private pages, redirects and errors without caching', async () => {
    for (const status of [200, 302, 401, 403, 404, 500]) {
        const response = new Response(null, { status });
        const send = worker(async request => {
            assert.equal(request, navigation);
            return response;
        }, {});
        assert.equal(await send('fetch', navigation), response);
    }
});

test('only a network failure returns the public offline page', async () => {
    const send = worker(async () => { throw new TypeError('Offline'); }, {
        match: async path => path,
    });
    assert.equal(await send('fetch', navigation), '/offline.html');
});
