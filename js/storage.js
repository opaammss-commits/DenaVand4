/**
 * DENAVAND — Storage Repository (API-Ready Boundary)
 * Keeps UI-facing repositories stable while catalog records are loaded and mutated through PHP/MySQL.
 *
 * NOTE: Never use localStorage for real authentication tokens or payment data.
 */

import { INITIAL_PRODUCTS } from '../data/products.js';
import { INITIAL_CATEGORIES } from '../data/categories.js';
import { INITIAL_JOURNAL } from '../data/journal.js';
import {
  DEMO_ORDERS,
  DEMO_COUPONS,
  DEFAULT_HOMEPAGE_CONFIG,
  DEFAULT_SITE_SETTINGS,
  DEFAULT_CUSTOMIZE_BTN_CONFIG,
  DEFAULT_TRUST_MODAL_CONFIG,
  DEFAULT_DISCOUNT_SETTINGS,
  INITIAL_DISCOUNT_CAMPAIGNS
} from '../data/admin-demo.js';
import { DEFAULT_THEMES } from '../data/theme-defaults.js';
import { DEFAULT_SEO_SETTINGS, DEFAULT_STATIC_PAGES_SEO } from './seo-engine.js';
import {
  createCatalogCategory,
  createCatalogProduct,
  deleteCatalogCategory,
  deleteCatalogProduct,
  fetchCatalogCategories,
  fetchCatalogProducts,
  updateCatalogCategory,
  updateCatalogProduct,
  updateCatalogProductInventory,
  updateCatalogProductProduction,
  uploadCatalogImage
} from './catalog-client.js';
import {
  fetchPublicSiteSettings,
  fetchAdminSiteSettings,
  saveAdminSiteSettings,
  fetchPublicHomepage,
  fetchAdminHomepage,
  saveAdminHomepage
} from './site-settings-client.js';
import {
  fetchAdminCustomRequests,
  submitCustomRequest,
  updateAdminCustomRequestStatus,
  deleteAdminCustomRequest
} from './custom-requests-client.js';

const KEYS = {
  THEME_MODE: 'denavand_theme_mode',
  THEME_CONFIG: 'denavand_theme_config',
  CART: 'denavand_cart',
  WISHLIST: 'denavand_wishlist',
  COMPARE: 'denavand_compare',
  RECENT: 'denavand_recently_viewed',
  SEARCH_HISTORY: 'denavand_search_history',
  PRODUCTS: 'denavand_products',
  CATEGORIES: 'denavand_categories',
  JOURNAL: 'denavand_journal',
  ORDERS: 'denavand_orders',
  COUPONS: 'denavand_coupons',
  DISCOUNT_CAMPAIGNS: 'denavand_discount_campaigns',
  DISCOUNT_SETTINGS: 'denavand_discount_settings',
  APPLIED_COUPONS: 'denavand_applied_coupons',
  DISCOUNT_USAGE_LOG: 'denavand_discount_usage_log',
  HOMEPAGE: 'denavand_homepage_config',
  SETTINGS: 'denavand_site_settings',
  CUSTOMIZE_BTN: 'denavand_customize_btn',
  CUSTOM_REQUESTS: 'denavand_custom_requests',
  TRUST_MODAL: 'denavand_trust_modal_config',
  SEO_SETTINGS: 'denavand_seo_settings',
  SEO_PAGES: 'denavand_seo_pages',
  SEO_REDIRECTS: 'denavand_seo_redirects',
  SEO_MEDIA_ALTS: 'denavand_seo_media_alts',
  REG_POPUP_PREVIEW: 'denavand_reg_popup_preview',
  REG_POPUP_STATE: 'denavand_reg_popup_state',
  ACCOUNT: 'denavand_demo_account'
};

let orderCache = [];
let discountCampaignCache = [];
let discountSettingsCache = { ...DEFAULT_DISCOUNT_SETTINGS };
let discountUsageLogCache = [];
let siteSettingsCache = structuredClone(DEFAULT_SITE_SETTINGS);
let siteSettingsLoaded = false;
let siteSettingsStatus = 'not_loaded';
let homepageConfigCache = structuredClone(DEFAULT_HOMEPAGE_CONFIG);
let homepageLoaded = false;
let homepageVersion = 0;
let customRequestsCache = [];
let customRequestsLoaded = false;
let customRequestsStatus = 'not_loaded';

