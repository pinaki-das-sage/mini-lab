export const vendorChartLibraries = {
  echarts: { label: "Apache ECharts", global: "echarts", url: "https://cdn.jsdelivr.net/npm/echarts@5.6.0/dist/echarts.min.js" },
  chartjs: { label: "Chart.js", global: "Chart", url: "https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js" },
};

const scripts = new Map();

export function loadChartLibrary(library) {
  if (scripts.has(library.url)) return scripts.get(library.url);
  const script = document.createElement("script");
  script.src = library.url;
  const pending = new Promise((resolve, reject) => {
    function fail() {
      clearTimeout(timer);
      script.remove();
      reject(new Error(library.label + " could not load. Try again or choose another engine."));
    }
    const timer = setTimeout(fail, 10000);
    script.onerror = fail;
    script.onload = () => {
      if (globalThis[library.global]) {
        clearTimeout(timer);
        resolve();
      } else fail();
    };
    document.head.append(script);
  }).catch(error => {
    scripts.delete(library.url);
    throw error;
  });
  scripts.set(library.url, pending);
  return pending;
}
