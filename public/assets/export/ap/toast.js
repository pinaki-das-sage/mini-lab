export function createToast(container, text, announcement, closeButton) {
  let timer;

  function dismiss() {
    clearTimeout(timer);
    container.hidden = true;
    announcement.textContent = "";
  }

  closeButton.addEventListener("click", dismiss);
  return message => {
    if (!message || (!container.hidden && text.textContent === message)) return;
    clearTimeout(timer);
    text.textContent = message;
    announcement.textContent = message;
    container.hidden = false;
    timer = setTimeout(dismiss, 3000);
  };
}
