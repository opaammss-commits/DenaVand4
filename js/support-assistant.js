/**
 * DENAVAND — Storefront Floating Support Assistant Widget
 *
 * Periodic, non-blocking floating bubble + circular support icon.
 * Fetches published settings from GET /api/settings/support-assistant (zero localStorage config truth).
 * Uses ephemeral sessionStorage counter strictly to prevent repetitive bubble spam within a single visit.
 */

import {
  fetchPublicSupportConfig,
  getSupportCssVars,
  renderSupportWidgetInnerHTML
} from './support-assistant-config.js';

const SESSION_STATE_KEY = 'dnv_sa_session_v1';

function readSessionState() {
  try {
    const raw = sessionStorage.getItem(SESSION_STATE_KEY);
    const parsed = raw ? JSON.parse(raw) : null;
    if (parsed && typeof parsed === 'object') {
      return {
        shows: Number(parsed.shows || 0),
        hiddenForVisit: Boolean(parsed.hiddenForVisit)
      };
    }
  } catch {
    // ignore storage restrictions
  }
  return { shows: 0, hiddenForVisit: false };
}

function writeSessionState(next) {
  try {
    sessionStorage.setItem(SESSION_STATE_KEY, JSON.stringify(next));
  } catch {
    // ignore storage restrictions
  }
}

function resolvePageKey(bodyPage) {
  if (bodyPage === 'home') return 'home';
  if (bodyPage === 'shop') return 'shop';
  if (bodyPage === 'category') return 'category';
  if (bodyPage === 'product') return 'product';
  return 'other';
}

function isBlockingOverlayOpen() {
  return Boolean(
    document.querySelector(
      '.modal.open, .drawer.open, .dnv-rp-backdrop.is-open, .lightbox.open, #site-search-overlay.open'
    )
  );
}

export async function initSupportAssistant() {
  const bodyPage = document.body.dataset.page || '';
  // Never show on admin, support page itself, or critical checkout screen
  if (['admin', 'support', 'checkout'].includes(bodyPage)) return;
  if (document.getElementById('dnv-support-assistant')) return;

  const { config } = await fetchPublicSupportConfig();
  const gen = config.general;
  if (!gen.enabled) return;

  const pageKey = resolvePageKey(bodyPage);
  if (!gen.pages[pageKey]) return;

  const session = readSessionState();
  if (session.hiddenForVisit) return;

  const mount = document.createElement('div');
  mount.id = 'dnv-support-assistant';
  const posClass = config.appearance.position === 'bottom-right' ? 'is-pos-right' : 'is-pos-left';
  const themeClass = config.appearance.useThemeColors ? 'is-theme-colors' : 'is-custom-colors';
  const visClasses = [
    gen.showOnDesktop ? '' : 'is-hide-desktop',
    gen.showOnMobile ? '' : 'is-hide-mobile'
  ].filter(Boolean).join(' ');

  mount.className = `dnv-sa-root ${posClass} ${themeClass} ${visClasses}`.trim();
  mount.setAttribute('style', getSupportCssVars(config));
  mount.innerHTML = renderSupportWidgetInnerHTML(config, {
    pageType: pageKey === 'product' ? 'product' : 'home',
    showBubble: false,
    preview: false
  });
  document.body.appendChild(mount);

  const bubbleEl = mount.querySelector('.dnv-sa-bubble');
  const dismissBtn = mount.querySelector('[data-sa-dismiss]');

  let showTimer = null;
  let hideTimer = null;
  let repeatTimer = null;
  let bubbleStoppedForPage = false;

  const clearTimers = () => {
    if (showTimer) { clearTimeout(showTimer); showTimer = null; }
    if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }
    if (repeatTimer) { clearTimeout(repeatTimer); repeatTimer = null; }
  };

  const setBubbleVisible = (visible) => {
    if (!bubbleEl) return;
    bubbleEl.classList.toggle('is-visible', visible);
    bubbleEl.setAttribute('aria-hidden', visible ? 'false' : 'true');
  };

  const scheduleRepeat = () => {
    if (bubbleStoppedForPage) return;
    const latest = readSessionState();
    if (latest.hiddenForVisit || latest.shows >= gen.maxShowsPerSession) return;
    repeatTimer = setTimeout(() => showBubbleCycle(), gen.repeatIntervalSeconds * 1000);
  };

  const showBubbleCycle = () => {
    if (bubbleStoppedForPage) return;
    const latest = readSessionState();
    if (latest.hiddenForVisit || latest.shows >= gen.maxShowsPerSession) return;

    // Postpone politely if a modal/drawer/popup is currently open
    if (isBlockingOverlayOpen() || document.hidden) {
      repeatTimer = setTimeout(() => showBubbleCycle(), 8000);
      return;
    }

    writeSessionState({ ...latest, shows: latest.shows + 1 });
    setBubbleVisible(true);

    hideTimer = setTimeout(() => {
      setBubbleVisible(false);
      scheduleRepeat();
    }, gen.displayDurationSeconds * 1000);
  };

  dismissBtn?.addEventListener('click', (e) => {
    e.preventDefault();
    e.stopPropagation();
    clearTimers();
    setBubbleVisible(false);

    if (gen.afterDismiss === 'hide_until_next_visit') {
      writeSessionState({ ...readSessionState(), hiddenForVisit: true });
      mount.remove();
      return;
    }
    if (gen.afterDismiss === 'hide_bubble_until_next_page') {
      bubbleStoppedForPage = true;
      return;
    }
    // 'icon_only': hide current bubble and keep circular support icon visible
    bubbleStoppedForPage = true;
  });

  window.addEventListener('pagehide', clearTimers, { once: true });

  // First periodic appearance after configured initial delay
  if (session.shows < gen.maxShowsPerSession) {
    showTimer = setTimeout(() => showBubbleCycle(), gen.initialDelaySeconds * 1000);
  }
}
