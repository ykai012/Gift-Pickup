# Backend

> **Current-flow notice:** New sales use factory-preprinted cards, not the legacy plaintext voucher printing described in older sections below. See [预制礼品卡操作说明](../docs/预制礼品卡操作说明.md): factory suffix + scratch secret, store-generated prefix-only labels, activation after attachment, and reprints with the original prefix. Failed first prints stay inactive; failed reprints do not deactivate an already-active card. Legacy-code generation/void-and-reissue rules are not the new-card workflow. Later integration sections describe supplied adapters; older scaffold paragraphs are historical. See [current acceptance boundaries](../docs/当前状态与验收边界.md) before deploying.

This is a Laravel 12 application scaffold for manual sales, voucher issuance, recipient redemption, staff authentication, products, and inventory. The H5 and WeChat mini program clients are in `../recipient-app/`; the merchant web console is in `../admin-console/`.

## Security behavior

- Creates 16-character codes from a 32-character alphabet, giving 80 bits of randomness while avoiding commonly confused characters.
- Stores only an HMAC-SHA-256 digest. The HMAC key comes from environment configuration and must not be committed.
- Normalizes spaces, hyphens, and letter case for human input.
- Compares digests using `hash_equals`.
- Does not provide a method to recover a previously issued plaintext code.
- Records manual paid sales from active catalog prices and snapshots product terms into sale items.
- Stores actual collected amount and discount separately; the sale API must authorize discounting before calling the service with a reduced amount.
- Prepares a one-time print batch and activates vouchers only after the print client confirms success.
- Voids codes when printing fails or the result is unknown; a replacement attempt must generate new codes.
- Creates a redemption request under a voucher row lock, reserves store stock, supports pre-preparation cancellation, pickup verification, shipment weight quotes, surcharge confirmation, and fulfillment stock consumption.
- Encrypts recipient name, phone, and shipping address using Laravel encrypted casts.
- Records stock receipts, reservations, releases, and fulfillment in an idempotent inventory ledger.
- Provides public voucher verification, pickup-store lookup, redemption submission, order lookup, and pre-preparation cancellation routes with per-IP throttling and per-card/IP attempt limits.
- Order access tokens expire after the configurable `ORDER_ACCESS_TOKEN_TTL_DAYS` (default 90 days); clients that opt in to local persistence store only the order number and token.
- Local print-device credentials are provisioned and rotated through admin-only `/api/staff/v1/printer-devices` endpoints. The raw 256-bit secret is returned once with `Cache-Control: no-store`; the database stores only its SHA-256 digest. Set `LOCAL_PRINTING_ENABLED=true` only after deploying/reviewing a trusted local client and HTTPS. Printer routes under `/api/printer/v1` require `X-Printer-Device` plus its bearer secret, enforce an active store/device and store-scoped paid sale, and only return voucher plaintext once. They never offer a replay/download endpoint. A batch must be confirmed within 10 minutes; failed/unknown results void its codes. Admin/operations resolution requires inspecting the physical cards and records an audit event.
- Printer protocol: `POST /api/printer/v1/jobs` with `{sale_id,idempotency_key}`; after physical printing `POST /jobs/{batchNo}/confirm`, otherwise `POST /jobs/{batchNo}/fail` with a closed failure reason. `GET /jobs/by-request/{idempotencyKey}` returns status/count only. Never automatically retry a job after receiving plaintext; if the response is lost, inspect/destroy any physical cards and have an admin resolve the unknown batch before issuing fresh codes. The local print client itself and its OS/USB hardening still need implementation/review.
- Shipping remains closed by default. To enable it, configure `MAINLAND_SHIPPING_ENABLED=true`, a carrier-verified complete supported region map in `SHIPPING_REGIONS_JSON` (JSON object of province → city → array of supported districts), and any `SHIPPING_BLOCKED_REGIONS` terms. Example for non-production tests only: `{"浙江省":{"杭州市":["西湖区"]}}`. The recipient app fetches this exact directory and uses province/city/district selectors; the server validates it again at submission. This is not an address geocoder or carrier coverage guarantee; verify the complete list and address coverage before enabling real orders.
- Provides Sanctum staff login/logout and a configurable permission matrix enforced by middleware/controller checks. Role defaults and per-employee allow/deny/inherit overrides control every protected staff action; administrator access remains fixed. Store scope is checked separately and never expands with a grant. Permission changes require a reason, are audited and revoke affected tokens.
- Provides a staff fulfillment queue and scoped prepare, weight quote, pickup verification, shipment, and completion actions. Order contact details are masked in the queue; opening active-order details creates an audit event. Pickup bearer codes are generated only when explicitly requested with the recipient order token, never returned to staff.
- Uses a one-time environment-configured bootstrap seeder for the first administrator; the credentials should be removed from the environment after use.
- Provides audited store and admin-managed staff maintenance. Store-scoped roles must be assigned to active stores; password resets, role/scope changes, employee disable, and store disable revoke affected API tokens. The last active admin cannot be disabled or demoted.
- `GET /api/staff/v1/reports/summary?from=YYYY-MM-DD&to=YYYY-MM-DD` provides up to 32 inclusive days of store-scoped sales, redemption status and voucher status totals to admin/operations/store-manager roles. It returns aggregates only, with no order identifiers or recipient/payment secrets.
- `GET /api/staff/v1/permissions`, `PUT /permissions/roles/{role}`, and `PUT /staff/{staffId}/permissions` expose the administrator-only permission matrix. Role updates use an optimistic version and affect all staff in that role; individual overrides take precedence over role permissions. The administrator role and administrator-only capabilities cannot be delegated. Store assignment and query scoping remain an independent boundary.
- `POST /api/staff/v1/exports/{summary|sales|orders|inventory|vouchers|payments|refunds}` downloads a reason-required CSV. Each dataset has an individual permission and store/date scoping; dates are inclusive and limited to 32 days, and each file is capped at 10,000 data rows and 16 MiB. CSV cells are formula-escaped. No voucher digest/secret, recipient name/phone/address, payment credentials, or provider callback payload is exported. Generation is recorded in `data_exports` and the audit log; exports are generated in memory and not retained on the server. `GET /api/staff/v1/exports` shows up to 50 recent records filtered by current export permissions (administrator sees all; other employees see their own).

