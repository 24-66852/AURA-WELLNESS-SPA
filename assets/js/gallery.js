
document.addEventListener("DOMContentLoaded", function () {

    // =====================================
    // GALLERY ELEMENTS
    // =====================================

    const filterButtons = document.querySelectorAll(".filter-btn");
    const galleryCards = Array.from(
        document.querySelectorAll(".gallery-card")
    );

    const emptyMessage = document.getElementById("emptyMessage");


    // =====================================
    // CATEGORY FILTER
    // =====================================

    filterButtons.forEach(function (button) {

        button.addEventListener("click", function () {

            const selectedCategory = this.dataset.filter;

            filterButtons.forEach(function (btn) {
                btn.classList.remove("active");
            });

            this.classList.add("active");

            let visibleCount = 0;

            galleryCards.forEach(function (card) {

                const category = card.dataset.category;

                const shouldShow =
                    selectedCategory === "all" ||
                    category === selectedCategory;

                card.classList.toggle("hidden", !shouldShow);

                if (shouldShow) {
                    visibleCount++;
                }

            });

            if (emptyMessage) {
                emptyMessage.style.display =
                    visibleCount === 0 ? "block" : "none";
            }

        });

    });


    // =====================================
    // LIGHTBOX ELEMENTS
    // =====================================

    const lightbox = document.getElementById("lightbox");
    const lightboxImage = document.getElementById("lightboxImage");
    const lightboxTitle = document.getElementById("lightboxTitle");

    const closeButton = document.getElementById("lightboxClose");
    const previousButton = document.getElementById("previousImage");
    const nextButton = document.getElementById("nextImage");

    let currentIndex = 0;
    let visibleCards = [];


    // =====================================
    // GET VISIBLE IMAGES
    // =====================================

    function getVisibleCards() {

        return galleryCards.filter(function (card) {
            return !card.classList.contains("hidden");
        });

    }


    // =====================================
    // DISPLAY IMAGE
    // =====================================

    function showImage(index) {

        visibleCards = getVisibleCards();

        if (visibleCards.length === 0) return;

        if (index < 0) {
            index = visibleCards.length - 1;
        }

        if (index >= visibleCards.length) {
            index = 0;
        }

        currentIndex = index;

        const card = visibleCards[currentIndex];

        const image = card.querySelector("img");
        const title = card.querySelector(".image-label");

        lightboxImage.src = image.src;
        lightboxImage.alt = image.alt;

        lightboxTitle.textContent = title
            ? title.textContent.trim()
            : image.alt;

    }


    // =====================================
    // OPEN LIGHTBOX
    // =====================================

    function openLightbox(card) {

        visibleCards = getVisibleCards();

        currentIndex = visibleCards.indexOf(card);

        if (currentIndex < 0) return;

        showImage(currentIndex);

        lightbox.classList.add("show");
        lightbox.setAttribute("aria-hidden", "false");

        document.body.style.overflow = "hidden";

    }


    // =====================================
    // CLOSE LIGHTBOX
    // =====================================

    function closeLightbox() {

        lightbox.classList.remove("show");
        lightbox.setAttribute("aria-hidden", "true");

        document.body.style.overflow = "";

    }


    // =====================================
    // CLICK GALLERY CARD
    // =====================================

    galleryCards.forEach(function (card) {

        card.addEventListener("click", function () {
            openLightbox(card);
        });

    });


    // =====================================
    // CLOSE BUTTON
    // =====================================

    if (closeButton) {
        closeButton.addEventListener("click", closeLightbox);
    }


    // =====================================
    // PREVIOUS IMAGE
    // =====================================

    if (previousButton) {

        previousButton.addEventListener("click", function () {

            showImage(currentIndex - 1);

        });

    }


    // =====================================
    // NEXT IMAGE
    // =====================================

    if (nextButton) {

        nextButton.addEventListener("click", function () {

            showImage(currentIndex + 1);

        });

    }


    // =====================================
    // CLICK OUTSIDE IMAGE TO CLOSE
    // =====================================

    if (lightbox) {

        lightbox.addEventListener("click", function (event) {

            if (event.target === lightbox) {
                closeLightbox();
            }

        });

    }


    // =====================================
    // KEYBOARD CONTROLS
    // =====================================

    document.addEventListener("keydown", function (event) {

        if (!lightbox.classList.contains("show")) return;

        if (event.key === "Escape") {
            closeLightbox();
        }

        if (event.key === "ArrowLeft") {
            showImage(currentIndex - 1);
        }

        if (event.key === "ArrowRight") {
            showImage(currentIndex + 1);
        }

    });


    // =====================================
    // MOBILE NAVIGATION
    // =====================================

    const menuToggle = document.getElementById("menuToggle");
    const mainNav = document.getElementById("mainNav");

    if (menuToggle && mainNav) {

        menuToggle.addEventListener("click", function () {

            const isOpen = mainNav.classList.toggle("open");

            menuToggle.textContent = isOpen ? "✕" : "☰";

            menuToggle.setAttribute(
                "aria-expanded",
                isOpen ? "true" : "false"
            );

        });

    }

});
