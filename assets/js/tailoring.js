(function () {
  const form = document.querySelector('form.cart');
  const tailoring = document.querySelector('[data-ba-tailoring]');

  if (!form || !tailoring) {
    return;
  }

  const requiredInputs = tailoring.querySelectorAll('input[required]');

  requiredInputs.forEach((input) => {
    input.addEventListener('input', () => {
      if (input.value && Number(input.value) > 0) {
        input.classList.remove('ba-tailoring__error');
      }
    });
  });

  form.addEventListener('submit', (event) => {
    let hasError = false;

    requiredInputs.forEach((input) => {
      const value = Number(input.value);
      const invalid = !input.value || Number.isNaN(value) || value <= 0;

      input.classList.toggle('ba-tailoring__error', invalid);

      if (invalid) {
        hasError = true;
      }
    });

    if (hasError) {
      event.preventDefault();
      tailoring.scrollIntoView({
        behavior: 'smooth',
        block: 'start'
      });
    }
  });
})();
