<template>
  <view class="page">
    <view class="page-inner">
    <view class="recipient-topbar"><view class="recipient-brand"><view class="mini-gift"><view></view></view><text>礼遇</text><text class="brand-subtitle">让心意，美好抵达</text></view><button class="help-button" @click="showGuide = !showGuide">{{ showGuide ? '收起指引' : '兑换指引' }} <text>↗</text></button></view>
    <view class="recipient-hero"><view class="hero-copy"><text class="eyebrow">A GIFT FOR YOU</text><text class="hero-title">有一份美好，\n正在等你开启。</text><text class="hero-description">每一份礼物，都藏着一份特别的心意。</text></view><view class="gift-scene"><view class="gift-orbit"></view><view class="gift-spark spark-one">✧</view><view class="gift-spark spark-two">✦</view><view class="gift-leaf leaf-one"></view><view class="gift-leaf leaf-two"></view><view class="gift-shadow"></view><view class="present"><view class="present-bow bow-left"></view><view class="present-bow bow-right"></view><view class="present-lid"></view><view class="present-body"></view><view class="present-ribbon"></view><view class="present-tag">FOR YOU</view></view></view></view>
    <view class="redemption-steps"><view :class="{ current: !voucher && !orderNo, done: voucher || orderNo }"><text class="step-number">01</text><text>验证礼品卡</text></view><text class="step-line"></text><view :class="{ current: voucher && !orderNo, done: orderNo }"><text class="step-number">02</text><text>选择领取方式</text></view><text class="step-line"></text><view :class="{ current: orderNo }"><text class="step-number">03</text><text>等待美好抵达</text></view></view>
    <view v-if="showGuide" class="guide-panel"><text class="section-title">兑换只需三步</text><text>1. 将标签前八位与卡面后八位合为 16 位礼品卡编号，刮开涂层获取 8 位数字卡密。</text><text>2. 验证卡片后，选择可用的领取方式并填写收礼人信息。</text><text>3. 提交申请后保留当前页面，查看订单进度与自提码。</text><text class="guide-tip">旧版卡可填写原卡号和兑换码。请妥善保管卡密。</text></view>
    <view class="card">
      <view v-if="!orderNo">
        <view class="card-title-row"><view><text class="title">开启你的专属礼遇</text><text class="hint">输入礼品卡信息，解锁这份小美好</text></view><text class="card-symbol">✧</text></view>

        <text class="field-label">16 位礼品卡编号</text><input v-model="publicCode" class="input code-input" maxlength="19" inputmode="numeric" type="text" placeholder="前八位 + 后八位，按顺序填写" aria-label="礼品卡编号" @input="formatPublicCodeInput" />
        <text class="field-label">{{ publicCode.replace(/\D/g, '').length === 12 ? '旧版卡兑换码' : '8 位数字卡密' }}</text><input v-model="secretCode" class="input code-input" :maxlength="publicCode.replace(/\D/g, '').length === 12 ? 16 : 8" autocapitalize="characters" type="text" placeholder="刮开卡片涂层后填写" aria-label="刮刮层下卡密" @input="formatSecretCodeInput" />
        <text class="input-hint">兑换码位于礼品卡刮开层下，请注意保密</text>
        <button type="primary" :loading="loading" :disabled="loading || !publicCode.trim() || !secretCode.trim()" @click="verify">{{ loading ? '正在验证礼品…' : '验证我的礼品' }} <text class="button-arrow">→</text></button>

        <view v-if="error" class="error">{{ error }}</view>
        <view v-if="voucher" class="preview">
           <text class="product">{{ voucher.product_name }}</text>
           <text v-for="(item, index) in voucher.items" :key="index" class="hint">{{ item.product_name }} × {{ item.quantity }}</text>
          <text v-if="voucher.expires_at">有效期至：{{ voucher.expires_at }}</text>
          <text class="hint">请选择一种领取方式；可选方式由礼品卡和服务范围决定。</text>
          <button v-if="!deliveryMethod && voucher.supports_pickup" @click="selectMethod('pickup')">门店自提 · 选择有库存的门店</button>
          <button v-if="!deliveryMethod && voucher.supports_shipping" @click="selectMethod('shipping')">快递邮寄 · 填写收件地址</button>

          <view v-if="deliveryMethod" class="form">
          <text class="section-title">{{ deliveryMethod === 'pickup' ? '自提信息' : '收件信息' }}</text>
          <text class="field-label">{{ deliveryMethod === 'pickup' ? '联系人姓名' : '收件人姓名' }}</text><input v-model="recipientName" class="input" placeholder="填写实际领取人姓名" maxlength="80" />
          <text class="field-label">联系手机号</text><input v-model="recipientPhone" class="input" placeholder="用于订单查询和必要通知" type="tel" inputmode="numeric" maxlength="11" />
            <text v-if="deliveryMethod === 'pickup' && pickupStores.length" class="field-label">可自提门店</text><picker v-if="deliveryMethod === 'pickup' && pickupStores.length" :range="pickupStores" range-key="name" @change="selectStore">
            <view class="input picker">{{ selectedStoreName || '请选择有库存的门店' }}</view>
          </picker>
          <text v-if="deliveryMethod === 'pickup' && !pickupStores.length" class="hint">暂无可自提库存，请联系商家。</text>
          <template v-if="deliveryMethod === 'shipping'">
            <text v-if="!shippingRegions.length" class="hint">邮寄地区服务暂不可用，请选择自提或联系商家。</text>
            <text class="field-label">收件地区</text><picker mode="multiSelector" :range="regionColumns" :value="regionIndexes" @columnchange="regionColumnChanged" @change="regionChanged">
              <view class="input picker">{{ selectedRegionLabel || '请选择省 / 市 / 区县' }}</view>
            </picker>
            <text class="field-label">街道及门牌地址</text><input v-model="detail" class="input" placeholder="填写街道、楼栋、单元和门牌号" maxlength="300" />
          </template>
          <label class="remember-order"><switch :checked="rememberOrder" color="#315e4b" @change="rememberOrder = Boolean($event.detail.value)" />记住订单：将订单查询凭证保存在此设备，公共设备请勿开启</label>
          <label class="remember-order"><switch :checked="smsConsent" color="#315e4b" @change="smsConsent = Boolean($event.detail.value)" />短信通知：同意接收本订单必要状态通知，可随时撤回</label>
          <button type="primary" :loading="submitting" @click="submit">提交兑换申请</button>
          </view>
        </view>
      </view>

      <view v-if="orderNo" class="success">
          <view class="order-success-icon">✓</view><text class="title">心意已确认，好礼在路上</text><text class="hint">我们会认真准备你的每一份期待。</text>
          <text v-if="error" class="error">{{ error }}</text>
           <text>申请已提交，订单号：{{ orderNo }}</text>
           <text v-if="orderItems.length" class="hint">礼品内容：{{ orderItems.map(item => `${item.product_name} × ${item.quantity}`).join('、') }}</text>
          <text v-if="orderStatus">当前状态：{{ statusLabel(orderStatus) }}</text>
          <text v-if="packageWeightGrams !== null">包裹实重：{{ packageWeightGrams }} 克</text>
          <template v-if="orderDeliveryMethod === 'shipping'">
            <text>已含首重 1 公斤（¥20）；每开始超出 1 公斤补 ¥10。</text>
            <text v-if="packageWeightGrams === null">商家打包称重后确认是否需要补邮费。</text>
            <text v-else>超重计费 {{ Math.ceil(Math.max(0, packageWeightGrams - 1000) / 1000) }} 公斤；应补 ¥{{ (surchargeDueCents / 100).toFixed(2) }}，已付 ¥{{ (surchargePaidCents / 100).toFixed(2) }}。</text>
            <text v-if="surchargeDueCents > surchargePaidCents">待补邮费：¥{{ ((surchargeDueCents - surchargePaidCents) / 100).toFixed(2) }}。支付功能尚未开放，请联系商家。</text>
          </template>
          <text v-if="trackingNumber">物流单号：{{ trackingNumber }}</text>
          <button v-if="trackingNumber && ['shipped', 'completed'].includes(orderStatus)" :disabled="trackingLoading" @click="refreshTracking">{{ trackingLoading ? '查询中…' : '查询物流轨迹' }}</button>
          <view v-if="tracking?.tracks?.length" class="tracking-list">
            <view v-for="(track, index) in tracking.tracks" :key="`${track.time}-${index}`" class="tracking-item">
              <text>{{ track.time }} · {{ track.status }}</text>
              <text>{{ track.context }}</text>
            </view>
          </view>
          <button v-if="pickupCodeAvailable && !pickupCode" :disabled="pickupCodeLoading" @click="showPickupCode">{{ pickupCodeLoading ? '获取中…' : '查看自提码' }}</button>
          <!-- #ifdef MP-WEIXIN -->
          <button v-if="wechatTemplateIds.length" :disabled="wechatConsentUpdating" @click="authorizeWechatNotifications">{{ wechatConsentUpdating ? '处理中…' : '订阅微信订单通知' }}</button>
          <!-- #endif -->
          <text v-if="pickupCode" class="pickup-code">请向店员出示：{{ pickupCode }}</text>
          <button @click="refreshOrder">刷新订单</button>
          <button v-if="canCancel" @click="cancelOrder">取消申请</button>
          <button v-if="rememberOrder" class="quiet" @click="forgetSavedOrder">从此设备移除查单凭证</button>
          <button v-if="smsConsentGranted" class="quiet" :disabled="smsConsentUpdating" @click="revokeSmsConsent">撤回本订单短信通知授权</button>
          <button class="quiet" @click="startNewRedemption">清除此设备的订单凭证并返回兑换</button>
      </view>
    </view>
    <view class="recipient-promises"><view><text class="promise-icon">◇</text><text>专属礼遇</text></view><view><text class="promise-icon">♧</text><text>用心备礼</text></view><view><text class="promise-icon">✓</text><text>安心领取</text></view></view>
    <view class="recipient-footer"><text>礼遇 LIYU · 每一份心意，都值得被珍惜</text><text class="trial-note">试运行体验 · 仅使用测试礼品卡</text></view>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { cancelRedemption, createRedemption, forgetOrderAccess, getLogisticsTracking, getPickupCode, getPickupStores, getRedemption, getSavedOrderAccess, getShippingRegions, getWechatNotificationTemplates, saveOrderAccess, setSmsNotificationConsent, setWechatNotificationConsent, verifyVoucher, type PickupStore, type ShippingRegion, type VoucherPreview, type RedemptionOrder } from '../../config/api'

