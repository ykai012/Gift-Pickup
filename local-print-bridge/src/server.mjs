import http from 'node:http'
import { randomUUID } from 'node:crypto'
import { PrintBridgeClient } from 'print-bridge-sdk'
import NodeWebSocket from 'ws'
import { buildLabelHtml, LABEL_HEIGHT_MM, LABEL_WIDTH_MM } from './label.mjs'

const port = Number(process.env.PORT || 17891)
const apiBase = (process.env.API_BASE_URL || '').replace(/\/$/, '')
const allowedOrigin = process.env.ALLOWED_ORIGIN || ''
const bridgeSecret = process.env.LOCAL_PRINT_BRIDGE_SECRET || ''
const apiUrl = new URL(apiBase)
if (apiUrl.protocol !== 'https:' && !(apiUrl.protocol === 'http:' && apiUrl.hostname === '198.18.0.1' && apiUrl.port === '8081')) {
  throw new Error('Use HTTPS for the API, except loopback or the local synthetic trial host.')
}
if (!allowedOrigin) throw new Error('Configure the single allowed workbench Origin.')
if (!/^[a-f0-9]{64}$/.test(bridgeSecret)) throw new Error('Configure a 64-character lowercase hex LOCAL_PRINT_BRIDGE_SECRET matching the API.')

class OriginWebSocket extends NodeWebSocket {
  constructor(url) {
    super(url, { headers: { Origin: allowedOrigin } })
  }
}

const bridge = new PrintBridgeClient({ ip: '127.0.0.1', port: 17890, connectTimeoutMs: 3000, requestTimeoutMs: 5000, WebSocket: OriginWebSocket })
const json = (response, status, payload) => {
  response.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' })
  response.end(JSON.stringify(payload))
}
const readJson = async request => {
  let body = ''
  for await (const part of request) {
    body += part
    if (body.length > 64 * 1024) throw new Error('Request too large.')
  }
  return body ? JSON.parse(body) : {}
}
const localRequest = async (path, token, body, bridgeAuth = false) => {
  const response = await fetch(`${apiBase}/api/staff/v1${path}`, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}`, ...(bridgeAuth ? { 'X-Local-Print-Bridge': bridgeSecret } : {}) },
    body: JSON.stringify(body), cache: 'no-store',
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throw new Error(payload.message || `Print API returned ${response.status}.`)
  return payload.data ?? payload
}
http.createServer(async (request, response) => {
  const origin = request.headers.origin || ''
  if (origin !== allowedOrigin) {
    return json(response, 403, { message: 'This workbench Origin is not allowed.' })
  }
  response.setHeader('Access-Control-Allow-Origin', allowedOrigin)
  response.setHeader('Vary', 'Origin')
  response.setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
  response.setHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type')
  if (request.headers['access-control-request-private-network'] === 'true') response.setHeader('Access-Control-Allow-Private-Network', 'true')
  if (request.method === 'OPTIONS') { response.writeHead(204); return response.end() }
  if (request.socket.remoteAddress !== '127.0.0.1' && request.socket.remoteAddress !== '::1' && request.socket.remoteAddress !== '::ffff:127.0.0.1') {
    return json(response, 403, { message: 'The local bridge accepts loopback connections only.' })
  }
  let preparedBatchNo = ''
  let staffToken = ''
  try {
    if (request.method === 'GET' && request.url === '/printers') {
      await bridge.connect()
      return json(response, 200, { data: await bridge.getPrintersList() })
    }
    if (request.method === 'POST' && request.url === '/print') {
      const input = await readJson(request)
      if (!Number.isSafeInteger(input.sale_id) || typeof input.card_suffix !== 'string' || !/^\d{8}$/.test(input.card_suffix)) {
        return json(response, 422, { message: 'The sale or copy count is invalid.' })
      }
      if (!['label-30x15', 'label-40x30', 'label-40x25', 'gift-card', 'a4'].includes(input.paper) || !['classic', 'minimal'].includes(input.template) || !['single', 'grid'].includes(input.layout)
        || (input.printer !== '' && (typeof input.printer !== 'string' || input.printer.length > 160))) {
        return json(response, 422, { message: 'The print settings are invalid.' })
      }
      const bearer = request.headers.authorization || ''
      if (!/^Bearer [A-Za-z0-9|]+$/.test(bearer)) return json(response, 401, { message: 'A signed-in staff session is required.' })
      staffToken = bearer.slice('Bearer '.length)
      const job = await localRequest(`/sales/${input.sale_id}/print-batches`, staffToken, {
        idempotency_key: randomUUID(),
        card_suffix: input.card_suffix,
      })
      preparedBatchNo = job.batch_no
      const content = await localRequest(`/print-batches/${encodeURIComponent(job.batch_no)}/bridge-content`, staffToken, {}, true)
      const isA4 = input.paper === 'a4'
      const paper = isA4 ? { widthMm: 210, heightMm: 297 } : { widthMm: LABEL_WIDTH_MM, heightMm: LABEL_HEIGHT_MM }
      const html = buildLabelHtml(content.vouchers, isA4)
      await bridge.connect()
      const availablePrinters = await bridge.getPrintersList()
      const selectedPrinter = input.printer || availablePrinters.find(printer => printer.isVirtual)?.name || availablePrinters.find(printer => printer.isDefault)?.name
      if (!selectedPrinter || !availablePrinters.some(printer => printer.name === selectedPrinter)) {
        throw new Error('所选打印机当前不可用，请刷新本机打印机列表后重试。')
      }
      const accepted = await bridge.print({
        type: 'raw-html', jobId: job.batch_no, printerName: selectedPrinter,
        html, waitMs: 500, paper,
      })
      return json(response, 202, { data: { batch_no: job.batch_no, status: accepted.status, printer_name: selectedPrinter, voucher_count: content.vouchers.length } })
    }
    return json(response, 404, { message: 'Route not found.' })
  } catch (error) {
    if (preparedBatchNo && staffToken) {
      try {
        await localRequest(`/print-batches/${encodeURIComponent(preparedBatchNo)}/browser-fail`, staffToken, {
          outcome: 'unknown', reason_code: 'response_lost',
        })
      } catch { /* keep the server batch ready for operator inspection if closure also fails */ }
    }
    return json(response, 422, { message: error instanceof Error ? error.message : 'Print request failed.' })
  }
}).listen(port, '127.0.0.1', () => console.log(`Gift pickup local print bridge listening on 127.0.0.1:${port}`))
