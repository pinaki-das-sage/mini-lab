(async () => {
  const root = document.querySelector("#swagger-ui");
  const status = document.querySelector("#swagger-status");
  const selector = document.querySelector("#swagger-specification");
  const sessionStatus = document.querySelector("#swagger-session-status");
  const signIn = document.querySelector("#swagger-sign-in");
  const signInForm = document.querySelector("#swagger-sign-in-form");
  const signInError = document.querySelector("#swagger-sign-in-error");
  const specPrefix = new URL(root.dataset.specPrefix, window.location.href);
  const apiUrl = new URL("./ingestion/index.php/api", window.location.href);
  const appApiUrl = new URL("./api/index.php", window.location.href);
  const sessionUrl = new URL("./api/index.php/session", window.location.href);
  const documents = new Map();
  let selection = 0;

  function showSessionStatus(user) {
    sessionStatus.textContent = user
      ? "Signed in as " + user.username + " (" + user.role + ")."
      : "Not signed in.";
  }

  async function getSession() {
    const response = await fetch(sessionUrl, { credentials: "same-origin", cache: "no-store" });
    if (response.status === 401) {
      showSessionStatus(null);
      return null;
    }
    if (!response.ok) throw new Error("Could not check the session (HTTP " + response.status + ").");
    const session = await response.json();
    if (typeof session.csrf_token !== "string" || session.csrf_token === "" ||
        typeof session.user?.username !== "string" || typeof session.user?.role !== "string") {
      throw new Error("The session response was incomplete.");
    }
    showSessionStatus(session.user);
    return session;
  }

  function showSessionError() {
    sessionStatus.textContent = "Could not check sign-in status.";
  }

  function refreshSessionStatus() {
    getSession().catch(showSessionError);
  }

  signInForm.addEventListener("submit", async event => {
    event.preventDefault();
    const username = signInForm.elements.username;
    const password = signInForm.elements.password;
    const button = signInForm.querySelector('button[type="submit"]');
    signInError.textContent = "";
    button.disabled = true;
    try {
      const response = await fetch(sessionUrl, {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        redirect: "error",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ username: username.value, password: password.value }),
      });
      if (response.status === 401) {
        signInError.textContent = "Invalid username or password.";
        return;
      }
      if (!response.ok) throw new Error("Sign in failed (HTTP " + response.status + ").");
      if (await getSession() === null) {
        signInError.textContent = "Sign in succeeded, but the session could not be established.";
      } else {
        signIn.open = false;
        documents.clear();
        showSelected();
      }
    } catch (error) {
      signInError.textContent = "Could not sign in or check the session. Please try again.";
      showSessionError();
    } finally {
      password.value = "";
      button.disabled = false;
    }
  });

  refreshSessionStatus();
  window.addEventListener("pageshow", event => {
    if (event.persisted) refreshSessionStatus();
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
    plugins: [() => ({ components: { curl: () => null } })],
    requestInterceptor: async request => {
      const url = new URL(request.url, window.location.href);
      const method = (request.method ?? "GET").toUpperCase();
      const ingestionRequest = url.origin === apiUrl.origin &&
        (url.pathname === apiUrl.pathname || url.pathname.startsWith(apiUrl.pathname + "/"));
      const appApiRequest = url.origin === appApiUrl.origin &&
        (url.pathname === appApiUrl.pathname || url.pathname.startsWith(appApiUrl.pathname + "/"));
      if (ingestionRequest || appApiRequest) {
        request.userFetch = async (resource, options) => {
          const headers = new Headers(options?.headers || {});
          if (!["GET", "HEAD", "OPTIONS"].includes(method)) {
            const session = await getSession().catch(error => {
              showSessionError();
              throw error;
            });
            if (session !== null) headers.set("X-CSRF-Token", session.csrf_token);
          }
          const response = await fetch(resource, { ...options, headers, credentials: "same-origin", redirect: "error" });
          if (response.status === 401) showSessionStatus(null);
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

  async function showSelected() {
    const current = ++selection;
    const url = new URL(selector.value, window.location.href);
    status.textContent = "Loading the " + selector.selectedOptions[0].textContent + " specification…";
    try {
      const response = await fetchDocument(url);
      if (!response.ok) throw new Error("HTTP " + response.status);
      const document = await response.text();
      if (current !== selection) return;
      ui.errActions?.clear?.({ source: "resolver" });
      ui.specActions.updateUrl(url.href);
      ui.specActions.updateSpec(document);
      ui.specActions.updateLoadingStatus("success");
      status.textContent = "";
    } catch (error) {
      if (current === selection) {
        status.textContent = "Could not load the " + selector.selectedOptions[0].textContent +
          " specification (" + error.message + "). Sign in with an account that can read it.";
      }
    }
  }

  selector.addEventListener("change", showSelected);
  await showSelected();
})();
