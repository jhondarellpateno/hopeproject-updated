(() => {
  const form = document.querySelector("[data-assessment-form]");
  if (!form) return;
  const consentCheckbox = form.querySelector("[data-consent-checkbox]");
  const consentWarning = form.querySelector("[data-consent-warning]");
  form.addEventListener("submit", (event) => {
    if (consentCheckbox && !consentCheckbox.checked) {
      event.preventDefault();
      if (consentWarning) {
        consentWarning.hidden = false;
        consentWarning.scrollIntoView({ behavior: "smooth", block: "center" });
      }
      consentCheckbox.focus({ preventScroll: true });
      return;
    }
    if (consentWarning) consentWarning.hidden = true;
  });
  if (consentCheckbox) {
    consentCheckbox.addEventListener("change", () => {
      if (consentWarning) consentWarning.hidden = true;
    });
  }
})();
