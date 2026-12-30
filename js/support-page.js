/**
 * DENAVAND — Dedicated Support Information Page (/pages/support.html)
 *
 * Displays ONLY genuinely configured & enabled contact channels from the backend API.
 * Never invents phone numbers, Telegram IDs, or fake contact links.
 */

import { ICONS } from './icons.js';
import { escapeHTML, showToast } from './utils.js';
import { buildSafeContactItems, fetchPublicSupportConfig } from './support-assistant-config.js';

async function copyText(text) {
  if (!text) return;
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text);
    } else {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      ta.remove();
    }
    showToast('اطلاعات تماس کپی شد.', 'success');
  } catch {
    showToast('امکان کپی خودکار وجود نداشت.', 'error');
  }
}

export async function initSupportPage() {
  const root = document.getElementById('support-page-root');
  if (!root) return;

  root.innerHTML = `
    <div class="page-banner">
      <div class="container">
        <div class="breadcrumb"><a href="/index.html">صفحه اصلی</a><span>/</span><span>پشتیبانی</span></div>
        <h1>پشتیبانی و ارتباط با دِناوند</h1>
        <p>در حال دریافت اطلاعات پشتیبانی...</p>
      </div>
    </div>`;

  const res = await fetchPublicSupportConfig();
  const cfg = res.config;
  const sp = cfg.supportPage;
  const contacts = buildSafeContactItems(cfg);

  if (sp.title) {
    document.title = `${sp.title} | دِناوند — DENAVAND`;
  }

  root.innerHTML = `
    <div class="page-banner">
      <div class="container">
        <div class="breadcrumb"><a href="/index.html">صفحه اصلی</a><span>/</span><span>پشتیبانی</span></div>
        <h1>${escapeHTML(sp.title || 'پشتیبانی و ارتباط با دِناوند')}</h1>
        ${sp.subtitle ? `<p>${escapeHTML(sp.subtitle)}</p>` : ''}
      </div>
    </div>

    <section class="section-tight">
      <div class="container sp-shell">
        ${sp.intro || sp.workingHours ? `
          <div class="panel sp-intro-panel">
            ${sp.intro ? `<p class="sp-intro-text">${escapeHTML(sp.intro)}</p>` : ''}
            ${sp.workingHours ? `
              <div class="sp-hours">
                ${ICONS.clock}
                <span><strong>ساعات پاسخگویی:</strong> ${escapeHTML(sp.workingHours)}</span>
              </div>` : ''}
          </div>` : ''}

        ${res.backendUnavailable && contacts.length === 0 ? `
          <div class="panel sp-empty-panel">
            <div class="sp-empty-icon">${ICONS.headset}</div>
            <h2>اطلاعات تماس پشتیبانی هنوز تنظیم نشده است</h2>
            <p class="text-muted">
              پس از اتصال سرویس بک‌اند PHP و ثبت شماره تلفن یا راه‌های ارتباطی در بخش «مدیریت دستیار شناور و پشتیبانی» پنل مدیریت، اطلاعات واقعی تماس در این صفحه نمایش داده می‌شوند.
            </p>
            <div class="sp-empty-actions">
              <a href="/pages/shop.html" class="btn btn-primary btn-sm">مشاهده فروشگاه</a>
              <a href="/pages/contact.html" class="btn btn-outline btn-sm">فرم تماس با کارگاه</a>
            </div>
          </div>
        ` : contacts.length === 0 ? `
          <div class="panel sp-empty-panel">
            <div class="sp-empty-icon">${ICONS.headset}</div>
            <h2>در حال حاضر راه ارتباطی فعالی ثبت نشده است</h2>
            <p class="text-muted">
              لطفاً بعداً دوباره سر بزنید یا از صفحه تماس با کارگاه استفاده کنید.
            </p>
            <div class="sp-empty-actions">
              <a href="/pages/shop.html" class="btn btn-primary btn-sm">مشاهده فروشگاه</a>
              <a href="/pages/contact.html" class="btn btn-outline btn-sm">صفحه تماس با ما</a>
            </div>
          </div>
        ` : `
          <div class="sp-cards-grid">
            ${contacts.map((item) => {
              const iconSvg = ICONS[item.icon] || ICONS.messageCircle;
              const relAttr = item.external ? ' target="_blank" rel="noopener noreferrer"' : '';
              return `
                <article class="panel sp-contact-card">
                  <div class="sp-card-top">
                    <span class="sp-card-icon">${iconSvg}</span>
                    <div>
                      <h2 class="sp-card-title">${escapeHTML(item.label)}</h2>
                      ${item.description ? `<p class="text-muted sp-card-desc">${escapeHTML(item.description)}</p>` : ''}
                    </div>
                  </div>

                  <div class="sp-card-value mono" dir="ltr">${escapeHTML(item.displayValue)}</div>

                  <div class="sp-card-actions">
                    ${item.href ? `
                      <a href="${escapeHTML(item.href)}"${relAttr} class="btn btn-primary btn-sm">
                        <span>${escapeHTML(item.actionLabel || 'باز کردن')}</span>
                        ${item.external ? ICONS.externalLink : ''}
                      </a>` : ''}
                    ${item.copyValue ? `
                      <button type="button" class="btn btn-secondary btn-sm" data-sp-copy="${escapeHTML(item.copyValue)}">
                        ${ICONS.copy}
                        <span>کپی</span>
                      </button>` : ''}
                  </div>
                </article>`;
            }).join('')}
          </div>`}
      </div>
    </section>`;

  root.querySelectorAll('[data-sp-copy]').forEach((btn) => {
    btn.addEventListener('click', () => copyText(btn.dataset.spCopy || ''));
  });
}