const publicCode = ref('')
const showGuide = ref(false)
const secretCode = ref('')
const voucher = ref<VoucherPreview | null>(null)
const error = ref('')
const loading = ref(false)
const submitting = ref(false)
const deliveryMethod = ref<'pickup' | 'shipping' | ''>('')
const recipientName = ref('')
const recipientPhone = ref('')
const storeCode = ref('')
const pickupStores = ref<PickupStore[]>([])
const selectedStoreName = ref('')
const province = ref('')
const city = ref('')
const district = ref('')
const shippingRegions = ref<ShippingRegion[]>([])
const regionIndexes = ref([0, 0, 0])
const regionColumns = computed(() => {
  const province = shippingRegions.value[regionIndexes.value[0]]
  const city = province?.cities[regionIndexes.value[1]]
  return [shippingRegions.value.map(row => row.name), province?.cities.map(row => row.name) || [], city?.districts || []]
})
const selectedRegionLabel = computed(() => [province.value, city.value, district.value].filter(Boolean).join(' '))
const detail = ref('')
const orderNo = ref('')
const requestKey = ref('')
const orderAccessToken = ref('')
const orderStatus = ref('')
const orderItems = ref<{ product_name: string; quantity: number }[]>([])
const trackingNumber = ref('')
const canCancel = ref(false)
const pickupCodeAvailable = ref(false)
const pickupCode = ref('')
const pickupCodeLoading = ref(false)
const packageWeightGrams = ref<number | null>(null)
const surchargeDueCents = ref(0)
const surchargePaidCents = ref(0)
const orderDeliveryMethod = ref('')
const rememberOrder = ref(false)
const smsConsent = ref(false)
const smsConsentGranted = ref(false)
const smsConsentUpdating = ref(false)
const wechatTemplateIds = ref<string[]>([])
const wechatConsentUpdating = ref(false)
const tracking = ref<RedemptionOrder['tracking']>(null)
const trackingLoading = ref(false)

