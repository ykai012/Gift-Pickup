<template>
  <section class="panel">
    <div class="panel-heading"><div><h2>服务商配置</h2><p class="muted">维护微信/支付宝、订阅消息、短信和物流查询参数。凭据加密存储，页面不回显原值。</p></div><button class="secondary" :disabled="busy" @click="load">刷新</button></div>
    <p class="notice">当前只有配置管理，没有已审核的支付、通知或物流适配器。所有连接均保持关闭，填写凭据不会启用真实交易或外部请求。试运行请勿填写真实服务密钥。</p>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <p v-if="success" class="notice success" role="status">{{ success }}</p>
    <article v-for="config in configs" :key="config.key" class="integration-card">
      <div class="integration-heading"><div><h3>{{ config.label }}</h3><p class="muted">{{ config.key }} · {{ config.available ? '适配器可用' : '适配器未接入' }} · {{ config.enabled ? '已启用' : '已关闭' }}</p></div><span class="integration-state">{{ config.enabled ? '开启' : '关闭' }}</span></div>
      <form class="form-grid integration-form" @submit.prevent="save(config)">
        <label>服务商<select v-model="drafts[config.key].provider"><option v-for="provider in config.providers" :key="provider" :value="provider">{{ providerLabel(provider) }}</option></select></label>
        <p v-if="drafts[config.key].provider !== config.provider" class="integration-wide muted">保存后会清除上一服务商的密钥，请重新填写新服务商凭据。</p>
        <label v-for="(meta, name) in config.field_definitions" :key="name" :class="{ 'integration-wide': meta.max && meta.max > 2000 }">
          {{ meta.label }}
          <template>
            <textarea v-if="meta.max && meta.max > 2000" v-model="drafts[config.key].values[name]" rows="5" :maxlength="meta.max" :placeholder="meta.secret ? secretPlaceholder(config, name) : '选填'" />
            <input v-else v-model="drafts[config.key].values[name]" :type="meta.secret ? 'password' : meta.type === 'url' ? 'url' : 'text'" :maxlength="meta.max || 1000" :placeholder="meta.secret ? secretPlaceholder(config, name) : '选填'" :autocomplete="meta.secret ? 'new-password' : 'off'" />
          </template>
          <span v-if="meta.secret && config.fields[name]?.configured" class="field-hint">已加密保存为 {{ config.fields[name].masked }}。留空表示保留；勾选下方选项可删除。</span>
          <span v-else class="field-hint">{{ fieldHelp(config.key, name, meta.type) }}</span>
        </label>
        <label class="check integration-wide"><input v-model="drafts[config.key].enabled" type="checkbox" :disabled="!config.available" />启用连接（{{ config.available ? '适配器已注册，请按上线清单验收' : '适配器未通过审查，当前禁止启用' }}）</label>
        <div v-if="secretNames(config).length" class="integration-wide clear-secrets"><span>清除已保存密钥：</span><label v-for="name in secretNames(config)" :key="name" class="check"><input v-model="drafts[config.key].clearSecrets" type="checkbox" :value="name" />{{ config.field_definitions[name].label }}</label></div>
        <div class="integration-wide"><button class="primary" :disabled="busy">保存配置</button><small v-if="config.updated_at" class="field-hint">上次更新：{{ new Date(config.updated_at).toLocaleString() }}</small></div>
      </form>
    </article>
  </section>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ApiError, getIntegrationConfigs, saveIntegrationConfig, type IntegrationConfig } from './api'

const emit = defineEmits<{ expired: [] }>()
const configs = ref<IntegrationConfig[]>([])
const drafts = reactive<Record<string, { provider: string; enabled: boolean; values: Record<string, string>; clearSecrets: string[] }>>({})
const busy = ref(false)
const error = ref('')
const success = ref('')

