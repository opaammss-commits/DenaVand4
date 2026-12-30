const API = '/api';

async function request(path, options = {}) {
  try {
    const response = await fetch(`${API}${path}`, {
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {})
      },
      ...options
    });
    const type = response.headers.get('content-type') || '';
    if (!type.includes('application/json')) {
      return { ok: false, backendUnavailable: true, status: response.status, message: 'پاسخ معتبر از سرویس سفارش‌ها دریافت نشد.' };
    }
    const data = await response.json().catch(() => null);
    return response.ok
      ? { ok: true, status: response.status, data }
      : { ok: false, status: response.status, data, message: data?.message || 'درخواست ناموفق بود.' };
  } catch {
    return { ok: false, backendUnavailable: true, status: 0, message: 'ارتباط با سرویس سفارش‌ها برقرار نشد.' };
  }
}

export async function fetchAdminOrders(filters = {}) {
  const q = new URLSearchParams();
  for (const key of ['q', 'status', 'limit', 'offset']) {
    if (filters[key] !== undefined && filters[key] !== '') q.set(key, String(filters[key]));
  }
  const res = await request(`/admin/orders${q.size ? `?${q}` : ''}`);
  return { ...res, items: Array.isArray(res.data?.items) ? res.data.items : [], total: Number(res.data?.total || 0) };
}

export async function updateAdminOrderStatus(id, status, note = '') {
  return request(`/admin/orders/${encodeURIComponent(id)}/status`, {
    method: 'PATCH',
    body: JSON.stringify({ status, note })
  });
}

export async function verifyAdminManualPayment(id, referenceId, note = '') {
  return request(`/admin/orders/${encodeURIComponent(id)}/manual-payment`, {
    method: 'PATCH',
    body: JSON.stringify({ referenceId, note })
  });
}

export async function fetchAdminCustomers(filters = {}) {
  const q = new URLSearchParams();
  for (const key of ['limit', 'offset']) {
    if (filters[key] !== undefined) q.set(key, String(filters[key]));
  }
  const res = await request(`/admin/customers${q.size ? `?${q}` : ''}`);
  return { ...res, items: Array.isArray(res.data?.items) ? res.data.items : [] };
}

export async function fetchAdminCheckoutSettings() {
  const res = await request('/admin/settings/checkout');
  return { ...res, settings: res.data?.settings || null };
}

export async function saveAdminCheckoutSettings(settings) {
  return request('/admin/settings/checkout', {
    method: 'PUT',
    body: JSON.stringify(settings)
  });
}

export async function fetchCustomerOrders(filters = {}) {
  const q = new URLSearchParams();
  for (const key of ['limit', 'offset']) if (filters[key] !== undefined) q.set(key, String(filters[key]));
  const res = await request(`/account/orders${q.size ? `?${q}` : ''}`);
  return { ...res, items: Array.isArray(res.data?.items) ? res.data.items : [] };
}

export async function fetchCustomerProfile() {
  const res = await request('/account/profile');
  return { ...res, profile: res.data?.profile || null };
}

export async function updateCustomerProfile(profile) {
  const res = await request('/account/profile', { method: 'PUT', body: JSON.stringify(profile) });
  return { ...res, profile: res.data?.profile || null };
}

export async function createCustomerAddress(address) {
  const res = await request('/account/addresses', { method: 'POST', body: JSON.stringify(address) });
  return { ...res, address: res.data?.address || null };
}

export async function updateCustomerAddress(id, address) {
  const res = await request(`/account/addresses/${encodeURIComponent(id)}`, { method: 'PUT', body: JSON.stringify(address) });
  return { ...res, address: res.data?.address || null };
}

export async function deleteCustomerAddress(id) {
  return request(`/account/addresses/${encodeURIComponent(id)}`, { method: 'DELETE' });
}
