/**
 * DENAVAND — Admin Payment Gateway Management («مدیریت درگاه‌های پرداخت»)
 *
 * SECURITY & PERSISTENCE RULES:
 *  - ZERO localStorage / sessionStorage persistence for gateways or credentials.
 *  - Credentials are write-only inputs (type="password", autocomplete="new-password")
 *    cleared from the DOM immediately after form submission.
 *  - Backend responses contain masked indicators only (never plaintext secrets).
 *  - Never simulates successful saves, connections, or real payments when backend API is offline.
 */

import { ICONS } from './icons.js';
import { escapeHTML, showToast, toPersianDigits } from './utils.js';
import {
  CONNECTION_STATUS_META,
  DEFAULT_PAYMENT_PROVIDERS,
  PAYMENT_ENDPOINTS,
  createAdminPaymentGateway,
  deleteAdminPaymentGateway,
  fetchAdminPaymentGateways,
  testAdminPaymentGateway,
  updateAdminPaymentGateway
} from './payment-client.js';

export function renderPaymentGatewaysAdminSection(el, { openAdminModal, closeAdminModal } = {}) {
  const state = {
    loading: true,
    backendUnavailable: false,
    authError: '',
    errorMessage: '',
    gateways: [],
    providers: DEFAULT_PAYMENT_PROVIDERS,
    showEditor: false,
    editingId: null,
    selectedProviderKey: DEFAULT_PAYMENT_PROVIDERS[0].key,
    submitting: false,
    testingId: null,
    formError: ''
  };

  function getProviderMeta(key) {
    return state.providers.find((p) => p.key === key) || {
      key,
      name: key,
      description: '',
      supportsSandbox: false,
      supportsConnectionTest: false,
      credentialFields: []
    };
  }

  function getEditingGateway() {
    if (!state.editingId) return null;
    return state.gateways.find((g) => String(g.id) === String(state.editingId)) || null;
  }

  function renderStatusBanner() {
    if (state.backendUnavailable) {
      return `
        <div class="notice-bar notice-bar--warn pg-banner" role="alert">
          <strong>سرویس سرور درگاه‌های پرداخت هنوز متصل نیست.</strong>
          <span>این پیش‌نمایش بدون بک‌اند PHP و پایگاه‌داده MySQL اجرا می‌شود. برای حفظ امنیت، هیچ تنظیمات یا کلید محرمانه‌ای در مرورگر (localStorage یا sessionStorage) ذخیره نمی‌شود و هیچ ذخیره‌سازی یا تست اتصالی شبیه‌سازی نمی‌گردد.</span>
        </div>`;
    }
    if (state.authError) {
      return `
        <div class="notice-bar notice-bar--error pg-banner" role="alert">
          <strong>عدم دسترسی مدیریتی:</strong>
          <span>${escapeHTML(state.authError)}</span>
        </div>`;
    }
    if (state.errorMessage) {
      return `
        <div class="notice-bar notice-bar--error pg-banner" role="alert">
          <span>${escapeHTML(state.errorMessage)}</span>
        </div>`;
    }
    const enabledCount = state.gateways.filter((g) => g.isEnabled).length;
    const defaultGw = state.gateways.find((g) => g.isDefault && g.isEnabled);
    if (!state.loading && state.gateways.length === 0) {
      return `
        <div class="notice-bar notice-bar--warn pg-banner" role="status">
          <strong>هیچ درگاه پرداختی پیکربندی نشده است.</strong>
          <span>برای فعال‌سازی پرداخت آنلاین در صفحه تسویه‌حساب، یک درگاه را اضافه کرده و اطلاعات پذیرنده آن را روی سرور ثبت کنید.</span>
        </div>`;
    }
    if (!state.loading && enabledCount > 0 && !defaultGw) {
      return `
        <div class="notice-bar notice-bar--warn pg-banner" role="status">
          <strong>درگاه پیش‌فرض مشخص نشده است.</strong>
          <span>یکی از درگاه‌های فعال را به‌عنوان درگاه پیش‌فرض انتخاب کنید تا در تسویه‌حساب اولویت داشته باشد.</span>
        </div>`;
    }
    if (defaultGw && defaultGw.connectionStatus !== 'connected') {
      const meta = CONNECTION_STATUS_META[defaultGw.connectionStatus] || CONNECTION_STATUS_META.disconnected;
      return `
        <div class="notice-bar notice-bar--warn pg-banner" role="status">
          <strong>وضعیت درگاه پیش‌فرض («${escapeHTML(defaultGw.displayName)}»): ${escapeHTML(meta.label)}</strong>
          <span>${escapeHTML(meta.hint)} تا زمان تأیید اتصال سرور، پرداخت واقعی انجام نمی‌شود.</span>
        </div>`;
    }
    return '';
  }

  function renderKpis() {
    const total = state.gateways.length;
    const enabled = state.gateways.filter((g) => g.isEnabled).length;
    const connected = state.gateways.filter((g) => g.connectionStatus === 'connected').length;
    const defaultGw = state.gateways.find((g) => g.isDefault);
    return `
      <div class="kpi-grid pg-kpis">
        <div class="kpi-card">
          <div class="kpi-label">کل درگاه‌های ثبت‌شده</div>
          <div class="kpi-value">${state.loading ? '—' : toPersianDigits(total)}</div>
          <div class="kpi-sub">ذخیره‌سازی در پایگاه‌داده سرور</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">درگاه‌های فعال</div>
          <div class="kpi-value">${state.loading ? '—' : toPersianDigits(enabled)}</div>
          <div class="kpi-sub">${toPersianDigits(connected)} درگاه با اتصال تأییدشده</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">درگاه پیش‌فرض</div>
          <div class="kpi-value pg-kpi-text">${state.loading ? '—' : escapeHTML(defaultGw ? defaultGw.displayName : 'تعیین نشده')}</div>
          <div class="kpi-sub">${defaultGw ? (defaultGw.environment === 'production' ? 'محیط عملیاتی (Production)' : 'محیط آزمایشی (Sandbox)') : 'نیازمند انتخاب'}</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">ارائه‌دهندگان قابل انتخاب</div>
          <div class="kpi-value">${toPersianDigits(state.providers.length)}</div>
          <div class="kpi-sub">معماری توسعه‌پذیر آداپتور PHP</div>
        </div>
      </div>`;
  }

  function renderEditor() {
    if (!state.showEditor) return '';
    const editing = getEditingGateway();
    const providerKey = editing ? editing.providerKey : state.selectedProviderKey;
    const provider = getProviderMeta(providerKey);
    const currentEnv = editing ? editing.environment : (provider.supportsSandbox ? 'sandbox' : 'production');
    const credMeta = (editing && editing.credentialsMeta && typeof editing.credentialsMeta === 'object')
      ? editing.credentialsMeta
      : {};

    return `
      <div class="panel pg-editor-panel" id="pg-editor-panel">
        <div class="pg-panel-head">
          <div>
            <h3>${editing ? `ویرایش درگاه: ${escapeHTML(editing.displayName)}` : 'افزودن پیکربندی درگاه پرداخت جدید'}</h3>
            <p class="text-muted pg-subtext">اطلاعات پذیرنده پس از ارسال فقط در سرور به‌صورت رمزگذاری‌شده ذخیره می‌شوند و هرگز در مرورگر نگهداری نمی‌شوند.</p>
          </div>
          <button type="button" class="btn btn-ghost btn-sm" id="pg-cancel-edit">${ICONS.close}<span>بستن فرم</span></button>
        </div>

        ${state.formError ? `<div class="notice-bar notice-bar--error" style="margin-bottom:1rem;" role="alert">${escapeHTML(state.formError)}</div>` : ''}

        <form id="pg-form" class="form-grid" autocomplete="off" novalidate>
          <div class="field">
            <label for="pg-provider">ارائه‌دهنده پرداخت (PSP)</label>
            <select id="pg-provider" class="select" ${editing ? 'disabled' : ''}>
              ${state.providers.map((p) => `
                <option value="${escapeHTML(p.key)}" ${p.key === providerKey ? 'selected' : ''}>${escapeHTML(p.name)}</option>
              `).join('')}
            </select>
            ${editing ? `<small class="text-muted">برای تغییر ارائه‌دهنده، درگاه جدیدی اضافه کنید.</small>` : ''}
          </div>

          <div class="field">
            <label for="pg-display-name">نام نمایشی در تسویه‌حساب *</label>
            <input id="pg-display-name" class="input" type="text" maxlength="120" required
              value="${escapeHTML(editing ? editing.displayName : provider.name)}"
              placeholder="مثلاً: پرداخت آنلاین شاپرکی (زرین‌پال)" />
          </div>

          <div class="field">
            <label for="pg-env">محیط اجرا</label>
            <select id="pg-env" class="select">
              ${provider.supportsSandbox ? `<option value="sandbox" ${currentEnv === 'sandbox' ? 'selected' : ''}>آزمایشی (Sandbox)</option>` : ''}
              <option value="production" ${currentEnv === 'production' ? 'selected' : ''}>عملیاتی (Production)</option>
            </select>
            ${!provider.supportsSandbox ? `<small class="text-muted">این ارائه‌دهنده فقط محیط عملیاتی (شاپرک) دارد.</small>` : ''}
          </div>

          <div class="field">
            <label for="pg-sort">ترتیب نمایش</label>
            <input id="pg-sort" class="input mono" type="number" min="0" max="999"
              value="${escapeHTML(String(editing ? (editing.sortOrder ?? 0) : 0))}" />
          </div>

          <div class="field span-2">
            <label for="pg-desc">توضیح کوتاه برای مشتری (اختیاری)</label>
            <input id="pg-desc" class="input" type="text" maxlength="500"
              value="${escapeHTML(editing ? (editing.description || '') : (provider.description || ''))}"
              placeholder="مثلاً: پرداخت امن با تمامی کارت‌های عضو شتاب" />
          </div>

          <div class="span-2 pg-cred-box">
            <div class="pg-cred-box-head">
              <strong>${ICONS.lock}<span>اطلاعات امنیتی پذیرنده (فقط نوشتنی — Write-Only)</span></strong>
              <span class="text-muted">رمزگذاری AES-256-GCM در سرور</span>
            </div>
            <div class="form-grid" id="pg-cred-fields">
              ${(provider.credentialFields || []).map((field) => {
                const info = credMeta[field.name] || {};
                const hasExisting = Boolean(info.hasValue);
                const placeholder = editing && hasExisting
                  ? `ذخیره شده (${info.masked || '••••'}) — برای بدون تغییر ماندن خالی بگذارید`
                  : (field.placeholder || '');
                return `
                  <div class="field">
                    <label for="pg-cred-${escapeHTML(field.name)}">
                      ${escapeHTML(field.label)} ${field.required && !hasExisting ? '*' : ''}
                      ${hasExisting ? `<span class="pg-mini-tag">ثبت‌شده</span>` : ''}
                    </label>
                    <input
                      id="pg-cred-${escapeHTML(field.name)}"
                      class="input mono"
                      dir="ltr"
                      type="password"
                      data-pg-cred="${escapeHTML(field.name)}"
                      data-pg-required="${field.required ? '1' : '0'}"
                      data-pg-has-existing="${hasExisting ? '1' : '0'}"
                      autocomplete="new-password"
                      spellcheck="false"
                      placeholder="${escapeHTML(placeholder)}"
                    />
                  </div>`;
              }).join('')}
            </div>
            ${!provider.supportsConnectionTest ? `
              <small class="text-muted pg-inline-note">توجه: آداپتور «${escapeHTML(provider.name)}» هنوز به API زنده متصل نیست. ذخیره تنظیمات در سرور انجام می‌شود اما اتصال بانکی تا تکمیل کد آداپتور روی سرور فعال نخواهد شد.</small>
            ` : ''}
          </div>

          <div class="span-2 pg-toggle-row">
            <label class="check-label">
              <input type="checkbox" id="pg-enabled" ${editing ? (editing.isEnabled ? 'checked' : '') : ''} />
              <span>فعال‌سازی درگاه پس از ذخیره</span>
            </label>
            <label class="check-label">
              <input type="checkbox" id="pg-default" ${editing ? (editing.isDefault ? 'checked' : '') : ''} />
              <span>انتخاب به‌عنوان درگاه پیش‌فرض سایت</span>
            </label>
          </div>

          <div class="span-2 pg-form-actions">
            <button type="submit" class="btn btn-primary btn-sm" ${state.submitting ? 'disabled' : ''}>
              ${state.submitting ? 'در حال ارسال امن به سرور...' : (editing ? 'ذخیره تغییرات در سرور' : 'ثبت درگاه در سرور')}
            </button>
            <button type="button" class="btn btn-secondary btn-sm" id="pg-cancel-edit-2">انصراف</button>
            ${state.backendUnavailable ? `<span class="text-muted" style="font-size:0.76rem;">ارسال فرم بدون سرور فعال، پیغام خطای عدم اتصال برمی‌گرداند و داده در مرورگر ذخیره نمی‌شود.</span>` : ''}
          </div>
        </form>
      </div>`;
  }

  function renderGatewayCard(gw) {
    const statusMeta = CONNECTION_STATUS_META[gw.connectionStatus] || CONNECTION_STATUS_META.unconfigured;
    const credEntries = gw.credentialsMeta && typeof gw.credentialsMeta === 'object'
      ? Object.entries(gw.credentialsMeta)
      : [];
    const needsWarning = gw.connectionStatus !== 'connected';
    const isTesting = String(state.testingId) === String(gw.id);

    return `
      <article class="panel pg-card ${gw.isDefault ? 'is-default' : ''} ${!gw.isEnabled ? 'is-disabled' : ''}">
        <div class="pg-card-head">
          <div class="pg-card-title-group">
            <h4 class="pg-card-title">${escapeHTML(gw.displayName)}</h4>
            <div class="pg-badge-row">
              <span class="pg-chip">${escapeHTML(gw.providerName || gw.providerKey)}</span>
              <span class="pg-chip">${gw.environment === 'production' ? 'عملیاتی' : 'آزمایشی'}</span>
              ${gw.isDefault ? `<span class="pg-chip pg-chip--primary">پیش‌فرض</span>` : ''}
              <span class="pg-chip ${gw.isEnabled ? 'pg-chip--success' : 'pg-chip--muted'}">${gw.isEnabled ? 'فعال' : 'غیرفعال'}</span>
              <span class="pg-chip pg-chip--${escapeHTML(statusMeta.tone)}">${escapeHTML(statusMeta.label)}</span>
            </div>
          </div>
          <div class="pg-card-actions">
            <button type="button" class="btn btn-secondary btn-sm" data-pg-edit="${escapeHTML(String(gw.id))}">ویرایش</button>
            <button type="button" class="btn btn-secondary btn-sm" data-pg-toggle="${escapeHTML(String(gw.id))}" data-pg-next-enabled="${gw.isEnabled ? '0' : '1'}">
              ${gw.isEnabled ? 'غیرفعال کردن' : 'فعال کردن'}
            </button>
            ${!gw.isDefault ? `
              <button type="button" class="btn btn-outline btn-sm" data-pg-default="${escapeHTML(String(gw.id))}">تنظیم پیش‌فرض</button>
            ` : ''}
            <button type="button" class="btn btn-outline btn-sm" data-pg-test="${escapeHTML(String(gw.id))}" ${isTesting ? 'disabled' : ''}>
              ${ICONS.refresh}<span>${isTesting ? 'در حال بررسی...' : 'تست اتصال'}</span>
            </button>
            <button type="button" class="btn btn-outline btn-sm pg-danger-btn" data-pg-delete="${escapeHTML(String(gw.id))}">
              ${ICONS.trash}<span>حذف</span>
            </button>
          </div>
        </div>

        ${gw.description ? `<p class="text-muted pg-card-desc">${escapeHTML(gw.description)}</p>` : ''}

        <div class="pg-cred-summary">
          ${credEntries.length ? credEntries.map(([k, v]) => `
            <span class="pg-cred-item">
              <strong>${escapeHTML(k)}:</strong>
              <span class="mono" dir="ltr">${v?.hasValue ? escapeHTML(v.masked || '••••') : 'تنظیم نشده'}</span>
            </span>
          `).join('') : `<span class="text-muted" style="font-size:0.78rem;">هیچ کلید پذیرنده‌ای هنوز ثبت نشده است.</span>`}
        </div>

        ${needsWarning ? `
          <div class="pg-card-warning">
            <strong>هشدار وضعیت:</strong>
            <span>${escapeHTML(gw.lastErrorMessage || statusMeta.hint)}</span>
          </div>` : ''}

        <div class="pg-card-foot text-muted">
          <span>آدرس بازگشت (Callback): <code class="mono" dir="ltr">${escapeHTML(`/api/payment/callback/${gw.providerKey}`)}</code></span>
          <span>${gw.lastCheckedAt ? `آخرین بررسی: ${escapeHTML(String(gw.lastCheckedAt))}` : 'هنوز آزمایش اتصال ثبت نشده'}</span>
        </div>
      </article>`;
  }

  function renderProviderCatalog() {
    return `
      <div class="panel pg-section">
        <div class="pg-panel-head">
          <div>
            <h3>فهرست ارائه‌دهندگان آماده اتصال (ایران)</h3>
            <p class="text-muted pg-subtext">با اضافه کردن یک کلاس آداپتور جدید در بک‌اند PHP، ارائه‌دهنده جدید بدون تغییر طراحی پنل مدیریت اینجا ظاهر می‌شود.</p>
          </div>
        </div>
        <div class="pg-provider-grid">
          ${state.providers.map((p) => `
            <div class="pg-provider-card">
              <div class="pg-provider-card-head">
                <strong>${escapeHTML(p.name)}</strong>
                <span class="pg-chip pg-chip--muted">${p.supportsSandbox ? 'دارای Sandbox' : 'فقط عملیاتی'}</span>
              </div>
              <p class="text-muted">${escapeHTML(p.description || '')}</p>
              <div class="pg-provider-card-foot">
                <span class="text-muted">فیلدها: ${toPersianDigits((p.credentialFields || []).length)}</span>
                <button type="button" class="btn btn-secondary btn-sm" data-pg-add-provider="${escapeHTML(p.key)}">افزودن</button>
              </div>
            </div>
          `).join('')}
        </div>
      </div>`;
  }

  function renderEndpointsReference() {
    const endpoints = [
      { method: 'GET', path: PAYMENT_ENDPOINTS.adminList, desc: 'دریافت لیست درگاه‌ها (فقط مقادیر ماسک‌شده) و کاتالوگ ارائه‌دهندگان — نیازمند RBAC مدیر' },
      { method: 'POST', path: PAYMENT_ENDPOINTS.adminCreate, desc: 'ثبت درگاه جدید با رمزگذاری سمت سرور — نیازمند RBAC مدیر و CSRF' },
      { method: 'PUT', path: '/api/admin/payment-gateways/{id}', desc: 'ویرایش، فعال/غیرفعال‌سازی و تعیین درگاه پیش‌فرض — فیلدهای خالی رمز قبلی را حفظ می‌کنند' },
      { method: 'DELETE', path: '/api/admin/payment-gateways/{id}', desc: 'حذف پیکربندی درگاه با ثبت در لاگ ممیزی — نیازمند RBAC مدیر' },
      { method: 'POST', path: '/api/admin/payment-gateways/{id}/test', desc: 'آزمایش اتصال زنده در صورت پشتیبانی آداپتور درگاه' },
      { method: 'GET', path: PAYMENT_ENDPOINTS.checkoutMethods, desc: 'فهرست عمومی درگاه‌های فعال (فقط نام و وضعیت، بدون هیچ کلید محرمانه)' },
      { method: 'POST', path: PAYMENT_ENDPOINTS.checkoutInitiate, desc: 'ایجاد سفارش در انتظار پرداخت با مبلغ محاسبه‌شده در سرور و دریافت لینک انتقال درگاه' },
      { method: 'GET', path: PAYMENT_ENDPOINTS.callbackPattern, desc: 'بازگشت درگاه و تأیید سروربه‌سرور قبل از علامت‌گذاری سفارش به‌عنوان پرداخت‌شده' },
      { method: 'GET', path: PAYMENT_ENDPOINTS.checkoutStatus, desc: 'استعلام وضعیت تأییدشده سفارش توسط صفحه نتیجه پرداخت' }
    ];

    return `
      <div class="panel pg-section">
        <div class="pg-panel-head">
          <div>
            <h3>قرارداد API بک‌اند PHP و اصول امنیتی</h3>
            <p class="text-muted pg-subtext">ساختار کامل آداپتور PHP و اسکیمای MySQL/MariaDB در پوشه <code class="mono" dir="ltr">/backend/</code> قرار داده شده است.</p>
          </div>
        </div>
        <div class="table-wrap">
          <table class="admin-table">
            <thead>
              <tr>
                <th>متد</th>
                <th>مسیر API</th>
                <th>نقش و محدودیت امنیتی</th>
              </tr>
            </thead>
            <tbody>
              ${endpoints.map((ep) => `
                <tr>
                  <td><span class="pg-method pg-method--${ep.method.toLowerCase()}">${ep.method}</span></td>
                  <td class="mono" dir="ltr" style="text-align:right;white-space:nowrap;">${escapeHTML(ep.path)}</td>
                  <td>${escapeHTML(ep.desc)}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>`;
  }

  function clearCredentialInputs(root) {
    root.querySelectorAll('[data-pg-cred]').forEach((input) => {
      input.value = '';
    });
  }

  function render() {
    el.innerHTML = `
      <div class="pg-shell">
        <div class="pg-toolbar">
          <div>
            <h2 style="font-size:1.15rem;margin:0 0 0.2rem;">مدیریت درگاه‌های پرداخت</h2>
            <p class="text-muted pg-subtext">تنظیمات درگاه‌ها و کلیدهای پذیرنده منحصراً در پایگاه‌داده سرور ذخیره می‌شوند تا بدون نیاز به استقرار مجدد فرانت‌اند در تسویه‌حساب اعمال شوند.</p>
          </div>
          <div class="pg-toolbar-actions">
            <button type="button" class="btn btn-secondary btn-sm" id="pg-refresh-btn" ${state.loading ? 'disabled' : ''}>
              ${ICONS.refresh}<span>به‌روزرسانی از سرور</span>
            </button>
            <button type="button" class="btn btn-primary btn-sm" id="pg-add-btn">
              ${ICONS.plus}<span>افزودن درگاه جدید</span>
            </button>
          </div>
        </div>

        ${renderStatusBanner()}
        ${renderKpis()}
        ${renderEditor()}

        <div class="pg-list">
          ${state.loading ? `
            <div class="panel" style="text-align:center;padding:2rem;">
              <p class="text-muted" style="margin:0;">در حال دریافت وضعیت درگاه‌های پرداخت از سرور...</p>
            </div>
          ` : state.gateways.length === 0 ? `
            <div class="panel" style="text-align:center;padding:2rem;">
              <p class="text-muted" style="margin:0 0 0.85rem;">${state.backendUnavailable
                ? 'پس از اتصال اندپوینت‌های بک‌اند PHP، درگاه‌های ثبت‌شده در پایگاه‌داده اینجا نمایش داده می‌شوند.'
                : 'هنوز هیچ درگاهی در پایگاه‌داده ثبت نشده است.'}</p>
              <button type="button" class="btn btn-primary btn-sm" id="pg-empty-add">${ICONS.plus}<span>مشاهده فرم افزودن درگاه</span></button>
            </div>
          ` : state.gateways.map(renderGatewayCard).join('')}
        </div>

        ${renderProviderCatalog()}
        ${renderEndpointsReference()}
      </div>`;

    bindEvents();
  }

  function openAddEditor(providerKey) {
    state.editingId = null;
    state.selectedProviderKey = providerKey || state.providers[0]?.key || 'zarinpal';
    state.formError = '';
    state.showEditor = true;
    render();
    el.querySelector('#pg-editor-panel')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function bindEvents() {
    el.querySelector('#pg-refresh-btn')?.addEventListener('click', loadGateways);
    el.querySelector('#pg-add-btn')?.addEventListener('click', () => openAddEditor());
    el.querySelector('#pg-empty-add')?.addEventListener('click', () => openAddEditor());

    const closeEditor = () => {
      clearCredentialInputs(el);
      state.showEditor = false;
      state.editingId = null;
      state.formError = '';
      render();
    };
    el.querySelector('#pg-cancel-edit')?.addEventListener('click', closeEditor);
    el.querySelector('#pg-cancel-edit-2')?.addEventListener('click', closeEditor);

    el.querySelector('#pg-provider')?.addEventListener('change', (e) => {
      state.selectedProviderKey = e.target.value;
      state.formError = '';
      render();
    });

    el.querySelectorAll('[data-pg-add-provider]').forEach((btn) => {
      btn.addEventListener('click', () => openAddEditor(btn.dataset.pgAddProvider));
    });

    el.querySelectorAll('[data-pg-edit]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.editingId = btn.dataset.pgEdit;
        state.formError = '';
        state.showEditor = true;
        render();
        el.querySelector('#pg-editor-panel')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    });

    el.querySelectorAll('[data-pg-toggle]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = btn.dataset.pgToggle;
        const isEnabled = btn.dataset.pgNextEnabled === '1';
        const res = await updateAdminPaymentGateway(id, { isEnabled });
        if (!res.ok) {
          showToast(res.message, 'error');
          return;
        }
        showToast(isEnabled ? 'درگاه پرداخت فعال شد.' : 'درگاه پرداخت غیرفعال شد.', 'success');
        await loadGateways();
      });
    });

    el.querySelectorAll('[data-pg-default]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = btn.dataset.pgDefault;
        const res = await updateAdminPaymentGateway(id, { isDefault: true, isEnabled: true });
        if (!res.ok) {
          showToast(res.message, 'error');
          return;
        }
        showToast('درگاه پیش‌فرض سایت به‌روزرسانی شد.', 'success');
        await loadGateways();
      });
    });

    el.querySelectorAll('[data-pg-test]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = btn.dataset.pgTest;
        state.testingId = id;
        render();
        const res = await testAdminPaymentGateway(id);
        state.testingId = null;
        if (!res.ok) {
          showToast(res.message, res.status === 501 ? 'info' : 'error');
          await loadGateways();
          return;
        }
        showToast(res.data?.message || 'اتصال درگاه با موفقیت تأیید شد.', 'success');
        await loadGateways();
      });
    });

    el.querySelectorAll('[data-pg-delete]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = btn.dataset.pgDelete;
        const gw = state.gateways.find((g) => String(g.id) === String(id));
        const html = `
          <h3 style="margin-bottom:0.65rem;">حذف پیکربندی درگاه</h3>
          <p class="text-muted" style="font-size:0.86rem;margin-bottom:1.1rem;">
            آیا از حذف درگاه «${escapeHTML(gw ? gw.displayName : '')}» از پایگاه‌داده سرور مطمئن هستید؟ در صورت وجود سوابق تراکنش، سرور ممکن است برای حفظ تاریخچه مالی مانع حذف شود.
          </p>
          <div style="display:flex;gap:0.6rem;justify-content:flex-end;">
            <button type="button" class="btn btn-secondary btn-sm" id="pg-del-cancel">انصراف</button>
            <button type="button" class="btn btn-primary btn-sm pg-danger-solid" id="pg-del-confirm">حذف از سرور</button>
          </div>`;
        if (typeof openAdminModal === 'function') {
          openAdminModal(html);
          document.getElementById('pg-del-cancel')?.addEventListener('click', () => closeAdminModal?.());
          document.getElementById('pg-del-confirm')?.addEventListener('click', async () => {
            closeAdminModal?.();
            const res = await deleteAdminPaymentGateway(id);
            if (!res.ok) {
              showToast(res.message, 'error');
              return;
            }
            showToast('درگاه پرداخت از پایگاه‌داده حذف شد.', 'success');
            await loadGateways();
          });
        }
      });
    });

    el.querySelector('#pg-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (state.submitting) return;

      const editing = getEditingGateway();
      const providerKey = editing ? editing.providerKey : (el.querySelector('#pg-provider')?.value || state.selectedProviderKey);
      const displayName = (el.querySelector('#pg-display-name')?.value || '').trim();
      const description = (el.querySelector('#pg-desc')?.value || '').trim();
      const environment = el.querySelector('#pg-env')?.value === 'production' ? 'production' : 'sandbox';
      const sortOrder = Math.max(0, Number.parseInt(el.querySelector('#pg-sort')?.value || '0', 10) || 0);
      const isEnabled = Boolean(el.querySelector('#pg-enabled')?.checked);
      const isDefault = Boolean(el.querySelector('#pg-default')?.checked);

      if (!displayName) {
        state.formError = 'نام نمایشی درگاه الزامی است.';
        render();
        return;
      }

      const credentials = {};
      const missingRequired = [];
      el.querySelectorAll('[data-pg-cred]').forEach((input) => {
        const key = input.dataset.pgCred;
        const val = input.value.trim();
        const required = input.dataset.pgRequired === '1';
        const hasExisting = input.dataset.pgHasExisting === '1';
        if (val) {
          credentials[key] = val;
        } else if (required && !hasExisting) {
          missingRequired.push(key);
        }
      });

      // Immediately clear plaintext secret inputs from DOM before network call finishes
      clearCredentialInputs(el);

      if (!editing && missingRequired.length > 0 && !state.backendUnavailable) {
        // Still allow server validation or show clear inline message
        state.formError = 'لطفاً فیلدهای ضروری پذیرنده (ستاره‌دار) را تکمیل کنید.';
        render();
        return;
      }

      const payload = {
        providerKey,
        displayName,
        description,
        environment,
        sortOrder,
        isEnabled,
        isDefault,
        credentials
      };

      state.submitting = true;
      state.formError = '';
      render();

      const res = editing
        ? await updateAdminPaymentGateway(editing.id, payload)
        : await createAdminPaymentGateway(payload);

      state.submitting = false;

      if (!res.ok) {
        state.formError = res.message;
        showToast(res.message, 'error');
        render();
        return;
      }

      state.showEditor = false;
      state.editingId = null;
      showToast(editing ? 'تغییرات درگاه با امنیت در سرور ذخیره شد.' : 'درگاه جدید در پایگاه‌داده سرور ثبت شد.', 'success');
      await loadGateways();
    });
  }

  async function loadGateways() {
    state.loading = true;
    state.errorMessage = '';
    state.authError = '';
    render();

    const res = await fetchAdminPaymentGateways();
    state.loading = false;
    state.providers = res.providers || DEFAULT_PAYMENT_PROVIDERS;
    state.gateways = res.gateways || [];
    state.backendUnavailable = Boolean(res.backendUnavailable);

    if (!res.ok && !res.backendUnavailable) {
      if (res.status === 401 || res.status === 403) {
        state.authError = res.message;
      } else {
        state.errorMessage = res.message;
      }
    }

    render();
  }

  loadGateways();
}