async function verify() {
  if (loading.value) return
  error.value = ''
  voucher.value = null
  deliveryMethod.value = ''
  pickupStores.value = []
  storeCode.value = ''
  selectedStoreName.value = ''
  orderNo.value = ''
  requestKey.value = ''
  orderAccessToken.value = ''
  orderStatus.value = ''
  orderItems.value = []
  trackingNumber.value = ''
  canCancel.value = false
  pickupCodeAvailable.value = false
  pickupCode.value = ''
  pickupCodeLoading.value = false
  packageWeightGrams.value = null
  surchargeDueCents.value = 0
  surchargePaidCents.value = 0
  orderDeliveryMethod.value = ''
  tracking.value = null
  tracking.value = null
  rememberOrder.value = false
  smsConsent.value = false
  smsConsentGranted.value = false
  wechatTemplateIds.value = []
  loading.value = true
  try {
    voucher.value = await verifyVoucher(publicCode.value.replace(/\D/g, ''), secretCode.value)
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '凭证无法验证'
  } finally {
    loading.value = false
  }
}

async function submit() {
  if (submitting.value || orderNo.value || !voucher.value || !deliveryMethod.value || (deliveryMethod.value === 'pickup' && !storeCode.value)
    || (deliveryMethod.value === 'shipping' && (!province.value || !city.value || !district.value))) return
  error.value = ''
  submitting.value = true
  if (!requestKey.value) requestKey.value = `${Date.now()}-${Math.random().toString(36).slice(2, 18)}`

  const payload: Record<string, unknown> = {
    public_code: publicCode.value.replace(/\D/g, ''),
    secret_code: secretCode.value,
    idempotency_key: requestKey.value,
    recipient_name: recipientName.value,
    recipient_phone: recipientPhone.value,
    delivery_method: deliveryMethod.value,
  }

  if (deliveryMethod.value === 'pickup') {
    payload.store_code = storeCode.value
  } else {
    payload.shipping_address = {
      province: province.value,
      city: city.value,
      district: district.value,
      detail: detail.value,
    }
  }

  try {
    const result = await createRedemption(payload)
    orderNo.value = result.order_no
    orderAccessToken.value = result.access_token
    secretCode.value = ''
    if (rememberOrder.value && !saveOrderAccess({ order_no: result.order_no, access_token: result.access_token, expires_at: result.access_token_expires_at })) {
      error.value = '订单已提交，但设备无法保存查单凭证；请保存订单号并保持当前页面。'
    }
    if (smsConsent.value) {
      try {
        await setSmsNotificationConsent(result.order_no, result.access_token, true)
        smsConsentGranted.value = true
      }
      catch { error.value = '订单已提交，但短信通知授权未能保存；你仍可在本页面查询订单。' }
    }
    await refreshOrder()
    // #ifdef MP-WEIXIN
    try { wechatTemplateIds.value = await getWechatNotificationTemplates(result.order_no, result.access_token) }
    catch { wechatTemplateIds.value = [] }
    // #endif
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '提交失败，请稍后重试'
  } finally {
    submitting.value = false
  }
}

