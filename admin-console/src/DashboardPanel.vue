<template>
  <div class="dashboard">
    <section class="welcome-banner">
      <div class="welcome-copy"><span class="eyebrow">A LITTLE GIFT, A LOT OF JOY</span><h2>让每一份心意，<br />都有美好的抵达。</h2><p>从一张礼品卡开始，把销售、兑换和交付安排得井井有条。</p><button v-if="can('sales.create')" class="primary" @click="emit('navigate', 'sales')">登记一笔销售 <UiIcon name="arrow" :size="17" /></button><button v-else-if="can('orders.view')" class="primary" @click="emit('navigate', 'orders')">查看待办订单 <UiIcon name="arrow" :size="17" /></button></div>
      <GiftArt />
      <span class="banner-note">每一份礼物，都值得被认真对待</span>
    </section>

    <div class="section-heading"><div><h2>今日经营概览</h2><p>掌握今天的业务进展，从容开启一天</p></div><button class="quiet icon-button" :disabled="busy" @click="load"><UiIcon name="refresh" :size="16" />{{ busy ? '更新中' : '刷新数据' }}</button></div>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <div v-if="can('reports.view')" class="stat-grid" :aria-busy="busy">
      <article v-for="item in metrics" :key="item.label" class="stat-card"><div class="stat-top"><span>{{ item.label }}</span><span class="stat-icon" :class="item.tone"><UiIcon :name="item.icon" /></span></div><strong>{{ busy ? '—' : item.value }}<small>{{ item.unit }}</small></strong><span class="stat-foot">{{ item.note }}</span></article>
    </div>

    <div class="dashboard-columns">
      <section class="panel quick-panel"><div class="panel-heading"><div><h2>常用功能</h2><p class="muted">日常工作，一步直达</p></div><UiIcon name="grid" :size="18" /></div><div class="quick-grid"><button v-for="item in shortcuts" :key="item.tab" class="quick-link" @click="emit('navigate', item.tab)"><span class="quick-icon"><UiIcon :name="item.icon" :size="23" /></span><span><strong>{{ item.title }}</strong><small>{{ item.description }}</small></span><UiIcon name="chevron" :size="16" /></button></div></section>
      <section class="panel workflow-panel"><div class="panel-heading"><div><h2>一份礼物的旅程</h2><p class="muted">让每个环节，都衔接得刚刚好</p></div><UiIcon name="leaf" /></div><div v-for="(step, index) in journey" :key="step.title" class="journey-step"><span>{{ String(index + 1).padStart(2, '0') }}</span><div><strong>{{ step.title }}</strong><p>{{ step.description }}</p></div><UiIcon name="check" :size="15" /></div></section>
    </div>

    <section v-if="can('reports.view')" class="panel activity-panel"><div class="panel-heading"><div><h2>今日兑换进度</h2><p class="muted">按今天提交的兑换申请统计，展示当前状态</p></div><button v-if="can('orders.view')" class="text-button" @click="emit('navigate', 'orders')">管理订单 <UiIcon name="arrow" :size="16" /></button></div><div v-if="summary?.orders.by_status.length" class="status-overview"><div v-for="row in summary.orders.by_status" :key="row.status"><span class="status-dot"></span><span>{{ statusLabel(row.status) }}</span><strong>{{ row.count }} <small>单</small></strong></div></div><div v-else class="dashboard-empty"><span class="empty-illustration"><UiIcon name="gift" :size="34" /></span><strong>{{ busy ? '正在整理今天的业务…' : '今天的美好，正等待开始' }}</strong><p>新的兑换申请会在这里汇总，所有进展一目了然。</p><button v-if="!busy && can('sales.create')" class="text-button" @click="emit('navigate', 'sales')">去登记第一笔销售 <UiIcon name="arrow" :size="16" /></button></div></section>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, getReportSummary, hasPermission, type ReportSummary, type Staff } from './api'
import UiIcon from './UiIcon.vue'
import GiftArt from './GiftArt.vue'
const props = defineProps<{ actor: Staff }>()
const emit = defineEmits<{ navigate: [tab: string]; expired: [] }>()
const can = (key: string) => hasPermission(props.actor, key)
const summary = ref<ReportSummary | null>(null)
const busy = ref(false)
const error = ref('')
const metrics = computed(() => [
  { label: '今日实收金额', value: summary.value ? `¥${(summary.value.sales.paid_amount_cents / 100).toFixed(2)}` : '—', unit: '', icon: 'chart', tone: 'green', note: '已确认收款的线下销售' },
  { label: '今日销售订单', value: summary.value?.sales.count ?? '—', unit: '笔', icon: 'sale', tone: 'gold', note: '从门店出发的每一份心意' },
  { label: '今日兑换申请', value: summary.value?.orders.count ?? '—', unit: '单', icon: 'gift', tone: 'lavender', note: '今天提交的礼品兑换申请' },
  { label: '今日凭证记录', value: summary.value?.vouchers.reduce((sum, row) => sum + row.count, 0) ?? '—', unit: '张', icon: 'tag', tone: 'blue', note: '含今日销售的待打印及作废凭证' },
])
const shortcuts = computed(() => [
  { tab: 'sales', title: '登记销售', description: '记录收款，开启送礼之旅', icon: 'sale', permission: 'sales.create' },
  { tab: 'orders', title: '订单履约', description: '备货、核销与交付', icon: 'orders', permission: 'orders.view' },
  { tab: 'inventory', title: '库存管理', description: '查看库存，轻松完成入库', icon: 'box', permission: 'inventory.view' },
  { tab: 'products', title: '商品管理', description: '管理值得分享的好礼', icon: 'gift', permission: 'products.manage' },
].filter(item => can(item.permission)))
const journey = [{ title: '登记销售', description: '确认线下收款，登记商品和数量' }, { title: '交付礼品卡', description: '扫描预制卡，贴好前八位后确认激活' }, { title: '收礼人兑换', description: '验证礼品卡，选择领取方式' }, { title: '用心交付', description: '门店备货，核销后交付礼品' }]
const statusLabel = (key: string) => ({ pending_preparation: '待备货', awaiting_weight: '待称重', awaiting_surcharge_payment: '待补邮费', ready_to_ship: '待发货', ready_for_pickup: '待自提', shipped: '运输中', completed: '已完成', cancelled: '已取消', cancellation_pending_refund: '退款处理中' } as Record<string, string>)[key] || key
async function load() {
  if (!can('reports.view') || busy.value) return
  busy.value = true; error.value = ''
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Shanghai', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
  try { summary.value = await getReportSummary(today, today) }
  catch (reason) { if (reason instanceof ApiError && reason.status === 401) emit('expired'); error.value = reason instanceof Error ? reason.message : '经营数据暂时无法加载，请重试。' }
  finally { busy.value = false }
}
onMounted(load)
</script>
