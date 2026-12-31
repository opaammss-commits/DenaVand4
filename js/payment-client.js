/**
 * DENAVAND — Payment Gateway API Client (Backend-Ready, Zero Client Secrets)
 *
 * SECURITY GUARANTEES:
 *  - Gateway configurations and merchant credentials are NEVER stored in localStorage or sessionStorage.
 *  - Plaintext API keys, PINs, or passwords are NEVER cached in JS memory after request submission.
 *  - Static hosting HTML fallbacks are explicitly detected as `backendUnavailable: true`.
 *  - Never simulates successful gateway saves, connection tests, or bank payments.
 */

export const PAYMENT_ENDPOINTS = {
  adminList: '/api/admin/payment-gateways',
  adminCreate: '/api/admin/payment-gateways',
  adminUpdate: (id) => `/api/admin/payment-gateways/${encodeURIComponent(String(id))}`,
  adminDelete: (id) => `/api/admin/payment-gateways/${encodeURIComponent(String(id))}`,
  adminTest: (id) => `/api/admin/payment-gateways/${encodeURIComponent(String(id))}/test`,
  checkoutMethods: '/api/checkout/payment-methods',
  checkoutOrder: '/api/checkout/orders',
  checkoutSettings: '/api/checkout/settings',
  checkoutInitiate: '/api/checkout/payment',
  checkoutStatus: '/api/checkout/payment-status',
  callbackPattern: '/api/payment/callback/{provider}'
};

/**
 * Fallback provider catalog metadata (public schema only — NO secrets, NO endpoints).
 * When the PHP backend is connected, the server's `providers` list supersedes this so new
 * Iranian PSP adapters appear automatically without rebuilding the frontend.
 */
export const DEFAULT_PAYMENT_PROVIDERS = [
  {
    key: 'zarinpal',
    name: 'زرین‌پال (Zarinpal)',
    region: 'IR',
    description: 'درگاه پرداخت واسط محبوب ایران — آماده اتصال به API رسمی پس از دریافت مرچنت کد.',
    supportsSandbox: true,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'merchant_id', label: 'کد پذیرنده (Merchant ID)', required: true, secret: true, placeholder: 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx' },
      { name: 'access_token', label: 'توکن دسترسی (اختیاری)', required: false, secret: true, placeholder: 'در صورت نیاز برای سرویس‌های تکمیلی' }
    ]
  },
  {
    key: 'zibal',
    name: 'زیبال (Zibal)',
    region: 'IR',
    description: 'درگاه پرداخت آنلاین زیبال — آماده اتصال سروربه‌سرور به وب‌سرویس رسمی.',
    supportsSandbox: true,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'merchant_id', label: 'شناسه پذیرنده (Merchant)', required: true, secret: true, placeholder: 'zibal / merchant key' }
    ]
  },
  {
    key: 'idpay',
    name: 'آی‌دی‌پی (IDPay)',
    region: 'IR',
    description: 'درگاه پرداخت آی‌دی‌پی با پشتیبانی از محیط آزمایشی (Sandbox).',
    supportsSandbox: true,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'api_key', label: 'کلید API (X-API-KEY)', required: true, secret: true, placeholder: 'کلید دریافتی از پنل پذیرنده' }
    ]
  },
  {
    key: 'saman_sep',
    name: 'سپ / بانک سامان (SEP)',
    region: 'IR',
    description: 'درگاه مستقیم شاپرکی شرکت پرداخت الکترونیک سامان.',
    supportsSandbox: false,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'terminal_id', label: 'شماره ترمینال (Terminal ID)', required: true, secret: false, placeholder: 'شماره پایانه بانکی' },
      { name: 'merchant_code', label: 'کد پذیرنده (اختیاری)', required: false, secret: true, placeholder: 'کد پذیرنده سامان' }
    ]
  },
  {
    key: 'mellat_behpardakht',
    name: 'به‌پرداخت ملت',
    region: 'IR',
    description: 'درگاه مستقیم شاپرکی بانک ملت (Behpardakht Mellat).',
    supportsSandbox: false,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'terminal_id', label: 'شماره ترمینال', required: true, secret: false, placeholder: 'Terminal ID' },
      { name: 'username', label: 'نام کاربری وب‌سرویس', required: true, secret: true, placeholder: 'UserName' },
      { name: 'password', label: 'رمز عبور وب‌سرویس', required: true, secret: true, placeholder: 'UserPassword' }
    ]
  },
  {
    key: 'sadad_melli',
    name: 'سداد / بانک ملی',
    region: 'IR',
    description: 'درگاه مستقیم شاپرکی سداد (بانک ملی ایران).',
    supportsSandbox: false,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'merchant_id', label: 'شماره پذیرنده (Merchant ID)', required: true, secret: true, placeholder: 'Merchant ID' },
      { name: 'terminal_id', label: 'شماره ترمینال (Terminal ID)', required: true, secret: false, placeholder: 'Terminal ID' },
      { name: 'terminal_key', label: 'کلید ترمینال (Terminal Key)', required: true, secret: true, placeholder: 'کلید محرمانه سداد' }
    ]
  },
  {
    key: 'parsian',
    name: 'تجارت الکترونیک پارسیان (PEC)',
    region: 'IR',
    description: 'درگاه مستقیم شاپرکی پارسیان.',
    supportsSandbox: false,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'pin_code', label: 'پین پذیرنده (LoginAccount / PIN)', required: true, secret: true, placeholder: 'PIN محرمانه پارسیان' }
    ]
  },
  {
    key: 'payping',
    name: 'پی‌پینگ (PayPing)',
    region: 'IR',
    description: 'درگاه پرداخت واسط پی‌پینگ — آماده اتصال پس از ثبت توکن.',
    supportsSandbox: false,
    supportsConnectionTest: false,
    credentialFields: [
      { name: 'api_token', label: 'توکن دسترسی (Bearer Token)', required: true, secret: true, placeholder: 'توکن محرمانه پی‌پینگ' }
    ]
  }
];