function formatPublicCodeInput(event: any) {
  const digits = String(event?.detail?.value ?? publicCode.value).replace(/\D/g, '').slice(0, 16)
  publicCode.value = digits.replace(/(\d{4})(?=\d)/g, '$1 ')
}

function formatSecretCodeInput(event: any) {
  const legacy = publicCode.value.replace(/\D/g, '').length === 12
  secretCode.value = String(event?.detail?.value ?? secretCode.value).replace(legacy ? /[^A-Za-z0-9]/g : /\D/g, '').slice(0, legacy ? 16 : 8).toUpperCase()
}

async function authorizeWechatNotifications() {
  if (wechatConsentUpdating.value || !orderNo.value || !orderAccessToken.value || !wechatTemplateIds.value.length) return
  wechatConsentUpdating.value = true
  try {
    const login = await new Promise<string>((resolve, reject) => uni.login({ provider: 'weixin', success: result => result.code ? resolve(result.code) : reject(new Error('微信授权失败')), fail: reject }))
    const decisions = await new Promise<Record<string, string>>((resolve, reject) => {
      uni.requestSubscribeMessage({
        tmplIds: wechatTemplateIds.value,
        success: result => resolve(Object.fromEntries(wechatTemplateIds.value.map(id => [id, result[id] === 'accept' ? 'accept' : 'reject']))),
        fail: reject,
      })
    })
    await setWechatNotificationConsent(orderNo.value, orderAccessToken.value, login, decisions)
    error.value = '微信通知授权已保存。'
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '无法保存微信通知授权'
  } finally {
    wechatConsentUpdating.value = false
  }
}

