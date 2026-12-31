/**
 * DENAVAND — Authentication & Popup Settings API Client (Backend-Ready)
 *
 * SECURITY PRINCIPLES:
 *  - Password hashing MUST happen exclusively on the backend (scrypt/bcrypt/argon2).
 *  - Plain-text passwords are NEVER stored in memory after submission, localStorage, or sessionStorage.
 *  - No frontend-only authentication or simulated login/registration success.
 *  - Verified session user summary lives strictly in JS memory (never auth tokens in localStorage).
 *  - SMS OTP verification is kept as an extensible backend-only contract; zero OTP codes are
 *    generated or verified in frontend JavaScript.
 */

import { toEnglishDigits } from './utils.js';

export const AUTH_ENDPOINTS = {
  register: '/api/auth/register',
  login: '/api/auth/login',
  logout: '/api/auth/logout',
  passwordReset: '/api/auth/password/reset',
  session: '/api/auth/me',
  smsRequestOtp: '/api/auth/phone/request-otp',
  smsVerifyOtp: '/api/auth/phone/verify-otp',
  publicPopupConfig: '/api/settings/registration-popup',
  adminPopupConfig: '/api/admin/settings/registration-popup'
};

export const AUTH_CAPABILITIES = {
  method: 'mobile_password_with_sms_otp',
  passwordRecovery: {
    enabled: true,
    endpoint: AUTH_ENDPOINTS.passwordReset
  },
  smsVerification: {
    enabled: false,
    providerConfiguredOnServer: false,
    endpoints: {
      requestOtp: AUTH_ENDPOINTS.smsRequestOtp,
      verifyOtp: AUTH_ENDPOINTS.smsVerifyOtp
    }
  }
};

/** Strictly in-memory authenticated session state (never persisted as auth token in localStorage). */
let inMemorySession = {
  authenticated: false,
  user: null,
  verifiedByServer: false
};

function emitAuthChange() {
  window.dispatchEvent(new CustomEvent('denavand:auth-change', {
    detail: { ...inMemorySession }
  }));
}

/**
 * Restore an HttpOnly server session after a page reload. No token is read or stored by JS.
 */
export async function restoreServerSession() {
  const result = await safeApiRequest(AUTH_ENDPOINTS.session, { method: 'GET' });
  if (result.ok && result.data?.authenticated === true && result.data?.user) {
    inMemorySession = {
      authenticated: true,
      user: sanitizePublicUserSummary(result.data.user),
      verifiedByServer: result.data?.verifiedByServer === true
    };
  } else {
    inMemorySession = { authenticated: false, user: null, verifiedByServer: false };
  }
  emitAuthChange();
  return result;
}

export function getAuthSession() {
  return {
    authenticated: inMemorySession.authenticated && inMemorySession.verifiedByServer,
    user: inMemorySession.user ? { ...inMemorySession.user } : null,
    verifiedByServer: inMemorySession.verifiedByServer
  };
}

export function isServerAuthenticated() {
  return Boolean(inMemorySession.authenticated && inMemorySession.verifiedByServer);
}

/**
 * Normalizes Persian/Arabic numerals, whitespace, and +98 / 0098 country prefixes
 * into canonical Iranian mobile format: 09xxxxxxxxx
 */
export function normalizeIranMobile(raw) {
  let digits = toEnglishDigits(String(raw ?? ''))
    .replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)))
    .replace(/[\s\-()]/g, '');

  if (digits.startsWith('+98')) digits = '0' + digits.slice(3);
  else if (digits.startsWith('0098')) digits = '0' + digits.slice(4);
  else if (digits.startsWith('98') && digits.length === 12) digits = '0' + digits.slice(2);
  else if (digits.startsWith('9') && digits.length === 10) digits = '0' + digits;

  return digits;
}

export function isValidIranMobile(raw) {
  return /^09\d{9}$/.test(normalizeIranMobile(raw));
}

