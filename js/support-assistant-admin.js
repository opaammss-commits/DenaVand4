/**
 * DENAVAND — Admin Panel: Floating Support Assistant & Support Page Manager
 * «مدیریت دستیار شناور و پشتیبانی»
 *
 * PERSISTENCE RULES:
 *  - Source of truth is strictly the MySQL/MariaDB database via PHP API endpoints:
 *      GET /api/admin/settings/support-assistant
 *      PUT /api/admin/settings/support-assistant
 *  - NEVER stores admin settings in localStorage or simulates successful saves.
 *  - Provides complete live preview (Desktop/Mobile, Home/Product, Dark/Light/Dim).
 */

import { ICONS } from './icons.js';
import { escapeHTML, showToast, toPersianDigits } from './utils.js';
import {
  CUSTOM_METHOD_ICONS,
  DEFAULT_SUPPORT_CONFIG,
  SHADOW_CSS_MAP,
  SUPPORT_ENDPOINTS,
  SUPPORT_ICON_OPTIONS,
  buildSafeContactItems,
  fetchAdminSupportConfig,
  getSupportCssVars,
  renderSupportWidgetInnerHTML,
  sanitizeContactHref,
  sanitizeSupportConfig,
  saveAdminSupportConfig
} from './support-assistant-config.js';

