
document.addEventListener("DOMContentLoaded", function () {

    // Show and hide password.
    document.querySelectorAll(".eye-button").forEach(button => {

        button.addEventListener("click", function () {

            const targetId = this.dataset.target;

            const passwordInput = document.getElementById(targetId);

            if (!passwordInput) return;

            if (passwordInput.type === "password") {

                passwordInput.type = "text";

                this.setAttribute(
                    "aria-label",
                    "Hide password"
                );

            } else {

                passwordInput.type = "password";

                this.setAttribute(
                    "aria-label",
                    "Show password"
                );

            }

        });

    });


    // Check password confirmation before submission.
    const form = document.querySelector("form");

    if (form) {

        form.addEventListener("submit", function (event) {

            const password = document.getElementById("password").value;

            const confirmPassword = document.getElementById("confirm_password").value;

            if (password !== confirmPassword) {

                event.preventDefault();

                alert("Passwords do not match. Please try again.");

            }

        });

    }

});
