const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL || 'https://example.invalid').replace(/\/$/, '') + '/api/staff/v1'

export type Staff = { id: number; name: string; username: string; role: string; store_id: number | null; permissions: string[] }
export type ManagedStaff = Staff & { status: 'active' | 'inactive'; last_login_at?: string | null; permission_overrides: Record<string, boolean> | null; permission_version: number }
export const hasPermission = (staff: Staff | null, key: string) => !!staff?.permissions?.includes(key)
export type PermissionRole = { key: string; label: string; editable: boolean; assignable: string[]; permissions: string[]; version: number }
export type PermissionMatrix = { catalog: Record<string, string>; roles: PermissionRole[] }
export const getPermissionMatrix = (): Promise<PermissionMatrix> => request('/permissions')
export const saveRolePermissions = (role: PermissionRole, reason: string): Promise<PermissionMatrix> => request(`/permissions/roles/${role.key}`, {
  method: 'PUT', body: { permissions: role.permissions, version: role.version, reason },
})
export const saveStaffPermissions = (staff: ManagedStaff, overrides: Record<string, boolean>, reason: string): Promise<unknown> => request(`/staff/${staff.id}/permissions`, {
  method: 'PUT', body: { overrides, version: staff.permission_version, reason },
})
export const exportLabels: Record<string, string> = { summary: '经营汇总', sales: '销售记录', orders: '订单记录', inventory: '当前库存', vouchers: '凭证状态', payments: '支付记录', refunds: '退款记录' }
export type ExportRecord = { id: number; staff_id: number; store_id: number | null; dataset: string; date_from: string; date_to: string; row_count: number; reason: string; created_at: string }
export const getExportHistory = (): Promise<ExportRecord[]> => request('/exports')
export async function downloadExport(dataset: string, input: Record<string, unknown>): Promise<void> {
  const token = sessionStorage.getItem('gift-pickup-token')
  const response = await fetch(`${API_BASE_URL}/exports/${encodeURIComponent(dataset)}`, {
    method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'text/csv, application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: JSON.stringify(input), cache: 'no-store',
  })
  if (!response.ok) {
    const result = await response.json().catch(() => ({}))
    throw new ApiError(responseErrorMessage(result, '导出失败，请缩小范围后重试。'), response.status)
  }
  const url = URL.createObjectURL(await response.blob())
  const link = document.createElement('a')
  try {
    link.href = url; link.download = `${dataset}-${input.from}-${input.to}.csv`
    document.body.appendChild(link); link.click()
  } finally { link.remove(); URL.revokeObjectURL(url) }
}
export type Store = {
  id: number; code: string; name: string; status: 'active' | 'inactive'
  province: string | null; city: string | null; district: string | null
  address: string | null; phone: string | null; opening_hours: string | null
}

export function getMe(): Promise<Staff> { return request('/me') }
export function getStores(): Promise<Store[]> { return request('/stores') }
export function saveStore(input: Record<string, unknown>, id?: number): Promise<Store> {
  return request(id ? `/stores/${id}` : '/stores', { method: id ? 'PATCH' : 'POST', body: input })
}
export function getStaff(): Promise<ManagedStaff[]> { return request('/staff') }
export function createStaff(input: Record<string, unknown>): Promise<ManagedStaff> {
  return request('/staff', { method: 'POST', body: input })
}
export function updateStaff(id: number, input: Record<string, unknown>): Promise<ManagedStaff> {
  return request(`/staff/${id}`, { method: 'PATCH', body: input })
}
export type IntegrationField = { label: string; type: 'text' | 'secret' | 'url'; secret?: boolean; max?: number }
export type IntegrationConfig = {
  key: string; label: string; provider: string; providers: string[]
  enabled: boolean; available: boolean; updated_at: string | null
  field_definitions: Record<string, IntegrationField>
  fields: Record<string, { value?: string; configured?: boolean; masked?: string }>
}
export function getIntegrationConfigs(): Promise<IntegrationConfig[]> { return request('/integrations') }
export function saveIntegrationConfig(key: string, input: Record<string, unknown>): Promise<IntegrationConfig> {
  return request(`/integrations/${encodeURIComponent(key)}`, { method: 'PUT', body: input })
}
export type Product = {
  id: number
  sku: string
  name: string
  price_cents: number
  validity_days: number | null
  supports_pickup: boolean
  supports_shipping: boolean
  status: string
}
export type InventoryRow = {
  store_id: number
  store_name: string
  product_id: number
  product_name: string
  on_hand: number
  reserved: number
}

