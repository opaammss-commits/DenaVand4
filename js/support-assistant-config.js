/**
 * DENAVAND — Floating Support Assistant Shared Config, Sanitizer & API Client
 *
 * PERSISTENCE & SECURITY:
 *  - Admin settings MUST live in the MySQL/MariaDB database behind PHP API endpoints.
 *  - NEVER uses localStorage as source of truth for admin settings or contact info.
 *  - Ships with EMPTY contact details (zero invented phone numbers or fake IDs).
 *  - Sanitizes all URLs, colors, numeric bounds, and HTML text before rendering.
 */

import { ICONS } from './icons.js';
import { escapeHTML, toEnglishDigits } from './utils.js';

export const SUPPORT_ENDPOINTS = {
  publicConfig: '/api/settings/support-assistant',
  adminConfig: '/api/admin/settings/support-assistant'
};

export const SUPPORT_ICON_OPTIONS = [
  { key: 'messageCircle', label: 'حباب پیام' },
  { key: 'headset', label: 'هدست پشتیبانی' },
  { key: 'lifeBuoy', label: 'راهنما / پشتیبانی' },
  { key: 'send', label: 'پیام‌رسان' },
  { key: 'phone', label: 'تلفن' }
];

export const CUSTOM_METHOD_ICONS = [
  { key: 'messageCircle', label: 'پیام' },
  { key: 'send', label: 'تلگرام / پیام‌رسان' },
  { key: 'phone', label: 'تلفن' },
  { key: 'instagram', label: 'اینستاگرام' },
  { key: 'headset', label: 'پشتیبانی' },
  { key: 'externalLink', label: 'لینک خارجی' }
];

export const SHADOW_CSS_MAP = {
  none: 'none',
  soft: '0 4px 16px rgba(0, 0, 0, 0.14)',
  medium: '0 10px 30px rgba(0, 0, 0, 0.24)',
  strong: '0 16px 44px rgba(0, 0, 0, 0.36)'
};

export const DEFAULT_SUPPORT_CONFIG = {
  general: {
    enabled: true,
    pages: {
      home: true,
      shop: true,
      category: true,
      product: true,
      other: false
    },
    showOnDesktop: true,
    showOnMobile: true,
    initialDelaySeconds: 8,
    displayDurationSeconds: 7,
    repeatIntervalSeconds: 60,
    maxShowsPerSession: 3,
    allowManualDismiss: true,
    afterDismiss: 'icon_only' // 'icon_only' | 'hide_bubble_until_next_page' | 'hide_until_next_visit'
  },
  content: {
    homeTitle: 'نیاز به راهنمایی یا ساخت سفارشی؟',
    homeMessage: 'محصول مورد نظرتون رو پیدا نکردید؟ به ما بگید تا براتون بسازیم!',
    productTitle: 'سوال درباره این محصول',
    productMessage: 'سوالی در رابطه با این محصول دارید؟ به پشتیبانی پیام بدید.',
    iconKey: 'messageCircle',
    iconAriaLabel: 'باز کردن صفحه پشتیبانی دِناوند'
  },
  appearance: {
    position: 'bottom-left', // 'bottom-left' | 'bottom-right'
    offsetX: 20,
    offsetY: 20,
    iconSize: 56,
    useThemeColors: true,
    iconBg: '#c9a96e',
    iconColor: '#111111',
    bubbleBg: '#1a1a1d',
    bubbleTitleColor: '#f5f2eb',
    bubbleTextColor: '#c8c4bc',
    bubbleBorderColor: '#35353a',
    borderWidth: 1,
    borderRadius: 12,
    shadowLevel: 'medium',
    fontSize: 13,
    maxWidth: 290,
    padding: 14
  },
  supportPage: {
    title: 'پشتیبانی و ارتباط با دِناوند',
    subtitle: 'تیم دِناوند آماده پاسخگویی به سوالات شما درباره محصولات، سفارش‌های سفارشی و پیگیری خرید است.',
    intro: 'از طریق راه‌های ارتباطی زیر می‌توانید مستقیم با کارگاه و پشتیبانی دِناوند در تماس باشید.',
    workingHours: '',
    // Intentionally empty — admin configures real contact details in database
    phone: {
      enabled: true,
      label: 'تلفن پشتیبانی',
      value: '',
      description: ''
    },
    telegram: {
      enabled: true,
      label: 'تلگرام پشتیبانی',
      id: '',
      url: '',
      description: ''
    },
    customMethods: []
  }
};