let catalogCache = {
  loaded: false,
  status: 'not_loaded',
  message: '',
  products: [],
  categories: []
};

async function loadCatalogFromServer() {
  const [productsResult, categoriesResult] = await Promise.all([
    fetchCatalogProducts({ limit: 100 }),
    fetchCatalogCategories()
  ]);

  const productsValid = productsResult.ok && Array.isArray(productsResult.data?.items);
  const categoriesValid = categoriesResult.ok && Array.isArray(categoriesResult.data?.categories);
  let allProducts = productsValid ? [...productsResult.data.items] : [];
  let paginationFailed = false;
  if (productsValid) {
    const total = Number(productsResult.data?.total || allProducts.length);
    for (let offset = 100; offset < total; offset += 100) {
      const page = await fetchCatalogProducts({ limit: 100, offset });
      if (!page.ok || !Array.isArray(page.data?.items)) {
        paginationFailed = true;
        break;
      }
      allProducts.push(...page.data.items);
    }
  }

  if (productsValid && categoriesValid && !paginationFailed) {
    catalogCache = {
      loaded: true,
      status: 'ready',
      message: '',
      products: allProducts,
      categories: Array.isArray(categoriesResult.data?.categories) ? categoriesResult.data.categories : []
    };
    return { ok: true, status: 'ready' };
  }

  if (import.meta.env?.DEV) {
    catalogCache = {
      loaded: true,
      status: 'preview',
      message: productsResult.message || categoriesResult.message || 'بک‌اند کاتالوگ در دسترس نیست.',
      products: readJSON(KEYS.PRODUCTS, INITIAL_PRODUCTS),
      categories: readJSON(KEYS.CATEGORIES, INITIAL_CATEGORIES)
    };
    return { ok: false, status: 'preview', backendUnavailable: true, message: catalogCache.message };
  }

  catalogCache = {
    loaded: true,
    status: 'unavailable',
    message: productsResult.message || categoriesResult.message || 'سرویس کاتالوگ در دسترس نیست.',
    products: paginationFailed ? [] : allProducts,
    categories: categoriesValid ? categoriesResult.data.categories : []
  };
  return { ok: false, status: 'unavailable', backendUnavailable: true, message: catalogCache.message };
}

function isLocalCatalogPreview() {
  return import.meta.env?.DEV === true && catalogCache.status === 'preview';
}

function normalizeHomepageConfig(saved) {
  if (!saved || typeof saved !== 'object') return structuredClone(DEFAULT_HOMEPAGE_CONFIG);
  const normalizeBrand = (str) => (typeof str === 'string' ? str.replaceAll('دناوند', 'دِناوند') : str);
  const mergedHero = { ...DEFAULT_HOMEPAGE_CONFIG.hero, ...(saved.hero || {}) };
  if (!Array.isArray(saved.hero?.actions)) {
    mergedHero.actions = [
      mergedHero.ctaText
        ? { id: 'ha-shop', label: mergedHero.ctaText, href: mergedHero.ctaHref || '/pages/shop.html', style: 'primary', icon: 'arrowLeft', visible: true, newTab: false }
        : null,
      { id: 'ha-categories', label: 'دسته‌بندی‌ها', href: '/pages/category.html', style: 'secondary', icon: 'grid', visible: true, newTab: false },
      mergedHero.secondaryText
        ? { id: 'ha-custom', label: mergedHero.secondaryText, href: mergedHero.secondaryHref || '/pages/shop.html?custom=1', style: 'outline', icon: 'none', visible: true, newTab: false }
        : null
    ].filter(Boolean);
  }
  return {
    ...structuredClone(DEFAULT_HOMEPAGE_CONFIG),
    ...saved,
    hero: mergedHero,
    promoBanner: { ...DEFAULT_HOMEPAGE_CONFIG.promoBanner, ...(saved.promoBanner || {}) },
    sections: (Array.isArray(saved.sections) ? saved.sections : DEFAULT_HOMEPAGE_CONFIG.sections)
      .filter((section) => !['categories', 'collections', 'story', 'journal'].includes(section.id))
      .map((section) => ({ ...section, title: normalizeBrand(section.title) }))
  };
}

