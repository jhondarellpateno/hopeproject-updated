(() => {
  const search = document.querySelector("[data-user-search]");
  const role = document.getElementById("user-role-filter");
  const cards = Array.from(document.querySelectorAll(".portal-card[data-user-name]"));

  if (search && cards.length > 0) {
    const applyFilters = () => {
      const query = search.value.trim().toLowerCase();
      const selectedRole = role ? role.value.toLowerCase() : "";

      cards.forEach((card) => {
        const searchMatches = [
          card.dataset.userName || "",
          card.dataset.userEmail || "",
          card.dataset.userRole || "",
        ].some((value) => value.toLowerCase().includes(query));
        const roleMatches = !selectedRole || (card.dataset.userRole || "").toLowerCase() === selectedRole;
        card.hidden = !(searchMatches && roleMatches);
      });
    };

    search.addEventListener("input", applyFilters);
    if (role) role.addEventListener("change", applyFilters);
    applyFilters();
  }

  const dialog = document.getElementById("add-user-dialog");
  const openButton = document.getElementById("open-add-user");
  if (!dialog || !openButton) return;

  openButton.addEventListener("click", () => dialog.showModal());
  document.querySelectorAll("[data-close-add-user]").forEach((button) => {
    button.addEventListener("click", () => dialog.close());
  });
  dialog.addEventListener("click", (event) => {
    if (event.target === dialog) dialog.close();
  });
  if (dialog.dataset.reopen === "true") dialog.showModal();
})();