function clampNumber(val, min, max, fallback) {
  const n = Number(val);
  if (!Number.isFinite(n)) return fallback;
  return Math.max(min, Math.min(max, Math.round(n)));
}

function cleanColor(raw, fallback) {
  const v = String(raw || '').trim();
  return /^#[0-9a-fA-F]{3,8}$/.test(v) ? v : fallback;
}

function cleanText(raw, maxLen = 240) {
  return String(raw ?? '').trim().slice(0, maxLen);
}

/**
 * Validates clickable URLs for support links (blocks javascript:, data:, vbscript:, etc.).
 */
export function sanitizeContactHref(raw, { allowTel = true, allowMailto = true } = {}) {
  const v = String(raw || '').trim();
  if (!v) return '';
  if (v.startsWith('/') && !v.startsWith('//')) return v;
  const lower = v.toLowerCase();
  if (allowTel && lower.startsWith('tel:')) {
    const digits = toEnglishDigits(v.slice(4)).replace(/[^0-9+]/g, '');
    return digits ? `tel:${digits}` : '';
  }
  if (allowMailto && lower.startsWith('mailto:')) {
    const email = v.slice(7).trim();
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) ? `mailto:${email}` : '';
  }
  try {
    const parsed = new URL(v);
    if (parsed.protocol === 'https:' || parsed.protocol === 'http:') {
      return parsed.href;
    }
    return '';
  } catch {
    return '';
  }
}

export function buildTelHref(rawPhone) {
  const digits = toEnglishDigits(String(rawPhone || '')).replace(/[^0-9+]/g, '');
  return digits.length >= 3 ? `tel:${digits}` : '';
}

/**
 * Builds a clean, validated config object from arbitrary server/form input.
 */
