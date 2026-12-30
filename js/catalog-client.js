/**
 * DENAVAND — Server-backed catalog API client.
 * No catalog records or admin credentials are persisted in browser storage.
 */

const BASE = '/api';
const ENDPOINTS = {
  products: `${BASE}/catalog/products`,
  categories: `${BASE}/catalog/categories`,
  adminProducts: `${BASE}/admin/catalog/products`,
  adminCategories: `${BASE}/admin/catalog/categories`,
  adminMedia: `${BASE}/admin/catalog/media`
};

async function request(url, options = {}) {
  try {
    const response = await fetch(url, {
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {})
      },
      ...options
    });
    const contentType = response.headers.get('content-type') || '';
    if (!contentType.includes('application/json')) {
      return {
        ok: false,
        backendUnavailable: true,
        status: response.status,
        data: null,
        message: 'سرویس کاتالوگ PHP و MySQL روی این محیط فعال نیست.'
      };
    }
    const data = await response.json().catch(() => null);
    if (!response.ok) {
      return {
        ok: false,
        backendUnavailable: false,
        status: response.status,
        data,
        message: data?.message || 'درخواست کاتالوگ با خطا مواجه شد.'
      };
    }
    return { ok: true, backendUnavailable: false, status: response.status, data };
  } catch {
    return {
      ok: false,
      backendUnavailable: true,
      status: 0,
      data: null,
      message: 'ارتباط با سرویس کاتالوگ برقرار نشد.'
    };
  }
}

function queryString(filters = {}) {
  const params = new URLSearchParams();
  for (const key of ['category', 'q', 'material', 'productType', 'collection', 'maxPrice', 'sort', 'limit', 'offset']) {
    if (filters[key] !== undefined && filters[key] !== null && filters[key] !== '' && !((key === 'category' || key === 'productType') && filters[key] === 'all')) params.set(key, String(filters[key]));
  }
  if (Array.isArray(filters.materials) && filters.materials.length) params.set('materials', filters.materials.join(','));
  if (filters.featured) params.set('featured', '1');
  if (filters.customizable) params.set('customizable', '1');
  if (filters.available) params.set('available', '1');
  const value = params.toString();
  return value ? `?${value}` : '';
}

export function fetchCatalogProducts(filters = {}) {
  return request(ENDPOINTS.products + queryString(filters), { method: 'GET' });
}

export function fetchCatalogProduct(idOrSlug) {
  return request(`${ENDPOINTS.products}/${encodeURIComponent(idOrSlug)}`, { method: 'GET' });
}

export function fetchCatalogCategories() {
  return request(ENDPOINTS.categories, { method: 'GET' });
}

export function fetchAdminCatalogProducts(filters = {}) {
  return request(ENDPOINTS.adminProducts + queryString(filters), { method: 'GET' });
}

export function createCatalogProduct(product) {
  return request(ENDPOINTS.adminProducts, { method: 'POST', body: JSON.stringify(product) });
}

export function updateCatalogProduct(id, product) {
  return request(`${ENDPOINTS.adminProducts}/${encodeURIComponent(id)}`, { method: 'PUT', body: JSON.stringify(product) });
}

export function deleteCatalogProduct(id) {
  return request(`${ENDPOINTS.adminProducts}/${encodeURIComponent(id)}`, { method: 'DELETE' });
}

export function createCatalogCategory(category) {
  return request(ENDPOINTS.adminCategories, { method: 'POST', body: JSON.stringify(category) });
}

export function updateCatalogCategory(id, category) {
  return request(`${ENDPOINTS.adminCategories}/${encodeURIComponent(id)}`, { method: 'PUT', body: JSON.stringify(category) });
}

export function deleteCatalogCategory(id) {
  return request(`${ENDPOINTS.adminCategories}/${encodeURIComponent(id)}`, { method: 'DELETE' });
}

export function uploadCatalogImage(dataUrl) {
  return request(ENDPOINTS.adminMedia, {
    method: 'POST',
    body: JSON.stringify({ dataUrl })
  });
}

export function updateCatalogProductInventory(id, stock) {
  return request(`${ENDPOINTS.adminProducts}/${encodeURIComponent(id)}/inventory`, {
    method: 'PATCH',
    body: JSON.stringify({ stock })
  });
}

export function updateCatalogProductProduction(id, { readyToShip, shippingDays }) {
  return request(`${ENDPOINTS.adminProducts}/${encodeURIComponent(id)}/production`, {
    method: 'PATCH',
    body: JSON.stringify({ readyToShip, shippingDays })
  });
}
