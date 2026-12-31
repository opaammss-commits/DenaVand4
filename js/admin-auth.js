import {
  getAuthSession,
  isServerAuthenticated,
  loginWithMobilePassword,
  logoutSession,
  restoreServerSession,
  verifyPhoneOtp
} from './auth-client.js';
import { escapeHTML } from './utils.js';
import { Store } from './storage.js';

const ADMIN_ROLES = new Set(['owner', 'customer_support', 'order_manager']);

export async function guardAdminAccess(mountAdmin) {
  const root = document.getElementById('admin-app');
  if (!root) return;

  const restored = await restoreServerSession();
  const session = getAuthSession();
  if (restored.ok && isServerAuthenticated() && ADMIN_ROLES.has(session.user?.role)) {
    await showDashboard(root, mountAdmin);
    return;
  }
  if (session.authenticated) await logoutSession();
  showLogin(root, mountAdmin);
}

function showLogin(root, mountAdmin, error = '') {
  root.innerHTML = `
    <main class="auth-page" style="min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:var(--bg-primary);direction:rtl;">
      <section class="auth-card" style="width:min(100%,440px);padding:2rem;border:1px solid var(--border);border-radius:18px;background:var(--surface);box-shadow:var(--shadow-lg);">
        <div style="text-align:center;margin-bottom:1.5rem;">
          <div style="font-size:1.35rem;font-weight:800;color:var(--text-heading);letter-spacing:.08em;">DENAVAND</div>
          <h1 style="font-size:1.15rem;margin:.8rem 0 .35rem;color:var(--text-heading);">ورود امن به مدیریت</h1>
          <p style="font-size:.88rem;color:var(--text-muted);margin:0;">برای ورود، شماره موبایل و رمز عبور مدیر را وارد کنید.</p>
        </div>
        ${error ? `<div class="notice-bar notice-bar--error" role="alert">${escapeHTML(error)}</div>` : ''}
        <form id="dnv-admin-login-form" novalidate>
          <div class="field">
            <label for="dnv-admin-mobile">شماره موبایل</label>
            <input id="dnv-admin-mobile" class="input" name="mobile" type="tel" inputmode="numeric" autocomplete="username" placeholder="09xxxxxxxxx" required />
          </div>
          <div class="field">
            <label for="dnv-admin-password">رمز عبور</label>
            <input id="dnv-admin-password" class="input" name="password" type="password" autocomplete="current-password" required />
          </div>
          <button class="btn btn-primary btn-block" id="dnv-admin-submit" type="submit">ورود به پنل مدیریت</button>
        </form>
        <p style="margin:1rem 0 0;text-align:center;color:var(--text-muted);font-size:.75rem;">ورود مدیران با تأیید دومرحله‌ای پیامکی انجام می‌شود.</p>
      </section>
    </main>`;

  root.querySelector('#dnv-admin-login-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = root.querySelector('#dnv-admin-submit');
    const data = new FormData(form);
    const mobile = String(data.get('mobile') || '').trim();
    const password = String(data.get('password') || '');
    button.disabled = true;
    button.textContent = 'در حال بررسی…';
    const result = await loginWithMobilePassword({ mobile, password });
    button.disabled = false;
    button.textContent = 'ورود به پنل مدیریت';

    if (result.ok && result.requiresSmsOtp) {
      showOtp(root, mobile, mountAdmin);
      return;
    }
    if (result.ok && result.user && ADMIN_ROLES.has(result.user.role) && isServerAuthenticated()) {
      await showDashboard(root, mountAdmin);
      return;
    }
    if (result.ok && result.user && !ADMIN_ROLES.has(result.user.role)) {
      await logoutSession();
    }
    showLogin(root, mountAdmin, result.message || 'ورود انجام نشد. اطلاعات را بررسی کنید.');
  });
}

