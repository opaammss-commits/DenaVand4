/**
 * DENAVAND — Registration Popup Configuration Schema, Presets, Sanitizer & Shared Renderer
 * Shared cleanly between the Storefront Popup and the Admin Live Preview so every change
 * reflects identically across desktop, tablet, mobile and all three themes (dark, light, dim).
 */

import { ICONS } from './icons.js';
import { escapeHTML, sanitizeSafeHref, sanitizeSafeImgSrc, toPersianDigits } from './utils.js';

export const ALWAYS_EXCLUDED_PAGES = ['checkout', 'cart', 'admin', 'account'];

export const STOREFRONT_PAGE_OPTIONS = [
  { id: 'home', label: 'صفحه اصلی' },
  { id: 'shop', label: 'فروشگاه آثار' },
  { id: 'category', label: 'دسته‌بندی‌ها' },
  { id: 'product', label: 'صفحه محصول' },
  { id: 'about', label: 'درباره ما' },
  { id: 'blog', label: 'مجله و مقالات' },
  { id: 'customize', label: 'شخصی‌سازی' },
  { id: 'contact', label: 'تماس با ما' },
  { id: 'wishlist', label: 'علاقه‌مندی‌ها' },
  { id: 'compare', label: 'مقایسه محصولات' }
];

export const REPEAT_FREQUENCY_OPTIONS = [
  { id: 'every_visit', label: 'در هر بازدید از صفحه (توصیه نمی‌شود)' },
  { id: 'once_per_session', label: 'یک بار در هر نشست مرورگر' },
  { id: 'once_per_day', label: 'یک بار در روز' },
  { id: 'once_per_3_days', label: 'هر ۳ روز یک بار' },
  { id: 'once_per_7_days', label: 'هفته‌ای یک بار (پیشنهادی)' },
  { id: 'once_per_30_days', label: 'ماهی یک بار' },
  { id: 'never_after_dismiss', label: 'پس از بستن، دیگر نمایش داده نشود' }
];

