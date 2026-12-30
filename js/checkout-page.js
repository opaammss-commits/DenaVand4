/**
 * DENAVAND — Checkout Interface Controller (Ready for future Iranian Payment Gateway)
 * Authoritatively recalculates discounts from catalog & campaign rules on every render
 * and re-validates usage caps on submission before persisting order & redemptions.
 * Explicitly does NOT simulate real bank payment success.
 */

import { Store } from './storage.js';
import { IRAN_PROVINCES } from '../data/admin-demo.js';
import { escapeHTML, formatToman, toEnglishDigits, toPersianDigits, showToast } from './utils.js';
import { getCartItems, clearCart } from './cart.js';
import {
  evaluateCartDiscounts,
  normalizeCode,
  recordDiscountRedemptions,
  validateSingleCoupon
} from './discount-engine.js';
import {
  fetchPaymentVerificationStatus,
  fetchPublicPaymentMethods,
  generateIdempotencyKey,
  initiateCheckoutPayment
} from './payment-client.js';

function renderCallbackVerificationView(root) {
  const params = new URLSearchParams(window.location.search);
  const orderId = (params.get('order') || '').trim();
  const tx = (params.get('tx') || '').trim();

  root.innerHTML = `
    <div class="panel" style="max-width:680px;margin-inline:auto;text-align:center;padding:2rem 1.5rem;">
      <h2 style="font-size:1.2rem;margin-bottom:0.65rem;">در حال استعلام نتیجه پرداخت از سرور...</h2>
      <p class="text-muted" style="font-size:0.86rem;margin:0;">
        برای حفظ امنیت، نتیجه پرداخت صرفاً بر اساس تأیید سروربه‌سرور با درگاه بانکی نمایش داده می‌شود و هیچ پارامتر مرورگر ملاک پرداخت موفق قرار نمی‌گیرد.
      </p>
    </div>`;

  fetchPaymentVerificationStatus({ orderId, tx }).then((res) => {
    if (res.ok && res.verifiedByServer && res.paymentStatus === 'paid') {
      Store.setAppliedCoupons([]);
      clearCart();
      root.innerHTML = `
        <div class="panel" style="max-width:680px;margin-inline:auto;border-color:var(--status-success);">
          <h2 style="font-size:1.25rem;margin-bottom:0.65rem;">پرداخت با موفقیت تأیید شد</h2>
          <p class="text-muted" style="font-size:0.88rem;margin-bottom:1rem;">
            تراکنش شما به‌صورت مستقل توسط سرور دِناوند با درگاه بانکی تأیید شده است.
          </p>
          <div class="summary-row"><span>شماره سفارش</span><strong class="mono">${escapeHTML(res.orderId || '—')}</strong></div>
          <div class="summary-row"><span>کد پیگیری بانکی</span><strong class="mono">${escapeHTML(res.referenceId || '—')}</strong></div>
          ${res.amountToman > 0 ? `<div class="summary-row summary-row--total"><span>مبلغ تأییدشده</span><strong class="tabular text-brand">${formatToman(res.amountToman)}</strong></div>` : ''}
          <div style="display:flex;gap:0.6rem;flex-wrap:wrap;margin-top:1.25rem;">
            <a href="/pages/account.html" class="btn btn-primary btn-sm">مشاهده سفارش‌ها</a>
            <a href="/pages/shop.html" class="btn btn-outline btn-sm">بازگشت به فروشگاه</a>
          </div>
        </div>`;
      return;
    }

    if (res.backendUnavailable) {
      root.innerHTML = `
        <div class="panel" style="max-width:680px;margin-inline:auto;border-color:var(--status-warning);">
          <h2 style="font-size:1.2rem;margin-bottom:0.65rem;">امکان تأیید پرداخت روی سرور وجود ندارد</h2>
          <div class="notice-bar notice-bar--warn" style="margin-bottom:1rem;" role="alert">
            سرویس استعلام وضعیت پرداخت (GET /api/checkout/payment-status) متصل نیست. برای حفظ امنیت، هیچ سفارشی بر اساس پارامترهای آدرس مرورگر «پرداخت‌شده» علامت‌گذاری نشد.
          </div>
          ${orderId ? `<div class="summary-row"><span>شناسه سفارش</span><strong class="mono">${escapeHTML(orderId)}</strong></div>` : ''}
          <div style="display:flex;gap:0.6rem;flex-wrap:wrap;margin-top:1.25rem;">
            <a href="/pages/checkout.html" class="btn btn-primary btn-sm">بازگشت به تسویه‌حساب</a>
            <a href="/pages/shop.html" class="btn btn-outline btn-sm">بازگشت به فروشگاه</a>
          </div>
        </div>`;
      return;
    }

    const statusLabel = res.paymentStatus === 'cancelled'
      ? 'پرداخت توسط کاربر لغو شد'
      : res.paymentStatus === 'amount_mismatch'
        ? 'عدم تطابق مبلغ پرداختی با فاکتور'
        : res.paymentStatus === 'pending' || res.paymentStatus === 'verifying'
          ? 'پرداخت در انتظار تأیید نهایی سرور'
          : 'پرداخت تأیید نشد';

    root.innerHTML = `
      <div class="panel" style="max-width:680px;margin-inline:auto;border-color:var(--status-error);">
        <h2 style="font-size:1.2rem;margin-bottom:0.65rem;">${escapeHTML(statusLabel)}</h2>
        <p class="text-muted" style="font-size:0.86rem;margin-bottom:1rem;">
          ${escapeHTML(res.message || 'تأیید سروربه‌سرور برای این تراکنش با موفقیت انجام نشد. سفارش شما به‌عنوان پرداخت‌شده ثبت نشده است.')}
        </p>
        ${res.orderId ? `<div class="summary-row"><span>شناسه سفارش</span><strong class="mono">${escapeHTML(res.orderId)}</strong></div>` : ''}
        <div style="display:flex;gap:0.6rem;flex-wrap:wrap;margin-top:1.25rem;">
          <a href="/pages/checkout.html" class="btn btn-primary btn-sm">تلاش مجدد برای پرداخت</a>
          <a href="/pages/cart.html" class="btn btn-outline btn-sm">بازگشت به سبد خرید</a>
        </div>
      </div>`;
  });
}

