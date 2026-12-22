import test from 'node:test';
import assert from 'node:assert/strict';
import { createGymRoleLoader } from '../../resources/js/utils/staffRoleSelection.js';

const packet = (name) => ({ roles: [{ name }], rolePublication: 'a'.repeat(64) });
const pending = () => { let resolve, reject; const promise = new Promise((a, b) => { resolve = a; reject = b; }); return { promise, resolve, reject }; };
function fixture(fetch) {
    const state = { roles: ['old'], token: 'old', failed: false, loading: false };
    const loader = createGymRoleLoader(fetch, {
        reset() { state.roles = []; state.token = null; state.failed = false; },
        loaded(data) { state.roles = data.roles; state.token = data.rolePublication; },
        failed() { state.failed = true; },
        loading(value) { state.loading = value; },
    });
    return { loader, state };
}

test('changing gyms clears old choices before the request and ignores a late earlier response', async () => {
    const first = pending(), second = pending();
    const { loader, state } = fixture((id) => id === 1 ? first.promise : second.promise);
    const a = loader.load(1);
    assert.deepEqual(state.roles, []);
    assert.equal(state.token, null);
    const b = loader.load(2);
    second.resolve(packet('second')); await b;
    first.resolve(packet('first')); await a;
    assert.deepEqual(state.roles, [{ name: 'second' }]);
    assert.equal(state.loading, false);
});

test('a stale failure cannot erase a later successful gym selection', async () => {
    const first = pending();
    const { loader, state } = fixture((id) => id === 1 ? first.promise : Promise.resolve(packet('second')));
    const a = loader.load(1); await loader.load(2);
    first.reject(new Error('offline')); await a;
    assert.equal(state.failed, false);
    assert.deepEqual(state.roles, [{ name: 'second' }]);
});

test('clearing the gym invalidates a pending response and leaves saving blocked', async () => {
    const request = pending(); const { loader, state } = fixture(() => request.promise);
    const a = loader.load(1); await loader.load(null);
    request.resolve(packet('old')); await a;
    assert.equal(state.token, null);
    assert.deepEqual(state.roles, []);
    assert.equal(state.loading, false);
});

test('latest failure and malformed publication keep the token empty; selecting again can recover', async () => {
    let attempt = 0;
    const { loader, state } = fixture(async () => ++attempt === 1 ? { roles: [] } : packet('trainer'));
    await loader.load(1);
    assert.equal(state.failed, true); assert.equal(state.token, null);
    await loader.load(1);
    assert.equal(state.failed, false); assert.equal(state.token, 'a'.repeat(64));
});

test('unmount cancellation prevents pending requests from changing the form', async () => {
    const request = pending(); const { loader, state } = fixture(() => request.promise);
    const a = loader.load(1); loader.cancel(); request.resolve(packet('late')); await a;
    assert.equal(state.token, null); assert.deepEqual(state.roles, []);
});
