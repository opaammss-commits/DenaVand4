/**
 * DENAVAND × LaserCalc — Native Admin Integration Panel («اتصال به LaserCalc»)
 *
 * STRICT RULES:
 *  - ZERO fake devices, ZERO fake online status, ZERO fake sync statistics.
 *  - ZERO localStorage / sessionStorage persistence for integration state or credentials.
 *  - Uses existing DENAVAND admin design system classes and tokens.
 */

import { ICONS } from './icons.js';
import { getAuthSession } from './auth-client.js';
import { escapeHTML, formatToman, showToast, toPersianDigits } from './utils.js';
import {
  CONNECTION_STATE_META,
  LASERCALC_API_BASE,
  LOCKED_DENAVAND_POLICY_KEYS,
  POLICY_LABELS,
  RESOURCE_LABELS,
  createLaserCalcPairingCode,
  fetchLaserCalcConflicts,
  fetchLaserCalcDevices,
  fetchLaserCalcFinancials,
  fetchLaserCalcLogs,
  fetchLaserCalcOverview,
  fetchLaserCalcSettings,
  fetchLaserCalcSyncJobs,
  resolveLaserCalcConflict,
  retryLaserCalcSyncJob,
  saveLaserCalcSettings,
  setLaserCalcSyncPaused,
  triggerLaserCalcSync,
  updateLaserCalcDeviceStatus,
  fetchLaserCalcInventoryAdjustments,
  reviewLaserCalcInventoryAdjustment,
  fetchLaserCalcCostProposals,
  reviewLaserCalcCostProposal
} from './lasercalc-client.js';

const DEVICE_STATUS_META = {
  active: { label: 'فعال', tone: 'success' },
  disabled: { label: 'غیرفعال', tone: 'warn' },
  revoked: { label: 'لغو دسترسی', tone: 'error' }
};

const JOB_STATUS_META = {
  pending: { label: 'در صف', tone: 'info' },
  running: { label: 'در حال اجرا', tone: 'info' },
  completed: { label: 'موفق', tone: 'success' },
  partial: { label: 'ناقص', tone: 'warn' },
  failed: { label: 'ناموفق', tone: 'error' },
  cancelled: { label: 'لغو شده', tone: 'muted' }
};

const LOG_RESULT_META = {
  success: { label: 'موفق', tone: 'success' },
  warning: { label: 'هشدار', tone: 'warn' },
  failure: { label: 'ناموفق', tone: 'error' },
  blocked: { label: 'مسدودشده', tone: 'error' }
};

function fmtDate(val) {
  if (!val) return '—';
  const d = new Date(val);
  if (Number.isNaN(d.getTime())) return String(val);
  try {
    return new Intl.DateTimeFormat('fa-IR', {
      dateStyle: 'short',
      timeStyle: 'short'
    }).format(d);
  } catch {
    return String(val);
  }
}

