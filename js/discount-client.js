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
    if (!type.includes('application/json')) return { ok: false, backendUnavailable: true, status: response.status, message: 'سرویس مدیریت تخفیف‌ها در دسترس نیست.' };
    const data = await response.json().catch(() => null);
    return response.ok ? { ok: true, status: response.status, data } : { ok: false, status: response.status, data, message: data?.message || 'درخواست مدیریت تخفیف ناموفق بود.' };
  } catch {
    return { ok: false, backendUnavailable: true, status: 0, message: 'ارتباط با سرویس مدیریت تخفیف برقرار نشد.' };
  }
}

export async function fetchAdminDiscountData() {
  const [campaigns, settings] = await Promise.all([
    request('/admin/discount-campaigns'),
    request('/admin/discount-settings')
  ]);
  if (!campaigns.ok) return { ...campaigns, campaigns: [], settings: null };
  if (!settings.ok) return { ...settings, campaigns: campaigns.data?.campaigns || [], settings: null };
  return {
    ok: true,
    campaigns: Array.isArray(campaigns.data?.campaigns) ? campaigns.data.campaigns : [],
    settings: settings.data?.settings || null
  };
}

export async function saveAdminDiscountCampaign(campaign, isNew = false) {
  return request(isNew ? '/admin/discount-campaigns' : `/admin/discount-campaigns/${encodeURIComponent(campaign.id)}`, {
    method: isNew ? 'POST' : 'PUT',
    body: JSON.stringify(campaign)
  });
}

export async function deleteAdminDiscountCampaign(id) {
  return request(`/admin/discount-campaigns/${encodeURIComponent(id)}`, { method: 'DELETE' });
}

export async function saveAdminDiscountSettings(settings) {
  return request('/admin/discount-settings', { method: 'PUT', body: JSON.stringify(settings) });
}
