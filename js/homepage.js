/**
 * DENAVAND — Dynamic Homepage Renderer
 * Reads section visibility/order and Hero copy from Admin Homepage Config.
 */

import { Store } from './storage.js';
import { TRUST_ITEMS } from '../data/navigation.js';
import { ICONS } from './icons.js';
import { escapeHTML, sanitizeSafeHref, sanitizeSafeImgSrc } from './utils.js';
import { renderProductCardHTML } from './products.js';
import { initMasonry } from './masonry.js';

const HEX_COLOR_RE = /^#[0-9a-fA-F]{3,8}$/;

function buildSectionStyleAttr(sec) {
  if (!sec || typeof sec !== 'object') return '';
  const parts = [];
  if (typeof sec.bgColor === 'string' && HEX_COLOR_RE.test(sec.bgColor.trim())) {
    parts.push(`background-color:${sec.bgColor.trim()}`);
  }
  if (typeof sec.textColor === 'string' && HEX_COLOR_RE.test(sec.textColor.trim())) {
    parts.push(`color:${sec.textColor.trim()}`);
  }
  const py = sec.paddingY;
  if (py !== '' && py !== null && py !== undefined) {
    const n = Number(py);
    if (Number.isFinite(n) && n >= 0 && n <= 140) {
      parts.push(`padding-top:${Math.round(n)}px;padding-bottom:${Math.round(n)}px`);
    }
  }
  return parts.length ? ` style="${parts.join(';')}"` : '';
}

function renderHeroActionButton(btn) {
  const safeHref = sanitizeSafeHref(btn?.href) || '#';
  const styleKey = ['primary', 'secondary', 'outline', 'ghost'].includes(btn?.style) ? btn.style : 'secondary';
  const iconMarkup = btn?.icon && btn.icon !== 'none' && ICONS[btn.icon] ? ICONS[btn.icon] : '';
  const relAttr = btn?.newTab ? ' target="_blank" rel="noopener noreferrer"' : '';
  const isTrailingArrow = btn?.icon === 'arrowLeft';

  return `
    <a href="${escapeHTML(safeHref)}"${relAttr} class="btn btn-${styleKey} btn-lg">
      ${!isTrailingArrow ? iconMarkup : ''}
      <span>${escapeHTML(btn?.label || '')}</span>
      ${isTrailingArrow ? iconMarkup : ''}
    </a>`;
}

function renderPromoBannerSection(sec) {
  const styleAttr = buildSectionStyleAttr(sec);
  const desktopImg = sanitizeSafeImgSrc(sec.imageDesktop || '');
  const mobileImg = sanitizeSafeImgSrc(sec.imageMobile || '');
  const ctaHref = sanitizeSafeHref(sec.ctaHref || '');
  const hasImg = Boolean(desktopImg || mobileImg);

  return `
    <section class="section-tight"${styleAttr}>
      <div class="container">
        <div class="panel" style="display:grid;${hasImg ? 'grid-template-columns:repeat(auto-fit,minmax(240px,1fr));' : ''}gap:1.5rem;align-items:center;">
          <div>
            ${sec.title ? `<h2 style="font-size:1.35rem;margin-bottom:0.5rem;">${escapeHTML(sec.title)}</h2>` : ''}
            ${sec.subtitle ? `<p style="color:var(--text-secondary);line-height:1.8;margin-bottom:1rem;">${escapeHTML(sec.subtitle)}</p>` : ''}
            ${sec.ctaText && ctaHref ? `<a href="${escapeHTML(ctaHref)}" class="btn btn-primary btn-sm">${escapeHTML(sec.ctaText)}</a>` : ''}
          </div>
          ${hasImg ? `
            <picture>
              ${mobileImg ? `<source media="(max-width: 767px)" srcset="${escapeHTML(mobileImg)}" />` : ''}
              <img src="${escapeHTML(desktopImg || mobileImg)}" alt="${escapeHTML(sec.title || 'بنر تبلیغاتی دِناوند')}" style="width:100%;max-height:300px;object-fit:cover;border-radius:var(--radius-sm);" loading="lazy" referrerpolicy="no-referrer" />
            </picture>` : ''}
        </div>
      </div>
    </section>`;
}