export const DEFAULT_REG_POPUP_CONFIG = {
  version: 1,
  enabled: true,
  delaySeconds: 35,
  repeatFrequency: 'once_per_7_days',
  reappearAfterDismiss: true,
  dismissCooldownDays: 7,
  guestsOnly: true,
  closeOnBackdrop: true,
  closeOnEscape: true,
  requireSmsOnRegister: true,
  enablePasswordRecovery: true,
  otpCooldownSeconds: 120,
  devices: {
    desktop: true,
    tablet: true,
    mobile: true
  },
  pageRules: {
    mode: 'exclude', // 'exclude' | 'include'
    includePages: ['home', 'shop', 'category', 'product', 'about', 'blog', 'customize', 'contact'],
    excludePages: ['checkout', 'cart', 'admin', 'account']
  },
  content: {
    registerTitle: 'به دنیای دِناوند خوش آمدید',
    registerDescription: 'شماره موبایل خود را وارد کنید، کد تأیید پیامکی بگیرید و برای ورودهای بعدی رمز عبور انتخاب کنید.',
    registerSupporting: 'از دفعه دوم به بعد می‌توانید مستقیم با شماره موبایل و رمز عبور وارد شوید.',
    promoText: '',
    mobileLabel: 'شماره موبایل',
    mobilePlaceholder: '09123456789',
    getSmsButtonText: 'دریافت پیامک',
    resendSmsButtonText: 'ارسال مجدد',
    otpLabel: 'کد تأیید پیامکی',
    otpPlaceholder: 'کد پیامک‌شده را وارد کنید',
    passwordLabel: 'رمز عبور',
    passwordPlaceholder: 'حداقل ۸ کاراکتر (حروف و عدد)',
    confirmPasswordLabel: 'تکرار رمز عبور',
    confirmPasswordPlaceholder: 'رمز عبور را دوباره وارد کنید',
    registerButtonText: 'ثبت‌نام',
    switchToLoginText: 'قبلاً حساب کاربری دارید؟ ورود',
    loginTitle: 'ورود به حساب دِناوند',
    loginDescription: 'برای پیگیری سفارش‌ها و مدیریت حساب، شماره موبایل و رمز عبور خود را وارد کنید.',
    loginButtonText: 'ورود',
    forgotPasswordLinkText: 'رمز عبور را فراموش کرده‌اید؟',
    switchToRegisterText: 'حساب کاربری ندارید؟ ثبت‌نام',
    resetTitle: 'بازیابی رمز عبور',
    resetDescription: 'شماره موبایل خود را وارد کنید تا کد تأیید پیامکی ارسال شود و سپس رمز عبور جدید تعیین کنید.',
    newPasswordLabel: 'رمز عبور جدید',
    newPasswordPlaceholder: 'حداقل ۸ کاراکتر (حروف و عدد)',
    confirmNewPasswordLabel: 'تکرار رمز عبور جدید',
    confirmNewPasswordPlaceholder: 'رمز عبور جدید را دوباره وارد کنید',
    resetButtonText: 'ثبت رمز عبور جدید',
    backToLoginText: 'بازگشت به صفحه ورود',
    termsText: 'عضویت به معنای پذیرش قوانین و حریم خصوصی دِناوند است.',
    termsUrl: '/pages/about.html',
    smsReadyNotice: 'ارسال و بررسی کد پیامکی در سرور انجام می‌شود و آماده اتصال به پنل پیامک است.'
  },
  visual: {
    presetId: 'editorial-split',
    layout: 'split-right', // 'split-right' | 'split-left' | 'centered' | 'top-banner'
    maxWidth: 790,
    padding: 30,
    spacing: 13,
    align: 'right', // 'right' | 'center'
    borderRadius: 12,
    shadow: 'elevated', // 'none' | 'soft' | 'elevated' | 'dramatic'
    fontFamily: 'Vazirmatn', // 'Vazirmatn' | 'system'
    titleSize: 22,
    bodySize: 13.5,
    useThemeColors: true,
    bgColor: '#16181f',
    textColor: '#f2efea',
    mutedColor: '#a8a298',
    buttonBg: '#c6a46c',
    buttonText: '#111215',
    borderColor: '#2c313b',
    overlayOpacity: 62,
    showLogo: true,
    logoUrl: '/assets/aistudio/Redesigning_luxury_brand_logo_mo__bd38b586_211e02fc.jpg',
    logoSize: 38,
    showImage: true,
    imageUrl: '/src/assets/images/hero_denavand_wall_art_1798132419759.jpg',
    imagePosition: 'side', // 'side' | 'top' | 'none'
    imageFit: 'cover', // 'cover' | 'contain'
    imageHeight: 190,
    imageAlt: 'آثار دکوراتیو چوبی دِناوند'
  },
  updatedAt: null,
  publishedAt: null
};

export const POPUP_LAYOUT_PRESETS = [
  {
    id: 'editorial-split',
    name: 'دوستونه ادیتوریال',
    subtitle: 'تصویر معماری در کنار فرم ثبت‌نام',
    patch: {
      presetId: 'editorial-split',
      layout: 'split-right',
      maxWidth: 790,
      padding: 30,
      spacing: 13,
      align: 'right',
      borderRadius: 12,
      shadow: 'elevated',
      showImage: true,
      imagePosition: 'side',
      showLogo: true,
      logoSize: 38,
      titleSize: 22,
      bodySize: 13.5
    }
  },
  {
    id: 'centered-luxury',
    name: 'مینیمال متمرکز',
    subtitle: 'کارت باریک و شیک بدون تصویر جانبی',
    patch: {
      presetId: 'centered-luxury',
      layout: 'centered',
      maxWidth: 460,
      padding: 32,
      spacing: 14,
      align: 'center',
      borderRadius: 14,
      shadow: 'dramatic',
      showImage: false,
      imagePosition: 'none',
      showLogo: true,
      logoSize: 44,
      titleSize: 21,
      bodySize: 13.5
    }
  },
  {
    id: 'gallery-left',
    name: 'کارت گالری معکوس',
    subtitle: 'تصویر در سمت چپ با گوشه‌های تیزتر',
    patch: {
      presetId: 'gallery-left',
      layout: 'split-left',
      maxWidth: 800,
      padding: 28,
      spacing: 12,
      align: 'right',
      borderRadius: 6,
      shadow: 'soft',
      showImage: true,
      imagePosition: 'side',
      showLogo: true,
      logoSize: 34,
      titleSize: 21,
      bodySize: 13.5
    }
  },
  {
    id: 'atelier-banner',
    name: 'بنر آتلیه',
    subtitle: 'تصویر افقی بالای فرم برای حس مجله‌ای',
    patch: {
      presetId: 'atelier-banner',
      layout: 'top-banner',
      maxWidth: 500,
      padding: 26,
      spacing: 12,
      align: 'right',
      borderRadius: 12,
      shadow: 'elevated',
      showImage: true,
      imagePosition: 'top',
      imageHeight: 165,
      showLogo: true,
      logoSize: 36,
      titleSize: 20,
      bodySize: 13
    }
  }
];