export function sanitizeSupportConfig(raw) {
  const def = DEFAULT_SUPPORT_CONFIG;
  const src = raw && typeof raw === 'object' ? raw : {};
  const gen = src.general && typeof src.general === 'object' ? src.general : {};
  const pages = gen.pages && typeof gen.pages === 'object' ? gen.pages : {};
  const content = src.content && typeof src.content === 'object' ? src.content : {};
  const app = src.appearance && typeof src.appearance === 'object' ? src.appearance : {};
  const sp = src.supportPage && typeof src.supportPage === 'object' ? src.supportPage : {};
  const phone = sp.phone && typeof sp.phone === 'object' ? sp.phone : {};
  const tg = sp.telegram && typeof sp.telegram === 'object' ? sp.telegram : {};

  const validAfterDismiss = ['icon_only', 'hide_bubble_until_next_page', 'hide_until_next_visit'];
  const validIcons = SUPPORT_ICON_OPTIONS.map((i) => i.key);
  const validMethodIcons = CUSTOM_METHOD_ICONS.map((i) => i.key);
  const validShadows = Object.keys(SHADOW_CSS_MAP);

  const customMethods = (Array.isArray(sp.customMethods) ? sp.customMethods : [])
    .slice(0, 12)
    .map((m, idx) => {
      if (!m || typeof m !== 'object') return null;
      const label = cleanText(m.label, 80);
      if (!label) return null;
      return {
        id: String(m.id || `cm-${idx}`).replace(/[^a-zA-Z0-9_-]/g, '') || `cm-${idx}`,
        enabled: m.enabled !== false,
        label,
        value: cleanText(m.value, 160),
        url: sanitizeContactHref(m.url, { allowTel: true, allowMailto: true }),
        description: cleanText(m.description, 240),
        icon: validMethodIcons.includes(m.icon) ? m.icon : 'messageCircle',
        allowCopy: m.allowCopy !== false
      };
    })
    .filter(Boolean);

  return {
    general: {
      enabled: typeof gen.enabled === 'boolean' ? gen.enabled : def.general.enabled,
      pages: {
        home: typeof pages.home === 'boolean' ? pages.home : def.general.pages.home,
        shop: typeof pages.shop === 'boolean' ? pages.shop : def.general.pages.shop,
        category: typeof pages.category === 'boolean' ? pages.category : def.general.pages.category,
        product: typeof pages.product === 'boolean' ? pages.product : def.general.pages.product,
        other: Boolean(pages.other)
      },
      showOnDesktop: typeof gen.showOnDesktop === 'boolean' ? gen.showOnDesktop : true,
      showOnMobile: typeof gen.showOnMobile === 'boolean' ? gen.showOnMobile : true,
      initialDelaySeconds: clampNumber(gen.initialDelaySeconds, 1, 300, def.general.initialDelaySeconds),
      displayDurationSeconds: clampNumber(gen.displayDurationSeconds, 2, 60, def.general.displayDurationSeconds),
      repeatIntervalSeconds: clampNumber(gen.repeatIntervalSeconds, 15, 1800, def.general.repeatIntervalSeconds),
      maxShowsPerSession: clampNumber(gen.maxShowsPerSession, 1, 20, def.general.maxShowsPerSession),
      allowManualDismiss: typeof gen.allowManualDismiss === 'boolean' ? gen.allowManualDismiss : true,
      afterDismiss: validAfterDismiss.includes(gen.afterDismiss) ? gen.afterDismiss : 'icon_only'
    },
    content: {
      homeTitle: cleanText(content.homeTitle ?? def.content.homeTitle, 90),
      homeMessage: cleanText(content.homeMessage ?? def.content.homeMessage, 220),
      productTitle: cleanText(content.productTitle ?? def.content.productTitle, 90),
      productMessage: cleanText(content.productMessage ?? def.content.productMessage, 220),
      iconKey: validIcons.includes(content.iconKey) ? content.iconKey : 'messageCircle',
      iconAriaLabel: cleanText(content.iconAriaLabel ?? def.content.iconAriaLabel, 120)
    },
    appearance: {
      position: app.position === 'bottom-right' ? 'bottom-right' : 'bottom-left',
      offsetX: clampNumber(app.offsetX, 8, 80, def.appearance.offsetX),
      offsetY: clampNumber(app.offsetY, 8, 120, def.appearance.offsetY),
      iconSize: clampNumber(app.iconSize, 42, 78, def.appearance.iconSize),
      useThemeColors: typeof app.useThemeColors === 'boolean' ? app.useThemeColors : true,
      iconBg: cleanColor(app.iconBg, def.appearance.iconBg),
      iconColor: cleanColor(app.iconColor, def.appearance.iconColor),
      bubbleBg: cleanColor(app.bubbleBg, def.appearance.bubbleBg),
      bubbleTitleColor: cleanColor(app.bubbleTitleColor, def.appearance.bubbleTitleColor),
      bubbleTextColor: cleanColor(app.bubbleTextColor, def.appearance.bubbleTextColor),
      bubbleBorderColor: cleanColor(app.bubbleBorderColor, def.appearance.bubbleBorderColor),
      borderWidth: clampNumber(app.borderWidth, 0, 4, def.appearance.borderWidth),
      borderRadius: clampNumber(app.borderRadius, 0, 28, def.appearance.borderRadius),
      shadowLevel: validShadows.includes(app.shadowLevel) ? app.shadowLevel : 'medium',
      fontSize: clampNumber(app.fontSize, 11, 18, def.appearance.fontSize),
      maxWidth: clampNumber(app.maxWidth, 200, 420, def.appearance.maxWidth),
      padding: clampNumber(app.padding, 8, 28, def.appearance.padding)
    },
    supportPage: {
      title: cleanText(sp.title ?? def.supportPage.title, 120),
      subtitle: cleanText(sp.subtitle ?? def.supportPage.subtitle, 280),
      intro: cleanText(sp.intro ?? def.supportPage.intro, 500),
      workingHours: cleanText(sp.workingHours ?? '', 160),
      phone: {
        enabled: typeof phone.enabled === 'boolean' ? phone.enabled : true,
        label: cleanText(phone.label || 'تلفن پشتیبانی', 80),
        value: cleanText(phone.value || '', 32),
        description: cleanText(phone.description || '', 240)
      },
      telegram: {
        enabled: typeof tg.enabled === 'boolean' ? tg.enabled : true,
        label: cleanText(tg.label || 'تلگرام پشتیبانی', 80),
        id: cleanText(tg.id || '', 80),
        url: sanitizeContactHref(tg.url || '', { allowTel: false, allowMailto: false }),
        description: cleanText(tg.description || '', 240)
      },
      customMethods
    }
  };
}

/**
 * Returns only enabled & genuinely configured contact methods (never renders empty placeholders).
 */