export function validatePassword(password, { isRegistration = false } = {}) {
  const pwd = String(password ?? '');
  if (!pwd) return 'لطفاً رمز عبور را وارد کنید.';
  if (isRegistration) {
    if (pwd.length < 8) return 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
    if (pwd.length > 128) return 'رمز عبور نباید بیشتر از ۱۲۸ کاراکتر باشد.';
    if (!/[A-Za-z\u0600-\u06FF]/.test(pwd) || !/\d/.test(pwd)) {
      return 'برای امنیت بیشتر، رمز عبور باید ترکیبی از حروف و عدد باشد.';
    }
  } else if (pwd.length > 128) {
    return 'رمز عبور معتبر نیست.';
  }
  return '';
}

export function normalizeOtpCode(raw) {
  return toEnglishDigits(String(raw ?? ''))
    .replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)))
    .replace(/\D/g, '')
    .slice(0, 8);
}

export function validateRegisterInput({ mobile, password, confirmPassword, otpCode = '', requireOtp = false }) {
  const normalizedMobile = normalizeIranMobile(mobile);
  const normalizedOtp = normalizeOtpCode(otpCode);
  const fieldErrors = {};

  if (!normalizedMobile) {
    fieldErrors.mobile = 'لطفاً شماره موبایل خود را وارد کنید.';
  } else if (!/^09\d{9}$/.test(normalizedMobile)) {
    fieldErrors.mobile = 'شماره موبایل معتبر ایران با فرمت 09xxxxxxxxx وارد کنید.';
  }

  if (requireOtp) {
    if (!normalizedOtp) {
      fieldErrors.otpCode = 'لطفاً کد تأیید پیامکی را وارد کنید.';
    } else if (normalizedOtp.length < 4 || normalizedOtp.length > 8) {
      fieldErrors.otpCode = 'کد تأیید پیامکی باید ۴ تا ۸ رقم باشد.';
    }
  } else if (normalizedOtp && (normalizedOtp.length < 4 || normalizedOtp.length > 8)) {
    fieldErrors.otpCode = 'کد تأیید پیامکی معتبر نیست.';
  }

  const pwdErr = validatePassword(password, { isRegistration: true });
  if (pwdErr) fieldErrors.password = pwdErr;

  if (!confirmPassword) {
    fieldErrors.confirmPassword = 'لطفاً تکرار رمز عبور را وارد کنید.';
  } else if (String(password) !== String(confirmPassword)) {
    fieldErrors.confirmPassword = 'رمز عبور و تکرار آن یکسان نیستند.';
  }

  return {
    ok: Object.keys(fieldErrors).length === 0,
    mobile: normalizedMobile,
    otpCode: normalizedOtp,
    fieldErrors
  };
}

export function validateResetPasswordInput({ mobile, otpCode, newPassword, confirmNewPassword }) {
  const normalizedMobile = normalizeIranMobile(mobile);
  const normalizedOtp = normalizeOtpCode(otpCode);
  const fieldErrors = {};

  if (!normalizedMobile) {
    fieldErrors.mobile = 'لطفاً شماره موبایل خود را وارد کنید.';
  } else if (!/^09\d{9}$/.test(normalizedMobile)) {
    fieldErrors.mobile = 'شماره موبایل معتبر ایران با فرمت 09xxxxxxxxx وارد کنید.';
  }

  if (!normalizedOtp) {
    fieldErrors.otpCode = 'لطفاً کد تأیید پیامکی را وارد کنید.';
  } else if (normalizedOtp.length < 4 || normalizedOtp.length > 8) {
    fieldErrors.otpCode = 'کد تأیید پیامکی باید ۴ تا ۸ رقم باشد.';
  }

  const pwdErr = validatePassword(newPassword, { isRegistration: true });
  if (pwdErr) fieldErrors.password = pwdErr;

  if (!confirmNewPassword) {
    fieldErrors.confirmPassword = 'لطفاً تکرار رمز عبور جدید را وارد کنید.';
  } else if (String(newPassword) !== String(confirmNewPassword)) {
    fieldErrors.confirmPassword = 'رمز عبور جدید و تکرار آن یکسان نیستند.';
  }

  return {
    ok: Object.keys(fieldErrors).length === 0,
    mobile: normalizedMobile,
    otpCode: normalizedOtp,
    fieldErrors
  };
}