export const CONNECTION_STATUS_META = {
  unconfigured: { label: 'پیکربندی نشده', tone: 'warn', hint: 'اطلاعات پذیرنده هنوز کامل نشده است.' },
  disconnected: { label: 'متصل نشده', tone: 'warn', hint: 'پیکربندی ثبت شده ولی اتصال زنده تأیید نشده است.' },
  connected: { label: 'متصل و آماده', tone: 'success', hint: 'ارتباط با وب‌سرویس درگاه توسط سرور تأیید شده است.' },
  error: { label: 'خطای اتصال', tone: 'error', hint: 'آخرین بررسی اتصال با خطا مواجه شده است.' }
};

/**
 * Generates a fresh idempotency key for checkout payment initiation.
 */
export function generateIdempotencyKey() {
  if (globalThis.crypto?.randomUUID) return `dnv-${globalThis.crypto.randomUUID()}`;
  if (globalThis.crypto?.getRandomValues) {
    const bytes = new Uint8Array(16);
    globalThis.crypto.getRandomValues(bytes);
    return `dnv-${Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('')}`;
  }
  throw new Error('مرورگر منبع تصادفی امن برای ایجاد شناسه سفارش ندارد.');
}

/**
 * Blocks non-HTTPS or malformed redirect URLs returned before navigating the customer browser.
 */
export function isSafeGatewayRedirectUrl(rawUrl) {
  const value = String(rawUrl || '').trim();
  if (!value) return false;
  try {
    const parsed = new URL(value);
    if (parsed.protocol !== 'https:') return false;
    if (!parsed.hostname || parsed.hostname === 'localhost') return false;
    return true;
  } catch {
    return false;
  }
}

