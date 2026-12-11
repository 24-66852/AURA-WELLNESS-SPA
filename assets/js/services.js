
document.addEventListener('DOMContentLoaded', function () {

    // MOBILE NAVIGATION
    const menuToggle = document.getElementById('menuToggle');
    const mainNav = document.getElementById('mainNav');

    if (menuToggle && mainNav) {
        menuToggle.addEventListener('click', function () {
            const isOpen = mainNav.classList.toggle('open');

            menuToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            menuToggle.textContent = isOpen ? '✕' : '☰';
        });

        // Close navigation after selecting a link
        mainNav.querySelectorAll('a').forEach(function (link) {
            link.addEventListener('click', function () {
                mainNav.classList.remove('open');
                menuToggle.setAttribute('aria-expanded', 'false');
                menuToggle.textContent = '☰';
            });
        });
    }

    // SOUNDSCAPE SELECTION
    const soundscapeOptions = document.querySelectorAll('.soundscape-option');

    soundscapeOptions.forEach(function (option) {
        option.addEventListener('click', function () {

            // Remove selected state from all options
            soundscapeOptions.forEach(function (item) {
                item.classList.remove('selected');
                item.setAttribute('aria-pressed', 'false');
            });

            // Activate selected option
            option.classList.add('selected');
            option.setAttribute('aria-pressed', 'true');

            // Store the selected soundscape for this page session
            const selectedSoundscape = option.dataset.soundscape;

            try {
                sessionStorage.setItem('aura_selected_soundscape', selectedSoundscape);
            } catch (error) {
                // Continue normally if browser storage is unavailable
            }
        });
    });

    // RESTORE LAST SELECTED SOUNDSCAPE
    try {
        const savedSoundscape = sessionStorage.getItem('aura_selected_soundscape');

        if (savedSoundscape) {
            soundscapeOptions.forEach(function (option) {
                const isSelected = option.dataset.soundscape === savedSoundscape;

                option.classList.toggle('selected', isSelected);
                option.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
            });
        }
    } catch (error) {
        // Use the default selection if storage is unavailable
    }

});