export function buildSafeContactItems(config) {
  const sp = sanitizeSupportConfig(config).supportPage;
  const items = [];

  if (sp.phone.enabled && sp.phone.value) {
    const telHref = buildTelHref(sp.phone.value);
    items.push({
      id: 'phone',
      kind: 'phone',
      icon: 'phone',
      label: sp.phone.label || 'تلفن پشتیبانی',
      displayValue: sp.phone.value,
      copyValue: sp.phone.value,
      href: telHref,
      actionLabel: telHref ? 'تماس تلفنی' : '',
      external: false,
      description: sp.phone.description
    });
  }

  if (sp.telegram.enabled && (sp.telegram.id || sp.telegram.url)) {
    const safeUrl = sanitizeContactHref(sp.telegram.url, { allowTel: false, allowMailto: false });
    items.push({
      id: 'telegram',
      kind: 'telegram',
      icon: 'send',
      label: sp.telegram.label || 'تلگرام پشتیبانی',
      displayValue: sp.telegram.id || safeUrl,
      copyValue: sp.telegram.id || safeUrl,
      href: safeUrl,
      actionLabel: safeUrl ? 'ارسال پیام در تلگرام' : '',
      external: true,
      description: sp.telegram.description
    });
  }

  for (const cm of sp.customMethods) {
    if (!cm.enabled) continue;
    const safeUrl = sanitizeContactHref(cm.url, { allowTel: true, allowMailto: true });
    if (!cm.value && !safeUrl) continue;
    items.push({
      id: cm.id,
      kind: 'custom',
      icon: cm.icon || 'messageCircle',
      label: cm.label,
      displayValue: cm.value || safeUrl,
      copyValue: cm.allowCopy ? (cm.value || safeUrl) : '',
      href: safeUrl,
      actionLabel: safeUrl
        ? (safeUrl.startsWith('tel:') ? 'تماس' : safeUrl.startsWith('mailto:') ? 'ارسال ایمیل' : 'باز کردن لینک')
        : '',
      external: safeUrl.startsWith('http'),
      description: cm.description
    });
  }

  return items;
}

export function getSupportCssVars(config) {
  const a = sanitizeSupportConfig(config).appearance;
  const shadow = SHADOW_CSS_MAP[a.shadowLevel] || SHADOW_CSS_MAP.medium;
  const parts = [
    `--sa-offset-x:${a.offsetX}px`,
    `--sa-offset-y:${a.offsetY}px`,
    `--sa-icon-size:${a.iconSize}px`,
    `--sa-border-w:${a.borderWidth}px`,
    `--sa-radius:${a.borderRadius}px`,
    `--sa-shadow:${shadow}`,
    `--sa-font-size:${a.fontSize}px`,
    `--sa-max-w:${a.maxWidth}px`,
    `--sa-pad:${a.padding}px`
  ];
  if (!a.useThemeColors) {
    parts.push(
      `--sa-icon-bg:${a.iconBg}`,
      `--sa-icon-fg:${a.iconColor}`,
      `--sa-bubble-bg:${a.bubbleBg}`,
      `--sa-bubble-title:${a.bubbleTitleColor}`,
      `--sa-bubble-text:${a.bubbleTextColor}`,
      `--sa-bubble-border:${a.bubbleBorderColor}`
    );
  }
  return parts.join(';');
}

/**
 * Shared HTML markup builder for both storefront widget and admin live preview.
 */
export function renderSupportWidgetInnerHTML(config, { pageType = 'home', showBubble = true, preview = false } = {}) {
  const cfg = sanitizeSupportConfig(config);
  const isProduct = pageType === 'product';
  const title = isProduct ? cfg.content.productTitle : cfg.content.homeTitle;
  const message = isProduct ? cfg.content.productMessage : cfg.content.homeMessage;
  const iconSvg = ICONS[cfg.content.iconKey] || ICONS.messageCircle;
  const hrefAttr = preview ? '#' : '/pages/support.html';

  return `
    <div class="dnv-sa-stack">
      <div class="dnv-sa-bubble ${showBubble ? 'is-visible' : ''}" role="status" aria-live="polite" ${showBubble ? '' : 'aria-hidden="true"'}>
        ${cfg.general.allowManualDismiss ? `
          <button type="button" class="dnv-sa-close" data-sa-dismiss aria-label="بستن پیام">${ICONS.close}</button>
        ` : ''}
        <a href="${hrefAttr}" class="dnv-sa-bubble-link" data-sa-open>
          ${title ? `<strong class="dnv-sa-bubble-title">${escapeHTML(title)}</strong>` : ''}
          <span class="dnv-sa-bubble-text">${escapeHTML(message)}</span>
        </a>
      </div>
      <a href="${hrefAttr}" class="dnv-sa-fab" data-sa-open aria-label="${escapeHTML(cfg.content.iconAriaLabel)}">
        ${iconSvg}
      </a>
    </div>`;
}