async function revokeSmsConsent() {
  if (!orderNo.value || !orderAccessToken.value || smsConsentUpdating.value) return
  smsConsentUpdating.value = true
  try {
    await setSmsNotificationConsent(orderNo.value, orderAccessToken.value, false)
    smsConsentGranted.value = false
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '暂时无法撤回短信授权'
  } finally {
    smsConsentUpdating.value = false
  }
}

async function refreshOrder() {
  if (!orderNo.value || !orderAccessToken.value) return
  try {
    const order = await getRedemption(orderNo.value, orderAccessToken.value)
    orderStatus.value = order.status
    orderItems.value = order.items
    trackingNumber.value = order.tracking_number || ''
    packageWeightGrams.value = order.package_weight_grams
    surchargeDueCents.value = order.surcharge_due_cents
    surchargePaidCents.value = order.surcharge_paid_cents
    orderDeliveryMethod.value = order.delivery_method
    canCancel.value = order.status === 'pending_preparation'
    pickupCodeAvailable.value = order.pickup_code_available === true
    if (!pickupCodeAvailable.value) pickupCode.value = ''
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '暂时无法查询订单'
  }
}

async function refreshTracking() {
  if (!orderNo.value || !orderAccessToken.value || trackingLoading.value) return
  trackingLoading.value = true
  try { tracking.value = await getLogisticsTracking(orderNo.value, orderAccessToken.value) }
  catch (reason) { error.value = reason instanceof Error ? reason.message : '暂时无法查询物流' }
  finally { trackingLoading.value = false }
}

async function showPickupCode() {
  if (pickupCodeLoading.value || pickupCode.value || !orderNo.value || !orderAccessToken.value || !pickupCodeAvailable.value) return
  pickupCodeLoading.value = true
  try {
    const result = await getPickupCode(orderNo.value, orderAccessToken.value)
    pickupCode.value = result.pickup_code
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '暂时无法获取自提码'
  } finally {
    pickupCodeLoading.value = false
  }
}

async function cancelOrder() {
  if (!orderNo.value || !orderAccessToken.value) return
  try {
    await cancelRedemption(orderNo.value, orderAccessToken.value)
    await refreshOrder()
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '取消失败，请联系客服'
  }
}

function statusLabel(status: string) {
  return ({ pending_preparation: '待备货', awaiting_weight: '待称重', awaiting_surcharge_payment: '待补差价', ready_to_ship: '待发货', ready_for_pickup: '待自提', shipped: '运输中', completed: '已完成', cancelled: '已取消', cancellation_pending_refund: '退款处理中' } as Record<string, string>)[status] || status
}

function forgetSavedOrder() {
  forgetOrderAccess()
  rememberOrder.value = false
}

function startNewRedemption() {
  if (!uni.showModal) {
    forgetOrderAccess()
  } else {
    uni.showModal({
      title: '返回礼品兑换',
      content: '此操作只清除本设备上的查单凭证，不会取消订单。继续前请确认已保存订单信息。',
      success: result => { if (result.confirm) clearOrderView() },
    })
    return
  }
  clearOrderView()
}

function clearOrderView() {
  forgetOrderAccess()
  orderNo.value = ''
  orderAccessToken.value = ''
  orderStatus.value = ''
  trackingNumber.value = ''
  packageWeightGrams.value = null
  surchargeDueCents.value = 0
  surchargePaidCents.value = 0
  orderDeliveryMethod.value = ''
  tracking.value = null
  canCancel.value = false
  pickupCodeAvailable.value = false
  pickupCode.value = ''
  voucher.value = null
  deliveryMethod.value = ''
  publicCode.value = ''
  secretCode.value = ''
  rememberOrder.value = false
}

