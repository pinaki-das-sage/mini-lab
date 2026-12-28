// Use Master Data's existing authenticated and CSRF-protected vendor operations.
export function createVendorQueue(root, loadCandidates, notify, refreshBills) {
  const status = root.querySelector('[data-vendor-status]');
  const list = root.querySelector('[data-vendor-list]');
  const count = root.querySelector('[data-vendor-count]');
  const pending = new Set();
  let request;

  async function api(path, options = {}) {
    const headers = { Accept: 'application/json' };
    if (options.method === 'POST') {
      headers['Content-Type'] = 'application/json';
      headers['X-CSRF-Token'] = root.dataset.csrf;
    }
    const response = await fetch(root.dataset.api + '/master_data' + path,
      { credentials: 'same-origin', ...options, headers });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || 'Master Data request failed.');
    return data;
  }

  async function sync(vendor, control) {
    const id = String(vendor.id);
    if (pending.has(id)) return;
    pending.add(id);
    control.disabled = true;
    try {
      const result = await api('/vendors/' + encodeURIComponent(id) + '/sync', { method: 'POST', body: '{}' });
      if (!result.data?.code) throw new Error('Synchronization returned no Intacct vendor ID. Refresh to reconcile.');
      await Promise.all([load(), refreshBills()]);
      notify('Vendor synchronized with Intacct: ' + result.data.code);
    } catch (error) {
      status.textContent = error.message;
      status.dataset.error = 'true';
      notify(error.message);
    } finally {
      pending.delete(id);
      control.disabled = false;
    }
  }

  async function load() {
    request?.abort();
    request = new AbortController();
    const { signal } = request;
    status.textContent = 'Loading vendors…';
    status.dataset.error = 'false';
    try {
      // Listing can reconcile existing Intacct vendors, so load Oracle candidates afterwards.
      const result = await api('/vendors', { signal });
      if (result.warning) throw new Error(result.warning);
      const candidates = await loadCandidates(signal);
      if (signal.aborted) return;
      const relevant = new Set(candidates.map(bill => String(bill.VENDOR_ID)));
      const vendors = result.data.filter(v => v.source === 'oracle' && relevant.has(String(v.id)));
      count.textContent = '(' + vendors.length + ')';
      status.textContent = vendors.length ? vendors.length + (vendors.length === 1 ? ' vendor needs synchronization.' : ' vendors need synchronization.') : 'No vendors are waiting for synchronization.';
      list.replaceChildren(...vendors.map(vendor => {
        const row = document.createElement('li');
        row.className = 'ap-panel ap-row';
        const details = document.createElement('div');
        const title = document.createElement('h3'); title.textContent = vendor.name;
        const code = document.createElement('p'); code.textContent = 'Vendor code: ' + vendor.code;
        details.append(title, code);
        const action = document.createElement('button');
        action.type = 'button'; action.textContent = 'Sync with Intacct';
        action.disabled = !vendor.can_sync || root.dataset.vendorSync !== '1' || pending.has(String(vendor.id));
        if (!vendor.can_sync) action.title = 'Resolve this vendor in Master Data before synchronizing.';
        action.addEventListener('click', () => sync(vendor, action));
        row.append(details, action);
        return row;
      }));
    } catch (error) {
      if (!signal.aborted) { list.replaceChildren(); count.textContent = ''; status.textContent = error.message; status.dataset.error = 'true'; }
    }
  }
  return { load };
}