async function safePaymentApi(url, options = {}) {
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

    // Detect static Vite / SPA HTML fallbacks for unmounted /api/* endpoints
    if (!isJson) {
      if (res.status === 404 || res.status === 405 || res.status === 501 || res.ok) {
        return {
          ok: false,
          backendUnavailable: true,
          status: res.status,
          data: null,
          message: 'سرویس سرور درگاه‌های پرداخت هنوز متصل نشده است.'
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
            ? 'برای مدیریت درگاه‌های پرداخت باید با حساب مدیر وارد شوید.'
            : res.status === 403
              ? 'شما دسترسی مجاز برای تغییر درگاه‌های پرداخت را ندارید.'
              : res.status === 501
                ? 'این قابلیت هنوز روی آداپتور سرور پیاده‌سازی نشده است.'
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
      message: 'ارتباط با سرور برقرار نشد. وضعیت اتصال بک‌اند PHP را بررسی کنید.'
    };
  }
}

export async function fetchAdminPaymentGateways() {
  const res = await safePaymentApi(PAYMENT_ENDPOINTS.adminList, { method: 'GET' });
  if (!res.ok) {
    return {
      ...res,
      gateways: [],
      providers: DEFAULT_PAYMENT_PROVIDERS
    };
  }
  const serverProviders = Array.isArray(res.data?.providers) && res.data.providers.length
    ? res.data.providers
    : DEFAULT_PAYMENT_PROVIDERS;
  return {
    ok: true,
    backendUnavailable: false,
    status: res.status,
    gateways: Array.isArray(res.data?.gateways) ? res.data.gateways : [],
    providers: serverProviders
  };
}

export async function createAdminPaymentGateway(payload) {
  return safePaymentApi(PAYMENT_ENDPOINTS.adminCreate, {
    method: 'POST',
    body: JSON.stringify(payload)
  });
}

export async function updateAdminPaymentGateway(id, payload) {
  return safePaymentApi(PAYMENT_ENDPOINTS.adminUpdate(id), {
    method: 'PUT',
    body: JSON.stringify(payload)
  });
}

export async function deleteAdminPaymentGateway(id) {
  return safePaymentApi(PAYMENT_ENDPOINTS.adminDelete(id), {
    method: 'DELETE'
  });
}

export async function testAdminPaymentGateway(id) {
  return safePaymentApi(PAYMENT_ENDPOINTS.adminTest(id), {
    method: 'POST'
  });
}

/**
 * Fetches public-safe enabled gateway labels for Checkout (ZERO credentials).
 */
export async function createCheckoutOrder(payload) {
  const res = await safePaymentApi(PAYMENT_ENDPOINTS.checkoutOrder, {
    method: 'POST',
    body: JSON.stringify(payload)
  });
  if (!res.ok) return res;
  return { ...res, order: res.data?.order || null };
}

export async function fetchPublicCheckoutSettings() {
  const res = await safePaymentApi(PAYMENT_ENDPOINTS.checkoutSettings, { method: 'GET' });
  if (!res.ok) return { ...res, settings: { ready: false, manualTransferEnabled: false } };
  return { ...res, settings: res.data?.settings || { ready: false, manualTransferEnabled: false } };
}

export async function fetchPublicPaymentMethods() {
  const res = await safePaymentApi(PAYMENT_ENDPOINTS.checkoutMethods, { method: 'GET' });
  if (!res.ok) {
    return {
      ...res,
      methods: []
    };
  }
  return {
    ok: true,
    backendUnavailable: false,
    status: res.status,
    methods: Array.isArray(res.data?.methods) ? res.data.methods : []
  };
}

/**
 * Initiates a server-authoritative checkout payment session.
 * Server MUST recompute prices, discounts, and shipping strictly from the database.
 */
export async function initiateCheckoutPayment(payload) {
  let paymentIdempotencyKey = payload.paymentIdempotencyKey || '';
  try { if (!paymentIdempotencyKey) paymentIdempotencyKey = generateIdempotencyKey(); }
  catch { return { ok: false, message: 'مرورگر امکان ایجاد شناسه امن تراکنش را ندارد؛ پرداخت آغاز نشد.' }; }
  const res = await safePaymentApi(PAYMENT_ENDPOINTS.checkoutInitiate, {
    method: 'POST',
    body: JSON.stringify({ ...payload, paymentIdempotencyKey })
  });
  if (!res.ok) {
    if (res.data?.pending === true && res.data?.statusToken && res.data?.orderId) {
      try { sessionStorage.setItem(`denavand_payment_status_${res.data.orderId}`, String(res.data.statusToken)); } catch {}
      return { ...res, pending: true, orderId: String(res.data.orderId), transactionId: res.data.transactionId || null, message: res.data.message || 'وضعیت پرداخت در حال بررسی است.' };
    }
    if (res.backendUnavailable) {
      return {
        ...res,
        message: 'سرویس پرداخت سرور در دسترس نیست. برای حفظ امنیت، هیچ پرداختی شبیه‌سازی نشد.'
      };
    }
    return res;
  }

  const redirectUrl = res.data?.redirectUrl || '';
  if (!isSafeGatewayRedirectUrl(redirectUrl)) {
    return {
      ok: false,
      backendUnavailable: false,
      status: res.status,
      data: res.data,
      message: 'آدرس انتقال درگاه بازگشتی از سرور معتبر یا ایمن (HTTPS) نیست.'
    };
  }

  const orderId = String(res.data?.orderId || '');
  const statusToken = String(res.data?.statusToken || '');
  if (!orderId || statusToken.length < 40) return { ok: false, message: 'مجوز امن استعلام نتیجه پرداخت از سرور دریافت نشد.' };
  try { sessionStorage.setItem(`denavand_payment_status_${orderId}`, statusToken); }
  catch { return { ok: false, message: 'ذخیره امن موقت نتیجه پرداخت در این مرورگر ممکن نیست؛ پرداخت آغاز نشد.' }; }
  return {
    ok: true,
    status: res.status,
    orderId,
    transactionId: res.data?.transactionId || null,
    providerKey: String(res.data?.providerKey || ''),
    redirectUrl
  };
}

/**
 * Independently asks the server for the verified payment status of a returning checkout callback.
 * Browser query parameters alone are NEVER trusted to mark an order as paid.
 */
export async function fetchPaymentVerificationStatus({ orderId, tx }) {
  const params = new URLSearchParams();
  if (orderId) params.set('orderId', String(orderId));
  if (tx) params.set('tx', String(tx));
  let statusToken = '';
  try { statusToken = sessionStorage.getItem(`denavand_payment_status_${orderId}`) || ''; } catch {}
  const res = await safePaymentApi(`${PAYMENT_ENDPOINTS.checkoutStatus}?${params.toString()}`, {
    method: 'GET',
    headers: statusToken ? { Authorization: `Bearer ${statusToken}` } : {}
  });

  if (!res.ok) {
    return {
      ...res,
      verifiedByServer: false,
      paymentStatus: 'unverified'
    };
  }

  if (res.data?.status === 'paid' || ['failed','cancelled','amount_mismatch'].includes(String(res.data?.status || ''))) {
    try { sessionStorage.removeItem(`denavand_payment_status_${orderId}`); } catch {}
  }
  return {
    ok: true,
    backendUnavailable: false,
    status: res.status,
    verifiedByServer: res.data?.verifiedByServer === true,
    paymentStatus: String(res.data?.status || 'pending'),
    orderId: String(res.data?.orderId || orderId || ''),
    referenceId: String(res.data?.referenceId || ''),
    amountToman: Number(res.data?.amountToman || 0),
    paidAt: res.data?.paidAt || null,
    message: String(res.data?.message || '')
  };
}
