/**
 * DENAVAND — Complete Homepage Management Studio («مدیریت صفحه اصلی»)
 *
 * Extends the existing `homepage` admin section in place without duplication.
 * Supports:
 *  - Drag-and-drop + button reordering of homepage sections
 *  - Enable/disable existing sections (`masonry`, `trust`)
 *  - Add, edit, and remove optional supported sections (`promo-banner`, `featured-categories`, `featured-products`, `slider`)
 *  - Hero title, subtitle, optional desktop/mobile background image, and promo bar
 *  - Per-section optional visual overrides (blank = inherit default theme)
 *  - Live preview (Desktop/Mobile & Dark/Light/Dim themes) before publishing
 *  - Draft save, publish, unsaved changes indicator, and restore defaults
 *
 * Persistence:
 *  Published and draft configurations are stored in MySQL through the authenticated PHP API.
 *  Local draft preview is retained only in development mode.
 */

import { Store } from './storage.js';
import { DEFAULT_HOMEPAGE_CONFIG } from '../data/admin-demo.js';
import { ICONS } from './icons.js';
import { escapeHTML, sanitizeSafeHref, sanitizeSafeImgSrc, showToast, toPersianDigits } from './utils.js';

const OPTIONAL_SECTION_TYPES = [
  {
    type: 'promo-banner',
    label: 'بنر تبلیغاتی / کمپین',
    create: (id) => ({
      id,
      type: 'promo-banner',
      title: 'بنر تبلیغاتی جدید',
      visible: true,
      subtitle: '',
      ctaText: 'مشاهده پیشنهادها',
      ctaHref: '/pages/shop.html',
      imageDesktop: '',
      imageMobile: '',
      bgColor: '',
      textColor: '',
      paddingY: ''
    })
  },
  {
    type: 'featured-categories',
    label: 'دسته‌بندی‌های ویژه',
    create: (id) => ({
      id,
      type: 'featured-categories',
      title: 'دسته‌بندی‌های ویژه',
      visible: true,
      subtitle: '',
      categorySlugs: [],
      bgColor: '',
      textColor: '',
      paddingY: ''
    })
  },
  {
    type: 'featured-products',
    label: 'محصولات منتخب',
    create: (id) => ({
      id,
      type: 'featured-products',
      title: 'آثار برگزیده',
      visible: true,
      subtitle: '',
      productIds: [],
      limit: 4,
      bgColor: '',
      textColor: '',
      paddingY: ''
    })
  },
  {
    type: 'slider',
    label: 'اسلایدر / گالری معرفی',
    create: (id) => ({
      id,
      type: 'slider',
      title: 'گالری آثار منتخب',
      visible: true,
      slides: [
        {
          id: `${id}-s1`,
          title: 'اسلاید اول',
          subtitle: '',
          ctaText: 'مشاهده فروشگاه',
          ctaHref: '/pages/shop.html',
          imageDesktop: '',
          imageMobile: ''
        }
      ],
      bgColor: '',
      textColor: '',
      paddingY: ''
    })
  }
];

const DRAFT_KEY = 'denavand_homepage_draft_preview';

function readDraftPreview() {
  try {
    const raw = localStorage.getItem(DRAFT_KEY);
    return raw ? JSON.parse(raw) : null;
  } catch {
    return null;
  }
}

function writeDraftPreview(cfg) {
  try {
    localStorage.setItem(DRAFT_KEY, JSON.stringify(cfg));
  } catch {
    // ignore storage errors
  }
}

function clearDraftPreview() {
  try {
    localStorage.removeItem(DRAFT_KEY);
  } catch {
    // ignore storage errors
  }
}

