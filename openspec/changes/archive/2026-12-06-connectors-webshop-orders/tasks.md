# Tasks: connectors-webshop-orders

Kind: config. Size S to M. Half for shillinq `sales-webshop-orders` (row shillinq `sal-webshop-sync`).

## Implementation tasks

### Task 1: Source templates
- **spec_ref**: `openspec/changes/connectors-webshop-orders/specs/webshop-order-connectors/spec.md#requirement-a-shop-platform-is-a-source-template-req-wso-001`
- **files**: `lib/Settings/register.d/woocommerce-shop-source.json`, `shopify-shop-source.json`, `lightspeed-shop-source.json`, `lib/Service/CatalogRegistryService.php` (category overrides)
- **acceptance_criteria**:
  - GIVEN an upgrade WHEN the catalogue is materialised THEN the three templates are listed under `Commerce`, dormant
- [x] Implement
  - One ADR-037 fragment per platform (`woocommerce-shop-source.json`, `shopify-shop-source.json`, `lightspeed-shop-source.json`), each source dormant with no location and its secret behind a `credentialRef`; the three slugs map to `Commerce` in `SLUG_CATEGORY_OVERRIDES`. The channel id and administration id live on each mapping, not on the source: a mapping's Twig context is the order alone, so a value on the source could not reach the `WebshopOrder`. The run guard (`sourceConfig.requiredMappingValues`) refuses a run until both are filled.
- [x] Test (PHPUnit on `CatalogRegistryService::collect()`)
  - `WebshopOrderSetsTest::testEveryShopTemplateIsDormantBrokeredAndListedUnderCommerce`; `CatalogRegistrySeedGoldenTest` re-pinned after checking the only change to the catalogue is the three new entries.

### Task 2: Mappings onto WebshopOrder
- **spec_ref**: `openspec/changes/connectors-webshop-orders/specs/webshop-order-connectors/spec.md#requirement-an-order-becomes-a-webshoporder-as-shillinq-defines-it-req-wso-002`
- **files**: `lib/Settings/integriq_seed_data.json` (three mappings), recorded order fixtures under `tests/fixtures/webshop/`
- **acceptance_criteria**:
  - GIVEN a recorded WooCommerce order with prices including VAT WHEN it is mapped THEN every `WebshopOrder` field of shillinq's contract is filled and `pricesIncludeVat` is true
- [x] Implement
  - WooCommerce, Shopify and Lightspeed eCom mappings are in their fragments (not in `integriq_seed_data.json`, which no code loads; the course marketplace sets set the same precedent). Lightspeed's order list names the lines only as a link to `orders/<id>/products.json`; its synchronization fetches that resource per order through the engine's `extraDataConfigs` (static endpoint on the origin id, merged in as `orderProducts`, the list query unset) before the mapping runs. Lightspeed gives prices with and without VAT; the mapping writes them including VAT and passes on the order's VAT and KvK numbers.
- [x] Test (PHPUnit per platform against its recorded order)
  - `WebshopOrderSetsTest` runs the real MappingService over `tests/fixtures/webshop/` and validates each object against `webshop-order.schema.json`, shillinq's D2 contract written out (shillinq has not built the schema yet). Order 100231 is checked field for field, prices including VAT; a Shopify business order covers prices excluding VAT. Lightspeed: a consumer order field for field and a business order with two lines, a discount and its company numbers, each with its products response merged in as the engine does; the products endpoint is checked to be the resource each order links to. The Lightspeed fixtures follow the documented API shape; no live shop was recorded.

### Task 3: Incremental synchronizations
- **spec_ref**: `openspec/changes/connectors-webshop-orders/specs/webshop-order-connectors/spec.md#requirement-a-later-refund-updates-the-same-order-req-wso-003`
- **files**: `lib/Settings/integriq_seed_data.json` (three disabled synchronizations)
- **acceptance_criteria**:
  - GIVEN order 100231 written as paid WHEN the shop refunds it and the synchronization runs THEN the same `WebshopOrder` shows `payment.status` refunded and no second object exists
- [x] Implement
  - WooCommerce, Shopify and Lightspeed eCom: `syncMode: incremental`, the changed-since parameter rendered from `{{ cursor }}`, `cursorField` on the order's modified time, `idPosition` the shop's order id, no disappearance policy, target `shillinq/WebshopOrder`, off by default. Lightspeed pages at 250 and fetches each order's lines (see Task 2).
