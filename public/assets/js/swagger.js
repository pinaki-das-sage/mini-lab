(async () => {
  const root = document.querySelector("#swagger-ui");
  const status = document.querySelector("#swagger-status");
  const sessionStatus = document.querySelector("#swagger-session-status");
  const signIn = document.querySelector("#swagger-sign-in");
  const specUrl = new URL(root.dataset.specUrl, window.location.href);
  const specPrefix = new URL(root.dataset.specPrefix, window.location.href);
  const apiUrl = new URL("./ingestion/index.php/api", window.location.href);
  const sessionUrl = new URL("./api/index.php/session", window.location.href);
  const documents = new Map();

  const signInUrl = new URL("./login/index.php", window.location.href);
  signInUrl.searchParams.set("return_to", new URL("./swagger.html", window.location.href).pathname);
  signIn.href = signInUrl.href;

  function showSessionStatus(authenticated) {
    signIn.hidden = authenticated;
    sessionStatus.textContent = authenticated
      ? "Signed in. Try it out uses your existing session and permissions."
      : "Sign in to use Try it out. Documentation remains available without signing in.";
  }

  async function getSession() {
    const response = await fetch(sessionUrl, { credentials: "same-origin", cache: "no-store" });
    if (response.status === 401) {
      showSessionStatus(false);
      return null;
    }
    if (!response.ok) throw new Error("Could not check the session (HTTP " + response.status + ").");
    const session = await response.json();
    if (typeof session.csrf_token !== "string" || session.csrf_token === "") {
      throw new Error("The session response did not include a CSRF token.");
    }
    showSessionStatus(true);
    return session;
  }

  getSession().catch(() => {
    sessionStatus.textContent = "Could not check sign-in status. Sign in to test endpoints.";
    signIn.hidden = false;
  });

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
    status.textContent = "Swagger UI could not load.";
    return;
  }

  const ui = window.SwaggerUIBundle({
    domNode: root,
    validatorUrl: null,
    withCredentials: true,
    displayRequestDuration: true,
    showMutatedRequest: false,
    requestInterceptor: async request => {
      const url = new URL(request.url, window.location.href);
      const method = (request.method ?? "GET").toUpperCase();
      if (url.origin === apiUrl.origin &&
          (url.pathname === apiUrl.pathname || url.pathname.startsWith(apiUrl.pathname + "/")) &&
          !["GET", "HEAD", "OPTIONS"].includes(method)) {
        request.userFetch = async (resource, options) => {
          const session = await getSession();
          const headers = new Headers(options?.headers || {});
          if (session !== null) headers.set("X-CSRF-Token", session.csrf_token);
          const response = await fetch(resource, { ...options, headers, credentials: "same-origin", redirect: "error" });
          if (response.status === 401) showSessionStatus(false);
          return response;
        };
      }
      if (url.origin === specPrefix.origin && url.pathname.startsWith(specPrefix.pathname) && method === "GET") {
        request.userFetch = async resource => {
          const response = await fetchDocument(resource);
          const headers = new Headers(response.headers);
          headers.delete("Content-Type");
          return new Response(response.body, { headers, status: response.status, statusText: response.statusText });
        };
      }
      return request;
    },
  });

  try {
    const response = await fetchDocument(specUrl);
    if (!response.ok) throw new Error("HTTP " + response.status);
    const document = await response.text();
    ui.specActions.updateUrl(specUrl.href);
    ui.specActions.updateSpec(document);
    ui.specActions.updateLoadingStatus("success");
    status.textContent = "";
  } catch (error) {
    status.textContent = "Could not load the Ingestion API specification (" + error.message + ").";
  }
})();
