export function createVendorSource(source, vendor, status, selectedVendor, loadIntacct) {
  let localOptions = [...vendor.options];
  let intacctOptions = [];
  let request;

  function render() {
    const selected = selectedVendor();
    const mode = source.value;
    const local = localOptions.filter(option => option.value);
    const mappedIds = new Set(intacctOptions.filter(option => !option.disabled).map(option => option.value));
    const unmatched = mode === "both" ? local.filter(option => !mappedIds.has(option.value)) : local;
    const options = [new Option("All vendors", "")];
    if (mode !== "intacct") {
      const group = document.createElement("optgroup");
      group.label = "IntelliFlow DB";
      const entries = unmatched.map(option => option.cloneNode(true));
      if (mode === "both" && entries.length) {
        group.append(...entries);
        options.push(group);
      } else {
        options.push(...entries);
      }
    }
    if (mode !== "local" && intacctOptions.length) {
      const entries = intacctOptions.map(option => option.cloneNode(true));
      if (mode === "both") {
        const group = document.createElement("optgroup");
        group.label = "Sage Intacct";
        group.append(...entries);
        options.push(group);
      } else {
        options.push(...entries);
      }
    }
    if (selected && !(mode !== "intacct" && unmatched.some(option => option.value === selected))
        && !(mode !== "local" && mappedIds.has(selected))) {
      const name = localOptions.find(option => option.value === selected)?.textContent ?? selected;
      options.push(new Option(name + " (current filter)", selected));
    }
    vendor.replaceChildren(...options);
    vendor.value = selected;
    vendor.disabled = mode === "intacct" && Boolean(request);
  }

  function message(value, error = false) {
    status.textContent = value;
    status.dataset.error = String(error);
    status.hidden = !value;
  }

  async function refresh() {
    request?.abort();
    request = null;
    if (source.value === "local") {
      message("");
      render();
      return;
    }
    request = new AbortController();
    const { signal } = request;
    message("Loading Sage Intacct vendors?");
    render();
    try {
      const vendors = await loadIntacct(signal);
      if (signal.aborted) return;
      intacctOptions = vendors.map(({ vendorId, name, code }) => {
        const label = name && code ? name + " (" + code + ")" : name || code;
        const option = new Option(label + (vendorId === null ? " ? no IntelliFlow mapping" : ""), vendorId ?? "");
        option.disabled = vendorId === null;
        return option;
      });
      message(vendors.some(row => row.vendorId !== null)
        ? "Choose a vendor to filter IntelliFlow bills."
        : "No Sage Intacct vendors match an IntelliFlow vendor.");
    } catch (error) {
      if (!signal.aborted) {
        const hasCatalog = intacctOptions.length > 0;
        if (source.value === "intacct" && !hasCatalog) source.value = "local";
        const fallback = hasCatalog ? " Showing the last loaded Sage Intacct list." : " IntelliFlow DB vendors are available.";
        message(error.message + fallback, true);
      }
    } finally {
      if (!signal.aborted) {
        request = null;
        render();
      }
    }
  }

  source.addEventListener("change", refresh);
  return {
    update() {
      localOptions = [...vendor.options];
      render();
    },
    refresh,
  };
}
