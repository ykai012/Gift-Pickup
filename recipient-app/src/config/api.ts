const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL || 'https://example.invalid').replace(/\/$/, '') + '/api/public/v1'

export type VoucherPreview = {
  public_code: string
  product_name: string
  items: { product_name: string; quantity: number }[]
  expires_at: string | null
  supports_pickup: boolean
  supports_shipping: boolean
}

export type RedemptionResult = {
  order_no: string
  status: string
  access_token: string
  access_token_expires_at: string
}

export type RedemptionOrder = {
  order_no: string
  delivery_method: 'pickup' | 'shipping'
  status: string
  items: { product_name: string; quantity: number }[]
  carrier_code: string | null
  tracking_number: string | null
  tracking?: { status: string; checked_at: string; tracks: { time: string; status: string; context: string }[] } | null
  package_weight_grams: number | null
  surcharge_due_cents: number
  surcharge_paid_cents: number
  created_at: string
  access_token_expires_at: string
  pickup_code_available?: boolean
}

export async function getLogisticsTracking(orderNo: string, accessToken: string): Promise<NonNullable<RedemptionOrder['tracking']>> {
  return request<NonNullable<RedemptionOrder['tracking']>>(`/redemptions/${encodeURIComponent(orderNo)}/tracking`, {
    method: 'GET', token: accessToken,
  })
}

export type SavedOrderAccess = { order_no: string; access_token: string; expires_at: string }
const SAVED_ORDER_STORAGE_KEY = 'gift-pickup-order-access-v1'

export function getSavedOrderAccess(): SavedOrderAccess | null {
  try {
    const value = uni.getStorageSync(SAVED_ORDER_STORAGE_KEY) as Partial<SavedOrderAccess> | null
    if (value && typeof value.order_no === 'string' && typeof value.access_token === 'string' && typeof value.expires_at === 'string'
      && /^[A-Za-z0-9-]{8,48}$/.test(value.order_no) && /^[a-f0-9]{64}$/.test(value.access_token)
      && Number.isFinite(Date.parse(value.expires_at)) && Date.parse(value.expires_at) > Date.now()) {
      return { order_no: value.order_no, access_token: value.access_token, expires_at: value.expires_at }
    }
    if (value) forgetOrderAccess()
  } catch { /* device storage may be unavailable; the order can still be used for this visit */ }
  return null
}

export function saveOrderAccess(value: SavedOrderAccess): boolean {
  try {
    uni.setStorageSync(SAVED_ORDER_STORAGE_KEY, value)
    return true
  } catch { return false }
}

export function forgetOrderAccess(): void {
  try { uni.removeStorageSync(SAVED_ORDER_STORAGE_KEY) } catch { /* best-effort local cleanup */ }
}

export type PickupStore = {
  code: string
  name: string
  province: string | null
  city: string | null
  district: string | null
  address: string | null
  phone: string | null
  opening_hours: string | null
}

export type ShippingRegion = { name: string; cities: { name: string; districts: string[] }[] }

export async function verifyVoucher(publicCode: string, secretCode: string): Promise<VoucherPreview> {
  return request<VoucherPreview>('/vouchers/verify', {
    method: 'POST',
    body: { public_code: publicCode.replace(/\s/g, ''), secret_code: secretCode },
  })
}

export async function createRedemption(payload: Record<string, unknown>): Promise<RedemptionResult> {
  return request<RedemptionResult>('/redemptions', {
    method: 'POST',
    body: payload,
  })
}

export async function getPickupStores(publicCode: string, secretCode: string): Promise<PickupStore[]> {
  return request<PickupStore[]>('/stores/available-for-pickup', {
    method: 'POST',
    body: { public_code: publicCode.replace(/\s/g, ''), secret_code: secretCode },
  })
}

export async function getShippingRegions(): Promise<ShippingRegion[]> {
  const response = await request<{ provinces: ShippingRegion[] }>('/shipping-regions', { method: 'GET' })
  return response.provinces
}

export async function getRedemption(orderNo: string, accessToken: string): Promise<RedemptionOrder> {
  return request<RedemptionOrder>(`/redemptions/${encodeURIComponent(orderNo)}`, {
    method: 'GET',
    token: accessToken,
  })
}

export async function cancelRedemption(orderNo: string, accessToken: string): Promise<{ status: string }> {
  return request<{ status: string }>(`/redemptions/${encodeURIComponent(orderNo)}/cancel`, {
    method: 'POST',
    token: accessToken,
  })
}

export async function getPickupCode(orderNo: string, accessToken: string): Promise<{ pickup_code: string }> {
  return request<{ pickup_code: string }>(`/redemptions/${encodeURIComponent(orderNo)}/pickup-code`, {
    method: 'POST',
    token: accessToken,
  })
}

export async function setSmsNotificationConsent(orderNo: string, accessToken: string, consented: boolean): Promise<void> {
  await request<{ registered: boolean }>(`/redemptions/${encodeURIComponent(orderNo)}/notification-subscription`, {
    method: 'POST', token: accessToken, body: { sms_consent: consented },
  })
}

export async function getWechatNotificationTemplates(orderNo: string, accessToken: string): Promise<string[]> {
  const response = await request<{ template_ids: string[] }>(`/redemptions/${encodeURIComponent(orderNo)}/notification-subscription`, {
    method: 'GET', token: accessToken,
  })
  return response.template_ids
}

export async function setWechatNotificationConsent(orderNo: string, accessToken: string, code: string, consents: Record<string, string>): Promise<void> {
  await request<{ registered: boolean }>(`/redemptions/${encodeURIComponent(orderNo)}/notification-subscription`, {
    method: 'POST', token: accessToken, body: { code, consents },
  })
}

async function request<T>(path: string, options: { method: 'GET' | 'POST'; body?: Record<string, unknown>; token?: string }): Promise<T> {
  const response = await new Promise<{ statusCode: number; data?: { data?: T; message?: string } }>((resolve, reject) => {
    uni.request({
      url: `${API_BASE_URL}${path}`,
      method: options.method,
      header: {
        'content-type': 'application/json',
        accept: 'application/json',
        ...(options.token ? { Authorization: `Bearer ${options.token}` } : {}),
      },
      data: options.body,
      success: resolve,
      fail: reject,
    })
  })

  if (response.statusCode < 200 || response.statusCode >= 300 || !response.data?.data) {
    throw new Error(response.data?.message || '请求失败，请稍后再试')
  }

  return response.data.data
}
