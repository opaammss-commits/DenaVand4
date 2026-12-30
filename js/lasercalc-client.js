/**
 * DENAVAND × LaserCalc — Admin API Client (Zero Client Persistence, Zero Secrets)
 *
 * SECURITY & HONESTY GUARANTEES:
 *  - ZERO localStorage / sessionStorage writes for devices, tokens, pairing codes,
 *    sync settings, logs, or financial summaries.
 *  - Static hosting HTML fallbacks are detected honestly as `backendUnavailable: true`.
 *  - Never fakes online devices, pairing codes, sync counts, or saved settings.
 */

export const LASERCALC_API_BASE = '/api/v1/lasercalc';
export const LASERCALC_ADMIN_BASE = '/api/v1/admin/integrations/lasercalc';

export const LASERCALC_ENDPOINTS = {
  overview: `${LASERCALC_ADMIN_BASE}/overview`,
  settings: `${LASERCALC_ADMIN_BASE}/settings`,
  devices: `${LASERCALC_ADMIN_BASE}/devices`,
  pairingCodes: `${LASERCALC_ADMIN_BASE}/pairing-codes`,
  deviceStatus: (id) => `${LASERCALC_ADMIN_BASE}/devices/${encodeURIComponent(String(id))}/status`,
  syncJobs: `${LASERCALC_ADMIN_BASE}/sync/jobs`,
  syncTrigger: `${LASERCALC_ADMIN_BASE}/sync/trigger`,
  syncRetry: (id) => `${LASERCALC_ADMIN_BASE}/sync/jobs/${encodeURIComponent(String(id))}/retry`,
  syncPause: `${LASERCALC_ADMIN_BASE}/sync/pause`,
  syncResume: `${LASERCALC_ADMIN_BASE}/sync/resume`,
  conflicts: `${LASERCALC_ADMIN_BASE}/conflicts`,
  resolveConflict: (id) => `${LASERCALC_ADMIN_BASE}/conflicts/${encodeURIComponent(String(id))}/resolve`,
  logs: `${LASERCALC_ADMIN_BASE}/logs`,
  financials: `${LASERCALC_ADMIN_BASE}/financials`
};

export const CONNECTION_STATE_META = {
  not_configured: { label: 'پیکربندی نشده', tone: 'muted', desc: 'اتصال LaserCalc هنوز روی سرور فعال و پیکربندی نشده است.' },
  not_connected: { label: 'متصل نشده', tone: 'warn', desc: 'هنوز هیچ دستگاه LaserCalc فعالی با این فروشگاه متصل نیست.' },
  connected: { label: 'متصل', tone: 'success', desc: 'حداقل یک دستگاه LaserCalc معتبر در بازه اخیر با سرور ارتباط داشته است.' },
  synchronizing: { label: 'در حال همگام‌سازی', tone: 'info', desc: 'وظیفه همگام‌سازی در صف یا در حال اجرا است.' },
  warning: { label: 'هشدار همگام‌سازی', tone: 'warn', desc: 'تعدادی تعارض باز یا وظیفه ناموفق نیازمند بررسی مدیر است.' },
  error: { label: 'خطای اتصال', tone: 'error', desc: 'دستگاه فعالی متصل نیست و خطای همگام‌سازی ثبت شده است.' },
  disabled: { label: 'غیرفعال', tone: 'muted', desc: 'اتصال LaserCalc توسط مدیر غیرفعال شده است.' }
};

export const LOCKED_DENAVAND_POLICY_KEYS = [
  'product_selling_price',
  'product_publication',
  'payment_status',
  'refund_status',
  'customer_credentials'
];

export const POLICY_LABELS = {
  product_selling_price: 'قیمت فروش محصول در وب‌سایت',
  product_publication: 'وضعیت انتشار محصول',
  payment_status: 'وضعیت پرداخت آنلاین',
  refund_status: 'وضعیت بازپرداخت',
  customer_credentials: 'اطلاعات ورود و رمز مشتریان',
  production_progress: 'پیشرفت مراحل تولید کارگاه',
  workshop_expenses: 'هزینه‌های داخلی کارگاه',
  production_cost: 'بهای تمام‌شده تولید',
  product_specs: 'مشخصات فنی محصول',
  inventory_quantity: 'مقدار موجودی کالا'
};

export const RESOURCE_LABELS = {
  full: 'همگام‌سازی کامل',
  products: 'محصولات',
  orders: 'سفارش‌ها',
  customers: 'مشتریان (حداقلی)',
  inventory: 'موجودی و متریال',
  production_status: 'وضعیت تولید',
  financial: 'گزارش‌های مالی',
  files: 'فایل‌ها و تصاویر'
};

