import assert from 'node:assert/strict';
import { createVendorQueue } from '../../../public/assets/export/ap/vendor-queue.js';

class Element {
  constructor() { this.dataset = {}; this.children = []; this.listeners = {}; this.disabled = false; }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = children; }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  click() { return this.listeners.click?.(); }
}
globalThis.document = { createElement: () => new Element() };
const elements = Object.fromEntries(['status', 'list', 'count'].map(name => [name, new Element()]));
const root = { dataset: { api: '/api', csrf: 'csrf-token', vendorSync: '1' },
  querySelector: selector => elements[selector.match(/vendor-(status|list|count)/)[1]] };
let synced = false, requests = 0, release;
const syncWait = new Promise(resolve => { release = resolve; });
globalThis.fetch = async (url, options) => {
  if (options.method === 'POST') {
    requests++;
    assert.equal(url, '/api/master_data/vendors/1/sync');
    assert.equal(options.headers['X-CSRF-Token'], 'csrf-token');
    await syncWait;
    synced = true;
    return { ok: true, json: async () => ({ data: { code: 'REAL-VENDOR-ID' } }) };
  }
  return { ok: true, json: async () => ({ data: [
    ...(!synced ? [{ id: 1, code: 'LOCAL', name: 'Relevant', source: 'oracle', can_sync: true }] : []),
    { id: 2, code: 'OTHER', name: 'Unrelated', source: 'oracle', can_sync: true },
    { id: 'remote', code: 'SYNCED', name: 'Synced', source: 'intacct', can_sync: false },
  ] }) };
};
let refreshes = 0;
const notices = [];
const queue = createVendorQueue(root, async () => [{ VENDOR_ID: 1 }, { VENDOR_ID: 1 }],
  message => notices.push(message), async () => { refreshes++; });
await queue.load();
assert.equal(elements.list.children.length, 1, 'Only one relevant local vendor is displayed');
const button = elements.list.children[0].children[1];
button.click(); button.click();
assert.equal(requests, 1, 'Duplicate sync requests are suppressed');
release();
await new Promise(resolve => setTimeout(resolve, 0));
assert.equal(elements.list.children.length, 0, 'Synchronized vendor disappears');
assert.equal(refreshes, 1, 'Bills are refreshed after synchronization');
assert.match(notices[0], /REAL-VENDOR-ID/);
synced = false;
root.dataset.vendorSync = '0';
await queue.load();
assert.equal(elements.list.children[0].children[1].disabled, true, 'Sync is disabled without vendor create permission');
console.log('Vendor queue relevance, CSRF, duplicate sync and refresh checks passed.');
