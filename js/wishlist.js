/**
 * DENAVAND — Wishlist State Manager
 */

import { Store } from './storage.js';
import { ICONS } from './icons.js';
import { toPersianDigits, showToast } from './utils.js';

export function getWishlist() {
  return Store.getWishlist();
}

export function isWishlisted(id) {
  return getWishlist().includes(id);
}

export function toggleWishlist(id) {
  const list = getWishlist();
  const exists = list.includes(id);
  const next = exists ? list.filter((x) => x !== id) : [id, ...list];
  Store.setWishlist(next);
  syncWishlistUI();
  showToast(exists ? 'از علاقه‌مندی‌ها حذف شد.' : 'به لیست علاقه‌مندی‌ها اضافه شد.', exists ? 'info' : 'success');
  return !exists;
}

export function syncWishlistUI() {
  const list = getWishlist();
  document.querySelectorAll('[data-wishlist-count]').forEach((el) => {
    el.textContent = list.length > 0 ? toPersianDigits(list.length) : '';
    el.setAttribute('data-count', String(list.length));
  });
  document.querySelectorAll('[data-wish-btn]').forEach((btn) => {
    const active = list.includes(btn.dataset.wishBtn);
    btn.classList.toggle('active', active);
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    btn.setAttribute('aria-label', active ? 'حذف از علاقه‌مندی‌ها' : 'افزودن به علاقه‌مندی‌ها');
    if (btn.classList.contains('card-wish-btn') || btn.classList.contains('overlay-icon-btn')) {
      btn.innerHTML = active ? ICONS.heartFilled : ICONS.heart;
    }
  });
  window.dispatchEvent(new CustomEvent('denavand:wishlist-change', { detail: { list } }));
}