async function loadSiteSettingsFromServer({ admin = false } = {}) {
  const result = admin ? await fetchAdminSiteSettings() : await fetchPublicSiteSettings();
  if (result.ok) {
    siteSettingsCache = { ...structuredClone(DEFAULT_SITE_SETTINGS), ...(result.data?.settings || {}) };
    siteSettingsLoaded = true;
    siteSettingsStatus = 'ready';
    return { ok: true, status: 'ready' };
  }
  if (import.meta.env?.DEV) {
    siteSettingsCache = { ...structuredClone(DEFAULT_SITE_SETTINGS), ...readJSON(KEYS.SETTINGS, {}) };
    siteSettingsLoaded = true;
    siteSettingsStatus = 'preview';
    return { ok: false, status: 'preview', message: result.message };
  }
  siteSettingsCache = structuredClone(DEFAULT_SITE_SETTINGS);
  siteSettingsLoaded = true;
  siteSettingsStatus = 'unavailable';
  return { ok: false, status: 'unavailable', message: result.message };
}

async function saveSiteSettingsToServer(settings) {
  const clean = { ...structuredClone(DEFAULT_SITE_SETTINGS), ...(settings || {}) };
  const result = await saveAdminSiteSettings(clean);
  if (result.ok) {
    siteSettingsCache = { ...structuredClone(DEFAULT_SITE_SETTINGS), ...(result.data?.settings || clean) };
    siteSettingsLoaded = true;
    siteSettingsStatus = 'ready';
    window.dispatchEvent(new CustomEvent('denavand:site-settings-change', { detail: structuredClone(siteSettingsCache) }));
  }
  return result;
}

async function loadHomepageFromServer({ admin = false } = {}) {
  const result = admin ? await fetchAdminHomepage() : await fetchPublicHomepage();
  if (result.ok) {
    const data = result.data?.homepage;
    if (admin) {
      homepageVersion = Number(data?.version || 0);
      homepageConfigCache = normalizeHomepageConfig(data?.draftConfig || data?.publishedConfig);
    } else {
      homepageVersion = Number(data?.version || 0);
      homepageConfigCache = normalizeHomepageConfig(data?.config);
    }
    homepageLoaded = true;
    return { ok: true, status: 'ready' };
  }
  if (import.meta.env?.DEV) {
    homepageConfigCache = normalizeHomepageConfig(readJSON(KEYS.HOMEPAGE, DEFAULT_HOMEPAGE_CONFIG));
    homepageLoaded = true;
    return { ok: false, status: 'preview', message: result.message };
  }
  homepageConfigCache = structuredClone(DEFAULT_HOMEPAGE_CONFIG);
  homepageLoaded = true;
  return { ok: false, status: 'unavailable', message: result.message };
}

async function saveHomepageConfigToServer(config, publish = true) {
  const normalized = normalizeHomepageConfig(config);
  const result = await saveAdminHomepage(normalized, homepageVersion, publish);
  if (result.ok) {
    const data = result.data?.homepage;
    homepageVersion = Number(data?.version || homepageVersion + 1);
    homepageConfigCache = normalizeHomepageConfig(data?.draftConfig || normalized);
    homepageLoaded = true;
    window.dispatchEvent(new CustomEvent('denavand:homepage-settings-change', { detail: structuredClone(homepageConfigCache) }));
  }
  return result;
}

function readJSON(key, fallback) {
  try {
    const raw = localStorage.getItem(key);
    if (!raw) return structuredClone(fallback);
    return JSON.parse(raw);
  } catch {
    return structuredClone(fallback);
  }
}

function writeJSON(key, value) {
  try {
    localStorage.setItem(key, JSON.stringify(value));
    return true;
  } catch {
    return false;
  }
}

