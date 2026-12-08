(() => {
  const searchInput = document.querySelector("[data-counsellor-search]");
  const counsellorCards = Array.from(document.querySelectorAll("[data-counsellor-card]"));
  const emptyState = document.querySelector("[data-counsellor-empty]");
  const resultCount = document.querySelector("[data-counsellor-count]");
  const bookingModal = document.querySelector("[data-booking-modal]");
  const bookingCounselorId = bookingModal ? bookingModal.querySelector("[data-booking-counselor-id]") : null;
  const selectedCounselor = bookingModal ? bookingModal.querySelector("[data-selected-counselor]") : null;
  const dateInput = bookingModal ? bookingModal.querySelector('input[name="appointment_date"]') : null;
  const closeButton = bookingModal ? bookingModal.querySelector("[data-close-booking]") : null;
  let lastBookingButton = null;

  const updateCounsellorSearch = () => {
    const searchTerm = String(searchInput ? searchInput.value : "").trim().toLocaleLowerCase();
    let visibleCount = 0;
    counsellorCards.forEach((card) => {
      const cardText = String(card.dataset.counsellorSearchValue || "").toLocaleLowerCase();
      const isVisible = cardText.includes(searchTerm);
      card.hidden = !isVisible;
      if (isVisible) visibleCount += 1;
    });

    if (emptyState) emptyState.hidden = visibleCount > 0;
    if (resultCount) {
      resultCount.textContent = `${visibleCount} approved ${visibleCount === 1 ? "counsellor" : "counsellors"}`;
    }
  };

  if (searchInput) {
    searchInput.addEventListener("input", updateCounsellorSearch);
    updateCounsellorSearch();
  }

  if (bookingModal && bookingCounselorId && selectedCounselor) {
    document.querySelectorAll("[data-book-appointment]").forEach((button) => {
      button.addEventListener("click", () => {
        lastBookingButton = button;
        bookingCounselorId.value = button.dataset.counselorId || "";
        selectedCounselor.textContent = button.dataset.counselorName || "Guidance Counsellor";
        if (typeof bookingModal.showModal === "function") {
          bookingModal.showModal();
          if (dateInput) dateInput.focus();
        }
      });
    });

    if (closeButton) closeButton.addEventListener("click", () => bookingModal.close());
    bookingModal.addEventListener("close", () => {
      if (lastBookingButton) lastBookingButton.focus();
    });
    bookingModal.addEventListener("click", (event) => {
      if (event.target === bookingModal) bookingModal.close();
    });

    if (bookingModal.dataset.openOnLoad === "true" && typeof bookingModal.showModal === "function") {
      bookingModal.showModal();
      if (dateInput) dateInput.focus();
    }
  }
})();