export function renderHomepageAdminStudio(el, { openHeroActions } = {}) {
  const published = Store.getHomepageConfig();
  const savedDraft = import.meta.env?.DEV ? readDraftPreview() : null;
  const state = {
    draft: structuredClone(savedDraft || published),
    baselineJson: JSON.stringify(published),
    hasDraft: Boolean(savedDraft),
    tab: 'sections', // 'hero' | 'sections' | 'preview'
    expandedId: null,
    dragIndex: null,
    previewDevice: 'desktop',
    previewTheme: 'dark'
  };

  if (!state.draft.hero) state.draft.hero = structuredClone(DEFAULT_HOMEPAGE_CONFIG.hero);
  if (!state.draft.promoBanner) state.draft.promoBanner = structuredClone(DEFAULT_HOMEPAGE_CONFIG.promoBanner);
  if (!Array.isArray(state.draft.sections)) state.draft.sections = structuredClone(DEFAULT_HOMEPAGE_CONFIG.sections);

  const products = Store.getProducts();
  const categories = Store.getCategories();

  const isDirty = () => JSON.stringify(state.draft) !== state.baselineJson;
  const makeId = (prefix) => `${prefix}-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 5)}`;

  function getSectionKind(sec) {
    if (sec.id === 'masonry' || sec.type === 'masonry') return 'masonry';
    if (sec.id === 'trust' || sec.type === 'trust') return 'trust';
    return sec.type || 'custom';
  }

  function getSectionTypeLabel(sec) {
    const kind = getSectionKind(sec);
    if (kind === 'masonry') return 'شبکه محصولات صفحه اصلی';
    if (kind === 'trust') return 'تعهدات و خدمات';
    return OPTIONAL_SECTION_TYPES.find((t) => t.type === kind)?.label || 'بخش دلخواه';
  }

  function updateStatusStrip() {
    const dirtyEl = el.querySelector('#hpa-dirty-badge');
    if (dirtyEl) {
      const dirty = isDirty();
      dirtyEl.textContent = dirty ? 'تغییرات منتشر نشده' : 'همگام با صفحه اصلی فعلی';
      dirtyEl.classList.toggle('is-dirty', dirty);
    }
  }

  function sanitizeBeforeSave(cfg) {
    const out = structuredClone(cfg);
    out.hero.title = String(out.hero.title || '').trim();
    out.hero.subtitle = String(out.hero.subtitle || '').trim();
    out.hero.desktopImage = sanitizeSafeImgSrc(out.hero.desktopImage || '');
    out.hero.mobileImage = sanitizeSafeImgSrc(out.hero.mobileImage || '');
    out.promoBanner = {
      enabled: Boolean(out.promoBanner?.enabled),
      text: String(out.promoBanner?.text || '').trim(),
      href: out.promoBanner?.href ? (sanitizeSafeHref(out.promoBanner.href) || '') : ''
    };
    out.sections = (Array.isArray(out.sections) ? out.sections : []).map((s) => {
      const clean = { ...s };
      clean.title = String(clean.title || '').trim();
      clean.visible = s.visible !== false;
      if ('ctaHref' in clean) clean.ctaHref = sanitizeSafeHref(clean.ctaHref || '') || '';
      if ('imageDesktop' in clean) clean.imageDesktop = sanitizeSafeImgSrc(clean.imageDesktop || '');
      if ('imageMobile' in clean) clean.imageMobile = sanitizeSafeImgSrc(clean.imageMobile || '');
      if (Array.isArray(clean.slides)) {
        clean.slides = clean.slides.map((sl) => ({
          ...sl,
          title: String(sl.title || '').trim(),
          subtitle: String(sl.subtitle || '').trim(),
          ctaText: String(sl.ctaText || '').trim(),
          ctaHref: sanitizeSafeHref(sl.ctaHref || '') || '',
          imageDesktop: sanitizeSafeImgSrc(sl.imageDesktop || ''),
          imageMobile: sanitizeSafeImgSrc(sl.imageMobile || '')
        }));
      }
      return clean;
    });
    return out;
  }

  function renderHeroTab() {
    const h = state.draft.hero;
    const pb = state.draft.promoBanner;
    return `
      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">محتوای بخش Hero (بالای صفحه اصلی)</h3>
        <div class="form-grid">
          <div class="field span-2">
            <label for="hpa-hero-title">تیتر اصلی Hero</label>
            <input id="hpa-hero-title" class="input" value="${escapeHTML(h.title || '')}" />
          </div>
          <div class="field span-2">
            <label for="hpa-hero-sub">توضیح کوتاه Hero</label>
            <textarea id="hpa-hero-sub" class="textarea">${escapeHTML(h.subtitle || '')}</textarea>
          </div>
          <div class="field">
            <label for="hpa-hero-img-d">تصویر پس‌زمینه دسکتاپ (اختیاری — خالی = ظاهر پیش‌فرض)</label>
            <input id="hpa-hero-img-d" class="input mono" dir="ltr" value="${escapeHTML(h.desktopImage || '')}" placeholder="/src/assets/images/..." />
          </div>
          <div class="field">
            <label for="hpa-hero-img-m">تصویر پس‌زمینه موبایل (اختیاری)</label>
            <input id="hpa-hero-img-m" class="input mono" dir="ltr" value="${escapeHTML(h.mobileImage || '')}" placeholder="/src/assets/images/..." />
          </div>
          <div class="span-2" style="display:flex;flex-wrap:wrap;gap:0.6rem;align-items:center;">
            <button type="button" class="btn btn-secondary btn-sm" id="hpa-open-hero-actions">${ICONS.tag}<span>مدیریت دکمه‌های Hero</span></button>
            <span class="text-muted" style="font-size:0.76rem;">افزودن، ویرایش و حذف دکمه‌ها در بخش اختصاصی «دکمه‌های صفحه اصلی» انجام می‌شود.</span>
          </div>
        </div>
      </div>

      <div class="panel saa-card-stack">
        <h3 class="rp-card-title">نوار اطلاع‌رسانی بالای هدر</h3>
        <label class="check-label">
          <input type="checkbox" id="hpa-promo-on" ${pb.enabled ? 'checked' : ''} />
          <span>نمایش نوار اطلاع‌رسانی بالای هدر</span>
        </label>
        <div class="form-grid">
          <div class="field span-2">
            <label for="hpa-promo-txt">متن اطلاع‌رسانی</label>
            <input id="hpa-promo-txt" class="input" value="${escapeHTML(pb.text || '')}" />
          </div>
          <div class="field span-2">
            <label for="hpa-promo-href">لینک کلیک روی نوار (اختیاری)</label>
            <input id="hpa-promo-href" class="input mono" dir="ltr" value="${escapeHTML(pb.href || '')}" placeholder="/pages/shop.html" />
          </div>
        </div>
      </div>`;
  }

  function renderSectionEditorFields(sec, idx) {
    const kind = getSectionKind(sec);
    const visualBlock = `
      <div class="hpa-visual-grid">
        <div class="field">
          <label>رنگ پس‌زمینه سفارشی (اختیاری)</label>
          <input type="text" class="input mono" dir="ltr" data-hpa-sec-field="bgColor" data-hpa-idx="${idx}" value="${escapeHTML(sec.bgColor || '')}" placeholder="خالی = رنگ تم" />
        </div>
        <div class="field">
          <label>رنگ متن سفارشی (اختیاری)</label>
          <input type="text" class="input mono" dir="ltr" data-hpa-sec-field="textColor" data-hpa-idx="${idx}" value="${escapeHTML(sec.textColor || '')}" placeholder="خالی = رنگ تم" />
        </div>
        <div class="field">
          <label>فاصله عمودی px (اختیاری)</label>
          <input type="number" min="0" max="140" class="input mono" data-hpa-sec-field="paddingY" data-hpa-idx="${idx}" value="${escapeHTML(String(sec.paddingY ?? ''))}" placeholder="پیش‌فرض" />
        </div>
      </div>`;

    if (kind === 'masonry') {
      return `
        <div class="form-grid">
          <div class="field">
            <label>عنوان داخلی بخش</label>
            <input type="text" class="input" data-hpa-sec-field="title" data-hpa-idx="${idx}" value="${escapeHTML(sec.title || '')}" />
          </div>
          <div class="field">
            <label>تعداد محصولات نمایشی (پیش‌فرض: ۱۲)</label>
            <input type="number" min="1" max="48" class="input mono" data-hpa-sec-field="limit" data-hpa-idx="${idx}" value="${escapeHTML(String(sec.limit || 12))}" />
          </div>
        </div>
        ${visualBlock}`;
    }

    if (kind === 'trust') {
      return `
        <div class="field">
          <label>عنوان داخلی بخش</label>
          <input type="text" class="input" data-hpa-sec-field="title" data-hpa-idx="${idx}" value="${escapeHTML(sec.title || '')}" />
        </div>
        ${visualBlock}`;
    }

    if (kind === 'promo-banner') {
      return `
        <div class="form-grid">
          <div class="field"><label>عنوان بنر</label><input type="text" class="input" data-hpa-sec-field="title" data-hpa-idx="${idx}" value="${escapeHTML(sec.title || '')}" /></div>
          <div class="field"><label>متن دکمه</label><input type="text" class="input" data-hpa-sec-field="ctaText" data-hpa-idx="${idx}" value="${escapeHTML(sec.ctaText || '')}" /></div>
          <div class="field span-2"><label>توضیح کوتاه</label><textarea class="textarea" data-hpa-sec-field="subtitle" data-hpa-idx="${idx}">${escapeHTML(sec.subtitle || '')}</textarea></div>
          <div class="field"><label>لینک مقصد</label><input type="text" class="input mono" dir="ltr" data-hpa-sec-field="ctaHref" data-hpa-idx="${idx}" value="${escapeHTML(sec.ctaHref || '')}" placeholder="/pages/shop.html" /></div>
          <div class="field"><label>تصویر دسکتاپ</label><input type="text" class="input mono" dir="ltr" data-hpa-sec-field="imageDesktop" data-hpa-idx="${idx}" value="${escapeHTML(sec.imageDesktop || '')}" placeholder="/src/assets/images/..." /></div>
          <div class="field span-2"><label>تصویر موبایل (اختیاری)</label><input type="text" class="input mono" dir="ltr" data-hpa-sec-field="imageMobile" data-hpa-idx="${idx}" value="${escapeHTML(sec.imageMobile || '')}" placeholder="/src/assets/images/..." /></div>
        </div>
        ${visualBlock}`;
    }

    if (kind === 'featured-categories') {
      const selected = Array.isArray(sec.categorySlugs) ? sec.categorySlugs : [];
      return `
        <div class="form-grid">
          <div class="field"><label>عنوان بخش</label><input type="text" class="input" data-hpa-sec-field="title" data-hpa-idx="${idx}" value="${escapeHTML(sec.title || '')}" /></div>
          <div class="field"><label>زیرعنوان (اختیاری)</label><input type="text" class="input" data-hpa-sec-field="subtitle" data-hpa-idx="${idx}" value="${escapeHTML(sec.subtitle || '')}" /></div>
        </div>
        <div class="dm-checklist">
          ${categories.map((c) => `
            <label class="dm-check-item">
              <input type="checkbox" data-hpa-cat="${escapeHTML(c.slug)}" data-hpa-idx="${idx}" ${selected.includes(c.slug) ? 'checked' : ''} />
              <span><strong>${escapeHTML(c.name)}</strong><small class="text-muted">${escapeHTML(c.slug)}</small></span>
            </label>
          `).join('')}
        </div>
        ${visualBlock}`;
    }

    if (kind === 'featured-products') {
      const selected = Array.isArray(sec.productIds) ? sec.productIds : [];
      return `
        <div class="form-grid">
          <div class="field"><label>عنوان بخش</label><input type="text" class="input" data-hpa-sec-field="title" data-hpa-idx="${idx}" value="${escapeHTML(sec.title || '')}" /></div>
          <div class="field"><label>سقف نمایش</label><input type="number" min="1" max="24" class="input mono" data-hpa-sec-field="limit" data-hpa-idx="${idx}" value="${escapeHTML(String(sec.limit || 4))}" /></div>
          <div class="field span-2"><label>زیرعنوان (اختیاری)</label><input type="text" class="input" data-hpa-sec-field="subtitle" data-hpa-idx="${idx}" value="${escapeHTML(sec.subtitle || '')}" /></div>
        </div>
        <div class="dm-checklist">
          ${products.map((p) => `
            <label class="dm-check-item">
              <input type="checkbox" data-hpa-prod="${escapeHTML(p.id)}" data-hpa-idx="${idx}" ${selected.includes(p.id) ? 'checked' : ''} />
              <span><strong>${escapeHTML(p.title)}</strong><small class="text-muted">${escapeHTML(p.category || '')}</small></span>
            </label>
          `).join('')}
        </div>
        ${visualBlock}`;
    }

    if (kind === 'slider') {
      const slides = Array.isArray(sec.slides) ? sec.slides : [];
      return `
        <div class="form-grid">
          <div class="field span-2"><label>عنوان بخش اسلایدر</label><input type="text" class="input" data-hpa-sec-field="title" data-hpa-idx="${idx}" value="${escapeHTML(sec.title || '')}" /></div>
        </div>
        <div class="hpa-slides-list">
          ${slides.map((sl, si) => `
            <div class="saa-contact-edit-box">
              <div class="ha-card-head">
                <strong>اسلاید ${toPersianDigits(si + 1)}</strong>
                <button type="button" class="btn btn-outline btn-sm ha-del-btn" data-hpa-del-slide="${idx}:${si}" ${slides.length <= 1 ? 'disabled' : ''}>حذف</button>
              </div>
              <div class="form-grid">
                <div class="field"><label>عنوان</label><input type="text" class="input" data-hpa-slide-field="title" data-hpa-idx="${idx}" data-hpa-si="${si}" value="${escapeHTML(sl.title || '')}" /></div>
                <div class="field"><label>متن دکمه</label><input type="text" class="input" data-hpa-slide-field="ctaText" data-hpa-idx="${idx}" data-hpa-si="${si}" value="${escapeHTML(sl.ctaText || '')}" /></div>
                <div class="field span-2"><label>توضیح</label><input type="text" class="input" data-hpa-slide-field="subtitle" data-hpa-idx="${idx}" data-hpa-si="${si}" value="${escapeHTML(sl.subtitle || '')}" /></div>
                <div class="field"><label>لینک دکمه</label><input type="text" class="input mono" dir="ltr" data-hpa-slide-field="ctaHref" data-hpa-idx="${idx}" data-hpa-si="${si}" value="${escapeHTML(sl.ctaHref || '')}" /></div>
                <div class="field"><label>تصویر دسکتاپ</label><input type="text" class="input mono" dir="ltr" data-hpa-slide-field="imageDesktop" data-hpa-idx="${idx}" data-hpa-si="${si}" value="${escapeHTML(sl.imageDesktop || '')}" /></div>
                <div class="field span-2"><label>تصویر موبایل (اختیاری)</label><input type="text" class="input mono" dir="ltr" data-hpa-slide-field="imageMobile" data-hpa-idx="${idx}" data-hpa-si="${si}" value="${escapeHTML(sl.imageMobile || '')}" /></div>
              </div>
            </div>
          `).join('')}
          <button type="button" class="btn btn-secondary btn-sm" data-hpa-add-slide="${idx}">${ICONS.plus}<span>افزودن اسلاید جدید</span></button>
        </div>
        ${visualBlock}`;
    }

    return visualBlock;
  }

  function renderSectionsTab() {
    const sections = state.draft.sections;
    return `
      <div class="panel saa-card-stack">
        <div class="ha-top-bar" style="margin-bottom:0;">
          <div>
            <h3 style="font-size:1rem;margin:0 0 0.2rem;">ترتیب، نمایش و ویرایش بخش‌های صفحه اصلی</h3>
            <p class="text-muted pg-subtext">برای جابه‌جایی، کارت‌ها را بکشید و رها کنید یا از دکمه‌های بالا/پایین استفاده نمایید. تا زمانی که بخش جدیدی اضافه نکنید، چیدمان فعلی صفحه اصلی کاملاً بدون تغییر باقی می‌ماند.</p>
          </div>
        </div>

        <div class="hpa-add-row">
          <span class="text-muted" style="font-size:0.78rem;">افزودن بخش اختیاری:</span>
          ${OPTIONAL_SECTION_TYPES.map((t) => `
            <button type="button" class="ha-quick-chip" data-hpa-add-type="${t.type}">${ICONS.plus}<span>${escapeHTML(t.label)}</span></button>
          `).join('')}
        </div>

        <div class="hpa-list" id="hpa-sections-list">
          ${sections.map((s, idx) => {
            const kind = getSectionKind(s);
            const isCore = kind === 'masonry' || kind === 'trust';
            const isOpen = state.expandedId === s.id;
            return `
              <article class="hpa-sec-card ${s.visible === false ? 'is-hidden' : ''}" draggable="true" data-hpa-drag="${idx}">
                <div class="hpa-sec-head">
                  <div class="hpa-sec-title-wrap">
                    <span class="hpa-drag-handle" title="برای تغییر ترتیب بکشید">⋮⋮</span>
                    <label class="check-label">
                      <input type="checkbox" data-hpa-vis="${idx}" ${s.visible !== false ? 'checked' : ''} />
                      <strong>${escapeHTML(s.title || getSectionTypeLabel(s))}</strong>
                    </label>
                    <span class="pg-chip pg-chip--muted">${escapeHTML(getSectionTypeLabel(s))}</span>
                  </div>
                  <div class="ha-card-tools">
                    <button type="button" class="btn btn-secondary btn-sm" data-hpa-toggle-edit="${escapeHTML(s.id)}">${isOpen ? 'بستن' : 'ویرایش'}</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-hpa-up="${idx}" ${idx === 0 ? 'disabled' : ''}>بالا</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-hpa-down="${idx}" ${idx === sections.length - 1 ? 'disabled' : ''}>پایین</button>
                    ${!isCore ? `<button type="button" class="btn btn-outline btn-sm ha-del-btn" data-hpa-del="${idx}">${ICONS.trash}<span>حذف</span></button>` : ''}
                  </div>
                </div>
                ${isOpen ? `<div class="hpa-sec-body">${renderSectionEditorFields(s, idx)}</div>` : ''}
              </article>`;
          }).join('')}
        </div>
      </div>`;
  }

  function renderPreviewTab() {
    const cfg = sanitizeBeforeSave(state.draft);
    const visSections = cfg.sections.filter((s) => s.visible !== false);
    const heroActions = (Array.isArray(cfg.hero.actions) ? cfg.hero.actions : []).filter((a) => a && a.visible !== false);

    return `
      <div class="panel">
        <div class="saa-preview-toolbar">
          <div class="rp-preview-group">
            <button type="button" class="rp-chip-btn ${state.previewDevice === 'desktop' ? 'active' : ''}" data-hpa-pv-dev="desktop">${ICONS.monitor}<span>دسکتاپ</span></button>
            <button type="button" class="rp-chip-btn ${state.previewDevice === 'mobile' ? 'active' : ''}" data-hpa-pv-dev="mobile">${ICONS.smartphone}<span>موبایل</span></button>
          </div>
          <div class="rp-preview-group">
            <button type="button" class="rp-chip-btn ${state.previewTheme === 'dark' ? 'active' : ''}" data-hpa-pv-theme="dark">تاریک</button>
            <button type="button" class="rp-chip-btn ${state.previewTheme === 'light' ? 'active' : ''}" data-hpa-pv-theme="light">روشن</button>
            <button type="button" class="rp-chip-btn ${state.previewTheme === 'dim' ? 'active' : ''}" data-hpa-pv-theme="dim">نیمه‌تاریک</button>
          </div>
        </div>

        <div class="hpa-preview-frame hpa-preview-frame--${state.previewDevice}" data-theme="${state.previewTheme}">
          ${cfg.promoBanner.enabled && cfg.promoBanner.text ? `<div class="hpa-pv-promo">${escapeHTML(cfg.promoBanner.text)}</div>` : ''}
          <div class="hpa-pv-hero">
            <strong>${escapeHTML(cfg.hero.title || '')}</strong>
            <p>${escapeHTML(cfg.hero.subtitle || '')}</p>
            <div class="hpa-pv-btns">
              ${heroActions.map((a) => `<span class="btn btn-${['primary', 'secondary', 'outline', 'ghost'].includes(a.style) ? a.style : 'secondary'} btn-sm">${escapeHTML(a.label || '')}</span>`).join('')}
            </div>
          </div>
          <div class="hpa-pv-sections">
            ${visSections.map((s) => `
              <div class="hpa-pv-sec">
                <span class="pg-chip pg-chip--primary">${escapeHTML(getSectionTypeLabel(s))}</span>
                <strong>${escapeHTML(s.title || '')}</strong>
                ${s.subtitle ? `<small class="text-muted">${escapeHTML(s.subtitle)}</small>` : ''}
              </div>
            `).join('') || `<div class="text-muted" style="text-align:center;font-size:0.82rem;">هیچ بخشی فعال نیست.</div>`}
          </div>
        </div>
      </div>`;
  }

  function render() {
    el.innerHTML = `
      <div class="saa-shell">
        <div class="pg-toolbar">
          <div>
            <h2 style="font-size:1.15rem;margin:0 0 0.2rem;">مدیریت صفحه اصلی</h2>
            <p class="text-muted pg-subtext">چیدمان بخش‌ها، بنرها، اسلایدر و محتوای صفحه اصلی را بدون تغییر کد مدیریت کنید.</p>
          </div>
          <div class="saa-status-row">
            ${state.hasDraft ? `<span class="pg-chip pg-chip--warn">پیش‌نویس ذخیره‌شده</span>` : ''}
            <span id="hpa-dirty-badge" class="rp-dirty-badge ${isDirty() ? 'is-dirty' : ''}">${isDirty() ? 'تغییرات منتشر نشده' : 'همگام با صفحه اصلی فعلی'}</span>
          </div>
        </div>

        <div class="notice-bar" style="font-size:0.8rem;">
          وضعیت ذخیره‌سازی: تغییرات این بخش در پیش‌نمایش فعلی مرورگر (localStorage) نگهداری می‌شوند. اسکیمای پایگاه‌داده MySQL/MariaDB برای اتصال دائم بک‌اند در <code class="mono" dir="ltr">/backend/database/003_site_homepage_settings.sql</code> آماده شده است.
        </div>

        <div class="dm-tabs">
          <button type="button" class="dm-tab ${state.tab === 'sections' ? 'active' : ''}" data-hpa-tab="sections">${ICONS.layers}<span>بخش‌ها و چیدمان</span></button>
          <button type="button" class="dm-tab ${state.tab === 'hero' ? 'active' : ''}" data-hpa-tab="hero">${ICONS.expand}<span>بخش Hero و اطلاع‌رسانی</span></button>
          <button type="button" class="dm-tab ${state.tab === 'preview' ? 'active' : ''}" data-hpa-tab="preview">${ICONS.eye}<span>پیش‌نمایش زنده</span></button>
        </div>

        <div class="saa-actions-bar">
          <button type="button" class="btn btn-secondary btn-sm" id="hpa-save-draft">ذخیره پیش‌نویس</button>
          <button type="button" class="btn btn-primary btn-sm" id="hpa-publish">انتشار روی صفحه اصلی</button>
          <button type="button" class="btn btn-outline btn-sm" id="hpa-reset">بازگردانی پیش‌فرض</button>
          <a href="/index.html" class="btn btn-ghost btn-sm" style="margin-inline-start:auto;">مشاهده صفحه اصلی</a>
        </div>

        ${state.tab === 'hero' ? renderHeroTab() : state.tab === 'preview' ? renderPreviewTab() : renderSectionsTab()}
      </div>`;

    bindEvents();
  }

  function bindEvents() {
    el.querySelectorAll('[data-hpa-tab]').forEach((b) =>
      b.addEventListener('click', () => {
        state.tab = b.dataset.hpaTab;
        render();
      })
    );

    el.querySelector('#hpa-open-hero-actions')?.addEventListener('click', () => openHeroActions?.());

    // Hero & Promo inputs
    el.querySelector('#hpa-hero-title')?.addEventListener('input', (e) => { state.draft.hero.title = e.target.value; updateStatusStrip(); });
    el.querySelector('#hpa-hero-sub')?.addEventListener('input', (e) => { state.draft.hero.subtitle = e.target.value; updateStatusStrip(); });
    el.querySelector('#hpa-hero-img-d')?.addEventListener('input', (e) => { state.draft.hero.desktopImage = e.target.value; updateStatusStrip(); });
    el.querySelector('#hpa-hero-img-m')?.addEventListener('input', (e) => { state.draft.hero.mobileImage = e.target.value; updateStatusStrip(); });
    el.querySelector('#hpa-promo-on')?.addEventListener('change', (e) => { state.draft.promoBanner.enabled = e.target.checked; updateStatusStrip(); });
    el.querySelector('#hpa-promo-txt')?.addEventListener('input', (e) => { state.draft.promoBanner.text = e.target.value; updateStatusStrip(); });
    el.querySelector('#hpa-promo-href')?.addEventListener('input', (e) => { state.draft.promoBanner.href = e.target.value; updateStatusStrip(); });

    // Add optional section
    el.querySelectorAll('[data-hpa-add-type]').forEach((btn) =>
      btn.addEventListener('click', () => {
        const def = OPTIONAL_SECTION_TYPES.find((t) => t.type === btn.dataset.hpaAddType);
        if (!def) return;
        const sec = def.create(makeId(def.type));
        state.draft.sections.push(sec);
        state.expandedId = sec.id;
        render();
        showToast(`بخش «${def.label}» اضافه شد. پس از تنظیم روی «انتشار» بزنید.`, 'info');
      })
    );

    // Toggle visibility / expand / move / delete
    el.querySelectorAll('[data-hpa-vis]').forEach((cb) =>
      cb.addEventListener('change', () => {
        const i = Number(cb.dataset.hpaVis);
        state.draft.sections[i].visible = cb.checked;
        updateStatusStrip();
        cb.closest('.hpa-sec-card')?.classList.toggle('is-hidden', !cb.checked);
      })
    );

    el.querySelectorAll('[data-hpa-toggle-edit]').forEach((b) =>
      b.addEventListener('click', () => {
        state.expandedId = state.expandedId === b.dataset.hpaToggleEdit ? null : b.dataset.hpaToggleEdit;
        render();
      })
    );

    el.querySelectorAll('[data-hpa-up]').forEach((b) =>
      b.addEventListener('click', () => {
        const i = Number(b.dataset.hpaUp);
        if (i <= 0) return;
        [state.draft.sections[i - 1], state.draft.sections[i]] = [state.draft.sections[i], state.draft.sections[i - 1]];
        render();
      })
    );

    el.querySelectorAll('[data-hpa-down]').forEach((b) =>
      b.addEventListener('click', () => {
        const i = Number(b.dataset.hpaDown);
        if (i >= state.draft.sections.length - 1) return;
        [state.draft.sections[i], state.draft.sections[i + 1]] = [state.draft.sections[i + 1], state.draft.sections[i]];
        render();
      })
    );

    el.querySelectorAll('[data-hpa-del]').forEach((b) =>
      b.addEventListener('click', () => {
        const i = Number(b.dataset.hpaDel);
        state.draft.sections.splice(i, 1);
        render();
      })
    );

    // Drag-and-drop section ordering
    el.querySelectorAll('[data-hpa-drag]').forEach((card) => {
      card.addEventListener('dragstart', () => {
        state.dragIndex = Number(card.dataset.hpaDrag);
        card.classList.add('is-dragging');
      });
      card.addEventListener('dragend', () => {
        state.dragIndex = null;
        card.classList.remove('is-dragging');
      });
      card.addEventListener('dragover', (e) => {
        e.preventDefault();
        card.classList.add('is-dragover');
      });
      card.addEventListener('dragleave', () => card.classList.remove('is-dragover'));
      card.addEventListener('drop', (e) => {
        e.preventDefault();
        card.classList.remove('is-dragover');
        const targetIdx = Number(card.dataset.hpaDrag);
        if (state.dragIndex === null || state.dragIndex === targetIdx) return;
        const [moved] = state.draft.sections.splice(state.dragIndex, 1);
        state.draft.sections.splice(targetIdx, 0, moved);
        state.dragIndex = null;
        render();
      });
    });

    // Section fields
    el.querySelectorAll('[data-hpa-sec-field]').forEach((ctrl) =>
      ctrl.addEventListener('input', () => {
        const i = Number(ctrl.dataset.hpaIdx);
        const f = ctrl.dataset.hpaSecField;
        if (!state.draft.sections[i]) return;
        state.draft.sections[i][f] = ctrl.type === 'number' ? (ctrl.value === '' ? '' : Number(ctrl.value)) : ctrl.value;
        updateStatusStrip();
      })
    );

    // Featured category / product checkboxes
    el.querySelectorAll('[data-hpa-cat]').forEach((cb) =>
      cb.addEventListener('change', () => {
        const i = Number(cb.dataset.hpaIdx);
        const slug = cb.dataset.hpaCat;
        const sec = state.draft.sections[i];
        if (!sec) return;
        const list = Array.isArray(sec.categorySlugs) ? [...sec.categorySlugs] : [];
        sec.categorySlugs = cb.checked ? [...new Set([...list, slug])] : list.filter((x) => x !== slug);
        updateStatusStrip();
      })
    );

    el.querySelectorAll('[data-hpa-prod]').forEach((cb) =>
      cb.addEventListener('change', () => {
        const i = Number(cb.dataset.hpaIdx);
        const pid = cb.dataset.hpaProd;
        const sec = state.draft.sections[i];
        if (!sec) return;
        const list = Array.isArray(sec.productIds) ? [...sec.productIds] : [];
        sec.productIds = cb.checked ? [...new Set([...list, pid])] : list.filter((x) => x !== pid);
        updateStatusStrip();
      })
    );

    // Slider controls
    el.querySelectorAll('[data-hpa-add-slide]').forEach((b) =>
      b.addEventListener('click', () => {
        const i = Number(b.dataset.hpaAddSlide);
        const sec = state.draft.sections[i];
        if (!sec) return;
        if (!Array.isArray(sec.slides)) sec.slides = [];
        sec.slides.push({ id: makeId('sl'), title: `اسلاید ${toPersianDigits(sec.slides.length + 1)}`, subtitle: '', ctaText: '', ctaHref: '', imageDesktop: '', imageMobile: '' });
        render();
      })
    );

    el.querySelectorAll('[data-hpa-del-slide]').forEach((b) =>
      b.addEventListener('click', () => {
        const [i, si] = b.dataset.hpaDelSlide.split(':').map(Number);
        const sec = state.draft.sections[i];
        if (!sec || !Array.isArray(sec.slides) || sec.slides.length <= 1) return;
        sec.slides.splice(si, 1);
        render();
      })
    );

    el.querySelectorAll('[data-hpa-slide-field]').forEach((ctrl) =>
      ctrl.addEventListener('input', () => {
        const i = Number(ctrl.dataset.hpaIdx);
        const si = Number(ctrl.dataset.hpaSi);
        const f = ctrl.dataset.hpaSlideField;
        if (state.draft.sections[i]?.slides?.[si]) {
          state.draft.sections[i].slides[si][f] = ctrl.value;
          updateStatusStrip();
        }
      })
    );

    // Preview toolbar
    el.querySelectorAll('[data-hpa-pv-dev]').forEach((b) =>
      b.addEventListener('click', () => { state.previewDevice = b.dataset.hpaPvDev; render(); })
    );
    el.querySelectorAll('[data-hpa-pv-theme]').forEach((b) =>
      b.addEventListener('click', () => { state.previewTheme = b.dataset.hpaPvTheme; render(); })
    );

    // Draft / Publish / Reset
    el.querySelector('#hpa-save-draft')?.addEventListener('click', async () => {
      const clean = sanitizeBeforeSave(state.draft);
      const result = await Store.saveHomepageDraftConfig(clean);
      if (!result.ok) {
        showToast(result.message || 'ذخیره پیش‌نویس صفحه اصلی ناموفق بود.', 'error');
        return;
      }
      if (import.meta.env?.DEV) writeDraftPreview(clean);
      state.draft = structuredClone(clean);
      state.hasDraft = true;
      showToast('پیش‌نویس در پایگاه‌داده ذخیره شد؛ صفحه عمومی تغییری نکرد.', 'success');
      render();
    });

    el.querySelector('#hpa-publish')?.addEventListener('click', async () => {
      const clean = sanitizeBeforeSave(state.draft);
      const result = await Store.setHomepageConfig(clean);
      if (!result.ok) {
        showToast(result.message || 'انتشار صفحه اصلی ناموفق بود.', 'error');
        return;
      }
      clearDraftPreview();
      state.draft = structuredClone(clean);
      state.baselineJson = JSON.stringify(clean);
      state.hasDraft = false;
      showToast('نسخه جدید صفحه اصلی در پایگاه‌داده منتشر شد.', 'success');
      render();
    });

    el.querySelector('#hpa-reset')?.addEventListener('click', () => {
      const defaults = structuredClone(DEFAULT_HOMEPAGE_CONFIG);
      state.draft = defaults;
      state.expandedId = null;
      showToast('تنظیمات پیش‌فرض بارگذاری شد. برای اعمال نهایی روی «انتشار» بزنید.', 'info');
      render();
    });
  }

  render();
}
