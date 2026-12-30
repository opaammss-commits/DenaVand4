/**
 * DENAVAND — Storefront Customer Registration & Login Popup Controller
 *
 * Behavior safeguards:
 *  - Default delay: 35 seconds (configurable from Admin Dashboard / public API).
 *  - Shown only to unauthenticated visitors; automatically closes upon verified login/register.
 *  - Never interrupts checkout, cart, admin, account pages, or active shopping overlays.
 *  - Respects device targeting, repeat display frequency, dismiss cooldown, Escape, and backdrop click.
 *  - Never stores passwords or auth tokens in browser storage; only non-sensitive UI dismissal timestamps.
 */

import { Store } from './storage.js';
import {
  fetchPublicPopupConfig,
  isServerAuthenticated,
  loginWithMobilePassword,
  registerWithMobilePassword,
  requestPhoneVerificationOtp,
  resetPasswordWithOtp,
  validateLoginInput,
  validateRegisterInput,
  validateResetPasswordInput
} from './auth-client.js';
import {
  ALWAYS_EXCLUDED_PAGES,
  DEFAULT_REG_POPUP_CONFIG,
  buildPopupCardHTML,
  sanitizePopupConfig
} from './reg-popup-config.js';
import { showToast } from './utils.js';

const SESSION_KEY = 'denavand_reg_popup_session_shown';
const DAY_MS = 24 * 60 * 60 * 1000;

let activeConfig = structuredClone(DEFAULT_REG_POPUP_CONFIG);
let mountEl = null;
let delayTimer = null;
let retryTimer = null;
let popupOpen = false;
let currentMode = 'register'; // 'register' | 'login' | 'reset'
let submitting = false;
let sendingSms = false;
let smsCooldownLeft = 0;
let smsCooldownTimer = null;
let showPassword = false;
let showConfirmPassword = false;
let currentValues = { mobile: '', otpCode: '' };
let currentErrors = {};
let currentBanner = null;
let lastFocusedEl = null;

function getDeviceKind() {
  const w = window.innerWidth || 1280;
  if (w < 640) return 'mobile';
  if (w < 1024) return 'tablet';
  return 'desktop';
}

function getCurrentPageKey() {
  const ds = document.body?.dataset?.page || '';
  if (ds) return ds;
  const p = window.location.pathname;
  if (p.includes('checkout')) return 'checkout';
  if (p.includes('cart')) return 'cart';
  if (p.includes('admin')) return 'admin';
  if (p.includes('account')) return 'account';
  return 'home';
}

function isPageAllowed(cfg, pageKey) {
  if (ALWAYS_EXCLUDED_PAGES.includes(pageKey)) return false;
  if (cfg.pageRules?.excludePages?.includes(pageKey)) return false;
  if (cfg.pageRules?.mode === 'include') {
    return Array.isArray(cfg.pageRules.includePages) && cfg.pageRules.includePages.includes(pageKey);
  }
  return true;
}

function isDeviceAllowed(cfg) {
  const kind = getDeviceKind();
  return Boolean(cfg.devices?.[kind] !== false);
}

function isAnyCriticalOverlayOpen() {
  const selectors = [
    '#cart-drawer.open',
    '#mobile-nav-drawer.open',
    '#search-overlay.open',
    '#quickview-modal.open',
    '.modal.open:not(#dnv-reg-popup-modal)'
  ];
  return selectors.some((sel) => Boolean(document.querySelector(sel)));
}

function canShowByFrequency(cfg) {
  const state = Store.getRegPopupState();
  const freq = cfg.repeatFrequency || 'once_per_7_days';
  const now = Date.now();

  if (state.dismissedForever) return false;
  if (freq === 'never_after_dismiss' && state.dismissedAt) return false;

  if (!cfg.reappearAfterDismiss && state.dismissedAt) return false;
  if (cfg.reappearAfterDismiss && state.dismissedAt) {
    const cooldownMs = (Number(cfg.dismissCooldownDays) || 7) * DAY_MS;
    if (now - Number(state.dismissedAt) < cooldownMs) return false;
  }

  if (freq === 'every_visit') return true;
  if (freq === 'once_per_session') {
    try {
      return sessionStorage.getItem(SESSION_KEY) !== '1';
    } catch {
      return true;
    }
  }

  const lastShown = Number(state.lastShownAt) || 0;
  if (!lastShown) return true;

  if (freq === 'once_per_day') return now - lastShown >= DAY_MS;
  if (freq === 'once_per_3_days') return now - lastShown >= 3 * DAY_MS;
  if (freq === 'once_per_7_days') return now - lastShown >= 7 * DAY_MS;
  if (freq === 'once_per_30_days') return now - lastShown >= 30 * DAY_MS;
  return true;
}

