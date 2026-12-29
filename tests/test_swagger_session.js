'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const elements = Object.fromEntries([
  'swagger-status', 'swagger-session-status', 'swagger-sign-in', 'swagger-sign-in-error',
].map(id => [id, { textContent: '', hidden: false }]));
elements['swagger-ui'] = {
  dataset: { specPrefix: './docs/index.php/spec/' },
};
elements['swagger-specification'] = {
  value: './docs/index.php/spec/ingestion/openapi.yaml',
  selectedOptions: [{ textContent: 'Ingestion' }],
  addEventListener() {},
};
let submit;
const button = { disabled: false };
const form = elements['swagger-sign-in-form'] = {
  elements: { username: { value: '' }, password: { value: '' } },
  querySelector: () => button,
  addEventListener: (_, listener) => { submit = listener; },
};
let user = null;
let csrfSeen = false;
let swaggerConfig;
const sessionUrl = 'http://example.test/qa/api/index.php/session';
const usersUrl = 'http://example.test/qa/api/index.php/users';
const masterDataUrl = 'http://example.test/qa/api/index.php/master_data/vendors';
const ingestionUrl = 'http://example.test/qa/ingestion/index.php/api/uploads';

async function fetchMock(resource, options = {}) {
  const url = String(resource);
  if (url === sessionUrl && options.method === 'POST') {
    const body = JSON.parse(options.body);
    if (body.password !== 'valid') return new Response('{}', { status: 401 });
    user = { username: body.username, role: body.username === 'admin' ? 'admin' : 'non-admin' };
    return new Response('{}');
  }
  if (url === sessionUrl) {
    return user
      ? new Response(JSON.stringify({ user, csrf_token: 'test-csrf' }))
      : new Response('{}', { status: 401 });
  }
  if (url === usersUrl || url === ingestionUrl || url === masterDataUrl) {
    assert.equal(options.credentials, 'same-origin');
    if (options.method === 'POST') csrfSeen = options.headers.get('X-CSRF-Token') === 'test-csrf';
    return new Response('{}', { status: url === usersUrl && user.role !== 'admin' ? 403 : 200 });
  }
  if (url.includes('/docs/index.php/spec/')) return new Response('openapi: 3.1.0');
  throw new Error('Unexpected request URL: ' + url);
}

const windowMock = {
  location: { href: 'http://example.test/qa/swagger.html' },
  addEventListener() {},
  SwaggerUIBundle: config => {
    swaggerConfig = config;
    return { specActions: { updateUrl() {}, updateSpec() {}, updateLoadingStatus() {} } };
  },
};

async function signIn(username, password) {
  form.elements.username.value = username;
  form.elements.password.value = password;
  await submit({ preventDefault() {} });
  assert.equal(form.elements.password.value, '');
}

async function main() {
  const script = fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'js', 'swagger.js'), 'utf8');
  await vm.runInNewContext(script, {
    window: windowMock, document: { querySelector: selector => elements[selector.slice(1)] },
    URL, Headers, Response, fetch: fetchMock, Map, Error,
  });
  assert.equal(elements['swagger-sign-in'].hidden, false);
  await signIn('admin', 'invalid');
  assert.equal(elements['swagger-sign-in-error'].textContent, 'Invalid username or password.');
  await signIn('admin', 'valid');
  assert.equal(elements['swagger-session-status'].textContent, 'Signed in as admin (admin).');
  assert.equal(elements['swagger-sign-in'].hidden, false);
  const post = await swaggerConfig.requestInterceptor({ url: usersUrl, method: 'POST' });
  assert.equal((await post.userFetch(usersUrl, { method: 'POST' })).status, 200);
  assert.equal(csrfSeen, true);
  await signIn('employee', 'valid');
  const getUsers = await swaggerConfig.requestInterceptor({ url: usersUrl, method: 'GET' });
  assert.equal((await getUsers.userFetch(usersUrl, { method: 'GET' })).status, 403);
  const postUpload = await swaggerConfig.requestInterceptor({ url: ingestionUrl, method: 'POST' });
  csrfSeen = false;
  assert.equal((await postUpload.userFetch(ingestionUrl, { method: 'POST' })).status, 200);
  assert.equal(csrfSeen, true);
  const postVendor = await swaggerConfig.requestInterceptor({ url: masterDataUrl, method: 'POST' });
  csrfSeen = false;
  assert.equal((await postVendor.userFetch(masterDataUrl, { method: 'POST' })).status, 200);
  assert.equal(csrfSeen, true);
  assert.equal(swaggerConfig.plugins[0]().components.curl(), null);
  console.log('Swagger account switching and CSRF checks passed.');
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