async function safeSupportApi(url, options = {}) {
  try {
    const res = await fetch(url, {
      credentials: 'same-origin',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {})
      },
      ...options
    });

    const contentType = res.headers.get('content-type') || '';
    const isJson = contentType.includes('application/json');

    if (!isJson) {
      if (res.status === 404 || res.status === 405 || res.status === 501 || res.ok) {
        return {
          ok: false,
          backendUnavailable: true,
          status: res.status,
          data: null,
          message: 'سرویس سرور تنظیمات دستیار پشتیبانی هنوز متصل نشده است.'
        };
      }
      return {
        ok: false,
        backendUnavailable: false,
        status: res.status,
        data: null,
        message: 'پاسخ معتبری از سرور دریافت نشد.'
      };
    }

    const data = await res.json().catch(() => null);
    if (!res.ok) {
      return {
        ok: false,
        backendUnavailable: false,
        status: res.status,
        data,
        message: data?.message || data?.error || (
          res.status === 401
            ? 'برای مدیریت دستیار پشتیبانی باید با حساب مدیر وارد شوید.'
            : res.status === 403
              ? 'دسترسی مجاز برای تغییر تنظیمات پشتیبانی ندارید.'
              : 'درخواست با خطا مواجه شد.'
        )
      };
    }

    return { ok: true, backendUnavailable: false, status: res.status, data };
  } catch {
    return {
      ok: false,
      backendUnavailable: true,
      status: 0,
      data: null,
      message: 'ارتباط با سرور برقرار نشد.'
    };
  }
}

export async function fetchPublicSupportConfig() {
  const res = await safeSupportApi(SUPPORT_ENDPOINTS.publicConfig, { method: 'GET' });
  if (!res.ok) {
    return {
      ok: false,
      backendUnavailable: Boolean(res.backendUnavailable),
      source: 'default_preview',
      config: structuredClone(DEFAULT_SUPPORT_CONFIG)
    };
  }
  return {
    ok: true,
    backendUnavailable: false,
    source: 'api',
    version: res.data?.version || 1,
    publishedAt: res.data?.publishedAt || null,
    config: sanitizeSupportConfig(res.data?.config || res.data)
  };
}

export async function fetchAdminSupportConfig() {
  const res = await safeSupportApi(SUPPORT_ENDPOINTS.adminConfig, { method: 'GET' });
  if (!res.ok) {
    return {
      ...res,
      draftConfig: structuredClone(DEFAULT_SUPPORT_CONFIG),
      publishedConfig: structuredClone(DEFAULT_SUPPORT_CONFIG),
      isPublished: false,
      version: 0,
      publishedAt: null
    };
  }
  return {
    ok: true,
    backendUnavailable: false,
    status: res.status,
    draftConfig: sanitizeSupportConfig(res.data?.draftConfig || res.data?.config || DEFAULT_SUPPORT_CONFIG),
    publishedConfig: sanitizeSupportConfig(res.data?.publishedConfig || res.data?.config || DEFAULT_SUPPORT_CONFIG),
    isPublished: Boolean(res.data?.isPublished),
    version: Number(res.data?.version || 0),
    publishedAt: res.data?.publishedAt || null,
    updatedAt: res.data?.updatedAt || null
  };
}

export async function saveAdminSupportConfig(config, { publish = false } = {}) {
  const clean = sanitizeSupportConfig(config);
  const res = await safeSupportApi(SUPPORT_ENDPOINTS.adminConfig, {
    method: 'PUT',
    body: JSON.stringify({ config: clean, publish: Boolean(publish) })
  });
  if (!res.ok) {
    return {
      ok: false,
      persisted: false,
      backendUnavailable: Boolean(res.backendUnavailable),
      status: res.status,
      message: res.backendUnavailable
        ? 'اندپوینت PUT /api/admin/settings/support-assistant هنوز روی سرور متصل نیست. هیچ تنظیمی به‌صورت جعلی یا در localStorage ذخیره نشد.'
        : res.message
    };
  }
  return {
    ok: true,
    persisted: true,
    status: res.status,
    draftConfig: sanitizeSupportConfig(res.data?.draftConfig || clean),
    publishedConfig: sanitizeSupportConfig(res.data?.publishedConfig || clean),
    isPublished: Boolean(res.data?.isPublished),
    version: Number(res.data?.version || 0),
    publishedAt: res.data?.publishedAt || null,
    message: res.data?.message || (publish ? 'تنظیمات با موفقیت منتشر شد.' : 'پیش‌نویس ذخیره شد.')
  };
}
