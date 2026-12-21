<template>
  <section class="panel">
    <div class="panel-heading"><div><h2>经营汇总</h2><p class="muted">最多查询连续 32 天（北京时间）。销售按收款日统计，订单按申请日统计，状态为当前状态。</p></div><button class="secondary" :disabled="busy" @click="load">刷新</button></div>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <form class="inline-form report-filters" @submit.prevent="load">
      <label>开始日期<input v-model="from" type="date" required /><small class="field-hint">选择统计区间的第一天。</small></label>
      <label>结束日期<input v-model="to" type="date" required /><small class="field-hint">含当天；最多查询连续 32 天。</small></label>
      <label v-if="canChooseStore">统计门店<select v-model="storeId"><option value="">全部门店</option><option v-for="store in stores" :key="store.id" :value="String(store.id)">{{ store.name }}</option></select><small class="field-hint">不选择门店时汇总你有权限查看的全部门店。</small></label>
      <button class="primary" :disabled="busy">{{ busy ? '查询中…' : '查询汇总' }}</button>
    </form>
    <template v-if="summary">
      <p class="muted">统计区间：{{ summary.period.from }} 至 {{ summary.period.to }}<span v-if="summary.store_id"> · 门店编号 {{ summary.store_id }}</span></p>
      <div class="report-cards">
        <article><span>已收款销售</span><strong>{{ summary.sales.count }} 笔</strong><small>实收 ¥{{ money(summary.sales.paid_amount_cents) }} · 优惠 ¥{{ money(summary.sales.discount_cents) }}</small></article>
        <article><span>兑换申请</span><strong>{{ summary.orders.count }} 单</strong><small>应补 ¥{{ money(summary.orders.surcharge_due_cents) }} · 已付 ¥{{ money(summary.orders.surcharge_paid_cents) }}</small></article>
        <article><span>所选销售的凭证记录</span><strong>{{ summary.vouchers.reduce((total, row) => total + row.count, 0) }} 张</strong><small>含待打印和作废记录；{{ summary.vouchers.map(row => `${voucherLabel(row.status)} ${row.count}`).join(' · ') || '暂无记录' }}</small></article>
      </div>
      <h3>订单状态</h3>
      <div class="table-wrap"><table><thead><tr><th>状态</th><th>数量</th></tr></thead><tbody>
        <tr v-for="row in summary.orders.by_status" :key="row.status"><td>{{ statusLabel(row.status) }}</td><td>{{ row.count }}</td></tr>
        <tr v-if="!summary.orders.by_status.length"><td colspan="2" class="empty">该区间暂无订单</td></tr>
      </tbody></table></div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, getReportSummary, getStores, hasPermission, type ReportSummary, type Store, type Staff } from './api'

const props = defineProps<{ actor: Staff }>()
const emit = defineEmits<{ expired: [] }>()
const canChooseStore = computed(() => props.actor.store_id === null && hasPermission(props.actor, 'stores.view'))
const busy = ref(false)
const error = ref('')
const from = ref('')
const to = ref('')
const storeId = ref('')
const stores = ref<Store[]>([])
const summary = ref<ReportSummary | null>(null)

const dateValue = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
const money = (cents: number) => (cents / 100).toFixed(2)
const statusLabel = (status: string) => ({ pending_preparation: '待备货', awaiting_weight: '待称重', awaiting_surcharge_payment: '待补邮费', ready_to_ship: '待发货', ready_for_pickup: '待自提', shipped: '运输中', completed: '已完成', cancelled: '已取消', cancellation_pending_refund: '退款处理中' } as Record<string, string>)[status] || status
const voucherLabel = (status: string) => ({ active: '可兑换', printing: '待打印', redeemed: '已兑换', voided: '已作废', locked: '已锁定', expired: '已过期' } as Record<string, string>)[status] || status

async function load() {
  if (busy.value || !from.value || !to.value) return
  busy.value = true; error.value = ''; summary.value = null
  try { summary.value = await getReportSummary(from.value, to.value, storeId.value ? Number(storeId.value) : undefined) }
  catch (reason) {
    if (reason instanceof ApiError && reason.status === 401) emit('expired')
    error.value = reason instanceof Error ? reason.message : '报表暂时无法加载。'
  } finally { busy.value = false }
}

onMounted(async () => {
  const today = new Date()
  to.value = dateValue(today)
  from.value = dateValue(new Date(today.getFullYear(), today.getMonth(), 1))
  if (canChooseStore.value) {
    try { stores.value = await getStores() } catch (reason) {
      if (reason instanceof ApiError && reason.status === 401) emit('expired')
      error.value = reason instanceof Error ? reason.message : '门店列表加载失败。'
      return
    }
  }
  await load()
})
</script>