async function selectMethod(method: 'pickup' | 'shipping') {
  deliveryMethod.value = method
  error.value = ''
  if (method === 'shipping') {
    await loadShippingRegions()
    return
  }
  if (method !== 'pickup' || !voucher.value) return
  try {
    pickupStores.value = await getPickupStores(publicCode.value, secretCode.value)
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '暂时无法获取自提门店'
  }
}

async function loadShippingRegions() {
  province.value = city.value = district.value = ''
  shippingRegions.value = []
  try {
    shippingRegions.value = await getShippingRegions()
    regionIndexes.value = [0, 0, 0]
    updateRegionSelection()
  } catch (reason) {
    error.value = reason instanceof Error ? reason.message : '邮寄地区目录暂不可用'
  }
}

function updateRegionSelection() {
  const [provinceIndex, cityIndex, districtIndex] = regionIndexes.value
  province.value = shippingRegions.value[provinceIndex]?.name || ''
  city.value = shippingRegions.value[provinceIndex]?.cities[cityIndex]?.name || ''
  district.value = shippingRegions.value[provinceIndex]?.cities[cityIndex]?.districts[districtIndex] || ''
}

function regionColumnChanged(event: { detail: { column: number; value: number } }) {
  const indexes = [...regionIndexes.value]
  indexes[event.detail.column] = event.detail.value
  if (event.detail.column === 0) indexes[1] = indexes[2] = 0
  if (event.detail.column === 1) indexes[2] = 0
  regionIndexes.value = indexes
  updateRegionSelection()
}

function regionChanged(event: { detail: { value: number[] } }) {
  regionIndexes.value = event.detail.value
  updateRegionSelection()
}

function selectStore(event: { detail: { value: number } }) {
  const store = pickupStores.value[event.detail.value]
  if (!store) return
  storeCode.value = store.code
  selectedStoreName.value = [store.name, store.address].filter(Boolean).join(' · ')
}

onMounted(() => {
  const saved = getSavedOrderAccess()
  if (!saved) return
  orderNo.value = saved.order_no
  orderAccessToken.value = saved.access_token
  rememberOrder.value = true
  refreshOrder()
})
</script>

