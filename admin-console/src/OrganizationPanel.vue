<template>
  <section class="panel">
    <div class="panel-heading"><div><h2>门店与员工</h2><p class="muted">维护自提门店资料和员工账号。</p></div><button class="secondary" :disabled="busy" @click="reload">刷新</button></div>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <p v-if="success" class="notice success" role="status">{{ success }}</p>
    <template v-if="hasPermission(actor, 'stores.manage')">
    <h3>{{ editingStoreId ? '编辑门店' : '新增门店' }}</h3>
    <form class="form-grid" @submit.prevent="submitStore">
      <label>门店代码<input v-model.trim="storeForm.code" pattern="[A-Za-z0-9_-]{2,32}" maxlength="32" placeholder="例如 SH-001" :disabled="!!editingStoreId || busy" required /><small class="field-hint">2–32 位字母、数字、横线或下划线；创建后不可修改。</small></label>
      <label>门店名称<input v-model.trim="storeForm.name" maxlength="120" placeholder="填写顾客容易识别的门店名称" required /></label>
      <label>省份<input v-model.trim="storeForm.province" maxlength="40" placeholder="例如：浙江省" /></label>
      <label>城市<input v-model.trim="storeForm.city" maxlength="40" placeholder="例如：杭州市" /></label>
      <label>区县<input v-model.trim="storeForm.district" maxlength="40" placeholder="例如：西湖区" /></label>
      <label>详细地址<input v-model.trim="storeForm.address" maxlength="300" placeholder="街道、商场及楼层等" /></label>
      <label>联系电话<input v-model.trim="storeForm.phone" maxlength="40" placeholder="供顾客咨询门店使用" /></label>
      <label>营业时间<input v-model.trim="storeForm.opening_hours" maxlength="120" placeholder="例如 周一至周日 09:00—18:00" /><small class="field-hint">向选择到店自提的顾客展示。</small></label>
      <label v-if="editingStoreId">状态<select v-model="storeForm.status"><option value="active">启用</option><option value="inactive">停用（不再受理新销售和兑换）</option></select></label>
      <div class="order-actions"><button class="primary" :disabled="busy">保存门店</button><button v-if="editingStoreId" class="quiet" type="button" :disabled="busy" @click="resetStore">取消编辑</button></div>
    </form>
    <div class="table-wrap organization-table"><table><thead><tr><th>代码</th><th>门店</th><th>地址 / 电话</th><th>状态</th><th>操作</th></tr></thead><tbody>
      <tr v-for="store in stores" :key="store.id"><td>{{ store.code }}</td><td>{{ store.name }}</td><td>{{ [store.province, store.city, store.district, store.address].filter(Boolean).join(' ') || '未填写' }}<small>{{ store.phone }}</small></td><td>{{ store.status === 'active' ? '启用' : '停用' }}</td><td><button class="quiet" :disabled="busy" @click="editStore(store)">编辑</button></td></tr>
      <tr v-if="!stores.length"><td colspan="5" class="empty">请先创建门店</td></tr>
    </tbody></table></div>
    </template>

    <template v-if="hasPermission(actor, 'staff.manage')">
      <h3>新增员工</h3>
      <form class="form-grid" @submit.prevent="submitStaff">
        <label>姓名<input v-model.trim="staffForm.name" maxlength="100" placeholder="填写员工姓名" required /></label>
        <label>登录账号<input v-model.trim="staffForm.username" pattern="[a-z0-9._-]{3,80}" maxlength="80" placeholder="小写字母、数字、点、横线或下划线" autocomplete="off" required /></label>
        <label>初始密码<input v-model="staffForm.password" type="password" minlength="14" maxlength="72" autocomplete="new-password" placeholder="至少 14 个字符" required /><small class="field-hint">创建后请通过安全方式交给员工；员工首次登录后应更换。</small></label>
        <label>角色<select v-model="staffForm.role"><option value="clerk">店员</option><option value="store_manager">店长</option><option value="operations">运营（全部门店）</option><option value="admin">管理员（含账号权限）</option></select><small class="field-hint">店员负责日常销售；店长管理所属门店；运营和管理员具有跨门店权限。</small></label>
        <label v-if="['clerk', 'store_manager'].includes(staffForm.role)">所属门店<select v-model.number="staffForm.store_id" required><option :value="0" disabled>请选择门店</option><option v-for="store in activeStores" :key="store.id" :value="store.id">{{ store.name }}</option></select></label>
        <div class="form-actions"><button class="primary" :disabled="busy">创建员工账号</button></div>
      </form>
      <div class="table-wrap organization-table"><table><thead><tr><th>账号 / 姓名</th><th>角色</th><th>门店</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <tr v-for="employee in employees" :key="employee.id">
          <td>{{ employee.username }}<small>{{ employee.name }} · {{ employee.status === 'active' ? '启用' : '停用' }}</small></td>
          <td><select v-model="employeeEdits[employee.id].role" :disabled="busy || employee.id === actor.id"><option value="clerk">店员</option><option value="store_manager">店长</option><option value="operations">运营</option><option value="admin">管理员</option></select></td>
          <td><select v-if="['clerk', 'store_manager'].includes(employeeEdits[employee.id].role)" v-model.number="employeeEdits[employee.id].store_id" :disabled="busy || employee.id === actor.id"><option :value="0" disabled>选择门店</option><option v-for="store in activeStores" :key="store.id" :value="store.id">{{ store.name }}</option></select><span v-else>全部门店</span></td>
          <td>{{ employee.last_login_at ? new Date(employee.last_login_at).toLocaleString() : '从未登录' }}</td>
          <td class="employee-actions"><button class="secondary" :disabled="busy || employee.id === actor.id" @click="saveAccess(employee)">保存权限</button><button class="quiet" :disabled="busy || employee.id === actor.id" @click="toggleStaff(employee)">{{ employee.status === 'active' ? '停用' : '启用' }}</button><button class="quiet" :disabled="busy" @click="resetTarget = employee; resetPassword = ''">重设密码</button></td>
        </tr>
      </tbody></table></div>
      <form v-if="resetTarget" class="inline-form result-box" @submit.prevent="submitPassword">
        <label>为 {{ resetTarget.username }} 设置新密码<input v-model="resetPassword" type="password" minlength="14" maxlength="72" autocomplete="new-password" placeholder="至少 14 个字符" required /><small class="field-hint">保存后该员工的旧登录会话会被撤销。</small></label>
        <button class="primary" :disabled="busy">保存并撤销旧会话</button><button type="button" class="quiet" :disabled="busy" @click="resetTarget = null; resetPassword = ''">取消</button>
      </form>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ApiError, createStaff, getStaff, getStores, hasPermission, saveStore, updateStaff, type ManagedStaff, type Staff, type Store } from './api'