export function initCheckoutPage() {
  const root = document.getElementById('checkout-root');
  if (!root) return;

  // Step 5–8: Returning from payment gateway callback -> ALWAYS verify status from server
  const urlParams = new URLSearchParams(window.location.search);
  if (urlParams.has('payment_result')) {
    renderCallbackVerificationView(root);
    return;
  }

  const items = getCartItems();
  const settings = Store.getSettings();

  if (!items.length) {
    root.innerHTML = `
      <div class="empty-state">
        <h3>سبد خرید شما خالی است</h3>
        <p>برای تکمیل اطلاعات ارسال، ابتدا محصولی به سبد خرید اضافه کنید.</p>
        <a href="/pages/shop.html" class="btn btn-primary">بازگشت به فروشگاه</a>
      </div>`;
    return;
  }

  let shippingMethod = 'post';
  let couponFeedback = null;
  let orderSubmitted = false;
  let customerDraft = {
    name: Store.getAccount()?.name || '',
    phone: toEnglishDigits(Store.getAccount()?.phone || ''),
    email: Store.getAccount()?.email || ''
  };
  let gatewayState = {
    loading: true,
    backendUnavailable: false,
    methods: []
  };
  let formState = {
    province: Object.keys(IRAN_PROVINCES)[0],
    city: '',
    address: '',
    postal: '',
    note: '',
    payment: 'gateway-online',
    gatewayId: null
  };

  function getEvalCtx(codes, custObj) {
    return {
      items,
      products: Store.getProducts(),
      couponCodes: codes,
      customer: custObj || { ...customerDraft, id: Store.getAccount()?.id || '' },
      orders: Store.getOrders(),
      campaigns: Store.getDiscountCampaigns(),
      settings: Store.getDiscountSettings(),
      usageLog: Store.getDiscountUsageLog()
    };
  }

  function calcShipping(afterDiscount) {
    if (afterDiscount >= settings.freeShippingThreshold && shippingMethod === 'post') return 0;
    return shippingMethod === 'courier' ? settings.shippingCost + 75000 : settings.shippingCost;
  }

  function saveDomFormState() {
    const n = document.getElementById('co-name');
    const ph = document.getElementById('co-phone');
    const pr = document.getElementById('co-province');
    const ci = document.getElementById('co-city');
    const ad = document.getElementById('co-address');
    const po = document.getElementById('co-postal');
    const no = document.getElementById('co-note');
    const pay = root.querySelector('input[name="payment"]:checked');
    if (n) customerDraft.name = n.value;
    if (ph) customerDraft.phone = toEnglishDigits(ph.value);
    if (pr) formState.province = pr.value;
    if (ci) formState.city = ci.value;
    if (ad) formState.address = ad.value;
    if (po) formState.postal = toEnglishDigits(po.value);
    if (no) formState.note = no.value;
    if (pay) formState.payment = pay.value;
  }

  function render() {
    const storedCodes = Store.getAppliedCoupons();
    const evalRes = evaluateCartDiscounts(getEvalCtx(storedCodes));
    const ship = calcShipping(evalRes.finalSubtotal);
    const total = Math.max(0, evalRes.finalSubtotal + ship);
    const provinces = Object.keys(IRAN_PROVINCES);
    const invalidStored = evalRes.rejectedCoupons.filter((r) => storedCodes.includes(r.code));

    root.innerHTML = `
      <div class="notice-bar notice-bar--warn" style="margin-bottom:1.5rem;">
        توجه: این صفحه یک پیش‌نمایش آماده برای اتصال به درگاه پرداخت بانکی ایران (شاپرک) در سمت سرور است. ثبت پیش‌نویس، محاسبه و ثبت مصرف کد تخفیف به‌صورت واقعی در مخزن محلی انجام می‌شود، اما هیچ پرداخت بانکی واقعی صورت نمی‌گیرد.
      </div>

      <form id="checkout-form" novalidate>
        <div class="two-col-summary">
          <div class="panel" style="display:flex;flex-direction:column;gap:1.5rem;">
            <div>
              <h2 style="font-size:1.15rem;margin-bottom:1rem;">اطلاعات گیرنده</h2>
              <div class="form-grid">
                <div class="field">
                  <label for="co-name">نام و نام خانوادگی *</label>
                  <input id="co-name" class="input" required value="${escapeHTML(customerDraft.name)}" placeholder="مثلاً: آرش مهرابی" />
                  <span class="field-error" data-err="co-name"></span>
                </div>
                <div class="field">
                  <label for="co-phone">شماره موبایل ایران *</label>
                  <input id="co-phone" class="input mono" required value="${escapeHTML(customerDraft.phone)}" placeholder="09123456789" inputmode="numeric" />
                  <span class="field-error" data-err="co-phone"></span>
                </div>
                <div class="field">
                  <label for="co-province">استان *</label>
                  <select id="co-province" class="select" required>
                    ${provinces.map((p) => `<option value="${escapeHTML(p)}" ${p === formState.province ? 'selected' : ''}>${escapeHTML(p)}</option>`).join('')}
                  </select>
                </div>
                <div class="field">
                  <label for="co-city">شهر *</label>
                  <select id="co-city" class="select" required></select>
                </div>
                <div class="field span-2">
                  <label for="co-address">نشانی دقیق *</label>
                  <textarea id="co-address" class="textarea" required placeholder="خیابان، کوچه، پلاک، واحد...">${escapeHTML(formState.address)}</textarea>
                  <span class="field-error" data-err="co-address"></span>
                </div>
                <div class="field">
                  <label for="co-postal">کد پستی ۱۰ رقمی *</label>
                  <input id="co-postal" class="input mono" maxlength="10" required value="${escapeHTML(formState.postal)}" placeholder="1965812345" inputmode="numeric" />
                  <span class="field-error" data-err="co-postal"></span>
                </div>
                <div class="field">
                  <label for="co-note">توضیحات سفارش (اختیاری)</label>
                  <input id="co-note" class="input" value="${escapeHTML(formState.note)}" placeholder="زمان تحویل یا نکته بسته‌بندی" />
                </div>
              </div>
            </div>

            <div style="border-top:1px solid var(--divider-color);padding-top:1.25rem;">
              <h3 style="font-size:1.05rem;margin-bottom:0.75rem;">روش ارسال</h3>
              <label class="check-row" style="padding:0.75rem;border:1px solid var(--border-color);border-radius:var(--radius-sm);margin-bottom:0.5rem;">
                <span class="check-label">
                  <input type="radio" name="shipping" value="post" ${shippingMethod === 'post' ? 'checked' : ''} />
                  <span>ارسال پستی ایمن (۳ تا ۵ روز کاری)</span>
                </span>
                <span class="tabular text-muted">${evalRes.finalSubtotal >= settings.freeShippingThreshold ? 'رایگان' : formatToman(settings.shippingCost)}</span>
              </label>
              <label class="check-row" style="padding:0.75rem;border:1px solid var(--border-color);border-radius:var(--radius-sm);">
                <span class="check-label">
                  <input type="radio" name="shipping" value="courier" ${shippingMethod === 'courier' ? 'checked' : ''} />
                  <span>پیک اختصاصی تهران (هماهنگی تلفنی)</span>
                </span>
                <span class="tabular text-muted">${formatToman(settings.shippingCost + 75000)}</span>
              </label>
            </div>

            <div style="border-top:1px solid var(--divider-color);padding-top:1.25rem;">
              <h3 style="font-size:1.05rem;margin-bottom:0.75rem;">روش پرداخت</h3>
              ${gatewayState.loading ? `
                <div class="text-muted" style="font-size:0.82rem;padding:0.65rem 0;">در حال دریافت درگاه‌های فعال از سرور...</div>
              ` : gatewayState.methods.length > 0 ? gatewayState.methods.map((gw) => {
                const valueKey = `gateway:${gw.id}`;
                const checked = formState.payment === valueKey || (formState.payment === 'gateway-online' && gw.isDefault);
                return `
                  <label class="check-row" style="padding:0.75rem;border:1px solid var(--border-color);border-radius:var(--radius-sm);margin-bottom:0.5rem;">
                    <span class="check-label">
                      <input type="radio" name="payment" value="${escapeHTML(valueKey)}" ${checked ? 'checked' : ''} />
                      <span>
                        <strong>${escapeHTML(gw.displayName)}</strong>
                        ${gw.description ? `<br/><small class="text-muted">${escapeHTML(gw.description)}</small>` : ''}
                      </span>
                    </span>
                    <span class="text-muted" style="font-size:0.74rem;">${gw.ready ? 'آنلاین' : 'در حال راه‌اندازی'}</span>
                  </label>`;
              }).join('') : `
                <label class="check-row" style="padding:0.75rem;border:1px solid var(--border-color);border-radius:var(--radius-sm);margin-bottom:0.5rem;">
                  <span class="check-label">
                    <input type="radio" name="payment" value="gateway-online" ${formState.payment === 'gateway-online' ? 'checked' : ''} />
                    <span>
                      درگاه پرداخت آنلاین بانکی (اتصال از طریق سرور PHP)
                      <br/><small class="text-muted">${gatewayState.backendUnavailable
                        ? 'سرویس درگاه سرور هنوز متصل نشده است؛ هیچ پرداخت واقعی شبیه‌سازی نمی‌شود.'
                        : 'در حال حاضر هیچ درگاه پرداخت فعالی در پنل مدیریت تنظیم نشده است.'}</small>
                    </span>
                  </span>
                </label>`}
              <label class="check-row" style="padding:0.75rem;border:1px solid var(--border-color);border-radius:var(--radius-sm);">
                <span class="check-label">
                  <input type="radio" name="payment" value="card-transfer" ${formState.payment === 'card-transfer' ? 'checked' : ''} />
                  <span>کارت‌به‌کارت / هماهنگی مستقیم کارگاه</span>
                </span>
              </label>
            </div>
          </div>

          <div class="panel sticky-summary">
            <h3 style="font-size:1.05rem;margin-bottom:1rem;">خلاصه فاکتور</h3>
            <div style="display:flex;flex-direction:column;gap:0.65rem;padding-bottom:1rem;border-bottom:1px solid var(--divider-color);margin-bottom:1rem;">
              ${items.map((i) => {
                const ld = evalRes.itemDiscounts[i.variantKey];
                const lineOrig = ld ? ld.lineSubtotal : i.price * i.qty;
                const lineFinal = ld ? ld.finalLineTotal : i.price * i.qty;
                const lineDisc = ld ? ld.lineDiscount : 0;
                return `
                  <div style="display:flex;justify-content:space-between;gap:0.5rem;font-size:0.82rem;">
                    <span>${escapeHTML(i.title)} × ${toPersianDigits(i.qty)}</span>
                    <span class="tabular nowrap" style="text-align:left;">
                      ${lineDisc > 0 ? `<span class="price-old" style="font-size:0.72rem;margin-left:0.3rem;">${formatToman(lineOrig)}</span>` : ''}
                      ${formatToman(lineFinal)}
                    </span>
                  </div>`;
              }).join('')}
            </div>

            <div class="summary-row"><span>جمع کالاها</span><span class="tabular">${formatToman(evalRes.rawSubtotal)}</span></div>
            ${evalRes.appliedDiscounts.map((d) => `
              <div class="summary-row text-success">
                <span>${escapeHTML(d.title)}${d.couponCode ? ` (<span class="mono">${escapeHTML(d.couponCode)}</span>)` : ''}</span>
                <span class="tabular">- ${formatToman(d.amount)}</span>
              </div>`).join('')}
            <div class="summary-row"><span>هزینه ارسال</span><span class="tabular" id="co-ship-val">${ship === 0 ? 'رایگان' : formatToman(ship)}</span></div>
            <div class="summary-row summary-row--total"><span>جمع کل پیش‌فاکتور</span><span class="tabular text-brand" id="co-total-val">${formatToman(total)}</span></div>

            <div style="display:flex;gap:0.45rem;margin-top:1.1rem;">
              <input type="text" id="co-coupon-input" class="input mono" placeholder="کد تخفیف..." />
              <button type="button" class="btn btn-secondary btn-sm" id="co-coupon-apply">اعمال</button>
            </div>

            ${couponFeedback ? `<div class="coupon-feedback coupon-feedback--${couponFeedback.type}" role="status">${escapeHTML(couponFeedback.text)}</div>` : ''}
            ${invalidStored.length ? invalidStored.map((r) => `
              <div class="coupon-feedback coupon-feedback--error" role="alert">
                <span>کد <strong class="mono">${escapeHTML(r.code)}</strong> نامعتبر شد: ${escapeHTML(r.message)}</span>
                <button type="button" class="btn btn-ghost btn-sm" data-co-rm-coupon="${escapeHTML(r.code)}">حذف</button>
              </div>`).join('') : ''}

            ${evalRes.appliedCouponCodes.length ? `
              <div class="applied-coupon-list">
                ${evalRes.appliedCouponCodes.map((code) => `
                  <span class="applied-coupon-chip">
                    <strong class="mono">${escapeHTML(code)}</strong>
                    <button type="button" data-co-rm-coupon="${escapeHTML(code)}" aria-label="حذف کد">×</button>
                  </span>`).join('')}
              </div>` : ''}

            <button type="submit" class="btn btn-primary btn-block btn-lg" style="margin-top:1.25rem;" id="co-submit-btn">تسویه حساب</button>
          </div>
        </div>
      </form>

      <div id="checkout-result" style="margin-top:1.5rem;"></div>`;

    const provSelect = document.getElementById('co-province');
    const citySelect = document.getElementById('co-city');
    function syncCities() {
      const cities = IRAN_PROVINCES[provSelect.value] || [];
      citySelect.innerHTML = cities.map((c) => `<option value="${escapeHTML(c)}" ${c === formState.city ? 'selected' : ''}>${escapeHTML(c)}</option>`).join('');
      formState.city = citySelect.value;
    }
    syncCities();
    provSelect.addEventListener('change', () => {
      formState.province = provSelect.value;
      formState.city = '';
      syncCities();
    });

    root.querySelectorAll('input[name="shipping"]').forEach((r) => {
      r.addEventListener('change', (e) => {
        saveDomFormState();
        shippingMethod = e.target.value;
        const nextShip = calcShipping(evalRes.finalSubtotal);
        document.getElementById('co-ship-val').textContent = nextShip === 0 ? 'رایگان' : formatToman(nextShip);
        document.getElementById('co-total-val').textContent = formatToman(Math.max(0, evalRes.finalSubtotal + nextShip));
      });
    });

    document.getElementById('co-coupon-apply')?.addEventListener('click', () => {
      saveDomFormState();
      const raw = document.getElementById('co-coupon-input')?.value || '';
      const currentCodes = Store.getAppliedCoupons();
      const res = validateSingleCoupon({
        code: raw,
        existingCodes: currentCodes,
        ...getEvalCtx(currentCodes)
      });
      if (!res.ok) {
        couponFeedback = { type: 'error', text: res.message };
        showToast(res.message, 'error');
        render();
        return;
      }
      const nextCodes = evalRes.settings.allowStacking ? [...currentCodes, res.code] : [res.code];
      Store.setAppliedCoupons(nextCodes);
      couponFeedback = { type: 'success', text: res.message };
      showToast(res.message, 'success');
      render();
    });

    root.querySelectorAll('[data-co-rm-coupon]').forEach((btn) => {
      btn.addEventListener('click', () => {
        saveDomFormState();
        const rm = normalizeCode(btn.dataset.coRmCoupon);
        Store.setAppliedCoupons(Store.getAppliedCoupons().filter((c) => normalizeCode(c) !== rm));
        couponFeedback = { type: 'info', text: `کد «${rm}» حذف شد.` };
        render();
      });
    });

    document.getElementById('checkout-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      saveDomFormState();

      const setErr = (id, msg) => {
        const el = root.querySelector(`[data-err="${id}"]`);
        const input = document.getElementById(id);
        if (el) el.textContent = msg;
        input?.classList.toggle('is-invalid', Boolean(msg));
      };

      const name = customerDraft.name.trim();
      const phone = toEnglishDigits(customerDraft.phone.trim());
      const address = formState.address.trim();
      const postal = toEnglishDigits(formState.postal.trim());

      let valid = true;
      if (name.length < 3) { setErr('co-name', 'نام و نام خانوادگی معتبر وارد کنید.'); valid = false; } else setErr('co-name', '');
      if (!/^09\d{9}$/.test(phone)) { setErr('co-phone', 'شماره موبایل باید با 09 شروع شود و ۱۱ رقم باشد.'); valid = false; } else setErr('co-phone', '');
      if (address.length < 10) { setErr('co-address', 'لطفاً نشانی دقیق‌تری وارد کنید.'); valid = false; } else setErr('co-address', '');
      if (!/^\d{10}$/.test(postal)) { setErr('co-postal', 'کد پستی باید دقیقاً ۱۰ رقم باشد.'); valid = false; } else setErr('co-postal', '');

      if (!valid) {
        showToast('لطفاً خطاهای فرم را بررسی و اصلاح کنید.', 'error');
        return;
      }

      // Authoritative re-validation with real customer identity right before committing
      const customerObj = {
        id: Store.getAccount()?.id || '',
        name,
        email: Store.getAccount()?.email || '',
        phone
      };
      const appliedCodes = Store.getAppliedCoupons();
      const campaignsNow = Store.getDiscountCampaigns();
      const usageLogNow = Store.getDiscountUsageLog();
      const ordersNow = Store.getOrders();

      const finalEval = evaluateCartDiscounts({
        items,
        products: Store.getProducts(),
        couponCodes: appliedCodes,
        customer: customerObj,
        orders: ordersNow,
        campaigns: campaignsNow,
        settings: Store.getDiscountSettings(),
        usageLog: usageLogNow
      });

      // Block submit if user had a coupon applied that is ineligible for THIS phone/customer
      const newlyRejected = finalEval.rejectedCoupons.filter((r) => appliedCodes.includes(r.code));
      if (newlyRejected.length > 0) {
        couponFeedback = { type: 'error', text: `کد «${newlyRejected[0].code}» برای این سفارش معتبر نیست: ${newlyRejected[0].message}` };
        showToast(couponFeedback.text, 'error');
        render();
        return;
      }

      const finalShip = calcShipping(finalEval.finalSubtotal);
      const finalTotal = Math.max(0, finalEval.finalSubtotal + finalShip);

      // Step 2–4: When customer selects online gateway, request server-authoritative order + payment session.
      // Server MUST recompute prices/discounts/shipping strictly from DB and NEVER trust client totals.
      const isOnlineGateway = formState.payment === 'gateway-online' || String(formState.payment).startsWith('gateway:');
      let gatewayNotice = '';
      if (isOnlineGateway) {
        const chosenGatewayId = String(formState.payment).startsWith('gateway:')
          ? Number(String(formState.payment).split(':')[1]) || null
          : null;
        const submitBtn = document.getElementById('co-submit-btn');
        if (submitBtn) {
          submitBtn.disabled = true;
          submitBtn.textContent = 'در حال اتصال امن به سرور پرداخت...';
        }
        const payRes = await initiateCheckoutPayment({
          gatewayId: chosenGatewayId,
          idempotencyKey: generateIdempotencyKey(),
          shippingMethod,
          couponCodes: appliedCodes,
          customer: {
            name,
            phone,
            province: formState.province,
            city: formState.city,
            address,
            postalCode: postal,
            note: formState.note
          },
          items: items.map((i) => ({
            productId: i.id,
            variantKey: i.variantKey,
            qty: i.qty
          }))
        });

        if (payRes.ok && payRes.redirectUrl) {
          window.location.assign(payRes.redirectUrl);
          return;
        }

        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = 'تسویه حساب';
        }

        // If backend IS connected and returned a real error (e.g. invalid cart, disabled gateway), stop cleanly
        if (!payRes.backendUnavailable) {
          showToast(payRes.message || 'ایجاد نشست پرداخت در سرور ناموفق بود.', 'error');
          return;
        }

        gatewayNotice = payRes.message;
      }

      const orderId = `DNV-${Math.floor(2100 + Math.random() * 7800)}`;

      // Atomic redemption guard
      const redemption = recordDiscountRedemptions({
        orderId,
        orderTotal: finalTotal,
        customer: customerObj,
        evaluation: finalEval,
        campaigns: campaignsNow,
        usageLog: usageLogNow
      });

      if (!redemption.ok) {
        couponFeedback = { type: 'error', text: redemption.error };
        showToast(redemption.error, 'error');
        render();
        return;
      }

      const jalaliDate = (() => {
        try {
          return new Intl.DateTimeFormat('fa-IR-u-ca-persian', { year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
        } catch {
          return new Date().toISOString().slice(0, 10);
        }
      })();

      const orderRecord = {
        id: orderId,
        customer: name,
        customerId: customerObj.id,
        email: customerObj.email,
        phone: toPersianDigits(phone),
        city: formState.city || formState.province,
        province: formState.province,
        address,
        postalCode: postal,
        note: formState.note,
        date: jalaliDate,
        itemsCount: finalEval.totalQuantity,
        subtotal: finalEval.rawSubtotal,
        discountAmount: finalEval.totalDiscount,
        shippingCost: finalShip,
        total: finalTotal,
        appliedDiscounts: finalEval.appliedDiscounts,
        status: 'پیش‌نویس در انتظار پرداخت',
        statusKey: 'warning',
        items: finalEval.lines.map((l) => ({
          id: l.id,
          title: l.title,
          qty: l.qty,
          price: l.unitPrice,
          discount: l.lineDiscount
        }))
      };

      // Persist campaigns, usage log, and order record
      Store.setDiscountCampaigns(redemption.nextCampaigns);
      if (redemption.newLogEntries.length) {
        Store.addDiscountUsageEntries(redemption.newLogEntries);
      }
      Store.setOrders([orderRecord, ...ordersNow]);
      Store.setAppliedCoupons([]);
      clearCart();
      orderSubmitted = true;

      root.innerHTML = `
        <div class="panel" style="border-color:var(--brand-primary);">
          <h2 style="font-size:1.25rem;margin-bottom:0.5rem;">پیش‌نویس سفارش در انتظار پرداخت ثبت شد</h2>
          ${gatewayNotice ? `<div class="notice-bar notice-bar--warn" style="margin-bottom:1rem;" role="alert">${escapeHTML(gatewayNotice)}</div>` : ''}
          <p style="font-size:0.88rem;margin-bottom:1rem;">
            اطلاعات سفارش و تخفیف‌ها با شناسه <strong class="mono">${escapeHTML(orderId)}</strong> به‌صورت «در انتظار پرداخت» ثبت شدند. هیچ پرداخت بانکی واقعی انجام نشده و تا تأیید سروربه‌سرور درگاه، سفارش پرداخت‌شده محسوب نمی‌شود.
          </p>
          <div class="summary-row"><span>تحویل‌گیرنده</span><span>${escapeHTML(name)} · ${escapeHTML(toPersianDigits(phone))}</span></div>
          <div class="summary-row"><span>مقصد</span><span>${escapeHTML(formState.province)}، ${escapeHTML(formState.city)}</span></div>
          <div class="summary-row"><span>جمع کالاها</span><span class="tabular">${formatToman(finalEval.rawSubtotal)}</span></div>
          ${finalEval.totalDiscount > 0 ? `
            <div class="summary-row text-success">
              <span>مجموع تخفیف (${finalEval.appliedDiscounts.map((d) => d.couponCode || d.title).map(escapeHTML).join('، ')})</span>
              <strong class="tabular">- ${formatToman(finalEval.totalDiscount)}</strong>
            </div>` : ''}
          <div class="summary-row"><span>هزینه ارسال</span><span class="tabular">${finalShip === 0 ? 'رایگان' : formatToman(finalShip)}</span></div>
          <div class="summary-row summary-row--total"><span>مبلغ نهایی فاکتور</span><strong class="tabular text-brand">${formatToman(finalTotal)}</strong></div>
          <div style="display:flex;gap:0.6rem;flex-wrap:wrap;margin-top:1.25rem;">
            <a href="/pages/shop.html" class="btn btn-primary btn-sm">بازگشت به فروشگاه</a>
            <a href="/pages/admin.html" class="btn btn-outline btn-sm">مشاهده در پنل مدیریت</a>
          </div>
        </div>`;
      root.scrollIntoView({ behavior: 'smooth', block: 'start' });
      showToast('پیش‌نویس سفارش (در انتظار پرداخت) ثبت شد.', 'info');
    });
  }

  render();

  // Dynamically load public-safe active gateways configured by admin in database
  fetchPublicPaymentMethods().then((res) => {
    if (orderSubmitted) return;
    gatewayState = {
      loading: false,
      backendUnavailable: Boolean(res.backendUnavailable),
      methods: res.ok ? res.methods : []
    };
    const defaultMethod = gatewayState.methods.find((m) => m.isDefault) || gatewayState.methods[0];
    if (defaultMethod && formState.payment === 'gateway-online') {
      formState.payment = `gateway:${defaultMethod.id}`;
      formState.gatewayId = defaultMethod.id;
    }
    saveDomFormState();
    render();
  });
}
