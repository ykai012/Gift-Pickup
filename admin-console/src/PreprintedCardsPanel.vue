<template>
  <section v-if="can('cards.manage')" class="panel">
    <div class="panel-heading"><div><h2>生成工厂制卡文件</h2><p class="muted">工厂印后八位编号和条形码，八位数字卡密印在刮刮层下。前八位在门店出卡时生成。</p></div></div>
    <form class="inline-form" @submit.prevent="generate">
      <label>本批张数<input v-model.number="quantity" type="number" min="1" max="5000" required /></label>
      <button class="primary" :disabled="busy">{{ busy ? '处理中…' : '生成并下载制卡 CSV' }}</button>
    </form>
    <p class="field-hint">文件含卡密，仅此一次下载，请保管并安全交给工厂。按文本导入编号和卡密，保留开头的 0；工厂条码只编码后八位编号。</p>
  </section>

  <p v-if="error" class="notice error" role="alert">{{ error }}</p><p v-if="success" class="notice success" role="status">{{ success }}</p>

  <section v-if="can('cards.receive')" class="panel receive-panel">
    <div class="panel-heading"><div><h2>预制卡入库</h2><p class="muted">选择工厂批次后，可连续扫码入库，也可以导入只含后八位的扫码清单。卡密不会进入入库文件。</p></div></div>
    <div class="receive-selectors">
      <label>接收门店<select v-model.number="storeId" :disabled="props.actor.store_id !== null" required><option :value="0" disabled>选择门店</option><option v-for="store in stores" :key="store.id" :value="store.id">{{ store.name }}</option></select></label>
      <label>工厂批次<select v-model.number="receiveBatchId" required><option :value="0" disabled>选择工厂批次</option><option v-for="batch in batches" :key="batch.id" :value="batch.id">{{ batch.batch_no }}（共 {{ batch.quantity }} 张，待收 {{ batchPending(batch) }} 张）</option></select></label>
    </div>

    <div class="receive-mode-tabs" role="tablist" aria-label="入库方式">
      <button type="button" :class="{ active: receiveMode === 'scan' }" @click="receiveMode = 'scan'">连续扫码</button>
      <button type="button" :class="{ active: receiveMode === 'file' }" @click="receiveMode = 'file'">导入扫码清单</button>
    </div>

    <template v-if="receiveMode === 'scan'">
      <form class="inline-form receive-scan-form" @submit.prevent="receive">
        <label>工厂条码后八位<input ref="scanInput" v-model.trim="scanSuffix" inputmode="numeric" maxlength="8" pattern="[0-9]{8}" placeholder="扫码枪连续扫描，自动提交" required autocomplete="off" /></label>
        <button class="primary" :disabled="receiveBusy || !storeId || !receiveBatchId">{{ receiveBusy ? '处理中…' : '确认入库' }}</button>
      </form>
      <div class="receive-progress" aria-live="polite">
        <span><strong>{{ scanStats.newCount }}</strong> 本次入库</span><span><strong>{{ scanStats.duplicateCount }}</strong> 重复扫描</span><span><strong>{{ scanStats.errorCount }}</strong> 异常</span>
      </div>
      <p v-if="receiveNotice" class="field-hint">{{ receiveNotice }}</p>
    </template>

    <template v-else>
      <form class="inline-form manifest-form" @submit.prevent="previewManifest">
        <label>后八位清单文件<input ref="manifestInput" type="file" accept=".txt,.csv,text/plain,text/csv" @change="readManifest" /><small class="field-hint">每行一个八位数字；只接受后八位清单，不要上传含 secret_code 的工厂文件。</small></label>
        <span class="field-hint manifest-count">{{ manifestSuffixes.length ? `已读取 ${manifestSuffixes.length} 张` : '尚未选择清单' }}</span>
        <button class="secondary" :disabled="bulkBusy || !storeId || !receiveBatchId || !manifestSuffixes.length">{{ bulkBusy ? '处理中…' : '预览入库结果' }}</button>
      </form>
      <div v-if="manifestResult" class="manifest-result">
        <div class="receive-progress"><span><strong>{{ manifestResult.new_count }}</strong> 可入库</span><span><strong>{{ manifestResult.duplicate_count }}</strong> 已入库</span><span><strong>{{ manifestResult.error_count }}</strong> 异常</span><span><strong>{{ manifestResult.missing_count }}</strong> 批次未扫描</span></div>
        <p class="field-hint">{{ manifestResult.committed ? '批量入库已完成。' : '这是预览结果，确认后才会写入库存。' }}</p>
        <div v-if="manifestResult.errors.length" class="manifest-errors"><strong>异常编号（最多显示 100 条）</strong><span v-for="item in manifestResult.errors" :key="`${item.suffix}-${item.reason}`">{{ item.suffix }}：{{ item.message }}</span></div>
        <div v-if="!manifestResult.committed && manifestResult.new_count" class="employee-actions"><button class="primary" :disabled="bulkBusy" @click="commitManifest">确认批量入库 {{ manifestResult.new_count }} 张</button></div>
      </div>
    </template>
  </section>

  <section v-if="can('cards.manage')" class="panel">
    <div class="panel-heading"><div><h2>抽检与报废</h2><p class="muted">刮开抽检的卡必须报废，系统核对卡密后不会再将这张卡用于销售。</p></div></div>
    <form class="inline-form" @submit.prevent="retire">
      <label>后八位编号<input v-model.trim="retireSuffix" inputmode="numeric" maxlength="8" pattern="[0-9]{8}" required /></label>
      <label>刮开卡密<input v-model="sampleSecret" type="password" inputmode="numeric" maxlength="8" pattern="[0-9]{8}" placeholder="抽检时填写，普通报废留空" autocomplete="off" /></label>
      <label>处理原因<input v-model.trim="reason" minlength="4" maxlength="240" placeholder="例如：工厂来货抽检" required /></label>
      <button class="secondary" :disabled="busy">核对并报废</button>
    </form>
  </section>

  <section class="panel">
    <div class="panel-heading"><div><h2>预制卡库存</h2><p class="muted">库存列表只展示后八位编号，不展示前八位或卡密。</p></div><button class="secondary" :disabled="busy" @click="load">刷新</button></div>
    <form class="inline-form" @submit.prevent="search"><label>后八位编号<input v-model.trim="filterSuffix" maxlength="8" pattern="[0-9]{8}" placeholder="留空查看全部" /></label><label>状态<select v-model="filterStatus"><option value="">全部</option><option v-for="(label, key) in labels" :key="key" :value="key">{{ label }}</option></select></label><button class="secondary" :disabled="busy">查询</button></form>
    <div class="table-wrap"><table><thead><tr><th>后八位编号</th><th>状态</th><th>门店</th><th>入库时间 / 备注</th></tr></thead><tbody><tr v-for="card in cards" :key="card.id"><td class="card-digits">{{ card.suffix }}</td><td><span class="status-badge" :class="{ 'is-muted': card.status === 'voided' }">{{ labels[card.status] || card.status }}</span></td><td>{{ stores.find(store => store.id === card.store_id)?.name || (card.store_id ? `门店 ${card.store_id}` : '尚未分配') }}</td><td>{{ card.received_at ? new Date(card.received_at).toLocaleString() : '尚未入库' }}<small v-if="card.void_reason">{{ card.void_reason }}</small></td></tr><tr v-if="!cards.length"><td colspan="4" class="empty">暂无符合条件的预制卡</td></tr></tbody></table></div>
    <div class="employee-actions"><button class="secondary" :disabled="busy || page <= 1" @click="changePage(-1)">上一页</button><span>第 {{ page }} / {{ lastPage }} 页 · 共 {{ total }} 张</span><button class="secondary" :disabled="busy || page >= lastPage" @click="changePage(1)">下一页</button></div>
  </section>

  <section v-if="can('cards.manage')" class="panel"><div class="panel-heading"><div><h2>最近制卡批次</h2><p class="muted">文件遗失或批次异常时，可作废该批尚未出卡的卡片，再生成新批次。卡密不支持再次导出。</p></div></div><div class="table-wrap"><table><thead><tr><th>批次</th><th>张数</th><th>状态分布</th><th>生成时间</th><th>操作</th></tr></thead><tbody><tr v-for="batch in batches" :key="batch.id"><td>{{ batch.batch_no }}</td><td>{{ batch.quantity }}</td><td>{{ batch.counts.map(item => `${labels[item.status] || item.status} ${item.quantity}`).join(' · ') }}</td><td>{{ new Date(batch.created_at).toLocaleString() }}</td><td><button class="quiet" :disabled="busy || !batch.counts.some(item => ['awaiting_receipt', 'stocked'].includes(item.status) && item.quantity > 0)" @click="retireBatch(batch)">作废未出卡</button></td></tr><tr v-if="!batches.length"><td colspan="5" class="empty">尚未生成制卡批次</td></tr></tbody></table></div></section>
