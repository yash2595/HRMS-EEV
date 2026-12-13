const assert = require('node:assert/strict');
const test = require('node:test');
const { isRetryableRequestFailure, requestFailureReason } = require('../src/request-failure.cjs');

test('transient network, timeout, rate-limit and gateway errors are safe to retry', () => {
  for (const error of [
    new TypeError('fetch failed'),
    Object.assign(new Error('slow'), { name: 'TimeoutError' }),
    Object.assign(new Error('busy'), { status: 429 }),
    Object.assign(new Error('gateway'), { status: 502 }),
  ]) assert.equal(isRetryableRequestFailure(error), true);
});

test('retry messages describe the cause without surfacing raw fetch exceptions', () => {
  assert.equal(requestFailureReason(new TypeError('fetch failed')), 'the network connection was interrupted');
  assert.equal(requestFailureReason(Object.assign(new Error('busy'), { status: 429 })), 'the server is busy');
  assert.equal(requestFailureReason(Object.assign(new Error('gateway'), { status: 502 })), 'the HRMS is temporarily unavailable');
});