### Permission and export usage

Run `php artisan migrate` when upgrading to install `2026_12_15_000000_create_permission_matrix`, then deploy the rebuilt admin console. Administrators use **权限矩阵** for the three editable role defaults and employee overrides. Administrator privileges are fixed. Admin-only staff, permission, integration and printer management cannot be delegated; store roles cannot be granted headquarters-wide store/product management or unknown print resolution. Orders always require `orders.view`; `orders.contact` independently controls complete contact fields. Allowing a single action does not automatically grant related view permissions. Changing an employee's role/store clears their overrides and invalidates their permission version. Updates with stale versions return 409 without changing permissions. Individual overrides win over role defaults, including when a role default is later removed. Manager/operations roles have report/export permissions by default; clerks require an explicit grant for exports.

Example export body: `{"from":"2026-12-01","to":"2026-12-15","store_id":1,"reason":"Month-end reconciliation"}`. Omit `store_id` for all stores only on headquarters roles; store roles always remain scoped and explicit cross-store exports return 403. Sales/voucher exports use the sale payment date; order/payment/refund exports use their creation date. Inventory exports are current snapshots and do not represent historical inventory for the submitted dates. Monetary columns are integer CNY cents. Rate limiting is shared across all export datasets at six attempts per minute per employee. The history entry confirms generation, not that the browser saved a file; history has no replay/download endpoint. The frontend uses an authenticated POST and revokes the download object URL after handing it to the browser.
- Order status changes write deduplicated notification intents to `notification_outbox`; rows contain only the internal order ID, event/template key and delivery metadata, not recipient details or message text. The dispatch worker, provider transports and adapter extension point are implemented. `NOTIFICATIONS_ENABLED` defaults to false, and no provider is registered by default, so delivery starts only after the system owner registers a selected provider, configures it, and enables the integration. The console command below supports inspection and audited manual requeueing.