export type FulfillmentOrder = {
  order_no: string
  status: string
  delivery_method: 'pickup' | 'shipping'
  product_name: string | null
  items: { product_name: string; quantity: number }[]
  store: { code: string; name: string } | null
  recipient_name: string
  recipient_phone: string
  shipping_address: Record<string, string> | string | null
  package_weight_grams: number | null
  surcharge_due_cents: number
  surcharge_paid_cents: number
  carrier_code: string | null
  tracking_number: string | null
  created_at: string
}

export type BrowserPrintSale = {
  sale_id: number
  sale_no: string
  store_id: number
  status: string
  receipt_no: string | null
  card_suffix: string | null
  card_status: string | null
  can_reprint: boolean
  reversible: boolean
  reverse_block_reason: string | null
  paid_amount_cents: number
  paid_at: string | null
  items: { product_name: string; quantity: number }[]
  print_batch: { batch_no: string; status: string; channel: 'browser' | 'bridge'; voucher_count: number; created_at: string } | null
}
export type SalesPolicy = { receipt_required: boolean }
export type SalePage = { data: BrowserPrintSale[]; current_page: number; last_page: number; total: number }
export type LocalPrinter = { name: string; isDefault?: boolean; isLocal?: boolean | null; isVirtual?: boolean | null }
export type BrowserPrintJob = {
  batch_no: string
  voucher_count: number
  printer_name?: string
}

export type OrderPage = { data: FulfillmentOrder[]; current_page: number; last_page: number; total: number }
export type ReportSummary = {
  period: { from: string; to: string }
  store_id: number | null
  sales: { count: number; paid_amount_cents: number; discount_cents: number }
  orders: { count: number; surcharge_due_cents: number; surcharge_paid_cents: number; by_status: { status: string; count: number }[] }
  vouchers: { status: string; count: number }[]
}

export function getReportSummary(from: string, to: string, storeId?: number): Promise<ReportSummary> {
  const query = new URLSearchParams({ from, to, ...(storeId ? { store_id: String(storeId) } : {}) })
  return request(`/reports/summary?${query}`)
}

export function getOrders(status: string, page: number): Promise<OrderPage> {
  const query = new URLSearchParams({ page: String(page), ...(status ? { status } : {}) })
  return request(`/redemptions?${query}`)
}

export function getOrder(orderNo: string): Promise<FulfillmentOrder> {
  return request(`/redemptions/${encodeURIComponent(orderNo)}`)
}

export function performOrderAction(orderNo: string, action: 'prepare' | 'shipping-quote' | 'pickup/verify' | 'shipment' | 'complete', body: Record<string, unknown> = {}): Promise<Record<string, unknown>> {
  return request(`/redemptions/${encodeURIComponent(orderNo)}/${action}`, { method: 'POST', body })
}

export class ApiError extends Error {
  constructor(message: string, readonly status: number) {
    super(message)
  }
}

const validationFieldLabels: Record<string, string> = {
  receipt_reference: '入库备注', store_id: '门店', product_id: '商品', quantity: '数量',
  sku: '商品编码', name: '名称', price_cents: '售价', validity_days: '有效期',
  username: '员工账号', password: '密码', device_name: '设备名称', phone: '手机号',
  recipient_name: '联系人姓名', recipient_phone: '联系手机号', tracking_number: '运单号',
  carrier_code: '承运商代码', package_weight_grams: '包裹重量', reason: '操作原因',
  from: '开始日期', to: '结束日期', date_from: '开始日期', date_to: '结束日期',
}