function renderFeaturedCategoriesSection(sec, categories) {
  const styleAttr = buildSectionStyleAttr(sec);
  const slugs = Array.isArray(sec.categorySlugs) && sec.categorySlugs.length ? sec.categorySlugs : null;
  const list = slugs
    ? categories.filter((c) => slugs.includes(c.slug))
    : categories.slice(0, 6);
  if (!list.length) return '';

  return `
    <section class="section"${styleAttr}>
      <div class="container">
        ${(sec.title || sec.subtitle) ? `
          <div style="margin-bottom:1.5rem;">
            ${sec.title ? `<h2 style="font-size:1.35rem;margin-bottom:0.35rem;">${escapeHTML(sec.title)}</h2>` : ''}
            ${sec.subtitle ? `<p style="color:var(--text-muted);font-size:0.9rem;">${escapeHTML(sec.subtitle)}</p>` : ''}
          </div>` : ''}
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:1rem;">
          ${list.map((cat) => `
            <a href="/pages/category.html?cat=${encodeURIComponent(cat.slug)}" class="panel" style="display:flex;flex-direction:column;gap:0.4rem;text-decoration:none;">
              <strong style="color:var(--text-heading);font-size:0.98rem;">${escapeHTML(cat.name)}</strong>
              ${cat.description ? `<span style="color:var(--text-muted);font-size:0.8rem;line-height:1.6;">${escapeHTML(cat.description.slice(0, 90))}</span>` : ''}
            </a>`).join('')}
        </div>
      </div>
    </section>`;
}

function renderFeaturedProductsSection(sec, products) {
  const styleAttr = buildSectionStyleAttr(sec);
  const limit = Number.isFinite(Number(sec.limit)) && Number(sec.limit) >= 1 && Number(sec.limit) <= 24
    ? Math.floor(Number(sec.limit))
    : 4;
  const ids = Array.isArray(sec.productIds) && sec.productIds.length ? sec.productIds : null;
  const list = (ids ? products.filter((p) => ids.includes(p.id)) : products).slice(0, limit);
  if (!list.length) return '';

  return `
    <section class="section"${styleAttr}>
      <div class="container">
        ${(sec.title || sec.subtitle) ? `
          <div style="margin-bottom:1.5rem;">
            ${sec.title ? `<h2 style="font-size:1.35rem;margin-bottom:0.35rem;">${escapeHTML(sec.title)}</h2>` : ''}
            ${sec.subtitle ? `<p style="color:var(--text-muted);font-size:0.9rem;">${escapeHTML(sec.subtitle)}</p>` : ''}
          </div>` : ''}
        <div class="product-grid">
          ${list.map((p) => renderProductCardHTML(p)).join('')}
        </div>
      </div>
    </section>`;
}

function renderSliderSection(sec) {
  const slides = (Array.isArray(sec.slides) ? sec.slides : []).filter((sl) => sl && (sl.title || sl.subtitle || sl.imageDesktop || sl.imageMobile));
  if (!slides.length) return '';
  const styleAttr = buildSectionStyleAttr(sec);

  return `
    <section class="section"${styleAttr} data-hp-slider>
      <div class="container">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;margin-bottom:1rem;">
          ${sec.title ? `<h2 style="font-size:1.35rem;margin:0;">${escapeHTML(sec.title)}</h2>` : '<span></span>'}
          ${slides.length > 1 ? `
            <div style="display:flex;gap:0.4rem;">
              <button type="button" class="btn btn-secondary btn-sm" data-hp-slide-prev aria-label="اسلاید قبلی">قبلی</button>
              <button type="button" class="btn btn-secondary btn-sm" data-hp-slide-next aria-label="اسلاید بعدی">بعدی</button>
            </div>` : ''}
        </div>
        <div class="panel" style="padding:0;overflow:hidden;">
          ${slides.map((sl, i) => {
            const dImg = sanitizeSafeImgSrc(sl.imageDesktop || '');
            const mImg = sanitizeSafeImgSrc(sl.imageMobile || '');
            const ctaHref = sanitizeSafeHref(sl.ctaHref || '');
            return `
              <div data-hp-slide-item="${i}" style="${i === 0 ? '' : 'display:none;'}padding:1.5rem;${dImg || mImg ? 'display:' + (i === 0 ? 'grid' : 'none') + ';grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:1.5rem;align-items:center;' : ''}">
                <div>
                  ${sl.title ? `<h3 style="font-size:1.2rem;margin-bottom:0.5rem;">${escapeHTML(sl.title)}</h3>` : ''}
                  ${sl.subtitle ? `<p style="color:var(--text-secondary);line-height:1.8;margin-bottom:1rem;">${escapeHTML(sl.subtitle)}</p>` : ''}
                  ${sl.ctaText && ctaHref ? `<a href="${escapeHTML(ctaHref)}" class="btn btn-primary btn-sm">${escapeHTML(sl.ctaText)}</a>` : ''}
                </div>
                ${(dImg || mImg) ? `
                  <picture>
                    ${mImg ? `<source media="(max-width: 767px)" srcset="${escapeHTML(mImg)}" />` : ''}
                    <img src="${escapeHTML(dImg || mImg)}" alt="${escapeHTML(sl.title || 'اسلاید دِناوند')}" style="width:100%;max-height:320px;object-fit:cover;border-radius:var(--radius-sm);" loading="lazy" referrerpolicy="no-referrer" />
                  </picture>` : ''}
              </div>`;
          }).join('')}
        </div>
      </div>
    </section>`;
}