function recordPopupShown() {
  const prev = Store.getRegPopupState();
  Store.setRegPopupState({ ...prev, lastShownAt: Date.now() });
  try {
    sessionStorage.setItem(SESSION_KEY, '1');
  } catch {
    // ignore private mode sessionStorage errors
  }
}

function recordPopupDismissed(cfg) {
  const prev = Store.getRegPopupState();
  const neverAgain = cfg.repeatFrequency === 'never_after_dismiss' || !cfg.reappearAfterDismiss;
  Store.setRegPopupState({
    ...prev,
    dismissedAt: Date.now(),
    dismissedForever: Boolean(neverAgain)
  });
}

function clearTimers() {
  if (delayTimer) {
    clearTimeout(delayTimer);
    delayTimer = null;
  }
  if (retryTimer) {
    clearTimeout(retryTimer);
    retryTimer = null;
  }
}

function stopSmsCooldown() {
  if (smsCooldownTimer) {
    clearInterval(smsCooldownTimer);
    smsCooldownTimer = null;
  }
  smsCooldownLeft = 0;
}

function startSmsCooldown(seconds) {
  stopSmsCooldown();
  smsCooldownLeft = Math.max(10, Math.round(Number(seconds) || activeConfig.otpCooldownSeconds || 120));
  smsCooldownTimer = setInterval(() => {
    smsCooldownLeft -= 1;
    if (smsCooldownLeft <= 0) {
      stopSmsCooldown();
    }
    const btn = mountEl?.querySelector('[data-rp-send-sms]');
    if (btn) {
      const c = activeConfig.content;
      btn.disabled = sendingSms || smsCooldownLeft > 0;
      btn.textContent = smsCooldownLeft > 0
        ? `${c.resendSmsButtonText || 'ارسال مجدد'} (${smsCooldownLeft.toLocaleString('fa-IR')})`
        : (c.getSmsButtonText || 'دریافت پیامک');
    }
  }, 1000);
}

function captureNonPasswordValues() {
  if (!mountEl) return;
  const mobileEl = mountEl.querySelector('input[name="mobile"]');
  const otpEl = mountEl.querySelector('input[name="otpCode"]');
  if (mobileEl) currentValues.mobile = mobileEl.value;
  if (otpEl) currentValues.otpCode = otpEl.value;
}

async function handleSendSms(purpose) {
  if (sendingSms || smsCooldownLeft > 0) return;
  captureNonPasswordValues();
  currentBanner = null;
  sendingSms = true;
  renderPopupKeepPasswords();

  const res = await requestPhoneVerificationOtp(currentValues.mobile, { purpose });
  sendingSms = false;

  if (!res.ok) {
    currentErrors = { ...currentErrors, ...(res.fieldErrors || {}) };
    currentBanner = {
      type: res.backendUnavailable ? 'warning' : 'error',
      message: res.message || 'ارسال پیامک انجام نشد.'
    };
    renderPopupKeepPasswords();
    return;
  }

  // Only start countdown when backend actually confirmed SMS dispatch
  currentErrors = { ...currentErrors, mobile: '' };
  currentBanner = {
    type: 'info',
    message: res.message || 'کد تأیید پیامکی برای شماره شما ارسال شد.'
  };
  startSmsCooldown(res.cooldownSeconds || activeConfig.otpCooldownSeconds || 120);
  renderPopupKeepPasswords();
}

function ensureMount() {
  if (mountEl) return mountEl;
  mountEl = document.createElement('div');
  mountEl.id = 'dnv-reg-popup-modal';
  mountEl.className = 'dnv-rp-overlay';
  mountEl.setAttribute('role', 'dialog');
  mountEl.setAttribute('aria-modal', 'true');
  mountEl.setAttribute('aria-hidden', 'true');
  mountEl.setAttribute('aria-labelledby', 'dnv-reg-title');
  document.body.appendChild(mountEl);

  mountEl.addEventListener('click', (e) => {
    if (e.target === mountEl && activeConfig.closeOnBackdrop) {
      closeRegistrationPopup({ dismissed: true });
      return;
    }
    const closeBtn = e.target.closest('[data-rp-close]');
    if (closeBtn) {
      closeRegistrationPopup({ dismissed: true });
      return;
    }
    const smsBtn = e.target.closest('[data-rp-send-sms]');
    if (smsBtn) {
      handleSendSms(smsBtn.dataset.rpSendSms === 'reset_password' ? 'reset_password' : 'register');
      return;
    }
    const switchBtn = e.target.closest('[data-rp-switch]');
    if (switchBtn) {
      captureNonPasswordValues();
      const next = switchBtn.dataset.rpSwitch;
      currentMode = next === 'login' ? 'login' : next === 'reset' ? 'reset' : 'register';
      currentErrors = {};
      currentBanner = null;
      currentValues.otpCode = '';
      showPassword = false;
      showConfirmPassword = false;
      renderPopup({ preserveFocus: false });
      return;
    }
    const toggleBtn = e.target.closest('[data-rp-toggle-pwd]');
    if (toggleBtn) {
      const target = toggleBtn.dataset.rpTogglePwd;
      if (target === 'password') showPassword = !showPassword;
      if (target === 'confirmPassword') showConfirmPassword = !showConfirmPassword;
      renderPopupKeepPasswords();
    }
  });

  mountEl.addEventListener('submit', handleFormSubmit);
  return mountEl;
}

