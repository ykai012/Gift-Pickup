<template>
  <section class="panel">
    <div class="panel-heading">
      <div><h2>订单履约</h2><p class="muted">按订单备货、称重和交付；仅显示有权限的门店。</p></div>
      <button class="secondary" :disabled="busy" @click="load(page)">刷新</button>
    </div>
    <form class="inline-form" @submit.prevent="load(1)">
      <label>订单状态<select v-model="filter" :disabled="busy"><option value="">全部状态</option><option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option></select></label>
      <button class="secondary" :disabled="busy">查询</button>
    </form>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <p v-if="success" class="notice success" role="status">{{ success }}</p>
    <div class="table-wrap"><table><thead><tr><th>订单 / 商品</th><th>门店</th><th>收件人</th><th>方式 / 状态</th><th>补差价</th><th>操作</th></tr></thead><tbody>
      <tr v-for="order in orders" :key="order.order_no">
         <td>{{ order.order_no }}<small v-for="item in order.items" :key="item.product_name">{{ item.product_name }} × {{ item.quantity }}</small></td>
        <td>{{ order.store?.name || '—' }}</td>
        <td>{{ order.recipient_name }}<small>{{ order.recipient_phone }}</small></td>
        <td>{{ order.delivery_method === 'pickup' ? '门店自提' : '快递邮寄' }}<small><span class="status-badge" :class="{ 'is-waiting': !['completed', 'cancelled'].includes(order.status), 'is-muted': order.status === 'cancelled' }">{{ statusLabel(order.status) }}</span></small></td>
        <td>应补 ¥{{ money(order.surcharge_due_cents) }}<small>待付 ¥{{ money(Math.max(0, order.surcharge_due_cents - order.surcharge_paid_cents)) }} · 已付 ¥{{ money(order.surcharge_paid_cents) }}</small></td>
        <td><button v-if="!['completed', 'cancelled', 'cancellation_pending_refund'].includes(order.status)" class="secondary" :disabled="busy" @click="openOrder(order.order_no)">查看处理</button></td>
      </tr>
      <tr v-if="!orders.length"><td colspan="6" class="empty">{{ busy ? '正在加载…' : '暂无符合条件的订单' }}</td></tr>
    </tbody></table></div>
    <div class="order-pagination"><button class="secondary" :disabled="busy || page <= 1" @click="load(page - 1)">上一页</button><span>第 {{ page }} / {{ lastPage }} 页 · {{ total }} 单</span><button class="secondary" :disabled="busy || page >= lastPage" @click="load(page + 1)">下一页</button></div>

    <article v-if="selected" class="result-box order-detail">
       <div class="panel-heading"><div><h2>礼品订单</h2><p>{{ selected.order_no }} · {{ statusLabel(selected.status) }}</p></div><button class="quiet" :disabled="busy" @click="selected = null">关闭资料</button></div>
       <p>礼品内容：{{ selected.items.map(item => `${item.product_name} × ${item.quantity}`).join('、') }}</p>
      <p>收件人：{{ selected.recipient_name }} · {{ selected.recipient_phone }}</p>
      <p v-if="selected.delivery_method === 'shipping'">收件地址：{{ formatAddress(selected.shipping_address) }}</p>
      <p v-else>自提门店：{{ selected.store?.name }}</p>
      <p v-if="selected.package_weight_grams !== null">打包实重：{{ selected.package_weight_grams }} 克 · 应补 ¥{{ money(selected.surcharge_due_cents) }} · 已付 ¥{{ money(selected.surcharge_paid_cents) }}</p>
      <p v-if="selected.tracking_number">承运商：{{ selected.carrier_code }} · 运单号：{{ selected.tracking_number }}</p>

      <div class="order-actions" v-if="selected.status === 'pending_preparation' && can('orders.prepare')"><button class="primary" :disabled="busy" @click="act('prepare')">开始备货</button><span class="muted">开始后顾客将无法自助取消。</span></div>
      <form v-if="selected.status === 'awaiting_weight' && can('orders.quote')" class="inline-form order-actions" @submit.prevent="act('shipping-quote', { package_weight_grams: weight })">
        <label>包裹打包后实重（克）<input v-model.number="weight" type="number" min="1" max="100000" step="1" placeholder="例如 1850" required /><small class="field-hint">按克称重；邮费含 1 公斤，之后每开始 1 公斤加收 10 元。</small></label><button class="primary" :disabled="busy">确认重量并计费</button>
      </form>
      <p v-if="selected.status === 'awaiting_surcharge_payment'" class="notice">应补差价 ¥{{ money(selected.surcharge_due_cents) }}。支付接入尚未完成，订单会保持待补差价状态；请勿手工改状态或发货。</p>
      <form v-if="selected.status === 'ready_to_ship' && can('orders.ship')" class="inline-form order-actions" @submit.prevent="act('shipment', { carrier_code: carrier, tracking_number: tracking })">
        <label>承运商代码<input v-model.trim="carrier" minlength="2" maxlength="32" placeholder="例如 sf、yto" pattern="[a-zA-Z0-9_-]{2,32}" required /><small class="field-hint">填写承运商代码（如 sf 表示顺丰，yto 表示圆通）。</small></label>
        <label>快递运单号<input v-model.trim="tracking" minlength="6" maxlength="80" pattern="[a-zA-Z0-9-]{6,80}" placeholder="填写快递面单上的运单号" required /><small class="field-hint">请核对面单号码；确认后顾客可查看物流单号。</small></label><button class="primary" :disabled="busy">确认发货</button>
      </form>
      <form v-if="selected.status === 'ready_for_pickup' && can('orders.pickup')" class="inline-form order-actions" @submit.prevent="act('pickup/verify', { pickup_code: pickupCode.trim().toUpperCase().replace(/[\s-]/g, '') })">
        <label>顾客出示的自提码<input v-model="pickupCode" maxlength="32" autocomplete="off" placeholder="请顾客打开订单查看自提码" required /><small class="field-hint">核对顾客订单页面上的自提码；核销成功后订单即完成。</small></label><button class="primary" :disabled="busy">核销并交付礼品</button>
      </form>
      <div class="order-actions" v-if="selected.status === 'shipped' && can('orders.complete')"><button class="primary" :disabled="busy" @click="act('complete')">确认已签收</button></div>
    </article>
  </section>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ApiError, getOrder, getOrders, hasPermission, performOrderAction, type FulfillmentOrder, type Staff } from './api'