function bindHomepageSliders(root) {
  root.querySelectorAll('[data-hp-slider]').forEach((sliderEl) => {
    const items = Array.from(sliderEl.querySelectorAll('[data-hp-slide-item]'));
    if (items.length <= 1) return;
    let current = 0;
    const displayModes = items.map((item) => (item.querySelector('picture') ? 'grid' : 'block'));
    const show = (nextIdx) => {
      current = (nextIdx + items.length) % items.length;
      items.forEach((item, i) => {
        item.style.display = i === current ? displayModes[i] : 'none';
      });
    };
    sliderEl.querySelector('[data-hp-slide-prev]')?.addEventListener('click', () => show(current - 1));
    sliderEl.querySelector('[data-hp-slide-next]')?.addEventListener('click', () => show(current + 1));
  });
}

export function initHomepage() {
  const root = document.getElementById('homepage-root');
  if (!root) return;

  const hp = Store.getHomepageConfig();
  const products = Store.getProducts();
  const categories = Store.getCategories();
  const visibleActions = (Array.isArray(hp.hero?.actions) ? hp.hero.actions : [])
    .filter((a) => a && a.visible !== false && String(a.label || '').trim());

  const heroDesktopImg = sanitizeSafeImgSrc(hp.hero?.desktopImage || '');
  const heroMobileImg = sanitizeSafeImgSrc(hp.hero?.mobileImage || '');
  const hasHeroBg = Boolean(heroDesktopImg || heroMobileImg);

  const heroBgMarkup = hasHeroBg
    ? `<picture aria-hidden="true" style="position:absolute;inset:0;z-index:0;pointer-events:none;">
         ${heroMobileImg ? `<source media="(max-width: 767px)" srcset="${escapeHTML(heroMobileImg)}" />` : ''}
         <img src="${escapeHTML(heroDesktopImg || heroMobileImg)}" alt="" style="width:100%;height:100%;object-fit:cover;opacity:0.24;" referrerpolicy="no-referrer" />
       </picture>`
    : '';

  const heroHTML = hasHeroBg
    ? `
    <section class="hero" aria-label="معرفی دِناوند" style="position:relative;overflow:hidden;">
      ${heroBgMarkup}
      <div class="container hero-grid" style="position:relative;z-index:1;">
        <div class="hero-content">
          <h1 class="hero-title">${escapeHTML(hp.hero.title)}</h1>
          <p class="hero-subtitle">${escapeHTML(hp.hero.subtitle)}</p>
          ${visibleActions.length ? `
            <div class="hero-actions">
              ${visibleActions.map(renderHeroActionButton).join('')}
            </div>` : ''}
        </div>
      </div>
    </section>`
    : `
    <section class="hero" aria-label="معرفی دِناوند">
      <div class="container hero-grid">
        <div class="hero-content">
          <h1 class="hero-title">${escapeHTML(hp.hero.title)}</h1>
          <p class="hero-subtitle">${escapeHTML(hp.hero.subtitle)}</p>
          ${visibleActions.length ? `
            <div class="hero-actions">
              ${visibleActions.map(renderHeroActionButton).join('')}
            </div>` : ''}
        </div>
      </div>
    </section>`;

  const renderers = {
    masonry: (sec) => {
      const styleAttr = buildSectionStyleAttr(sec);
      const limit = Number.isFinite(Number(sec?.limit)) && Number(sec.limit) >= 1 && Number(sec.limit) <= 48
        ? Math.floor(Number(sec.limit))
        : 12;
      return `
      <section class="section section-surface" id="explore-section"${styleAttr}>
        <div class="container">
          <div class="masonry-grid" id="home-masonry-grid">
            ${products.slice(0, limit).map((p) => renderProductCardHTML(p, { masonry: true })).join('')}
          </div>
        </div>
      </section>`;
    },

    trust: (sec) => {
      const styleAttr = buildSectionStyleAttr(sec);
      return `
      <section class="section-tight"${styleAttr}>
        <div class="container">
          <div class="trust-grid">
            ${TRUST_ITEMS.map((item) => `
              <div class="trust-item">
                <h3>${escapeHTML(item.title)}</h3>
                <p>${escapeHTML(item.desc)}</p>
              </div>`).join('')}
          </div>
        </div>
      </section>`;
    },

    'promo-banner': (sec) => renderPromoBannerSection(sec),
    'featured-categories': (sec) => renderFeaturedCategoriesSection(sec, categories),
    'featured-products': (sec) => renderFeaturedProductsSection(sec, products),
    slider: (sec) => renderSliderSection(sec)
  };

  const orderedSections = (Array.isArray(hp.sections) ? hp.sections : [])
    .filter((s) => s && s.visible && renderers[s.type || s.id])
    .map((s) => renderers[s.type || s.id](s))
    .join('');

  root.innerHTML = heroHTML + orderedSections;

  const masonryGrid = document.getElementById('home-masonry-grid');
  initMasonry(masonryGrid);
  bindHomepageSliders(root);
}
