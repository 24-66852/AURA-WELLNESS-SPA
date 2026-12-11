
document.addEventListener("DOMContentLoaded", function () {

    // Mobile navigation.
    const menuToggle = document.getElementById("menuToggle");
    const mainNav = document.getElementById("mainNav");

    if (menuToggle && mainNav) {

        menuToggle.addEventListener("click", function () {

            const isOpen = mainNav.classList.toggle("open");

            menuToggle.setAttribute(
                "aria-expanded",
                isOpen ? "true" : "false"
            );

            menuToggle.textContent = isOpen ? "✕" : "☰";

        });

    }


    // Spa soundscape selection.
    const soundOptions = document.querySelectorAll(".sound-option");
    const selectedSound = document.getElementById("selectedSound");

    soundOptions.forEach(option => {

        option.addEventListener("click", function () {

            soundOptions.forEach(item => {
                item.classList.remove("selected");
                item.setAttribute("aria-pressed", "false");
            });

            this.classList.add("selected");
            this.setAttribute("aria-pressed", "true");

            if (selectedSound) {
                selectedSound.textContent =
                    "Selected: " + this.dataset.sound;
            }

        });

    });

});
