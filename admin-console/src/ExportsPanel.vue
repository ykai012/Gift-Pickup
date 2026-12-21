<template>
  <section class="panel">
    <div class="panel-heading"><div><h2>数据导出</h2><p class="muted">下载 CSV，可用 Excel 打开。单次最多 10000 行、连续 32 天；金额单位为分。</p></div></div>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <p v-if="success" class="notice success" role="status">{{ success }}</p>
    <form class="form-grid" @submit.prevent="download">
      <label>导出内容<select v-model="dataset" required><option v-for="key in available" :key="key" :value="key">{{ exportLabels[key] }}</option></select><small class="field-hint">选择需要下载的业务记录类型。</small></label>
      <label v-if="actor.store_id === null">门店编号（留空为全部）<input v-model="storeId" type="number" min="1" step="1" placeholder="输入门店编号，或留空" /><small class="field-hint">留空导出全部有权限门店；填写后只导出该门店。</small></label><p v-else class="muted">仅导出所属门店 {{ actor.store_id }} 的数据。</p>
      <label>开始日期<input v-model="from" type="date" required /><small class="field-hint">选择导出区间的第一天。</small></label><label>结束日期<input v-model="to" type="date" required /><small class="field-hint">含当天；最多连续 32 天。</small></label>
      <label class="integration-wide">导出原因<input v-model.trim="reason" minlength="4" maxlength="200" required placeholder="例如：本月销售核对" /><small class="field-hint">填写用途以便审计追溯，至少 4 个字符。</small></label>
      <p class="muted integration-wide">销售和凭证按销售收款日筛选；订单、支付和退款按创建日筛选。当前库存为下载时快照。文件不包含兑换码、自提码、账号密钥或完整收件资料。</p>
      <button class="primary" :disabled="busy || !dataset">{{ busy ? '正在生成…' : '生成并下载 CSV' }}</button>
    </form>
    <h3>最近生成记录</h3><p class="muted">最多显示最近 50 笔。管理员可查看全部记录，其他员工仅查看本人且仍有权限的数据类型；记录表示文件已生成，不代表浏览器已保存。</p>
    <div class="table-wrap"><table><thead><tr><th>时间 / 操作人编号</th><th>内容 / 门店</th><th>日期范围</th><th>行数</th><th>原因</th></tr></thead><tbody>
      <tr v-for="row in history" :key="row.id"><td>{{ row.created_at }}<small>{{ row.staff_id }}</small></td><td>{{ exportLabels[row.dataset] }}<small>{{ row.store_id ?? '全部门店' }}</small></td><td>{{ row.date_from }} — {{ row.date_to }}</td><td>{{ row.row_count }}</td><td>{{ row.reason }}</td></tr>
      <tr v-if="!history.length"><td colspan="5" class="empty">暂无导出记录</td></tr>
    </tbody></table></div>
  </section>
</template>
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, downloadExport, exportLabels, getExportHistory, hasPermission, type Staff, type ExportRecord } from './api'
const props = defineProps<{ actor: Staff }>()
const emit = defineEmits<{ expired: [] }>()
const available = computed(() => Object.keys(exportLabels).filter(key => hasPermission(props.actor, `exports.${key}`)))
const dataset = ref(available.value[0] ?? '')
const date = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const today = new Date()
const from = ref(date(new Date(today.getFullYear(), today.getMonth(), 1)))
const to = ref(date(today))
const storeId = ref('')
const reason = ref('')
const busy = ref(false)
const error = ref('')
const success = ref('')
const history = ref<ExportRecord[]>([])
async function loadHistory() { history.value = await getExportHistory() }
async function download() {
  if (busy.value) return
  busy.value = true; error.value = ''; success.value = ''
  try {
    await downloadExport(dataset.value, { from: from.value, to: to.value, ...(storeId.value ? { store_id: Number(storeId.value) } : {}), reason: reason.value })
    success.value = '文件已生成并交由浏览器下载，导出操作已记录。'
    await loadHistory()
  } catch (failure) {
    if (failure instanceof ApiError && failure.status === 401) emit('expired')
    error.value = failure instanceof Error ? failure.message : '导出失败。'
  } finally { busy.value = false }
}
onMounted(async () => {
  try { await loadHistory() } catch (failure) {
    if (failure instanceof ApiError && failure.status === 401) emit('expired')
    error.value = failure instanceof Error ? failure.message : '导出记录加载失败。'
  }
})
</script>
