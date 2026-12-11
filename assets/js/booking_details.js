
document.addEventListener('DOMContentLoaded', function () {
    const serviceInputs = document.querySelectorAll('input[name="service"]');
    const serviceCards = document.querySelectorAll('.service-option');
    const guestSelect = document.getElementById('guests');
    const roomSelect = document.getElementById('room');

    const summaryImage = document.getElementById('summaryImage');
    const summaryName = document.getElementById('summaryName');
    const summaryGuests = document.getElementById('summaryGuests');
    const summaryRoom = document.getElementById('summaryRoom');
    const summaryPrice = document.getElementById('summaryPrice');

    function updateBooking() {
        const selected = document.querySelector('input[name="service"]:checked');
        if (!selected) return;

        const card = selected.closest('.service-option');
        const name = selected.dataset.name;
        const price = Number(selected.dataset.price);
        const capacity = Number(selected.dataset.capacity);
        const image = selected.dataset.image;
        const rooms = selected.dataset.rooms.split(',');

        serviceCards.forEach(item => item.classList.remove('selected'));
        card.classList.add('selected');

        const previousGuests = Number(guestSelect.value) || 1;
        guestSelect.innerHTML = '';

        for (let i = 1; i <= capacity; i++) {
            const option = document.createElement('option');
            option.value = i;
            option.textContent = `${i} ${i === 1 ? 'Guest' : 'Guests'}`;
            guestSelect.appendChild(option);
        }

        guestSelect.value = Math.min(previousGuests, capacity);

        const previousRoom = roomSelect.value;
        roomSelect.innerHTML = '';

        rooms.forEach(room => {
            const option = document.createElement('option');
            option.value = room;
            option.textContent = room;
            roomSelect.appendChild(option);
        });

        roomSelect.value = rooms.includes(previousRoom) ? previousRoom : rooms[0];

        summaryImage.src = image;
        summaryImage.alt = name;
        summaryName.textContent = name;

        updateSummary(price, selected.value);
    }

    function updateSummary(basePrice, serviceKey) {
        const guests = Number(guestSelect.value);
        const room = roomSelect.value;

        let total = basePrice;

        if (serviceKey === 'family' && guests > 4) {
            total += (guests - 4) * 750;
        }

        summaryGuests.textContent = `${guests} ${guests === 1 ? 'Person' : 'Persons'}`;
        summaryRoom.textContent = room;

        if (summaryPrice) {
            summaryPrice.textContent = '₱' + total.toLocaleString('en-PH');
        }
    }

    serviceInputs.forEach(input => {
        input.addEventListener('change', updateBooking);
    });

    guestSelect.addEventListener('change', function () {
        const selected = document.querySelector('input[name="service"]:checked');
        if (selected) {
            updateSummary(Number(selected.dataset.price), selected.value);
        }
    });

    roomSelect.addEventListener('change', function () {
        const selected = document.querySelector('input[name="service"]:checked');
        if (selected) {
            updateSummary(Number(selected.dataset.price), selected.value);
        }
    });

    const menuToggle = document.getElementById('menuToggle');
    const mainNav = document.getElementById('mainNav');

    if (menuToggle && mainNav) {
        menuToggle.addEventListener('click', function () {
            mainNav.classList.toggle('open');
        });
    }

    updateBooking();
});