export function validateLoginInput({ mobile, password }) {
  const normalizedMobile = normalizeIranMobile(mobile);
  const fieldErrors = {};

  if (!normalizedMobile) {
    fieldErrors.mobile = 'لطفاً شماره موبایل خود را وارد کنید.';
  } else if (!/^09\d{9}$/.test(normalizedMobile)) {
    fieldErrors.mobile = 'شماره موبایل معتبر ایران با فرمت 09xxxxxxxxx وارد کنید.';
  }

  const pwdErr = validatePassword(password, { isRegistration: false });
  if (pwdErr) fieldErrors.password = pwdErr;

  return {
    ok: Object.keys(fieldErrors).length === 0,
    mobile: normalizedMobile,
    fieldErrors
  };
}

/**
 * Safe JSON fetch wrapper that detects static HTML fallbacks (e.g. Vite dev/SPA server without backend API)
 * and never simulates successful authentication or persistence.
 */
async function safeApiRequest(url, options = {}) {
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

    // Static hosting / Vite fallback often serves HTML (status 200 or 404) for unknown /api/* routes
    if (!isJson) {
      if (res.status === 404 || res.status === 405 || res.status === 501 || res.ok) {
        return {
          ok: false,
          backendUnavailable: true,
          status: res.status,
          data: null,
          message: 'سرویس سرور هنوز متصل نشده است.'
        };
      }
      return {
        ok: false,
        status: res.status,
        data: null,
        message: 'پاسخ معتبری از سرور دریافت نشد.'
      };
    }

    const data = await res.json().catch(() => null);
    if (!res.ok) {
      return {
        ok: false,
        status: res.status,
        data,
        fieldErrors: data?.fieldErrors && typeof data.fieldErrors === 'object' ? data.fieldErrors : {},
        message: data?.message || data?.error || (res.status === 401
          ? 'احراز هویت انجام نشده است.'
          : res.status === 403
            ? 'دسترسی مجاز نیست.'
            : 'درخواست با خطا مواجه شد.')
      };
    }

    return { ok: true, status: res.status, data };
  } catch {
    return {
      ok: false,
      backendUnavailable: true,
      status: 0,
      data: null,
      message: 'ارتباط با سرور برقرار نشد. لطفاً وضعیت اتصال بک‌اند را بررسی کنید.'
    };
  }
}

function sanitizePublicUserSummary(raw) {
  if (!raw || typeof raw !== 'object') return null;
  return {
    id: String(raw.id || ''),
    mobile: normalizeIranMobile(raw.mobile || raw.phone || ''),
    displayName: typeof raw.displayName === 'string' ? raw.displayName : (typeof raw.name === 'string' ? raw.name : ''),
    role: typeof raw.role === 'string' ? raw.role : 'customer',
    phoneVerified: Boolean(raw.phoneVerified)
  };
}

/**
 * POST /api/auth/register
 * Sends { mobile, password, otpCode? }. Password hashing, OTP verification, and uniqueness
 * checks occur exclusively on the backend server.
 */
export async function registerWithMobilePassword({ mobile, password, otpCode = '', displayName = '' }) {
  const normalizedMobile = normalizeIranMobile(mobile);
  const payload = {
    mobile: normalizedMobile,
    password: String(password ?? ''),
    displayName: String(displayName ?? '').trim().slice(0, 120)
  };
  const cleanOtp = normalizeOtpCode(otpCode);
  if (cleanOtp) payload.otpCode = cleanOtp;

  const result = await safeApiRequest(AUTH_ENDPOINTS.register, {
    method: 'POST',
    body: JSON.stringify(payload)
  });

  if (!result.ok) {
    if (result.backendUnavailable) {
      return {
        ...result,
        message: 'سرویس ثبت‌نام سرور (POST /api/auth/register) هنوز متصل نیست. برای حفظ امنیت، هیچ حسابی به صورت نمایشی ایجاد نشد.'
      };
    }
    return result;
  }

  // Only mark authenticated if the server explicitly confirmed a verified session response
  if (result.data?.authenticated === true && result.data?.user) {
    inMemorySession = {
      authenticated: true,
      user: sanitizePublicUserSummary(result.data.user),
      verifiedByServer: true
    };
    emitAuthChange();
  }

  return {
    ok: true,
    status: result.status,
    user: sanitizePublicUserSummary(result.data?.user),
    phoneVerificationRequired: Boolean(result.data?.phoneVerificationRequired),
    message: result.data?.message || 'حساب کاربری شما با موفقیت ایجاد شد.'
  };
}

