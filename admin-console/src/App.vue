<template>
  <main class="shell" :class="{ 'login-shell': !staff }">
    <section v-if="!staff" class="login-layout">
      <div class="login-story">
        <a class="brand login-brand" href="/"><span class="brand-mark"><UiIcon name="gift" :size="25" /></span><span><strong>礼遇</strong><small>让心意，美好抵达</small></span></a>
        <div class="login-story-body"><span class="eyebrow">GIFT A LITTLE HAPPINESS</span><h1>每一份心意，<br />都值得美好相遇<span>。</span></h1><p>把礼物交给我们，把美好留给彼此。<br />让礼品管理更简单，让每一次交付更有温度。</p><GiftArt /></div>
        <div class="login-story-footer"><span>从一张礼品卡，到一次美好体验</span><span>EST. 2026</span></div>
      </div>
      <div class="login-form-side"><span class="login-environment"><i></i>商家工作台 · 试运行</span><div class="login-card"><span class="eyebrow">WELCOME BACK</span><h2>欢迎回来</h2><p class="login-description">登录工作台，开启今天的美好。</p>
        <form @submit.prevent="signIn">
          <label for="username">员工账号<div class="input-icon"><UiIcon name="user" :size="18" /><input id="username" v-model.trim="username" autocomplete="username" placeholder="请输入员工账号" required /></div></label>
          <label for="password">登录密码<div class="input-icon"><UiIcon name="lock" :size="18" /><input id="password" v-model="password" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" placeholder="请输入登录密码" required /><button type="button" class="password-toggle" :aria-label="showPassword ? '隐藏密码' : '显示密码'" :aria-pressed="showPassword" @click="showPassword = !showPassword"><UiIcon name="eye" :size="18" /></button></div></label>
          <div class="login-helper"><span><UiIcon name="shield" :size="14" />账号权限保护</span><span>账号问题请联系管理员</span></div>
          <p v-if="error" class="notice error" role="alert">{{ error }}</p>
          <button class="primary login-submit" :disabled="busy">{{ busy ? '正在登录…' : '登录商家工作台' }}<UiIcon name="arrow" :size="18" /></button>
        </form>
        <p class="login-bottom-note">用心经营每一份礼遇</p>
      </div><footer class="login-footer">礼遇 · 礼品自提系统<span>仅使用试运行数据</span></footer></div>
    </section>

    <template v-else>
      <button v-if="mobileNavOpen" class="sidebar-backdrop" aria-label="关闭导航" @click="mobileNavOpen = false"></button>
      <aside class="sidebar" :class="{ 'is-open': mobileNavOpen }">
        <button class="brand sidebar-brand" @click="navigate('dashboard')"><span class="brand-mark"><UiIcon name="gift" :size="25" /></span><span><strong>礼遇<span class="brand-english">LIYU</span></strong><small>礼品自提 · 商家工作台</small></span></button>
        <nav class="side-nav" aria-label="工作台导航"><template v-for="group in navGroups" :key="group.label"><div v-if="group.items.length" class="nav-group"><span class="nav-label">{{ group.label }}</span><button v-for="item in group.items" :key="item.key" :class="{ active: tab === item.key }" :aria-current="tab === item.key ? 'page' : undefined" @click="navigate(item.key)"><UiIcon :name="item.icon" /><span>{{ item.label }}</span><span v-if="tab === item.key" class="nav-active-dot"></span></button></div></template></nav>
        <div class="sidebar-bottom"><div class="sidebar-note"><span class="note-icon"><UiIcon name="leaf" :size="19" /></span><strong>把心意，交付得更好</strong><p>每一笔记录，都是美好体验的开始。</p></div><div class="sidebar-version"><span><i></i>本机试运行</span><span>v1.0</span></div></div>
      </aside>
      <div class="workspace">
        <header class="topbar"><div class="breadcrumb"><button class="mobile-menu quiet" aria-label="打开导航" @click="mobileNavOpen = !mobileNavOpen"><UiIcon name="menu" /></button><span>商家工作台</span><UiIcon name="chevron" :size="13" /><strong>{{ currentPage.label }}</strong></div><div class="account"><span class="trial-badge">试运行</span><span class="account-avatar">{{ staff.name.slice(0, 1) }}</span><div class="account-info"><strong>{{ staff.name }}</strong><small>{{ roleLabel(staff.role) }}</small></div><button class="logout-button" aria-label="退出登录" title="退出登录" @click="signOut"><UiIcon name="logout" :size="18" /></button></div></header>
        <div class="workspace-body"><div class="page-heading"><div><span class="eyebrow">{{ currentPage.english }}</span><h1>{{ tab === 'dashboard' ? `${greeting}，${staff.name}` : currentPage.label }}<span v-if="tab === 'dashboard'" class="greeting-leaf"><UiIcon name="leaf" :size="24" /></span></h1><p>{{ currentPage.description }}</p></div><span class="date-chip"><UiIcon name="calendar" :size="16" />{{ todayLabel }}</span></div>

      <p v-if="error" class="notice error" role="alert">{{ error }}</p>
      <p v-if="success" class="notice success" role="status">{{ success }}</p>

      <DashboardPanel v-if="tab === 'dashboard'" :actor="staff" @navigate="navigate" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" />
      <OrdersPanel v-if="tab === 'orders' && can('orders.view')" :actor="staff" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" />
      <OrganizationPanel v-if="tab === 'organization'" :actor="staff" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" @stores-changed="loadProductsKeepTab" />
      <ReportsPanel v-if="tab === 'reports' && can('reports.view')" :actor="staff" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" />
      <IntegrationsPanel v-if="tab === 'integrations'" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" />
      <PermissionsPanel v-if="tab === 'permissions' && can('permissions.manage')" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" />
      <ExportsPanel v-if="tab === 'exports'" :actor="staff" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" />
      <PreprintedCardsPanel v-if="tab === 'cards' && can('cards.view')" :actor="staff" @expired="clearLocalSession(); setMessage('登录已过期，请重新登录。', true)" />
      <p v-if="tab === 'none'" class="notice">当前账号尚未分配工作台功能，请联系管理员。</p>

      <template v-if="tab === 'sales' && can('sales.create')"><div class="sales-layout"><section class="panel">
        <div class="panel-heading"><div><h2>登记线下销售</h2><p class="muted">确认线下收款后登记，再扫描已入库的预制卡，打印卡号前八位。</p></div></div>
        <form class="form-grid" @submit.prevent="submitSale">
          <div class="store-field"><label>销售门店<select v-if="stores.length" v-model.number="sale.store_id" required :disabled="staff.store_id !== null"><option :value="0" disabled>请选择销售门店</option><option v-for="store in stores" :key="store.id" :value="store.id">{{ store.name }}（{{ store.code }}）</option></select><input v-else-if="staff.store_id !== null || !can('stores.manage')" v-model.number="sale.store_id" type="number" min="1" required :disabled="staff.store_id !== null" placeholder="联系管理员确认门店编号" /></label><div v-if="!stores.length && staff.store_id === null && can('stores.manage')" class="no-store-help">还没有可选门店。先创建门店，再登记销售。<button type="button" class="text-button" @click="navigate('organization')">前往门店管理 <UiIcon name="arrow" :size="14" /></button></div><small v-if="stores.length" class="field-hint">选择顾客付款的门店；绑定门店的账号会自动选中。</small><small v-else-if="staff.store_id !== null" class="field-hint">此账号已绑定门店 {{ staff.store_id }}。</small><small v-else-if="!can('stores.manage')" class="field-hint">无法查看门店编号时，请联系管理员分配门店。</small></div>
          <label>付款方式<select v-model="sale.payment_method"><option value="cash">现金</option><option value="wechat_offline">微信（线下收款）</option><option value="alipay_offline">支付宝（线下收款）</option><option value="bank_card">银行卡</option><option value="other">其他</option></select><small class="field-hint">选择门店已实际收到款项的方式；这里只登记线下收款。</small></label>
           <div class="sale-gift-lines"><div class="sale-gift-lines-heading"><strong>礼品内容</strong><small>同一销售单里的商品合并为一份礼品，只制作一张卡。</small></div><div v-for="(line, index) in sale.lines" :key="index" class="sale-gift-line"><label>商品<select v-model.number="line.product_id" required><option :value="0" disabled>选择商品</option><option v-for="item in products" :key="item.id" :value="item.id">{{ item.name }}（¥{{ money(item.price_cents) }}）</option></select></label><label>件数<input v-model.number="line.quantity" type="number" min="1" max="200" required /></label><button v-if="sale.lines.length > 1" type="button" class="quiet" @click="removeSaleLine(index)">移除</button></div><button type="button" class="secondary" @click="addSaleLine">＋ 添加商品</button></div>
          <label v-if="can('sales.discount')">本单实收金额（元，可选）<input v-model="sale.paid_amount_yuan" type="number" min="0" step="0.01" placeholder="留空按商品金额收款" /><small class="field-hint">有折扣时填顾客实际支付总额；无折扣可留空自动计算。</small></label>
           <label>小票号{{ salesPolicy.receipt_required ? '（必填）' : '（可选）' }}<input v-model.trim="sale.receipt_no" maxlength="80" placeholder="填写门店小票上的编号" :required="salesPolicy.receipt_required" /><small class="field-hint">小票号不能与其他销售重复，用于之后查账。</small></label>
           <div v-if="staff.role === 'admin'" class="sale-policy"><label><input v-model="salesPolicy.receipt_required" type="checkbox" /> 要求登记小票号</label><button type="button" class="secondary" :disabled="salesPolicySaving" @click="saveSalesSettings">{{ salesPolicySaving ? '保存中…' : '保存销售设置' }}</button></div>
          <div class="form-actions"><button class="primary" :disabled="busy || !sale.store_id">确认已收款并登记</button></div>
        </form>
        <div v-if="saleResult" class="result-box"><strong>销售已登记：{{ saleResult.sale_no }}</strong><p>实收金额：¥{{ money(saleResult.paid_amount_cents) }}</p><p>销售单已经保存。请在下方扫描预制卡后八位，打印前八位并贴卡，检查后确认激活。</p></div>
      </section><aside class="sales-guide"><div class="guide-gift"><GiftArt /></div><span class="eyebrow">A THOUGHTFUL START</span><h3>把一份心意，<br />变成一份期待。</h3><p>完成销售登记后，为顾客准备一张专属礼品卡。</p><ol><li><span>01</span><div><strong>确认线下收款</strong><small>核对商品、数量与实收金额</small></div></li><li><span>02</span><div><strong>登记本次销售</strong><small>填写收款方式与小票信息</small></div></li><li><span>03</span><div><strong>打印并确认礼品卡</strong><small>检查纸卡后确认激活</small></div></li></ol></aside></div>
      <section class="panel print-settings"><div class="panel-heading"><div><h2>打印设置与预览</h2><p class="muted">30 × 15 mm 标签只打印卡号前八位及品牌，贴在卡片预留位置，与工厂后八位组成十六位编号。</p></div><button class="secondary" :disabled="printerLoading" @click="loadPrinters">{{ printerLoading ? '正在连接…' : '连接 / 刷新打印机' }}</button></div><p v-if="printerError" class="notice error">{{ printerError }}</p><div class="print-options"><label>本机打印机<select v-model="printOptions.printer"><option value="">自动选择（优先虚拟打印机）</option><option v-for="item in printers" :key="item.name" :value="item.name">{{ item.name }}{{ item.isDefault ? '（默认）' : '' }}</option></select></label><label>纸张<select v-model="printOptions.paper"><option value="label-30x15">前八位标签 30 × 15 mm</option><option value="a4">A4 标签纸单枚</option></select></label></div><div class="print-preview-wrap"><div class="print-preview prefix-preview" aria-label="前八位标签打印预览"><div class="preview-brand"><span class="preview-brand-row"><i class="preview-brand-mark"></i><strong class="preview-brand-name">礼遇 <small class="preview-brand-en">LIYU</small></strong><span class="preview-brand-kind">礼品卡</span></span><span class="preview-brand-tagline">让心意，美好抵达</span></div><div class="preview-rule"></div><small class="preview-label">礼品卡编号前八位</small><b class="preview-prefix">0123 4567</b><small class="preview-hint">与卡面后八位合为完整卡号</small></div><p>示例号码仅供排版参考。门店不打印卡密，原有刮刮层请保持完整。</p></div></section>
      <section class="panel sales-history">
        <div class="panel-heading"><div><h2>最近销售与出卡</h2><p class="muted">一笔销售关联一张预制卡，补打沿用原前八位。撤销销售会作废整张卡，请收回卡片。</p></div><button class="secondary" :disabled="salesLoading" @click="loadSalesHistory">刷新记录</button></div>
        <p v-if="salesError" class="notice error">{{ salesError }}</p>
        <div class="table-wrap"><table><thead><tr><th>销售单 / 时间</th><th>商品与数量</th><th>实收金额</th><th>出卡状态</th><th>操作</th></tr></thead><tbody>
          <tr v-for="row in salesHistory" :key="row.sale_id"><td>{{ row.sale_no }}<small>{{ row.paid_at ? new Date(row.paid_at).toLocaleString() : '时间未知' }}</small><small v-if="row.receipt_no">小票：{{ row.receipt_no }}</small><small v-if="row.card_suffix">卡号后八位：{{ row.card_suffix }}</small></td><td>{{ row.items.map(item => `${item.product_name} × ${item.quantity}`).join('、') }}</td><td>¥{{ money(row.paid_amount_cents) }}</td><td><span class="status-badge" :class="{ 'is-waiting': row.print_batch?.status === 'ready', 'is-muted': row.status === 'cancelled' }">{{ row.status === 'cancelled' ? '销售已撤销' : row.card_status === 'redeemed' ? '已兑换' : row.card_status === 'active' ? '已激活' : printStatusLabel(row.print_batch?.status, row.print_batch?.created_at) }}</span><small v-if="row.print_batch">{{ new Date(row.print_batch.created_at).toLocaleString() }}</small></td>
            <td><div v-if="row.status === 'paid'" class="sale-card-actions">
              <template v-if="row.print_batch?.status === 'ready'"><div class="employee-actions"><button v-if="row.print_batch.channel === 'bridge'" class="primary" :disabled="busy || printBatchExpired(row.print_batch.created_at)" @click="confirmReadyBatch(row.print_batch.batch_no)">{{ printBatchExpired(row.print_batch.created_at) ? '已超时，请关闭后重打' : '核对贴卡后确认' }}</button><button class="quiet" :disabled="busy" @click="voidReadyBatch(row.print_batch.batch_no)">未打印或不确定，关闭任务</button></div></template>
              <template v-else><form v-if="!row.print_batch || ['failed','unknown'].includes(row.print_batch.status) || row.can_reprint" class="sale-card-scan" @submit.prevent="startBrowserPrint(row)"><input v-if="!row.card_suffix" v-model.trim="cardSuffixInputs[row.sale_id]" inputmode="numeric" maxlength="8" pattern="[0-9]{8}" required placeholder="扫描卡面后八位" aria-label="预制卡后八位编号" autocomplete="off" /><button class="secondary" :disabled="busy">{{ row.can_reprint ? '补打原前八位' : row.card_suffix ? '重打原前八位' : '关联预制卡并打印前八位' }}</button></form><span v-else class="muted">{{ row.card_suffix ? '已完成出卡' : '旧版卡记录' }}</span></template>
              <div class="employee-actions"><button v-if="can('sales.reverse') && row.reversible" class="quiet" :disabled="busy" @click="reverseSaleRecord(row)">撤销 / 更改此销售</button><span v-else-if="!row.reversible" class="muted">{{ row.reverse_block_reason || '礼品已进入兑换或履约流程，不可撤销' }}</span></div>
            </div><span v-else class="muted">可重新登记更正后的销售</span></td>
          </tr><tr v-if="!salesHistory.length"><td colspan="5" class="empty">{{ salesLoading ? '正在加载销售记录…' : '登记销售后，在这里扫描预制卡并出卡。' }}</td></tr>
        </tbody></table></div>
      </section></template>

      <section v-if="tab === 'inventory' && can('inventory.view')" class="panel">
        <div class="panel-heading"><div><h2>库存管理</h2><p class="muted">入库操作会记录库存流水。</p></div><button class="secondary" @click="refreshInventory">刷新</button></div>
        <form v-if="can('inventory.receive')" class="inline-form inventory-form" @submit.prevent="submitReceipt">
          <div class="store-field"><label>入库门店<select v-if="stores.length" v-model.number="receipt.store_id" required :disabled="staff.store_id !== null"><option :value="0" disabled>请选择入库门店</option><option v-for="store in stores" :key="store.id" :value="store.id">{{ store.name }}（{{ store.code }}）</option></select><input v-else-if="staff.store_id !== null || !can('stores.manage')" v-model.number="receipt.store_id" type="number" min="1" placeholder="联系管理员确认门店编号" required :disabled="staff.store_id !== null" /></label><div v-if="!stores.length && staff.store_id === null && can('stores.manage')" class="no-store-help">还没有可选门店。先创建门店，再办理入库。<button type="button" class="text-button" @click="navigate('organization')">前往门店管理 <UiIcon name="arrow" :size="14" /></button></div><small v-if="stores.length" class="field-hint">本次库存会记入所选门店；绑定门店的账号会自动选中。</small><small v-else-if="staff.store_id !== null" class="field-hint">此账号已绑定门店 {{ staff.store_id }}。</small><small v-else-if="!can('stores.manage')" class="field-hint">无法查看门店编号时，请联系管理员分配门店。</small></div>
          <label>入库商品<select v-model.number="receipt.product_id" required><option :value="0" disabled>选择商品</option><option v-for="item in products" :key="item.id" :value="item.id">{{ item.name }}</option></select><small class="field-hint">请先在商品管理中创建商品。</small></label>
          <label>入库数量<input v-model.number="receipt.quantity" type="number" min="1" placeholder="填写件数" required /><small class="field-hint">填写本次实际入库的件数。</small></label>
          <label>入库备注<input v-model.trim="receipt.receipt_reference" minlength="4" maxlength="80" placeholder="至少 4 个字符，例如：采购单入库" required @input="clearFormError" /><small class="field-hint">至少 4 个字符，用于查询这笔库存流水。</small></label>
          <button class="primary" :disabled="busy || !receipt.store_id">确认入库</button>
        </form>
        <div class="table-wrap"><table><thead><tr><th>门店</th><th>商品</th><th>现存</th><th>锁定</th><th>可用</th></tr></thead><tbody>
          <tr v-for="row in inventory" :key="`${row.store_id}-${row.product_id}`"><td>{{ row.store_name }}</td><td>{{ row.product_name }}</td><td>{{ row.on_hand }}</td><td>{{ row.reserved }}</td><td>{{ row.on_hand - row.reserved }}</td></tr>
          <tr v-if="!inventory.length"><td colspan="5" class="empty">暂无库存记录</td></tr>
        </tbody></table></div>
      </section>

      <section v-if="tab === 'products' && can('products.manage')" class="panel">
        <div class="panel-heading"><div><h2>商品管理</h2><p class="muted">有效期按销售日起计算；售价单位为人民币。</p></div></div>
        <form class="inline-form product-form" @submit.prevent="submitProduct">
          <label>商品编码<input v-model.trim="product.sku" placeholder="例如 GIFT-001" maxlength="48" required /><small class="field-hint">商家自定义的商品编号，用于内部识别。</small></label>
          <label>商品名称<input v-model.trim="product.name" placeholder="为这份好礼取个名字" maxlength="160" required /></label>
          <label>售价（元）<input v-model.number="product.price_yuan" type="number" min="0" step="0.01" placeholder="例如 128.00" required /><small class="field-hint">按人民币元填写。0 元代表免费商品；销售时据此计算应收金额。</small></label>
          <label>有效期（天）<input v-model.number="product.validity_days" type="number" min="1" max="36500" placeholder="例如 365" /><small class="field-hint">从销售收款日开始计算；365 表示一年有效，留空表示长期有效。</small></label>
          <label class="check"><input v-model="product.supports_pickup" type="checkbox" />支持自提<small class="field-hint">允许收礼人选择有库存的门店。</small></label>
          <label class="check"><input v-model="product.supports_shipping" type="checkbox" />支持邮寄<small class="field-hint">试运行期间邮寄功能关闭，此选项不会启用真实邮寄。</small></label>
          <button class="primary" :disabled="busy">新增商品</button>
        </form>
        <div class="table-wrap"><table><thead><tr><th>编码</th><th>名称</th><th>售价</th><th>有效期</th><th>状态</th></tr></thead><tbody>
          <tr v-for="item in products" :key="item.id"><td>{{ item.sku }}</td><td>{{ item.name }}</td><td>¥{{ money(item.price_cents) }}</td><td>{{ item.validity_days ? `${item.validity_days}天` : '未设置' }}</td><td><span class="status-badge" :class="{ 'is-muted': item.status !== 'active' }">{{ item.status === 'active' ? '已上架' : '已下架' }}</span></td></tr>
          <tr v-if="!products.length"><td colspan="5" class="empty">还没有商品，添加第一份值得分享的好礼吧</td></tr>
        </tbody></table></div>
      </section>
        <footer class="workspace-footer"><span>礼遇 LIYU <span>· 让心意，美好抵达</span></span><span>礼品自提系统 · 商家工作台</span></footer>
        </div>
      </div>
    </template>
  </main>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import UiIcon from './UiIcon.vue'
