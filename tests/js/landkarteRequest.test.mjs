import assert from 'node:assert/strict';
import { test } from 'node:test';
import { postJson } from '../../resources/js/support/landkarteRequest.js';

// A second `XSRF-TOKEN` cookie (production on the same parent domain) must not
// decide the request: Laravel reads `X-CSRF-TOKEN` first.
async function headersWith(window) {
    let headers;
    globalThis.window = window;
    globalThis.document = { cookie: 'XSRF-TOKEN=foreign-cookie', querySelector: () => null };
    globalThis.fetch = async (url, options) => {
        headers = options.headers;
        return { ok: true, status: 200, json: async () => ({}) };
    };
    await postJson('/cp/anything', {});
    return headers;
}

test('sends the CP session token as X-CSRF-TOKEN', async () => {
    const headers = await headersWith({ Statamic: { $config: { get: () => 'session-token' } } });

    assert.equal(headers['X-CSRF-TOKEN'], 'session-token');
    assert.equal(headers['X-XSRF-TOKEN'], undefined);
});

test('falls back to StatamicConfig', async () => {
    const headers = await headersWith({ StatamicConfig: { csrfToken: 'boot-token' } });

    assert.equal(headers['X-CSRF-TOKEN'], 'boot-token');
});