<style>
.page{min-height:100vh;padding:0 22px 25px;background:radial-gradient(ellipse at 80% 10%,#e9eee2 0,transparent 50%),#f6f5ef;color:#354839;box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','Microsoft YaHei',sans-serif}.page-inner{max-width:510px;margin:0 auto}.recipient-topbar{display:flex;height:78px;align-items:center;justify-content:space-between}.recipient-brand{display:flex;align-items:center;gap:9px}.recipient-brand>text:first-of-type{font-size:22px;font-weight:700;letter-spacing:2px}.brand-subtitle{margin-left:3px;color:#8b9986;font-size:10px}.help-button{display:flex;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0;border-radius:0;background:none!important;color:#85917d!important;font-size:11px;line-height:30px}.help-button::after{border:0}.help-button>text{font-size:14px}.mini-gift{position:relative;width:22px;height:21px;border:1.5px solid #527451;border-radius:3px}.mini-gift::before{position:absolute;top:5px;left:-3px;width:25px;height:5px;border:1.5px solid #527451;border-radius:2px;background:#f2f4eb;content:'';box-sizing:border-box}.mini-gift::after{position:absolute;top:-1px;left:9px;width:2px;height:21px;background:#527451;content:''}.mini-gift>view::before,.mini-gift>view::after{position:absolute;top:-7px;left:3px;width:7px;height:5px;border:1.5px solid #527451;border-radius:8px 8px 0 8px;content:'';transform:rotate(12deg)}.mini-gift>view::after{left:10px;border-radius:8px 8px 8px 0;transform:rotate(-12deg)}.recipient-hero{position:relative;min-height:206px;display:flex;align-items:center}.hero-copy{position:relative;z-index:2;max-width:70%}.eyebrow{display:block;color:#96a186;font-size:9px;font-weight:600;letter-spacing:2px}.hero-title{display:block;margin:14px 0 12px;font-size:32px;font-weight:600;letter-spacing:-1px;line-height:1.45;white-space:pre-line}.hero-description{color:#96a08e;font-size:11px;line-height:1.8}.gift-scene{position:absolute;top:13px;right:-5px;width:187px;height:190px}.gift-orbit{position:absolute;top:8px;right:5px;width:170px;height:170px;border:1px solid #9ba38c30;border-radius:50%}.gift-orbit::after{position:absolute;inset:14px;border:1px dashed #9ba38c30;border-radius:50%;content:''}.gift-shadow{position:absolute;right:9px;bottom:13px;width:145px;height:14px;border-radius:50%;background:#64825f18;filter:blur(4px)}.present{position:absolute;right:22px;bottom:24px;width:116px;height:100px;transform:rotate(-10deg)}.present-body{position:absolute;top:25px;width:112px;height:75px;border:1px solid #d6c49f;border-radius:3px 3px 8px 8px;background:linear-gradient(100deg,#d8c5a1,#eee2c4);box-shadow:inset -13px 0 #bfa77a1c,5px 10px 12px #4763420b}.present-lid{position:absolute;z-index:2;top:13px;left:-7px;width:128px;height:28px;border-radius:4px;background:linear-gradient(90deg,#e8d7b5,#f5ebd3);box-shadow:0 4px 4px #a28b6430}.present-ribbon{position:absolute;z-index:3;top:13px;left:44px;width:23px;height:87px;background:linear-gradient(90deg,#386344,#668461,#376542)}.present-bow{position:absolute;z-index:3;top:-13px;width:45px;height:27px;border:7px solid #5b7e53;border-radius:40px 40px 5px 40px;transform:rotate(25deg)}.bow-left{left:14px}.bow-right{left:56px;border-color:#6d8a5f;border-radius:40px 40px 40px 5px;transform:rotate(-25deg)}.present-tag{position:absolute;z-index:4;top:40px;right:4px;display:flex;width:30px;height:40px;align-items:center;justify-content:center;border-radius:2px;background:#fff9e9;color:#9e8b65;font-size:6px;letter-spacing:1px;transform:rotate(17deg)}.gift-spark{position:absolute;color:#bca276}.spark-one{top:9px;left:30px;font-size:24px}.spark-two{top:30px;right:1px;font-size:12px}.gift-leaf{position:absolute;right:0;bottom:30px;width:15px;height:52px;border-radius:0 80% 0 80%;background:#99ab83;transform:rotate(21deg)}.leaf-two{right:12px;bottom:25px;width:12px;height:38px;background:#bac3a0;transform:rotate(-9deg)}.redemption-steps{display:flex;align-items:center;justify-content:space-between;gap:7px;margin:18px 0 25px}.redemption-steps>view{display:flex;align-items:center;gap:6px;color:#a7ad9f;font-size:10px;white-space:nowrap}.step-number{display:flex;width:23px;height:23px;align-items:center;justify-content:center;border:1px solid #dfe5d8;border-radius:50%;color:#a3ad99;font-size:9px}.redemption-steps>.current{color:#59734e}.current .step-number,.done .step-number{border-color:#55784e;background:#55784e;color:#fff}.redemption-steps>.done{color:#6c865f}.step-line{height:1px;min-width:5px;flex:1;background:#dfe5d8}.card{position:relative;padding:27px;border:1px solid #eeefe7;border-radius:18px;background:#fffefa;box-shadow:0 14px 40px #42553c07}.card-title-row{display:flex;align-items:center;justify-content:space-between}.title{display:block;color:#42543f;font-size:20px;font-weight:600;letter-spacing:-.5px}.hint{display:block;margin:9px 0 25px;color:#a0a695;font-size:11px;line-height:1.8}.card-symbol{align-self:flex-start;color:#afbb9b;font-size:30px;line-height:1}.field-label{display:block;margin-bottom:9px;color:#707c66;font-size:12px;font-weight:500}.input{height:47px;margin-bottom:20px;padding:0 14px;border:1px solid #e5e9dd;border-radius:9px;background:#fbfcf7;color:#3e513c;font-size:13px;box-sizing:border-box}.input:focus-within{border-color:#8a9c79;background:#fff}.code-input{letter-spacing:.8px}.input-hint{display:block;margin:-8px 0 23px;color:#b1b7a6;font-size:10px}.card button{min-height:44px;margin-top:13px;border:1px solid #e4e8dc;border-radius:9px;background:#f7f9f2;color:#65805a;font-size:13px;line-height:44px}.card button::after{border:0}.card button[type=primary]{border-color:#315e4b;background:#315e4b;color:#fff;font-weight:500}.card button[type=primary][disabled]{border-color:#9cafa0;background:#9cafa0;color:#fff}.button-arrow{margin-left:12px;font-size:18px}.error{margin-top:15px;padding:11px 12px;border:1px solid #f5e1d8;border-radius:8px;background:#fdf3ed;color:#b66c50;font-size:12px;line-height:1.7}.preview{display:flex;flex-direction:column;gap:12px;margin-top:24px;padding-top:23px;border-top:1px dashed #e4e8da;color:#8c987f;font-size:12px}.product{color:#566e4c;font-size:19px;font-weight:600}.form{margin-top:21px}.picker{display:flex;align-items:center}.section-title{display:block;margin-bottom:18px;color:#59734e;font-size:15px;font-weight:600}.remember-order{display:flex;align-items:center;gap:7px;margin:15px 0;color:#99a18d;font-size:10px;line-height:1.7}.remember-order switch{flex:none;transform:scale(.65);transform-origin:left center;width:39px}.success{color:#7f8e72;font-size:12px;line-height:1.9;word-break:break-all}.success>text{display:block;margin:7px 0}.success>.title{text-align:center;font-size:19px}.success>.hint{text-align:center;margin-bottom:24px}.order-success-icon{display:flex;width:53px;height:53px;align-items:center;justify-content:center;margin:0 auto 17px;border:6px solid #f0f4e9;border-radius:50%;background:#dfead3;color:#6b8a54;font-size:23px}.pickup-code{margin:20px 0!important;padding:18px;border:1px dashed #c3cfb6;border-radius:9px;background:#f2f5e9;color:#65834f;font-size:21px;font-weight:700;letter-spacing:3px}.card .quiet{border:0;background:none;color:#a0aa94;font-size:10px;line-height:1.8;min-height:28px}.recipient-promises{display:flex;justify-content:center;gap:31px;margin:24px 0}.recipient-promises>view{display:flex;align-items:center;gap:6px;color:#9ba58f;font-size:10px}.promise-icon{font-size:16px}.recipient-footer{display:flex;flex-direction:column;align-items:center;gap:8px;margin-top:28px;color:#aab19d;font-size:10px;letter-spacing:.6px}.trial-note{color:#b9beae;font-size:9px}.guide-panel{display:flex;flex-direction:column;gap:10px;margin-bottom:20px;padding:20px;border:1px solid #e1e8d8;border-radius:12px;background:#eff3e8;color:#829272;font-size:11px;line-height:1.8}.guide-panel .section-title{margin:0}.guide-tip{color:#9ba78e}.tracking-list{margin-top:16px;padding-left:14px;border-left:2px solid #c8d4b8}.tracking-item{display:flex;flex-direction:column;gap:7px;margin:15px 0;color:#80936e;font-size:11px}
@media(min-width:768px){.page{padding-top:14px}.recipient-hero{min-height:236px}.hero-title{font-size:36px}.gift-scene{top:35px;right:7px;transform:scale(1.13)}.recipient-topbar{height:70px}.card{padding:32px}.redemption-steps{margin-bottom:28px}.recipient-footer{margin-top:31px}}
@media(max-width:360px){.page{padding-inline:15px}.card{padding:22px}.hero-title{font-size:28px}.gift-scene{right:-20px;transform:scale(.83);transform-origin:right center}.hero-description{font-size:10px}.brand-subtitle{display:none}.redemption-steps{gap:4px}.redemption-steps>view{gap:4px;font-size:9px}}
</style>