function stripTags(str, maxLen = 400) {
  return String(str ?? '')
    .replace(/<[^>]*>/g, '')
    .replace(/[<>]/g, '')
    .trim()
    .slice(0, maxLen);
}

function clampNum(val, min, max, fallback) {
  const n = Number(val);
  if (!Number.isFinite(n)) return fallback;
  return Math.min(max, Math.max(min, n));
}

function sanitizeHexColor(val, fallback) {
  const s = String(val ?? '').trim();
  if (/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(s)) return s;
  return fallback;
}

export function sanitizePopupConfig(raw) {
  const base = structuredClone(DEFAULT_REG_POPUP_CONFIG);
  if (!raw || typeof raw !== 'object') return base;

  const repeatIds = new Set(REPEAT_FREQUENCY_OPTIONS.map((o) => o.id));
  const rawPages = raw.pageRules || {};
  const allowedPageIds = new Set(STOREFRONT_PAGE_OPTIONS.map((p) => p.id));

  const excludePages = Array.from(new Set([
    ...ALWAYS_EXCLUDED_PAGES,
    ...(Array.isArray(rawPages.excludePages) ? rawPages.excludePages.filter((id) => typeof id === 'string') : [])
  ]));

  const includePages = Array.isArray(rawPages.includePages)
    ? Array.from(new Set(rawPages.includePages.filter((id) => allowedPageIds.has(id) && !ALWAYS_EXCLUDED_PAGES.includes(id))))
    : base.pageRules.includePages;

  const c = raw.content || {};
  const v = raw.visual || {};
  const d = raw.devices || {};

  return {
    version: Number(raw.version) || 1,
    enabled: raw.enabled !== false,
    delaySeconds: Math.round(clampNum(raw.delaySeconds, 0, 600, base.delaySeconds)),
    repeatFrequency: repeatIds.has(raw.repeatFrequency) ? raw.repeatFrequency : base.repeatFrequency,
    reappearAfterDismiss: raw.reappearAfterDismiss !== false,
    dismissCooldownDays: Math.round(clampNum(raw.dismissCooldownDays, 1, 365, base.dismissCooldownDays)),
    guestsOnly: raw.guestsOnly !== false,
    closeOnBackdrop: raw.closeOnBackdrop !== false,
    closeOnEscape: raw.closeOnEscape !== false,
    requireSmsOnRegister: raw.requireSmsOnRegister !== false,
    enablePasswordRecovery: raw.enablePasswordRecovery !== false,
    otpCooldownSeconds: Math.round(clampNum(raw.otpCooldownSeconds, 30, 600, base.otpCooldownSeconds)),
    devices: {
      desktop: d.desktop !== false,
      tablet: d.tablet !== false,
      mobile: d.mobile !== false
    },
    pageRules: {
      mode: rawPages.mode === 'include' ? 'include' : 'exclude',
      includePages,
      excludePages
    },
    content: {
      registerTitle: stripTags(c.registerTitle ?? base.content.registerTitle, 120),
      registerDescription: stripTags(c.registerDescription ?? base.content.registerDescription, 320),
      registerSupporting: stripTags(c.registerSupporting ?? base.content.registerSupporting, 200),
      promoText: stripTags(c.promoText ?? base.content.promoText, 160),
      mobileLabel: stripTags(c.mobileLabel ?? base.content.mobileLabel, 60),
      mobilePlaceholder: stripTags(c.mobilePlaceholder ?? base.content.mobilePlaceholder, 60),
      getSmsButtonText: stripTags(c.getSmsButtonText ?? base.content.getSmsButtonText, 40),
      resendSmsButtonText: stripTags(c.resendSmsButtonText ?? base.content.resendSmsButtonText, 40),
      otpLabel: stripTags(c.otpLabel ?? base.content.otpLabel, 60),
      otpPlaceholder: stripTags(c.otpPlaceholder ?? base.content.otpPlaceholder, 60),
      passwordLabel: stripTags(c.passwordLabel ?? base.content.passwordLabel, 60),
      passwordPlaceholder: stripTags(c.passwordPlaceholder ?? base.content.passwordPlaceholder, 80),
      confirmPasswordLabel: stripTags(c.confirmPasswordLabel ?? base.content.confirmPasswordLabel, 60),
      confirmPasswordPlaceholder: stripTags(c.confirmPasswordPlaceholder ?? base.content.confirmPasswordPlaceholder, 80),
      registerButtonText: stripTags(c.registerButtonText ?? base.content.registerButtonText, 50),
      switchToLoginText: stripTags(c.switchToLoginText ?? base.content.switchToLoginText, 80),
      loginTitle: stripTags(c.loginTitle ?? base.content.loginTitle, 120),
      loginDescription: stripTags(c.loginDescription ?? base.content.loginDescription, 320),
      loginButtonText: stripTags(c.loginButtonText ?? base.content.loginButtonText, 50),
      forgotPasswordLinkText: stripTags(c.forgotPasswordLinkText ?? base.content.forgotPasswordLinkText, 80),
      switchToRegisterText: stripTags(c.switchToRegisterText ?? base.content.switchToRegisterText, 80),
      resetTitle: stripTags(c.resetTitle ?? base.content.resetTitle, 120),
      resetDescription: stripTags(c.resetDescription ?? base.content.resetDescription, 320),
      newPasswordLabel: stripTags(c.newPasswordLabel ?? base.content.newPasswordLabel, 60),
      newPasswordPlaceholder: stripTags(c.newPasswordPlaceholder ?? base.content.newPasswordPlaceholder, 80),
      confirmNewPasswordLabel: stripTags(c.confirmNewPasswordLabel ?? base.content.confirmNewPasswordLabel, 60),
      confirmNewPasswordPlaceholder: stripTags(c.confirmNewPasswordPlaceholder ?? base.content.confirmNewPasswordPlaceholder, 80),
      resetButtonText: stripTags(c.resetButtonText ?? base.content.resetButtonText, 50),
      backToLoginText: stripTags(c.backToLoginText ?? base.content.backToLoginText, 80),
      termsText: stripTags(c.termsText ?? base.content.termsText, 240),
      termsUrl: sanitizeSafeHref(c.termsUrl ?? base.content.termsUrl),
      smsReadyNotice: stripTags(c.smsReadyNotice ?? base.content.smsReadyNotice, 220)
    },
    visual: {
      presetId: stripTags(v.presetId ?? base.visual.presetId, 40),
      layout: ['split-right', 'split-left', 'centered', 'top-banner'].includes(v.layout) ? v.layout : base.visual.layout,
      maxWidth: Math.round(clampNum(v.maxWidth, 380, 960, base.visual.maxWidth)),
      padding: Math.round(clampNum(v.padding, 16, 52, base.visual.padding)),
      spacing: Math.round(clampNum(v.spacing, 6, 28, base.visual.spacing)),
      align: v.align === 'center' ? 'center' : 'right',
      borderRadius: Math.round(clampNum(v.borderRadius, 0, 32, base.visual.borderRadius)),
      shadow: ['none', 'soft', 'elevated', 'dramatic'].includes(v.shadow) ? v.shadow : base.visual.shadow,
      fontFamily: v.fontFamily === 'system' ? 'system' : 'Vazirmatn',
      titleSize: Math.round(clampNum(v.titleSize, 16, 34, base.visual.titleSize)),
      bodySize: clampNum(v.bodySize, 12, 18, base.visual.bodySize),
      useThemeColors: v.useThemeColors !== false,
      bgColor: sanitizeHexColor(v.bgColor, base.visual.bgColor),
      textColor: sanitizeHexColor(v.textColor, base.visual.textColor),
      mutedColor: sanitizeHexColor(v.mutedColor, base.visual.mutedColor),
      buttonBg: sanitizeHexColor(v.buttonBg, base.visual.buttonBg),
      buttonText: sanitizeHexColor(v.buttonText, base.visual.buttonText),
      borderColor: sanitizeHexColor(v.borderColor, base.visual.borderColor),
      overlayOpacity: Math.round(clampNum(v.overlayOpacity, 20, 90, base.visual.overlayOpacity)),
      showLogo: v.showLogo !== false,
      logoUrl: sanitizeSafeImgSrc(v.logoUrl ?? base.visual.logoUrl),
      logoSize: Math.round(clampNum(v.logoSize, 24, 72, base.visual.logoSize)),
      showImage: v.showImage !== false,
      imageUrl: sanitizeSafeImgSrc(v.imageUrl ?? base.visual.imageUrl),
      imagePosition: ['side', 'top', 'none'].includes(v.imagePosition) ? v.imagePosition : base.visual.imagePosition,
      imageFit: v.imageFit === 'contain' ? 'contain' : 'cover',
      imageHeight: Math.round(clampNum(v.imageHeight, 100, 360, base.visual.imageHeight)),
      imageAlt: stripTags(v.imageAlt ?? base.visual.imageAlt, 140)
    },
    updatedAt: typeof raw.updatedAt === 'string' ? raw.updatedAt : null,
    publishedAt: typeof raw.publishedAt === 'string' ? raw.publishedAt : null
  };
}

