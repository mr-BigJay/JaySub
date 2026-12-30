document.addEventListener('click', async event => {
  const button = event.target.closest('button[data-invite]');
  if (!button || button.disabled) return;
  const form = button.form;
  const field = form.querySelector('[data-invite-url]');
  const note = form.querySelector('[data-invite-status]');
  const buttons = form.querySelectorAll('[data-invite]');
  buttons.forEach(el => el.disabled = true);
  field.value = '';
  field.hidden = true;
  note.textContent = 'در حال بررسی…';
  const data = new FormData();
  data.set('_csrf',form.elements.namedItem('_csrf').value);
  data.set('customer',form.elements.namedItem('customer').value);
  data.set('action','telegram_invite');
  data.set('operation',button.dataset.invite);
  try {
    const response = await fetch('/admin/telegram?tab=users',{method:'POST',body:data});
    const result = await response.json();
    if (result.error) { note.textContent = result.error; return; }
    if (result.revoked) { note.textContent = 'لینک لغو شد.'; return; }
    if (!result.url) throw new Error();
    field.value = result.url;
    field.hidden = false;
    try {
      await navigator.clipboard.writeText(result.url);
      note.textContent = 'کپی شد. لینک را خصوصی بفرستید تا مشتری Start بزند.';
    } catch {
      field.focus();
      field.select();
      note.textContent = 'لینک را از کادر بالا کپی کنید.';
    }
  } catch {
    note.textContent = 'دریافت پاسخ ممکن نشد. صفحه را تازه کنید.';
  } finally {
    buttons.forEach(el => el.disabled = false);
  }
});