(() => {
  'use strict';

  const status = document.getElementById('posPrintStatus');
  const print = document.getElementById('posPrintReceipt');
  const repeat = document.querySelector('[data-pos-print-again]');
  const retry = document.getElementById('posRetryPrint');
  const manual = document.getElementById('posBrowserPrint');
  let failed = [];

  function show(message, error = false) {
    status.textContent = message;
    status.toggleAttribute('data-error', error);
  }

  async function send(destination = '') {
    if (print.disabled) return;
    window.hidePreparationSheet();
    const buttons = [print, repeat, retry, manual];
    buttons.forEach(button => { button.disabled = true; });
    show('Đang gửi yêu cầu in…');
    try {
      const jobs = await PosPrint.send('receipt', status.dataset.csrf, {
        order_id: status.dataset.orderId, destination,
      }, jobs => show(PosPrint.describe(jobs)));
      failed = jobs.filter(job => job.state !== 'sent');
      retry.hidden = !failed.length;
      show(PosPrint.describe(jobs) + (failed.length ? '. Vui lòng kiểm tra giấy trước khi gửi lại.' : '.'), !!failed.length);
    } catch (error) {
      show(error.message, true);
    } finally {
      buttons.forEach(button => { button.disabled = false; });
    }
  }

  print.addEventListener('click', () => send());
  repeat.addEventListener('click', () => send());
  retry.addEventListener('click', () => {
    if (window.confirm('Đã kiểm tra giấy in và muốn gửi lại lệnh chưa thành công?')) {
      send(failed.length === 1 ? failed[0].destination : '');
    }
  });
  manual.addEventListener('click', () => window.print());
})();