export function validatePopupConfigForPublish(cfg) {
  const errors = [];
  const warnings = [];

  if (!cfg.content.registerTitle) errors.push('عنوان پنجره ثبت‌نام نمی‌تواند خالی باشد.');
  if (!cfg.content.registerButtonText) errors.push('متن دکمه ثبت‌نام نمی‌تواند خالی باشد.');
  if (!cfg.content.loginTitle) errors.push('عنوان فرم ورود نمی‌تواند خالی باشد.');
  if (!cfg.content.loginButtonText) errors.push('متن دکمه ورود نمی‌تواند خالی باشد.');
  if (!cfg.content.mobileLabel || !cfg.content.passwordLabel || !cfg.content.confirmPasswordLabel) {
    errors.push('برچسب فیلدهای شماره موبایل، رمز عبور و تکرار آن الزامی است.');
  }
  if (!cfg.devices.desktop && !cfg.devices.tablet && !cfg.devices.mobile) {
    warnings.push('هیچ دستگاهی (دسکتاپ، تبلت یا موبایل) برای نمایش پنجره فعال نیست.');
  }
  if (cfg.delaySeconds < 5) {
    warnings.push('زمان تأخیر کمتر از ۵ ثانیه ممکن است برای بازدیدکننده ناخوشایند باشد (پیش‌فرض پیشنهادی: ۳۵ ثانیه).');
  }
  if (cfg.pageRules.mode === 'include' && cfg.pageRules.includePages.length === 0) {
    warnings.push('در حالت «فقط صفحات انتخابی»، هیچ صفحه‌ای انتخاب نشده است.');
  }
  if (!cfg.guestsOnly) {
    warnings.push('توصیه می‌شود گزینه «فقط برای کاربران واردنشده» فعال بماند.');
  }
  if (cfg.content.termsUrl && !sanitizeSafeHref(cfg.content.termsUrl)) {
    errors.push('نشانی صفحه قوانین و حریم خصوصی معتبر نیست.');
  }

  return { ok: errors.length === 0, errors, warnings };
}