function renderPopupKeepPasswords() {
  if (!mountEl) return;
  const pwdEl = mountEl.querySelector('input[name="password"]');
  const confirmEl = mountEl.querySelector('input[name="confirmPassword"]');
  const savedPwd = pwdEl ? pwdEl.value : '';
  const savedConfirm = confirmEl ? confirmEl.value : '';
  captureNonPasswordValues();
  renderPopup({ preserveFocus: true });
  const nextPwd = mountEl.querySelector('input[name="password"]');
  const nextConfirm = mountEl.querySelector('input[name="confirmPassword"]');
  if (nextPwd) nextPwd.value = savedPwd;
  if (nextConfirm) nextConfirm.value = savedConfirm;
}

function renderPopup({ preserveFocus = false } = {}) {
  const el = ensureMount();
  el.style.setProperty('--rp-overlay-alpha', ((Number(activeConfig.visual?.overlayOpacity) || 62) / 100).toFixed(2));
  el.innerHTML = buildPopupCardHTML(activeConfig, {
    mode: currentMode,
    isPreview: false,
    idPrefix: 'dnv-reg',
    fieldErrors: currentErrors,
    values: currentValues,
    statusBanner: currentBanner,
    submitting,
    sendingSms,
    smsCooldownLeft,
    showPassword,
    showConfirmPassword
  });

  if (!preserveFocus && popupOpen) {
    const mobileInput = el.querySelector('input[name="mobile"]');
    if (mobileInput && !currentValues.mobile) {
      setTimeout(() => mobileInput.focus(), 60);
    }
  }
}

async function handleFormSubmit(e) {
  const form = e.target.closest('[data-rp-form]');
  if (!form || submitting) return;
  e.preventDefault();

  const rawMode = form.dataset.rpForm;
  const mode = rawMode === 'login' ? 'login' : rawMode === 'reset' ? 'reset' : 'register';
  const mobileInput = form.querySelector('input[name="mobile"]');
  const otpInput = form.querySelector('input[name="otpCode"]');
  const passwordInput = form.querySelector('input[name="password"]');
  const confirmInput = form.querySelector('input[name="confirmPassword"]');

  const rawMobile = mobileInput ? mobileInput.value : '';
  const rawOtp = otpInput ? otpInput.value : '';
  const rawPassword = passwordInput ? passwordInput.value : '';
  const rawConfirm = confirmInput ? confirmInput.value : '';

  currentValues.mobile = rawMobile;
  currentValues.otpCode = rawOtp;
  currentBanner = null;

  const validation = mode === 'register'
    ? validateRegisterInput({
        mobile: rawMobile,
        password: rawPassword,
        confirmPassword: rawConfirm,
        otpCode: rawOtp,
        requireOtp: activeConfig.requireSmsOnRegister !== false
      })
    : mode === 'reset'
      ? validateResetPasswordInput({
          mobile: rawMobile,
          otpCode: rawOtp,
          newPassword: rawPassword,
          confirmNewPassword: rawConfirm
        })
      : validateLoginInput({ mobile: rawMobile, password: rawPassword });

  if (!validation.ok) {
    currentErrors = validation.fieldErrors;
    renderPopupKeepPasswords();
    return;
  }

  currentErrors = {};
  submitting = true;
  renderPopupKeepPasswords();

  const response = mode === 'register'
    ? await registerWithMobilePassword({
        mobile: validation.mobile,
        password: rawPassword,
        otpCode: validation.otpCode
      })
    : mode === 'reset'
      ? await resetPasswordWithOtp({
          mobile: validation.mobile,
          otpCode: validation.otpCode,
          newPassword: rawPassword
        })
      : await loginWithMobilePassword({ mobile: validation.mobile, password: rawPassword });

  submitting = false;

  if (!response.ok) {
    currentErrors = response.fieldErrors || {};
    currentBanner = {
      type: response.backendUnavailable ? 'warning' : 'error',
      message: response.message || 'خطا در ارتباط با سرور.'
    };
    renderPopup({ preserveFocus: true });
    return;
  }

  if (mode === 'reset') {
    stopSmsCooldown();
    currentValues.otpCode = '';
    currentMode = 'login';
    currentBanner = {
      type: 'info',
      message: response.message || 'رمز عبور جدید با موفقیت ثبت شد. اکنون وارد شوید.'
    };
    showToast(currentBanner.message, 'success');
    renderPopup({ preserveFocus: true });
    return;
  }

  // Only reached when backend explicitly returned HTTP 2xx JSON confirmation
  stopSmsCooldown();
  showToast(response.message || (mode === 'register' ? 'ثبت‌نام انجام شد.' : 'خوش آمدید.'), 'success');
  if (isServerAuthenticated()) {
    closeRegistrationPopup({ dismissed: false });
  } else {
    currentBanner = {
      type: 'info',
      message: response.phoneVerificationRequired
        ? 'ثبت‌نام ثبت شد. تأیید شماره موبایل پس از فعال‌سازی سرویس پیامک انجام می‌شود.'
        : (response.message || 'درخواست با موفقیت ثبت شد.')
    };
    renderPopup({ preserveFocus: true });
  }
}