export function renderSupportAssistantAdminSection(el, { openAdminModal, closeAdminModal } = {}) {
  const state = {
    loading: true,
    backendUnavailable: false,
    authError: '',
    errorMessage: '',
    saving: false,
    activeTab: 'general', // 'general' | 'appearance' | 'contacts' | 'preview'
    draft: structuredClone(DEFAULT_SUPPORT_CONFIG),
    baselineJson: JSON.stringify(DEFAULT_SUPPORT_CONFIG),
    isPublished: false,
    version: 0,
    publishedAt: null,
    previewDevice: 'desktop',
    previewPage: 'home',
    previewTheme: 'dark',
    previewBubble: true
  };

  const isDirty = () => JSON.stringify(sanitizeSupportConfig(state.draft)) !== state.baselineJson;

  const makeId = () => `cm-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`;

  function setPath(obj, path, value) {
    const keys = path.split('.');
    let curr = obj;
    for (let i = 0; i < keys.length - 1; i += 1) {
      if (!curr[keys[i]] || typeof curr[keys[i]] !== 'object') curr[keys[i]] = {};
      curr = curr[keys[i]];
    }
    curr[keys[keys.length - 1]] = value;
  }

  function updateStatusStrip() {
    const dirtyBadge = el.querySelector('#saa-dirty-badge');
    const enabledBadge = el.querySelector('#saa-enabled-badge');
    const dirty = isDirty();
    if (dirtyBadge) {
      dirtyBadge.textContent = dirty ? 'تغییرات ذخیره نشده' : 'همگام با آخرین بارگذاری';
      dirtyBadge.classList.toggle('is-dirty', dirty);
    }
    if (enabledBadge) {
      enabledBadge.textContent = state.draft.general.enabled ? 'دستیار فعال' : 'دستیار غیرفعال';
      enabledBadge.className = `pg-chip ${state.draft.general.enabled ? 'pg-chip--success' : 'pg-chip--muted'}`;
    }
  }

  function renderPreviewHTML() {
    const cfg = sanitizeSupportConfig(state.draft);
    const posClass = cfg.appearance.position === 'bottom-right' ? 'is-pos-right' : 'is-pos-left';
    const themeClass = cfg.appearance.useThemeColors ? 'is-theme-colors' : 'is-custom-colors';
    const contacts = buildSafeContactItems(cfg);

    return `
      <div class="saa-preview-toolbar">
        <div class="rp-preview-group">
          <button type="button" class="rp-chip-btn ${state.previewDevice === 'desktop' ? 'active' : ''}" data-saa-pv-dev="desktop">${ICONS.monitor}<span>دسکتاپ</span></button>
          <button type="button" class="rp-chip-btn ${state.previewDevice === 'mobile' ? 'active' : ''}" data-saa-pv-dev="mobile">${ICONS.smartphone}<span>موبایل</span></button>
        </div>
        <div class="rp-preview-group">
          <button type="button" class="rp-chip-btn ${state.previewPage === 'home' ? 'active' : ''}" data-saa-pv-page="home">صفحه اصلی / محصولات</button>
          <button type="button" class="rp-chip-btn ${state.previewPage === 'product' ? 'active' : ''}" data-saa-pv-page="product">صفحه محصول</button>
        </div>
        <div class="rp-preview-group">
          <button type="button" class="rp-chip-btn ${state.previewTheme === 'dark' ? 'active' : ''}" data-saa-pv-theme="dark">تاریک</button>
          <button type="button" class="rp-chip-btn ${state.previewTheme === 'light' ? 'active' : ''}" data-saa-pv-theme="light">روشن</button>
          <button type="button" class="rp-chip-btn ${state.previewTheme === 'dim' ? 'active' : ''}" data-saa-pv-theme="dim">نیمه‌تاریک</button>
        </div>
        <label class="check-label" style="font-size:0.78rem;">
          <input type="checkbox" id="saa-pv-bubble-toggle" ${state.previewBubble ? 'checked' : ''} />
          <span>نمایش حباب اعلان</span>
        </label>
      </div>

      <div class="saa-preview-stage saa-preview-stage--${state.previewDevice}" data-theme="${state.previewTheme}">
        <div class="saa-preview-mock-page">
          <div class="saa-mock-bar"></div>
          <div class="saa-mock-line saa-mock-line--lg"></div>
          <div class="saa-mock-line"></div>
          <div class="saa-mock-grid">
            <div></div><div></div><div></div>
          </div>
          ${!cfg.general.enabled ? `<div class="saa-mock-disabled-tag">دستیار شناور در حال حاضر غیرفعال است</div>` : ''}
        </div>
        <div class="dnv-sa-root dnv-sa-root--preview ${posClass} ${themeClass}" style="${getSupportCssVars(cfg)}">
          ${renderSupportWidgetInnerHTML(cfg, {
            pageType: state.previewPage,
            showBubble: state.previewBubble && cfg.general.enabled,
            preview: true
          })}
        </div>
      </div>

      <div class="panel saa-support-preview" data-theme="${state.previewTheme}" style="margin-top:1rem;">
        <h4 style="margin:0 0 0.35rem;font-size:0.95rem;">پیش‌نمایش کارت‌های صفحه پشتیبانی (${escapeHTML(cfg.supportPage.title || 'پشتیبانی')})</h4>
        <p class="text-muted" style="font-size:0.76rem;margin:0 0 0.75rem;">${escapeHTML(cfg.supportPage.subtitle || '')}</p>
        ${contacts.length ? `
          <div class="saa-contact-pv-grid">
            ${contacts.map((c) => `
              <div class="saa-contact-pv-item">
                <strong>${escapeHTML(c.label)}</strong>
                <span class="mono" dir="ltr">${escapeHTML(c.displayValue)}</span>
              </div>
            `).join('')}
          </div>` : `<span class="text-muted" style="font-size:0.78rem;">هیچ راه ارتباطی فعالی وارد نشده است (در صفحه پشتیبانی نمایش داده نمی‌شود).</span>`}
      </div>`;
  }

  function renderGeneralTab() {
    const g = state.draft.general;
    return `
      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">وضعیت و محل نمایش دستیار</h3>
        <div class="rp-checks-grid">
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.enabled" ${g.enabled ? 'checked' : ''} /><span>فعال‌سازی سراسری دستیار شناور</span></label>
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.showOnDesktop" ${g.showOnDesktop ? 'checked' : ''} /><span>نمایش در دسکتاپ</span></label>
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.showOnMobile" ${g.showOnMobile ? 'checked' : ''} /><span>نمایش در موبایل</span></label>
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.allowManualDismiss" ${g.allowManualDismiss ? 'checked' : ''} /><span>امکان بستن دستی حباب اعلان</span></label>
        </div>

        <h4 class="rp-sub-title">نمایش به تفکیک صفحه</h4>
        <div class="rp-checks-grid">
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.pages.home" ${g.pages.home ? 'checked' : ''} /><span>صفحه اصلی</span></label>
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.pages.shop" ${g.pages.shop ? 'checked' : ''} /><span>صفحه همه محصولات</span></label>
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.pages.category" ${g.pages.category ? 'checked' : ''} /><span>صفحه دسته‌بندی‌ها</span></label>
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.pages.product" ${g.pages.product ? 'checked' : ''} /><span>صفحه جزئیات محصول</span></label>
          <label class="rp-switch-row"><input type="checkbox" data-saa-bool="general.pages.other" ${g.pages.other ? 'checked' : ''} /><span>سایر صفحات عمومی</span></label>
        </div>
        <small class="rp-field-hint">برای جلوگیری از ایجاد مزاحمت هنگام خرید، دستیار به‌صورت خودکار در صفحه تسویه‌حساب، پنل مدیریت و صفحه پشتیبانی نمایش داده نمی‌شود.</small>
      </div>

      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">زمان‌بندی، تکرار و رفتار پس از بستن</h3>
        <div class="form-grid">
          <div class="field">
            <label for="saa-delay">تأخیر تا اولین اعلان (ثانیه)</label>
            <input id="saa-delay" type="number" min="1" max="300" class="input mono" data-saa-num="general.initialDelaySeconds" value="${g.initialDelaySeconds}" />
          </div>
          <div class="field">
            <label for="saa-dur">مدت نمایش اعلان (ثانیه)</label>
            <input id="saa-dur" type="number" min="2" max="60" class="input mono" data-saa-num="general.displayDurationSeconds" value="${g.displayDurationSeconds}" />
          </div>
          <div class="field">
            <label for="saa-repeat">فاصله بین اعلان‌های تکراری (ثانیه)</label>
            <input id="saa-repeat" type="number" min="15" max="1800" class="input mono" data-saa-num="general.repeatIntervalSeconds" value="${g.repeatIntervalSeconds}" />
          </div>
          <div class="field">
            <label for="saa-max">حداکثر دفعات نمایش در هر نشست</label>
            <input id="saa-max" type="number" min="1" max="20" class="input mono" data-saa-num="general.maxShowsPerSession" value="${g.maxShowsPerSession}" />
          </div>
          <div class="field span-2">
            <label for="saa-after">رفتار پس از بستن دستی اعلان</label>
            <select id="saa-after" class="select" data-saa-val="general.afterDismiss">
              <option value="icon_only" ${g.afterDismiss === 'icon_only' ? 'selected' : ''}>فقط آیکون دایره‌ای پشتیبانی باقی بماند</option>
              <option value="hide_bubble_until_next_page" ${g.afterDismiss === 'hide_bubble_until_next_page' ? 'selected' : ''}>حباب در این صفحه پنهان شود (آیکون بماند)</option>
              <option value="hide_until_next_visit" ${g.afterDismiss === 'hide_until_next_visit' ? 'selected' : ''}>کل دستیار تا بازدید بعدی مخفی شود</option>
            </select>
          </div>
        </div>
      </div>`;
  }

  function renderAppearanceTab() {
    const c = state.draft.content;
    const a = state.draft.appearance;
    return `
      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">محتوای اعلان‌ها</h3>
        <div class="form-grid">
          <div class="field">
            <label for="saa-home-title">عنوان اعلان صفحه اصلی و محصولات</label>
            <input id="saa-home-title" type="text" maxlength="90" class="input" data-saa-val="content.homeTitle" value="${escapeHTML(c.homeTitle)}" />
          </div>
          <div class="field">
            <label for="saa-icon-key">آیکون شناور</label>
            <select id="saa-icon-key" class="select" data-saa-val="content.iconKey">
              ${SUPPORT_ICON_OPTIONS.map((i) => `<option value="${i.key}" ${c.iconKey === i.key ? 'selected' : ''}>${escapeHTML(i.label)}</option>`).join('')}
            </select>
          </div>
          <div class="field span-2">
            <label for="saa-home-msg">متن اعلان صفحه اصلی و همه محصولات</label>
            <textarea id="saa-home-msg" maxlength="220" class="textarea" data-saa-val="content.homeMessage">${escapeHTML(c.homeMessage)}</textarea>
          </div>
          <div class="field">
            <label for="saa-prod-title">عنوان اعلان صفحه محصول</label>
            <input id="saa-prod-title" type="text" maxlength="90" class="input" data-saa-val="content.productTitle" value="${escapeHTML(c.productTitle)}" />
          </div>
          <div class="field">
            <label for="saa-aria">برچسب دسترسی‌پذیری آیکون</label>
            <input id="saa-aria" type="text" maxlength="120" class="input" data-saa-val="content.iconAriaLabel" value="${escapeHTML(c.iconAriaLabel)}" />
          </div>
          <div class="field span-2">
            <label for="saa-prod-msg">متن اعلان صفحه جزئیات محصول</label>
            <textarea id="saa-prod-msg" maxlength="220" class="textarea" data-saa-val="content.productMessage">${escapeHTML(c.productMessage)}</textarea>
          </div>
        </div>
      </div>

      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">ظاهر، رنگ، ابعاد و موقعیت</h3>
        <label class="rp-switch-row" style="margin-bottom:0.4rem;">
          <input type="checkbox" data-saa-bool="appearance.useThemeColors" ${a.useThemeColors ? 'checked' : ''} />
          <span>هماهنگی خودکار رنگ‌ها با سه تم دِناوند (تاریک، روشن، نیمه‌تاریک)</span>
        </label>

        <div class="form-grid">
          <div class="field">
            <label for="saa-pos">موقعیت در صفحه</label>
            <select id="saa-pos" class="select" data-saa-val="appearance.position">
              <option value="bottom-left" ${a.position === 'bottom-left' ? 'selected' : ''}>پایین چپ</option>
              <option value="bottom-right" ${a.position === 'bottom-right' ? 'selected' : ''}>پایین راست</option>
            </select>
          </div>
          <div class="field">
            <label for="saa-shadow">سایه</label>
            <select id="saa-shadow" class="select" data-saa-val="appearance.shadowLevel">
              ${Object.keys(SHADOW_CSS_MAP).map((k) => `<option value="${k}" ${a.shadowLevel === k ? 'selected' : ''}>${k === 'none' ? 'بدون سایه' : k === 'soft' ? 'ملایم' : k === 'medium' ? 'متوسط' : 'عمیق'}</option>`).join('')}
            </select>
          </div>
          <div class="field"><label>فاصله افقی (px)</label><input type="number" min="8" max="80" class="input mono" data-saa-num="appearance.offsetX" value="${a.offsetX}" /></div>
          <div class="field"><label>فاصله عمودی (px)</label><input type="number" min="8" max="120" class="input mono" data-saa-num="appearance.offsetY" value="${a.offsetY}" /></div>
          <div class="field"><label>اندازه آیکون دایره‌ای (px)</label><input type="number" min="42" max="78" class="input mono" data-saa-num="appearance.iconSize" value="${a.iconSize}" /></div>
          <div class="field"><label>اندازه فونت متن (px)</label><input type="number" min="11" max="18" class="input mono" data-saa-num="appearance.fontSize" value="${a.fontSize}" /></div>
          <div class="field"><label>گردی گوشه حباب (px)</label><input type="number" min="0" max="28" class="input mono" data-saa-num="appearance.borderRadius" value="${a.borderRadius}" /></div>
          <div class="field"><label>ضخامت حاشیه (px)</label><input type="number" min="0" max="4" class="input mono" data-saa-num="appearance.borderWidth" value="${a.borderWidth}" /></div>
          <div class="field"><label>حداکثر عرض حباب (px)</label><input type="number" min="200" max="420" class="input mono" data-saa-num="appearance.maxWidth" value="${a.maxWidth}" /></div>
          <div class="field"><label>فاصله داخلی حباب (px)</label><input type="number" min="8" max="28" class="input mono" data-saa-num="appearance.padding" value="${a.padding}" /></div>
        </div>

        <div class="${a.useThemeColors ? 'rp-disabled-block' : ''}">
          <h4 class="rp-sub-title" style="margin-bottom:0.65rem;">رنگ‌های سفارشی (در صورت غیرفعال کردن هماهنگی خودکار با تم)</h4>
          <div class="cbtn-color-grid">
            ${[
              ['appearance.iconBg', 'پس‌زمینه آیکون', a.iconBg],
              ['appearance.iconColor', 'رنگ آیکون', a.iconColor],
              ['appearance.bubbleBg', 'پس‌زمینه حباب', a.bubbleBg],
              ['appearance.bubbleTitleColor', 'رنگ عنوان حباب', a.bubbleTitleColor],
              ['appearance.bubbleTextColor', 'رنگ متن حباب', a.bubbleTextColor],
              ['appearance.bubbleBorderColor', 'رنگ حاشیه حباب', a.bubbleBorderColor]
            ].map(([path, label, val]) => `
              <div class="field">
                <label>${label}</label>
                <div class="cbtn-color-row">
                  <input type="color" data-saa-val="${path}" value="${escapeHTML(val)}" />
                  <input type="text" class="input mono" dir="ltr" data-saa-val="${path}" value="${escapeHTML(val)}" />
                </div>
              </div>
            `).join('')}
          </div>
        </div>
      </div>`;
  }

  function renderContactsTab() {
    const sp = state.draft.supportPage;
    return `
      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">محتوای صفحه اختصاصی پشتیبانی</h3>
        <div class="form-grid">
          <div class="field">
            <label>عنوان صفحه</label>
            <input type="text" maxlength="120" class="input" data-saa-val="supportPage.title" value="${escapeHTML(sp.title)}" />
          </div>
          <div class="field">
            <label>ساعات پاسخگویی (اختیاری)</label>
            <input type="text" maxlength="160" class="input" data-saa-val="supportPage.workingHours" value="${escapeHTML(sp.workingHours)}" placeholder="مثلاً: شنبه تا چهارشنبه ۹ تا ۱۸" />
          </div>
          <div class="field span-2">
            <label>زیرعنوان</label>
            <input type="text" maxlength="280" class="input" data-saa-val="supportPage.subtitle" value="${escapeHTML(sp.subtitle)}" />
          </div>
          <div class="field span-2">
            <label>متن معرفی</label>
            <textarea maxlength="500" class="textarea" data-saa-val="supportPage.intro">${escapeHTML(sp.intro)}</textarea>
          </div>
        </div>
      </div>

      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">شماره تماس و تلگرام پشتیبانی</h3>
        <p class="text-muted" style="font-size:0.76rem;margin:0;">در صورت خالی بودن یک فیلد، آن روش ارتباطی در صفحه پشتیبانی نمایش داده نمی‌شود.</p>

        <div class="saa-contact-edit-box">
          <div class="ha-card-head">
            <strong>تلفن پشتیبانی</strong>
            <label class="check-label"><input type="checkbox" data-saa-bool="supportPage.phone.enabled" ${sp.phone.enabled ? 'checked' : ''} /><span>نمایش</span></label>
          </div>
          <div class="form-grid">
            <div class="field"><label>عنوان</label><input type="text" class="input" data-saa-val="supportPage.phone.label" value="${escapeHTML(sp.phone.label)}" /></div>
            <div class="field"><label>شماره تلفن</label><input type="text" class="input mono" dir="ltr" data-saa-val="supportPage.phone.value" value="${escapeHTML(sp.phone.value)}" placeholder="مثلاً: 021... یا 09..." /></div>
            <div class="field span-2"><label>توضیح کوتاه (اختیاری)</label><input type="text" class="input" data-saa-val="supportPage.phone.description" value="${escapeHTML(sp.phone.description)}" /></div>
          </div>
        </div>

        <div class="saa-contact-edit-box">
          <div class="ha-card-head">
            <strong>تلگرام پشتیبانی</strong>
            <label class="check-label"><input type="checkbox" data-saa-bool="supportPage.telegram.enabled" ${sp.telegram.enabled ? 'checked' : ''} /><span>نمایش</span></label>
          </div>
          <div class="form-grid">
            <div class="field"><label>عنوان</label><input type="text" class="input" data-saa-val="supportPage.telegram.label" value="${escapeHTML(sp.telegram.label)}" /></div>
            <div class="field"><label>آیدی تلگرام</label><input type="text" class="input mono" dir="ltr" data-saa-val="supportPage.telegram.id" value="${escapeHTML(sp.telegram.id)}" placeholder="@..." /></div>
            <div class="field span-2"><label>لینک مستقیم تلگرام (اختیاری — فقط https://)</label><input type="text" class="input mono" dir="ltr" data-saa-val="supportPage.telegram.url" value="${escapeHTML(sp.telegram.url)}" placeholder="https://t.me/..." /></div>
            <div class="field span-2"><label>توضیح کوتاه (اختیاری)</label><input type="text" class="input" data-saa-val="supportPage.telegram.description" value="${escapeHTML(sp.telegram.description)}" /></div>
          </div>
        </div>
      </div>

      <div class="panel saa-card-stack">
        <div class="ha-card-head" style="border:0;padding:0;">
          <h3 class="rp-card-title" style="border:0;padding:0;margin:0;">سایر راه‌های ارتباطی دلخواه</h3>
          <button type="button" class="btn btn-primary btn-sm" id="saa-add-method">${ICONS.plus}<span>افزودن روش جدید</span></button>
        </div>

        ${sp.customMethods.length === 0 ? `
          <p class="text-muted" style="font-size:0.8rem;margin:0;">می‌توانید واتساپ، ایتا، بله، اینستاگرام، ایمیل یا هر لینک پشتیبانی دیگری را اینجا اضافه کنید.</p>
        ` : sp.customMethods.map((m, idx) => `
          <div class="saa-contact-edit-box">
            <div class="ha-card-head">
              <label class="check-label"><input type="checkbox" data-saa-cm-bool="enabled" data-saa-idx="${idx}" ${m.enabled ? 'checked' : ''} /><strong>${escapeHTML(m.label || `روش ${toPersianDigits(idx + 1)}`)}</strong></label>
              <div class="ha-card-tools">
                <button type="button" class="btn btn-secondary btn-sm" data-saa-cm-up="${idx}" ${idx === 0 ? 'disabled' : ''}>بالا</button>
                <button type="button" class="btn btn-secondary btn-sm" data-saa-cm-down="${idx}" ${idx === sp.customMethods.length - 1 ? 'disabled' : ''}>پایین</button>
                <button type="button" class="btn btn-outline btn-sm ha-del-btn" data-saa-cm-del="${idx}">${ICONS.trash}<span>حذف</span></button>
              </div>
            </div>
            <div class="form-grid">
              <div class="field"><label>عنوان</label><input type="text" class="input" data-saa-cm-val="label" data-saa-idx="${idx}" value="${escapeHTML(m.label)}" placeholder="مثلاً: ایتا / اینستاگرام / ایمیل" /></div>
              <div class="field"><label>آیکون</label>
                <select class="select" data-saa-cm-val="icon" data-saa-idx="${idx}">
                  ${CUSTOM_METHOD_ICONS.map((ic) => `<option value="${ic.key}" ${m.icon === ic.key ? 'selected' : ''}>${escapeHTML(ic.label)}</option>`).join('')}
                </select>
              </div>
              <div class="field"><label>شناسه یا مقدار نمایشی</label><input type="text" class="input mono" dir="ltr" data-saa-cm-val="value" data-saa-idx="${idx}" value="${escapeHTML(m.value)}" /></div>
              <div class="field"><label>لینک قابل کلیک (اختیاری)</label><input type="text" class="input mono" dir="ltr" data-saa-cm-val="url" data-saa-idx="${idx}" value="${escapeHTML(m.url)}" placeholder="https://... یا mailto:... یا tel:..." /></div>
              <div class="field span-2"><label>توضیح کوتاه (اختیاری)</label><input type="text" class="input" data-saa-cm-val="description" data-saa-idx="${idx}" value="${escapeHTML(m.description)}" /></div>
            </div>
            <label class="check-label" style="font-size:0.78rem;"><input type="checkbox" data-saa-cm-bool="allowCopy" data-saa-idx="${idx}" ${m.allowCopy ? 'checked' : ''} /><span>نمایش دکمه کپی</span></label>
          </div>
        `).join('')}
      </div>`;
  }

  function render() {
    el.innerHTML = `
      <div class="saa-shell">
        <div class="pg-toolbar">
          <div>
            <h2 style="font-size:1.15rem;margin:0 0 0.25rem;">مدیریت دستیار شناور و پشتیبانی</h2>
            <p class="text-muted pg-subtext">تمامی تنظیمات و راه‌های ارتباطی در پایگاه‌داده سرور ذخیره می‌شوند تا بدون نیاز به استقرار مجدد در سایت و صفحه پشتیبانی اعمال شوند.</p>
          </div>
          <div class="saa-status-row">
            <span id="saa-enabled-badge" class="pg-chip ${state.draft.general.enabled ? 'pg-chip--success' : 'pg-chip--muted'}">${state.draft.general.enabled ? 'دستیار فعال' : 'دستیار غیرفعال'}</span>
            <span id="saa-dirty-badge" class="rp-dirty-badge ${isDirty() ? 'is-dirty' : ''}">${isDirty() ? 'تغییرات ذخیره نشده' : 'همگام با آخرین بارگذاری'}</span>
          </div>
        </div>

        ${state.backendUnavailable ? `
          <div class="notice-bar notice-bar--warn pg-banner" role="alert">
            <strong>سرویس سرور دستیار پشتیبانی متصل نیست (${escapeHTML(SUPPORT_ENDPOINTS.adminConfig)}).</strong>
            <span>در این پیش‌نمایش استاتیک، تنظیمات در localStorage ذخیره نمی‌شوند و هیچ ذخیره جعلی انجام نمی‌گیرد. فایل‌های PHP و SQL آماده در <code class="mono" dir="ltr">/backend/</code> قرار داده شده‌اند.</span>
          </div>` : ''}
        ${state.authError ? `<div class="notice-bar notice-bar--error" role="alert">${escapeHTML(state.authError)}</div>` : ''}
        ${state.errorMessage ? `<div class="notice-bar notice-bar--error" role="alert">${escapeHTML(state.errorMessage)}</div>` : ''}

        <div class="dm-tabs">
          <button type="button" class="dm-tab ${state.activeTab === 'general' ? 'active' : ''}" data-saa-tab="general">${ICONS.settings}<span>تنظیمات عمومی</span></button>
          <button type="button" class="dm-tab ${state.activeTab === 'appearance' ? 'active' : ''}" data-saa-tab="appearance">${ICONS.palette}<span>محتوا و ظاهر</span></button>
          <button type="button" class="dm-tab ${state.activeTab === 'contacts' ? 'active' : ''}" data-saa-tab="contacts">${ICONS.phone}<span>اطلاعات صفحه پشتیبانی</span></button>
          <button type="button" class="dm-tab ${state.activeTab === 'preview' ? 'active' : ''}" data-saa-tab="preview">${ICONS.eye}<span>پیش‌نمایش زنده</span></button>
        </div>

        <div class="saa-actions-bar">
          <button type="button" class="btn btn-secondary btn-sm" id="saa-save-draft" ${state.saving || state.loading ? 'disabled' : ''}>ذخیره پیش‌نویس</button>
          <button type="button" class="btn btn-primary btn-sm" id="saa-publish" ${state.saving || state.loading ? 'disabled' : ''}>${state.saving ? 'در حال ارسال...' : 'ذخیره و انتشار'}</button>
          <button type="button" class="btn btn-outline btn-sm" id="saa-preview-modal-btn">${ICONS.eye}<span>پیش‌نمایش پیش از انتشار</span></button>
          <button type="button" class="btn btn-outline btn-sm" id="saa-reset-btn">بازگردانی پیش‌فرض</button>
          <a href="/pages/support.html" class="btn btn-ghost btn-sm" style="margin-inline-start:auto;">مشاهده صفحه پشتیبانی</a>
        </div>

        ${state.loading ? `
          <div class="panel" style="text-align:center;padding:2rem;">
            <p class="text-muted" style="margin:0;">در حال دریافت تنظیمات از سرور...</p>
          </div>
        ` : state.activeTab === 'general' ? renderGeneralTab()
          : state.activeTab === 'appearance' ? renderAppearanceTab()
            : state.activeTab === 'contacts' ? renderContactsTab()
              : `<div class="panel">${renderPreviewHTML()}</div>`}
      </div>`;

    bindEvents();
  }

  function bindPreviewControls(container) {
    container.querySelectorAll('[data-saa-pv-dev]').forEach((b) =>
      b.addEventListener('click', () => {
        state.previewDevice = b.dataset.saaPvDev;
        render();
      })
    );
    container.querySelectorAll('[data-saa-pv-page]').forEach((b) =>
      b.addEventListener('click', () => {
        state.previewPage = b.dataset.saaPvPage;
        render();
      })
    );
    container.querySelectorAll('[data-saa-pv-theme]').forEach((b) =>
      b.addEventListener('click', () => {
        state.previewTheme = b.dataset.saaPvTheme;
        render();
      })
    );
    container.querySelector('#saa-pv-bubble-toggle')?.addEventListener('change', (e) => {
      state.previewBubble = e.target.checked;
      render();
    });
    container.querySelectorAll('.dnv-sa-root--preview a, .dnv-sa-root--preview button').forEach((node) => {
      node.addEventListener('click', (e) => e.preventDefault());
    });
  }

  function bindEvents() {
    el.querySelectorAll('[data-saa-tab]').forEach((btn) =>
      btn.addEventListener('click', () => {
        state.activeTab = btn.dataset.saaTab;
        render();
      })
    );

    el.querySelectorAll('[data-saa-bool]').forEach((ctrl) =>
      ctrl.addEventListener('change', () => {
        setPath(state.draft, ctrl.dataset.saaBool, ctrl.checked);
        updateStatusStrip();
        if (ctrl.dataset.saaBool === 'appearance.useThemeColors') render();
      })
    );

    el.querySelectorAll('[data-saa-num]').forEach((ctrl) =>
      ctrl.addEventListener('input', () => {
        setPath(state.draft, ctrl.dataset.saaNum, Number(ctrl.value));
        updateStatusStrip();
      })
    );

    el.querySelectorAll('[data-saa-val]').forEach((ctrl) => {
      const evt = ctrl.tagName === 'SELECT' || ctrl.type === 'color' ? 'change' : 'input';
      ctrl.addEventListener(evt, () => {
        setPath(state.draft, ctrl.dataset.saaVal, ctrl.value);
        updateStatusStrip();
        if (ctrl.type === 'color') {
          el.querySelectorAll(`input[type="text"][data-saa-val="${ctrl.dataset.saaVal}"]`).forEach((t) => { t.value = ctrl.value; });
        }
      });
    });

    el.querySelector('#saa-add-method')?.addEventListener('click', () => {
      state.draft.supportPage.customMethods.push({
        id: makeId(),
        enabled: true,
        label: '',
        value: '',
        url: '',
        description: '',
        icon: 'messageCircle',
        allowCopy: true
      });
      render();
    });

    el.querySelectorAll('[data-saa-cm-bool]').forEach((ctrl) =>
      ctrl.addEventListener('change', () => {
        const i = Number(ctrl.dataset.saaIdx);
        if (state.draft.supportPage.customMethods[i]) {
          state.draft.supportPage.customMethods[i][ctrl.dataset.saaCmBool] = ctrl.checked;
          updateStatusStrip();
        }
      })
    );

    el.querySelectorAll('[data-saa-cm-val]').forEach((ctrl) => {
      const evt = ctrl.tagName === 'SELECT' ? 'change' : 'input';
      ctrl.addEventListener(evt, () => {
        const i = Number(ctrl.dataset.saaIdx);
        if (state.draft.supportPage.customMethods[i]) {
          state.draft.supportPage.customMethods[i][ctrl.dataset.saaCmVal] = ctrl.value;
          updateStatusStrip();
        }
      });
    });

    el.querySelectorAll('[data-saa-cm-up]').forEach((b) =>
      b.addEventListener('click', () => {
        const i = Number(b.dataset.saaCmUp);
        const list = state.draft.supportPage.customMethods;
        if (i <= 0) return;
        [list[i - 1], list[i]] = [list[i], list[i - 1]];
        render();
      })
    );

    el.querySelectorAll('[data-saa-cm-down]').forEach((b) =>
      b.addEventListener('click', () => {
        const i = Number(b.dataset.saaCmDown);
        const list = state.draft.supportPage.customMethods;
        if (i >= list.length - 1) return;
        [list[i], list[i + 1]] = [list[i + 1], list[i]];
        render();
      })
    );

    el.querySelectorAll('[data-saa-cm-del]').forEach((b) =>
      b.addEventListener('click', () => {
        state.draft.supportPage.customMethods.splice(Number(b.dataset.saaCmDel), 1);
        render();
      })
    );

    el.querySelector('#saa-reset-btn')?.addEventListener('click', () => {
      state.draft = structuredClone(DEFAULT_SUPPORT_CONFIG);
      showToast('تنظیمات پیش‌فرض بارگذاری شد. برای اعمال نهایی روی «ذخیره و انتشار» بزنید.', 'info');
      render();
    });

    el.querySelector('#saa-preview-modal-btn')?.addEventListener('click', () => {
      if (typeof openAdminModal !== 'function') {
        state.activeTab = 'preview';
        render();
        return;
      }
      openAdminModal(`
        <h3 style="margin:0 0 0.85rem;font-size:1.05rem;">پیش‌نمایش پیش از انتشار</h3>
        ${renderPreviewHTML()}
        <div style="display:flex;justify-content:flex-end;margin-top:1rem;">
          <button type="button" class="btn btn-secondary btn-sm" id="saa-pv-close">بستن</button>
        </div>`);
      const modalBody = document.getElementById('admin-modal-body');
      if (modalBody) {
        modalBody.querySelectorAll('[data-saa-pv-dev],[data-saa-pv-page],[data-saa-pv-theme],#saa-pv-bubble-toggle').forEach((n) => n.setAttribute('disabled', 'disabled'));
        modalBody.querySelectorAll('.dnv-sa-root--preview a, .dnv-sa-root--preview button').forEach((node) =>
          node.addEventListener('click', (e) => e.preventDefault())
        );
      }
      document.getElementById('saa-pv-close')?.addEventListener('click', () => closeAdminModal?.());
    });

    const handleSave = async (publish) => {
      const tgUrl = String(state.draft.supportPage.telegram.url || '').trim();
      if (tgUrl && !sanitizeContactHref(tgUrl, { allowTel: false, allowMailto: false })) {
        showToast('لینک تلگرام نامعتبر است. فقط آدرس‌های https:// یا http:// مجاز هستند.', 'error');
        return;
      }
      const badCustom = state.draft.supportPage.customMethods.find(
        (m) => String(m.url || '').trim() && !sanitizeContactHref(m.url, { allowTel: true, allowMailto: true })
      );
      if (badCustom) {
        showToast(`لینک روش ارتباطی «${badCustom.label || 'دلخواه'}» نامعتبر است.`, 'error');
        return;
      }

      state.saving = true;
      render();
      const res = await saveAdminSupportConfig(state.draft, { publish });
      state.saving = false;

      if (!res.ok) {
        state.backendUnavailable = Boolean(res.backendUnavailable);
        showToast(res.message, 'error');
        render();
        return;
      }

      state.draft = structuredClone(res.draftConfig);
      state.baselineJson = JSON.stringify(res.draftConfig);
      state.isPublished = res.isPublished;
      state.version = res.version;
      state.publishedAt = res.publishedAt;
      showToast(res.message, 'success');
      render();
    };

    el.querySelector('#saa-save-draft')?.addEventListener('click', () => handleSave(false));
    el.querySelector('#saa-publish')?.addEventListener('click', () => handleSave(true));

    if (state.activeTab === 'preview') {
      bindPreviewControls(el);
    }
  }

  async function loadConfig() {
    state.loading = true;
    state.authError = '';
    state.errorMessage = '';
    render();

    const res = await fetchAdminSupportConfig();
    state.loading = false;
    state.backendUnavailable = Boolean(res.backendUnavailable);
    state.draft = structuredClone(res.draftConfig);
    state.baselineJson = JSON.stringify(res.draftConfig);
    state.isPublished = res.isPublished;
    state.version = res.version;
    state.publishedAt = res.publishedAt;

    if (!res.ok && !res.backendUnavailable) {
      if (res.status === 401 || res.status === 403) state.authError = res.message;
      else state.errorMessage = res.message;
    }
    render();
  }

  loadConfig();
}
