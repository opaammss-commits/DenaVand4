import { normalizeIranMobile } from './auth-client.js';

const root = document.getElementById('admin-app');
if (!root) throw new Error('Admin root not found.');
let pendingMobile = '';
let pendingPassword = '';

function renderForm(mode = 'login', message = '') {
  const otp = mode === 'otp';
  root.innerHTML = `
    <main class="admin-content" style="max-width:460px;margin:8vh auto;padding:2rem;">
      <section class="admin-card" style="padding:2rem;">
        <div style="text-align:center;margin-bottom:1.5rem">
          <div class="brand-logo-text" style="font-size:1.5rem">DENAVAND</div>
          <h1 style="font-size:1.25rem;margin:.8rem 0">ورود امن به پنل مدیریت</h1>
          <p class="text-muted" style="font-size:.85rem">برای ادامه، احراز هویت مدیر و تأیید پیامکی الزامی است.</p>
        </div>
        <form id="admin-auth-form" novalidate>
          ${otp ? `
            <label class="form-label" for="admin-otp">کد تأیید پیامکی</label>
            <input class="form-control" id="admin-otp" name="otpCode" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required />
          ` : `
            <label class="form-label" for="admin-mobile">شماره موبایل مدیر</label>
            <input class="form-control" id="admin-mobile" name="mobile" inputmode="tel" autocomplete="username" required />
            <label class="form-label" for="admin-password" style="margin-top:1rem">رمز عبور</label>
            <input class="form-control" id="admin-password" name="password" type="password" autocomplete="current-password" required />
          `}
          <p id="admin-auth-error" role="alert" style="color:var(--color-danger,#c44);min-height:1.5rem;margin:.8rem 0">${message}</p>
          <button class="btn btn-primary btn-block" id="admin-auth-submit" type="submit">${otp ? 'تأیید و ورود' : 'ورود و ارسال کد پیامکی'}</button>
        </form>
      </section>
    </main>`;
  document.getElementById('admin-auth-form').addEventListener('submit', submitForm);
}

async function api(path, body) {
  const response = await fetch(path, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    body: JSON.stringify(body)
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok || data.ok === false) throw new Error(data.message || 'درخواست ناموفق بود.');
  return data;
}

async function enterAdmin() {
  const response = await fetch('/api/admin/me', { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await response.json().catch(() => ({}));
  const role = data?.user?.role;
  if (!response.ok || !['owner', 'customer_support', 'order_manager'].includes(role)) {
    renderForm('login', data.message || (data.authenticated ? 'این حساب دسترسی مدیریت ندارد.' : ''));
    return;
  }
  await import('./admin.js');
  document.dispatchEvent(new Event('DOMContentLoaded'));
}

async function submitForm(event) {
  event.preventDefault();
  const button = document.getElementById('admin-auth-submit');
  const error = document.getElementById('admin-auth-error');
  button.disabled = true;
  error.textContent = '';
  try {
    if (!pendingMobile) {
      const mobile = normalizeIranMobile(document.getElementById('admin-mobile').value);
      const password = document.getElementById('admin-password').value;
      if (!/^09\d{9}$/.test(mobile) || !password) throw new Error('شماره موبایل و رمز عبور معتبر وارد کنید.');
      const result = await api('/api/auth/login', { mobile, password });
      if (result.requiresAdminOtp !== true) throw new Error('ورود مدیر نیازمند تأیید پیامکی است.');
      pendingMobile = mobile;
      pendingPassword = password;
      renderForm('otp', 'کد تأیید به شماره مدیر ارسال شد.');
      return;
    }
    const otpCode = document.getElementById('admin-otp').value.replace(/\D/g, '');
    if (!/^\d{4,8}$/.test(otpCode)) throw new Error('کد پیامکی معتبر وارد کنید.');
    await api('/api/auth/admin/verify-otp', { mobile: pendingMobile, otpCode, password: pendingPassword });
    pendingMobile = '';
    pendingPassword = '';
    await enterAdmin();
  } catch (e) {
    error.textContent = e?.message || 'خطای ناشناخته.';
  } finally {
    const current = document.getElementById('admin-auth-submit');
    if (current) current.disabled = false;
  }
}

enterAdmin().catch(() => renderForm('login', 'ارتباط با سرویس احراز هویت برقرار نشد.'));