</template>

<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import { ApiError, generateFactoryCards, getCardBatches, getPreprintedCards, getStores, hasPermission, receiveCardManifest, retireCard, retireCardBatch, type CardBatch, type PreprintedCard, type ReceiveManifestResult, type Staff, type Store } from './api'

const props = defineProps<{ actor: Staff }>()
const emit = defineEmits<{ expired: [] }>()
const can = (key: string) => hasPermission(props.actor, key)
const busy = ref(false), error = ref(''), success = ref('')
const quantity = ref(100), storeId = ref(props.actor.store_id || 0), receiveBatchId = ref(0)
const scanSuffix = ref(''), scanInput = ref<HTMLInputElement | null>(null), receiveBusy = ref(false), receiveNotice = ref(''), scanQueue = ref<string[]>([])
let scanTimer: ReturnType<typeof setTimeout> | null = null
const receiveMode = ref<'scan' | 'file'>('scan')
const scanStats = ref({ newCount: 0, duplicateCount: 0, errorCount: 0 })
const manifestInput = ref<HTMLInputElement | null>(null), manifestSuffixes = ref<string[]>([]), manifestResult = ref<ReceiveManifestResult | null>(null), bulkBusy = ref(false)
const retireSuffix = ref(''), sampleSecret = ref(''), reason = ref(''), filterSuffix = ref(''), filterStatus = ref('')
const cards = ref<PreprintedCard[]>([]), stores = ref<Store[]>([]), batches = ref<CardBatch[]>([])
const page = ref(1), lastPage = ref(1), total = ref(0)
const labels: Record<string, string> = { awaiting_receipt: '待工厂交货', stocked: '已入库待出卡', assigned: '已关联销售', voided: '已作废' }

