document.addEventListener("DOMContentLoaded", () => {
  const searchInput = document.querySelector(".search1");
  if (!searchInput) return;

  const records = document.querySelectorAll(".reportprofile, .appointmentprofile");
  searchInput.addEventListener("input", () => {
    const query = searchInput.value.trim().toLocaleLowerCase();
    records.forEach((record) => {
      record.style.display = record.textContent.toLocaleLowerCase().includes(query) ? "" : "none";
    });
  });
});