- [x] Test (PHPUnit with two recorded fetches; one run against a WooCommerce test shop on a dev instance with shillinq installed)
  - PHPUnit half: `testARefundFetchOfTheSameOrderKeepsItsIdentityAndIsRefunded` (WooCommerce order 100231) and `testALightspeedRefundFetchOfTheSameOrderKeepsItsIdentityAndIsRefunded` (Lightspeed order 9001) map two fetches of the same order (same origin id, paid then refunded, cursor moved). Left open: the live run needs a WooCommerce test shop and shillinq with the schema.
  - Live, integriq and shillinq half (6 Dec 2026, integriq-3): Nextcloud 34.0.6 + PostgreSQL 16 (php -S), OpenRegister main 76afccd6, integriq development 10ab3ca2, shillinq development 2296dda. The shipped `woocommerce-shop` source pointed at a local stand-in that answers `GET /wp-json/wc/v3/orders` with the recorded fetches `tests/fixtures/webshop/woocommerce/orders-paid.json` then `orders-refunded.json` (Basic auth required, `modified_after` honoured, page 2 empty); mapping filled with a shillinq WebshopChannel and the default administration; run through `POST /apps/integriq/api/synchronizations/{id}/run`. Run 1: found 1, created 1, WebshopOrder 100231 `payment.status` paid. Run 2 (refund fetch): the request carried `modified_after=2026-09-14T09:15:40` (the cursor from run 1), found 1, created 0, updated 1; the same WebshopOrder (same id) now `refunded`, totals 20.51 / 2.34 / 22.85, and shillinq holds one WebshopOrder. Not ticked: the stand-in replays WooCommerce's recorded answers; a run against a real WooCommerce test shop is still owed.
  - Found on the way: `occ integriq:synchronization:run` on this synchronization fetches, then fails with "User 'Anonymous' does not have permission to 'update' objects in schema 'Synchronization'" (the cursor write runs without a user); the API run as admin succeeds. Fixed by integriq#4375 (the command runs inside SystemWrite, as a scheduled job without a user does); the same occ call then answers `passed: true`.

  - Live against a real WooCommerce test shop (6 Dec 2026, live lane live-5): Nextcloud 34.0.6 on PostgreSQL 16.15 (php -S), OpenRegister main, integriq development c9eab469 plus this PR, shillinq development b7d1687; WordPress 6 with WooCommerce 11.3.1 in docker (prices including tax, NL 9% and 21% rates), a read-only REST API key, the secret held by the credential broker as `woocommerce-shop-consumer-secret` (allowedApps `openconnector`, the broker id integriq still asserts). Order 11: 2 x Earl Grey los 250 g at 8.95 and 4.09 + 21% shipping, total 22.85, VAT 2.34, paid. The first run found nothing: WooCommerce refuses `modified_after=` (empty, the engine's no-cursor value, REQ-016) with 400 `rest_invalid_param` "Invalid date.", which the stand-in had accepted. Fixed in this PR: the template renders `{{ cursor|default('1970-01-01T00:00:00') }}` (synchronization version 1.0.1, which the repair step imported onto the existing install; `testTheFirstWooCommerceRunAsksForEveryOrderWithAValidDate`). Then run 1: found 1, created 1; WebshopOrder for shop order 11 with `pricesIncludeVat` true, lines EG-250 x2 at 8.95 VAT 9%, shipping 4.95, totals 20.51 / 2.34 / 22.85, `payment.status` paid, cursor 2026-12-06T10:31:39. A full refund in WooCommerce (status refunded), run 2 sent `modified_after=2026-12-06T10:31:39`: found 1, created 0, updated 1, the same WebshopOrder (same id) now `refunded`; run 3 found 0. shillinq holds one WebshopOrder.
  - Found on the way, not fixed here: the 400 on run 1 ended as `message: Success` with `found: 0`, so a refused fetch reads as "no new orders" (queued as a NOTE for the synchronization engine).

### Task 4: Docs and strings
- **spec_ref**: `openspec/changes/connectors-webshop-orders/specs/webshop-order-connectors/spec.md#requirement-a-shop-platform-is-a-source-template-req-wso-001`
- **files**: `docs/features/`, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN the docs WHEN a shop owner connects a shop THEN the steps name where to find the channel id in shillinq
- [x] Implement
  - `docs/features/webshop-orders.md`: connecting a shop names the shillinq settings gear, Web shop channels, for the channel and administration ids. No new UI strings: catalogue category labels are not translated anywhere in the app.
- [x] Test (docs build)
  - `npm run build` in `docs/` succeeds (Docusaurus, AI-baseline postbuild 10/10); `features/webshop-orders` is generated and reports no broken links.

## Verification
- [x] `openspec validate connectors-webshop-orders --strict` passes
- [x] `composer check:strict` once before push; PHPUnit exit code read
  - PHPUnit on development a63311cc (28 Nov 2026, after #4063): Tests 11207, 0 errors, 0 failures; exit code 1 only for 4 warnings/6 deprecations, no failing test. check:strict's phpcs/phpmd/psalm reds are inherited and outside this change's files.
  - Earlier: the whole-app suite on development had 5 failures outside this change (CallServiceTest x2, JobsControllerTest x2, SynchronizationSynchronizeEntryGoldenTest); `WebshopOrderSetsTest` passes (13 tests).
