/**
 * DENAVAND — Customer Account Controller (Frontend Prototype Only)
 * Login, Register, Recovery, Profile, Address CRUD, Orders, Wishlist, Recently Viewed & Settings.
 */

import { Store } from './storage.js';
import { escapeHTML, formatToman, renderMedia, showToast, toEnglishDigits, toPersianDigits } from './utils.js';
import { getWishlist, toggleWishlist } from './wishlist.js';
import { getAuthSession, restoreServerSession, loginWithMobilePassword, registerWithMobilePassword, logoutSession, requestPhoneVerificationOtp, resetPasswordWithOtp } from './auth-client.js';
import { fetchCustomerOrders, fetchCustomerProfile, updateCustomerProfile, createCustomerAddress, deleteCustomerAddress } from './orders-client.js';

export function initAccountPage() {
  const root = document.getElementById('account-root');
  if (!root) return;

  let activeTab = 'profile';
  let authMode = 'login';
  let authReady = false;
  let accountProfile = null;
  let customerOrders = [];

  async function loadAccountData() {
    const [profileRes, ordersRes] = await Promise.all([fetchCustomerProfile(), fetchCustomerOrders({ limit: 100 })]);
    if (!profileRes.ok || !profileRes.profile) throw new Error(profileRes.message || 'دریافت اطلاعات حساب ناموفق بود.');
    accountProfile = profileRes.profile;
    customerOrders = ordersRes.ok ? ordersRes.items : [];
  }

  function render() {
    if (!authReady) {
      root.innerHTML = '<div class="panel text-muted">در حال بررسی نشست امن حساب کاربری...</div>';
      return;
    }
    const acc = accountProfile ? { loggedIn: true, id: accountProfile.id, name: accountProfile.name, phone: accountProfile.mobile, email: accountProfile.email, addresses: accountProfile.addresses || [] } : { loggedIn: false, name: '', phone: '', email: '', addresses: [] };
    const orders = customerOrders;
    const products = Store.getProducts();

    if (!acc.loggedIn) {
      root.innerHTML = `
        <div class="container-narrow" style="padding-inline:0;max-width:460px;margin-inline:auto;">
          <div class="notice-bar" style="margin-bottom:1.25rem;">
            ورود و ثبت‌نام با شماره موبایل و رمز عبور انجام می‌شود. اطلاعات حساب و سفارش‌ها فقط پس از تأیید سرور نمایش داده می‌شوند.
          </div>
          <div class="panel">
            <div class="filter-tabs" style="margin-bottom:1.25rem;">
              <button type="button" class="filter-tab ${authMode === 'login' ? 'active' : ''}" data-auth-mode="login">ورود</button>
              <button type="button" class="filter-tab ${authMode === 'register' ? 'active' : ''}" data-auth-mode="register">ثبت‌نام</button>
              <button type="button" class="filter-tab ${authMode === 'recover' ? 'active' : ''}" data-auth-mode="recover">بازیابی رمز</button>
            </div>

            ${authMode === 'login' ? `
              <form id="auth-login-form" style="display:flex;flex-direction:column;gap:1rem;" novalidate>
                <div class="field">
                  <label for="login-mobile">شماره موبایل</label>
                  <input id="login-mobile" class="input mono" inputmode="numeric" autocomplete="tel" placeholder="09123456789" required />
                </div>
                <div class="field">
                  <label for="login-pass">رمز عبور</label>
                  <input id="login-pass" type="password" class="input" placeholder="حداقل ۶ کاراکتر" required />
                </div>
                <span class="field-error" id="auth-err"></span>
                <button type="submit" class="btn btn-primary btn-block">ورود امن به حساب</button>
              </form>` : ''}

            ${authMode === 'register' ? `
              <form id="auth-reg-form" style="display:flex;flex-direction:column;gap:1rem;" novalidate>
                <div class="field">
                  <label for="reg-name">نام و نام خانوادگی</label>
                  <input id="reg-name" class="input" placeholder="نام کامل" required />
                </div>
                <div class="field">
                  <label for="reg-phone">شماره موبایل</label>
                  <input id="reg-phone" class="input mono" placeholder="09123456789" required />
                </div>
                <div class="field">
                  <label for="reg-password">رمز عبور</label>
                  <input id="reg-password" type="password" class="input" autocomplete="new-password" required />
                </div>
                <div class="field">
                  <label for="reg-otp">کد تأیید پیامکی</label>
                  <input id="reg-otp" class="input mono" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required />
                  <button type="button" class="btn btn-ghost btn-sm" id="reg-send-otp">ارسال کد تأیید</button>
                </div>
                <span class="field-error" id="auth-err"></span>
                <button type="submit" class="btn btn-primary btn-block">ایجاد حساب کاربری</button>
              </form>` : ''}

            ${authMode === 'recover' ? `
              <form id="auth-rec-form" style="display:flex;flex-direction:column;gap:1rem;">
                <div class="field"><label for="rec-mobile">شماره موبایل</label><input id="rec-mobile" class="input mono" inputmode="numeric" required /></div>
                <div class="field"><label for="rec-otp">کد پیامکی</label><input id="rec-otp" class="input mono" inputmode="numeric" maxlength="6" required /><button type="button" class="btn btn-ghost btn-sm" id="rec-send-otp">ارسال کد بازیابی</button></div>
                <div class="field"><label for="rec-password">رمز عبور جدید</label><input id="rec-password" type="password" class="input" required /></div>
                <button type="submit" class="btn btn-primary btn-block">ثبت رمز عبور جدید</button>
              </form>` : ''}
          </div>
        </div>`;

      root.querySelectorAll('[data-auth-mode]').forEach((b) =>
        b.addEventListener('click', () => { authMode = b.dataset.authMode; render(); })
      );

      root.querySelector('#auth-login-form')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const mobile = toEnglishDigits(document.getElementById('login-mobile').value.trim());
        const password = document.getElementById('login-pass').value;
        const error = document.getElementById('auth-err');
        const result = await loginWithMobilePassword({ mobile, password });
        if (!result.ok) { error.textContent = result.message || 'ورود انجام نشد.'; return; }
        if (result.requiresSmsOtp || result.user?.role !== 'customer') {
          await logoutSession();
          error.textContent = 'این صفحه فقط برای حساب مشتریان است.';
          return;
        }
        try { await loadAccountData(); authReady = true; showToast('با موفقیت وارد حساب شدید.', 'success'); render(); }
        catch (loadError) { error.textContent = loadError.message || 'دریافت اطلاعات حساب ناموفق بود.'; }
      });

      root.querySelector('#reg-send-otp')?.addEventListener('click', async () => {
        const mobile = toEnglishDigits(document.getElementById('reg-phone').value.trim());
        const result = await requestPhoneVerificationOtp(mobile, { purpose: 'register' });
        showToast(result.message || (result.ok ? 'کد ارسال شد.' : 'ارسال کد ناموفق بود.'), result.ok ? 'success' : 'error');
      });

      root.querySelector('#auth-reg-form')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const name = document.getElementById('reg-name').value.trim();
        const mobile = toEnglishDigits(document.getElementById('reg-phone').value.trim());
        const password = document.getElementById('reg-password').value;
        const otpCode = toEnglishDigits(document.getElementById('reg-otp').value.trim());
        const error = document.getElementById('auth-err');
        if (name.length < 3 || !/^09\d{9}$/.test(mobile) || password.length < 8 || !/^\d{6}$/.test(otpCode)) {
          error.textContent = 'نام، شماره موبایل، رمز حداقل ۸ کاراکتری و کد پیامکی ۶ رقمی را بررسی کنید.';
          return;
        }
        const result = await registerWithMobilePassword({ mobile, password, otpCode });
        if (!result.ok || !result.user || !getAuthSession().authenticated) {
          error.textContent = result.message || 'ثبت‌نام ناموفق بود.';
          return;
        }
        try {
          const saved = await updateCustomerProfile({ name, email: '' });
          if (!saved.ok) throw new Error(saved.message || 'ذخیره نام حساب ناموفق بود.');
          accountProfile = saved.profile;
          customerOrders = [];
          authReady = true;
          showToast('حساب کاربری ایجاد شد.', 'success');
          render();
        } catch (saveError) {
          error.textContent = saveError.message || 'تکمیل اطلاعات حساب ناموفق بود.';
        }
      });

      root.querySelector('#rec-send-otp')?.addEventListener('click', async () => {
        const mobile = toEnglishDigits(document.getElementById('rec-mobile').value.trim());
        const result = await requestPhoneVerificationOtp(mobile, { purpose: 'reset_password' });
        showToast(result.message || (result.ok ? 'کد بازیابی ارسال شد.' : 'ارسال کد ناموفق بود.'), result.ok ? 'success' : 'error');
      });

      root.querySelector('#auth-rec-form')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const mobile = toEnglishDigits(document.getElementById('rec-mobile').value.trim());
        const otpCode = toEnglishDigits(document.getElementById('rec-otp').value.trim());
        const newPassword = document.getElementById('rec-password').value;
        const result = await resetPasswordWithOtp({ mobile, otpCode, newPassword });
        showToast(result.message || 'بازیابی رمز انجام نشد.', result.ok ? 'success' : 'error');
        if (result.ok) authMode = 'login';
        render();
      });
      return;
    }

    const tabs = [
      { id: 'profile', label: 'اطلاعات کاربری' },
      { id: 'orders', label: 'تاریخچه سفارش‌ها' },
      { id: 'addresses', label: 'نشانی‌های ارسال' },
      { id: 'wishlist', label: 'علاقه‌مندی‌ها' },
      { id: 'recent', label: 'بازدیدهای اخیر' },
      { id: 'settings', label: 'تنظیمات حساب' }
    ];

    const wishProds = getWishlist().map((id) => products.find((p) => p.id === id)).filter(Boolean);
    const recentProds = Store.getRecentlyViewed().map((id) => products.find((p) => p.id === id)).filter(Boolean);

    root.innerHTML = `
      <div class="account-layout">
        <nav class="account-nav" aria-label="بخش‌های حساب کاربری">
          <div style="padding:0.75rem 1rem;border-bottom:1px solid var(--divider-color);margin-bottom:0.5rem;">
            <strong style="display:block;font-size:0.95rem;color:var(--text-heading);">${escapeHTML(acc.name)}</strong>
            <span class="text-muted" style="font-size:0.75rem;">${escapeHTML(acc.email)}</span>
          </div>
          ${tabs.map((t) => `<button type="button" class="account-nav-btn ${t.id === activeTab ? 'active' : ''}" data-acc-tab="${t.id}">${t.label}</button>`).join('')}
          <button type="button" class="account-nav-btn text-error" id="acc-logout-btn" style="margin-top:0.5rem;border-top:1px solid var(--divider-color);">خروج از حساب</button>
        </nav>

        <div class="panel">
          ${activeTab === 'profile' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">اطلاعات شخصی</h2>
            <form id="profile-form" class="form-grid">
              <div class="field"><label>نام و نام خانوادگی</label><input id="prof-name" class="input" value="${escapeHTML(acc.name)}" /></div>
              <div class="field"><label>شماره موبایل</label><input id="prof-phone" class="input" value="${escapeHTML(acc.phone)}" readonly /></div>
              <div class="field span-2"><label>ایمیل</label><input id="prof-email" type="email" class="input" value="${escapeHTML(acc.email)}" /></div>
              <div class="span-2"><button type="submit" class="btn btn-primary">ذخیره تغییرات</button></div>
            </form>` : ''}

          ${activeTab === 'orders' ? `
            <h2 style="font-size:1.2rem;margin-bottom:0.5rem;">تاریخچه سفارش‌ها</h2>
            <p class="text-muted" style="font-size:0.8rem;margin-bottom:1rem;">سفارش‌های ثبت‌شده در حساب شما از پایگاه‌داده دریافت می‌شوند.</p>
            <div class="table-wrap">
              <table class="admin-table">
                <thead><tr><th>شماره سفارش</th><th>تاریخ</th><th>اقلام</th><th>مبلغ کل</th><th>وضعیت</th></tr></thead>
                <tbody>
                  ${orders.length ? orders.map((o) => `
                    <tr>
                      <td class="mono">${escapeHTML(o.id)}</td>
                      <td class="tabular">${escapeHTML(o.date)}</td>
                      <td class="tabular">${toPersianDigits(o.itemsCount)} کالا</td>
                      <td class="tabular">${formatToman(o.total)}</td>
                      <td><span class="status-text status-text--${o.statusKey}">${escapeHTML(({pending_payment:'در انتظار پرداخت',paid:'پرداخت‌شده',processing:'در حال تولید',ready_to_ship:'آماده ارسال',shipped:'ارسال‌شده',delivered:'تحویل‌شده',cancelled:'لغوشده',refunded:'مستردشده'})[o.status] || o.status)}</span></td>
                    </tr>`).join('') : '<tr><td colspan="5" class="text-muted">هنوز سفارشی ثبت نشده است.</td></tr>'}
                </tbody>
              </table>
            </div>` : ''}

          ${activeTab === 'addresses' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">مدیریت نشانی‌ها</h2>
            <div style="display:flex;flex-direction:column;gap:0.75rem;margin-bottom:1.5rem;">
              ${(acc.addresses || []).map((a) => `
                <div style="padding:1rem;border:1px solid var(--border-color);border-radius:var(--radius-sm);display:flex;justify-content:space-between;gap:1rem;">
                  <div>
                    <strong style="font-size:0.9rem;color:var(--text-heading);">${escapeHTML(a.title)}</strong>
                    <div class="text-secondary" style="font-size:0.82rem;margin-top:4px;">${escapeHTML(a.province)}، ${escapeHTML(a.city)} — ${escapeHTML(a.address)}</div>
                    <div class="text-muted mono" style="font-size:0.74rem;margin-top:2px;">کد پستی: ${escapeHTML(a.postalCode)}</div>
                  </div>
                  <button type="button" class="btn btn-ghost btn-sm text-error" data-del-addr="${escapeHTML(a.id)}">حذف</button>
                </div>`).join('') || '<p class="text-muted">هنوز نشانی ثبت نشده است.</p>'}
            </div>
            <form id="add-addr-form" class="form-grid" style="border-top:1px solid var(--divider-color);padding-top:1.25rem;">
              <div class="field"><label>عنوان نشانی</label><input id="ad-title" class="input" placeholder="مثلاً: محل کار" required /></div>
              <div class="field"><label>استان</label><input id="ad-province" class="input" placeholder="تهران" required /></div>
              <div class="field"><label>شهر</label><input id="ad-city" class="input" placeholder="تهران" required /></div>
              <div class="field span-2"><label>نشانی کامل</label><input id="ad-line" class="input" required /></div>
              <div class="field"><label>کد پستی</label><input id="ad-postal" class="input mono" maxlength="10" required /></div>
              <div class="field"><label class="check-label"><input id="ad-default" type="checkbox"> نشانی پیش‌فرض</label></div>
              <div class="span-2"><button type="submit" class="btn btn-secondary">افزودن نشانی جدید</button></div>
            </form>` : ''}

          ${activeTab === 'wishlist' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">علاقه‌مندی‌های شما</h2>
            ${wishProds.length ? `
              <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:1rem;">
                ${wishProds.map((p) => `
                  <div style="border:1px solid var(--border-color);border-radius:var(--radius-sm);overflow:hidden;">
                    <a href="/pages/product.html?id=${encodeURIComponent(p.id)}" style="display:block;aspect-ratio:1/1;">${renderMedia(p, p.title)}</a>
                    <div style="padding:0.75rem;">
                      <a href="/pages/product.html?id=${encodeURIComponent(p.id)}" style="font-size:0.84rem;display:block;margin-bottom:4px;">${escapeHTML(p.title)}</a>
                      <div style="display:flex;justify-content:space-between;align-items:center;">
                        <span class="price-current tabular" style="font-size:0.8rem;">${formatToman(p.price)}</span>
                        <button type="button" class="text-error" style="font-size:0.74rem;" data-acc-unwish="${escapeHTML(p.id)}">حذف</button>
                      </div>
                    </div>
                  </div>`).join('')}
              </div>` : '<p class="text-muted">لیست علاقه‌مندی‌های شما خالی است.</p>'}` : ''}

          ${activeTab === 'recent' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">بازدیدهای اخیر</h2>
            ${recentProds.length ? `
              <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:1rem;">
                ${recentProds.map((p) => `
                  <a href="/pages/product.html?id=${encodeURIComponent(p.id)}" style="border:1px solid var(--border-color);border-radius:var(--radius-sm);overflow:hidden;display:block;">
                    <div style="aspect-ratio:1/1;">${renderMedia(p, p.title)}</div>
                    <div style="padding:0.7rem;font-size:0.82rem;">${escapeHTML(p.title)}</div>
                  </a>`).join('')}
              </div>` : '<p class="text-muted">هنوز محصولی مشاهده نکرده‌اید.</p>'}` : ''}

          ${activeTab === 'settings' ? `
            <h2 style="font-size:1.2rem;margin-bottom:1rem;">تنظیمات حساب</h2>
            <p class="text-secondary" style="font-size:0.88rem;line-height:1.8;">تنظیمات اطلاع‌رسانی سفارش‌ها و تغییر رمز عبور امن پس از راه‌اندازی بک‌اند PHP/MySQL در این بخش در دسترس خواهد بود.</p>` : ''}
        </div>
      </div>`;

    root.querySelectorAll('[data-acc-tab]').forEach((b) =>
      b.addEventListener('click', () => { activeTab = b.dataset.accTab; render(); })
    );

    root.querySelector('#acc-logout-btn')?.addEventListener('click', async () => {
      const result = await logoutSession();
      if (!result.ok) { showToast(result.message || 'خروج از حساب ناموفق بود.', 'error'); return; }
      accountProfile = null;
      customerOrders = [];
      showToast('از حساب کاربری خارج شدید.', 'info');
      render();
    });

    root.querySelector('#profile-form')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const result = await updateCustomerProfile({
        name: document.getElementById('prof-name').value.trim(),
        email: document.getElementById('prof-email').value.trim()
      });
      if (!result.ok || !result.profile) { showToast(result.message || 'ذخیره اطلاعات کاربری ناموفق بود.', 'error'); return; }
      accountProfile = result.profile;
      showToast('اطلاعات حساب در پایگاه‌داده ذخیره شد.', 'success');
      render();
    });

    root.querySelector('#add-addr-form')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const result = await createCustomerAddress({
        title: document.getElementById('ad-title').value.trim(),
        province: document.getElementById('ad-province').value.trim(),
        city: document.getElementById('ad-city').value.trim(),
        address: document.getElementById('ad-line').value.trim(),
        postalCode: toEnglishDigits(document.getElementById('ad-postal').value.trim()),
        isDefault: document.getElementById('ad-default').checked
      });
      if (!result.ok) { showToast(result.message || 'ذخیره نشانی ناموفق بود.', 'error'); return; }
      try { await loadAccountData(); showToast('نشانی در پایگاه‌داده ذخیره شد.', 'success'); render(); }
      catch (error) { showToast(error.message || 'بازیابی نشانی‌ها ناموفق بود.', 'error'); }
    });

    root.querySelectorAll('[data-del-addr]').forEach((button) => button.addEventListener('click', async () => {
      const result = await deleteCustomerAddress(button.dataset.delAddr);
      if (!result.ok) { showToast(result.message || 'حذف نشانی ناموفق بود.', 'error'); return; }
      try { await loadAccountData(); showToast('نشانی حذف شد.', 'success'); render(); }
      catch (error) { showToast(error.message || 'بازیابی نشانی‌ها ناموفق بود.', 'error'); }
    }));

    root.querySelectorAll('[data-acc-unwish]').forEach((b) =>
      b.addEventListener('click', () => { toggleWishlist(b.dataset.accUnwish); render(); })
    );
  }

  render();
  restoreServerSession().then(async (result) => {
    const session = getAuthSession();
    if (result.ok && session.authenticated && session.user?.role === 'customer') {
      try { await loadAccountData(); }
      catch (error) { showToast(error.message || 'دریافت اطلاعات حساب ناموفق بود.', 'error'); }
    } else if (result.ok && session.authenticated && session.user?.role !== 'customer') {
      await logoutSession();
    }
    authReady = true;
    render();
  }).catch(() => { authReady = true; render(); });
}
