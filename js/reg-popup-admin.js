/**
 * DENAVAND — Admin Dashboard: Complete Registration Popup Management Studio
 * Sidebar section: «مدیریت پنجره ثبت‌نام»
 *
 * Allows full non-technical customization of:
 *  - General & Behavior settings (delay, repeat frequency, dismiss rules, device & page rules)
 *  - RTL Persian content & labels (register + login modes + terms + SMS-ready notice)
 *  - Visual styling, 4 presets, custom/theme-adaptive colors, typography, spacing, shadows, logo & image uploads
 *  - Live reactive preview across Desktop / Tablet / Mobile & Dark / Light / Dim themes
 *  - Save draft, Publish (via PUT /api/admin/settings/registration-popup), Restore defaults, Validation & API spec
 *
 * NOTE: Until backend routes are connected, changes persist ONLY as a local browser preview draft.
 * No fake server persistence is ever claimed.
 */

import { Store } from './storage.js';
import { ICONS } from './icons.js';
import { AUTH_ENDPOINTS, fetchPublicPopupConfig, saveAdminPopupConfig } from './auth-client.js';
import {
  ALWAYS_EXCLUDED_PAGES,
  DEFAULT_REG_POPUP_CONFIG,
  POPUP_LAYOUT_PRESETS,
  REPEAT_FREQUENCY_OPTIONS,
  STOREFRONT_PAGE_OPTIONS,
  buildPopupCardHTML,
  formatDelaySummary,
  sanitizePopupConfig,
  validatePopupConfigForPublish
} from './reg-popup-config.js';
import { escapeHTML, sanitizeSafeImgSrc, showToast, toPersianDigits } from './utils.js';

const THEME_OPTIONS = [
  { id: 'dark', label: 'تاریک' },
  { id: 'light', label: 'روشن' },
  { id: 'dim', label: 'نیمه‌تاریک' }
];

const DEVICE_OPTIONS = [
  { id: 'desktop', label: 'دسکتاپ', icon: ICONS.monitor },
  { id: 'tablet', label: 'تبلت', icon: ICONS.tablet },
  { id: 'mobile', label: 'موبایل', icon: ICONS.smartphone }
];

const EXCLUDED_PAGE_LABELS = {
  checkout: 'تسویه‌حساب (محافظت‌شده)',
  cart: 'سبد خرید (محافظت‌شده)',
  admin: 'پنل مدیریت (محافظت‌شده)',
  account: 'حساب کاربری (محافظت‌شده)'
};

const MAX_UPLOAD_BYTES = 1.5 * 1024 * 1024; // 1.5 MB for browser preview Data URLs

function clone(obj) {
  return structuredClone(obj);
}

function stripTimestamps(cfg) {
  const c = clone(cfg);
  delete c.updatedAt;
  delete c.publishedAt;
  return JSON.stringify(c);
}