function responseErrorMessage(result: Record<string, any>, fallback: string): string {
  const errors = result.errors
  if (errors && typeof errors === 'object') {
    const messages = Object.entries(errors).flatMap(([attribute, value]) => {
      const key = attribute.split('.').pop() || attribute
      const label = validationFieldLabels[key] || key.replace(/_/g, ' ')
      return (Array.isArray(value) ? value : [value])
        .filter((message): message is string => typeof message === 'string')
        .map(message => {
          let match = message.match(/^The .+? field must be at least (\d+) characters?\.?$/i)
          if (match) return `「${label}」至少填写 ${match[1]} 个字符。`
          match = message.match(/^The .+? field must not be greater than (\d+) characters?\.?$/i)
          if (match) return `「${label}」不能超过 ${match[1]} 个字符。`
          match = message.match(/^The .+? field is required\.?$/i)
          if (match) return `请填写「${label}」。`
          match = message.match(/^The .+? field must be an integer\.?$/i)
          if (match) return `「${label}」必须填写整数。`
          match = message.match(/^The .+? field must be a number\.?$/i)
          if (match) return `「${label}」必须填写数字。`
          match = message.match(/^The .+? field must be at least (\d+)\.?$/i)
          if (match) return `「${label}」不能小于 ${match[1]}。`
          match = message.match(/^The .+? field must not be greater than (\d+)\.?$/i)
          if (match) return `「${label}」不能大于 ${match[1]}。`
          match = message.match(/^The .+? has already been taken\.?$/i)
          if (match) return `「${label}」已被使用，请更换。`
          return message
        })
    })
    if (messages.length) return [...new Set(messages)].join(' ')
  }
  return typeof result.message === 'string' ? result.message : fallback
}

export async function login(username: string, password: string): Promise<{ token: string; staff: Staff }> {
  return request('/login', { method: 'POST', body: { username, password, device_name: 'admin-web' }, auth: false })
}

export async function getProducts(): Promise<Product[]> {
  return request('/products')
}

export async function getInventory(): Promise<InventoryRow[]> {
  return request('/inventory')
}

export async function createProduct(input: Record<string, unknown>): Promise<Product> {
  return request('/products', { method: 'POST', body: input })
}

export async function receiveStock(input: Record<string, unknown>): Promise<{ message: string }> {
  return request('/inventory/receipts', { method: 'POST', body: input })
}

export async function createSale(input: Record<string, unknown>): Promise<Record<string, unknown>> {
  return request('/sales', { method: 'POST', body: input })
}
export const getSalesPolicy = (): Promise<SalesPolicy> => request('/sales/settings')
export const saveSalesPolicy = (receiptRequired: boolean): Promise<SalesPolicy> => request('/sales/settings', { method: 'PUT', body: { receipt_required: receiptRequired } })
export const reverseSale = (saleId: number, reason: string): Promise<{ status: string }> => request(`/sales/${saleId}/reverse`, { method: 'POST', body: { reason } })