async function safeLaserCalcRequest(url, options = {}) {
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

    // Detect static Vite / SPA HTML fallbacks for unmounted /api/v1/* endpoints.
    if (!isJson) {
      if (res.status === 404 || res.status === 405 || res.status === 501 || res.ok) {
        return {
          ok: false,
          backendUnavailable: true,
          status: res.status,
          data: null,
          message: 'بک‌اند PHP و پایگاه‌داده MySQL برای اتصال LaserCalc هنوز روی این محیط فعال نشده‌اند.'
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
        message: data?.message || (
          res.status === 401
            ? 'برای دسترسی به مدیریت اتصال LaserCalc باید با حساب مدیر (و تأیید دو مرحله‌ای پیامکی) وارد شوید.'
            : res.status === 403
              ? 'نقش کاربری شما مجوز انجام این عملیات را ندارد.'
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
      message: 'ارتباط با سرور API برقرار نشد.'
    };
  }
}

export function fetchLaserCalcOverview() {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.overview, { method: 'GET' });
}

export function fetchLaserCalcSettings() {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.settings, { method: 'GET' });
}

export function saveLaserCalcSettings(payload) {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.settings, {
    method: 'PUT',
    body: JSON.stringify(payload)
  });
}

export function fetchLaserCalcDevices() {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.devices, { method: 'GET' });
}

export function createLaserCalcPairingCode(intendedDeviceName) {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.pairingCodes, {
    method: 'POST',
    body: JSON.stringify({ intendedDeviceName })
  });
}

export function updateLaserCalcDeviceStatus(deviceId, status, reason = '') {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.deviceStatus(deviceId), {
    method: 'POST',
    body: JSON.stringify({ status, reason })
  });
}

export function fetchLaserCalcSyncJobs(limit = 30) {
  return safeLaserCalcRequest(`${LASERCALC_ENDPOINTS.syncJobs}?limit=${encodeURIComponent(String(limit))}`, {
    method: 'GET'
  });
}

export function triggerLaserCalcSync(payload) {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.syncTrigger, {
    method: 'POST',
    body: JSON.stringify(payload)
  });
}

export function retryLaserCalcSyncJob(jobId) {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.syncRetry(jobId), { method: 'POST' });
}

export function setLaserCalcSyncPaused(paused) {
  return safeLaserCalcRequest(paused ? LASERCALC_ENDPOINTS.syncPause : LASERCALC_ENDPOINTS.syncResume, {
    method: 'POST'
  });
}

export function fetchLaserCalcConflicts(status = 'open') {
  return safeLaserCalcRequest(`${LASERCALC_ENDPOINTS.conflicts}?status=${encodeURIComponent(String(status))}`, {
    method: 'GET'
  });
}

export function resolveLaserCalcConflict(conflictId, resolution, note = '') {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.resolveConflict(conflictId), {
    method: 'POST',
    body: JSON.stringify({ resolution, note })
  });
}

export function fetchLaserCalcLogs(params = {}) {
  const qs = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== '' && v !== null && v !== undefined) qs.set(k, String(v));
  });
  return safeLaserCalcRequest(`${LASERCALC_ENDPOINTS.logs}?${qs.toString()}`, { method: 'GET' });
}

export function fetchLaserCalcFinancials() {
  return safeLaserCalcRequest(LASERCALC_ENDPOINTS.financials, { method: 'GET' });
}

export async function fetchLaserCalcInventoryAdjustments(status = 'pending_review') {
  return apiRequest(`/api/v1/admin/integrations/lasercalc/inventory/adjustments?status=${encodeURIComponent(status)}`);
}

export async function reviewLaserCalcInventoryAdjustment(id, decision, note = '') {
  return apiRequest(`/api/v1/admin/integrations/lasercalc/inventory/adjustments/${encodeURIComponent(id)}/review`, {
    method: 'POST',
    body: JSON.stringify({ decision, note })
  });
}

export async function fetchLaserCalcCostProposals(status = 'pending') {
  return apiRequest(`/api/v1/admin/integrations/lasercalc/cost-proposals?status=${encodeURIComponent(status)}`);
}

export async function reviewLaserCalcCostProposal(id, decision, note = '') {
  return apiRequest(`/api/v1/admin/integrations/lasercalc/cost-proposals/${encodeURIComponent(id)}/review`, {
    method: 'POST',
    body: JSON.stringify({ decision, note })
  });
}
