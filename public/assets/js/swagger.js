(async () => {
  const root = document.querySelector("#swagger-ui");
  const selector = document.querySelector("#swagger-specification");
  const status = document.querySelector("#swagger-status");
  const source = document.querySelector("#swagger-source");
  const signIn = document.querySelector("#swagger-sign-in");
  const specPrefix = new URL(root.dataset.specPrefix, window.location.href);
  const apiUrl = new URL("./api/index.php/", window.location.href);
  const sessionUrl = new URL("session", apiUrl);
  const fetchOptions = { credentials: "same-origin", redirect: "error" };
  const documents = new Map();
  let selection = 0;

  function isSpec(url) {
    return url.origin === specPrefix.origin && url.pathname.startsWith(specPrefix.pathname) && !url.search;
  }

  status.textContent = "Checking API documentation access…";
  try {
    const response = await fetch(new URL("../catalog", specPrefix), fetchOptions);
    if (response.status === 401) {
      signIn.hidden = false;
      status.textContent = "Sign in to view the API documentation.";
      return;
    }
    if (response.status === 403) {
      status.textContent = "API documentation requires a corresponding read permission.";
      return;
    }
    if (!response.ok) throw new Error("HTTP " + response.status);
    const catalog = await response.json();
    const selected = new URLSearchParams(window.location.search).get("spec");
    if (selected !== null && !Object.hasOwn(catalog, selected)) {
      status.textContent = "The requested API specification is unavailable.";
      return;
    }
    for (const [id, spec] of Object.entries(catalog)) {
      const url = new URL(spec.file, specPrefix);
      if (!isSpec(url) || url.hash) throw new Error("Invalid specification URL");
      selector.add(new Option(spec.label, url.pathname, false, id === selected));
    }
    selector.disabled = false;
    source.href = selector.value;
    source.hidden = false;
  } catch (error) {
    status.textContent = "Could not load the API specification catalog (" + error.message + ").";
    return;
  }

  function fetchDocument(url) {
    const key = new URL(url, window.location.href);
    key.hash = "";
    if (!isSpec(key)) throw new Error("The specification reference is outside IntelliFlow Hub.");
    if (!documents.has(key.href)) {
      const request = fetch(key, fetchOptions).then(response => {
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
    showMutatedRequest: false,
    displayRequestDuration: true,
    async requestInterceptor(request) {
      const url = new URL(request.url, window.location.href);
      const method = (request.method ?? "GET").toUpperCase();
      Object.assign(request, fetchOptions);
      // Share the in-page cache with Swagger's reference resolver. API calls stay live.
      if (isSpec(url) && method === "GET") {
        request.userFetch = async resource => {
          const response = await fetchDocument(resource);
          const headers = new Headers(response.headers);
          // The OpenAPI 3.1 resolver reads reference bodies as bytes.
          headers.delete("Content-Type");
          return new Response(response.body, { headers, status: response.status, statusText: response.statusText });
        };
        return request;
      }
      if (url.origin !== apiUrl.origin || !url.pathname.startsWith(apiUrl.pathname)) {
        throw new Error("Swagger can only send requests to the IntelliFlow Hub API.");
      }
      if (["POST", "PUT", "PATCH", "DELETE"].includes(method)
          && !(method === "POST" && url.pathname.replace(/\/$/, "") === sessionUrl.pathname)) {
        const response = await fetch(sessionUrl, { ...fetchOptions, cache: "no-store" });
        if (!response.ok) throw new Error("Could not verify the session. Sign in again and retry.");
        const { csrf_token: token } = await response.json();
        if (typeof token !== "string" || token === "") throw new Error("The session did not provide a CSRF token.");
        const headers = new Headers(request.headers);
        headers.set("X-CSRF-Token", token);
        return { ...request, headers: Object.fromEntries(headers) };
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
