# 礼品自提系统 · Gift Pickup

面向线下门店的礼品销售、预制卡管理、收礼人兑换和自提履约系统，包含商家工作台、H5 / 微信小程序收礼端和本机打印桥接。

> **当前为合成数据内部试运行版，不是正式营业上线版本。** 本仓库不包含数据库、管理员账号密码、生产配置或真实卡密；克隆后需要安装依赖并配置环境。发布到 GitHub 不等于完成生产部署。

## 目录

```text
gift-pickup/
├── backend/              # PHP / Laravel 12 API、数据库迁移、测试
├── admin-console/        # Vue 3 + TypeScript 商家工作台
├── recipient-app/        # uni-app + Vue 3，H5 / 微信小程序
├── local-print-bridge/   # Node.js 本机打印桥接、30 × 15 mm 标签
├── deploy/windows/      # Windows 合成数据试运行参考
└── docs/                 # 业务操作、验收状态、迁移及 GitHub 发布说明
```

依赖锁文件保留，`vendor`、`node_modules`、`dist`、日志、备份及真实 `.env` 不随源码分发。零售系统原型及 `retail-core` 不属于本项目。

## 当前卡片流程

- 工厂预印后八位及条码，刮层下为八位数字卡密；工厂 CSV 仅一次性下载，不可恢复明文。
- 门店选择批次，通过连续扫码或后八位清单预览、确认入库；清单不得包含卡密。
- 销售时关联预制卡，随机生成并保存前八位，只打印 **30 × 15 mm** 前八位标签。
- 核对贴卡并确认激活后，收礼人才可用十六位完整卡号和八位卡密兑换；所有号码保留前导零。
- 补打沿用原前八位；撤销销售作废关联卡；不采集或绑定送卡人联系方式。旧版卡保留兼容。

完整规则以[预制礼品卡操作说明](docs/预制礼品卡操作说明.md)为准，旧需求和旧打印接口说明不能替代本流程。

## 开发环境与安装

- PHP 8.2+、Composer 2.x；按 Composer 检查安装所需扩展，运行连接 MySQL 8.x，测试另需 `pdo_sqlite`。
- Node.js：建议使用仍受支持的 LTS 版本（22.12+）；提交了各组件的 `package-lock.json`。
- 实体打印另需 PrintBridge Desktop、系统打印机驱动和实际纸张验收；不得将本机桥接开放到局域网或公网。

以下命令分别在对应组件目录执行。复制环境文件可使用文件管理器，PowerShell 可执行 `Copy-Item .env.example .env`。

### 后端

1. 在 `backend/` 复制 `.env.example` 为 `.env`，配置独立开发数据库、`APP_URL` 和前端 `CORS_ALLOWED_ORIGINS`（多个来源用逗号分隔）。
2. 执行：

   ```sh
   composer install
   php artisan key:generate
   ```

3. 分别生成独立随机密钥，填写 `VOUCHER_HMAC_KEY_V1`、`ORDER_ACCESS_HMAC_KEY`；每项至少 32 个随机字节。可每项单独运行 `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`。不要将密钥放入前端、Git 或公开终端记录。
4. 确认连接的是新建开发库后执行 `php artisan migrate`。需要初始管理员时，临时设置 `INITIAL_ADMIN_*`，执行 `php artisan db:seed --class=StaffBootstrapSeeder`，随即删除这组临时配置。没有内置可共享的默认登录密码。
5. 本机开发可执行 `php artisan serve --host=127.0.0.1 --port=8081`；正式环境按[迁移与发布手册](docs/礼品自提系统上线迁移与发布手册.md)部署，站点根目录只指向 `backend/public`。

支付、通知、邮寄默认关闭；不要仅因填入配置就视为完成服务商接入。打印配置详见[桥接说明](local-print-bridge/README.md)。

### 商家工作台与收礼端

分别复制各自 `.env.example` 为 `.env`，将 `VITE_API_BASE_URL` 改为实际 API 根地址（不要附加 `/api/public/v1`）；该变量会公开打包到浏览器，不能包含密钥。构建会拒绝缺失或占位 API 地址。

| 组件 | 安装 | 开发 | 构建 |
| --- | --- | --- | --- |
| `admin-console` | `npm ci` | `npm run dev` | `npm run build` |
| `recipient-app` | `npm ci` | `npm run dev:h5` | `npm run build:h5` / `npm run build:mp-weixin` |

后台开发默认端口为 Vite 默认端口；将实际浏览器来源加入后端 CORS。小程序需另配 `src/manifest.json` 中的微信 AppID，以及平台 HTTPS 合法域名。GitHub Pages 无法运行 PHP API、MySQL 或本机打印桥接。

历史本机试运行构建可在工作台复制 `.env.trial.example` 为 `.env.trial` 后使用 `npm run build:trial`。其中地址仅为原合成数据环境示例，不保证在其他电脑可用；打印桥接只对原试运行地址提供 HTTP 例外，其他环境须按要求使用 HTTPS。

## 测试与验收边界

```sh
# backend/；需启用 pdo_sqlite
php vendor/phpunit/phpunit/phpunit

# local-print-bridge/
node --test test/label.test.mjs
```

整理前最近一次后端回归为 **156 项测试 / 807 项断言通过**，不是生产验收证明。批量入库尚缺专用自动化测试及 1000 张端到端验收；实体标签打印、断网重试、切换门店/批次、离页场景、生产 HTTPS、异机备份恢复和外部渠道仍需逐项验收。详见[当前状态](docs/当前状态与验收边界.md)及[未完成事项](docs/未完成事项执行清单.md)。

## 文档与 GitHub 发布

- [文档导航与版本优先级](docs/README.md)
- [GitHub 上传指南](docs/GitHub发布指南.md)
- [源码整理说明](docs/源码整理说明.md)

首次公开前请人工复核暂存文件及 GitHub 仓库可见性。暂未指定开源许可证；代码公开可见不代表已授予开源使用授权，需由项目所有者决定后再添加许可证。
