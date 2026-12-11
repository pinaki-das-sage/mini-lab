// Library-independent analysis. Never infer time series from vendor totals.
export function buildSpendModel(data, { overview = false } = {}) {
  const ranked = [...data].sort((a, b) => b.amount - a.amount || a.vendor.localeCompare(b.vendor) || a.vendorId.localeCompare(b.vendorId));
  const total = ranked.reduce((sum, item) => sum + item.amount, 0);
  if (!Number.isFinite(total)) throw new Error("The combined vendor spend exceeds the supported numeric range.");
  let cumulative = 0;
  const vendors = ranked.map(item => {
    cumulative += item.amount;
    return { ...item, label: item.vendor + " (" + item.vendorId + ")", share: total ? item.amount / total * 100 : 0,
      cumulativeShare: total ? Math.min(100, cumulative / total * 100) : 0 };
  });
  const allocation = vendors.slice(0, 5).map(item => ({ label: item.label, amount: item.amount }));
  if (vendors.length > 5) allocation.push({ label: "Other vendors (" + (vendors.length - 5) + ")", amount: vendors.slice(5).reduce((sum, item) => sum + item.amount, 0) });
  return { vendors, total, ranking: overview ? vendors.slice(0, 5) : vendors, allocation,
    concentration: vendors.map((item, index) => ({ label: "#" + (index + 1) + " " + item.label, amount: item.cumulativeShare })) };
}