export function getSales(page = 1): Promise<SalePage> {
  return request(`/sales?page=${page}`)
}
const LOCAL_PRINT_BRIDGE_URL = 'http://127.0.0.1:17891'
export async function getLocalPrinters(): Promise<LocalPrinter[]> {
  const response = await fetch(`${LOCAL_PRINT_BRIDGE_URL}/printers`, { headers: { Accept: 'application/json' }, cache: 'no-store' })
  const result = await response.json().catch(() => ({}))
  if (!response.ok) throw new ApiError(typeof result.message === 'string' ? result.message : '本机打印桥接未连接。', response.status)
  return result.data ?? result
}
export async function submitLocalPrint(input: { sale_id: number; card_suffix: string; printer: string; paper: string; template: string; layout: string }): Promise<BrowserPrintJob> {
  const token = sessionStorage.getItem('gift-pickup-token')
  const response = await fetch(`${LOCAL_PRINT_BRIDGE_URL}/print`, {
    method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: JSON.stringify(input), cache: 'no-store',
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok) throw new ApiError(typeof result.message === 'string' ? result.message : '本机打印任务提交失败。', response.status)
  return result.data ?? result
}

export type PreprintedCard = { id: number; batch_id: number; suffix: string; status: string; store_id: number | null; sale_id: number | null; received_at: string | null; void_reason: string | null }
export type CardPage = { data: PreprintedCard[]; current_page: number; last_page: number; total: number }
export type CardBatch = { id: number; batch_no: string; quantity: number; created_at: string; counts: { status: string; quantity: number }[] }
export const getPreprintedCards = (suffix = '', status = '', page = 1): Promise<CardPage> => request(`/preprinted-cards?${new URLSearchParams({ page: String(page), ...(suffix ? { suffix } : {}), ...(status ? { status } : {}) })}`)
export const getCardBatches = (): Promise<CardBatch[]> => request('/preprinted-card-batches')
export const retireCardBatch = (batchId: number, reason: string): Promise<{ retired_count: number }> => request(`/preprinted-card-batches/${batchId}/retire`, { method: 'POST', body: { reason } })
export type ReceiveCardResult = PreprintedCard & { already_received?: boolean }
export const receiveCard = (suffix: string, storeId: number, batchId?: number): Promise<ReceiveCardResult> => request('/preprinted-cards/receive', { method: 'POST', body: { suffix, store_id: storeId, ...(batchId ? { batch_id: batchId } : {}) } })
export type ReceiveManifestResult = {
  committed: boolean
  batch_id: number
  batch_no: string
  batch_total: number
  submitted_count: number
  new_count: number
  duplicate_count: number
  error_count: number
  duplicate_suffixes: string[]
  errors: { suffix: string; reason: string; message: string }[]
  missing_count: number
  missing_suffixes: string[]
  counts: Record<string, number>
}
export const receiveCardManifest = (batchId: number, storeId: number, suffixes: string[], commit = false): Promise<ReceiveManifestResult> => request('/preprinted-cards/receive-batch', {
  method: 'POST', body: { batch_id: batchId, store_id: storeId, suffixes, commit },
})
export const retireCard = (suffix: string, reason: string, sampleSecret?: string): Promise<{ status: string; sample_matches: boolean | null }> => request('/preprinted-cards/retire', { method: 'POST', body: { suffix, reason, ...(sampleSecret ? { sample_secret: sampleSecret } : {}) } })
export async function generateFactoryCards(quantity: number, requestKey: string): Promise<void> {
  const token = sessionStorage.getItem('gift-pickup-token')
  const response = await fetch(`${API_BASE_URL}/preprinted-card-batches`, {
    method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'text/csv, application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: JSON.stringify({ quantity, request_key: requestKey }), cache: 'no-store',
  })
  if (!response.ok) {
    const result = await response.json().catch(() => ({}))
    throw new ApiError(responseErrorMessage(result, '生成制卡文件失败。'), response.status)
  }
  const fileName = response.headers.get('Content-Disposition')?.match(/filename="([A-Za-z0-9.-]+)"/)?.[1] || 'factory-cards.csv'
  const url = URL.createObjectURL(await response.blob())
  const link = document.createElement('a')
  try { link.href = url; link.download = fileName; document.body.appendChild(link); link.click() }
  finally { link.remove(); URL.revokeObjectURL(url) }
}
export function prepareBrowserPrint(): never {
  throw new Error('兑换码必须通过本机打印桥接领取。')
}
export function confirmBrowserPrint(batchNo: string): Promise<{ status: string }> {
  return request(`/print-batches/${encodeURIComponent(batchNo)}/browser-confirm`, { method: 'POST', body: {} })
}
export function failBrowserPrint(batchNo: string, outcome: 'failed' | 'unknown', reasonCode: 'printer_error' | 'response_lost' | 'operator_cancelled'): Promise<{ status: string; codes_voided: boolean }> {
  return request(`/print-batches/${encodeURIComponent(batchNo)}/browser-fail`, { method: 'POST', body: { outcome, reason_code: reasonCode } })
}


export function clearSession() {
  sessionStorage.removeItem('gift-pickup-token')
  sessionStorage.removeItem('gift-pickup-staff')
}

async function request<T>(
  path: string,
  options: { method?: string; body?: Record<string, unknown>; auth?: boolean } = {},
): Promise<T> {
  const token = sessionStorage.getItem('gift-pickup-token')
  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: options.method ?? 'GET',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(options.auth === false || !token ? {} : { Authorization: `Bearer ${token}` }),
    },
    body: options.body ? JSON.stringify(options.body) : undefined,
    cache: 'no-store',
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok) throw new ApiError(responseErrorMessage(result, '请求失败，请检查填写内容后重试。'), response.status)
  return result.data ?? result
}

export async function logout(): Promise<void> {
  await request('/logout', { method: 'POST' })
}
