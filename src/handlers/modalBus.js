// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Tiny event-bus singleton used by the manifest-driven row-action handlers
// (src/handlers/actionHandlers.js) to ask the app shell to open a richer modal
// (Test mapping, Add endpoint rule, …) without leaking the manifest-renderer's
// internal `cnOpenModal` inject out to plain functions that have no Vue
// instance context.
//
// Vue 3 (ADR-066): Vue 3 removed the instance event-emitter API ($on/$off/
// $once), so the former `new Vue()` bus no longer works. We use `mitt` — a
// ~200-byte framework-agnostic emitter — with the SAME symmetric contract:
// emitters call `modalBus.emit('open-<name>', ctx)` and the host component
// (src/modals/v2/ModalHost.vue) subscribes once per known event name via
// `modalBus.on(...)` / `modalBus.off(...)`. ModalHost owns the modal
// components — handlers never instantiate Vue components themselves.
//
// Kept deliberately minimal: no priority queue, no async ack, no multi-target
// broadcast. If a second modal needs to open while one is already up, ModalHost
// handles the layering itself (each modal manages its own NcModal `show` flag).

import mitt from 'mitt'

/**
 * Shared emitter used purely as an `emit`/`on`/`off` hub. Exported as a
 * singleton so any module that imports the file gets the same dispatcher —
 * there is no per-app or per-route scoping.
 *
 * @type {import('mitt').Emitter<Record<string, unknown>>}
 */
export const modalBus = mitt()

/**
 * Known event names. Centralised here so a `grep modalBus.EVENT_` over
 * the codebase surfaces every producer and consumer.
 */
export const EVENT_OPEN_TEST_MAPPING = 'open-test-mapping'
// Service fetch "Testen" modal — run one fetch with sample inputs, raw answer next to the outputs.
export const EVENT_OPEN_TEST_SERVICE_FETCH = 'open-test-service-fetch'
// Source "Test connection" modal — run a live request against a source and show the response.
export const EVENT_OPEN_TEST_SOURCE = 'open-test-source'
export const EVENT_OPEN_ADD_ENDPOINT_RULE = 'open-add-endpoint-rule'
// Shared run/test modal for the Synchronizations and Jobs row actions. Payload
// is `{ target: 'synchronization'|'job', mode: 'run'|'test', item }`; the pair
// selects a descriptor in src/modals/v2/runTargets.js.
export const EVENT_OPEN_RUN_ACTION = 'open-run-action'

// directory-and-group-sync: run or preview one directory connection. The modal
// owns the request because the run is gated — a removal over the connection's
// ratio stops before writing and offers a confirmation.
export const EVENT_OPEN_DIRECTORY_RUN = 'open-directory-run'
export const EVENT_OPEN_SUBSCRIPTION_SIGNING = 'open-subscription-signing'
// connector-catalog-ui: Catalog detail dialog + configuration import/export dialogs.
export const EVENT_OPEN_CATALOG_ITEM_DETAIL = 'open-catalog-item-detail'
export const EVENT_OPEN_CONFIGURATION_IMPORT = 'open-configuration-import'
export const EVENT_OPEN_CONFIGURATION_EXPORT = 'open-configuration-export'
// connectors-sharepoint-publication-intake: "Route to publications" from the SharePoint card.
export const EVENT_OPEN_SHAREPOINT_PUBLICATION_SETUP =
	'open-sharepoint-publication-setup'
// environments-and-promotion: promote-configuration flow modal.
export const EVENT_OPEN_PROMOTION = 'open-promotion'
// connection-registry D9: link a source to a declared connection. Payload is `{ app }`.
export const EVENT_OPEN_LINK_SOURCE = 'open-link-source'
// registry-backed-field-source: try a base-registry lookup from the Sources page.
export const EVENT_OPEN_REGISTRY_LOOKUP = 'open-registry-lookup'
// psd2-ais-bank-feed-connector: connect a bank account from the Bank feeds page.
export const EVENT_OPEN_BANK_CONNECT = 'open-bank-connect'
// statutory-gateways-and-frameworks: the gateway catalogue and where data goes.
export const EVENT_OPEN_GATEWAY_CATALOGUE = 'open-gateway-catalogue'
// gateway-openapi-import-and-publish: import a vendor's OpenAPI document as a source and endpoints.
export const EVENT_OPEN_OPENAPI_IMPORT = 'open-openapi-import'
// form-submission-registration-targets D6: dry run of one registration target. Payload is `{ target }`.
export const EVENT_OPEN_REGISTRATION_TEST = 'open-registration-test'
// connections-declare-data-residency: set where a source sits. Payload is `{ source }`.
export const EVENT_OPEN_SOURCE_RESIDENCY = 'open-source-residency'
// connections-declare-data-residency: a residency was saved. Payload is `{ source, residency }`.
export const EVENT_SOURCE_RESIDENCY_SAVED = 'source-residency-saved'