export function buildPopupInlineStyle(cfg) {
  const v = cfg.visual;
  const shadowMap = {
    none: 'none',
    soft: '0 8px 24px rgba(0, 0, 0, 0.22)',
    elevated: '0 22px 56px rgba(0, 0, 0, 0.38)',
    dramatic: '0 32px 84px rgba(0, 0, 0, 0.56)'
  };

  const vars = [
    `--rp-max-w:${v.maxWidth}px`,
    `--rp-pad:${v.padding}px`,
    `--rp-gap:${v.spacing}px`,
    `--rp-radius:${v.borderRadius}px`,
    `--rp-title-size:${v.titleSize}px`,
    `--rp-body-size:${v.bodySize}px`,
    `--rp-logo-size:${v.logoSize}px`,
    `--rp-img-h:${v.imageHeight}px`,
    `--rp-img-fit:${v.imageFit}`,
    `--rp-align:${v.align}`,
    `--rp-shadow:${shadowMap[v.shadow] || shadowMap.elevated}`,
    `--rp-font:${v.fontFamily === 'system' ? "system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif" : 'var(--font-persian)'}`,
    `--rp-overlay-alpha:${(v.overlayOpacity / 100).toFixed(2)}`
  ];

  if (!v.useThemeColors) {
    vars.push(
      `--rp-bg:${v.bgColor}`,
      `--rp-text:${v.textColor}`,
      `--rp-muted:${v.mutedColor}`,
      `--rp-btn-bg:${v.buttonBg}`,
      `--rp-btn-text:${v.buttonText}`,
      `--rp-border:${v.borderColor}`
    );
  }

  return vars.join(';');
}