function showOtp(root, mobile, mountAdmin, error = '') {
  root.innerHTML = `
    <main class="auth-page" style="min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:var(--bg-primary);direction:rtl;">
      <section class="auth-card" style="width:min(100%,440px);padding:2rem;border:1px solid var(--border);border-radius:18px;background:var(--surface);box-shadow:var(--shadow-lg);">
        <div style="text-align:center;margin-bottom:1.5rem;">
          <div style="font-size:1.35rem;font-weight:800;color:var(--text-heading);letter-spacing:.08em;">DENAVAND</div>
          <h1 style="font-size:1.15rem;margin:.8rem 0 .35rem;color:var(--text-heading);">تأیید دومرحله‌ای</h1>
          <p style="font-size:.88rem;color:var(--text-muted);margin:0;">کد ارسال‌شده به شماره ${escapeHTML(mobile)} را وارد کنید.</p>
        </div>
        ${error ? `<div class="notice-bar notice-bar--error" role="alert">${escapeHTML(error)}</div>` : ''}
        <form id="dnv-admin-otp-form" novalidate>
          <div class="field">
            <label for="dnv-admin-otp">کد پیامکی ۶ رقمی</label>
            <input id="dnv-admin-otp" class="input" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required />
          </div>
          <button class="btn btn-primary btn-block" id="dnv-admin-otp-submit" type="submit">تأیید و ورود</button>
        </form>
        <button class="btn btn-ghost btn-block" id="dnv-admin-back" type="button" style="margin-top:.7rem;">بازگشت به ورود</button>
      </section>
    </main>`;

  root.querySelector('#dnv-admin-back')?.addEventListener('click', () => showLogin(root, mountAdmin));
  root.querySelector('#dnv-admin-otp-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = root.querySelector('#dnv-admin-otp-submit');
    const code = String(new FormData(event.currentTarget).get('otp') || '').replace(/\D/g, '');
    if (!/^\d{6}$/.test(code)) {
      showOtp(root, mobile, mountAdmin, 'کد تأیید باید ۶ رقم باشد.');
      return;
    }
    button.disabled = true;
    button.textContent = 'در حال تأیید…';
    const result = await verifyPhoneOtp(mobile, code, { purpose: 'admin_login' });
    const session = getAuthSession();
    if (result.ok && result.data?.authenticated === true && isServerAuthenticated() && ADMIN_ROLES.has(session.user?.role)) {
      await showDashboard(root, mountAdmin);
      return;
    }
    showOtp(root, mobile, mountAdmin, result.message || result.data?.message || 'کد تأیید معتبر نیست یا منقضی شده است.');
  });
}

async function showDashboard(root, mountAdmin) {
  const owner = getAuthSession().user?.role === 'owner';
  const [catalogResult, siteResult, homepageResult] = await Promise.all([
    Store.loadCatalogFromServer(),
    Store.loadSiteSettingsFromServer({ admin: owner }),
    Store.loadHomepageFromServer({ admin: owner })
  ]);
  mountAdmin();

  if (!catalogResult.ok && ['unavailable', 'preview'].includes(catalogResult.status)) {
    const main = document.querySelector('.admin-main');
    if (main && !main.querySelector('#dnv-catalog-unavailable')) {
      const banner = document.createElement('div');
      banner.id = 'dnv-catalog-unavailable';
      banner.className = 'notice-bar notice-bar--warn';
      banner.setAttribute('role', 'alert');
      banner.textContent = catalogResult.status === 'preview'
        ? 'حالت پیش‌نمایش توسعه: تغییرات کاتالوگ فقط در حافظه مرورگر باقی می‌مانند و در پایگاه‌داده ذخیره نمی‌شوند.'
        : (catalogResult.message || 'سرویس کاتالوگ در دسترس نیست؛ اطلاعات نمایشی جایگزین داده واقعی نمی‌شود.');
      main.prepend(banner);
    }
  }

  const actions = document.querySelector('.admin-topbar-actions');
  if (!actions || actions.querySelector('#dnv-admin-logout')) return;
  const button = document.createElement('button');
  button.type = 'button';
  button.id = 'dnv-admin-logout';
  button.className = 'btn btn-outline btn-sm';
  button.textContent = 'خروج امن';
  button.addEventListener('click', async () => {
    button.disabled = true;
    const result = await logoutSession();
    if (result.ok) {
      showLogin(root, mountAdmin);
      return;
    }
    button.disabled = false;
    button.textContent = 'خروج ناموفق؛ تلاش دوباره';
  });
  actions.appendChild(button);
}
