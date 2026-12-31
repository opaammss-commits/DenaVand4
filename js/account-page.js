/**
 * DENAVAND — Server-backed customer account.
 * Authentication and sessions are exclusively handled by the PHP API.
 */

import { Store } from './storage.js';
import { escapeHTML, formatToman, renderMedia, showToast } from './utils.js';
import { getWishlist, toggleWishlist } from './wishlist.js';
import {
  getAuthSession,
  restoreServerSession,
  requestPhoneVerificationOtp,
  verifyPhoneOtp,
  registerWithMobilePassword,
  resetPasswordWithOtp,
  logoutSession
} from './auth-client.js';

export function initAccountPage() {
  const root = document.getElementById('account-root');
  if (!root) return;

  let mode = 'login';
  let otpSent = false;
  let pendingMobile = '';
  let busy = false;
  let activeTab = 'profile';

  const setStatus = (message, isError = false) => {
    const el = root.querySelector('#account-auth-status');
    if (el) {
      el.textContent = message || '';
      el.classList.toggle('text-error', isError);
    }
  };

  function renderAuth() {
    const titles = { login: 'ورود با پیامک', register: 'ساخت حساب کاربری', recover: 'بازیابی رمز عبور' };
    root.innerHTML = `
      <div class="container-narrow" style="padding-inline:0;max-width:460px;margin-inline:auto;">
        <div class="panel">
          <h2 style="font-size:1.2rem;margin-bottom:1rem;">${titles[mode]}</h2>
          <div class="filter-tabs" style="margin-bottom:1.25rem;">
            <button type="button" class="filter-tab ${mode === 'login' ? 'active' : ''}" data-auth-mode="login">ورود</button>
            <button type="button" class="filter-tab ${mode === 'register' ? 'active' : ''}" data-auth-mode="register">ثبت‌نام</button>
            <button type="button" class="filter-tab ${mode === 'recover' ? 'active' : ''}" data-auth-mode="recover">بازیابی رمز</button>
          </div>
          <form id="account-auth-form" style="display:flex;flex-direction:column;gap:1rem;">
            <div class="field">
              <label for="account-mobile">شماره موبایل</label>
              <input id="account-mobile" class="input mono" type="tel" inputmode="numeric" autocomplete="tel" placeholder="09123456789" value="${escapeHTML(pendingMobile)}" ${otpSent ? "readonly" : ""} required />
            </div>
            ${mode === 'register' ? `
              <div class="field"><label for="account-display-name">نام و نام خانوادگی</label><input id="account-display-name" class="input" type="text" maxlength="120" autocomplete="name" required /></div>
              <div class="field"><label for="account-password">رمز عبور (حداقل ۸ نویسه، حروف و عدد)</label><input id="account-password" class="input" type="password" autocomplete="new-password" minlength="8" required /></div>
              <div class="field"><label for="account-password-confirm">تکرار رمز عبور</label><input id="account-password-confirm" class="input" type="password" autocomplete="new-password" minlength="8" required /></div>
            ` : ''}
            ${mode === 'recover' && otpSent ? `
              <div class="field"><label for="account-new-password">رمز عبور جدید</label><input id="account-new-password" class="input" type="password" autocomplete="new-password" minlength="8" required /></div>
              <div class="field"><label for="account-new-password-confirm">تکرار رمز عبور جدید</label><input id="account-new-password-confirm" class="input" type="password" autocomplete="new-password" minlength="8" required /></div>
            ` : ''}
            ${otpSent ? `
              <div class="field"><label for="account-otp">کد تأیید پیامکی</label><input id="account-otp" class="input mono" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="کد ۶ رقمی" required /></div>
              <button type="button" id="account-resend-otp" class="btn btn-ghost btn-block">ارسال مجدد کد</button>
            ` : ''}
            <div id="account-auth-status" class="field-error" role="status" aria-live="polite"></div>
            ${!otpSent
              ? '<button type="button" id="account-send-otp" class="btn btn-primary btn-block">ارسال کد پیامکی</button>'
              : '<button type="submit" class="btn btn-primary btn-block">تأیید و ادامه</button>'}
          </form>
          <p class="text-muted" style="font-size:.78rem;line-height:1.8;margin-top:1rem;">کد تأیید فقط از طریق پیامک واقعی سرور ارسال می‌شود. در صورت غیرفعال بودن سرویس پیامک، ورود یا ثبت‌نام انجام نخواهد شد.</p>
        </div>
      </div>`;

    root.querySelectorAll('[data-auth-mode]').forEach((button) => {
      button.addEventListener('click', () => {
        mode = button.dataset.authMode;
        otpSent = false;
        pendingMobile = '';
        renderAuth();
      });
    });

    root.querySelector('#account-send-otp')?.addEventListener('click', async () => {
      if (busy) return;
      const mobile = root.querySelector('#account-mobile')?.value.trim() || '';
      busy = true;
      const button = root.querySelector('#account-send-otp');
      button.disabled = true;
      button.textContent = 'در حال ارسال…';
      const purpose = mode === 'login' ? 'customer_login' : mode === 'recover' ? 'reset_password' : 'register';
      const result = await requestPhoneVerificationOtp(mobile, { purpose });
      busy = false;
      if (!result.ok) {
        setStatus(result.message || 'ارسال پیامک انجام نشد.', true);
        button.disabled = false;
        button.textContent = 'ارسال کد پیامکی';
        return;
      }
      pendingMobile = mobile;
      otpSent = true;
      renderAuth();
      setStatus(result.message || 'کد تأیید ارسال شد.');
    });

    root.querySelector('#account-resend-otp')?.addEventListener('click', async () => {
      if (busy || !pendingMobile) return;
      busy = true;
      const button = root.querySelector('#account-resend-otp');
      button.disabled = true;
      button.textContent = 'در حال ارسال…';
      const purpose = mode === 'login' ? 'customer_login' : mode === 'recover' ? 'reset_password' : 'register';
      const result = await requestPhoneVerificationOtp(pendingMobile, { purpose });
      busy = false;
      if (!result.ok) {
        setStatus(result.message || 'ارسال مجدد پیامک انجام نشد.', true);
        button.disabled = false;
        button.textContent = 'ارسال مجدد کد';
        return;
      }
      setStatus(result.message || 'کد جدید ارسال شد.');
      button.disabled = false;
      button.textContent = 'ارسال مجدد کد';
    });

    root.querySelector('#account-auth-form')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (busy || !otpSent) return;
      const mobile = root.querySelector('#account-mobile')?.value.trim() || pendingMobile;
      const otpCode = root.querySelector('#account-otp')?.value.trim() || '';
      busy = true;
      const submit = root.querySelector('button[type="submit"]');
      if (submit) { submit.disabled = true; submit.textContent = 'در حال بررسی…'; }

      let result;
      if (mode === 'login') {
        result = await verifyPhoneOtp(mobile, otpCode, { purpose: 'customer_login' });
      } else if (mode === 'register') {
        const password = root.querySelector('#account-password')?.value || '';
        const confirm = root.querySelector('#account-password-confirm')?.value || '';
        if (password !== confirm) {
          busy = false;
          setStatus('رمز عبور و تکرار آن یکسان نیستند.', true);
          if (submit) { submit.disabled = false; submit.textContent = 'تأیید و ادامه'; }
          return;
        }
        const displayName = root.querySelector('#account-display-name')?.value.trim() || '';
        if (displayName.length < 3) {
          busy = false;
          setStatus('نام و نام خانوادگی را وارد کنید.', true);
          if (submit) { submit.disabled = false; submit.textContent = 'تأیید و ادامه'; }
          return;
        }
        result = await registerWithMobilePassword({ mobile, password, otpCode, displayName });
      } else {
        const password = root.querySelector('#account-new-password')?.value || '';
        const confirm = root.querySelector('#account-new-password-confirm')?.value || '';
        if (password !== confirm) {
          busy = false;
          setStatus('رمز عبور جدید و تکرار آن یکسان نیستند.', true);
          if (submit) { submit.disabled = false; submit.textContent = 'تأیید و ادامه'; }
          return;
        }
        result = await resetPasswordWithOtp({ mobile, otpCode, newPassword: password });
      }

      busy = false;
      if (!result?.ok) {
        setStatus(result?.message || 'درخواست انجام نشد.', true);
        if (submit) { submit.disabled = false; submit.textContent = 'تأیید و ادامه'; }
        return;
      }

      if (mode === 'recover') {
        showToast(result.message || 'رمز عبور تغییر کرد. اکنون وارد شوید.', 'success');
        mode = 'login';
        otpSent = false;
        pendingMobile = mobile;
        renderAuth();
        return;
      }

      const session = getAuthSession();
      if (session.authenticated && session.user) {
        showToast(mode === 'register' ? 'حساب کاربری ساخته شد.' : 'با موفقیت وارد شدید.', 'success');
        activeTab = 'profile';
        renderDashboard();
      } else {
        setStatus('سرور نشست معتبر ایجاد نکرد؛ لطفاً دوباره تلاش کنید.', true);
        if (submit) { submit.disabled = false; submit.textContent = 'تأیید و ادامه'; }
      }
    });
  }

  function renderDashboard() {
    const session = getAuthSession();
    const user = session.user;
    if (!session.authenticated || !user) {
      renderAuth();
      return;
    }

    const products = Store.getProducts();
    const wishProds = getWishlist().map((id) => products.find((p) => p.id === id)).filter(Boolean);
    const recentProds = Store.getRecentlyViewed().map((id) => products.find((p) => p.id === id)).filter(Boolean);
    const tabs = [
      { id: 'profile', label: 'اطلاعات حساب' },
      { id: 'orders', label: 'سفارش‌ها' },
      { id: 'wishlist', label: 'علاقه‌مندی‌ها' },
      { id: 'recent', label: 'بازدیدهای اخیر' },
      { id: 'settings', label: 'تنظیمات' }
    ];

    root.innerHTML = `
      <div class="account-layout">
        <nav class="account-nav" aria-label="بخش‌های حساب کاربری">
          <div style="padding:.75rem 1rem;border-bottom:1px solid var(--divider-color);margin-bottom:.5rem;">
            <strong style="display:block;font-size:.95rem;color:var(--text-heading);">${escapeHTML(user.displayName || 'کاربر دِناوند')}</strong>
            <span class="text-muted mono" style="font-size:.75rem;">${escapeHTML(user.mobile)}</span>
            <span class="text-muted" style="display:block;font-size:.7rem;margin-top:5px;">ورود تأییدشده با پیامک</span>
          </div>
          ${tabs.map((tab) => `<button type="button" class="account-nav-btn ${tab.id === activeTab ? 'active' : ''}" data-acc-tab="${tab.id}">${tab.label}</button>`).join('')}
          <button type="button" class="account-nav-btn text-error" id="acc-logout-btn" style="margin-top:.5rem;border-top:1px solid var(--divider-color);">خروج از حساب</button>
        </nav>
        <div class="panel">
          ${activeTab === 'profile' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">اطلاعات حساب کاربری</h2>
            <div class="form-grid">
              <div class="field"><label>شماره موبایل تأییدشده</label><input class="input mono" value="${escapeHTML(user.mobile)}" readonly /></div>
              <div class="field"><label>نام نمایشی</label><input class="input" value="${escapeHTML(user.displayName || '—')}" readonly /></div>
            </div>
            <p class="text-muted" style="font-size:.8rem;margin-top:1rem;line-height:1.8;">اطلاعات هویتی از نشست معتبر سرور دریافت شده‌اند؛ اطلاعات ورود در مرورگر ذخیره نمی‌شود.</p>
          ` : ''}
          ${activeTab === 'orders' ? `
            <h2 style="font-size:1.2rem;margin-bottom:.75rem;">سفارش‌های من</h2>
            <p class="text-muted" style="line-height:1.9;">هنوز سفارش ثبت‌شده‌ای از سرور برای این حساب دریافت نشده است. سفارش‌های نمایشی مرورگر در این بخش نشان داده نمی‌شوند.</p>
          ` : ''}
          ${activeTab === 'wishlist' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">علاقه‌مندی‌ها</h2>
            ${wishProds.length ? `<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:1rem;">${wishProds.map((p) => `
              <div style="border:1px solid var(--border-color);border-radius:var(--radius-sm);overflow:hidden;">
                <a href="/pages/product.html?id=${encodeURIComponent(p.id)}" style="display:block;aspect-ratio:1/1;">${renderMedia(p, p.title)}</a>
                <div style="padding:.75rem;"><a href="/pages/product.html?id=${encodeURIComponent(p.id)}">${escapeHTML(p.title)}</a>
                  <div style="display:flex;justify-content:space-between;margin-top:.5rem;"><span class="price-current">${formatToman(p.price)}</span><button type="button" class="text-error" data-acc-unwish="${escapeHTML(p.id)}">حذف</button></div>
                </div>
              </div>`).join('')}</div>` : '<p class="text-muted">لیست علاقه‌مندی‌ها خالی است.</p>'}
          ` : ''}
          ${activeTab === 'recent' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">بازدیدهای اخیر</h2>
            ${recentProds.length ? `<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:1rem;">${recentProds.map((p) => `
              <a href="/pages/product.html?id=${encodeURIComponent(p.id)}" style="border:1px solid var(--border-color);border-radius:var(--radius-sm);overflow:hidden;display:block;">
                <div style="aspect-ratio:1/1;">${renderMedia(p, p.title)}</div><div style="padding:.7rem;">${escapeHTML(p.title)}</div>
              </a>`).join('')}</div>` : '<p class="text-muted">هنوز محصولی مشاهده نکرده‌اید.</p>'}
          ` : ''}
          ${activeTab === 'settings' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">امنیت حساب</h2>
            <p class="text-muted" style="line-height:1.9;">ورود به حساب مشتری با کد یک‌بارمصرف پیامکی انجام می‌شود. برای خروج، از دکمه «خروج از حساب» استفاده کنید تا نشست سمت سرور نیز باطل شود.</p>
          ` : ''}
        </div>
      </div>`;

    root.querySelectorAll('[data-acc-tab]').forEach((button) => {
      button.addEventListener('click', () => { activeTab = button.dataset.accTab; renderDashboard(); });
    });
    root.querySelector('#acc-logout-btn')?.addEventListener('click', async () => {
      const result = await logoutSession();
      if (!result.ok) {
        showToast(result.message || 'خروج از حساب انجام نشد.', 'error');
        return;
      }
      showToast('از حساب خارج شدید.', 'success');
      mode = 'login';
      otpSent = false;
      pendingMobile = '';
      renderAuth();
    });
    root.querySelectorAll('[data-acc-unwish]').forEach((button) => {
      button.addEventListener('click', () => { toggleWishlist(button.dataset.accUnwish); renderDashboard(); });
    });
  }

  root.innerHTML = '<div class="panel"><p class="text-muted">در حال بررسی نشست امن…</p></div>';
  restoreServerSession().finally(() => {
    const session = getAuthSession();
    if (session.authenticated) renderDashboard();
    else renderAuth();
  });
}
