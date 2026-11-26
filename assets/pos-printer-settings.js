(() => {
  'use strict';

  const root = document.getElementById('windowsPrinterSetup');
  const csrf = root.dataset.csrf;
  const connection = document.getElementById('windowsPrinterConnection');
  const message = document.getElementById('windowsPrinterMessage');
  const pairButton = document.getElementById('windowsPrinterPair');
  const pairResult = document.getElementById('windowsPrinterPairResult');
  const key = document.getElementById('windowsPrinterKey');
  const devices = [...root.querySelectorAll('[data-printer-destination]')].map(card => ({
    destination: card.dataset.printerDestination,
    picker: card.querySelector('select'),
    selected: card.querySelector('[data-selected-printer]'),
    save: card.querySelector('[data-save-printer]'),
    test: card.querySelector('[data-test-printer]'),
    feedback: card.querySelector('[data-printer-feedback]'),
    details: card.querySelector('details'),
    busy: false,
  }));
  let station;
  let refreshing = false;
  let changing = false;

  function show(element, text, error = false) {
    element.textContent = text;
    element.toggleAttribute('data-error', error);
  }

  function render() {
    connection.textContent = !station.paired ? 'Chưa ghép nối máy Windows.'
      : station.online ? 'Máy Windows đang kết nối.' : 'Máy Windows đang ngoại tuyến.';
    pairButton.textContent = station.paired ? 'Tạo lại mã ghép nối' : 'Tạo mã ghép nối';
    pairButton.disabled = changing;
    const listKey = JSON.stringify(station.printers);
    for (const device of devices) {
      const saved = station[device.destination];
      const available = station.printers.includes(saved);
      if (device.listKey !== listKey || device.saved !== saved) {
        const choice = device.saved === saved ? device.picker.value : saved;
        const options = [new Option('Chọn máy in Windows', '')];
        for (const name of station.printers) options.push(new Option(name, name));
        device.picker.replaceChildren(...options);
        device.picker.value = station.printers.includes(choice) ? choice : available ? saved : '';
        device.listKey = listKey;
        device.saved = saved;
      }
      device.selected.textContent = !saved ? 'Chưa chọn máy' : available || !station.online ? saved : saved + ' · không có trong Windows';
      const disabled = device.busy || changing || !station.online;
      device.picker.disabled = disabled;
      device.save.disabled = disabled;
      device.test.disabled = disabled || !available;
    }
  }

  async function refresh() {
    if (refreshing || changing) return;
    refreshing = true;
    try {
      const next = await PosPrint.request('station');
      if (changing) return;
      station = next;
      render();
    } catch (error) {
      connection.textContent = error.message;
    } finally {
      refreshing = false;
    }
  }

  document.getElementById('windowsPrinterRefresh').addEventListener('click', refresh);
  pairButton.addEventListener('click', async () => {
    if (changing || devices.some(device => device.busy)) return;
    if (station?.paired && !window.confirm('Tạo mã mới sẽ ngắt kết nối tác vụ in Windows đang dùng. Tiếp tục?')) return;
    changing = true;
    pairButton.disabled = true;
    if (station) render();
    try {
      const result = await PosPrint.request('pair', csrf);
      key.value = result.token;
      pairResult.hidden = false;
      key.select();
      show(message, 'Đã tạo mã. Hãy chạy file thiết lập trên máy quầy.');
    } catch (error) {
      show(message, error.message, true);
    } finally {
      changing = false;
      pairButton.disabled = false;
      await refresh();
    }
  });
  document.getElementById('windowsPrinterCopy').addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(key.value);
      show(message, 'Đã sao chép mã.');
    } catch {
      key.select();
      show(message, 'Nhấn Ctrl+C để sao chép mã.');
    }
  });
  document.getElementById('windowsPrinterForget').addEventListener('click', () => {
    key.value = '';
    pairResult.hidden = true;
  });

  for (const device of devices) {
    for (const [button, action] of [[device.save, 'save'], [device.test, 'test']]) {
      button.addEventListener('click', async () => {
        if (device.busy || !station?.online) return;
        if (action === 'save' && !device.picker.value) {
          show(device.feedback, 'Hãy chọn một máy in.', true);
          return;
        }
        device.busy = true;
        render();
        show(device.feedback, action === 'save' ? 'Đang lưu…' : 'Đang gửi phiếu in thử…');
        try {
          const fields = {destination: device.destination, printer: device.picker.value};
          if (action === 'save') {
            station = await PosPrint.request(action, csrf, fields);
            device.details.open = false;
            show(device.feedback, 'Đã lưu máy in.');
          } else {
            const jobs = await PosPrint.send(action, csrf, fields, jobs => show(device.feedback, PosPrint.describe(jobs)));
            show(device.feedback, PosPrint.describe(jobs), jobs.some(job => job.state !== 'sent'));
          }
        } catch (error) {
          show(device.feedback, error.message, true);
        } finally {
          device.busy = false;
          render();
          refresh();
        }
      });
    }
  }
  refresh();
  window.setInterval(() => { if (!document.hidden) refresh(); }, 8000);
})();
