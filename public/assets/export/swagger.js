const root = document.querySelector("#export-swagger");
if (typeof window.SwaggerUIBundle !== "function") {
  root.textContent = "Swagger UI could not load. ";
  const link = document.createElement("a");
  link.href = root.dataset.spec;
  link.textContent = "Open the Export OpenAPI specification";
  root.append(link);
} else {
  window.SwaggerUIBundle({
    domNode: root,
    url: root.dataset.spec,
    validatorUrl: null,
    withCredentials: true,
    displayRequestDuration: true,
  });
}