/**
 * POST /api/auth/login
 * Sends ONLY { mobile, password }. Server verifies password hash and issues HttpOnly session cookie.
 */
export async function loginWithMobilePassword({ mobile, password }) {
  const normalizedMobile = normalizeIranMobile(mobile);
  const result = await safeApiRequest(AUTH_ENDPOINTS.login, {
    method: 'POST',
    body: JSON.stringify({ mobile: normalizedMobile, password: String(password ?? '') })
  });

  if (!result.ok) {
    if (result.backendUnavailable) {
      return {
        ...result,
        message: 'سرویس ورود سرور (POST /api/auth/login) هنوز متصل نیست. برای حفظ امنیت، ورود شبیه‌سازی نشد.'
      };
    }
    return result;
  }

  if (result.data?.authenticated === true && result.data?.user) {
    inMemorySession = {
      authenticated: true,
      user: sanitizePublicUserSummary(result.data.user),
      verifiedByServer: true
    };
    emitAuthChange();
  }

  if (result.data?.requiresSmsOtp === true) {
    return {
      ok: true,
      status: result.status,
      requiresSmsOtp: true,
      mobile: normalizedMobile,
      message: 'کد تأیید دومرحله‌ای به شماره مدیر ارسال شد.'
    };
  }

  return {
    ok: true,
    status: result.status,
    user: sanitizePublicUserSummary(result.data?.user),
    message: result.data?.message || 'با موفقیت وارد حساب کاربری خود شدید.'
  };
}

/**
 * POST /api/auth/logout
 * Clears server session cookie and resets in-memory state.
 */
export async function logoutSession() {
  const result = await safeApiRequest(AUTH_ENDPOINTS.logout, {
    method: 'POST'
  });

  if (result.ok) {
    inMemorySession = {
      authenticated: false,
      user: null,
      verifiedByServer: false
    };
    emitAuthChange();
  }

  return result;
}

/**
 * POST /api/auth/password/reset
 * Sends { mobile, otpCode, newPassword }. OTP validation and new password hashing
 * occur exclusively on the backend server.
 */
export async function resetPasswordWithOtp({ mobile, otpCode, newPassword }) {
  const result = await safeApiRequest(AUTH_ENDPOINTS.passwordReset, {
    method: 'POST',
    body: JSON.stringify({
      mobile: normalizeIranMobile(mobile),
      otpCode: normalizeOtpCode(otpCode),
      newPassword: String(newPassword ?? '')
    })
  });

  if (!result.ok) {
    if (result.backendUnavailable) {
      return {
        ...result,
        message: 'سرویس بازیابی رمز عبور سرور (POST /api/auth/password/reset) هنوز متصل نیست. برای حفظ امنیت، هیچ تغییری به صورت نمایشی اعمال نشد.'
      };
    }
    return result;
  }

  return {
    ok: true,
    status: result.status,
    message: result.data?.message || 'رمز عبور جدید با موفقیت ثبت شد. اکنون می‌توانید وارد شوید.'
  };
}

/**
 * POST /api/auth/phone/request-otp
 * Extensible contract for Iranian SMS providers (Kavenegar, Melipayamak, Ghasedak, SMS.ir, etc.).
 * Provider API keys stay strictly on the server. Never generates or validates OTP codes in JS.
 */
