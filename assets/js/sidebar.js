(() => {
  const sidebar = document.querySelector(".sidebar");
  if (!sidebar) return;

  const toggle = document.querySelector("[data-sidebar-toggle]");
  const hoverTrigger = document.createElement("div");
  hoverTrigger.className = "sidebar-hover-trigger";
  hoverTrigger.setAttribute("aria-hidden", "true");
  document.body.appendChild(hoverTrigger);

  let pinnedOpen = true;
  let edgeOpen = false;
  const updateSidebar = () => {
    document.body.classList.toggle("sidebar-hidden", !pinnedOpen && !edgeOpen);
    if (toggle) {
      toggle.setAttribute("aria-expanded", String(pinnedOpen || edgeOpen));
    }
  };

  if (toggle) {
    toggle.addEventListener("click", () => {
      pinnedOpen = !pinnedOpen;
      edgeOpen = false;
      updateSidebar();
    });
  }

  document.addEventListener("pointermove", (event) => {
    if (pinnedOpen) return;
    edgeOpen = event.clientX <= 20 || sidebar.matches(":hover");
    updateSidebar();
  });

  sidebar.addEventListener("pointerleave", (event) => {
    if (!pinnedOpen && event.clientX > 20) {
      edgeOpen = false;
      updateSidebar();
    }
  });
})();
