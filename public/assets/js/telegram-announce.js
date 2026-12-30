(() => {
  const form = document.getElementById('tg-news');
  if (!form) return;
  const output = form.querySelector('output');
  const button = form.querySelector('button');
  const leave = event => {
    event.preventDefault();
    event.returnValue = '';
  };
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (button.disabled) return;
    const target = form.elements.namedItem('target');
    const label = target.selectedOptions[0].textContent;
    if (!window.confirm('ارسال اطلاعیه برای «' + label + '»؟')) return;
    const data = new FormData(form);
    const batch = Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2,'0')).join('');
    data.set('batch',batch);
    const controls = form.querySelectorAll('input:not([type=hidden]),textarea,select,button');
    controls.forEach(el => el.disabled = true);
    window.addEventListener('beforeunload',leave);
    let ok = 0, failed = 0;
    const summary = () => 'موفق ' + ok + ' · ناموفق ' + failed;
    output.textContent = 'در حال ارسال، صفحه را باز نگه دارید…';
    try {
      while (true) {
        data.set('index',String(ok + failed));
        const response = await fetch(form.getAttribute('action'),{method:'POST',body:data});
        const result = await response.json();
        if (result.error) {
          output.textContent = summary() + ' · ' + result.error;
          break;
        }
        if (!response.ok || typeof result.sent !== 'boolean') throw new Error();
        if (result.sent) ok++; else failed++;
        output.textContent = summary() + ' · باقی‌مانده ' + result.remaining;
        if (!result.remaining) {
          if (!failed) form.reset();
          output.textContent = summary() + ' · پایان ارسال';
          break;
        }
        ['title','body','target'].forEach(key => data.delete(key));
        await new Promise(resolve => setTimeout(resolve,150));
      }
    } catch {
      output.textContent = summary() + ' · نتیجه آخرین درخواست مشخص نیست. قبل از ارسال مجدد، فعالیت ربات را بررسی کنید.';
    } finally {
      controls.forEach(el => el.disabled = false);
      window.removeEventListener('beforeunload',leave);
    }
  });
})();