const emit = defineEmits<{ expired: [] }>()
const props = defineProps<{ actor: Staff }>()
const can = (key: string) => hasPermission(props.actor, key)
const orders = ref<FulfillmentOrder[]>([])
const selected = ref<FulfillmentOrder | null>(null)
const filter = ref('pending_preparation')
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const busy = ref(false)
const error = ref('')
const success = ref('')
const weight = ref<number | ''>('')
const carrier = ref('')
const tracking = ref('')
const pickupCode = ref('')
const statuses: Record<string, string> = { pending_preparation: '待备货', awaiting_weight: '待称重', awaiting_surcharge_payment: '待补差价', ready_to_ship: '待发货', ready_for_pickup: '待自提', shipped: '运输中', cancellation_pending_refund: '退款处理中' }
const statusLabel = (status: string) => ({ ...statuses, completed: '已完成', cancelled: '已取消' } as Record<string, string>)[status] || status
const money = (cents: number) => (cents / 100).toFixed(2)
const formatAddress = (address: FulfillmentOrder['shipping_address']) => typeof address === 'string' ? address : address ? ['province', 'city', 'district', 'detail'].map(key => address[key]).filter(Boolean).join(' ') : '—'

function failure(reason: unknown) {
  if (reason instanceof ApiError && reason.status === 401) { selected.value = null; orders.value = []; emit('expired') }
  error.value = reason instanceof Error ? reason.message : '操作失败，请刷新订单后重试。'
}

async function fetchOrders(targetPage: number) {
  const result = await getOrders(filter.value, targetPage)
  orders.value = result.data; page.value = result.current_page; lastPage.value = result.last_page; total.value = result.total
}

async function load(targetPage: number) {
  if (busy.value) return
  busy.value = true; error.value = ''; selected.value = null
  try { await fetchOrders(targetPage) } catch (reason) { failure(reason) } finally { busy.value = false }
}

async function openOrder(orderNo: string) {
  if (busy.value) return
  busy.value = true; error.value = ''; success.value = ''; selected.value = null
  weight.value = ''; carrier.value = ''; tracking.value = ''; pickupCode.value = ''
  try { selected.value = await getOrder(orderNo) } catch (reason) { failure(reason) } finally { busy.value = false }
}

async function act(action: Parameters<typeof performOrderAction>[1], body: Record<string, unknown> = {}) {
  if (busy.value || !selected.value) return
  const prompts: Record<string, string> = { prepare: '确认开始备货？开始后顾客将无法自助取消。', shipment: '确认包裹已交给快递，并使用所填运单号发货？', 'pickup/verify': '确认核销自提码并向顾客交付礼品？', complete: '确认已核实顾客签收？' }
  if (prompts[action] && !window.confirm(prompts[action])) return
  busy.value = true; error.value = ''; success.value = ''
  const orderNo = selected.value.order_no
  try {
    await performOrderAction(orderNo, action, body)
    pickupCode.value = ''
    selected.value = null
    success.value = '订单处理成功。'
    await fetchOrders(page.value)
  } catch (reason) {
    pickupCode.value = ''; selected.value = null
    failure(reason)
  } finally { busy.value = false }
}

onMounted(() => load(1))
</script>
