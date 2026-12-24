import { money, statusLabels } from "./chart-data.js";

const text = (tag, value) => Object.assign(document.createElement(tag), { textContent: value });

export function createInvoiceDetails(dialog, fetchInvoice, previewUrl) {
  const title = dialog.querySelector("h2");
  const content = dialog.querySelector("#ap-detail-body");
  let request;
  dialog.addEventListener("close", () => request?.abort());

  return async id => {
    request?.abort();
    request = new AbortController();
    const signal = request.signal;
    title.textContent = "Bill details";
    const message = text("p", "Loading bill details…");
    message.setAttribute("role", "status");
    content.replaceChildren(message);
    if (!dialog.open) dialog.showModal();
    try {
      const { invoice, items, history, attentionReasons = [] } = await fetchInvoice(id, signal);
      if (signal.aborted) return;
      title.textContent = "Bill " + invoice.INVOICE_NUMBER;
      const meta = document.createElement("dl");
      const currency = invoice.CURRENCY_CODE;
      for (const [label, value] of [
        ["Vendor", invoice.VENDOR_NAME], ["Bill date", invoice.INVOICE_DATE], ["Due date", invoice.DUE_DATE],
        ["Status", statusLabels[invoice.STATUS]], ["Reference", invoice.EXTERNAL_REFERENCE],
        ["Source document", invoice.SOURCE_FILENAME], ["Subtotal", money(invoice.SUBTOTAL_AMOUNT, currency)],
        ["Tax", money(invoice.TAX_AMOUNT, currency)], ["Amount", money(invoice.TOTAL_AMOUNT, currency)],
        ["Ready for export", Number(invoice.READY_FOR_EXPORT) ? "Yes" : "No"],
        ["Attention required", Number(invoice.HAS_EXCEPTION) ? "Yes" : "No"],
        ["Intacct bill ID", invoice.INTACCT_BILL_ID], ["Exported at", invoice.EXPORTED_AT],
      ]) {
        const field = document.createElement("div");
        field.append(text("dt", label), text("dd", value ?? "—"));
        meta.append(field);
      }
      const lines = document.createElement("section");
      lines.append(text("h3", "Bill line items"));
      if (items.length) {
        const table = document.createElement("table");
        for (const label of ["Line", "Description", "GL account", "Quantity", "Unit price", "Line value"]) {
          const header = text("th", label);
          header.scope = "col";
          (table.tHead?.rows[0] ?? table.createTHead().insertRow()).append(header);
        }
        const body = table.createTBody();
        for (const item of items) {
          const row = body.insertRow();
          const account = item.ACCOUNT_NUMBER ? item.ACCOUNT_NUMBER + " " + item.ACCOUNT_NAME : "Unassigned";
          for (const value of [item.LINE_NUMBER, item.DESCRIPTION, account, item.QUANTITY,
            money(item.UNIT_PRICE, currency), money(item.LINE_AMOUNT, currency)]) {
            row.insertCell().textContent = value;
          }
        }
        const scroll = document.createElement("div");
        scroll.className = "ap-table-scroll";
        scroll.tabIndex = 0;
        scroll.setAttribute("role", "region");
        scroll.setAttribute("aria-label", "Invoice line items");
        scroll.append(table);
        lines.append(scroll);
      } else lines.append(text("p", "No line items recorded."));
      const approvals = document.createElement("section");
      approvals.append(text("h3", "Activity and comments"));
      if (history.length) {
        const list = document.createElement("ol");
        for (const item of history) {
          const label = (statusLabels[item.ACTION_TYPE] ?? item.ACTION_TYPE) + " · Level " + item.APPROVAL_LEVEL;
          const event = document.createElement("li");
          event.append(text("strong", label), text("p", item.ACTED_BY + " · " + item.ACTED_AT));
          if (item.COMMENTS) event.append(text("p", item.COMMENTS));
          list.append(event);
        }
        approvals.append(list);
      } else approvals.append(text("p", "No approval events recorded."));
      const attention = document.createElement("section");
      attention.append(text("h3", "What needs attention"));
      if (attentionReasons.length) {
        const list = document.createElement("ul");
        attentionReasons.forEach(reason => list.append(text("li", reason)));
        attention.append(list);
      } else attention.append(text("p", "No issues were detected by the current dashboard checks."));
      content.replaceChildren(meta, attention, lines, approvals);
      if (previewUrl && invoice.STATUS === "APPROVED" && !invoice.INTACCT_BILL_ID && !invoice.EXPORTED_AT) {
        const link = text("a", "Preview Intacct JSON");
        link.href = previewUrl(id);
        content.prepend(link);
      }
    } catch (error) {
      if (!signal.aborted) message.textContent = error.message;
    }
  };
}
