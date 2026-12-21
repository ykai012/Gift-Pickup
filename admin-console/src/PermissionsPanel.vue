<template>
  <section class="panel">
    <div class="panel-heading"><div><h2>权限矩阵</h2><p class="muted">角色权限为默认值，个人允许/禁用优先。操作权限不扩大门店范围；修改后相关员工需重新登录。</p></div><button class="secondary" :disabled="busy" @click="load">刷新</button></div>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <p v-if="success" class="notice success" role="status">{{ success }}</p>
    <template v-if="matrix">
      <p class="muted">查看订单资料和执行履约操作还需要“查看脱敏订单”；登记销售和入库时请同时开放所需商品/库存查看权限。管理员权限固定，总部管理权限不能授予门店角色。</p>
      <label>角色权限修改原因<input v-model.trim="roleReason" minlength="4" maxlength="200" placeholder="例如：调整店长岗位职责，至少 4 个字符" /><small class="field-hint">勾选表示该角色可使用此功能；取消勾选表示不可使用。保存会更新该角色所有员工并撤销其登录会话。</small></label>
      <div class="table-wrap organization-table"><table class="permission-table"><thead><tr><th>功能权限</th><th v-for="role in matrix.roles" :key="role.key">{{ role.label }}</th></tr></thead><tbody>
        <tr v-for="(label, key) in matrix.catalog" :key="key"><td>{{ label }}<small>{{ key }}</small></td><td v-for="role in matrix.roles" :key="role.key"><input v-if="role.assignable.includes(String(key))" v-model="role.permissions" type="checkbox" :value="key" :disabled="busy || !role.editable" :aria-label="`${role.label}：${label}`" /><span v-else>—</span></td></tr>
        <tr><td>保存单个角色</td><td v-for="role in matrix.roles" :key="role.key"><button v-if="role.editable" class="secondary" :disabled="busy || roleReason.length < 4" @click="saveRole(role)">保存{{ role.label }}</button><span v-else>固定全部权限</span></td></tr>
      </tbody></table></div>
      <h3>员工个人权限例外</h3>
      <label>选择员工<select v-model.number="employeeId" :disabled="busy" @change="resetOverrides"><option :value="0">请选择</option><option v-for="employee in employees.filter(e => e.role !== 'admin')" :key="employee.id" :value="employee.id">{{ employee.username }} · {{ employee.name }} · {{ employee.status === 'active' ? '启用' : '停用' }}</option></select></label>
      <template v-if="selected && selectedRole">
        <p class="muted">数据范围：{{ selected.store_id ? `仅门店 ${selected.store_id}` : '全部门店' }}。选择“继承角色”使用上方角色默认值；“允许”或“禁用”只覆盖该员工此项权限。变更员工角色或所属门店会清除个人例外。</p>
        <div class="table-wrap organization-table"><table><thead><tr><th>权限</th><th>个人设置</th><th>生效结果</th></tr></thead><tbody>
          <tr v-for="key in selectedRole.assignable" :key="key"><td>{{ matrix.catalog[key] }}</td><td><select v-model="overrides[key]" :disabled="busy" :aria-label="matrix.catalog[key]"><option value="inherit">继承角色</option><option value="allow">允许</option><option value="deny">禁用</option></select></td><td>{{ overrides[key] === 'allow' || (overrides[key] === 'inherit' && savedRolePermissions.includes(key)) ? '允许' : '禁用' }}</td></tr>
        </tbody></table></div>
        <form class="inline-form" @submit.prevent="saveEmployee"><label>修改原因<input v-model.trim="staffReason" minlength="4" maxlength="200" placeholder="说明为何需要单独调整该员工权限" required /><small class="field-hint">至少 4 个字符；保存会撤销该员工的登录会话。</small></label><button class="primary" :disabled="busy">保存个人权限</button><button class="secondary" type="button" :disabled="busy" @click="inheritAll">全部恢复继承</button></form>
      </template>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ApiError, getPermissionMatrix, getStaff, saveRolePermissions, saveStaffPermissions, type ManagedStaff, type PermissionMatrix, type PermissionRole } from './api'
const emit = defineEmits<{ expired: [] }>()
const matrix = ref<PermissionMatrix | null>(null)
const employees = ref<ManagedStaff[]>([])
const savedRoles = ref<Record<string, string[]>>({})
const employeeId = ref(0)
const selected = computed(() => employees.value.find(e => e.id === employeeId.value))
const selectedRole = computed(() => matrix.value?.roles.find(r => r.key === selected.value?.role))
const savedRolePermissions = computed(() => savedRoles.value[selected.value?.role ?? ''] ?? [])
const overrides = reactive<Record<string, string>>({})
const roleReason = ref('')
const staffReason = ref('')
const busy = ref(false)
const error = ref('')
const success = ref('')
function failure(reason: unknown) {
  if (reason instanceof ApiError && reason.status === 401) emit('expired')
  error.value = reason instanceof Error ? reason.message : '权限保存失败。'
}
function resetOverrides() {
  for (const key of Object.keys(overrides)) delete overrides[key]
  for (const key of selectedRole.value?.assignable ?? []) {
    const value = selected.value?.permission_overrides?.[key]
    overrides[key] = value === true ? 'allow' : value === false ? 'deny' : 'inherit'
  }
  staffReason.value = ''
}
function inheritAll() { for (const key of Object.keys(overrides)) overrides[key] = 'inherit' }
async function fetchData() {
  const [permissions, staff] = await Promise.all([getPermissionMatrix(), getStaff()])
  matrix.value = permissions; employees.value = staff
  savedRoles.value = Object.fromEntries(permissions.roles.map(role => [role.key, [...role.permissions]]))
  resetOverrides()
}
async function load() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { await fetchData() } catch (reason) { failure(reason) } finally { busy.value = false }
}
async function saveRole(role: PermissionRole) {
  if (busy.value || roleReason.value.length < 4 || !window.confirm(`确认修改所有${role.label}的默认权限并撤销其旧会话？`)) return
  busy.value = true; error.value = ''; success.value = ''
  try { await saveRolePermissions(role, roleReason.value); await fetchData(); roleReason.value = ''; success.value = '角色权限已保存，相关员工旧会话已撤销。' }
  catch (reason) { failure(reason) } finally { busy.value = false }
}
async function saveEmployee() {
  if (busy.value || !selected.value) return
  busy.value = true; error.value = ''; success.value = ''
  const values = Object.fromEntries(Object.entries(overrides).filter(([, value]) => value !== 'inherit').map(([key, value]) => [key, value === 'allow']))
  try { await saveStaffPermissions(selected.value, values, staffReason.value); await fetchData(); success.value = '个人权限已保存，该员工旧会话已撤销。' }
  catch (reason) { failure(reason) } finally { busy.value = false }
}
onMounted(load)
</script>
