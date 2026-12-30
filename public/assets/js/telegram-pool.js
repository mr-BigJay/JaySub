(() => {
  const form = document.getElementById('tg-add');
  if (!form) return;
  const input = document.getElementById('tg-link');
  const note = document.getElementById('tg-note');
  let sending = false;
  form.addEventListener('submit', event => {
    event.preventDefault();
    if (sending) return;
    try {
      const node = window.JaySubOutboundImport.parse(input.value.trim());
      form.elements.node.value = JSON.stringify(node);
    } catch {
      note.textContent = 'یک لینک معتبر VLESS، VMess، Trojan یا Shadowsocks وارد کنید.';
      return;
    }
    sending = true;
    input.value = '';
    note.textContent = 'در حال ذخیره و بررسی اتصال…';
    form.submit();
  });
  input.addEventListener('paste', event => {
    const link = event.clipboardData?.getData('text/plain')?.trim();
    if (!link) return;
    event.preventDefault();
    input.value = link;
    form.requestSubmit();
  });
})();