import GiftArt from './GiftArt.vue'
import DashboardPanel from './DashboardPanel.vue'
import OrdersPanel from './OrdersPanel.vue'
import OrganizationPanel from './OrganizationPanel.vue'
import ReportsPanel from './ReportsPanel.vue'
import IntegrationsPanel from './IntegrationsPanel.vue'
import PermissionsPanel from './PermissionsPanel.vue'
import ExportsPanel from './ExportsPanel.vue'
import PreprintedCardsPanel from './PreprintedCardsPanel.vue'
import './cards.css'
import { ApiError, clearSession, confirmBrowserPrint, createProduct, createSale, failBrowserPrint, getInventory, getLocalPrinters, getMe, getProducts, getSales, getSalesPolicy, getStores, hasPermission, login, logout, receiveStock, reverseSale, saveSalesPolicy, submitLocalPrint, type BrowserPrintSale, type InventoryRow, type LocalPrinter, type Product, type SalesPolicy, type Staff, type Store } from './api'

const staff = ref<Staff | null>(readStaff())
type Tab = 'dashboard' | 'sales' | 'cards' | 'inventory' | 'products' | 'orders' | 'organization' | 'reports' | 'integrations' | 'permissions' | 'exports' | 'none'
const tab = ref<Tab>('none')
const can = (key: string) => hasPermission(staff.value, key)
function selectLanding() { tab.value = 'dashboard' }
const showPassword = ref(false)
const mobileNavOpen = ref(false)
const pages: Record<string, { label: string; english: string; description: string }> = {
  dashboard: { label: '工作台概览', english: 'YOUR DAILY WORKSPACE', description: '今天也为每一份心意，准备一次美好的相遇。' },
  orders: { label: '订单履约', english: 'ORDER FULFILLMENT', description: '从备货到交付，照顾好每一份期待。' },
  sales: { label: '登记销售', english: 'SALES REGISTRATION', description: '记录一份心意，开启一段礼遇。' },
  cards: { label: '预制卡管理', english: 'PREPRINTED GIFT CARDS', description: '生成工厂文件，接收卡片，为每次出卡做好准备。' },
  inventory: { label: '库存管理', english: 'INVENTORY MANAGEMENT', description: '好礼备齐，美好随时发生。' },
  products: { label: '商品管理', english: 'GIFT COLLECTION', description: '精选每一份好礼，让心意有更多选择。' },
  organization: { label: '门店与员工', english: 'STORES & TEAM', description: '连接门店与伙伴，一起交付美好。' },
  reports: { label: '经营汇总', english: 'BUSINESS INSIGHTS', description: '让每一笔经营，都清晰可见。' },
  exports: { label: '数据导出', english: 'DATA EXPORTS', description: '整理业务记录，让核对更轻松。' },
  integrations: { label: '服务商配置', english: 'CONNECTED SERVICES', description: '管理业务服务，让每个环节顺畅相连。' },
  permissions: { label: '权限管理', english: 'ACCESS CONTROL', description: '为每位伙伴，分配恰到好处的工作权限。' },
}
const currentPage = computed(() => pages[tab.value] || { label: '商家工作台', english: 'WORKSPACE', description: '' })
const navGroups = computed(() => [
  { label: '工作空间', items: [{ key: 'dashboard', label: '工作台概览', icon: 'grid', visible: true }, { key: 'orders', label: '订单履约', icon: 'orders', visible: can('orders.view') }, { key: 'sales', label: '登记销售', icon: 'sale', visible: can('sales.create') }].filter(item => item.visible) },
  { label: '商品与门店', items: [{ key: 'cards', label: '预制卡管理', icon: 'gift', visible: can('cards.view') }, { key: 'products', label: '商品管理', icon: 'gift', visible: can('products.manage') }, { key: 'inventory', label: '库存管理', icon: 'box', visible: can('inventory.view') }, { key: 'organization', label: '门店与员工', icon: 'store', visible: can('stores.manage') || can('staff.manage') }].filter(item => item.visible) },
  { label: '经营与设置', items: [{ key: 'reports', label: '经营汇总', icon: 'chart', visible: can('reports.view') }, { key: 'exports', label: '数据导出', icon: 'download', visible: !!staff.value?.permissions?.some(key => key.startsWith('exports.')) }, { key: 'integrations', label: '服务商配置', icon: 'settings', visible: can('integrations.manage') }, { key: 'permissions', label: '权限管理', icon: 'shield', visible: can('permissions.manage') }].filter(item => item.visible) },
])
const hour = Number(new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Shanghai', hour: 'numeric', hourCycle: 'h23' }).format(new Date()))
const greeting = hour < 6 ? '夜深了' : hour < 12 ? '早上好' : hour < 18 ? '下午好' : '晚上好'
const todayLabel = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', month: 'long', day: 'numeric', weekday: 'long' }).format(new Date())
function navigate(target: string) {
  if (!navGroups.value.some(group => group.items.some(item => item.key === target))) return
  mobileNavOpen.value = false; setMessage('')
  if (target === 'inventory') { void loadInventory(); return }
  if (target === 'products') { void loadProducts(); return }
  tab.value = target as Tab
  if (target === 'sales') void loadSalesHistory()
}
const username = ref('')
const password = ref('')
const busy = ref(false)
const error = ref('')
const success = ref('')
const products = ref<Product[]>([])
const stores = ref<Store[]>([])
const inventory = ref<InventoryRow[]>([])
const saleResult = ref<Record<string, any> | null>(null)
const salesHistory = ref<BrowserPrintSale[]>([])
const cardSuffixInputs = reactive<Record<number, string>>({})
const salesLoading = ref(false)
const salesError = ref('')
const printers = ref<LocalPrinter[]>([])
const printerLoading = ref(false)
const printerError = ref('')
const salesPolicy = reactive<SalesPolicy>({ receipt_required: true })
const salesPolicySaving = ref(false)
const printOptions = reactive({ printer: '', paper: 'label-30x15', template: 'classic', layout: 'single' })
const sale = reactive({ store_id: staff.value?.store_id ?? 0, payment_method: 'wechat_offline', lines: [{ product_id: 0, quantity: 1 }], receipt_no: '', paid_amount_yuan: '' })
const receipt = reactive({ store_id: staff.value?.store_id ?? 0, product_id: 0, quantity: 1, receipt_reference: '' })
const product = reactive({ sku: '', name: '', price_yuan: '' as number | '', validity_days: 365 as number | '', supports_pickup: true, supports_shipping: true })

function readStaff(): Staff | null {
  try { return JSON.parse(sessionStorage.getItem('gift-pickup-staff') || 'null') as Staff | null } catch { return null }
}
function money(cents: unknown) { return (Number(cents || 0) / 100).toFixed(2) }
function roleLabel(role: string) { return ({ admin: '管理员', operations: '运营', store_manager: '店长', clerk: '店员' } as Record<string, string>)[role] || role }
function setMessage(message: string, isError = false) { error.value = isError ? message : ''; success.value = isError ? '' : message }
function clearFormError() { if (error.value) error.value = ''; if (success.value) success.value = '' }

async function signIn() {
  busy.value = true; setMessage('')
  try {
    const result = await login(username.value, password.value)
    sessionStorage.setItem('gift-pickup-token', result.token)
    sessionStorage.setItem('gift-pickup-staff', JSON.stringify(result.staff))
    staff.value = result.staff
    selectLanding()
    sale.store_id = result.staff.store_id ?? 0
    receipt.store_id = result.staff.store_id ?? 0
    password.value = ''
    await loadStores()
    await loadProductsKeepTab()
    await loadSalesPolicy()
  } catch (reason) { setMessage(message(reason), true) } finally { busy.value = false }
}
function clearLocalSession() { clearSession(); staff.value = null; saleResult.value = null; products.value = []; inventory.value = []; password.value = ''; tab.value = 'sales' }
async function signOut() {
  try { await logout() } catch { setMessage('退出请求未完成，会话将在到期后失效。', true) }
  finally { clearLocalSession() }
}

async function loadProducts() {
  tab.value = 'products'; busy.value = true
  try { products.value = await getProducts() } catch (reason) { setMessage(message(reason), true) } finally { busy.value = false }
}
async function loadInventory() { tab.value = 'inventory'; await refreshInventory(); if (!products.value.length) await loadProductsKeepTab() }
async function loadProductsKeepTab() {
  if (!can('products.view')) { products.value = []; return }
  const current = tab.value
  try { products.value = await getProducts() } catch (reason) { setMessage(message(reason), true) }
  tab.value = current
  if (current === 'inventory') await refreshInventory()
}
async function loadStores() {
  if (!can('stores.view')) { stores.value = []; return }
  try {
    stores.value = await getStores()
    if (staff.value?.store_id !== null && staff.value?.store_id !== undefined) {
      sale.store_id = staff.value.store_id; receipt.store_id = staff.value.store_id
    } else if (stores.value.length === 1) {
      sale.store_id = stores.value[0].id; receipt.store_id = stores.value[0].id
    }
  } catch (reason) { setMessage(message(reason), true) }
}
async function refreshInventory() { busy.value = true; try { inventory.value = await getInventory() } catch (reason) { setMessage(message(reason), true) } finally { busy.value = false } }

async function submitSale() {
  busy.value = true; setMessage(''); saleResult.value = null
  try {
    saleResult.value = await createSale({ store_id: sale.store_id, payment_method: sale.payment_method, receipt_no: sale.receipt_no || undefined,
      ...(sale.paid_amount_yuan !== '' && can('sales.discount') ? { paid_amount_cents: Math.round(Number(sale.paid_amount_yuan) * 100) } : {}),
      lines: sale.lines.map(line => ({ ...line })) })
    sale.paid_amount_yuan = ''
    setMessage('线下销售已登记。')
    await loadSalesHistory()
  } catch (reason) { setMessage(message(reason), true) } finally { busy.value = false }
}
function addSaleLine() { sale.lines.push({ product_id: 0, quantity: 1 }) }
function removeSaleLine(index: number) { if (sale.lines.length > 1) sale.lines.splice(index, 1) }
async function loadSalesPolicy() { try { Object.assign(salesPolicy, await getSalesPolicy()) } catch { /* The API still enforces the saved setting. */ } }
async function saveSalesSettings() {
  salesPolicySaving.value = true
  try { Object.assign(salesPolicy, await saveSalesPolicy(salesPolicy.receipt_required)); setMessage('销售设置已保存。') }
  catch (reason) { setMessage(message(reason), true) }
  finally { salesPolicySaving.value = false }
}
async function reverseSaleRecord(row: BrowserPrintSale) {
  const reason = window.prompt('请填写撤销原因（至少 4 个字）。如需修改销售内容，撤销后请重新登记；原小票号可用于更正单。')?.trim()
  if (!reason) return
  if (!window.confirm('将撤销此销售并作废未兑换礼品卡。已进入兑换或履约的礼品不能撤销。若纸卡已打印，请立即收回并销毁。继续吗？')) return
  busy.value = true
  try { await reverseSale(row.sale_id, reason); setMessage('销售已撤销，未兑换的礼品卡已作废。现在可以重新登记更正后的销售。'); await loadSalesHistory() }
  catch (cause) { setMessage(message(cause), true); await loadSalesHistory() }
  finally { busy.value = false }
}
function printBatchExpired(createdAt: string) {
  return Date.now() - new Date(createdAt).getTime() > 10 * 60 * 1000
}
function printStatusLabel(status?: string, createdAt?: string) {
  if (status === 'ready' && createdAt && printBatchExpired(createdAt)) return '等待作废（打印批次超时）'
  return ({ ready: '等待打印确认', printed: '已打印并激活', failed: '打印失败，可按原号重打', unknown: '任务已关闭，可按原号重打' } as Record<string, string>)[status || ''] || '尚未关联预制卡'
}
async function loadSalesHistory() {
  salesLoading.value = true; salesError.value = ''
  try { salesHistory.value = (await getSales()).data }
  catch (reason) { salesError.value = message(reason) }
  finally { salesLoading.value = false }
}
async function loadPrinters() {
  printerLoading.value = true; printerError.value = ''
  try {
    printers.value = await getLocalPrinters()
    const preferredPrinter = printers.value.find(item => item.isVirtual)
      ?? printers.value.find(item => item.isDefault)
      ?? printers.value.find(item => item.isLocal)
    if (!printOptions.printer && preferredPrinter) printOptions.printer = preferredPrinter.name
  } catch (reason) {
    printerError.value = reason instanceof TypeError
      ? '浏览器未能访问本机打印服务。请从 http://localhost:8082 打开工作台，并允许浏览器访问本地网络。'
      : reason instanceof Error ? reason.message : '未连接本机打印桥接。请检查本机打印服务是否运行。'
  } finally { printerLoading.value = false }
}
async function startBrowserPrint(row: BrowserPrintSale) {
  const suffix = row.card_suffix || cardSuffixInputs[row.sale_id] || ''
  if (!/^\d{8}$/.test(suffix)) { setMessage('请扫描或输入预制卡上的后八位数字编号。', true); return }
  busy.value = true; setMessage('')
  try {
    const job = await submitLocalPrint({ sale_id: row.sale_id, card_suffix: suffix, printer: printOptions.printer, paper: printOptions.paper, template: printOptions.template, layout: printOptions.layout })
    await loadSalesHistory()
    setMessage(`前八位标签已提交到 ${job.printer_name || printOptions.printer || '桥接默认打印机'}。请核对卡面后八位 ${suffix}，贴好标签后确认。`)
  } catch (reason) {
    await loadSalesHistory()
    setMessage(reason instanceof Error ? reason.message : '打印桥接未连接，请安装并启动 PrintBridge。', true)
  } finally { busy.value = false }
}
async function confirmReadyBatch(batchNo: string) {
  if (!window.confirm('请确认前八位标签已贴在对应预制卡上，与原后八位组成十六位编号，刮刮层保持完整。首次出卡确认后激活；补打不会改变原卡号。现在确认？')) return
  await completePrintConfirmation(batchNo)
}
async function completePrintConfirmation(batchNo: string) {
  busy.value = true; setMessage('')
  try {
    await confirmBrowserPrint(batchNo)
    setMessage('已确认贴卡，礼品卡可以使用。补打沿用原卡号。')
    await loadSalesHistory()
  } catch (reason) { setMessage(message(reason), true); await loadSalesHistory() }
  finally { busy.value = false }
}
async function voidReadyBatch(batchNo: string) {
  if (!window.confirm('将关闭本次打印任务，原前八位保留，之后可按原号码重打。首次出卡在确认前不可兑换；已激活卡的补打不改变激活状态。继续？')) return
  busy.value = true; setMessage('')
  try {
    await failBrowserPrint(batchNo, 'unknown', 'operator_cancelled')
    setMessage('打印任务已关闭，可以使用原前八位重新打印。')
    await loadSalesHistory()
  } catch (reason) { setMessage(message(reason), true); await loadSalesHistory() }
  finally { busy.value = false }
}
async function submitReceipt() {
  if (receipt.receipt_reference.trim().length < 4) {
    setMessage('入库备注至少填写 4 个字符，例如“采购单入库”。', true)
    return
  }
  busy.value = true; setMessage('')
  try { await receiveStock({ ...receipt }); setMessage('库存入库成功。'); receipt.receipt_reference = ''; await refreshInventory() } catch (reason) { setMessage(message(reason), true) } finally { busy.value = false }
}
async function submitProduct() {
  busy.value = true; setMessage('')
  try {
    await createProduct({ sku: product.sku, name: product.name, price_cents: Math.round(Number(product.price_yuan) * 100), validity_days: product.validity_days || null, supports_pickup: product.supports_pickup, supports_shipping: product.supports_shipping })
    product.sku = ''; product.name = ''; product.price_yuan = ''
    products.value = await getProducts(); setMessage('商品已创建。')
  } catch (reason) { setMessage(message(reason), true) } finally { busy.value = false }
}
function message(reason: unknown) {
  if (reason instanceof ApiError && reason.status === 401) { clearLocalSession(); return '登录已过期，请重新登录。' }
  return reason instanceof Error ? reason.message : '操作失败，请重试。'
}


onMounted(async () => {
  if (!staff.value) return
  try {
    staff.value = await getMe()
    sessionStorage.setItem('gift-pickup-staff', JSON.stringify(staff.value))
    selectLanding()
    sale.store_id = staff.value.store_id ?? 0
    receipt.store_id = staff.value.store_id ?? 0
    await loadStores()
    await loadProductsKeepTab()
    await loadSalesPolicy()
  } catch (reason) { setMessage(message(reason), true) }
})
</script>