export function renderLaserCalcAdminSection(el, { openAdminModal, closeAdminModal } = {}) {
  const state = {
    tab: 'dashboard',
    loading: true,
    backendUnavailable: false,
    authError: '',
    errorMessage: '',
    overview: null,
    settings: null,
    apiEndpoint: `${window.location.origin}${LASERCALC_API_BASE}`,
    devices: [],
    activePairingCodes: [],
    jobs: [],
    conflicts: [],
    financials: null,
    logs: { items: [], total: 0, page: 1, perPage: 25 },
    logFilters: { q: '', result: '', severity: '', eventType: '' },
    savingSettings: false,
    inventoryAdjustments: [],
    costProposals: []
  };

  async function loadTabData(tab = state.tab) {
    state.loading = true;
    state.authError = '';
    state.errorMessage = '';
    render();

    let res;
    if (tab === 'dashboard') {
      res = await fetchLaserCalcOverview();
      if (res.ok) {
        state.overview = res.data;
        if (res.data?.apiEndpoint) state.apiEndpoint = res.data.apiEndpoint;
      }
    } else if (tab === 'devices') {
      res = await fetchLaserCalcDevices();
      if (res.ok) {
        state.devices = Array.isArray(res.data?.devices) ? res.data.devices : [];
        state.activePairingCodes = Array.isArray(res.data?.activePairingCodes) ? res.data.activePairingCodes : [];
      }
    } else if (tab === 'sync') {
      const [sRes, jRes, cRes, fRes] = await Promise.all([
        fetchLaserCalcSettings(),
        fetchLaserCalcSyncJobs(30),
        fetchLaserCalcConflicts('open'),
        fetchLaserCalcFinancials()
      ]);
      res = sRes;
      if (sRes.ok) {
        state.settings = sRes.data?.settings || null;
        if (sRes.data?.apiEndpoint) state.apiEndpoint = sRes.data.apiEndpoint;
      }
      if (jRes.ok) state.jobs = Array.isArray(jRes.data?.items) ? jRes.data.items : [];
      if (cRes.ok) state.conflicts = Array.isArray(cRes.data?.conflicts) ? cRes.data.conflicts : [];
      if (fRes.ok) state.financials = fRes.data;
    } else if (tab === 'inventory') {
      res = await fetchLaserCalcInventoryAdjustments('pending_review');
      if (res.ok) state.inventoryAdjustments = Array.isArray(res.data?.items) ? res.data.items : [];
    } else if (tab === 'costs') {
      res = await fetchLaserCalcCostProposals('pending');
      if (res.ok) state.costProposals = Array.isArray(res.data?.items) ? res.data.items : [];
    } else if (tab === 'logs') {
      res = await fetchLaserCalcLogs({
        page: state.logs.page,
        perPage: state.logs.perPage,
        ...state.logFilters
      });
      if (res.ok) {
        state.logs = {
          items: Array.isArray(res.data?.items) ? res.data.items : [],
          total: Number(res.data?.total || 0),
          page: Number(res.data?.page || 1),
          perPage: Number(res.data?.perPage || 25)
        };
      }
    } else if (tab === 'config') {
      res = await fetchLaserCalcSettings();
      if (res.ok) {
        state.settings = res.data?.settings || null;
        if (res.data?.apiEndpoint) state.apiEndpoint = res.data.apiEndpoint;
      }
    }

    state.loading = false;
    if (res && !res.ok) {
      if (res.backendUnavailable) {
        state.backendUnavailable = true;
      } else if (res.status === 401 || res.status === 403) {
        state.backendUnavailable = false;
        state.authError = res.message;
      } else {
        state.backendUnavailable = false;
        state.errorMessage = res.message;
      }
    } else {
      state.backendUnavailable = false;
    }
    render();
  }

  function renderStatusBanner() {
    if (state.backendUnavailable) {
      return `
        <div class="notice-bar notice-bar--warn pg-banner" role="alert">
          <strong>سرویس سرور اتصال LaserCalc هنوز روی این محیط فعال نشده است.</strong>
          <span>این پیش‌نمایش بدون بک‌اند PHP 8.2+ و پایگاه‌داده MySQL/MariaDB اجرا می‌شود. برای حفظ امنیت و صداقت داده‌ها، هیچ دستگاه جعلی، آمار ساختگی یا تنظیمات شبیه‌سازی‌شده در مرورگر ذخیره یا نمایش داده نمی‌شود.</span>
        </div>`;
    }
    if (state.authError) {
      return `
        <div class="notice-bar notice-bar--error pg-banner" role="alert">
          <strong>دسترسی محدود:</strong>
          <span>${escapeHTML(state.authError)}</span>
        </div>`;
    }
    if (state.errorMessage) {
      return `<div class="notice-bar notice-bar--error pg-banner" role="alert">${escapeHTML(state.errorMessage)}</div>`;
    }
    return '';
  }

  function renderDashboardTab() {
    const ov = state.overview;
    const stateKey = state.backendUnavailable ? 'not_configured' : (ov?.connectionState || 'not_configured');
    const stMeta = CONNECTION_STATE_META[stateKey] || CONNECTION_STATE_META.not_configured;
    const c = ov?.counts || null;

    return `
      <div class="panel lc-state-card">
        <div class="lc-state-head">
          <div>
            <div class="lc-state-title-row">
              <span class="pg-chip pg-chip--${stMeta.tone}">${escapeHTML(stMeta.label)}</span>
              <span class="mono text-muted" dir="ltr" style="font-size:0.78rem;">API ${escapeHTML(ov?.apiVersion || 'v1')}</span>
            </div>
            <p class="text-muted" style="margin:0.45rem 0 0;font-size:0.84rem;">${escapeHTML(stMeta.desc)}</p>
          </div>
          <button type="button" class="btn btn-secondary btn-sm" id="lc-refresh-btn">${ICONS.refresh}<span>بروزرسانی وضعیت</span></button>
        </div>
      </div>

      <div class="kpi-grid lc-kpi-grid">
        <div class="kpi-card">
          <div class="kpi-label">وضعیت فعال‌سازی</div>
          <div class="kpi-value" style="font-size:1.1rem;">${ov ? (ov.isEnabled ? 'فعال' : 'غیرفعال') : 'متصل نیست'}</div>
          <div class="kpi-sub">ذخیره‌سازی فقط روی سرور</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">دستگاه‌های ثبت‌شده / فعال</div>
          <div class="kpi-value">${c ? `${toPersianDigits(c.registeredDevices)} / ${toPersianDigits(c.activeDevices)}` : '—'}</div>
          <div class="kpi-sub">${c ? `${toPersianDigits(c.onlineDevices)} دستگاه متصل در لحظه` : 'در انتظار اتصال بک‌اند'}</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">آخرین همگام‌سازی موفق</div>
          <div class="kpi-value" style="font-size:0.95rem;">${ov?.lastSuccessAt ? escapeHTML(fmtDate(ov.lastSuccessAt)) : 'ثبت نشده'}</div>
          <div class="kpi-sub">آخرین خطا: ${ov?.lastFailureAt ? escapeHTML(fmtDate(ov.lastFailureAt)) : '—'}</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">وظایف در صف / ناموفق</div>
          <div class="kpi-value">${c ? `${toPersianDigits(c.pendingJobs)} / ${toPersianDigits(c.failedJobs)}` : '—'}</div>
          <div class="kpi-sub">${c ? `${toPersianDigits(c.openConflicts)} تعارض باز برای بررسی` : '—'}</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">سفارش‌های همگام‌سازی‌شده</div>
          <div class="kpi-value">${c ? toPersianDigits(c.syncedOrders) : '—'}</div>
          <div class="kpi-sub">مرجع پرداخت: فقط دِناوند</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">محصولات / رکوردهای موجودی</div>
          <div class="kpi-value">${c ? `${toPersianDigits(c.syncedProducts)} / ${toPersianDigits(c.syncedInventoryRecords)}` : '—'}</div>
          <div class="kpi-sub">مرجع قیمت فروش: فقط دِناوند</div>
        </div>
      </div>

      <div class="panel">
        <div class="dm-panel-head">
          <h3>فعالیت‌های اخیر اتصال</h3>
          <button type="button" class="btn btn-ghost btn-sm" data-lc-goto="logs">مشاهده همه گزارش‌ها</button>
        </div>
        ${ov?.recentActivity?.length ? `
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>زمان</th><th>رویداد</th><th>نتیجه</th><th>دستگاه</th><th>شرح</th></tr></thead>
              <tbody>
                ${ov.recentActivity.map((item) => {
                  const rm = LOG_RESULT_META[item.result] || { label: item.result, tone: 'muted' };
                  return `<tr>
                    <td class="tabular" style="white-space:nowrap;">${escapeHTML(fmtDate(item.createdAt))}</td>
                    <td class="mono" dir="ltr">${escapeHTML(item.eventType)}</td>
                    <td><span class="pg-chip pg-chip--${rm.tone}">${escapeHTML(rm.label)}</span></td>
                    <td>${escapeHTML(item.deviceName || item.deviceUid || 'سیستم')}</td>
                    <td>${escapeHTML(item.message)}</td>
                  </tr>`;
                }).join('')}
              </tbody>
            </table>
          </div>` : `<div class="lc-empty">هنوز هیچ رویداد یا ارتباط واقعی با LaserCalc ثبت نشده است.</div>`}
      </div>`;
  }

  function renderDevicesTab() {
    const canPair = !state.backendUnavailable && !state.authError;
    return `
      <div class="panel saa-card-stack">
        <div class="dm-panel-head" style="margin-bottom:0;">
          <div>
            <h3>جفت‌سازی امن دستگاه جدید</h3>
            <p class="text-muted pg-subtext">کد جفت‌سازی موقت و یک‌بارمصرف ایجاد کنید. این کد فقط یک‌بار نمایش داده می‌شود و روی سرور به‌صورت هش نگهداری می‌گردد.</p>
          </div>
          <button type="button" class="btn btn-primary btn-sm" id="lc-new-pair-btn" ${canPair ? '' : 'disabled'}>${ICONS.plus}<span>ایجاد کد جفت‌سازی</span></button>
        </div>
        ${state.activePairingCodes.length ? `
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>پیش‌نمایش کد</th><th>نام دستگاه مقصد</th><th>انقضا</th></tr></thead>
              <tbody>
                ${state.activePairingCodes.map((pc) => `
                  <tr>
                    <td class="mono" dir="ltr">${escapeHTML(pc.codeHint)}</td>
                    <td>${escapeHTML(pc.intendedDeviceName)}</td>
                    <td class="tabular">${escapeHTML(fmtDate(pc.expiresAt))}</td>
                  </tr>`).join('')}
              </tbody>
            </table>
          </div>` : ''}
      </div>

      <div class="panel">
        <div class="dm-panel-head">
          <h3>دستگاه‌های ثبت‌شده LaserCalc</h3>
          <button type="button" class="btn btn-secondary btn-sm" id="lc-refresh-btn">${ICONS.refresh}<span>بروزرسانی</span></button>
        </div>
        ${state.devices.length ? `
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>نام / شناسه دستگاه</th><th>نسخه</th><th>آخرین اتصال</th><th>وضعیت</th><th>سلامت همگام‌سازی</th><th>عملیات</th></tr></thead>
              <tbody>
                ${state.devices.map((d) => {
                  const sm = DEVICE_STATUS_META[d.status] || { label: d.status, tone: 'muted' };
                  return `<tr>
                    <td>
                      <strong>${escapeHTML(d.deviceName)}</strong>
                      <div class="mono text-muted" dir="ltr" style="font-size:0.72rem;">${escapeHTML(d.deviceUid)}</div>
                    </td>
                    <td class="mono" dir="ltr">${escapeHTML(d.appVersion || '—')}</td>
                    <td class="tabular">${d.lastSeenAt ? escapeHTML(fmtDate(d.lastSeenAt)) : 'هرگز'}</td>
                    <td><span class="pg-chip pg-chip--${sm.tone}">${escapeHTML(sm.label)}</span>${d.isCurrentlyOnline ? ` <span class="pg-chip pg-chip--success">آنلاین</span>` : ''}</td>
                    <td style="font-size:0.78rem;">موفق: ${toPersianDigits(d.completedJobs)} · ناموفق: ${toPersianDigits(d.failedJobs)}</td>
                    <td>
                      <div class="dm-row-actions">
                        ${d.status === 'active'
                          ? `<button type="button" class="btn btn-secondary btn-sm" data-lc-dev-status="${d.id}:disabled">غیرفعال</button>`
                          : d.status === 'disabled'
                            ? `<button type="button" class="btn btn-secondary btn-sm" data-lc-dev-status="${d.id}:active">فعال‌سازی</button>`
                            : ''}
                        ${d.status !== 'revoked'
                          ? `<button type="button" class="btn btn-outline btn-sm ha-del-btn" data-lc-dev-revoke="${d.id}" data-lc-dev-name="${escapeHTML(d.deviceName)}">لغو دسترسی</button>`
                          : '<span class="text-muted" style="font-size:0.75rem;">لغوشده</span>'}
                      </div>
                    </td>
                  </tr>`;
                }).join('')}
              </tbody>
            </table>
          </div>` : `<div class="lc-empty">${state.backendUnavailable ? 'برای مشاهده و ثبت دستگاه‌های واقعی، ابتدا بک‌اند PHP/MySQL را متصل کنید.' : 'هنوز هیچ دستگاه LaserCalc جفت‌سازی نشده است.'}</div>`}
      </div>`;
  }

  function renderSyncTab() {
    const s = state.settings;
    const disabledAttr = (!s || state.backendUnavailable || state.authError) ? 'disabled' : '';
    const toggles = [
      ['syncProductsEnabled', 'همگام‌سازی محصولات (مشخصات، دسته‌ها، پیشنهاد بهای تولید)'],
      ['syncOrdersEnabled', 'همگام‌سازی سفارش‌ها'],
      ['syncCustomersEnabled', 'همگام‌سازی مشتریان (فقط فیلدهای حداقلی کارگاه)'],
      ['syncInventoryEnabled', 'همگام‌سازی موجودی و مصرف متریال (با ثبت تغییر صریح)'],
      ['syncProductionStatusEnabled', 'همگام‌سازی وضعیت تولید کارگاه'],
      ['syncFinancialEnabled', 'همگام‌سازی گزارش‌های مالی و هزینه‌های کارگاه'],
      ['syncFilesEnabled', 'انتقال امن فایل‌ها و تصاویر (DXF / PDF / تصویر)']
    ];

    return `
      <div class="panel saa-card-stack">
        <div class="dm-panel-head" style="margin-bottom:0;">
          <h3>کنترل‌های همگام‌سازی</h3>
          <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
            <button type="button" class="btn btn-primary btn-sm" id="lc-sync-now" ${disabledAttr}>همگام‌سازی اکنون</button>
            <button type="button" class="btn btn-secondary btn-sm" id="lc-sync-pause" ${disabledAttr}>${s?.syncPaused ? 'ازسرگیری همگام‌سازی' : 'توقف موقت'}</button>
          </div>
        </div>
        <div class="dm-checklist" style="max-height:none;">
          ${toggles.map(([key, label]) => `
            <label class="dm-check-item">
              <input type="checkbox" data-lc-sync-flag="${key}" ${s?.[key] ? 'checked' : ''} ${disabledAttr} />
              <span><strong>${escapeHTML(label)}</strong></span>
            </label>`).join('')}
        </div>
        <div class="form-grid">
          <div class="field">
            <label class="check-label"><input type="checkbox" id="lc-sync-auto" ${s?.syncAutoEnabled ? 'checked' : ''} ${disabledAttr} /><span>فعال‌سازی همگام‌سازی خودکار (Polling)</span></label>
          </div>
          <div class="field">
            <label for="lc-sync-interval">بازه بررسی دوره‌ای (دقیقه)</label>
            <input id="lc-sync-interval" type="number" min="1" max="1440" class="input mono" value="${escapeHTML(String(s?.syncIntervalMinutes ?? 15))}" ${disabledAttr} />
          </div>
          <div class="span-2">
            <button type="button" class="btn btn-primary btn-sm" id="lc-save-sync-btn" ${disabledAttr}>ذخیره تنظیمات همگام‌سازی</button>
          </div>
        </div>
      </div>

      <div class="panel saa-card-stack">
        <h3 style="font-size:1rem;margin:0;">سیاست مرجع داده و حل تعارض</h3>
        <div class="notice-bar" style="font-size:0.8rem;">
          قیمت فروش وب‌سایت، انتشار محصول، وضعیت پرداخت، بازپرداخت و رمز عبور مشتریان همواره منحصراً تحت کنترل <strong>دِناوند</strong> هستند و توسط LaserCalc بازنویسی نمی‌شوند.
        </div>
        <div class="table-wrap">
          <table class="table">
            <thead><tr><th>قلم داده</th><th>مرجع مجاز</th></tr></thead>
            <tbody>
              ${Object.entries(POLICY_LABELS).map(([key, label]) => {
                const locked = LOCKED_DENAVAND_POLICY_KEYS.includes(key);
                const val = s?.conflictPolicies?.[key] || (locked ? 'denavand_wins' : 'manual_review');
                const valLabel = val === 'denavand_wins' ? 'فقط دِناوند (قفل‌شده)' : val === 'lasercalc_wins' ? 'LaserCalc' : 'بررسی دستی مدیر';
                return `<tr>
                  <td>${escapeHTML(label)}</td>
                  <td><span class="pg-chip pg-chip--${locked ? 'primary' : 'muted'}">${escapeHTML(valLabel)}</span></td>
                </tr>`;
              }).join('')}
            </tbody>
          </table>
        </div>
      </div>

      ${state.conflicts.length ? `
        <div class="panel">
          <h3 style="font-size:1rem;margin-bottom:0.75rem;">تعارض‌های باز نیازمند بررسی مدیر</h3>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>موجودیت</th><th>فیلد</th><th>زمان</th><th>تعیین تکلیف</th></tr></thead>
              <tbody>
                ${state.conflicts.map((cf) => `
                  <tr>
                    <td>${escapeHTML(cf.entityType)} · <span class="mono">${escapeHTML(cf.entityId)}</span></td>
                    <td class="mono" dir="ltr">${escapeHTML(cf.fieldName)}</td>
                    <td class="tabular">${escapeHTML(fmtDate(cf.createdAt))}</td>
                    <td>
                      <div class="dm-row-actions">
                        <button type="button" class="btn btn-secondary btn-sm" data-lc-conflict="${cf.id}:resolved_denavand">حفظ دِناوند</button>
                        ${!LOCKED_DENAVAND_POLICY_KEYS.includes(cf.fieldName)
                          ? `<button type="button" class="btn btn-secondary btn-sm" data-lc-conflict="${cf.id}:resolved_lasercalc">پذیرش LaserCalc</button>`
                          : ''}
                        <button type="button" class="btn btn-ghost btn-sm" data-lc-conflict="${cf.id}:dismissed">بستن</button>
                      </div>
                    </td>
                  </tr>`).join('')}
              </tbody>
            </table>
          </div>
        </div>` : ''}

      <div class="panel">
        <h3 style="font-size:1rem;margin-bottom:0.75rem;">تاریخچه صف همگام‌سازی</h3>
        ${state.jobs.length ? `
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>شناسه</th><th>منبع</th><th>وضعیت</th><th>پردازش / خطا</th><th>زمان</th><th>عملیات</th></tr></thead>
              <tbody>
                ${state.jobs.map((j) => {
                  const jm = JOB_STATUS_META[j.status] || { label: j.status, tone: 'muted' };
                  return `<tr>
                    <td class="mono" dir="ltr">${escapeHTML(j.jobUid)}</td>
                    <td>${escapeHTML(RESOURCE_LABELS[j.resourceType] || j.resourceType)}</td>
                    <td><span class="pg-chip pg-chip--${jm.tone}">${escapeHTML(jm.label)}</span></td>
                    <td class="tabular">${toPersianDigits(j.recordsProcessed)} / ${toPersianDigits(j.recordsFailed)}</td>
                    <td class="tabular">${escapeHTML(fmtDate(j.createdAt))}</td>
                    <td>${(j.status === 'failed' || j.status === 'partial') ? `<button type="button" class="btn btn-secondary btn-sm" data-lc-retry="${j.id}">تلاش مجدد</button>` : '—'}</td>
                  </tr>`;
                }).join('')}
              </tbody>
            </table>
          </div>` : `<div class="lc-empty">هیچ وظیفه همگام‌سازی ثبت نشده است.</div>`}
      </div>

      ${state.financials ? `
        <div class="panel">
          <h3 style="font-size:1rem;margin-bottom:0.75rem;">خلاصه مالی یکپارچه (دِناوند / کارگاه)</h3>
          <div class="kpi-grid lc-kpi-grid">
            <div class="kpi-card">
              <div class="kpi-label">هزینه تولید ثبت‌شده (LaserCalc)</div>
              <div class="kpi-value" style="font-size:1.05rem;">${formatToman(state.financials.workshopCosts?.productionCostToman || 0)}</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">مصرف متریال (LaserCalc)</div>
              <div class="kpi-value" style="font-size:1.05rem;">${formatToman(state.financials.workshopCosts?.materialCostToman || 0)}</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">سایر هزینه‌های کارگاه</div>
              <div class="kpi-value" style="font-size:1.05rem;">${formatToman(state.financials.workshopCosts?.workshopExpenseToman || 0)}</div>
            </div>
          </div>
        </div>` : ''}`;
  }

  function renderInventoryTab() {
    const owner = getAuthSession().user?.role === 'owner';
    return `
      <div class="panel">
        <div class="dm-panel-head"><div><h3>درخواست‌های تغییر موجودی</h3><p class="text-muted pg-subtext">تمام تغییرات ورودی از LaserCalc ابتدا در وضعیت بررسی باقی می‌مانند؛ هیچ تغییر موجودی بدون تأیید مدیر اعمال نمی‌شود.</p></div><button type="button" class="btn btn-secondary btn-sm" id="lc-inventory-refresh">بروزرسانی</button></div>
        ${state.inventoryAdjustments.length ? `
          <div class="table-wrap"><table class="table"><thead><tr><th>موجودیت</th><th>مقدار تغییر</th><th>دلیل</th><th>دستگاه</th><th>زمان</th><th>عملیات</th></tr></thead><tbody>
          ${state.inventoryAdjustments.map((a)=>`<tr>
            <td><strong>${escapeHTML(a.entityRef)}</strong><small class="text-muted" style="display:block;">${a.entityKind==='product'?'محصول':'متریال'}</small></td>
            <td class="tabular">${a.quantityDelta>0?'+':''}${toPersianDigits(a.quantityDelta)} ${escapeHTML(a.unit)}</td>
            <td>${escapeHTML(a.reason)}</td><td>${escapeHTML(a.deviceName||String(a.deviceId))}</td><td class="tabular">${escapeHTML(fmtDate(a.createdAt))}</td>
            <td>${owner?`<div style="display:flex;gap:.35rem;flex-wrap:wrap;">${a.entityKind==='product'?'<button type="button" class="btn btn-primary btn-sm" data-lc-inventory-review="'+a.id+':apply">اعمال</button>':''}<button type="button" class="btn btn-secondary btn-sm" data-lc-inventory-review="${a.id}:reject">رد</button></div>`:'فقط مشاهده'}</td>
          </tr>`).join('')}</tbody></table></div>
        ` : '<div class="lc-empty">درخواست معلقی برای تغییر موجودی وجود ندارد.</div>'}
      </div>`;
  }

  function renderCostProposalsTab() {
    const owner = getAuthSession().user?.role === 'owner';
    return `
      <div class="panel">
        <div class="dm-panel-head"><div><h3>پیشنهادهای هزینه تولید</h3><p class="text-muted pg-subtext">پیشنهادهای هزینه فقط برای بازبینی ثبت می‌شوند؛ هیچ‌کدام قیمت فروش DENAVAND را تغییر نمی‌دهند.</p></div><button type="button" class="btn btn-secondary btn-sm" id="lc-costs-refresh">بروزرسانی</button></div>
        ${state.costProposals.length ? `
          <div class="table-wrap"><table class="table"><thead><tr><th>محصول</th><th>هزینه تولید</th><th>هزینه متریال</th><th>دستمزد</th><th>قیمت پیشنهادی</th><th>دستگاه / زمان</th><th>عملیات</th></tr></thead><tbody>
          ${state.costProposals.map((p)=>`<tr>
            <td><strong>${escapeHTML(p.productTitle||p.productId)}</strong><small class="text-muted" style="display:block;">${escapeHTML(p.productId)}</small></td>
            <td class="tabular">${p.productionCostToman===null?'—':formatToman(p.productionCostToman)}</td>
            <td class="tabular">${p.materialCostToman===null?'—':formatToman(p.materialCostToman)}</td>
            <td class="tabular">${p.laborCostToman===null?'—':formatToman(p.laborCostToman)}</td>
            <td class="tabular">${p.suggestedPriceToman===null?'—':formatToman(p.suggestedPriceToman)}</td>
            <td>${escapeHTML(p.deviceName||String(p.deviceId))}<small class="text-muted" style="display:block;">${escapeHTML(fmtDate(p.createdAt))}</small></td>
            <td>${owner?`<div style="display:flex;gap:.35rem;"><button type="button" class="btn btn-primary btn-sm" data-lc-cost-review="${p.id}:reviewed">بررسی شد</button><button type="button" class="btn btn-secondary btn-sm" data-lc-cost-review="${p.id}:archived">بایگانی</button></div>`:'فقط مشاهده'}</td>
          </tr>`).join('')}</tbody></table></div>
        ` : '<div class="lc-empty">پیشنهاد هزینه معلقی برای بررسی وجود ندارد.</div>'}
      </div>`;
  }

  function renderLogsTab() {
    const totalPages = Math.max(1, Math.ceil(state.logs.total / state.logs.perPage));
    return `
      <div class="panel saa-card-stack">
        <div class="dm-filter-row">
          <input type="search" id="lc-log-q" class="input" placeholder="جستجو در پیام، رویداد یا شناسه..." value="${escapeHTML(state.logFilters.q)}" />
          <select id="lc-log-result" class="select">
            <option value="">همه نتایج</option>
            <option value="success" ${state.logFilters.result === 'success' ? 'selected' : ''}>موفق</option>
            <option value="warning" ${state.logFilters.result === 'warning' ? 'selected' : ''}>هشدار</option>
            <option value="failure" ${state.logFilters.result === 'failure' ? 'selected' : ''}>ناموفق</option>
            <option value="blocked" ${state.logFilters.result === 'blocked' ? 'selected' : ''}>مسدودشده</option>
          </select>
          <select id="lc-log-severity" class="select">
            <option value="">همه سطوح</option>
            <option value="info" ${state.logFilters.severity === 'info' ? 'selected' : ''}>اطلاع</option>
            <option value="warning" ${state.logFilters.severity === 'warning' ? 'selected' : ''}>هشدار</option>
            <option value="error" ${state.logFilters.severity === 'error' ? 'selected' : ''}>خطا</option>
            <option value="security" ${state.logFilters.severity === 'security' ? 'selected' : ''}>امنیتی</option>
          </select>
          <button type="button" class="btn btn-primary btn-sm" id="lc-log-apply">اعمال فیلتر</button>
        </div>

        ${state.logs.items.length ? `
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>زمان</th><th>رویداد</th><th>نتیجه</th><th>دستگاه / عامل</th><th>شناسه مرتبط</th><th>توضیح امن</th></tr></thead>
              <tbody>
                ${state.logs.items.map((item) => {
                  const rm = LOG_RESULT_META[item.result] || { label: item.result, tone: 'muted' };
                  return `<tr>
                    <td class="tabular" style="white-space:nowrap;">${escapeHTML(fmtDate(item.createdAt))}</td>
                    <td class="mono" dir="ltr">${escapeHTML(item.eventType)}</td>
                    <td><span class="pg-chip pg-chip--${rm.tone}">${escapeHTML(rm.label)}</span></td>
                    <td>${escapeHTML(item.deviceName || item.actorType)}</td>
                    <td class="mono" dir="ltr">${escapeHTML(item.relatedEntityId || '—')}</td>
                    <td>${escapeHTML(item.message)}</td>
                  </tr>`;
                }).join('')}
              </tbody>
            </table>
          </div>
          <div class="lc-pagination">
            <button type="button" class="btn btn-secondary btn-sm" id="lc-log-prev" ${state.logs.page <= 1 ? 'disabled' : ''}>قبلی</button>
            <span class="text-muted" style="font-size:0.82rem;">صفحه ${toPersianDigits(state.logs.page)} از ${toPersianDigits(totalPages)} (${toPersianDigits(state.logs.total)} رویداد)</span>
            <button type="button" class="btn btn-secondary btn-sm" id="lc-log-next" ${state.logs.page >= totalPages ? 'disabled' : ''}>بعدی</button>
          </div>` : `<div class="lc-empty">${state.backendUnavailable ? 'گزارش فعالیت‌ها پس از اتصال به سرور PHP/MySQL نمایش داده می‌شود.' : 'رویدادی مطابق فیلترها یافت نشد.'}</div>`}
      </div>`;
  }

  function renderConfigTab() {
    const s = state.settings;
    const disabledAttr = (!s || state.backendUnavailable || state.authError) ? 'disabled' : '';
    return `
      <div class="panel saa-card-stack">
        <h3 style="font-size:1rem;margin:0;">پیکربندی سرور و API</h3>
        <div class="form-grid">
          <div class="field span-2">
            <label>آدرس پایه API نسخه ۱ (HTTPS)</label>
            <div style="display:flex;gap:0.5rem;">
              <input class="input mono" dir="ltr" readonly value="${escapeHTML(state.apiEndpoint)}" />
              <button type="button" class="btn btn-secondary btn-sm" id="lc-copy-endpoint">${ICONS.copy}<span>کپی</span></button>
            </div>
          </div>
          <div class="field span-2">
            <label class="check-label"><input type="checkbox" id="lc-cfg-enabled" ${s?.isEnabled ? 'checked' : ''} ${disabledAttr} /><span>فعال‌سازی کلی اتصال LaserCalc</span></label>
          </div>
          <div class="field">
            <label for="lc-cfg-reg-policy">سیاست ثبت دستگاه جدید</label>
            <select id="lc-cfg-reg-policy" class="select" ${disabledAttr}>
              <option value="pairing_code_only" ${s?.registrationPolicy !== 'disabled' ? 'selected' : ''}>فقط با کد جفت‌سازی موقت</option>
              <option value="disabled" ${s?.registrationPolicy === 'disabled' ? 'selected' : ''}>ثبت دستگاه جدید مسدود باشد</option>
            </select>
          </div>
          <div class="field">
            <label for="lc-cfg-pair-ttl">مدت اعتبار کد جفت‌سازی (دقیقه)</label>
            <input id="lc-cfg-pair-ttl" type="number" min="2" max="30" class="input mono" value="${escapeHTML(String(s?.pairingCodeTtlMinutes ?? 10))}" ${disabledAttr} />
          </div>
          <div class="field">
            <label for="lc-cfg-file-mb">حداکثر حجم فایل (مگابایت)</label>
            <input id="lc-cfg-file-mb" type="number" min="1" max="50" class="input mono" value="${escapeHTML(String(s?.maxFileSizeMb ?? 15))}" ${disabledAttr} />
          </div>
          <div class="field">
            <label for="lc-cfg-retention">نگهداری گزارش‌ها (روز)</label>
            <input id="lc-cfg-retention" type="number" min="7" max="730" class="input mono" value="${escapeHTML(String(s?.logRetentionDays ?? 90))}" ${disabledAttr} />
          </div>
          <div class="span-2">
            <button type="button" class="btn btn-primary btn-sm" id="lc-save-cfg-btn" ${disabledAttr}>${state.savingSettings ? 'در حال ذخیره...' : 'ذخیره پیکربندی سرور'}</button>
          </div>
        </div>
      </div>

      <div class="panel">
        <h3 style="font-size:1rem;margin-bottom:0.7rem;">راهنمای استقرار و عیب‌یابی اتصال</h3>
        <div class="lc-diag-list">
          <div><strong>محیط سرور:</strong> PHP 8.2+ با MySQL/MariaDB روی هاست اشتراکی (بدون نیاز به Node.js، Docker یا Composer)</div>
          <div><strong>اسکیمای پایگاه‌داده:</strong> <code class="mono" dir="ltr">/backend/database/004_lasercalc_integration.sql</code></div>
          <div><strong>متغیرهای امنیتی سرور:</strong> <code class="mono" dir="ltr">DENAVAND_LASERCALC_TOKEN_PEPPER</code> و <code class="mono" dir="ltr">DENAVAND_LASERCALC_STORAGE_DIR</code> (فقط سمت سرور)</div>
          <div><strong>مستندات فنی API:</strong> <code class="mono" dir="ltr">/docs/LASERCALC_INTEGRATION.md</code></div>
        </div>
      </div>`;
  }

  function render() {
    const body = state.loading
      ? `<div class="panel lc-empty">در حال دریافت اطلاعات واقعی از سرور...</div>`
      : state.tab === 'devices'
        ? renderDevicesTab()
        : state.tab === 'sync'
          ? renderSyncTab()
          : state.tab === 'inventory'
          ? renderInventoryTab()
          : state.tab === 'costs'
            ? renderCostProposalsTab()
            : state.tab === 'logs'
              ? renderLogsTab()
            : state.tab === 'config'
              ? renderConfigTab()
              : renderDashboardTab();

    el.innerHTML = `
      <div class="saa-shell">
        <div class="pg-toolbar">
          <div>
            <h2 style="font-size:1.15rem;margin:0 0 0.2rem;">اتصال به LaserCalc</h2>
            <p class="text-muted pg-subtext">مدیریت ارتباط امن، جفت‌سازی دستگاه‌ها، همگام‌سازی سفارش/موجودی و گزارش فعالیت‌های کارگاه دِناوند.</p>
          </div>
          <span class="pg-chip pg-chip--muted mono" dir="ltr">/api/v1/lasercalc</span>
        </div>

        ${renderStatusBanner()}

        <div class="dm-tabs">
          <button type="button" class="dm-tab ${state.tab === 'dashboard' ? 'active' : ''}" data-lc-tab="dashboard">${ICONS.grid}<span>داشبورد اتصال</span></button>
          <button type="button" class="dm-tab ${state.tab === 'devices' ? 'active' : ''}" data-lc-tab="devices">${ICONS.monitor}<span>مدیریت دستگاه‌ها</span></button>
          <button type="button" class="dm-tab ${state.tab === 'sync' ? 'active' : ''}" data-lc-tab="sync">${ICONS.refresh}<span>تنظیمات همگام‌سازی</span></button>
          <button type="button" class="dm-tab ${state.tab === 'inventory' ? 'active' : ''}" data-lc-tab="inventory"><span>بررسی موجودی</span></button>
          <button type="button" class="dm-tab ${state.tab === 'costs' ? 'active' : ''}" data-lc-tab="costs"><span>هزینه‌های تولید</span></button>
          <button type="button" class="dm-tab ${state.tab === 'logs' ? 'active' : ''}" data-lc-tab="logs">${ICONS.fileText}<span>گزارش فعالیت‌ها</span></button>
          <button type="button" class="dm-tab ${state.tab === 'config' ? 'active' : ''}" data-lc-tab="config">${ICONS.settings}<span>پیکربندی</span></button>
        </div>

        ${body}
      </div>`;

    bindEvents();
  }

  function bindEvents() {
    el.querySelectorAll('[data-lc-tab]').forEach((btn) =>
      btn.addEventListener('click', () => {
        state.tab = btn.dataset.lcTab;
        loadTabData(state.tab);
      })
    );
    el.querySelectorAll('[data-lc-goto]').forEach((btn) =>
      btn.addEventListener('click', () => {
        state.tab = btn.dataset.lcGoto;
        loadTabData(state.tab);
      })
    );
    el.querySelector('#lc-refresh-btn')?.addEventListener('click', () => loadTabData(state.tab));

    el.querySelector('#lc-copy-endpoint')?.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(state.apiEndpoint);
        showToast('آدرس API کپی شد.', 'success');
      } catch {
        showToast('امکان کپی خودکار وجود نداشت.', 'info');
      }
    });

    // Pairing code creation modal
    el.querySelector('#lc-new-pair-btn')?.addEventListener('click', () => {
      if (!openAdminModal) return;
      openAdminModal(`
        <h3 style="margin-bottom:0.75rem;">ایجاد کد جفت‌سازی موقت</h3>
        <form id="lc-pair-form" class="saa-card-stack">
          <div class="field">
            <label for="lc-pair-name">نام دستگاه کارگاه</label>
            <input id="lc-pair-name" class="input" required placeholder="مثال: سیستم برش لیزر کارگاه مرکزی" />
          </div>
          <div style="display:flex;gap:0.5rem;justify-content:flex-end;">
            <button type="button" class="btn btn-secondary btn-sm" id="lc-pair-cancel">انصراف</button>
            <button type="submit" class="btn btn-primary btn-sm">تولید کد</button>
          </div>
        </form>
        <div id="lc-pair-result" style="margin-top:0.85rem;"></div>`);

      document.getElementById('lc-pair-cancel')?.addEventListener('click', () => closeAdminModal?.());
      document.getElementById('lc-pair-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const name = document.getElementById('lc-pair-name')?.value?.trim() || '';
        const res = await createLaserCalcPairingCode(name);
        const target = document.getElementById('lc-pair-result');
        if (!res.ok) {
          if (target) target.innerHTML = `<div class="notice-bar notice-bar--error">${escapeHTML(res.message)}</div>`;
          return;
        }
        const p = res.data?.pairing;
        if (target && p?.pairingCode) {
          target.innerHTML = `
            <div class="notice-bar" style="display:flex;flex-direction:column;gap:0.4rem;">
              <strong>این کد فقط یک‌بار نمایش داده می‌شود:</strong>
              <div class="mono" dir="ltr" style="font-size:1.25rem;letter-spacing:0.12em;">${escapeHTML(p.pairingCode)}</div>
              <small class="text-muted">انقضا: ${escapeHTML(fmtDate(p.expiresAt))} · پس از جفت‌سازی فوراً باطل می‌شود.</small>
            </div>`;
        }
        loadTabData('devices');
      });
    });

    // Device disable / enable / revoke
    el.querySelectorAll('[data-lc-dev-status]').forEach((btn) =>
      btn.addEventListener('click', async () => {
        const [id, status] = btn.dataset.lcDevStatus.split(':');
        const res = await updateLaserCalcDeviceStatus(Number(id), status);
        showToast(res.ok ? 'وضعیت دستگاه به‌روزرسانی شد.' : res.message, res.ok ? 'success' : 'error');
        if (res.ok) loadTabData('devices');
      })
    );
    el.querySelectorAll('[data-lc-dev-revoke]').forEach((btn) =>
      btn.addEventListener('click', () => {
        const id = Number(btn.dataset.lcDevRevoke);
        const name = btn.dataset.lcDevName || '';
        if (!openAdminModal) return;
        openAdminModal(`
          <h3 style="margin-bottom:0.6rem;">تأیید لغو دسترسی دستگاه</h3>
          <p style="font-size:0.88rem;line-height:1.7;">آیا از لغو دائمی دسترسی دستگاه <strong>${escapeHTML(name)}</strong> مطمئن هستید؟ تمامی توکن‌های فعال آن بلافاصله باطل خواهند شد.</p>
          <div style="display:flex;gap:0.5rem;justify-content:flex-end;margin-top:1rem;">
            <button type="button" class="btn btn-secondary btn-sm" id="lc-rev-cancel">انصراف</button>
            <button type="button" class="btn btn-primary btn-sm" id="lc-rev-confirm">لغو فوری دسترسی</button>
          </div>`);
        document.getElementById('lc-rev-cancel')?.addEventListener('click', () => closeAdminModal?.());
        document.getElementById('lc-rev-confirm')?.addEventListener('click', async () => {
          const res = await updateLaserCalcDeviceStatus(id, 'revoked', 'لغو دستی توسط مدیر');
          closeAdminModal?.();
          showToast(res.ok ? 'دسترسی دستگاه لغو شد.' : res.message, res.ok ? 'success' : 'error');
          if (res.ok) loadTabData('devices');
        });
      })
    );

    el.querySelector('#lc-inventory-refresh')?.addEventListener('click', () => loadTabData('inventory'));
    el.querySelectorAll('[data-lc-inventory-review]').forEach((button) => button.addEventListener('click', async () => {
      const [id, decision] = button.dataset.lcInventoryReview.split(':');
      button.disabled = true;
      const res = await reviewLaserCalcInventoryAdjustment(Number(id), decision);
      showToast(res.ok ? (decision === 'apply' ? 'تغییر موجودی محصول اعمال شد.' : 'درخواست تغییر موجودی رد شد.') : res.message, res.ok ? 'success' : 'error');
      if (res.ok) loadTabData('inventory'); else button.disabled = false;
    }));
    el.querySelector('#lc-costs-refresh')?.addEventListener('click', () => loadTabData('costs'));
    el.querySelectorAll('[data-lc-cost-review]').forEach((button) => button.addEventListener('click', async () => {
      const [id, decision] = button.dataset.lcCostReview.split(':');
      button.disabled = true;
      const res = await reviewLaserCalcCostProposal(Number(id), decision);
      showToast(res.ok ? 'پیشنهاد هزینه بررسی و ثبت شد؛ قیمت فروش تغییر نکرد.' : res.message, res.ok ? 'success' : 'error');
      if (res.ok) loadTabData('costs'); else button.disabled = false;
    }));

    // Sync controls
    el.querySelector('#lc-sync-now')?.addEventListener('click', async () => {
      const res = await triggerLaserCalcSync({ resourceType: 'full', direction: 'bidirectional' });
      showToast(res.ok ? 'درخواست همگام‌سازی در صف سرور ثبت شد.' : res.message, res.ok ? 'success' : 'error');
      if (res.ok) loadTabData('sync');
    });
    el.querySelector('#lc-sync-pause')?.addEventListener('click', async () => {
      const nextPaused = !state.settings?.syncPaused;
      const res = await setLaserCalcSyncPaused(nextPaused);
      showToast(res.ok ? (nextPaused ? 'همگام‌سازی متوقف شد.' : 'همگام‌سازی از سر گرفته شد.') : res.message, res.ok ? 'success' : 'error');
      if (res.ok) loadTabData('sync');
    });
    el.querySelector('#lc-save-sync-btn')?.addEventListener('click', async () => {
      const payload = {
        syncAutoEnabled: !!el.querySelector('#lc-sync-auto')?.checked,
        syncIntervalMinutes: Number(el.querySelector('#lc-sync-interval')?.value || 15)
      };
      el.querySelectorAll('[data-lc-sync-flag]').forEach((cb) => {
        payload[cb.dataset.lcSyncFlag] = cb.checked;
      });
      const res = await saveLaserCalcSettings(payload);
      showToast(res.ok ? 'تنظیمات همگام‌سازی ذخیره شد.' : res.message, res.ok ? 'success' : 'error');
      if (res.ok) loadTabData('sync');
    });
    el.querySelectorAll('[data-lc-retry]').forEach((btn) =>
      btn.addEventListener('click', async () => {
        const res = await retryLaserCalcSyncJob(Number(btn.dataset.lcRetry));
        showToast(res.ok ? 'وظیفه مجدداً در صف قرار گرفت.' : res.message, res.ok ? 'success' : 'error');
        if (res.ok) loadTabData('sync');
      })
    );
    el.querySelectorAll('[data-lc-conflict]').forEach((btn) =>
      btn.addEventListener('click', async () => {
        const [id, resolution] = btn.dataset.lcConflict.split(':');
        const res = await resolveLaserCalcConflict(Number(id), resolution);
        showToast(res.ok ? 'تعارض تعیین تکلیف شد.' : res.message, res.ok ? 'success' : 'error');
        if (res.ok) loadTabData('sync');
      })
    );

    // Logs filtering & pagination
    el.querySelector('#lc-log-apply')?.addEventListener('click', () => {
      state.logFilters.q = el.querySelector('#lc-log-q')?.value?.trim() || '';
      state.logFilters.result = el.querySelector('#lc-log-result')?.value || '';
      state.logFilters.severity = el.querySelector('#lc-log-severity')?.value || '';
      state.logs.page = 1;
      loadTabData('logs');
    });
    el.querySelector('#lc-log-prev')?.addEventListener('click', () => {
      if (state.logs.page > 1) {
        state.logs.page -= 1;
        loadTabData('logs');
      }
    });
    el.querySelector('#lc-log-next')?.addEventListener('click', () => {
      state.logs.page += 1;
      loadTabData('logs');
    });

    // Config save
    el.querySelector('#lc-save-cfg-btn')?.addEventListener('click', async () => {
      state.savingSettings = true;
      render();
      const res = await saveLaserCalcSettings({
        isEnabled: !!el.querySelector('#lc-cfg-enabled')?.checked,
        registrationPolicy: el.querySelector('#lc-cfg-reg-policy')?.value || 'pairing_code_only',
        pairingCodeTtlMinutes: Number(el.querySelector('#lc-cfg-pair-ttl')?.value || 10),
        maxFileSizeMb: Number(el.querySelector('#lc-cfg-file-mb')?.value || 15),
        logRetentionDays: Number(el.querySelector('#lc-cfg-retention')?.value || 90)
      });
      state.savingSettings = false;
      showToast(res.ok ? 'پیکربندی روی سرور ذخیره شد.' : res.message, res.ok ? 'success' : 'error');
      if (res.ok) loadTabData('config');
      else render();
    });
  }

  loadTabData('dashboard');
}