export function renderRegPopupAdminSection(container, { mediaLibrary = [], openAdminModal, closeAdminModal } = {}) {
  const savedLocal = Store.getRegPopupPreviewConfig();
  let draft = sanitizePopupConfig(savedLocal || DEFAULT_REG_POPUP_CONFIG);
  let baselineJson = stripTimestamps(draft);
  let backendStatus = 'checking'; // 'checking' | 'connected' | 'offline'

  let activeTab = 'general'; // 'general' | 'content' | 'visual' | 'preview' | 'publish'
  let previewDevice = 'desktop'; // 'desktop' | 'tablet' | 'mobile'
  let previewTheme = document.documentElement.getAttribute('data-theme') || 'dark';
  let previewMode = 'register'; // 'register' | 'login'
  let busySaving = false;

  const isDirty = () => stripTimestamps(draft) !== baselineJson;

  function updateDirtyUI() {
    const badge = container.querySelector('#rp-dirty-badge');
    if (badge) {
      badge.classList.toggle('is-dirty', isDirty());
      badge.textContent = isDirty() ? 'تغییرات ذخیره‌نشده دارید' : 'بدون تغییر ذخیره‌نشده';
    }
  }

  function updateLivePreviewOnly() {
    const stage = container.querySelector('#rp-live-preview-inner');
    if (!stage) return;
    stage.setAttribute('data-theme', previewTheme);
    stage.className = `rp-preview-frame rp-preview-frame--${previewDevice}`;
    stage.innerHTML = buildPopupCardHTML(draft, {
      mode: previewMode,
      isPreview: true,
      idPrefix: 'rp-prev'
    });
    updateDirtyUI();
  }

  function readImageFile(file, onLoaded) {
    if (!file || !file.type.startsWith('image/')) {
      showToast('لطفاً یک فایل تصویری معتبر انتخاب کنید.', 'error');
      return;
    }
    if (file.size > MAX_UPLOAD_BYTES) {
      showToast('حجم تصویر برای پیش‌نمایش مرورگر نباید بیشتر از ۱.۵ مگابایت باشد.', 'error');
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      const safe = sanitizeSafeImgSrc(String(reader.result || ''));
      if (!safe) {
        showToast('فرمت تصویر پشتیبانی نمی‌شود.', 'error');
        return;
      }
      onLoaded(safe);
    };
    reader.readAsDataURL(file);
  }

  function renderPreviewPanelHTML({ compact = false } = {}) {
    return `
      <div class="panel rp-preview-panel ${compact ? 'rp-preview-panel--compact' : ''}">
        <div class="rp-preview-toolbar">
          <div class="rp-preview-group" role="group" aria-label="حالت فرم">
            <button type="button" class="rp-chip-btn ${previewMode === 'register' ? 'active' : ''}" data-rp-prev-mode="register">ثبت‌نام</button>
            <button type="button" class="rp-chip-btn ${previewMode === 'login' ? 'active' : ''}" data-rp-prev-mode="login">ورود</button>
            <button type="button" class="rp-chip-btn ${previewMode === 'reset' ? 'active' : ''}" data-rp-prev-mode="reset">بازیابی رمز</button>
          </div>

          <div class="rp-preview-group" role="group" aria-label="اندازه صفحه">
            ${DEVICE_OPTIONS.map((d) => `
              <button type="button" class="rp-chip-btn ${previewDevice === d.id ? 'active' : ''}" data-rp-prev-device="${d.id}" title="${d.label}">
                ${d.icon}
                <span>${d.label}</span>
              </button>`).join('')}
          </div>

          <div class="rp-preview-group" role="group" aria-label="پیش‌نمایش تم">
            ${THEME_OPTIONS.map((t) => `
              <button type="button" class="rp-chip-btn ${previewTheme === t.id ? 'active' : ''}" data-rp-prev-theme="${t.id}">
                ${t.label}
              </button>`).join('')}
          </div>
        </div>

        <div class="rp-preview-stage" data-theme="${previewTheme}">
          <div id="rp-live-preview-inner" class="rp-preview-frame rp-preview-frame--${previewDevice}" data-theme="${previewTheme}">
            ${buildPopupCardHTML(draft, {
              mode: previewMode,
              isPreview: true,
              idPrefix: 'rp-prev'
            })}
          </div>
        </div>

        <div class="rp-preview-meta">
          <span>وضعیت: <strong>${draft.enabled ? 'فعال' : 'غیرفعال'}</strong></span>
          <span>تأخیر: <strong>${formatDelaySummary(draft.delaySeconds)}</strong></span>
          <span>چیدمان: <strong>${escapeHTML(POPUP_LAYOUT_PRESETS.find((p) => p.id === draft.visual.presetId)?.name || 'سفارشی')}</strong></span>
        </div>
      </div>`;
  }

  function renderGeneralTabHTML() {
    const pMode = draft.pageRules.mode;
    return `
      <div class="panel rp-section-card">
        <h3 class="rp-card-title">تنظیمات عمومی و نمایش خودکار</h3>
        <div class="form-grid">
          <div class="field span-2">
            <label class="rp-switch-row">
              <input type="checkbox" id="rp-enabled" ${draft.enabled ? 'checked' : ''} />
              <span>فعال‌سازی پنجره ثبت‌نام برای بازدیدکنندگان</span>
            </label>
          </div>

          <div class="field">
            <label for="rp-delay">تأخیر نمایش (ثانیه)</label>
            <input type="number" id="rp-delay" class="input tabular" min="0" max="600" value="${draft.delaySeconds}" />
            <span class="rp-field-hint">پیش‌فرض پیشنهادی: ۳۵ ثانیه پس از شروع مرور سایت</span>
          </div>

          <div class="field">
            <label for="rp-repeat">تناوب نمایش مجدد</label>
            <select id="rp-repeat" class="select">
              ${REPEAT_FREQUENCY_OPTIONS.map((o) => `
                <option value="${o.id}" ${draft.repeatFrequency === o.id ? 'selected' : ''}>${escapeHTML(o.label)}</option>`).join('')}
            </select>
          </div>

          <div class="field">
            <label class="rp-switch-row">
              <input type="checkbox" id="rp-reappear" ${draft.reappearAfterDismiss ? 'checked' : ''} />
              <span>امکان نمایش مجدد پس از بستن توسط کاربر</span>
            </label>
          </div>

          <div class="field">
            <label for="rp-cooldown">فاصله زمانی پس از بستن (روز)</label>
            <input type="number" id="rp-cooldown" class="input tabular" min="1" max="365" value="${draft.dismissCooldownDays}" ${draft.reappearAfterDismiss ? '' : 'disabled'} />
          </div>
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">رفتار بستن و مخاطب هدف</h3>
        <div class="rp-checks-grid">
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-guests-only" ${draft.guestsOnly ? 'checked' : ''} />
            <span>نمایش فقط برای کاربران واردنشده (مهمان‌ها)</span>
          </label>
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-close-backdrop" ${draft.closeOnBackdrop ? 'checked' : ''} />
            <span>بستن با کلیک روی پس‌زمینه بیرون پنجره</span>
          </label>
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-close-escape" ${draft.closeOnEscape ? 'checked' : ''} />
            <span>بستن با فشردن کلید Escape</span>
          </label>
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-req-sms" ${draft.requireSmsOnRegister !== false ? 'checked' : ''} />
            <span>نمایش دکمه «دریافت پیامک» و کد تأیید در ثبت‌نام</span>
          </label>
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-enable-recovery" ${draft.enablePasswordRecovery !== false ? 'checked' : ''} />
            <span>فعال‌سازی بازیابی رمز عبور پیامکی در حالت ورود</span>
          </label>
        </div>

        <div class="field" style="max-width:260px;margin-top:0.4rem;">
          <label for="rp-otp-cooldown">زمان انتظار ارسال مجدد پیامک (ثانیه)</label>
          <input type="number" id="rp-otp-cooldown" class="input tabular" min="30" max="600" value="${draft.otpCooldownSeconds || 120}" />
        </div>

        <h4 class="rp-sub-title">نمایش بر اساس نوع دستگاه</h4>
        <div class="rp-checks-grid">
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-dev-desktop" ${draft.devices.desktop ? 'checked' : ''} />
            <span>دسکتاپ (۱۰۲۴px و بالاتر)</span>
          </label>
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-dev-tablet" ${draft.devices.tablet ? 'checked' : ''} />
            <span>تبلت (۶۴۰ تا ۱۰۲۳px)</span>
          </label>
          <label class="rp-switch-row">
            <input type="checkbox" id="rp-dev-mobile" ${draft.devices.mobile ? 'checked' : ''} />
            <span>موبایل (کمتر از ۶۴۰px)</span>
          </label>
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">قوانین نمایش در صفحات</h3>
        <div class="field" style="margin-bottom:0.85rem;">
          <label for="rp-page-mode">حالت انتخاب صفحات</label>
          <select id="rp-page-mode" class="select">
            <option value="exclude" ${pMode === 'exclude' ? 'selected' : ''}>نمایش در همه صفحات فروشگاه به‌جز صفحات مستثنی</option>
            <option value="include" ${pMode === 'include' ? 'selected' : ''}>نمایش فقط در صفحات انتخاب‌شده</option>
          </select>
        </div>

        <div class="rp-checks-grid">
          ${STOREFRONT_PAGE_OPTIONS.map((p) => {
            const isChecked = pMode === 'include'
              ? draft.pageRules.includePages.includes(p.id)
              : draft.pageRules.excludePages.includes(p.id);
            return `
              <label class="rp-switch-row">
                <input type="checkbox" data-rp-page-id="${p.id}" ${isChecked ? 'checked' : ''} />
                <span>${pMode === 'include' ? `نمایش در ${p.label}` : `عدم نمایش در ${p.label}`}</span>
              </label>`;
          }).join('')}
        </div>

        <div class="rp-locked-pages">
          <span class="rp-locked-label">صفحات همیشه مستثنی برای جلوگیری از قطع فرآیند خرید:</span>
          <div class="rp-locked-chips">
            ${ALWAYS_EXCLUDED_PAGES.map((id) => `<span class="rp-locked-chip">${ICONS.lock} ${escapeHTML(EXCLUDED_PAGE_LABELS[id] || id)}</span>`).join('')}
          </div>
        </div>
      </div>`;
  }

  function renderContentTabHTML() {
    const c = draft.content;
    return `
      <div class="panel rp-section-card">
        <h3 class="rp-card-title">محتوای حالت ثبت‌نام (RTL فارسی)</h3>
        <div class="form-grid">
          <div class="field span-2">
            <label for="rp-c-reg-title">عنوان اصلی ثبت‌نام</label>
            <input id="rp-c-reg-title" data-rp-content="registerTitle" class="input" value="${escapeHTML(c.registerTitle)}" />
          </div>
          <div class="field span-2">
            <label for="rp-c-reg-desc">توضیحات اصلی</label>
            <textarea id="rp-c-reg-desc" data-rp-content="registerDescription" class="textarea" rows="2">${escapeHTML(c.registerDescription)}</textarea>
          </div>
          <div class="field span-2">
            <label for="rp-c-reg-support">متن کمکی زیر توضیحات</label>
            <input id="rp-c-reg-support" data-rp-content="registerSupporting" class="input" value="${escapeHTML(c.registerSupporting)}" />
          </div>
          <div class="field span-2">
            <label for="rp-c-promo">متن تبلیغاتی یا مزیت عضویت (اختیاری)</label>
            <input id="rp-c-promo" data-rp-content="promoText" class="input" placeholder="مثلاً: پیگیری سریع سفارش‌ها و دسترسی به مجموعه‌های محدود" value="${escapeHTML(c.promoText)}" />
          </div>
          <div class="field">
            <label for="rp-c-reg-btn">متن دکمه ثبت‌نام</label>
            <input id="rp-c-reg-btn" data-rp-content="registerButtonText" class="input" value="${escapeHTML(c.registerButtonText)}" />
          </div>
          <div class="field">
            <label for="rp-c-switch-login">متن لینک جابه‌جایی به ورود</label>
            <input id="rp-c-switch-login" data-rp-content="switchToLoginText" class="input" value="${escapeHTML(c.switchToLoginText)}" />
          </div>
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">برچسب‌ها و راهنمای فیلدها</h3>
        <div class="form-grid">
          <div class="field">
            <label for="rp-c-mob-label">برچسب شماره موبایل</label>
            <input id="rp-c-mob-label" data-rp-content="mobileLabel" class="input" value="${escapeHTML(c.mobileLabel)}" />
          </div>
          <div class="field">
            <label for="rp-c-mob-ph">راهنمای داخل فیلد موبایل</label>
            <input id="rp-c-mob-ph" data-rp-content="mobilePlaceholder" class="input mono" dir="ltr" value="${escapeHTML(c.mobilePlaceholder)}" />
          </div>
          <div class="field">
            <label for="rp-c-sms-btn">متن دکمه دریافت پیامک</label>
            <input id="rp-c-sms-btn" data-rp-content="getSmsButtonText" class="input" value="${escapeHTML(c.getSmsButtonText || 'دریافت پیامک')}" />
          </div>
          <div class="field">
            <label for="rp-c-sms-resend">متن دکمه ارسال مجدد</label>
            <input id="rp-c-sms-resend" data-rp-content="resendSmsButtonText" class="input" value="${escapeHTML(c.resendSmsButtonText || 'ارسال مجدد')}" />
          </div>
          <div class="field">
            <label for="rp-c-otp-label">برچسب کد تأیید پیامکی</label>
            <input id="rp-c-otp-label" data-rp-content="otpLabel" class="input" value="${escapeHTML(c.otpLabel || 'کد تأیید پیامکی')}" />
          </div>
          <div class="field">
            <label for="rp-c-otp-ph">راهنمای کد تأیید پیامکی</label>
            <input id="rp-c-otp-ph" data-rp-content="otpPlaceholder" class="input" value="${escapeHTML(c.otpPlaceholder || '')}" />
          </div>
          <div class="field">
            <label for="rp-c-pwd-label">برچسب رمز عبور</label>
            <input id="rp-c-pwd-label" data-rp-content="passwordLabel" class="input" value="${escapeHTML(c.passwordLabel)}" />
          </div>
          <div class="field">
            <label for="rp-c-pwd-ph">راهنمای داخل فیلد رمز عبور</label>
            <input id="rp-c-pwd-ph" data-rp-content="passwordPlaceholder" class="input" value="${escapeHTML(c.passwordPlaceholder)}" />
          </div>
          <div class="field">
            <label for="rp-c-cfm-label">برچسب تکرار رمز عبور</label>
            <input id="rp-c-cfm-label" data-rp-content="confirmPasswordLabel" class="input" value="${escapeHTML(c.confirmPasswordLabel)}" />
          </div>
          <div class="field">
            <label for="rp-c-cfm-ph">راهنمای تکرار رمز عبور</label>
            <input id="rp-c-cfm-ph" data-rp-content="confirmPasswordPlaceholder" class="input" value="${escapeHTML(c.confirmPasswordPlaceholder)}" />
          </div>
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">محتوای حالت ورود، قوانین و آماده‌سازی پیامک</h3>
        <div class="form-grid">
          <div class="field">
            <label for="rp-c-log-title">عنوان فرم ورود</label>
            <input id="rp-c-log-title" data-rp-content="loginTitle" class="input" value="${escapeHTML(c.loginTitle)}" />
          </div>
          <div class="field">
            <label for="rp-c-log-btn">متن دکمه ورود</label>
            <input id="rp-c-log-btn" data-rp-content="loginButtonText" class="input" value="${escapeHTML(c.loginButtonText)}" />
          </div>
          <div class="field span-2">
            <label for="rp-c-log-desc">توضیحات فرم ورود</label>
            <textarea id="rp-c-log-desc" data-rp-content="loginDescription" class="textarea" rows="2">${escapeHTML(c.loginDescription)}</textarea>
          </div>
          <div class="field span-2">
            <label for="rp-c-switch-reg">متن لینک جابه‌جایی به ثبت‌نام</label>
            <input id="rp-c-switch-reg" data-rp-content="switchToRegisterText" class="input" value="${escapeHTML(c.switchToRegisterText)}" />
          </div>
          <div class="field">
            <label for="rp-c-forgot-link">متن لینک فراموشی رمز عبور</label>
            <input id="rp-c-forgot-link" data-rp-content="forgotPasswordLinkText" class="input" value="${escapeHTML(c.forgotPasswordLinkText || 'رمز عبور را فراموش کرده‌اید؟')}" />
          </div>
          <div class="field">
            <label for="rp-c-reset-title">عنوان فرم بازیابی رمز عبور</label>
            <input id="rp-c-reset-title" data-rp-content="resetTitle" class="input" value="${escapeHTML(c.resetTitle || 'بازیابی رمز عبور')}" />
          </div>
          <div class="field span-2">
            <label for="rp-c-reset-desc">توضیحات بازیابی رمز عبور</label>
            <textarea id="rp-c-reset-desc" data-rp-content="resetDescription" class="textarea" rows="2">${escapeHTML(c.resetDescription || '')}</textarea>
          </div>
          <div class="field">
            <label for="rp-c-reset-btn">متن دکمه ثبت رمز جدید</label>
            <input id="rp-c-reset-btn" data-rp-content="resetButtonText" class="input" value="${escapeHTML(c.resetButtonText || 'ثبت رمز عبور جدید')}" />
          </div>
          <div class="field">
            <label for="rp-c-back-login">متن لینک بازگشت به ورود</label>
            <input id="rp-c-back-login" data-rp-content="backToLoginText" class="input" value="${escapeHTML(c.backToLoginText || 'بازگشت به صفحه ورود')}" />
          </div>
          <div class="field">
            <label for="rp-c-terms">متن قوانین و حریم خصوصی</label>
            <input id="rp-c-terms" data-rp-content="termsText" class="input" value="${escapeHTML(c.termsText)}" />
          </div>
          <div class="field">
            <label for="rp-c-terms-url">نشانی صفحه قوانین (اختیاری)</label>
            <input id="rp-c-terms-url" data-rp-content="termsUrl" class="input mono" dir="ltr" value="${escapeHTML(c.termsUrl)}" />
          </div>
          <div class="field span-2">
            <label for="rp-c-sms-note">یادداشت آمادگی تأیید پیامکی (اختیاری)</label>
            <input id="rp-c-sms-note" data-rp-content="smsReadyNotice" class="input" value="${escapeHTML(c.smsReadyNotice)}" />
          </div>
        </div>
      </div>`;
  }

  function renderVisualTabHTML() {
    const v = draft.visual;
    return `
      <div class="panel rp-section-card">
        <h3 class="rp-card-title">قالب‌های آماده چیدمان</h3>
        <div class="rp-preset-grid">
          ${POPUP_LAYOUT_PRESETS.map((p) => `
            <button type="button" class="rp-preset-card ${v.presetId === p.id ? 'active' : ''}" data-rp-preset="${p.id}">
              <strong>${escapeHTML(p.name)}</strong>
              <span>${escapeHTML(p.subtitle)}</span>
            </button>`).join('')}
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">ساختار، ابعاد، تایپوگرافی و سایه</h3>
        <div class="form-grid">
          <div class="field">
            <label for="rp-v-layout">چیدمان پنجره</label>
            <select id="rp-v-layout" data-rp-visual="layout" class="select">
              <option value="split-right" ${v.layout === 'split-right' ? 'selected' : ''}>دوستونه (تصویر راست)</option>
              <option value="split-left" ${v.layout === 'split-left' ? 'selected' : ''}>دوستونه (تصویر چپ)</option>
              <option value="top-banner" ${v.layout === 'top-banner' ? 'selected' : ''}>بنر افقی بالا</option>
              <option value="centered" ${v.layout === 'centered' ? 'selected' : ''}>تک‌ستونه متمرکز</option>
            </select>
          </div>
          <div class="field">
            <label for="rp-v-align">تراز محتوای متنی</label>
            <select id="rp-v-align" data-rp-visual="align" class="select">
              <option value="right" ${v.align === 'right' ? 'selected' : ''}>راست‌چین (استاندارد فارسی)</option>
              <option value="center" ${v.align === 'center' ? 'selected' : ''}>وسط‌چین</option>
            </select>
          </div>
          <div class="field">
            <label for="rp-v-font">فونت</label>
            <select id="rp-v-font" data-rp-visual="fontFamily" class="select">
              <option value="Vazirmatn" ${v.fontFamily === 'Vazirmatn' ? 'selected' : ''}>وزیرمتن (هویت دِناوند)</option>
              <option value="system" ${v.fontFamily === 'system' ? 'selected' : ''}>فونت سیستم</option>
            </select>
          </div>
          <div class="field">
            <label for="rp-v-shadow">سایه پنجره</label>
            <select id="rp-v-shadow" data-rp-visual="shadow" class="select">
              <option value="none" ${v.shadow === 'none' ? 'selected' : ''}>بدون سایه</option>
              <option value="soft" ${v.shadow === 'soft' ? 'selected' : ''}>ملایم</option>
              <option value="elevated" ${v.shadow === 'elevated' ? 'selected' : ''}>برجسته (پیشنهادی)</option>
              <option value="dramatic" ${v.shadow === 'dramatic' ? 'selected' : ''}>عمیق و لوکس</option>
            </select>
          </div>

          <div class="field">
            <label for="rp-v-maxw">حداکثر عرض (<span class="tabular">${toPersianDigits(v.maxWidth)}px</span>)</label>
            <input type="range" id="rp-v-maxw" data-rp-visual-num="maxWidth" min="380" max="920" step="10" value="${v.maxWidth}" />
          </div>
          <div class="field">
            <label for="rp-v-radius">گردی گوشه‌ها (<span class="tabular">${toPersianDigits(v.borderRadius)}px</span>)</label>
            <input type="range" id="rp-v-radius" data-rp-visual-num="borderRadius" min="0" max="32" value="${v.borderRadius}" />
          </div>
          <div class="field">
            <label for="rp-v-pad">فاصله داخلی (<span class="tabular">${toPersianDigits(v.padding)}px</span>)</label>
            <input type="range" id="rp-v-pad" data-rp-visual-num="padding" min="16" max="52" value="${v.padding}" />
          </div>
          <div class="field">
            <label for="rp-v-spacing">فاصله بین المان‌ها (<span class="tabular">${toPersianDigits(v.spacing)}px</span>)</label>
            <input type="range" id="rp-v-spacing" data-rp-visual-num="spacing" min="6" max="28" value="${v.spacing}" />
          </div>
          <div class="field">
            <label for="rp-v-title-sz">اندازه عنوان (<span class="tabular">${toPersianDigits(v.titleSize)}px</span>)</label>
            <input type="range" id="rp-v-title-sz" data-rp-visual-num="titleSize" min="16" max="34" value="${v.titleSize}" />
          </div>
          <div class="field">
            <label for="rp-v-body-sz">اندازه متن (<span class="tabular">${toPersianDigits(v.bodySize)}px</span>)</label>
            <input type="range" id="rp-v-body-sz" data-rp-visual-num="bodySize" min="12" max="18" step="0.5" value="${v.bodySize}" />
          </div>
          <div class="field span-2">
            <label for="rp-v-overlay">تیرگی پس‌زمینه پشت پنجره (<span class="tabular">${toPersianDigits(v.overlayOpacity)}٪</span>)</label>
            <input type="range" id="rp-v-overlay" data-rp-visual-num="overlayOpacity" min="20" max="90" value="${v.overlayOpacity}" />
          </div>
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">رنگ‌بندی و هماهنگی با سه تم دِناوند</h3>
        <label class="rp-switch-row" style="margin-bottom:0.85rem;">
          <input type="checkbox" id="rp-v-use-theme" ${v.useThemeColors ? 'checked' : ''} />
          <span>هماهنگی خودکار با تم‌های تاریک، روشن و نیمه‌تاریک سایت (توصیه‌شده)</span>
        </label>

        <div class="cbtn-color-grid ${v.useThemeColors ? 'rp-disabled-block' : ''}" id="rp-custom-colors-wrap">
          ${[
            { key: 'bgColor', label: 'رنگ پس‌زمینه پنجره' },
            { key: 'textColor', label: 'رنگ متن اصلی' },
            { key: 'mutedColor', label: 'رنگ متن فرعی' },
            { key: 'buttonBg', label: 'رنگ پس‌زمینه دکمه' },
            { key: 'buttonText', label: 'رنگ متن دکمه' },
            { key: 'borderColor', label: 'رنگ کادر و خطوط' }
          ].map((c) => `
            <div class="field">
              <label>${c.label}</label>
              <div class="cbtn-color-row">
                <input type="color" data-rp-color="${c.key}" value="${escapeHTML(v[c.key])}" ${v.useThemeColors ? 'disabled' : ''} />
                <input type="text" class="input mono" dir="ltr" data-rp-color-hex="${c.key}" value="${escapeHTML(v[c.key])}" ${v.useThemeColors ? 'disabled' : ''} />
              </div>
            </div>`).join('')}
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">لوگو و تصویر پنجره</h3>
        <div class="form-grid">
          <div class="field">
            <label class="rp-switch-row">
              <input type="checkbox" id="rp-v-show-logo" ${v.showLogo ? 'checked' : ''} />
              <span>نمایش لوگوی دِناوند</span>
            </label>
          </div>
          <div class="field">
            <label for="rp-v-logo-sz">اندازه لوگو (<span class="tabular">${toPersianDigits(v.logoSize)}px</span>)</label>
            <input type="range" id="rp-v-logo-sz" data-rp-visual-num="logoSize" min="24" max="72" value="${v.logoSize}" />
          </div>
          <div class="field span-2">
            <label for="rp-v-logo-url">نشانی یا آپلود لوگو</label>
            <div class="rp-upload-row">
              <input id="rp-v-logo-url" data-rp-visual="logoUrl" class="input mono" dir="ltr" value="${escapeHTML(v.logoUrl)}" />
              <label class="btn btn-secondary btn-sm rp-file-btn">
                آپلود لوگو
                <input type="file" id="rp-logo-file" accept="image/*" hidden />
              </label>
            </div>
          </div>

          <div class="field">
            <label class="rp-switch-row">
              <input type="checkbox" id="rp-v-show-img" ${v.showImage ? 'checked' : ''} />
              <span>نمایش تصویر دکوراتیو</span>
            </label>
          </div>
          <div class="field">
            <label for="rp-v-img-pos">موقعیت تصویر</label>
            <select id="rp-v-img-pos" data-rp-visual="imagePosition" class="select">
              <option value="side" ${v.imagePosition === 'side' ? 'selected' : ''}>کنار فرم</option>
              <option value="top" ${v.imagePosition === 'top' ? 'selected' : ''}>بالای فرم (بنر)</option>
              <option value="none" ${v.imagePosition === 'none' ? 'selected' : ''}>بدون تصویر</option>
            </select>
          </div>
          <div class="field">
            <label for="rp-v-img-fit">نحوه برش تصویر</label>
            <select id="rp-v-img-fit" data-rp-visual="imageFit" class="select">
              <option value="cover" ${v.imageFit === 'cover' ? 'selected' : ''}>پوشش کامل (Cover)</option>
              <option value="contain" ${v.imageFit === 'contain' ? 'selected' : ''}>نمایش کامل (Contain)</option>
            </select>
          </div>
          <div class="field">
            <label for="rp-v-img-h">ارتفاع بنر بالایی (<span class="tabular">${toPersianDigits(v.imageHeight)}px</span>)</label>
            <input type="range" id="rp-v-img-h" data-rp-visual-num="imageHeight" min="100" max="340" step="10" value="${v.imageHeight}" />
          </div>
          <div class="field span-2">
            <label for="rp-v-img-url">نشانی یا آپلود تصویر</label>
            <div class="rp-upload-row">
              <input id="rp-v-img-url" data-rp-visual="imageUrl" class="input mono" dir="ltr" value="${escapeHTML(v.imageUrl)}" />
              <label class="btn btn-secondary btn-sm rp-file-btn">
                آپلود تصویر
                <input type="file" id="rp-img-file" accept="image/*" hidden />
              </label>
            </div>
          </div>
          <div class="field span-2">
            <label for="rp-v-img-alt">متن جایگزین تصویر (ALT فارسی)</label>
            <input id="rp-v-img-alt" data-rp-visual="imageAlt" class="input" value="${escapeHTML(v.imageAlt)}" />
          </div>
          ${mediaLibrary.length ? `
            <div class="field span-2">
              <label>انتخاب سریع از کتابخانه رسانه دِناوند</label>
              <div class="studio-pick-grid">
                ${mediaLibrary.map((m) => `
                  <button type="button" class="studio-pick-btn" data-rp-pick-img="${escapeHTML(m.path)}" title="${escapeHTML(m.name)}">
                    <img src="${escapeHTML(m.path)}" alt="${escapeHTML(m.name)}" />
                  </button>`).join('')}
              </div>
            </div>` : ''}
        </div>
      </div>`;
  }

  function renderPublishTabHTML() {
    const check = validatePopupConfigForPublish(draft);
    const payloadJson = JSON.stringify(draft, null, 2);

    return `
      <div class="panel rp-section-card">
        <h3 class="rp-card-title">اعتبارسنجی پیش از انتشار</h3>
        <div class="rp-validation-list">
          ${check.errors.map((e) => `<div class="rp-val-item rp-val-item--error">خطا: ${escapeHTML(e)}</div>`).join('')}
          ${check.warnings.map((w) => `<div class="rp-val-item rp-val-item--warn">هشدار: ${escapeHTML(w)}</div>`).join('')}
          ${check.ok && check.warnings.length === 0
            ? '<div class="rp-val-item rp-val-item--ok">همه فیلدها و قوانین نمایش برای انتشار آماده هستند.</div>'
            : ''}
        </div>

        <div class="rp-action-row" style="margin-top:1.1rem;">
          <button type="button" class="btn btn-primary" id="rp-btn-publish" ${busySaving || !check.ok ? 'disabled' : ''}>
            انتشار تغییرات
          </button>
          <button type="button" class="btn btn-secondary" id="rp-btn-save-draft" ${busySaving ? 'disabled' : ''}>
            ذخیره پیش‌نویس
          </button>
          <button type="button" class="btn btn-outline" id="rp-btn-restore">
            بازگردانی تنظیمات پیش‌فرض
          </button>
          <button type="button" class="btn btn-ghost" id="rp-btn-copy-json">
            ${ICONS.copy}
            <span>کپی JSON</span>
          </button>
        </div>
      </div>

      <div class="panel rp-section-card">
        <h3 class="rp-card-title">قرارداد API و ساختار اتصال بک‌اند</h3>
        <p class="text-secondary" style="font-size:0.84rem;line-height:1.8;margin-bottom:0.85rem;">
          تا زمانی که اندپوینت‌های سرور پیاده‌سازی و محافظت نشده‌اند، این تنظیمات فقط به صورت پیش‌نویس محلی در مرورگر نگه داشته می‌شوند و روی دیتابیس مرکزی ذخیره نمی‌شوند.
        </p>
        <div class="table-wrap">
          <table class="admin-table">
            <thead>
              <tr><th>اندپوینت</th><th>متد</th><th>سطح دسترسی</th><th>کاربرد</th></tr>
            </thead>
            <tbody>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.register}</td><td class="mono">POST</td><td>عمومی (محدودیت نرخ)</td><td>ثبت‌نام با موبایل، کد پیامکی و رمز عبور (هش در سرور)</td></tr>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.login}</td><td class="mono">POST</td><td>عمومی (محدودیت نرخ)</td><td>ورود امن با شماره موبایل و رمز عبور</td></tr>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.passwordReset}</td><td class="mono">POST</td><td>عمومی (محدودیت نرخ)</td><td>بازیابی رمز عبور با کد تأیید پیامکی</td></tr>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.logout}</td><td class="mono">POST</td><td>کاربر واردشده</td><td>ابطال نشست سرور</td></tr>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.publicPopupConfig}</td><td class="mono">GET</td><td>عمومی</td><td>دریافت فقط فیلدهای عمومی و امن پنجره</td></tr>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.adminPopupConfig}</td><td class="mono">PUT</td><td>فقط مدیر احرازهویت‌شده (RBAC)</td><td>ذخیره و انتشار تنظیمات در دیتابیس</td></tr>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.smsRequestOtp}</td><td class="mono">POST</td><td>آماده اتصال پنل پیامک</td><td>درخواست کد تأیید (ثبت‌نام / بازیابی رمز) از پنل ایرانی</td></tr>
              <tr><td class="mono" dir="ltr">${AUTH_ENDPOINTS.smsVerifyOtp}</td><td class="mono">POST</td><td>آماده اتصال پنل پیامک</td><td>اعتبارسنجی کد یکبارمصرف در بک‌اند</td></tr>
            </tbody>
          </table>
        </div>

        <details style="margin-top:1rem;">
          <summary style="cursor:pointer;font-size:0.86rem;font-weight:600;color:var(--text-heading);">مشاهده ساختار JSON قابل ذخیره در دیتابیس</summary>
          <pre class="rp-json-preview" dir="ltr">${escapeHTML(payloadJson)}</pre>
        </details>
      </div>`;
  }

  function render() {
    const statusLabel = backendStatus === 'connected'
      ? '<span class="status-text status-text--success">متصل به سرور API</span>'
      : backendStatus === 'checking'
        ? '<span class="text-muted">در حال بررسی اتصال سرور...</span>'
        : '<span class="status-text status-text--warning">بک‌اند هنوز متصل نیست (حالت پیش‌نویس مرورگر)</span>';

    const showSidePreview = activeTab !== 'preview' && activeTab !== 'publish';

    container.innerHTML = `
      <div class="rp-admin-shell">
        <div class="notice-bar" style="margin-bottom:0.25rem;">
          <strong>توجه مهم:</strong> بخش مدیریت پنجره ثبت‌نام آماده اتصال به API سرور (<span class="mono" dir="ltr">${AUTH_ENDPOINTS.adminPopupConfig}</span>) است. تا پیش از راه‌اندازی بک‌اند و احراز هویت مدیر، تغییرات فقط به صورت پیش‌نویس محلی مرورگر ذخیره می‌شوند و به معنای ذخیره دائمی سرور نیستند.
        </div>

        <div class="dm-header-bar">
          <div class="rp-status-strip">
            <span id="rp-dirty-badge" class="rp-dirty-badge ${isDirty() ? 'is-dirty' : ''}">
              ${isDirty() ? 'تغییرات ذخیره‌نشده دارید' : 'بدون تغییر ذخیره‌نشده'}
            </span>
            <span style="font-size:0.8rem;">${statusLabel}</span>
          </div>
          <div class="rp-action-row">
            <button type="button" class="btn btn-secondary btn-sm" id="rp-top-save">ذخیره پیش‌نویس</button>
            <button type="button" class="btn btn-primary btn-sm" id="rp-top-publish">انتشار تغییرات</button>
          </div>
        </div>

        <div class="dm-tabs" role="tablist" aria-label="بخش‌های مدیریت پنجره ثبت‌نام">
          <button type="button" class="dm-tab ${activeTab === 'general' ? 'active' : ''}" data-rp-tab="general">تنظیمات عمومی و رفتار</button>
          <button type="button" class="dm-tab ${activeTab === 'content' ? 'active' : ''}" data-rp-tab="content">محتوا و متون</button>
          <button type="button" class="dm-tab ${activeTab === 'visual' ? 'active' : ''}" data-rp-tab="visual">ظاهر و چیدمان</button>
          <button type="button" class="dm-tab ${activeTab === 'preview' ? 'active' : ''}" data-rp-tab="preview">پیش‌نمایش زنده کامل</button>
          <button type="button" class="dm-tab ${activeTab === 'publish' ? 'active' : ''}" data-rp-tab="publish">انتشار و اتصال API</button>
        </div>

        ${activeTab === 'preview'
          ? renderPreviewPanelHTML({ compact: false })
          : `<div class="${showSidePreview ? 'rp-studio-grid' : 'rp-single-col'}">
               <div class="rp-controls-col">
                 ${activeTab === 'general' ? renderGeneralTabHTML() : ''}
                 ${activeTab === 'content' ? renderContentTabHTML() : ''}
                 ${activeTab === 'visual' ? renderVisualTabHTML() : ''}
                 ${activeTab === 'publish' ? renderPublishTabHTML() : ''}
               </div>
               ${showSidePreview ? `<div class="rp-preview-sticky">${renderPreviewPanelHTML({ compact: true })}</div>` : ''}
             </div>`}
      </div>`;

    bindEvents();
  }

  async function handleSaveOrPublish(publish = false) {
    if (busySaving) return;
    if (publish) {
      const check = validatePopupConfigForPublish(draft);
      if (!check.ok) {
        activeTab = 'publish';
        render();
        showToast(check.errors[0], 'error');
        return;
      }
    }

    busySaving = true;
    const timestamp = new Date().toISOString();
    const candidate = sanitizePopupConfig({
      ...draft,
      updatedAt: timestamp,
      publishedAt: publish ? timestamp : draft.publishedAt
    });

    const apiRes = await saveAdminPopupConfig(candidate, { publish });
    busySaving = false;

    if (apiRes.ok && apiRes.persisted) {
      backendStatus = 'connected';
      draft = sanitizePopupConfig(apiRes.config || candidate);
      Store.setRegPopupPreviewConfig(draft);
      baselineJson = stripTimestamps(draft);
      showToast(apiRes.message, 'success');
      render();
      return;
    }

    if (apiRes.backendUnavailable) {
      backendStatus = 'offline';
      draft = candidate;
      Store.setRegPopupPreviewConfig(draft);
      baselineJson = stripTimestamps(draft);
      showToast('بک‌اند متصل نیست؛ تنظیمات فقط به عنوان پیش‌نویس پیش‌نمایش در مرورگر ذخیره شد.', 'warning');
      render();
      return;
    }

    // Real 401/403/400 error returned by backend — do NOT overwrite baseline
    showToast(apiRes.message || 'خطا در ذخیره تنظیمات روی سرور.', 'error');
    render();
  }

  function handleRestoreDefaults() {
    const confirmHTML = `
      <h3 style="margin-bottom:0.6rem;">بازگردانی تنظیمات پیش‌فرض</h3>
      <p class="text-secondary" style="font-size:0.86rem;line-height:1.8;margin-bottom:1.1rem;">
        آیا مطمئن هستید که می‌خواهید تمام تنظیمات ظاهری، متون و زمان‌بندی پنجره ثبت‌نام به مقدار پیش‌فرض دِناوند (تأخیر ۳۵ ثانیه) بازگردانده شوند؟
      </p>
      <div style="display:flex;gap:0.6rem;justify-content:flex-end;">
        <button type="button" class="btn btn-secondary btn-sm" id="rp-restore-cancel">انصراف</button>
        <button type="button" class="btn btn-primary btn-sm" id="rp-restore-confirm">بله، بازگردانی شود</button>
      </div>`;

    if (typeof openAdminModal === 'function') {
      openAdminModal(confirmHTML);
      document.getElementById('rp-restore-cancel')?.addEventListener('click', closeAdminModal);
      document.getElementById('rp-restore-confirm')?.addEventListener('click', () => {
        draft = clone(DEFAULT_REG_POPUP_CONFIG);
        Store.setRegPopupPreviewConfig(draft);
        baselineJson = stripTimestamps(draft);
        closeAdminModal();
        showToast('تنظیمات به حالت پیش‌فرض دِناوند بازگردانده شد.', 'info');
        render();
      });
    } else {
      draft = clone(DEFAULT_REG_POPUP_CONFIG);
      Store.setRegPopupPreviewConfig(draft);
      baselineJson = stripTimestamps(draft);
      render();
    }
  }

  function bindEvents() {
    container.querySelectorAll('[data-rp-tab]').forEach((btn) =>
      btn.addEventListener('click', () => {
        activeTab = btn.dataset.rpTab;
        render();
      })
    );

    container.querySelector('#rp-top-save')?.addEventListener('click', () => handleSaveOrPublish(false));
    container.querySelector('#rp-top-publish')?.addEventListener('click', () => handleSaveOrPublish(true));
    container.querySelector('#rp-btn-save-draft')?.addEventListener('click', () => handleSaveOrPublish(false));
    container.querySelector('#rp-btn-publish')?.addEventListener('click', () => handleSaveOrPublish(true));
    container.querySelector('#rp-btn-restore')?.addEventListener('click', handleRestoreDefaults);

    container.querySelector('#rp-btn-copy-json')?.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(JSON.stringify(draft, null, 2));
        showToast('ساختار JSON تنظیمات کپی شد.', 'success');
      } catch {
        showToast('امکان کپی خودکار در این مرورگر وجود ندارد.', 'error');
      }
    });

    // Live Preview Toolbar
    container.querySelectorAll('[data-rp-prev-mode]').forEach((b) =>
      b.addEventListener('click', () => {
        previewMode = b.dataset.rpPrevMode;
        container.querySelectorAll('[data-rp-prev-mode]').forEach((x) => x.classList.toggle('active', x === b));
        updateLivePreviewOnly();
      })
    );
    container.querySelectorAll('[data-rp-prev-device]').forEach((b) =>
      b.addEventListener('click', () => {
        previewDevice = b.dataset.rpPrevDevice;
        container.querySelectorAll('[data-rp-prev-device]').forEach((x) => x.classList.toggle('active', x === b));
        updateLivePreviewOnly();
      })
    );
    container.querySelectorAll('[data-rp-prev-theme]').forEach((b) =>
      b.addEventListener('click', () => {
        previewTheme = b.dataset.rpPrevTheme;
        container.querySelectorAll('[data-rp-prev-theme]').forEach((x) => x.classList.toggle('active', x === b));
        container.querySelector('.rp-preview-stage')?.setAttribute('data-theme', previewTheme);
        updateLivePreviewOnly();
      })
    );

    // General & Behavior inputs
    container.querySelector('#rp-enabled')?.addEventListener('change', (e) => {
      draft.enabled = e.target.checked;
      updateDirtyUI();
      const statusEl = container.querySelector('.rp-preview-meta strong');
      if (statusEl) statusEl.textContent = draft.enabled ? 'فعال' : 'غیرفعال';
    });
    container.querySelector('#rp-delay')?.addEventListener('input', (e) => {
      draft.delaySeconds = Math.max(0, Math.min(600, Math.round(Number(e.target.value) || 0)));
      updateDirtyUI();
    });
    container.querySelector('#rp-repeat')?.addEventListener('change', (e) => {
      draft.repeatFrequency = e.target.value;
      updateDirtyUI();
    });
    container.querySelector('#rp-reappear')?.addEventListener('change', (e) => {
      draft.reappearAfterDismiss = e.target.checked;
      const cd = container.querySelector('#rp-cooldown');
      if (cd) cd.disabled = !draft.reappearAfterDismiss;
      updateDirtyUI();
    });
    container.querySelector('#rp-cooldown')?.addEventListener('input', (e) => {
      draft.dismissCooldownDays = Math.max(1, Math.min(365, Math.round(Number(e.target.value) || 7)));
      updateDirtyUI();
    });
    container.querySelector('#rp-guests-only')?.addEventListener('change', (e) => {
      draft.guestsOnly = e.target.checked;
      updateDirtyUI();
    });
    container.querySelector('#rp-close-backdrop')?.addEventListener('change', (e) => {
      draft.closeOnBackdrop = e.target.checked;
      updateDirtyUI();
    });
    container.querySelector('#rp-close-escape')?.addEventListener('change', (e) => {
      draft.closeOnEscape = e.target.checked;
      updateDirtyUI();
    });
    container.querySelector('#rp-req-sms')?.addEventListener('change', (e) => {
      draft.requireSmsOnRegister = e.target.checked;
      updateLivePreviewOnly();
    });
    container.querySelector('#rp-enable-recovery')?.addEventListener('change', (e) => {
      draft.enablePasswordRecovery = e.target.checked;
      updateLivePreviewOnly();
    });
    container.querySelector('#rp-otp-cooldown')?.addEventListener('input', (e) => {
      draft.otpCooldownSeconds = Math.max(30, Math.min(600, Math.round(Number(e.target.value) || 120)));
      updateDirtyUI();
    });
    ['desktop', 'tablet', 'mobile'].forEach((dev) => {
      container.querySelector(`#rp-dev-${dev}`)?.addEventListener('change', (e) => {
        draft.devices[dev] = e.target.checked;
        updateDirtyUI();
      });
    });
    container.querySelector('#rp-page-mode')?.addEventListener('change', (e) => {
      draft.pageRules.mode = e.target.value === 'include' ? 'include' : 'exclude';
      render();
    });
    container.querySelectorAll('[data-rp-page-id]').forEach((cb) =>
      cb.addEventListener('change', () => {
        const pid = cb.dataset.rpPageId;
        const key = draft.pageRules.mode === 'include' ? 'includePages' : 'excludePages';
        const set = new Set(draft.pageRules[key]);
        if (cb.checked) set.add(pid);
        else set.delete(pid);
        if (key === 'excludePages') ALWAYS_EXCLUDED_PAGES.forEach((p) => set.add(p));
        draft.pageRules[key] = Array.from(set);
        updateDirtyUI();
      })
    );

    // Content live bindings
    container.querySelectorAll('[data-rp-content]').forEach((el) =>
      el.addEventListener('input', () => {
        draft.content[el.dataset.rpContent] = el.value;
        updateLivePreviewOnly();
      })
    );

    // Visual presets
    container.querySelectorAll('[data-rp-preset]').forEach((btn) =>
      btn.addEventListener('click', () => {
        const preset = POPUP_LAYOUT_PRESETS.find((p) => p.id === btn.dataset.rpPreset);
        if (!preset) return;
        draft.visual = { ...draft.visual, ...preset.patch };
        render();
      })
    );

    // Visual selects & text inputs
    container.querySelectorAll('[data-rp-visual]').forEach((el) => {
      const evt = el.tagName === 'SELECT' ? 'change' : 'input';
      el.addEventListener(evt, () => {
        draft.visual[el.dataset.rpVisual] = el.value;
        updateLivePreviewOnly();
      });
    });

    // Visual range sliders
    container.querySelectorAll('[data-rp-visual-num]').forEach((el) =>
      el.addEventListener('input', () => {
        const key = el.dataset.rpVisualNum;
        draft.visual[key] = Number(el.value);
        const labelSpan = el.closest('.field')?.querySelector('label span');
        if (labelSpan) {
          labelSpan.textContent = key === 'overlayOpacity'
            ? `${toPersianDigits(el.value)}٪`
            : `${toPersianDigits(el.value)}px`;
        }
        updateLivePreviewOnly();
      })
    );

    // Theme-adaptive color toggle
    container.querySelector('#rp-v-use-theme')?.addEventListener('change', (e) => {
      draft.visual.useThemeColors = e.target.checked;
      render();
    });

    // Custom color pickers & hex inputs
    container.querySelectorAll('[data-rp-color]').forEach((picker) =>
      picker.addEventListener('input', () => {
        const key = picker.dataset.rpColor;
        draft.visual[key] = picker.value;
        const hexInput = container.querySelector(`[data-rp-color-hex="${key}"]`);
        if (hexInput) hexInput.value = picker.value;
        updateLivePreviewOnly();
      })
    );
    container.querySelectorAll('[data-rp-color-hex]').forEach((hexInput) =>
      hexInput.addEventListener('input', () => {
        const key = hexInput.dataset.rpColorHex;
        const val = hexInput.value.trim();
        if (/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(val)) {
          draft.visual[key] = val;
          const picker = container.querySelector(`[data-rp-color="${key}"]`);
          if (picker && val.length === 7) picker.value = val;
          updateLivePreviewOnly();
        }
      })
    );

    // Logo & image toggles + uploads
    container.querySelector('#rp-v-show-logo')?.addEventListener('change', (e) => {
      draft.visual.showLogo = e.target.checked;
      updateLivePreviewOnly();
    });
    container.querySelector('#rp-v-show-img')?.addEventListener('change', (e) => {
      draft.visual.showImage = e.target.checked;
      updateLivePreviewOnly();
    });
    container.querySelector('#rp-logo-file')?.addEventListener('change', (e) => {
      readImageFile(e.target.files?.[0], (src) => {
        draft.visual.logoUrl = src;
        draft.visual.showLogo = true;
        render();
      });
    });
    container.querySelector('#rp-img-file')?.addEventListener('change', (e) => {
      readImageFile(e.target.files?.[0], (src) => {
        draft.visual.imageUrl = src;
        draft.visual.showImage = true;
        if (draft.visual.imagePosition === 'none') draft.visual.imagePosition = 'side';
        render();
      });
    });
    container.querySelectorAll('[data-rp-pick-img]').forEach((btn) =>
      btn.addEventListener('click', () => {
        draft.visual.imageUrl = btn.dataset.rpPickImg;
        draft.visual.showImage = true;
        if (draft.visual.imagePosition === 'none') draft.visual.imagePosition = 'side';
        render();
      })
    );
  }

  render();

  // Check real backend status truthfully without throwing console errors
  fetchPublicPopupConfig().then((res) => {
    if (res.ok && res.config) {
      backendStatus = 'connected';
      if (!isDirty()) {
        draft = sanitizePopupConfig(res.config);
        baselineJson = stripTimestamps(draft);
      }
    } else {
      backendStatus = 'offline';
    }
    if (container.querySelector('.rp-admin-shell')) render();
  });
}
