
/* =========================================================
   AURA WELLNESS & SPA
   CUSTOMER BOOKING SYSTEM
   Booking Steps + Room Selection + Summary + Local Audio
   ========================================================= */

document.addEventListener('DOMContentLoaded', function () {

    'use strict';

    const form = document.getElementById('bookingForm');

    // Do not run booking functions on receipt/payment pages.
    if (!form) return;

    // =====================================================
    // DATA FROM booking.php
    // =====================================================

    const services = window.AURA_SERVICES || {};
    const rooms = window.AURA_ROOMS || [];
    const soundscapes = window.AURA_SOUNDSCAPES || {};
    const initial = window.AURA_INITIAL || {};

    // =====================================================
    // LOCAL SOUNDSCAPE AUDIO FILES
    // =====================================================

    const audioFiles = {
    'Nature Serenity': '/aura_wellness_spa/assets/audio/soundscapes/nature-serenity.mp3',
    'Ocean Calm': '/aura_wellness_spa/assets/audio/soundscapes/ocean-calm.mp3',
    'Rainy Retreat': '/aura_wellness_spa/assets/audio/soundscapes/rainy-retreat.mp3',
    'Zen Meditation': '/aura_wellness_spa/assets/audio/soundscapes/zen-meditation.mp3',
    'Spa Instrumentals': '/aura_wellness_spa/assets/audio/soundscapes/spa-instrumentals.mp3',
    'Silent Sanctuary': '/aura_wellness_spa/assets/audio/soundscapes/silent-sanctuary.mp3'
};

    // =====================================================
    // ELEMENTS
    // =====================================================

    const panels = Array.from(
        form.querySelectorAll('.form-step')
    );

    const indicators = Array.from(
        document.querySelectorAll('[data-step-indicator]')
    );

    const serviceRadios = form.querySelectorAll(
        'input[name="service_choice"]'
    );

    const soundRadios = form.querySelectorAll(
        'input[name="soundscape"]'
    );

    const serviceIdHidden = document.getElementById(
        'serviceIdHidden'
    );

    const guestSelect = document.getElementById('guestCount');
    const roomSelect = document.getElementById('roomId');
    const dateInput = document.getElementById('appointmentDate');
    const timeSelect = document.getElementById('startTime');
    const volumeSelect = document.getElementById('volumeLevel');
    const notesInput = document.getElementById('notes');
    const noteCount = document.getElementById('noteCount');

    // Actual contact input from booking.php
    const contactField = form.querySelector(
        'input[name="contact"], #contactNumber'
    );

    // Soundscape preview elements

    const previewButton = document.getElementById(
        'soundscapePreviewButton'
    );

    const previewTitle = document.getElementById(
        'soundscapePreviewTitle'
    );

    const previewMessage = document.getElementById(
        'soundscapePreviewMessage'
    );

    const soundscapeAudio = document.getElementById(
        'soundscapeAudio'
    );

    let currentStep = 1;
    let currentAudioSrc = '';

    // =====================================================
    // HELPERS
    // =====================================================

    function getElement(id) {
        return document.getElementById(id);
    }

    function setText(id, value) {

        const element = getElement(id);

        if (element) {
            element.textContent = value;
        }
    }

    function peso(amount) {

        return '₱' + Number(amount || 0).toLocaleString(
            'en-PH',
            {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }
        );
    }

    function getSelectedServiceId() {

        const selected = form.querySelector(
            'input[name="service_choice"]:checked'
        );

        return selected
            ? String(selected.value)
            : String(initial.serviceId || '');
    }

    function getSelectedService() {

        return services[getSelectedServiceId()] || null;
    }

    function getSelectedRoom() {

        if (!roomSelect) return null;

        const selectedOption =
            roomSelect.options[roomSelect.selectedIndex];

        if (!selectedOption || !selectedOption.value) {
            return null;
        }

        return selectedOption;
    }

    function getSelectedSoundscape() {

        const selected = form.querySelector(
            'input[name="soundscape"]:checked'
        );

        return selected ? selected.value : '';
    }

    function getVolumeLabel(value) {

        const labels = {
            25: 'Low',
            50: 'Medium',
            75: 'High',
            100: 'Maximum'
        };

        return labels[Number(value)] || 'Medium';
    }

    function getAudioVolume() {

        const value = Number(
            volumeSelect ? volumeSelect.value : 50
        );

        return Math.max(0, Math.min(1, value / 100));
    }

    function formatDate(value) {

        if (!value) return 'Not selected';

        const date = new Date(value + 'T00:00:00');

        if (Number.isNaN(date.getTime())) {
            return 'Not selected';
        }

        return date.toLocaleDateString('en-US', {
            month: 'long',
            day: 'numeric',
            year: 'numeric'
        });
    }

    function formatTime(value) {

        if (!value) return 'Not selected';

        const parts = value.split(':');

        if (parts.length < 2) return value;

        const hours = Number(parts[0]);
        const minutes = Number(parts[1]);

        const start = new Date();

        start.setHours(hours, minutes, 0, 0);

        const service = getSelectedService();

        const duration = service
            ? Number(service.duration || 60)
            : 60;

        const end = new Date(
            start.getTime() + duration * 60000
        );

        const options = {
            hour: 'numeric',
            minute: '2-digit'
        };

        return (
            start.toLocaleTimeString('en-US', options) +
            ' – ' +
            end.toLocaleTimeString('en-US', options)
        );
    }

    // =====================================================
    // SERVICE SELECTION
    // =====================================================

    function updateServiceCards() {

        const selectedId = getSelectedServiceId();

        serviceRadios.forEach(radio => {

            const card = radio.closest('.service-card');

            if (card) {

                card.classList.toggle(
                    'selected',
                    radio.value === selectedId
                );
            }
        });

        if (serviceIdHidden) {
            serviceIdHidden.value = selectedId;
        }
    }

    function updateGuestOptions() {

        if (!guestSelect) return;

        const service = getSelectedService();

        if (!service) return;

        const previous = Number(
            guestSelect.value || service.min
        );

        guestSelect.innerHTML = '';

        const minimum = Number(service.min || 1);
        const maximum = Number(service.max || 1);

        for (
            let guest = minimum;
            guest <= maximum;
            guest++
        ) {

            const option = document.createElement('option');

            option.value = String(guest);

            option.textContent =
                guest + (guest === 1 ? ' Guest' : ' Guests');

            guestSelect.appendChild(option);
        }

        const safeValue = Math.min(
            Math.max(previous, minimum),
            maximum
        );

        guestSelect.value = String(safeValue);
    }

    // =====================================================
    // ROOM SELECTION
    // =====================================================

    function updateRoomOptions() {

        if (!roomSelect) return;

        const service = getSelectedService();

        if (!service) return;

        const previousRoom = String(
            roomSelect.value || initial.roomId || ''
        );

        const serviceName = service.name;

        roomSelect.innerHTML = '';

        const placeholder = document.createElement('option');

        placeholder.value = '';
        placeholder.textContent = 'Select a room';

        roomSelect.appendChild(placeholder);

        const matchingRooms = rooms.filter(room => {
            return room.type === serviceName;
        });

        matchingRooms.forEach(room => {

            const option = document.createElement('option');

            option.value = String(room.id);
            option.textContent = room.code;

            option.dataset.capacity = String(room.capacity);
            option.dataset.status = room.status;
            option.dataset.roomType = room.type;

            if (room.status !== 'Available') {

                option.disabled = true;

                option.textContent += ' (Unavailable)';
            }

            roomSelect.appendChild(option);
        });

        const previousOption = Array.from(
            roomSelect.options
        ).find(option => {

            return (
                option.value === previousRoom &&
                !option.disabled
            );
        });

        if (previousOption) {

            roomSelect.value = previousRoom;

        } else {

            const firstAvailable = Array.from(
                roomSelect.options
            ).find(option => {

                return (
                    option.value !== '' &&
                    !option.disabled
                );
            });

            roomSelect.value = firstAvailable
                ? firstAvailable.value
                : '';
        }

        updateAvailability();
    }

    function updateAvailability() {

        const availability = getElement('availabilityLabel');
        const room = getSelectedRoom();

        if (!availability || !guestSelect) return;

        const guests = Number(guestSelect.value || 1);

        if (!room) {

            availability.textContent = 'Select a room';

            availability.classList.add('unavailable');

            return;
        }

        const capacity = Number(
            room.dataset.capacity || 0
        );

        const status = room.dataset.status;

        if (status !== 'Available' || capacity < guests) {

            availability.textContent = '✕ Unavailable';

            availability.classList.add('unavailable');

        } else {

            availability.textContent = '✓ Available';

            availability.classList.remove('unavailable');
        }
    }
    

    // =====================================================
    // PRICE COMPUTATION
    // =====================================================

    function calculateTotal() {

        const service = getSelectedService();

        if (!service) return 0;

        const guests = Number(
            guestSelect
                ? guestSelect.value
                : service.min
        );

        let total = Number(service.price || 0);

        if (
            service.name === 'Barkada / Family Spa Lounge' &&
            guests > 4
        ) {

            total += (guests - 4) * 750;
        }

        return total;
    }

    // =====================================================
    // BOOKING SUMMARY
    // =====================================================

    function updateSummary() {

        const service = getSelectedService();

        if (!service) return;

        const room = getSelectedRoom();

        const guests = Number(
            guestSelect ? guestSelect.value : 1
        );

        const date = dateInput ? dateInput.value : '';
        const time = timeSelect ? timeSelect.value : '';

        const soundscape = getSelectedSoundscape();

        const volume = volumeSelect
            ? volumeSelect.value
            : 50;

        const image = getElement('summaryImage');

        if (image && service.image) {
            image.src = service.image;
        }

        setText('summaryService', service.name);

        setText(
            'summaryGuests',
            guests + (guests === 1 ? ' Guest' : ' Guests')
        );

        setText(
            'summaryRoom',
            room ? room.textContent.trim() : 'Not selected'
        );

        setText('summaryDate', formatDate(date));

        setText('summaryTime', formatTime(time));

        setText(
            'summarySoundscape',
            soundscape || 'Not selected'
        );

        setText(
            'summaryVolume',
            getVolumeLabel(volume)
        );

        setText(
            'summaryPrice',
            peso(calculateTotal())
        );
    }

    // =====================================================
    // REVIEW & CONFIRM PAGE
    // =====================================================

    function updateReview() {

        const service = getSelectedService();
        const room = getSelectedRoom();

        const fullName = getElement('fullName');
        const email = getElement('email');
        const contact = contactField;

        const guests = guestSelect
            ? Number(guestSelect.value)
            : 1;

        const volume = volumeSelect
            ? volumeSelect.value
            : 50;

        setText(
            'reviewName',
            fullName ? fullName.value : ''
        );

        setText(
            'reviewEmail',
            email ? email.value : ''
        );

        setText(
            'reviewContact',
            contact ? contact.value : ''
        );

        setText(
            'reviewService',
            service ? service.name : ''
        );

        setText(
            'reviewGuests',
            guests + (guests === 1 ? ' Guest' : ' Guests')
        );

        setText(
            'reviewRoom',
            room ? room.textContent.trim() : 'Not selected'
        );

        setText(
            'reviewDate',
            formatDate(dateInput ? dateInput.value : '')
        );

        setText(
            'reviewTime',
            formatTime(timeSelect ? timeSelect.value : '')
        );

        setText(
            'reviewSoundscape',
            getSelectedSoundscape()
        );

        setText(
            'reviewVolume',
            getVolumeLabel(volume)
        );

        setText(
            'reviewNotes',
            notesInput && notesInput.value.trim()
                ? notesInput.value.trim()
                : 'None'
        );

        updateSummary();
    }

    // =====================================================
    // SOUNDSCAPE CARDS
    // =====================================================

    function updateSoundscapeCards() {

        soundRadios.forEach(radio => {

            const card = radio.closest('.sound-card');

            if (card) {

                card.classList.toggle(
                    'selected',
                    radio.checked
                );
            }
        });
    }

    // =====================================================
    // LOCAL MP3 SOUNDSCAPE PLAYER
    // =====================================================

    function getSoundscapeData() {

        const selected = form.querySelector(
            'input[name="soundscape"]:checked'
        );

        if (!selected) return null;

        const name = selected.value;

        return {
            name: name,
            audioSrc: audioFiles[name] || ''
        };
    }

    function setPreviewMessage(message) {

        if (previewMessage) {
            previewMessage.textContent = message;
        }
    }

    function stopSoundscape() {

        if (!soundscapeAudio) return;

        soundscapeAudio.pause();

        soundscapeAudio.currentTime = 0;

        if (previewButton) {
            previewButton.textContent = '▶ Play Preview';
        }
    }

    function updateSoundscapePreview() {

        if (!previewButton || !soundscapeAudio) return;

        const data = getSoundscapeData();

        stopSoundscape();

        if (!data) {

            previewButton.disabled = true;

            setPreviewMessage(
                'Please select a spa soundscape.'
            );

            if (previewTitle) {
                previewTitle.textContent = 'Soundscape Preview';
            }

            return;
        }

        if (previewTitle) {
            previewTitle.textContent = data.name;
        }

        if (!data.audioSrc) {

            previewButton.disabled = true;

            setPreviewMessage(
                'No audio file is assigned to this soundscape.'
            );

            return;
        }

        previewButton.disabled = false;

        // Load the selected local MP3 file.

        if (currentAudioSrc !== data.audioSrc) {

            currentAudioSrc = data.audioSrc;

            soundscapeAudio.src = data.audioSrc;

            soundscapeAudio.load();
        }

        soundscapeAudio.volume = getAudioVolume();

        setPreviewMessage(
            'Choose a soundscape, then press Play Preview to listen.'
        );
    }

    async function loadSoundscapePlayer() {

        if (!soundscapeAudio || !previewButton) return;

        const data = getSoundscapeData();

        if (!data || !data.audioSrc) {

            updateSoundscapePreview();

            return;
        }

        // If the selected audio is different, load it first.

        if (currentAudioSrc !== data.audioSrc) {

            updateSoundscapePreview();
        }

        // Pause if audio is already playing.

        if (!soundscapeAudio.paused) {

            soundscapeAudio.pause();

            return;
        }

        // Apply selected volume.

        soundscapeAudio.volume = getAudioVolume();

        try {

            await soundscapeAudio.play();

        } catch (error) {

            console.error(
                'AURA Soundscape Playback Error:',
                error
            );

            setPreviewMessage(
                'Unable to play audio. Please check the MP3 file path.'
            );

            previewButton.textContent = '▶ Play Preview';
        }
    }

    // =====================================================
    // AUDIO PLAYER EVENTS
    // =====================================================

    if (soundscapeAudio) {

        soundscapeAudio.addEventListener('play', function () {

            if (previewButton) {
                previewButton.textContent = 'Ⅱ Pause Preview';
            }

            const data = getSoundscapeData();

            if (data) {

                setPreviewMessage(
                    'Now playing: ' + data.name
                );
            }
        });

        soundscapeAudio.addEventListener('pause', function () {

            if (previewButton) {
                previewButton.textContent = '▶ Play Preview';
            }

            if (!soundscapeAudio.ended) {

                setPreviewMessage(
                    'Preview paused. Press Play Preview to continue.'
                );
            }
        });

        soundscapeAudio.addEventListener('ended', function () {

            if (previewButton) {
                previewButton.textContent = '▶ Play Preview';
            }

            setPreviewMessage(
                'Preview finished. Press Play Preview to listen again.'
            );
        });

        soundscapeAudio.addEventListener('error', function () {

            if (previewButton) {
                previewButton.textContent = '▶ Play Preview';
            }

            setPreviewMessage(
                'Audio file not found. Check your soundscapes folder.'
            );

            console.error(
                'AURA Audio Source Error:',
                soundscapeAudio.src
            );
        });

        soundscapeAudio.addEventListener('volumechange', function () {

            if (volumeSelect) {

                const currentVolume = Math.round(
                    soundscapeAudio.volume * 100
                );

                // Keep the volume selector synchronized
                // when customers use the native audio controls.

                const allowedVolumes = [25, 50, 75, 100];

                if (allowedVolumes.includes(currentVolume)) {
                    volumeSelect.value = String(currentVolume);
                }
            }
        });
    }

    // =====================================================
    // CONTACT NUMBER VALIDATION
    // =====================================================

    if (contactField) {

        contactField.setAttribute('maxlength', '11');
        contactField.setAttribute('minlength', '11');
        contactField.setAttribute('inputmode', 'numeric');
        contactField.setAttribute('pattern', '09[0-9]{9}');

        contactField.addEventListener('input', function () {

            // Allow numbers only and limit input to 11 digits.
            this.value = this.value
                .replace(/[^0-9]/g, '')
                .slice(0, 11);

            this.setCustomValidity('');
            this.style.borderColor = '';
        });
    }

    function validateCustomerContact() {

        if (!contactField) {
            alert('Contact number field not found.');
            return false;
        }

        const number = contactField.value.trim();

        // Must start with 09 and contain exactly 11 digits.
        if (!/^09[0-9]{9}$/.test(number)) {

            alert('Incorrect contact number.');

            contactField.style.borderColor = '#dc2626';
            contactField.focus();

            return false;
        }

        contactField.style.borderColor = '';

        return true;
    }

    // =====================================================
    // BOOKING STEP VALIDATION
    // =====================================================

    function validateCurrentStep() {

        const panel = panels.find(item => {

            return Number(item.dataset.step) === currentStep;
        });

        if (!panel) return true;

        // Step 1: Validate contact number before proceeding.
        if (
            currentStep === 1 &&
            !validateCustomerContact()
        ) {
            return false;
        }

        const requiredFields = Array.from(
            panel.querySelectorAll(
                'input[required], select[required], textarea[required]'
            )
        );

        for (const field of requiredFields) {

            if (!field.checkValidity()) {

                field.reportValidity();

                field.focus();

                return false;
            }
        }

        // Step 2: Booking details

                // Step 1: Validate appointment date and time
        if (currentStep === 1) {
            const dateField = document.getElementById('appointmentDate');
            const timeField = document.getElementById('startTime');

            if (dateField && timeField && dateField.value && timeField.value) {
                const selectedDateTime = new Date(
                    `${dateField.value}T${timeField.value}:00`
                );

                const currentDateTime = new Date();

                if (selectedDateTime <= currentDateTime) {
                    alert('Tapos na ang oras ng napili mong appointment. Please choose a later date or time.');
                    timeField.focus();
                    return false;
                }
            }
        }

        // Step 2: Booking details

        // Step 3: Preferences

        if (currentStep === 3) {

            if (!getSelectedSoundscape()) {

                alert('Please select a spa soundscape.');

                return false;
            }
        }

        return true;
    }

    // =====================================================
    // SHOW BOOKING STEPS
    // =====================================================

    // =====================================================
// SHOW BOOKING STEPS
// =====================================================

function showStep(step) {

    const previousStep = currentStep;

    currentStep = Math.max(
        1,
        Math.min(4, Number(step))
    );

    // Automatically stop music when leaving Preferences.
    if (previousStep === 3 && currentStep !== 3) {

        stopSoundscape();

        setPreviewMessage(
            'Preview stopped. Return to Preferences to play again.'
        );
    }

    panels.forEach(panel => {

        const panelStep = Number(panel.dataset.step);

        panel.classList.toggle(
            'active',
            panelStep === currentStep
        );
    });

    indicators.forEach(indicator => {

        const indicatorStep = Number(
            indicator.dataset.stepIndicator
        );

        indicator.classList.toggle(
            'active',
            indicatorStep === currentStep
        );

        indicator.classList.toggle(
            'completed',
            indicatorStep < currentStep
        );
    });

    if (currentStep === 4) {

        updateReview();

    } else {

        updateSummary();
    }

    const navigation = getElement('stepNavigation');

    if (navigation) {

        navigation.scrollIntoView({
            behavior: 'smooth',
            block: 'start'
        });
    }
}

    // =====================================================
    // NEXT BUTTONS
    // =====================================================

    // Actual Next button in booking.php uses id="nextButton".
    const nextButton = document.getElementById('nextButton');

    if (nextButton) {

        nextButton.addEventListener('click', function (event) {

            event.preventDefault();

            // Do not proceed if the current step is invalid.
            if (!validateCurrentStep()) {
                return;
            }

            showStep(currentStep + 1);
        });
    }

    // Support additional buttons that use data-next.
    document.querySelectorAll('[data-next]').forEach(button => {

        if (button === nextButton) return;

        button.addEventListener('click', function (event) {

            event.preventDefault();

            if (!validateCurrentStep()) return;

            showStep(currentStep + 1);
        });
    });

    // =====================================================
    // BACK BUTTONS
    // =====================================================

    document.querySelectorAll('[data-back]').forEach(button => {

        button.addEventListener('click', function () {

            showStep(currentStep - 1);
        });
    });

    // =====================================================
    // EDIT BUTTONS
    // =====================================================

    document.querySelectorAll('[data-edit-step]').forEach(button => {

        button.addEventListener('click', function () {

            showStep(Number(button.dataset.editStep));
        });
    });

    // =====================================================
    // SERVICE EVENTS
    // =====================================================

    serviceRadios.forEach(radio => {

        radio.addEventListener('change', function () {

            updateServiceCards();

            updateGuestOptions();

            updateRoomOptions();

            updateSummary();
        });
    });

    // =====================================================
    // GUEST EVENTS
    // =====================================================

    if (guestSelect) {

        guestSelect.addEventListener('change', function () {

            updateAvailability();

            updateSummary();
        });
    }

    // =====================================================
    // ROOM EVENTS
    // =====================================================

    if (roomSelect) {

        roomSelect.addEventListener('change', function () {

            updateAvailability();

            updateSummary();
        });
    }

    // =====================================================
    // DATE AND TIME EVENTS
    // =====================================================

    if (dateInput) {

        dateInput.addEventListener('change', updateSummary);
    }

    if (timeSelect) {

        timeSelect.addEventListener('change', updateSummary);
    }

    // =====================================================
    // SOUNDSCAPE EVENTS
    // =====================================================

    soundRadios.forEach(radio => {

        radio.addEventListener('change', function () {

            // Stop previous audio and load the newly selected one.

            updateSoundscapeCards();

            updateSoundscapePreview();

            updateSummary();
        });
    });

    // PLAY / PAUSE BUTTON

    if (previewButton) {

        previewButton.addEventListener(
            'click',
            loadSoundscapePlayer
        );
    }

    // =====================================================
    // VOLUME EVENTS
    // =====================================================

    if (volumeSelect) {

        volumeSelect.addEventListener('change', function () {

            if (soundscapeAudio) {

                soundscapeAudio.volume = getAudioVolume();
            }

            updateSummary();
        });
    }

    // =====================================================
    // ADDITIONAL REQUESTS
    // =====================================================

    if (notesInput) {

        notesInput.addEventListener('input', function () {

            if (noteCount) {

                noteCount.textContent =
                    notesInput.value.length;
            }

            if (currentStep === 4) {

                updateReview();
            }
        });
    }

    // =====================================================
    // CUSTOMER INFORMATION EVENTS
    // =====================================================

    [
        'fullName',
        'email'
    ].forEach(id => {

        const field = getElement(id);

        if (!field) return;

        field.addEventListener('input', function () {

            if (currentStep === 4) {

                updateReview();
            }
        });
    });

    if (contactField) {

        contactField.addEventListener('input', function () {

            if (currentStep === 4) {

                updateReview();
            }
        });
    }

    // =====================================================
    // MOBILE NAVIGATION
    // =====================================================

    const mobileMenu = getElement('mobileMenu');
    const mainNav = getElement('mainNav');

    if (mobileMenu && mainNav) {

        mobileMenu.addEventListener('click', function () {

            mainNav.classList.toggle('open');
        });
    }

    // =====================================================
    // FORM SUBMISSION
    // =====================================================

    form.addEventListener('submit', function (event) {

        // Check contact number again before final submission.
        if (!validateCustomerContact()) {

            event.preventDefault();

            showStep(1);

            return;
        }

        if (currentStep !== 4) {

            event.preventDefault();

            return;
        }

        if (!validateCurrentStep()) {

            event.preventDefault();

            return;
        }

        // Stop preview audio before submitting the booking.

        if (soundscapeAudio) {
            soundscapeAudio.pause();
        }

        // Allow PHP to process the existing submit_booking form.

        updateReview();
    });

    // =====================================================
    // INITIALIZE BOOKING PAGE
    // =====================================================

    updateServiceCards();

    updateGuestOptions();

    updateRoomOptions();

    // Restore initial room from PHP.

    if (initial.roomId && roomSelect) {

        const roomOption = Array.from(
            roomSelect.options
        ).find(option => {

            return (
                option.value === String(initial.roomId) &&
                !option.disabled
            );
        });

        if (roomOption) {

            roomSelect.value = String(initial.roomId);
        }
    }

    // Restore initial guest count.

    if (initial.guests && guestSelect) {

        const guestOption = Array.from(
            guestSelect.options
        ).find(option => {

            return option.value === String(initial.guests);
        });

        if (guestOption) {

            guestSelect.value = String(initial.guests);
        }
    }

    // Initialize availability and soundscape player.

    updateAvailability();

    updateSoundscapeCards();

    updateSoundscapePreview();

    updateSummary();

    if (notesInput && noteCount) {

        noteCount.textContent = notesInput.value.length;
    }

    // Start with the first booking step.

    showStep(1);

    console.log(
        'AURA Booking System initialized successfully.'
    );

    console.log(
        'AURA Local Soundscapes:',
        audioFiles
    );

});
