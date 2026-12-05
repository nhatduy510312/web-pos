(() => {
  const grouped = /^(?:[0-9]+|[0-9]{1,3}([.,])[0-9]{3}(?:\1[0-9]{3})*)$/;
  const removeSeparators = value => value.replace(/[.,]/g, '');

  document.querySelectorAll('input[data-money-input]').forEach(input => {
    const maxDigits = Number(input.dataset.moneyMaxDigits || 0);
    const positive = input.hasAttribute('data-money-positive');
    let composing = false;

    function validate(format = false) {
      const value = input.value.trim();
      const digits = removeSeparators(value).replace(/^0+(?=\d)/, '');
      let message = '';
      if (input.value !== '' && !grouped.test(value)) {
        message = 'Nhập số tiền bằng đồng, ví dụ 150000 hoặc 150.000.';
      } else if (positive && digits === '0') {
        message = 'Số tiền phải lớn hơn 0.';
      } else if (maxDigits && digits.length > maxDigits) {
        message = `Số tiền có tối đa ${maxDigits} chữ số.`;
      }
      input.setCustomValidity(message);

      if (format && !message) {
        const formatted = digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        if (input.value !== formatted) input.value = formatted;
      }
    }

    function notify(format = false) {
      validate(format);
      input.dispatchEvent(new Event('pos-money-input'));
    }

    input.addEventListener('focus', () => {
      const value = input.value;
      const digits = removeSeparators(value);
      if (value === digits || !grouped.test(value)) return;

      const start = removeSeparators(value.slice(0, input.selectionStart)).length;
      const end = removeSeparators(value.slice(0, input.selectionEnd)).length;
      const direction = input.selectionDirection;
      input.value = digits;
      input.setSelectionRange(start, end, direction);
    });
    input.addEventListener('compositionstart', () => {
      composing = true;
      input.setCustomValidity('');
    });
    input.addEventListener('compositionend', () => {
      composing = false;
      notify(document.activeElement !== input);
    });
    input.addEventListener('input', event => {
      if (!composing && !event.isComposing) notify();
    });
    input.addEventListener('blur', () => {
      if (!composing) validate(true);
    });
    validate(document.activeElement !== input);
  });
})();
