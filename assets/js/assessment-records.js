(() => {
  const tabs = Array.from(document.querySelectorAll(".assessment-risk-tabs [data-assessment-tab]"));
  const grid = document.querySelector(".assessment-record-grid");
  if (!tabs.length || !grid) return;

  const cards = Array.from(grid.querySelectorAll(".assessment-record-card[data-high-risk]"));
  const emptyState = grid.querySelector("[data-assessment-empty]");
  const validTabs = new Set(["all", "high_risk"]);

  const applyTab = (requestedTab) => {
    const activeTab = validTabs.has(requestedTab) ? requestedTab : "all";
    let visibleCount = 0;

    tabs.forEach((tab) => {
      const isActive = tab.dataset.assessmentTab === activeTab;
      tab.classList.toggle("active", isActive);
      if (isActive) {
        tab.setAttribute("aria-current", "page");
      } else {
        tab.removeAttribute("aria-current");
      }
    });

    cards.forEach((card) => {
      const isVisible = activeTab === "all" || card.dataset.highRisk === "true";
      card.hidden = !isVisible;
      if (isVisible) visibleCount += 1;
    });

    if (emptyState) emptyState.hidden = visibleCount > 0;
  };

  tabs.forEach((tab) => {
    tab.addEventListener("click", (event) => {
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();

      const destination = new URL(tab.href, window.location.href);
      window.history.pushState(null, "", destination);
      applyTab(tab.dataset.assessmentTab);
    });
  });

  window.addEventListener("popstate", () => {
    applyTab(new URLSearchParams(window.location.search).get("tab"));
  });

  applyTab(new URLSearchParams(window.location.search).get("tab"));
})();