export const Store = {
  KEYS,

  // Theme
  getThemeMode: () => {
    const val = localStorage.getItem(KEYS.THEME_MODE);
    return val === 'light' || val === 'dim' || val === 'dark' ? val : 'dark';
  },
  setThemeMode: (mode) => localStorage.setItem(KEYS.THEME_MODE, mode),
  getThemeConfig: () => {
    const saved = readJSON(KEYS.THEME_CONFIG, null);
    if (!saved) return structuredClone(DEFAULT_THEMES);
    return {
      dark: { ...DEFAULT_THEMES.dark, ...(saved.dark || {}) },
      light: { ...DEFAULT_THEMES.light, ...(saved.light || {}) },
      dim: { ...DEFAULT_THEMES.dim, ...(saved.dim || {}) }
    };
  },
  setThemeConfig: (cfg) => writeJSON(KEYS.THEME_CONFIG, cfg),

  // Catalog — server-backed cache; LocalStorage is never the production source of truth.
  loadCatalogFromServer,
  getCatalogStatus: () => ({ status: catalogCache.status, message: catalogCache.message }),
  getProducts: () => catalogCache.loaded
    ? catalogCache.products
    : (import.meta.env?.DEV ? readJSON(KEYS.PRODUCTS, INITIAL_PRODUCTS) : []),
  getCategories: () => catalogCache.loaded
    ? catalogCache.categories
    : (import.meta.env?.DEV ? readJSON(KEYS.CATEGORIES, INITIAL_CATEGORIES) : []),
  setProducts: (list) => {
    catalogCache = { ...catalogCache, loaded: true, products: Array.isArray(list) ? list : [] };
    return true;
  },
  setCategories: (list) => {
    catalogCache = { ...catalogCache, loaded: true, categories: Array.isArray(list) ? list : [] };
    return true;
  },
  uploadProductImage: async (dataUrl) => uploadCatalogImage(dataUrl),
  createProduct: async (product) => {
    if (isLocalCatalogPreview()) { catalogCache.products = [product, ...catalogCache.products]; return { ok: true, localPreview: true, data: { product } }; }
    const result = await createCatalogProduct(product);
    if (result.ok && result.data?.product) catalogCache.products = [result.data.product, ...catalogCache.products];
    return result;
  },
  updateProduct: async (id, product) => {
    if (isLocalCatalogPreview()) { catalogCache.products = catalogCache.products.map((item) => item.id === id ? product : item); return { ok: true, localPreview: true, data: { product } }; }
    const result = await updateCatalogProduct(id, product);
    if (result.ok && result.data?.product) catalogCache.products = catalogCache.products.map((item) => item.id === id ? result.data.product : item);
    return result;
  },
  updateProductInventory: async (id, stock) => {
    if (isLocalCatalogPreview()) { const product = catalogCache.products.find((item) => item.id === id); if (!product) return { ok: false, message: 'محصول یافت نشد.' }; const updated = { ...product, stock, available: stock > 0 }; catalogCache.products = catalogCache.products.map((item) => item.id === id ? updated : item); return { ok: true, localPreview: true, data: { product: updated } }; }
    const result = await updateCatalogProductInventory(id, stock);
    if (result.ok && result.data?.product) catalogCache.products = catalogCache.products.map((item) => item.id === id ? result.data.product : item);
    return result;
  },
  updateProductProduction: async (id, values) => {
    if (isLocalCatalogPreview()) { const product = catalogCache.products.find((item) => item.id === id); if (!product) return { ok: false, message: 'محصول یافت نشد.' }; const updated = { ...product, ...values }; catalogCache.products = catalogCache.products.map((item) => item.id === id ? updated : item); return { ok: true, localPreview: true, data: { product: updated } }; }
    const result = await updateCatalogProductProduction(id, values);
    if (result.ok && result.data?.product) catalogCache.products = catalogCache.products.map((item) => item.id === id ? result.data.product : item);
    return result;
  },
  deleteProduct: async (id) => {
    if (isLocalCatalogPreview()) { catalogCache.products = catalogCache.products.filter((item) => item.id !== id); return { ok: true, localPreview: true }; }
    const result = await deleteCatalogProduct(id);
    if (result.ok) catalogCache.products = catalogCache.products.filter((item) => item.id !== id);
    return result;
  },
  createCategory: async (category) => {
    if (isLocalCatalogPreview()) { const saved = { ...category, id: category.id || category.slug }; catalogCache.categories = [...catalogCache.categories, saved]; return { ok: true, localPreview: true, data: { category: saved } }; }
    const result = await createCatalogCategory(category);
    if (result.ok && result.data?.category) catalogCache.categories = [...catalogCache.categories, result.data.category];
    return result;
  },
  updateCategory: async (id, category) => {
    if (isLocalCatalogPreview()) { catalogCache.categories = catalogCache.categories.map((item) => item.id === id ? category : item); return { ok: true, localPreview: true, data: { category } }; }
    const result = await updateCatalogCategory(id, category);
    if (result.ok && result.data?.category) catalogCache.categories = catalogCache.categories.map((item) => item.id === id ? result.data.category : item);
    return result;
  },
  deleteCategory: async (id) => {
    if (isLocalCatalogPreview()) { catalogCache.categories = catalogCache.categories.filter((item) => item.id !== id); return { ok: true, localPreview: true }; }
    const result = await deleteCatalogCategory(id);
    if (result.ok) catalogCache.categories = catalogCache.categories.filter((item) => item.id !== id);
    return result;
  },
  getJournal: () => readJSON(KEYS.JOURNAL, INITIAL_JOURNAL),
  setJournal: (list) => writeJSON(KEYS.JOURNAL, list),

  // Cart & Shopping
  getCart: () => readJSON(KEYS.CART, []),
  setCart: (items) => writeJSON(KEYS.CART, items),
  getWishlist: () => readJSON(KEYS.WISHLIST, []),
  setWishlist: (ids) => writeJSON(KEYS.WISHLIST, ids),
  getCompare: () => readJSON(KEYS.COMPARE, []),
  setCompare: (ids) => writeJSON(KEYS.COMPARE, ids),
  getRecentlyViewed: () => readJSON(KEYS.RECENT, []),
  addRecentlyViewed: (id) => {
    const current = readJSON(KEYS.RECENT, []).filter((x) => x !== id);
    current.unshift(id);
    writeJSON(KEYS.RECENT, current.slice(0, 8));
  },
  getSearchHistory: () => readJSON(KEYS.SEARCH_HISTORY, []),
  addSearchHistory: (q) => {
    const term = q.trim();
    if (!term) return;
    const list = readJSON(KEYS.SEARCH_HISTORY, []).filter((x) => x !== term);
    list.unshift(term);
    writeJSON(KEYS.SEARCH_HISTORY, list.slice(0, 6));
  },
  clearSearchHistory: () => writeJSON(KEYS.SEARCH_HISTORY, []),

  // Orders are populated only from authenticated server APIs; no demo LocalStorage source of truth.
  getOrders: () => structuredClone(orderCache),
  setOrders: (orders) => { orderCache = structuredClone(Array.isArray(orders) ? orders : []); return true; },
  getCoupons: () => readJSON(KEYS.COUPONS, DEMO_COUPONS),
  setCoupons: (coupons) => writeJSON(KEYS.COUPONS, coupons),

  // Discount configuration is server-authoritative. Browser memory is only a view cache.
  getDiscountCampaigns: () => structuredClone(discountCampaignCache),
  setDiscountCampaigns: (list) => {
    const previous = structuredClone(discountCampaignCache);
    discountCampaignCache = structuredClone(Array.isArray(list) ? list : []);
    window.dispatchEvent(new CustomEvent('denavand:discount-campaigns-change', { detail: { previous, next: structuredClone(discountCampaignCache) } }));
    return true;
  },
  hydrateDiscountData: (campaigns, settings) => {
    discountCampaignCache = structuredClone(Array.isArray(campaigns) ? campaigns : []);
    discountSettingsCache = { ...DEFAULT_DISCOUNT_SETTINGS, ...(settings || {}) };
    return true;
  },
  getDiscountSettings: () => ({ ...discountSettingsCache }),
  setDiscountSettings: (cfg) => {
    const previous = { ...discountSettingsCache };
    discountSettingsCache = { ...DEFAULT_DISCOUNT_SETTINGS, ...(cfg || {}) };
    window.dispatchEvent(new CustomEvent('denavand:discount-settings-change', { detail: { previous, next: { ...discountSettingsCache } } }));
    return true;
  },
  getAppliedCoupons: () => {
    const list = readJSON(KEYS.APPLIED_COUPONS, []);
    return Array.isArray(list) ? list.filter((c) => typeof c === 'string' && c.trim()) : [];
  },
  setAppliedCoupons: (codes) => writeJSON(KEYS.APPLIED_COUPONS, [...new Set((Array.isArray(codes) ? codes : []).map((c) => String(c || '').trim().toUpperCase()).filter(Boolean))]),
  getDiscountUsageLog: () => structuredClone(discountUsageLogCache),
  setDiscountUsageLog: (entries) => { discountUsageLogCache = structuredClone(Array.isArray(entries) ? entries : []); return true; },
  addDiscountUsageEntries: (entries) => { discountUsageLogCache = [...(Array.isArray(entries) ? entries : []), ...discountUsageLogCache].slice(0, 500); return true; },

  // CMS & Settings
  loadHomepageFromServer,
  getHomepageVersion: () => homepageVersion,
  getHomepageConfig: () => normalizeHomepageConfig(
    homepageLoaded ? homepageConfigCache : (import.meta.env?.DEV ? readJSON(KEYS.HOMEPAGE, DEFAULT_HOMEPAGE_CONFIG) : homepageConfigCache)
  ),
  setHomepageConfig: (cfg) => saveHomepageConfigToServer(cfg, true),
  saveHomepageDraftConfig: (cfg) => saveHomepageConfigToServer(cfg, false),
  loadSiteSettingsFromServer,
  getSiteSettingsStatus: () => siteSettingsStatus,
  getSettings: () => {
    const merged = { ...DEFAULT_SITE_SETTINGS, ...(siteSettingsLoaded ? siteSettingsCache : (import.meta.env?.DEV ? readJSON(KEYS.SETTINGS, {}) : siteSettingsCache)) };
    return {
      ...merged,
      persianName: typeof merged.persianName === 'string' ? merged.persianName.replaceAll('دناوند', 'دِناوند') : merged.persianName,
      address: typeof merged.address === 'string' ? merged.address.replaceAll('دناوند', 'دِناوند') : merged.address
    };
  },
  setSettings: (s) => saveSiteSettingsToServer(s),

  // Customize Button Theme & MySQL-backed Customer Requests
  getCustomizeBtnConfig: () => ({ ...DEFAULT_CUSTOMIZE_BTN_CONFIG, ...readJSON(KEYS.CUSTOMIZE_BTN, {}) }),
  setCustomizeBtnConfig: (cfg) => writeJSON(KEYS.CUSTOMIZE_BTN, cfg),
  async loadCustomRequestsFromServer() {
    const result = await fetchAdminCustomRequests();
    if (result.ok) {
      customRequestsCache = Array.isArray(result.data?.requests?.items) ? result.data.requests.items : [];
      customRequestsLoaded = true;
      customRequestsStatus = 'ready';
      return { ok: true, status: 'ready' };
    }
    if (import.meta.env?.DEV) {
      customRequestsCache = readJSON(KEYS.CUSTOM_REQUESTS, []);
      customRequestsLoaded = true;
      customRequestsStatus = 'preview';
      return { ok: false, status: 'preview', message: result.message };
    }
    customRequestsCache = [];
    customRequestsLoaded = true;
    customRequestsStatus = 'unavailable';
    return { ok: false, status: 'unavailable', message: result.message };
  },
  getCustomRequests: () => customRequestsLoaded ? [...customRequestsCache] : (import.meta.env?.DEV ? readJSON(KEYS.CUSTOM_REQUESTS, []) : []),
  async addCustomRequest(req) {
    const result = await submitCustomRequest(req);
    if (result.ok) {
      customRequestsCache = [result.data.request, ...customRequestsCache];
      customRequestsLoaded = true;
      customRequestsStatus = 'ready';
      return result;
    }
    if (import.meta.env?.DEV) {
      customRequestsCache = [req, ...readJSON(KEYS.CUSTOM_REQUESTS, [])];
      writeJSON(KEYS.CUSTOM_REQUESTS, customRequestsCache);
      customRequestsLoaded = true;
      customRequestsStatus = 'preview';
      return { ok: true, status: 'preview', data: { request: req }, message: result.message };
    }
    return result;
  },
  async updateCustomRequestStatus(id, status) {
    const result = await updateAdminCustomRequestStatus(id, status);
    if (result.ok) customRequestsCache = customRequestsCache.map((item) => item.id === String(id) ? { ...item, status } : item);
    return result;
  },
  async deleteCustomRequest(id) {
    const result = await deleteAdminCustomRequest(id);
    if (result.ok) customRequestsCache = customRequestsCache.filter((item) => item.id !== String(id));
    else if (import.meta.env?.DEV) {
      customRequestsCache = customRequestsCache.filter((item) => item.id !== String(id));
      writeJSON(KEYS.CUSTOM_REQUESTS, customRequestsCache);
      return { ok: true, status: 'preview' };
    }
    return result;
  },

  // Trust Modal ("خرید مطمئن از دِناوند" — eNamad, Instagram & 4 custom sections)
  getTrustModalConfig: () => {
    const saved = readJSON(KEYS.TRUST_MODAL, null);
    if (!saved) return structuredClone(DEFAULT_TRUST_MODAL_CONFIG);
    const savedItems = Array.isArray(saved.items) ? saved.items : [];
    const items = DEFAULT_TRUST_MODAL_CONFIG.items.map((def, idx) => ({
      ...def,
      ...(savedItems[idx] || {})
    }));
    return {
      ...DEFAULT_TRUST_MODAL_CONFIG,
      ...saved,
      items
    };
  },
  setTrustModalConfig: (cfg) => writeJSON(KEYS.TRUST_MODAL, cfg),

  // Advanced Manual SEO Management System (Zero AI)
  getSeoSettings: () => ({
    ...DEFAULT_SEO_SETTINGS,
    ...(readJSON(KEYS.SEO_SETTINGS, {}) || {})
  }),
  setSeoSettings: (cfg) => writeJSON(KEYS.SEO_SETTINGS, { ...DEFAULT_SEO_SETTINGS, ...(cfg || {}) }),
  getSeoPages: () => {
    const saved = readJSON(KEYS.SEO_PAGES, null);
    if (!saved || typeof saved !== 'object') return structuredClone(DEFAULT_STATIC_PAGES_SEO);
    const merged = structuredClone(DEFAULT_STATIC_PAGES_SEO);
    for (const [k, v] of Object.entries(saved)) {
      if (v && typeof v === 'object') {
        merged[k] = merged[k] ? { ...merged[k], ...v } : v;
      }
    }
    return merged;
  },
  setSeoPages: (pagesMap) => writeJSON(KEYS.SEO_PAGES, pagesMap && typeof pagesMap === 'object' ? pagesMap : {}),
  getSeoRedirects: () => {
    const list = readJSON(KEYS.SEO_REDIRECTS, []);
    return Array.isArray(list) ? list : [];
  },
  setSeoRedirects: (list) => writeJSON(KEYS.SEO_REDIRECTS, Array.isArray(list) ? list : []),
  getSeoMediaAlts: () => {
    const map = readJSON(KEYS.SEO_MEDIA_ALTS, {});
    return map && typeof map === 'object' ? map : {};
  },
  setSeoMediaAlts: (map) => writeJSON(KEYS.SEO_MEDIA_ALTS, map && typeof map === 'object' ? map : {}),
  getResolvedImageAlt: (src, fallback = '') => {
    if (!src) return fallback;
    const map = readJSON(KEYS.SEO_MEDIA_ALTS, {});
    const val = map && typeof map === 'object' ? map[src] : '';
    return (typeof val === 'string' && val.trim()) ? val.trim() : fallback;
  },

  // Registration Popup (Non-sensitive UI preview draft & dismissal timestamps ONLY — never passwords or auth tokens)
  getRegPopupPreviewConfig: () => readJSON(KEYS.REG_POPUP_PREVIEW, null),
  setRegPopupPreviewConfig: (cfg) => writeJSON(KEYS.REG_POPUP_PREVIEW, cfg),
  getRegPopupState: () => {
    const s = readJSON(KEYS.REG_POPUP_STATE, {});
    return s && typeof s === 'object' ? s : {};
  },
  setRegPopupState: (state) => writeJSON(KEYS.REG_POPUP_STATE, state && typeof state === 'object' ? state : {}),

  // Demo Customer Account Profile (Strictly UI prototype only)
  getAccount: () => readJSON(KEYS.ACCOUNT, {
    loggedIn: false,
    name: 'آرش مهرابی',
    email: 'arash.demo@example.ir',
    phone: '۰۹۱۲۳۴۵۶۷۸۹',
    addresses: [
      {
        id: 'addr-1',
        title: 'منزل',
        province: 'تهران',
        city: 'تهران',
        address: 'خیابان فرشته، بن‌بست نمونه، پلاک ۱۴، واحد ۳',
        postalCode: '1965812345'
      }
    ]
  }),
  setAccount: (acc) => writeJSON(KEYS.ACCOUNT, acc)
};