const props = defineProps<{ actor: Staff }>()
const emit = defineEmits<{ expired: []; storesChanged: [] }>()
const busy = ref(false)
const error = ref('')
const success = ref('')
const stores = ref<Store[]>([])
const employees = ref<ManagedStaff[]>([])
const employeeEdits = reactive<Record<number, { role: string; store_id: number }>>({})
const activeStores = computed(() => stores.value.filter(store => store.status === 'active'))
const editingStoreId = ref<number>()
const emptyStore = () => ({ code: '', name: '', province: '', city: '', district: '', address: '', phone: '', opening_hours: '', status: 'active' })
const storeForm = reactive(emptyStore())
const staffForm = reactive({ name: '', username: '', password: '', role: 'clerk', store_id: 0 })
const resetTarget = ref<ManagedStaff | null>(null)
const resetPassword = ref('')
const roleLabel = (role: string) => ({ admin: '管理员', operations: '运营', store_manager: '店长', clerk: '店员' } as Record<string, string>)[role] || role

function failure(reason: unknown) {
  if (reason instanceof ApiError && reason.status === 401) emit('expired')
  error.value = reason instanceof Error ? reason.message : '操作失败，请重试。'
}
async function fetchData() {
  const results = await Promise.all([getStores(), props.actor.role === 'admin' ? getStaff() : Promise.resolve([])])
  stores.value = results[0]; employees.value = results[1]
  for (const employee of employees.value) {
    employeeEdits[employee.id] = { role: employee.role, store_id: employee.store_id ?? 0 }
  }
}
async function reload() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { await fetchData() } catch (reason) { failure(reason) } finally { busy.value = false }
}
function resetStore() { editingStoreId.value = undefined; Object.assign(storeForm, emptyStore()) }
function editStore(store: Store) {
  editingStoreId.value = store.id
  for (const key of Object.keys(storeForm) as (keyof typeof storeForm)[]) storeForm[key] = store[key] || ''
}
async function submitStore() {
  if (busy.value) return
  busy.value = true; error.value = ''; success.value = ''
  try {
    const { code, status, ...details } = storeForm
    await saveStore(editingStoreId.value ? { ...details, status } : { ...details, code }, editingStoreId.value)
    resetStore(); success.value = '门店已保存。'; emit('storesChanged'); await fetchData()
  } catch (reason) { failure(reason) } finally { busy.value = false }
}
async function submitStaff() {
  if (busy.value) return
  busy.value = true; error.value = ''; success.value = ''
  try {
    await createStaff({ ...staffForm, store_id: ['clerk', 'store_manager'].includes(staffForm.role) ? staffForm.store_id : null })
    staffForm.name = ''; staffForm.username = ''; success.value = '员工已创建，请将初始密码交给本人。'; await fetchData()
  } catch (reason) { failure(reason) } finally { staffForm.password = ''; busy.value = false }
}
async function toggleStaff(employee: ManagedStaff) {
  if (busy.value || !window.confirm(`确认${employee.status === 'active' ? '停用' : '启用'} ${employee.username}？`)) return
  busy.value = true; error.value = ''; success.value = ''
  try { await updateStaff(employee.id, { status: employee.status === 'active' ? 'inactive' : 'active' }); success.value = '员工状态已更新。'; await fetchData() }
  catch (reason) { failure(reason) } finally { busy.value = false }
}
async function saveAccess(employee: ManagedStaff) {
  if (busy.value || !window.confirm(`确认更新 ${employee.username} 的角色或门店权限？该员工所有已登录会话会被撤销。`)) return
  const edit = employeeEdits[employee.id]
  busy.value = true; error.value = ''; success.value = ''
  try {
    await updateStaff(employee.id, {
      role: edit.role,
      store_id: ['clerk', 'store_manager'].includes(edit.role) ? edit.store_id : null,
    })
    success.value = '员工权限已更新，旧会话已撤销。'; await fetchData()
  } catch (reason) { failure(reason) } finally { busy.value = false }
}
async function submitPassword() {
  if (busy.value || !resetTarget.value) return
  busy.value = true; error.value = ''; success.value = ''
  try {
    await updateStaff(resetTarget.value.id, { password: resetPassword.value })
    if (resetTarget.value.id === props.actor.id) emit('expired')
    success.value = '新密码已保存，旧会话已撤销。'; resetTarget.value = null
  } catch (reason) { failure(reason) } finally { resetPassword.value = ''; busy.value = false }
}
onMounted(reload)
</script>
