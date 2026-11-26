(() => {
  'use strict';

  async function request(action, csrf, fields = {}) {
    const params = new URLSearchParams({action, ...fields});
    const options = {cache: 'no-store', credentials: 'same-origin'};
    let url = 'pos-print-api.php';
    if (csrf) {
      params.set('csrf_token', csrf);
      options.method = 'POST';
      options.body = params;
    } else {
      url += '?' + params;
    }
    let response;
    try {
      response = await fetch(url, options);
    } catch {
      throw new Error('Mất kết nối với POS. Kiểm tra mạng rồi thử lại.', {cause: 'network'});
    }
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      throw new Error(data.message || 'Dịch vụ in chưa sẵn sàng.');
    }
    return data;
  }

  async function send(action, csrf, fields, progress) {
    const batch = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    const payload = {...fields, batch};
    let start;
    try {
      start = await request(action, csrf, payload);
    } catch (error) {
      if (error.cause !== 'network') throw error;
      // The hosting may have accepted the first request before the connection failed.
      start = await request(action, csrf, payload);
    }
    let jobs = start.jobs;
    if (!Array.isArray(jobs) || !jobs.length) {
      throw new Error('POS không trả về mã lệnh in. Hãy kiểm tra phiên đăng nhập.');
    }
    const deadline = Date.now() + 185000;
    while (jobs.some(job => job.state === 'queued' || job.state === 'claimed')) {
      progress(jobs);
      if (Date.now() >= deadline) {
        throw new Error('Chưa xác nhận được kết quả in. Hãy kiểm tra giấy in trước khi gửi lại.');
      }
      await new Promise(resolve => setTimeout(resolve, 1400));
      try {
        const result = await request('status', null, {batch});
        if (!Array.isArray(result.jobs) || !result.jobs.length) {
          throw new Error('Không tìm được trạng thái lệnh in. Hãy kiểm tra giấy in trước khi gửi lại.');
        }
        jobs = result.jobs;
      } catch (error) {
        if (error.cause !== 'network') throw error;
      }
    }
    return jobs;
  }

  const labels = {counter: 'quầy pha chế', bakery: 'bếp bánh'};
  const states = {
    queued: 'đang chờ',
    claimed: 'đang gửi',
    sent: 'đã gửi tới Windows',
    failed: 'Windows báo lỗi',
    expired: 'hết thời gian chờ',
    unknown: 'chưa xác nhận kết quả',
  };
  const describe = jobs => jobs.map(job => labels[job.destination] + ' · ' + states[job.state]).join(' | ');
  window.PosPrint = {request, send, describe};
})();