/**
 * Generates sanitized HTML for the registration/login card.
 * Used identically inside the live storefront modal AND the Admin Live Preview.
 */
export function buildPopupCardHTML(cfg, {
  mode = 'register',
  isPreview = false,
  idPrefix = 'dnv-reg',
  fieldErrors = {},
  values = {},
  statusBanner = null,
  submitting = false,
  sendingSms = false,
  smsCooldownLeft = 0,
  showPassword = false,
  showConfirmPassword = false
} = {}) {
  const c = cfg.content;
  const v = cfg.visual;
  const safeMode = mode === 'login' ? 'login' : mode === 'reset' ? 'reset' : 'register';
  const isRegister = safeMode === 'register';
  const isLogin = safeMode === 'login';
  const isReset = safeMode === 'reset';
  const showSmsControls = (isRegister && cfg.requireSmsOnRegister !== false) || isReset;

  const hasImage = v.showImage && v.imageUrl && v.imagePosition !== 'none' && v.layout !== 'centered';
  const effectiveLayout = !hasImage
    ? 'centered'
    : (v.imagePosition === 'top' || v.layout === 'top-banner')
      ? 'top-banner'
      : v.layout === 'split-left'
        ? 'split-left'
        : 'split-right';

  const safeLogo = v.showLogo ? sanitizeSafeImgSrc(v.logoUrl) : '';
  const safeImage = hasImage ? sanitizeSafeImgSrc(v.imageUrl) : '';
  const safeTermsUrl = sanitizeSafeHref(c.termsUrl);

  const title = isRegister ? c.registerTitle : isReset ? c.resetTitle : c.loginTitle;
  const desc = isRegister ? c.registerDescription : isReset ? c.resetDescription : c.loginDescription;
  const btnText = isRegister ? c.registerButtonText : isReset ? c.resetButtonText : c.loginButtonText;
  const pwdLabel = isReset ? c.newPasswordLabel : c.passwordLabel;
  const pwdPlaceholder = isReset ? c.newPasswordPlaceholder : c.passwordPlaceholder;
  const confirmLabel = isReset ? c.confirmNewPasswordLabel : c.confirmPasswordLabel;
  const confirmPlaceholder = isReset ? c.confirmNewPasswordPlaceholder : c.confirmPasswordPlaceholder;

  const smsBtnLabel = sendingSms
    ? 'در حال ارسال...'
    : smsCooldownLeft > 0
      ? `${c.resendSmsButtonText || 'ارسال مجدد'} (${toPersianDigits(smsCooldownLeft)})`
      : (c.getSmsButtonText || 'دریافت پیامک');

  const mediaPane = safeImage ? `
    <div class="dnv-rp-media">
      <img src="${escapeHTML(safeImage)}" alt="${escapeHTML(v.imageAlt || 'دِناوند')}" referrerpolicy="no-referrer" />
      <div class="dnv-rp-media-veil" aria-hidden="true"></div>
      ${c.promoText ? `<div class="dnv-rp-media-promo">${escapeHTML(c.promoText)}</div>` : ''}
    </div>` : '';

  const bannerMarkup = statusBanner ? `
    <div class="dnv-rp-banner dnv-rp-banner--${escapeHTML(statusBanner.type || 'info')}" role="alert">
      ${escapeHTML(statusBanner.message || '')}
    </div>` : '';

  const disabledAttr = submitting ? 'disabled' : '';
  const smsBtnDisabled = isPreview || sendingSms || smsCooldownLeft > 0 ? 'disabled' : '';

  return `
    <div class="dnv-rp-card dnv-rp-card--${effectiveLayout} ${v.useThemeColors ? 'dnv-rp-card--themed' : 'dnv-rp-card--custom'}" style="${buildPopupInlineStyle(cfg)}" dir="rtl">
      ${!isPreview ? `<button type="button" class="dnv-rp-close" data-rp-close aria-label="بستن پنجره">${ICONS.close}</button>` : `<span class="dnv-rp-close dnv-rp-close--preview" aria-hidden="true">${ICONS.close}</span>`}
      ${effectiveLayout === 'split-right' || effectiveLayout === 'top-banner' ? mediaPane : ''}

      <div class="dnv-rp-body">
        ${safeLogo ? `
          <div class="dnv-rp-logo-row">
            <img src="${escapeHTML(safeLogo)}" alt="دِناوند" class="dnv-rp-logo" referrerpolicy="no-referrer" />
            <span class="dnv-rp-brand-name">دِناوند</span>
          </div>` : ''}

        ${c.promoText && !safeImage ? `<div class="dnv-rp-promo-pill">${escapeHTML(c.promoText)}</div>` : ''}

        <h2 class="dnv-rp-title" id="${escapeHTML(idPrefix)}-title">${escapeHTML(title)}</h2>
        ${desc ? `<p class="dnv-rp-desc">${escapeHTML(desc)}</p>` : ''}
        ${isRegister && c.registerSupporting ? `<p class="dnv-rp-support">${escapeHTML(c.registerSupporting)}</p>` : ''}

        ${bannerMarkup}

        <form class="dnv-rp-form" data-rp-form="${safeMode}" novalidate>
          <div class="dnv-rp-field">
            <label for="${escapeHTML(idPrefix)}-mobile">${escapeHTML(c.mobileLabel)}</label>
            <div class="${showSmsControls ? 'dnv-rp-mobile-row' : ''}">
              <input
                id="${escapeHTML(idPrefix)}-mobile"
                name="mobile"
                type="tel"
                inputmode="numeric"
                autocomplete="tel"
                dir="ltr"
                class="dnv-rp-input ${fieldErrors.mobile ? 'is-invalid' : ''}"
                placeholder="${escapeHTML(c.mobilePlaceholder)}"
                value="${escapeHTML(values.mobile || '')}"
                ${isPreview ? 'readonly' : ''}
              />
              ${showSmsControls ? `
                <button type="button" class="dnv-rp-sms-btn" data-rp-send-sms="${isReset ? 'reset_password' : 'register'}" ${smsBtnDisabled}>
                  ${escapeHTML(smsBtnLabel)}
                </button>` : ''}
            </div>
            ${fieldErrors.mobile ? `<span class="dnv-rp-error">${escapeHTML(fieldErrors.mobile)}</span>` : ''}
          </div>

          ${showSmsControls ? `
            <div class="dnv-rp-field">
              <label for="${escapeHTML(idPrefix)}-otp">${escapeHTML(c.otpLabel)}</label>
              <input
                id="${escapeHTML(idPrefix)}-otp"
                name="otpCode"
                type="text"
                inputmode="numeric"
                autocomplete="one-time-code"
                maxlength="8"
                dir="ltr"
                class="dnv-rp-input dnv-rp-input--otp ${fieldErrors.otpCode ? 'is-invalid' : ''}"
                placeholder="${escapeHTML(c.otpPlaceholder)}"
                value="${escapeHTML(values.otpCode || '')}"
                ${isPreview ? 'readonly' : ''}
              />
              ${fieldErrors.otpCode ? `<span class="dnv-rp-error">${escapeHTML(fieldErrors.otpCode)}</span>` : ''}
            </div>` : ''}

          <div class="dnv-rp-field">
            <div class="dnv-rp-label-row">
              <label for="${escapeHTML(idPrefix)}-password">${escapeHTML(pwdLabel)}</label>
              ${isLogin && cfg.enablePasswordRecovery !== false ? `
                <button type="button" class="dnv-rp-forgot-link" data-rp-switch="reset">
                  ${escapeHTML(c.forgotPasswordLinkText || 'رمز عبور را فراموش کرده‌اید؟')}
                </button>` : ''}
            </div>
            <div class="dnv-rp-pwd-wrap">
              <input
                id="${escapeHTML(idPrefix)}-password"
                name="password"
                type="${showPassword ? 'text' : 'password'}"
                autocomplete="${isLogin ? 'current-password' : 'new-password'}"
                dir="ltr"
                class="dnv-rp-input ${fieldErrors.password ? 'is-invalid' : ''}"
                placeholder="${escapeHTML(pwdPlaceholder)}"
                ${isPreview ? 'readonly' : ''}
              />
              <button type="button" class="dnv-rp-pwd-toggle" data-rp-toggle-pwd="password" aria-label="نمایش یا مخفی کردن رمز عبور">
                ${showPassword ? ICONS.eyeOff : ICONS.eye}
              </button>
            </div>
            ${fieldErrors.password ? `<span class="dnv-rp-error">${escapeHTML(fieldErrors.password)}</span>` : ''}
          </div>

          ${!isLogin ? `
            <div class="dnv-rp-field">
              <label for="${escapeHTML(idPrefix)}-confirm">${escapeHTML(confirmLabel)}</label>
              <div class="dnv-rp-pwd-wrap">
                <input
                  id="${escapeHTML(idPrefix)}-confirm"
                  name="confirmPassword"
                  type="${showConfirmPassword ? 'text' : 'password'}"
                  autocomplete="new-password"
                  dir="ltr"
                  class="dnv-rp-input ${fieldErrors.confirmPassword ? 'is-invalid' : ''}"
                  placeholder="${escapeHTML(confirmPlaceholder)}"
                  ${isPreview ? 'readonly' : ''}
                />
                <button type="button" class="dnv-rp-pwd-toggle" data-rp-toggle-pwd="confirmPassword" aria-label="نمایش یا مخفی کردن تکرار رمز عبور">
                  ${showConfirmPassword ? ICONS.eyeOff : ICONS.eye}
                </button>
              </div>
              ${fieldErrors.confirmPassword ? `<span class="dnv-rp-error">${escapeHTML(fieldErrors.confirmPassword)}</span>` : ''}
            </div>` : ''}

          <button type="submit" class="dnv-rp-submit" ${isPreview ? 'disabled' : disabledAttr}>
            ${submitting ? 'در حال ارسال...' : escapeHTML(btnText)}
          </button>

          <div class="dnv-rp-mode-links">
            ${isRegister ? `<button type="button" class="dnv-rp-switch" data-rp-switch="login">${escapeHTML(c.switchToLoginText)}</button>` : ''}
            ${isLogin ? `<button type="button" class="dnv-rp-switch" data-rp-switch="register">${escapeHTML(c.switchToRegisterText)}</button>` : ''}
            ${isReset ? `<button type="button" class="dnv-rp-switch" data-rp-switch="login">${escapeHTML(c.backToLoginText || 'بازگشت به ورود')}</button>` : ''}
          </div>
        </form>

        ${c.termsText && isRegister ? `
          <p class="dnv-rp-terms">
            ${safeTermsUrl
              ? `<a href="${escapeHTML(safeTermsUrl)}" target="_blank" rel="noopener noreferrer">${escapeHTML(c.termsText)}</a>`
              : escapeHTML(c.termsText)}
          </p>` : ''}

        ${showSmsControls && c.smsReadyNotice ? `
          <p class="dnv-rp-sms-note" title="آماده اتصال به پنل پیامک در بک‌اند">
            ${ICONS.shield}
            <span>${escapeHTML(c.smsReadyNotice)}</span>
          </p>` : ''}
      </div>

      ${effectiveLayout === 'split-left' ? mediaPane : ''}
    </div>`;
}

export function formatDelaySummary(seconds) {
  const s = Math.max(0, Math.round(Number(seconds) || 0));
  if (s === 0) return 'بلافاصله';
  return `${toPersianDigits(s)} ثانیه`;
}
