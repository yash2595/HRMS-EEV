const assert = require('node:assert/strict');
const test = require('node:test');
const { resolvePortalUrl } = require('../src/portal-url.cjs');

test('portal URL uses only the configured HTTPS origin in a packaged build', () => {
  assert.equal(resolvePortalUrl('https://work.example.test/api/v1', { packaged: true }), 'https://work.example.test');
  assert.equal(resolvePortalUrl('http://work.example.test', { packaged: true }), null);
});

test('portal URL allows loopback HTTP only for local development', () => {
  assert.equal(resolvePortalUrl('http://127.0.0.1:8000/api', { packaged: false }), 'http://127.0.0.1:8000');
  assert.equal(resolvePortalUrl('http://127.0.0.1:8000', { packaged: true }), null);
  assert.equal(resolvePortalUrl('http://work.example.test', { packaged: false }), null);
});

test('portal URL rejects malformed or credential-bearing URLs', () => {
  assert.equal(resolvePortalUrl('not a URL', { packaged: false }), null);
  assert.equal(resolvePortalUrl('https://user:secret@work.example.test', { packaged: true }), null);
  assert.equal(resolvePortalUrl('https://work.example.test?token=secret', { packaged: true }), null);
});
