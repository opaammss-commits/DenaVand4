const form = document.querySelector('#owner-setup-form');
const button = document.querySelector('#owner-setup-submit');
const status = document.querySelector('#owner-setup-status');

form?.addEventListener('submit', async (event) => {
  event.preventDefault();
  const data = new FormData(form);
  const password = String(data.get('password') || '');
  if (password !== document.querySelector('#password-confirm')?.value) {
    status.textContent = 'رمز عبور و تکرار آن یکسان نیستند.';
    return;
  }
  button.disabled = true;
  button.textContent = 'در حال ساخت حساب…';
  status.textContent = '';
  try {
    const response = await fetch('/api/auth/owner/bootstrap', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({
        bootstrapToken: String(data.get('bootstrapToken') || ''),
        mobile: String(data.get('mobile') || ''),
        displayName: String(data.get('displayName') || ''),
        password
      })
    });
    const result = await response.json().catch(() => ({}));
    status.textContent = result.message || (response.ok ? 'حساب ساخته شد.' : 'ساخت حساب انجام نشد.');
    if (response.ok && result.ok) {
      form.reset();
      button.textContent = 'حساب ساخته شد';
    } else {
      button.disabled = false;
      button.textContent = 'ایجاد حساب Owner';
    }
  } catch {
    status.textContent = 'ارتباط با سرور برقرار نشد.';
    button.disabled = false;
    button.textContent = 'ایجاد حساب Owner';
  }
});
