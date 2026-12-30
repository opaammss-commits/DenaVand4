/**
 * DENAVAND — Checkout Interface Controller
 * Displays local estimates only; all prices, stock, shipping and discounts are recalculated by PHP/MySQL.
 * No order or payment success is simulated or persisted locally.
 */

import { Store } from './storage.js';
import { IRAN_PROVINCES } from '../data/admin-demo.js';
import { escapeHTML, formatToman, toEnglishDigits, toPersianDigits, showToast } from './utils.js';
import { getCartItems, clearCart } from './cart.js';
import {
  evaluateCartDiscounts,
  normalizeCode,
  // coupon eligibility is checked by the server at checkout
} from './discount-engine.js';
import {
  fetchPaymentVerificationStatus,
  fetchPublicPaymentMethods,
  fetchPublicCheckoutSettings,
  createCheckoutOrder,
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
      try { sessionStorage.removeItem('denavand_checkout_order_key'); } catch {}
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
  let settings = Store.getSettings();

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
  let activeOrderIdempotencyKey = (() => { try { return sessionStorage.getItem('denavand_checkout_order_key') || null; } catch { return null; } })();
  let customerDraft = {
    name: Store.getAccount()?.name || '',
    phone: toEnglishDigits(Store.getAccount()?.phone || ''),
    email: Store.getAccount()?.email || ''
  };
  let gatewayState = {
    loading: true,
    backendUnavailable: false,
    methods: [],
    manualTransferEnabled: false,
    manualTransferInstructions: '',
    checkoutReady: false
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
    return shippingMethod === 'courier' ? settings.shippingCost + Number(settings.courierExtra || 0) : settings.shippingCost;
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
    const invalidStored = Store.getDiscountCampaigns().length ? evalRes.rejectedCoupons.filter((r) => storedCodes.includes(r.code)) : [];

    root.innerHTML = `
      <div class="notice-bar notice-bar--warn" style="margin-bottom:1.5rem;">
        مبلغ نهایی، تخفیف، هزینه ارسال و موجودی فقط در سرور محاسبه و ثبت می‌شوند. اگر سرویس سفارش یا پرداخت در دسترس نباشد، سفارش محلی یا پرداخت موفق ساختگی ایجاد نخواهد شد.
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
                <span class="tabular text-muted">${formatToman(settings.shippingCost + Number(settings.courierExtra || 0))}</span>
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
              ${gatewayState.manualTransferEnabled ? `<label class="check-row" style="padding:0.75rem;border:1px solid var(--border-color);border-radius:var(--radius-sm);">
                <span class="check-label">
                  <input type="radio" name="payment" value="card-transfer" ${formState.payment === 'card-transfer' ? 'checked' : ''} />
                  <span>کارت‌به‌کارت / هماهنگی مستقیم کارگاه</span>
                </span>
              </label>` : ''}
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
                ${storedCodes.map((code) => `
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
      const code = normalizeCode(document.getElementById('co-coupon-input')?.value || '');
      const currentCodes = Store.getAppliedCoupons();
      if (!/^[A-Z0-9_-]{3,64}$/.test(code)) {
        couponFeedback = { type: 'error', text: 'کد تخفیف معتبر وارد کنید.' };
        showToast(couponFeedback.text, 'error');
        render();
        return;
      }
      if (currentCodes.includes(code)) {
        couponFeedback = { type: 'info', text: 'این کد قبلاً به سفارش اضافه شده است.' };
        showToast(couponFeedback.text, 'info');
        render();
        return;
      }
      Store.setAppliedCoupons([...currentCodes, code]);
      couponFeedback = { type: 'info', text: 'کد ثبت شد؛ اعتبار و مبلغ تخفیف هنگام ثبت سفارش در سرور بررسی می‌شود.' };
      showToast(couponFeedback.text, 'info');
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

      if (!activeOrderIdempotencyKey) {
        try { activeOrderIdempotencyKey = generateIdempotencyKey(); sessionStorage.setItem('denavand_checkout_order_key', activeOrderIdempotencyKey); }
        catch { activeOrderIdempotencyKey = null; showToast('مرورگر شما امکان ایجاد شناسه امن سفارش را ندارد؛ از مرورگر به‌روز استفاده کنید.', 'error'); return; }
      }
      const idempotencyKey = activeOrderIdempotencyKey;
      const checkoutPayload = {
        idempotencyKey,
        shippingMethod,
        couponCodes: Store.getAppliedCoupons(),
        customer: {
          name,
          phone,
          email: Store.getAccount()?.email || '',
          province: formState.province,
          city: formState.city,
          address,
          postalCode: postal,
          note: formState.note
        },
        items: items.map((item) => ({
          productId: item.id,
          variantKey: item.variantKey,
          color: item.color,
          size: item.size,
          customText: item.customText,
          qty: item.qty
        }))
      };
      const submitBtn = document.getElementById('co-submit-btn');
      const setSubmitting = (busy, label = 'تسویه حساب') => {
        if (submitBtn) { submitBtn.disabled = busy; submitBtn.textContent = label; }
      };

      const isOnlineGateway = formState.payment === 'gateway-online' || String(formState.payment).startsWith('gateway:');
      if (isOnlineGateway) {
        const chosenGatewayId = String(formState.payment).startsWith('gateway:')
          ? Number(String(formState.payment).split(':')[1]) || null
          : null;
        setSubmitting(true, 'در حال اتصال امن به درگاه...');
        const payRes = await initiateCheckoutPayment({ ...checkoutPayload, gatewayId: chosenGatewayId });
        if (!payRes.ok && payRes.pending) {
          setSubmitting(false);
          orderSubmitted = true;
          root.innerHTML = `
            <div class="panel" style="border-color:var(--status-warning);">
              <h2 style="font-size:1.2rem;margin-bottom:.65rem;">وضعیت درخواست پرداخت در حال بررسی است</h2>
              <p style="font-size:.88rem;line-height:1.9;">پاسخ قطعی از درگاه دریافت نشده است. برای جلوگیری از برداشت تکراری، پرداخت دیگری ایجاد نکنید. سفارش شما در وضعیت بررسی باقی مانده است.</p>
              <div class="summary-row"><span>شماره سفارش</span><strong class="mono">${escapeHTML(payRes.orderId || '—')}</strong></div>
              <div class="summary-row"><span>شناسه تراکنش</span><strong class="mono">${escapeHTML(String(payRes.transactionId || '—'))}</strong></div>
              <div class="notice-bar notice-bar--warn" role="status" style="margin-top:1rem;">${escapeHTML(payRes.message || 'در صورت ادامه وضعیت، با پشتیبانی فروشگاه تماس بگیرید.')}</div>
              <div style="display:flex;gap:.6rem;flex-wrap:wrap;margin-top:1.25rem;">
                <button type="button" id="co-check-payment-status" class="btn btn-primary btn-sm">استعلام وضعیت پرداخت</button>
                <a href="/pages/account.html" class="btn btn-outline btn-sm">پیگیری سفارش‌ها</a>
                <a href="/pages/shop.html" class="btn btn-outline btn-sm">بازگشت به فروشگاه</a>
              </div>
            </div>`;
          root.querySelector('#co-check-payment-status')?.addEventListener('click', async (event) => {
            const button = event.currentTarget;
            button.disabled = true;
            const statusRes = await fetchPaymentVerificationStatus({ orderId: payRes.orderId, tx: payRes.transactionId });
            button.disabled = false;
            if (statusRes.ok && statusRes.verifiedByServer && statusRes.paymentStatus === 'paid') {
              Store.setAppliedCoupons([]);
              clearCart();
              try { sessionStorage.removeItem('denavand_checkout_order_key'); } catch {}
              root.innerHTML = `<div class="panel" style="border-color:var(--status-success);"><h2>پرداخت با موفقیت تأیید شد</h2><p>شماره سفارش: <strong class="mono">${escapeHTML(statusRes.orderId)}</strong></p><p>شماره مرجع: <strong class="mono">${escapeHTML(statusRes.referenceId)}</strong></p><p>مبلغ تأییدشده: <strong>${formatToman(statusRes.amountToman)}</strong></p><a href="/pages/account.html" class="btn btn-primary btn-sm">مشاهده سفارش‌ها</a></div>`;
            } else if (statusRes.ok && statusRes.paymentStatus === 'pending') {
              showToast('درگاه هنوز نتیجه قطعی اعلام نکرده است؛ از پرداخت مجدد خودداری کنید.', 'info');
            } else if (statusRes.ok && ['failed','cancelled','amount_mismatch'].includes(statusRes.paymentStatus)) {
              showToast('پرداخت تأیید نشد. می‌توانید صفحه را تازه‌سازی کرده و دوباره تلاش کنید.', 'error');
              const retry = document.createElement('button');retry.type='button';retry.className='btn btn-secondary btn-sm';retry.textContent='تلاش مجدد';retry.addEventListener('click',()=>window.location.reload());button.parentElement.appendChild(retry);
            } else {
              showToast(statusRes.message || 'استعلام وضعیت پرداخت ناموفق بود.', 'error');
            }
          });
          root.scrollIntoView({ behavior: 'smooth', block: 'start' });
          return;
        }
        if (!payRes.ok || !payRes.redirectUrl) {
          setSubmitting(false);
          showToast(payRes.message || 'سرویس پرداخت آنلاین در دسترس نیست؛ هیچ پرداخت موفقی ثبت نشد.', 'error');
          return;
        }
        window.location.assign(payRes.redirectUrl);
        return;
      }

      if (formState.payment === 'card-transfer') {
        if (!gatewayState.manualTransferEnabled || !gatewayState.checkoutReady) {
          showToast('پرداخت کارت‌به‌کارت هنوز توسط مدیر فروشگاه پیکربندی نشده است.', 'error');
          return;
        }
        setSubmitting(true, 'در حال ثبت امن سفارش...');
        const orderRes = await createCheckoutOrder({ ...checkoutPayload, paymentMethod: 'card-transfer' });
        if (!orderRes.ok || !orderRes.order) {
          setSubmitting(false);
          showToast(orderRes.message || 'ثبت سفارش در پایگاه‌داده ناموفق بود.', 'error');
          return;
        }
        const order = orderRes.order;
        Store.setAppliedCoupons([]);
        clearCart();
        activeOrderIdempotencyKey = null;
        try { sessionStorage.removeItem('denavand_checkout_order_key'); } catch {}
        orderSubmitted = true;
        root.innerHTML = `
          <div class="panel" style="border-color:var(--brand-primary);">
            <h2 style="font-size:1.25rem;margin-bottom:0.5rem;">سفارش با موفقیت ثبت شد؛ در انتظار تأیید پرداخت</h2>
            <p style="font-size:0.88rem;margin-bottom:1rem;">سفارش در پایگاه‌داده ثبت شده است. تا بررسی و تأیید پرداخت توسط فروشگاه، وضعیت آن پرداخت‌نشده باقی می‌ماند.</p>
            <div class="summary-row"><span>شماره سفارش</span><strong class="mono">${escapeHTML(order.id || '—')}</strong></div>
            <div class="summary-row"><span>جمع کالاها</span><span class="tabular">${formatToman(Number(order.subtotal || 0))}</span></div>
            <div class="summary-row"><span>تخفیف</span><span class="tabular">- ${formatToman(Number(order.discountAmount || 0))}</span></div>
            <div class="summary-row"><span>هزینه ارسال</span><span class="tabular">${formatToman(Number(order.shippingCost || 0))}</span></div>
            <div class="summary-row summary-row--total"><span>مبلغ قابل پرداخت</span><strong class="tabular text-brand">${formatToman(Number(order.total || 0))}</strong></div>
            <div class="notice-bar notice-bar--warn" style="margin-top:1rem;" role="status">${escapeHTML(gatewayState.manualTransferInstructions || 'برای هماهنگی پرداخت با پشتیبانی فروشگاه تماس بگیرید.')}</div>
            <div style="display:flex;gap:0.6rem;flex-wrap:wrap;margin-top:1.25rem;">
              <a href="/pages/account.html" class="btn btn-primary btn-sm">مشاهده سفارش‌ها</a>
              <a href="/pages/shop.html" class="btn btn-outline btn-sm">بازگشت به فروشگاه</a>
            </div>
          </div>`;
        root.scrollIntoView({ behavior: 'smooth', block: 'start' });
        return;
      }

      showToast('روش پرداخت انتخاب‌شده معتبر نیست.', 'error');
    });
  }

  render();

  // Load only public-safe payment methods and checkout settings from the backend.
  Promise.all([fetchPublicPaymentMethods(), fetchPublicCheckoutSettings()]).then(([methodsRes, settingsRes]) => {
    if (orderSubmitted) return;
    const checkout = settingsRes.settings || {};
    if (checkout.ready) settings = { ...settings, shippingCost: Number(checkout.shippingCost || 0), freeShippingThreshold: Number(checkout.freeShippingThreshold || 0), courierExtra: Number(checkout.courierExtra || 0) };
    gatewayState = {
      loading: false,
      backendUnavailable: Boolean(methodsRes.backendUnavailable || settingsRes.backendUnavailable),
      methods: methodsRes.ok ? methodsRes.methods : [],
      manualTransferEnabled: Boolean(checkout.ready && checkout.manualTransferEnabled),
      manualTransferInstructions: String(checkout.manualTransferInstructions || ''),
      checkoutReady: Boolean(checkout.ready)
    };
    const defaultMethod = gatewayState.methods.find((method) => method.isDefault) || gatewayState.methods[0];
    if (defaultMethod && formState.payment === 'gateway-online') {
      formState.payment = `gateway:${defaultMethod.id}`;
      formState.gatewayId = defaultMethod.id;
    } else if (!defaultMethod && formState.payment === 'gateway-online' && gatewayState.manualTransferEnabled) {
      formState.payment = 'card-transfer';
    }
    saveDomFormState();
    render();
  });

}
