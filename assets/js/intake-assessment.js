(() => {
  const form = document.querySelector("[data-intake-wizard]");
  if (!form) return;

  const panels = Array.from(form.querySelectorAll("[data-assessment-step]"));
  const previousButton = form.querySelector("[data-previous-step]");
  const nextButton = form.querySelector("[data-next-step]");
  const submitButton = form.querySelector("[data-submit-assessment]");
  const stepInput = form.querySelector("[data-current-step-input]");
  const stepLabel = form.querySelector("[data-step-label]");
  const progressTrack = form.querySelector("[data-progress-track]");
  const progressFill = form.querySelector("[data-progress-fill]");
  const stepIndicators = Array.from(form.querySelectorAll("[data-step-indicator]"));
  const consentCheckbox = form.querySelector("[data-consent-checkbox]");
  const consentWarning = form.querySelector("[data-consent-warning]");
  const baselineSlider = form.querySelector("[data-baseline-slider]");
  const baselineOutput = form.querySelector("[data-baseline-output]");
  let currentStep = Math.max(1, Math.min(6, Number(form.dataset.currentStep) || 1));

  const setStep = (step) => {
    currentStep = Math.max(1, Math.min(6, step));
    panels.forEach((panel) => {
      const active = Number(panel.dataset.assessmentStep) === currentStep;
      panel.hidden = !active;
    });
    if (stepInput) stepInput.value = String(currentStep);
    if (stepLabel) stepLabel.textContent = `Step ${currentStep} of 6`;
    if (progressTrack) progressTrack.setAttribute("aria-valuenow", String(currentStep));
    if (progressFill) progressFill.style.width = `${(currentStep / 6) * 100}%`;
    stepIndicators.forEach((indicator) => {
      const stepNumber = Number(indicator.dataset.stepIndicator);
      const stepItem = indicator.closest("li");
      if (stepItem) {
        stepItem.classList.toggle("is-current", stepNumber === currentStep);
        stepItem.classList.toggle("is-complete", stepNumber < currentStep);
      }
      if (stepNumber === currentStep) indicator.setAttribute("aria-current", "step");
      else indicator.removeAttribute("aria-current");
    });
    if (previousButton) previousButton.hidden = currentStep === 1;
    if (nextButton) nextButton.hidden = currentStep === 6;
    if (submitButton) submitButton.hidden = currentStep !== 6;
  };

  const showConsentError = () => {
    if (consentCheckbox && !consentCheckbox.checked) {
      setStep(1);
      if (consentWarning) {
        consentWarning.hidden = false;
        consentWarning.scrollIntoView({ behavior: "smooth", block: "center" });
      }
      consentCheckbox.focus({ preventScroll: true });
      return true;
    }
    if (consentWarning) consentWarning.hidden = true;
    return false;
  };

  const navigateToStep = (step) => {
    if (step > 1 && showConsentError()) return;
    setStep(step);
    form.scrollIntoView({ behavior: "smooth", block: "start" });
  };

  if (previousButton) {
    previousButton.addEventListener("click", () => navigateToStep(currentStep - 1));
  }
  if (nextButton) {
    nextButton.addEventListener("click", () => navigateToStep(currentStep + 1));
  }
  stepIndicators.forEach((indicator) => {
    indicator.addEventListener("click", () => {
      navigateToStep(Number(indicator.dataset.stepIndicator));
    });
  });
  if (consentCheckbox) {
    consentCheckbox.addEventListener("change", () => {
      if (consentWarning) consentWarning.hidden = true;
    });
  }
  if (baselineSlider && baselineOutput) {
    baselineSlider.addEventListener("input", () => {
      baselineOutput.value = baselineSlider.value;
      baselineOutput.textContent = baselineSlider.value;
    });
  }

  form.addEventListener("submit", (event) => {
    const action = event.submitter ? event.submitter.value : "";
    if (showConsentError()) {
      event.preventDefault();
      return;
    }
    if (action !== "submit") return;

    const incompleteField = Array.from(form.querySelectorAll("[data-final-required]")).find((field) => {
      return !String(field.value || "").trim();
    });
    if (incompleteField) {
      event.preventDefault();
      const panel = incompleteField.closest("[data-assessment-step]");
      if (panel) setStep(Number(panel.dataset.assessmentStep));
      incompleteField.focus();
      incompleteField.setCustomValidity(`${incompleteField.dataset.finalRequired} is required.`);
      incompleteField.reportValidity();
      incompleteField.addEventListener("input", () => incompleteField.setCustomValidity(""), { once: true });
    }
  });

  setStep(currentStep);
})();