The caller must show plaintext only to the one-time local print flow, then discard it. Do not log it, put it in a replayable queue, return it from a normal staff API, or persist it in a print-job table. `SaleVoucherIssuanceService::preparePrint()` returns plaintext codes only through the restricted printer-device API described above. The local client still requires implementation and security review.

## Local setup

1. Copy `.env.example` to `.env`, set the database connection, run `composer install`, then generate an application key with `php artisan key:generate`.
2. Generate separate random values of at least 32 bytes for `VOUCHER_HMAC_KEY_V1` and `ORDER_ACCESS_HMAC_KEY`.
3. Create the configured MySQL database and run `php artisan migrate`.
4. Optionally set the one-time administrator variables and run `php artisan db:seed --class=StaffBootstrapSeeder`; remove the variables afterward.
5. Run `php artisan route:list` to inspect the API surface.
6. Run `php vendor/phpunit/phpunit/phpunit` to execute the SQLite-backed redemption safety tests (or `composer test` where Composer's `@php` command resolves correctly).

## Deployment prerequisites

1. Use a supported production operating system and MySQL 8.x before real customer data or payments are enabled. The current CentOS 7.9 / MySQL 5.7 host is for development or trial use only.
2. Upgrade Composer 2.0.14 to a currently supported Composer 2.x release.
3. Generate an application key and a separate random voucher HMAC key; store secrets outside the repository and database backups.
4. Confirm PHP extensions, HTTPS, and the scheduler strategy. A Cron job is not assumed to be available.
5. Set a unique `INITIAL_ADMIN_USERNAME` and a long `INITIAL_ADMIN_PASSWORD` only for the one-time `db:seed --class=StaffBootstrapSeeder` bootstrap; remove these variables immediately after creating the initial admin.

Shipping fulfillment location is selected on the server after voucher verification; never accept it directly from the recipient. Pickup uses the recipient-selected store. Both paths reserve inventory transactionally. Mainland shipping remains disabled until supported and blocked regions are configured.

Payment/refund records, a fail-closed prepay service, and an idempotent signed callback contract are implemented. No runtime payment adapter is registered, so provider calls remain disabled. `PAYMENTS_ENABLED` defaults to false; keep it false. The generic HMAC callback format is hard restricted to Laravel's `testing` environment and must not be treated as a WeChat Pay or Alipay adapter. Paid surcharge orders stay blocked from shipping until a real provider integration has been implemented, reviewed, and tested. Notification delivery, carrier region data, and the local printer client also remain outstanding. Never enable real payments or customer data on the development host.

## Payment contract scaffold

- Recipient prepay route: `POST /api/public/v1/redemptions/{orderNo}/payment/prepay`, authenticated with the order bearer token. It returns 503 and creates no payment record while no gateway adapter is installed.
- `PaymentService` checks the pending surcharge, provider configuration, and registered adapter before creating a payment with an order scoped idempotency key. It calls providers outside the database transaction and can return only short lived client parameters; those parameters are encrypted at rest and never included in model serialization. If a provider response is lost, the pending payment must be reconciled before retrying; the current adapters do not implement reconciliation.
- Callback route: `POST /api/webhooks/payments`. The test-only contract expects `X-Payment-Timestamp` and `X-Payment-Signature = hex(HMAC-SHA256(timestamp + newline + raw_body, PAYMENT_CALLBACK_HMAC_SECRET))`, with a short replay window. Production adapters must use provider-native verification.
- Callback bodies over 64 KiB are rejected before JSON decoding. Invalid signatures are rejected before callback fields are parsed; callback responses do not echo provider payloads or exception text.
- Payment/refund callback event IDs and provider transaction IDs are unique; amount, payment number, order and provider must match before order state changes. Exact duplicate callbacks are acknowledged without repeating effects; changed payloads under a reused event ID are rejected.
- Cancellation refunds require a matching successful surcharge payment, create one pending refund record, and keep the order in `cancellation_pending_refund` until a verified refund success event arrives. Gateway refund initiation is not implemented.
- Before selecting a provider, do not configure the payment switch or callback secret. The selected provider's official SDK, certificate/key rotation rules, raw-body signature verification, prepay API, refund API and reconciliation requirements must replace/adapt this contract.

## Notification outbox operations

Run from `backend/`, using the intended environment and a restricted operator account:

```sh
php artisan notifications:outbox preview --limit=50
php artisan notifications:outbox dispatch --dry-run --limit=50
php artisan notifications:outbox dispatch --limit=20
php artisan notifications:outbox retry OUTBOX_ID
php artisan notifications:outbox resolve-unknown OUTBOX_ID --outcome=retry
```

Replace `OUTBOX_ID` with an actual positive integer from preview. Preview returns status counts and up to 200 due pending/failed intents below the attempt cap; it excludes order IDs, contact details, credentials and provider error text. Preview and dispatch `--dry-run` leave rows and audit records unchanged. The output is not a delivery receipt or an assessment of whether a historical notification is still appropriate to send.

`retry` is a manual database mutation for pending/failed rows only: it sets availability to now, clears the failure code, preserves the attempt count, and records `notification.intent.requeued` in the same transaction. Audit entries identify the console source and outbox row; they do not identify an employee login. Restrict shell access and retain operator access logs. Requeueing does not send a message. Sent/processing rows and rows at the cap cannot be requeued. `retry --dry-run` is rejected without changing data; use preview for inspection.

An `unknown` row is not eligible for ordinary retry. First inspect the provider console. Resolve with `--outcome=skip` if delivery is confirmed or the message should be abandoned; use `--outcome=retry` only after the provider confirms non-delivery. Resolution preserves attempts and writes an audit event.

`NOTIFICATION_MAX_ATTEMPTS` defaults to 5 and is clamped to 1–20. The dispatch service claims work under a database lock, increments attempts, rechecks current order status and a configurable 24-hour intent age, and applies exponential backoff after a definitive provider rejection. Timeouts, malformed responses and worker lease expiry enter `unknown` and are never automatically retried because the provider may have accepted the message. Unknown sends require checking the provider before an operator decides what to do. `NOTIFICATION_DRIVER` defaults to empty. Delivery stays blocked when notifications are disabled or the configured integration adapter is unavailable.

The scheduler runs `notifications:outbox dispatch --limit=20` every minute with overlap protection. The host must invoke `php artisan schedule:run` every minute; this has not been confirmed on the trial server. A public recipient endpoint accepts per-order WeChat `wx.login` code plus template consent decisions and exchanges the code server-side for an encrypted OpenID; session keys are discarded. SMS consent stores the order phone encrypted and creates SMS outbox rows only while consent is active. Recipients can revoke SMS consent from the order page. No notification sends for marketing purposes.

Implemented transports: WeChat mini program subscription messages, Tencent Cloud SMS TC3-HMAC-SHA256, and Alibaba Cloud SMS RPC-HMAC-SHA1. These transports implement the provider calls; the application does not select/register them automatically. They use fixed provider HTTPS hosts, bounded timeouts, no redirects, explicit template field mappings and recipient current-state checks. Configure approved template IDs and JSON mappings in the integration page. Adapt actual provider template field keys to the approved templates. SMS APIs do not share an idempotency contract; unknown results intentionally stop for manual reconciliation.

### Owner-managed adapter registration

The integration contracts and registry are the extension point. To activate the supplied transports, bind the selected implementations in `App\Providers\AppServiceProvider::register()` after the owner has selected providers and completed sandbox/security review. This example registers the supplied implementations; omit providers the owner does not use:

```php
use App\Integrations\Logistics\Kuaidi100Provider;
use App\Integrations\Notifications\SmsChannel;
use App\Integrations\Notifications\WechatSubscriptionChannel;
use App\Integrations\Payments\AlipayProvider;
use App\Integrations\Payments\WechatPayProvider;
use App\Services\IntegrationAdapterRegistry;

$this->app->singleton(IntegrationAdapterRegistry::class, fn () => new IntegrationAdapterRegistry(
    payments: [
        'wechat_pay' => new WechatPayProvider(),
        'alipay' => new AlipayProvider(),
    ],
    notifications: [
        'wechat_subscription' => new WechatSubscriptionChannel(),
        'tencent_cloud' => new SmsChannel('tencent_cloud'),
        'aliyun_sms' => new SmsChannel('aliyun_sms'),
    ],
    logistics: ['kuaidi100' => new Kuaidi100Provider()],
));
```

For a different provider, implement the matching contract and add it under that provider key. Never derive PHP class names from admin input. Registration makes the selected adapter available to the guarded services; the separate admin integration `enabled` flag and the global feature switch still control outbound use. Custom HTTPS fields only store settings; arbitrary URLs are never called automatically. The project leaves production registration and provider credentials to the system owner by design.

Do not enable delivery until provider sandbox acceptance, legal template approval, operational monitoring and unknown-result handling are complete. Review historical intents instead of automatically sending them. Do not place raw provider exceptions, message bodies or customer contact details into outbox metadata.

## Service-provider configuration center

Admins can manage integration configuration at `/api/staff/v1/integrations` and in the admin console's **服务商配置** tab. The initial groups are WeChat Pay, Alipay, WeChat mini program subscription messages, SMS (Tencent Cloud/Alibaba Cloud/custom HTTPS), and logistics tracking (Kuaidi100/custom HTTPS). Credential values are encrypted with Laravel's `APP_KEY` in `integration_configs.settings`; reads expose only configured state and a short mask, and never return raw credentials. Blank secret inputs retain a secret for the same provider; explicitly selected secrets are cleared transactionally. Changing a provider clears that group's previous secrets. Configuration changes are audited without plaintext. Keep `APP_KEY` in protected backups: losing it makes these credentials and encrypted recipient data unreadable.

Provider endpoints must be public HTTPS URLs; HTTP, localhost, private/reserved IP literals and embedded URL credentials are rejected. This protects stored configuration only; a future HTTP adapter must also defend against DNS rebinding and private-address resolution. `custom_https` is configuration only and never makes arbitrary URL requests.

`IntegrationAdapterRegistry` provides provider contracts and an owner-managed registration point. The application ships WeChat Native/Alipay RSA2, WeChat subscription/Tencent SMS/Alibaba SMS, and Kuaidi100 implementations, but none is registered by default. Filling credentials therefore does not start network traffic; bind only the providers selected by the system owner, after sandbox/security review, then enable their integration separately. The generic payment HMAC callback remains testing-only and does not consume provider settings.

## Logistics tracking

`GET /api/public/v1/redemptions/{orderNo}/tracking` requires the order bearer token and only applies to shipped/completed mail orders. The Kuaidi100 adapter uses the provider's fixed HTTPS endpoint, MD5 signature (`param + key + customer`, uppercase), JSON tracking format and never requests courier phone information. Carrier code and tracking number are checked before dispatch. Results are capped, recipient name/phone/address fragments are redacted, then cached encrypted for 30 minutes to honor the provider's per-order query frequency guidance. For SF/ZTO phone verification only the recipient phone's last four digits are sent; verify this works with the selected carrier/account before production use. The adapter is not runtime-registered and no live query occurs.