function failed(cause: unknown) {
  if (cause instanceof ApiError && cause.status === 401) emit('expired')
  error.value = cause instanceof Error ? cause.message : '操作失败，请重试。'
}
function errorMessage(cause: unknown) { return cause instanceof Error ? cause.message : '操作失败，请重试。' }
function batchPending(batch: CardBatch) { return batch.counts.find(item => item.status === 'awaiting_receipt')?.quantity || 0 }
async function load() {
  try {
    const result = await getPreprintedCards(filterSuffix.value, filterStatus.value, page.value)
    cards.value = result.data; lastPage.value = result.last_page; total.value = result.total
    if (can('cards.view')) {
      batches.value = await getCardBatches()
      if (!receiveBatchId.value) receiveBatchId.value = batches.value.find(batch => batchPending(batch) > 0)?.id || batches.value[0]?.id || 0
    }
  } catch (cause) { failed(cause) }
}
async function run(action: () => Promise<void>) { busy.value = true; error.value = ''; success.value = ''; try { await action(); await load() } catch (cause) { failed(cause) } finally { busy.value = false } }
async function generate() {
  if (!window.confirm(`将生成 ${quantity.value} 张预制卡并下载含卡密的工厂文件。文件只能下载一次，请确认可以安全保存。`)) return
  await run(async () => { await generateFactoryCards(quantity.value, crypto.randomUUID()); success.value = '制卡文件已下载。请确认保存成功，并按文本格式交给工厂印刷。' })
}
async function receive() {
  if (!storeId.value || !receiveBatchId.value) return
  const suffix = scanSuffix.value.trim()
  if (!/^\d{8}$/.test(suffix)) return
  scanQueue.value.push(suffix)
  scanSuffix.value = ''
  receiveNotice.value = `已扫描 ${scanQueue.value.length} 张，正在连续核对。`
  if (scanTimer) clearTimeout(scanTimer)
  if (scanQueue.value.length >= 50) void flushScans()
  else scanTimer = setTimeout(() => { void flushScans() }, 1500)
  await nextTick(); scanInput.value?.focus()
}
async function flushScans() {
  if (receiveBusy.value || !scanQueue.value.length || !storeId.value || !receiveBatchId.value) return
  if (scanTimer) { clearTimeout(scanTimer); scanTimer = null }
  receiveBusy.value = true; error.value = ''
  const suffixes = scanQueue.value.splice(0, 50)
  try {
    const result = await receiveCardManifest(receiveBatchId.value, storeId.value, suffixes, true)
    scanStats.value.newCount += result.new_count
    scanStats.value.duplicateCount += result.duplicate_count
    scanStats.value.errorCount += result.error_count
    receiveNotice.value = `本批扫描 ${result.submitted_count} 张：新入库 ${result.new_count}，重复 ${result.duplicate_count}，异常 ${result.error_count}。`
  } catch (cause) {
    scanStats.value.errorCount += suffixes.length
    receiveNotice.value = `${suffixes.length} 张待处理编号失败：${errorMessage(cause)}`
  } finally {
    receiveBusy.value = false
    if (scanQueue.value.length) void flushScans()
    else { await nextTick(); scanInput.value?.focus() }
  }
}
async function readManifest(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  manifestSuffixes.value = []; manifestResult.value = null
  if (!file) return
  try {
    const lines = (await file.text()).replace(/^\uFEFF/, '').split(/\r?\n/).map(line => line.trim()).filter(Boolean)
    const values = lines[0]?.toLowerCase() === 'suffix' || lines[0]?.toLowerCase() === 'card_suffix' ? lines.slice(1) : lines
    if (values.some(line => /secret_code|卡密/i.test(line) || /[,;\t]/.test(line))) throw new Error('只接受每行一个后八位的清单，不能上传含卡密的工厂 CSV。')
    const invalid = values.findIndex(value => !/^\d{8}$/.test(value))
    if (invalid >= 0) throw new Error(`清单第 ${invalid + 1} 行不是八位数字后八位。`)
    if (!values.length || values.length > 5000) throw new Error('清单必须包含 1 至 5000 个后八位编号。')
    manifestSuffixes.value = values
  } catch (cause) { failed(cause); if (manifestInput.value) manifestInput.value.value = '' }
}
async function previewManifest() {
  if (bulkBusy.value || !receiveBatchId.value || !storeId.value || !manifestSuffixes.value.length) return
  bulkBusy.value = true; error.value = ''; success.value = ''
  try { manifestResult.value = await receiveCardManifest(receiveBatchId.value, storeId.value, manifestSuffixes.value); success.value = '清单校验完成，请核对结果后确认入库。' }
  catch (cause) { failed(cause) } finally { bulkBusy.value = false }
}
async function commitManifest() {
  if (bulkBusy.value || !manifestResult.value || manifestResult.value.committed) return
  if (!window.confirm(`将批量入库 ${manifestResult.value.new_count} 张卡。重复和异常编号不会改动，确认继续？`)) return
  bulkBusy.value = true; error.value = ''; success.value = ''
  try {
    manifestResult.value = await receiveCardManifest(receiveBatchId.value, storeId.value, manifestSuffixes.value, true)
    success.value = `批量入库完成：新增 ${manifestResult.value.new_count} 张，重复 ${manifestResult.value.duplicate_count} 张，异常 ${manifestResult.value.error_count} 张。`
    await load()
  } catch (cause) { failed(cause) } finally { bulkBusy.value = false }
}
async function retire() {
  if (!window.confirm('此卡将永久报废，不可再销售。确认继续？')) return
  await run(async () => { const result = await retireCard(retireSuffix.value, reason.value, sampleSecret.value || undefined); sampleSecret.value = ''; success.value = result.sample_matches === null ? '卡片已报废。' : result.sample_matches ? '抽检卡密匹配，抽检卡已报废。' : '抽检卡密不匹配，卡已报废。请隔离同批卡片并向工厂核查。' })
  sampleSecret.value = ''
}
async function search() { page.value = 1; await load() }
async function retireBatch(batch: CardBatch) {
  const note = window.prompt(`作废批次 ${batch.batch_no} 中尚未出卡的全部卡片。请填写至少四个字的原因：`)?.trim()
  if (!note) return
  await run(async () => { const result = await retireCardBatch(batch.id, note); success.value = `本批已作废 ${result.retired_count} 张未出卡的卡片。` })
}
async function changePage(delta: number) { page.value += delta; await load() }
onMounted(async () => { try { stores.value = await getStores(); if (!storeId.value && stores.value.length === 1) storeId.value = stores.value[0].id; await load() } catch (cause) { failed(cause) } })
</script>
