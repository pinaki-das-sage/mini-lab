(() => {
  const root = document.querySelector("#swagger-ui");
  const selector = document.querySelector("#swagger-specification");
  const status = document.querySelector("#swagger-status");
  const source = document.querySelector("#swagger-source");
  const specPrefix = new URL(root.dataset.specPrefix, window.location.href);
  const documents = new Map();
  let selection = 0;

  function fetchDocument(url) {
    const key = new URL(url, window.location.href);
    key.hash = "";
    if (!documents.has(key.href)) {
      const request = fetch(key, { credentials: "same-origin" }).then(response => {
        if (!response.ok) documents.delete(key.href);
        return response;
      }).catch(error => {
        documents.delete(key.href);
        throw error;
      });
      documents.set(key.href, request);
    }
    return documents.get(key.href).then(response => response.clone());
  }

  if (typeof window.SwaggerUIBundle !== "function") {
    status.textContent = "Swagger UI could not load. The OpenAPI source is available below.";
    selector.addEventListener("change", () => { source.href = selector.value; });
    return;
  }

  const ui = window.SwaggerUIBundle({
    domNode: root,
    validatorUrl: null,
    withCredentials: true,
    displayRequestDuration: true,
    requestInterceptor(request) {
      const url = new URL(request.url, window.location.href);
      // Share the in-page cache with Swagger's reference resolver. API calls stay live.
      if (url.origin === specPrefix.origin && url.pathname.startsWith(specPrefix.pathname) &&
          !url.search && (request.method ?? "GET").toUpperCase() === "GET") {
        request.userFetch = async resource => {
          const response = await fetchDocument(resource);
          const headers = new Headers(response.headers);
          // The OpenAPI 3.1 resolver reads reference bodies as bytes.
          headers.delete("Content-Type");
          return new Response(response.body, { headers, status: response.status, statusText: response.statusText });
        };
      }
      return request;
    },
  });

  async function showSelected() {
    const current = ++selection;
    const url = new URL(selector.value, window.location.href).href;
    source.href = url;
    root.hidden = true;
    status.textContent = "Loading " + selector.selectedOptions[0].textContent + "…";
    try {
      const response = await fetchDocument(url);
      if (!response.ok) throw new Error("HTTP " + response.status);
      const document = await response.text();
      if (current !== selection) return;
      ui.errActions.clear({ source: "resolver" });
      ui.specActions.updateUrl(url);
      ui.specActions.updateSpec(document);
      ui.specActions.updateLoadingStatus("success");
      root.hidden = false;
      status.textContent = "";
    } catch (error) {
      if (current === selection) status.textContent = "Could not load the API specification (" + error.message + ").";
    }
  }

  selector.addEventListener("change", showSelected);
  showSelected();
})();