function providerLabel(provider: string) {
  return ({ wechat_pay: '微信支付', alipay: '支付宝', wechat_subscription: '微信小程序订阅消息', tencent_cloud: '腾讯云短信', aliyun_sms: '阿里云短信', kuaidi100: '快递100', custom_https: '自定义 HTTPS（未适配）' } as Record<string, string>)[provider] || provider
}
function fieldHelp(configKey: string, field: string, type: string) {
  const common: Record<string, string> = {
    app_id: '在对应平台的应用管理页面查看并复制 AppID。',
    merchant_id: '微信支付商户平台分配的商户号。',
    merchant_serial: '商户 API 证书的证书序列号，不是商户号。',
    api_v3_key: '微信支付商户平台设置的 API v3 密钥。',
    merchant_private_key: '商户自行保管的私钥文件内容；请勿发送给他人。',
    platform_certificate: '从微信支付平台下载的平台证书文件内容。',
    platform_public_key_id: '微信支付平台公钥对应的公钥 ID。',
    platform_public_key: '从微信支付平台获取的平台公钥内容。',
    seller_id: '支付宝商户平台分配的收款方账号 ID。',
    gateway_url: '使用服务商提供的支付网关完整 HTTPS 地址。',
    app_secret: '微信公众平台中该小程序的 AppSecret。',
    template_ready: '在微信公众平台添加订阅消息后复制模板 ID。',
    template_shipped: '对应“已发货”通知模板的模板 ID。',
    template_payment: '对应“补差价”通知模板的模板 ID。',
    template_ready_data: '按模板字段填写 JSON 映射；需与微信模板字段一致。',
    template_shipped_data: '按发货模板字段填写 JSON 映射；需与微信模板字段一致。',
    template_payment_data: '按补差价模板字段填写 JSON 映射；需与微信模板字段一致。',
    endpoint: configKey === 'logistics' ? '填写物流服务商提供的 API 完整 HTTPS 地址。' : '填写服务商提供的 API 接口完整 HTTPS 地址。',
    callback_url: '服务商回调地址；只有服务已接入并完成 HTTPS 配置后才使用。',
    notify_url: '支付平台通知支付结果的 HTTPS 接口地址。',
    customer_code: '快递查询服务商分配给你的客户编码。',
    api_key: '快递查询服务商控制台中生成的 API 密钥。',
    access_key_id: '短信服务商控制台创建的 Access Key ID。',
    access_key_secret: '与 Access Key ID 配套的访问密钥。',
    sms_sdk_app_id: '腾讯云短信控制台分配的短信应用 ID。',
    region: '短信服务所在地域代码，例如 ap-guangzhou。',
    sign_name: '短信模板审核通过后使用的短信签名名称。',
    template_id: '服务商审核通过的短信模板 ID。',
  }
  return common[field] || (type === 'url' ? '请粘贴服务商提供的完整 HTTPS 地址。' : '从对应服务商控制台复制此项配置；试运行勿填写真实凭据。')
}
function secretPlaceholder(config: IntegrationConfig, field: string) {
  return config.fields[field]?.configured ? '已加密保存；留空保持当前密钥' : '不会回显，请在受控环境填写'
}
function secretNames(config: IntegrationConfig) {
  return Object.entries(config.field_definitions).filter(([, field]) => field.secret).map(([name]) => name)
}
function setDraft(config: IntegrationConfig) {
  const values: Record<string, string> = {}
  for (const [name, field] of Object.entries(config.fields)) values[name] = field.value || ''
  drafts[config.key] = { provider: config.provider, enabled: config.enabled, values, clearSecrets: [] }
}
function handleFailure(reason: unknown) {
  if (reason instanceof ApiError && reason.status === 401) emit('expired')
  error.value = reason instanceof Error ? reason.message : '操作失败，请重试。'
}
async function load() {
  if (busy.value) return
  busy.value = true; error.value = ''; success.value = ''
  try { configs.value = await getIntegrationConfigs(); configs.value.forEach(setDraft) }
  catch (reason) { handleFailure(reason) }
  finally { busy.value = false }
}
async function save(config: IntegrationConfig) {
  if (busy.value) return
  busy.value = true; error.value = ''; success.value = ''
  try {
    const draft = drafts[config.key]
    const saved = await saveIntegrationConfig(config.key, {
      provider: draft.provider,
      enabled: draft.enabled,
      values: draft.values,
      clear_secrets: draft.clearSecrets,
    })
    const index = configs.value.findIndex(row => row.key === config.key)
    if (index >= 0) configs.value[index] = saved
    setDraft(saved)
    success.value = `${config.label}配置已加密保存，连接仍保持关闭。`
  } catch (reason) { handleFailure(reason) }
  finally {
    // Do not retain submitted credentials in the form after either result.
    for (const name of secretNames(config)) drafts[config.key].values[name] = ''
    busy.value = false
  }
}
onMounted(load)
</script>