export function openRegistrationPopup(mode = 'register', { ignoreFrequency = true } = {}) {
  const pageKey = getCurrentPageKey();
  if (pageKey === 'admin') return false;
  if (activeConfig.guestsOnly && isServerAuthenticated()) return false;
  if (!ignoreFrequency && !canShowByFrequency(activeConfig)) return false;

  currentMode = mode === 'login' ? 'login' : 'register';
  currentErrors = {};
  currentBanner = null;
  showPassword = false;
  showConfirmPassword = false;

  lastFocusedEl = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  popupOpen = true;

  const el = ensureMount();
  renderPopup();
  el.setAttribute('aria-hidden', 'false');
  requestAnimationFrame(() => el.classList.add('open'));
  recordPopupShown();
  return true;
}

export function closeRegistrationPopup({ dismissed = true } = {}) {
  if (!mountEl || !popupOpen) return;
  popupOpen = false;
  mountEl.classList.remove('open');
  mountEl.setAttribute('aria-hidden', 'true');
  if (dismissed) recordPopupDismissed(activeConfig);
  if (lastFocusedEl && typeof lastFocusedEl.focus === 'function') {
    try {
      lastFocusedEl.focus();
    } catch {
      // ignore focus restoration errors
    }
  }
}

function scheduleAutoPopup(pageKey) {
  clearTimers();
  if (!activeConfig.enabled) return;
  if (!isPageAllowed(activeConfig, pageKey)) return;
  if (!isDeviceAllowed(activeConfig)) return;
  if (activeConfig.guestsOnly && isServerAuthenticated()) return;
  if (!canShowByFrequency(activeConfig)) return;

  const delayMs = Math.max(0, Number(activeConfig.delaySeconds ?? 35)) * 1000;

  const tryOpen = () => {
    if (popupOpen) return;
    if (!activeConfig.enabled) return;
    if (activeConfig.guestsOnly && isServerAuthenticated()) return;
    if (!isPageAllowed(activeConfig, getCurrentPageKey())) return;
    if (!isDeviceAllowed(activeConfig)) return;
    if (!canShowByFrequency(activeConfig)) return;

    // Never interrupt active shopping overlays (cart drawer, search, quick view, trust modal)
    if (isAnyCriticalOverlayOpen()) {
      retryTimer = setTimeout(tryOpen, 5000);
      return;
    }

    openRegistrationPopup('register', { ignoreFrequency: false });
  };

  delayTimer = setTimeout(tryOpen, delayMs);
}

async function loadPopupConfig() {
  // Prefer backend public endpoint when deployed; otherwise fall back to admin preview draft or default config
  const remote = await fetchPublicPopupConfig();
  if (remote.ok && remote.config) {
    return sanitizePopupConfig(remote.config);
  }
  const previewDraft = Store.getRegPopupPreviewConfig();
  if (previewDraft) {
    return sanitizePopupConfig(previewDraft);
  }
  return structuredClone(DEFAULT_REG_POPUP_CONFIG);
}

export async function initRegistrationPopup() {
  const pageKey = getCurrentPageKey();
  if (pageKey === 'admin') return;

  activeConfig = await loadPopupConfig();

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && popupOpen && activeConfig.closeOnEscape) {
      e.stopPropagation();
      closeRegistrationPopup({ dismissed: true });
    }
  });

  window.addEventListener('denavand:auth-change', () => {
    if (activeConfig.guestsOnly && isServerAuthenticated()) {
      clearTimers();
      closeRegistrationPopup({ dismissed: false });
    }
  });

  scheduleAutoPopup(pageKey);
}
