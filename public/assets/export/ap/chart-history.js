// Undo only the fields changed by a chart; unrelated global filters are preserved.
export function createChartHistory(keys) {
  const stacks = new Map();
  function current(kind, state) {
    const entry = stacks.get(kind)?.at(-1);
    return entry && Object.keys(entry.after).every(key => state[key] === entry.after[key]) ? entry : null;
  }
  return {
    record(kind, before, after) {
      const changed = keys.filter(key => before[key] !== after[key]);
      if (!changed.length) return;
      const stack = stacks.get(kind) ?? [];
      stack.push({ before: Object.fromEntries(changed.map(key => [key, before[key]])),
        after: Object.fromEntries(changed.map(key => [key, after[key]])) });
      if (stack.length > 50) stack.shift();
      stacks.set(kind, stack);
    },
    canGoBack(kind, state) { return Boolean(current(kind, state)); },
    back(kind, state) {
      const entry = current(kind, state);
      if (!entry) return null;
      stacks.get(kind).pop();
      return { ...entry.before };
    },
    clear() { stacks.clear(); },
  };
}