export async function requestPhoneVerificationOtp(mobile, { purpose = 'register' } = {}) {
  const cleanMobile = normalizeIranMobile(mobile);
  if (!/^09\d{9}$/.test(cleanMobile)) {
    return {
      ok: false,
      fieldErrors: { mobile: 'شماره موبایل معتبر ایران با فرمت 09xxxxxxxxx وارد کنید.' },
      message: 'شماره موبایل معتبر نیست.'
    };
  }

  const safePurpose = ['reset_password', 'customer_login'].includes(purpose) ? purpose : 'register';
  const res = await safeApiRequest(AUTH_ENDPOINTS.smsRequestOtp, {
    method: 'POST',
    body: JSON.stringify({ mobile: cleanMobile, purpose: safePurpose })
  });

  if (!res.ok) {
    if (res.backendUnavailable) {
      return {
        ...res,
        message: 'سرویس ارسال پیامک سرور (POST /api/auth/phone/request-otp) هنوز متصل نیست. پس از اتصال پنل پیامک در بک‌اند، کد تأیید برای شماره شما پیامک می‌شود.'
      };
    }
    return res;
  }

  return {
    ok: true,
    status: res.status,
    cooldownSeconds: Number(res.data?.cooldownSeconds) > 0 ? Number(res.data.cooldownSeconds) : 120,
    message: res.data?.message || 'کد تأیید پیامکی با موفقیت ارسال شد.'
  };
}

export async function verifyPhoneOtp(mobile, code, { purpose = 'register' } = {}) {
  const cleanMobile = normalizeIranMobile(mobile);
  const cleanCode = normalizeOtpCode(code);
  if (!/^09\d{9}$/.test(cleanMobile) || !cleanCode) {
    return {
      ok: false,
      message: 'شماره موبایل و کد تأیید پیامکی الزامی است.'
    };
  }
  const safePurpose = ['reset_password', 'admin_login', 'customer_login'].includes(purpose) ? purpose : 'register';
  const result = await safeApiRequest(AUTH_ENDPOINTS.smsVerifyOtp, {
    method: 'POST',
    body: JSON.stringify({ mobile: cleanMobile, code: cleanCode, purpose: safePurpose })
  });

  if (['admin_login', 'customer_login'].includes(safePurpose) && result.ok && result.data?.authenticated === true && result.data?.user) {
    inMemorySession = {
      authenticated: true,
      user: sanitizePublicUserSummary(result.data.user),
      verifiedByServer: result.data.verifiedBySms === true
    };
    emitAuthChange();
  }
  return result;
}

/**
 * GET /api/settings/registration-popup
 * Fetches only public-safe popup settings from backend when deployed.
 */
export async function fetchPublicPopupConfig() {
  const res = await safeApiRequest(AUTH_ENDPOINTS.publicPopupConfig, { method: 'GET' });
  if (res.ok && res.data && typeof res.data === 'object') {
    return {
      ok: true,
      source: 'api',
      config: res.data.config || res.data
    };
  }
  return {
    ok: false,
    backendUnavailable: Boolean(res.backendUnavailable),
    source: 'unavailable',
    status: res.status,
    config: null
  };
}

/**
 * PUT /api/admin/settings/registration-popup
 * Requires existing authenticated administrator permissions on the backend (RBAC).
 */
export async function saveAdminPopupConfig(config, { publish = false } = {}) {
  const res = await safeApiRequest(AUTH_ENDPOINTS.adminPopupConfig, {
    method: 'PUT',
    body: JSON.stringify({
      config,
      publish: Boolean(publish)
    })
  });

  if (!res.ok) {
    return {
      ok: false,
      persisted: false,
      backendUnavailable: Boolean(res.backendUnavailable),
      status: res.status,
      message: res.backendUnavailable
        ? 'اندپوینت PUT /api/admin/settings/registration-popup هنوز روی سرور پیاده‌سازی نشده است. تنظیمات فعلاً فقط به عنوان پیش‌نویس پیش‌نمایش در مرورگر نگه داشته شدند و به صورت دائمی روی سرور ذخیره نشده‌اند.'
        : res.message
    };
  }

  return {
    ok: true,
    persisted: true,
    status: res.status,
    config: res.data?.config || config,
    publishedAt: res.data?.publishedAt || null,
    message: publish
      ? 'تنظیمات پنجره ثبت‌نام با موفقیت روی سرور منتشر شد.'
      : 'پیش‌نویس پنجره ثبت‌نام روی سرور ذخیره شد.'
  };
}
