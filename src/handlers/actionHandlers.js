// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Row-action handlers — wired to manifest `config.actions[].handler` names.
//
// Each handler is a plain function `({ actionId, item }) => Promise<void>` that
// CnIndexPage's `resolveHandler` calls when the user clicks the matching row
// action. Behaviour is kept lean: hit the backend endpoint, show a toast on
// success/error, let the user check the corresponding *Logs page for details.
//
// The legacy chain-A pre-refactor modals (RunJob.vue, TestJob.vue,
// RunSynchronization.vue, TestSynchronization.vue, TestMapping.vue,
// TestSource.vue) showed a richer in-modal run/result panel. Those have now
// all been reborn under src/modals/v2/, and the handlers that used to POST
// on their behalf open the modal instead — see the modal-opening section
// below. What remains fire-and-forget here is only what has no result worth
// rendering.
//
// Endpoints moved into modals (this file only opens them now):
//   POST /api/sources/test/{id}             — TestSourceModal
//   POST /api/jobs/{run,test}/{id}          — RunActionModal
//   POST /api/synchronizations/{id}/{run,test} — RunActionModal

import { generateUrl } from '@nextcloud/router'
import { documentText, prefixFor } from '../dialogs/openApiImport.js'
import { releaseHeldMessage, withdrawHeldMessage } from './heldMessage.js'
import { logsLocation, VIEW_LOGS_TARGETS } from './logTargets.js'
import {
	EVENT_OPEN_ADD_ENDPOINT_RULE,
	EVENT_OPEN_BANK_CONNECT,
	EVENT_OPEN_CONFIGURATION_EXPORT,
	EVENT_OPEN_CONFIGURATION_IMPORT,
	EVENT_OPEN_DIRECTORY_RUN,
	EVENT_OPEN_GATEWAY_CATALOGUE,
	EVENT_OPEN_LINK_SOURCE,
	EVENT_OPEN_OPENAPI_IMPORT,
	EVENT_OPEN_PROMOTION,
	EVENT_OPEN_REGISTRATION_TEST,
	EVENT_OPEN_REGISTRY_LOOKUP,
	EVENT_OPEN_RUN_ACTION,
	EVENT_OPEN_SOURCE_RESIDENCY,
	EVENT_OPEN_SUBSCRIPTION_SIGNING,
	EVENT_OPEN_TEST_MAPPING,
	EVENT_OPEN_TEST_SERVICE_FETCH,
	EVENT_OPEN_TEST_SOURCE,
	modalBus,
} from './modalBus.js'
import { refreshPayment } from './refreshPayment.js'
import { getRouter } from './routerRef.js'
import { rowId } from './rowId.js'
import { runAgain } from './runAgain.js'
import { registerSourceWebhook } from './sourceWebhook.js'

/**
 * Test a source's connection by POSTing to /api/sources/test/{id}.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function testSourceHandler({ item }) {
	// Open the interactive Test-connection modal (method + endpoint + body input,
	// live request, full response panel) instead of the old fire-and-forget POST.
	modalBus.emit(EVENT_OPEN_TEST_SOURCE, { source: item })
}

/**
 * Open the directory-run modal for a source's "Run directory sync" row action.
 *
 * A directory connection is a Source, so the action lives on the Sources index
 * rather than on a page of its own. The modal owns the POST because the run is
 * gated: removals over the connection's ratio stop before writing and offer a
 * confirmation, which a fire-and-forget handler could neither show nor accept.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-a-directory-connection-synchronises-users-and-groups-req-ds-001
 */
export function runDirectorySyncHandler({ item }) {
	modalBus.emit(EVENT_OPEN_DIRECTORY_RUN, { source: item, mode: 'run' })
}

/**
 * Open the directory-run modal for a source's "Preview directory run" action.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-a-run-can-be-previewed-and-a-large-removal-is-guarded-req-ds-005
 */
export function previewDirectorySyncHandler({ item }) {
	modalBus.emit(EVENT_OPEN_DIRECTORY_RUN, { source: item, mode: 'preview' })
}

// Modal-opening handlers — see src/modals/v2/ModalHost.vue. These do NOT
// hit the backend directly; they emit on the shared modalBus so the host
// component can mount the corresponding modal. The modal itself owns the
// API call (POST /api/mappings/test for #835, OR PATCH for #836).

/**
 * Open the run/test modal for a synchronization "Run now" row action.
 *
 * Was a fire-and-forget POST that discarded the returned run log for a toast.
 * The modal now owns the request, so it can gate it behind the `force` /
 * `forceDeletion` switches the endpoint accepts but nothing could set, and
 * render the object counters it returns. Name kept deliberately —
 * `testSourceHandler` set the precedent of a handler keeping its name when it
 * became a modal-opener, and the manifest/registry/spec references stay valid.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function runSynchronizationHandler({ item }) {
	modalBus.emit(EVENT_OPEN_RUN_ACTION, {
		target: 'synchronization',
		mode: 'run',
		item,
	})
}

/**
 * Run a failed synchronization run again: one POST, no dialog.
 *
 * Offered only on failed runs (the manifest action's `visibleWhen`). Unlike
 * "Run now" it opens no modal, because the run asks for no options.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @return {Promise<string|null>} The new run's id.
 * @spec openspec/specs/connection-run-monitoring/spec.md#requirement-a-failed-pull-restarts-with-one-click-req-crun-003
 */
export function rerunFailedRunHandler({ item }) {
	return runAgain(item)
}

/**
 * Refresh a payment's status from its provider: one POST, no dialog.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @return {Promise<object|null>} The refresh result.
 * @spec openspec/changes/archive/2026-11-24-messaging-payments-review/specs/live-payment-providers/spec.md#requirement-a-payments-status-is-refreshed-from-the-provider-on-request-req-prv-002
 */
export function refreshPaymentHandler({ item }) {
	return refreshPayment(item)
}

/**
 * Register, keep or refresh the webhook a source declares: one POST, no dialog.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @return {Promise<object|null>} The outcome.
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
export function registerSourceWebhookHandler({ item }) {
	return registerSourceWebhook(item)
}

/**
 * Release a message held for review and send it, from the held-messages list.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @return {Promise<object|null>} The server's answer.
 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md#requirement-req-osi-010-a-message-that-fails-a-send-check-is-held-for-review
 */
export function releaseHeldMessageHandler({ item }) {
	return releaseHeldMessage(item)
}

/**
 * Withdraw a message held for review, from the held-messages list.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @return {Promise<object|null>} The server's answer.
 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md#requirement-req-osi-010-a-message-that-fails-a-send-check-is-held-for-review
 */
export function withdrawHeldMessageHandler({ item }) {
	return withdrawHeldMessage(item)
}

/**
 * Open the run/test modal for a synchronization "Test (dry run)" row action.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function testSynchronizationHandler({ item }) {
	modalBus.emit(EVENT_OPEN_RUN_ACTION, {
		target: 'synchronization',
		mode: 'test',
		item,
	})
}

/**
 * Open the run/test modal for a job "Run now" row action.
 *
 * Besides exposing `forceRun`, the modal fixes an outright wrong report: when a
 * job is not yet due and force is off, `executeJob()` returns null and the
 * endpoint answers with literal JSON `null` (job-scheduling REQ-002) — and the
 * old toast still said "Job run triggered". The modal says nothing ran.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function runJobHandler({ item }) {
	modalBus.emit(EVENT_OPEN_RUN_ACTION, { target: 'job', mode: 'run', item })
}

/**
 * Open the run/test modal for a job "Force run" row action.
 *
 * Not a dry run, despite what this handler's name and its old row-action label
 * implied: `JobsController::test()` calls the same `executeJob()` that `run()`
 * does with `forceRun` hardcoded true. The modal says so plainly and the
 * manifest label now reads "Force run (ignore schedule)".
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function testJobHandler({ item }) {
	modalBus.emit(EVENT_OPEN_RUN_ACTION, { target: 'job', mode: 'test', item })
}

/**
 * Open the run modal for the Flows table's "Force run" row action.
 *
 * nextcloud-vue's `flows` named source (indexSources.js flowsSource()) names
 * this handler by registry string: a source is shared across apps and cannot
 * import one app's handler, and CnIndexPage hides the action in an app that
 * registers nothing under that name.
 *
 * Targets `openregister-flow`: the rows are OpenRegister flow-engine flows,
 * so runTargets.js's `openregister-flow/run` descriptor posts to
 * OpenRegister's own run endpoint and shows the returned FlowRun, also when
 * the run failed.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function runFlowHandler({ item }) {
	modalBus.emit(EVENT_OPEN_RUN_ACTION, {
		target: 'openregister-flow',
		mode: 'run',
		item,
	})
}

/**
 * Open the Test mapping modal for the clicked mapping row.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function testMappingModalHandler({ item }) {
	modalBus.emit(EVENT_OPEN_TEST_MAPPING, { mapping: item })
}

/**
 * Open the service fetch test modal ("Testen") for the clicked serviceFetch row.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/changes/archive/2026-11-24-forms-service-fetch-for-apps/specs/service-fetch/spec.md#requirement-an-administrator-defines-a-service-fetch-with-inputs-and-mapped-outputs-req-sf-001
 */
export function testServiceFetchHandler({ item }) {
	modalBus.emit(EVENT_OPEN_TEST_SERVICE_FETCH, { fetch: item })
}

/**
 * Open the Add-rule-to-endpoint modal for the clicked endpoint row.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function addEndpointRuleHandler({ item }) {
	modalBus.emit(EVENT_OPEN_ADD_ENDPOINT_RULE, { endpoint: item })
}

/**
 * Open the dry run of a registration target row ("Test", design D6).
 *
 * The modal owns the POST to /api/registration-targets/{slug}/test, which
 * maps a sample hand-over and stops before the first write.
 *
 * @param {{ item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/specs/submission-registration/spec.md#requirement-an-administrator-defines-a-registration-target-of-one-of-four-kinds-req-sreg-001
 */
export function testRegistrationTargetHandler({ item }) {
	modalBus.emit(EVENT_OPEN_REGISTRATION_TEST, { target: item })
}

/**
 * Open the webhook signing-secret manager for a subscription row.
 *
 * @param {{ item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-5
 */
export function manageSigningHandler({ item }) {
	modalBus.emit(EVENT_OPEN_SUBSCRIPTION_SIGNING, { subscription: item })
}

/**
 * Open the configuration import dialog (connector-catalog-ui REQ-007/008):
 * upload an exported OAS document, preview the creates/updates/collisions
 * classification, acknowledge any unresolved references, then confirm.
 * Wired to the Catalog page's "Import configuration" header action.
 *
 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-007--preview-an-import-before-writing-anything
 */
export function openConfigurationImportHandler() {
	modalBus.emit(EVENT_OPEN_CONFIGURATION_IMPORT, {})
}

/**
 * Open the configuration export dialog (connector-catalog-ui REQ-006):
 * pick a configuration group, download its redacted OAS document. Wired
 * to the Catalog page's "Export configuration" header action.
 *
 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-006--export-a-configuration-from-the-ui
 */
export function openConfigurationExportHandler() {
	modalBus.emit(EVENT_OPEN_CONFIGURATION_EXPORT, {})
}

/**
 * Open the promote-configuration flow (environments-and-promotion): pick a
 * configuration group and a target environment, review the merged diff
 * preview (creates/updates/collisions/credentialRefsNeedingRebind), rebind
 * any flagged credentialRef placeholders, then confirm. Wired to the
 * Environments page's "Promote configuration" header action.
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#requirement-diff-preview-merges-the-targets-existing-preview-response-with-a-credential-rebind-classification-req-003
 */
export function openPromotionHandler() {
	modalBus.emit(EVENT_OPEN_PROMOTION, {})
}

/**
 * Open the base-registry lookup (registry-backed-field-source): pick a
 * registry, search, and read a value with where it came from and how old it
 * is. Wired to the Sources page's "Look up in a base registry" header action.
 *
 * @spec openspec/specs/registry-field-source/spec.md#requirement-a-property-source-is-resolved-through-one-provider-contract-req-rfs-001
 */
export function openRegistryLookupHandler() {
	modalBus.emit(EVENT_OPEN_REGISTRY_LOOKUP, {})
}

/**
 * Open "Connect a bank account" (psd2-ais-bank-feed-connector): pick a PSD2
 * source and the bank, and go to the bank to give consent. Wired to the
 * Bank feeds page's "Connect a bank account" header action.
 *
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002
 */
export function openBankConnectHandler() {
	modalBus.emit(EVENT_OPEN_BANK_CONNECT, {})
}

/**
 * Open the statutory gateway catalogue (statutory-gateways-and-frameworks):
 * filter by standard, read each claim and where each endpoint sits, and
 * download the overview. Wired to the Sources page's "Statutory gateways"
 * header action.
 *
 * @spec openspec/changes/statutory-gateways-and-frameworks/specs/statutory-gateways/spec.md#requirement-a-gateway-declares-where-its-endpoint-sits-req-sg-008
 */
export function openGatewayCatalogueHandler() {
	modalBus.emit(EVENT_OPEN_GATEWAY_CATALOGUE, {})
}

/**
 * Open the OpenAPI import (gateway-openapi-import-and-publish): give a vendor's
 * document by address or paste it, preview the operations without writing,
 * and create one source and the picked endpoints. Wired to the Sources page's
 * "Import an OpenAPI description" header action.
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-openapi-import-and-publish/specs/openapi-import-and-publish/spec.md#requirement-an-openapi-document-is-imported-as-a-source-and-endpoints-req-oapi-001
 */
export function openOpenApiImportHandler() {
	modalBus.emit(EVENT_OPEN_OPENAPI_IMPORT, {})
}

/**
 * Bring a discovered API behind integriq (gateway-federated-api-discovery
 * REQ-FEDG-003): open the OpenAPI import with the description its gateway
 * exported and a prefix from its name, so the preview lists its operations.
 * Wired to the API inventory's row action, shown only on a row with a stored
 * description.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/changes/archive/2026-11-30-gateway-federated-api-discovery/specs/federated-api-inventory/spec.md#requirement-a-discovered-api-can-be-brought-behind-integriq-req-fedg-003
 */
export function bringApiBehindIntegriqHandler({ item }) {
	modalBus.emit(EVENT_OPEN_OPENAPI_IMPORT, {
		initialDocument: documentText(item?.openApiDocument),
		initialPrefix: prefixFor(item),
	})
}

/**
 * Open the residency dialog for a source (connections-declare-data-residency):
 * the country where it processes the data and the evidence. Wired to the
 * Sources page's "Set residency" row action.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/specs/data-residency/spec.md#requirement-a-source-records-its-residency-with-a-basis-and-evidence-req-res-001
 */
export function setSourceResidencyHandler({ item }) {
	modalBus.emit(EVENT_OPEN_SOURCE_RESIDENCY, { source: item })
}

/**
 * Open the residency dialog for the source behind an outbound destination
 * (connections-declare-data-residency). The destination row carries the
 * source's id and name and the residency established for the host.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 * @spec openspec/changes/declarative-pages-g2-egress-destinations/specs/data-residency/spec.md
 */
export function setDestinationResidencyHandler({ item }) {
	const residency = item.country
		? { country: item.country, basis: item.basis, evidence: item.evidence }
		: null
	modalBus.emit(EVENT_OPEN_SOURCE_RESIDENCY, {
		source: { id: item.sourceId, name: item.name, residency },
	})
}

/**
 * Open the link-a-source dialog (connection-registry D9), pre-filtered by the
 * App connections page's `?app=` query when it carries one. Wired to that
 * page's "Add integration" header action.
 *
 * @spec openspec/specs/connection-registry/spec.md#scenario-add-integration-opens-the-dialog
 */
export function openLinkSourceHandler() {
	const app = getRouter()?.currentRoute?.value?.query?.app
	modalBus.emit(EVENT_OPEN_LINK_SOURCE, {
		app: typeof app === 'string' ? app : '',
	})
}

// Query-aware "View logs" navigation. See #837 + nc-vue#330.
//
// Each parent index page (Sources / Endpoints / Jobs / Synchronizations /
// CloudEvents) has a "View logs" row action that navigates to the
// corresponding *Logs page. Using `handler: "navigate"` lands on the
// UNFILTERED log list and forces the user to filter manually. This
// handler pushes the same route with `?<queryParam>=<rowId>` on the URL
// so the destination log page can pre-apply the filter.
//
// The destination route + query-param key are looked up by `actionId`
// rather than passed through manifest fields, because the nc-vue
// registry-handler signature (`{ actionId, item }`) does not forward the
// rest of the action object — adding fields like `queryParam` on the
// manifest requires nc-vue#330 to land first. Once that PR ships, this
// handler can be deleted and the manifest entries can go back to
// `handler: "navigate"` with a declarative `queryParam` field.
/**
 * Navigate from a parent index row to the corresponding logs page, scoped to
 * that parent where the log rows carry a field to scope by.
 *
 * The route + query pair comes from `logsLocation()`, the single builder the
 * run/test modal's "View full log" link also uses, so the two surfaces cannot
 * drift. A target whose `queryParam` is null resolves to the UNFILTERED page:
 * CnLogsPage applies every query entry as a property filter, so scoping on a
 * field no writer sets would land the user on an empty table.
 *
 * @param {{ actionId: string, item: object }} ctx Row-action context from CnIndexPage.
 */
export function viewLogsHandler({ actionId, item }) {
	if (!VIEW_LOGS_TARGETS[actionId]) {
		// eslint-disable-next-line no-console
		console.warn(`[integriq] viewLogsHandler: unknown actionId "${actionId}"`)
		return
	}
	const router = getRouter()
	if (!router) {
		// eslint-disable-next-line no-console
		console.warn('[integriq] viewLogsHandler: router not set; cannot navigate')
		return
	}
	const location = logsLocation(actionId, rowId(item))
	if (!location) {
		// Only reachable for a row with no id at all, and only on a SCOPED target
		// — an unfiltered one builds a location without reading the id.
		// eslint-disable-next-line no-console
		console.warn(`[integriq] viewLogsHandler: no id on row for "${actionId}"`)
		return
	}
	router.push(location).catch((err) => {
		// vue-router throws NavigationDuplicated when pushing the same
		// route twice; swallow that specific case, surface anything else.
		if (err && err.name !== 'NavigationDuplicated') {
			// eslint-disable-next-line no-console
			console.warn('[integriq] viewLogsHandler navigation failed', err)
		}
	})
}

/**
 * Open a flow run on its flow's canvas, in run view.
 *
 * The Flow runs page lists OpenRegister's runs through the `flowRuns` named
 * source, where a row click selects the row rather than opening it. This is
 * the explicit way in: `/flows/:flowId?run=:uuid`, where CnFlowDetail shows
 * the run step by step.
 *
 * @param {{ item: object }} ctx Row-action context from CnIndexPage.
 */
export function openFlowRunHandler({ item }) {
	const flowId = item?.flowId
	const uuid = item?.uuid || item?.id
	const router = getRouter()
	if (!flowId || !uuid || !router) {
		// eslint-disable-next-line no-console
		console.warn('[integriq] openFlowRunHandler: no flow, run or router')
		return
	}
	router
		.push({
			path: `/flows/${encodeURIComponent(flowId)}`,
			query: { run: String(uuid) },
		})
		.catch((err) => {
			if (err && err.name !== 'NavigationDuplicated') {
				// eslint-disable-next-line no-console
				console.warn('[integriq] openFlowRunHandler navigation failed', err)
			}
		})
}

/**
 * Open a flow run's full record and log on OpenRegister's run page.
 *
 * OpenRegister owns the run, and its page shows the status, the failed step,
 * every step and the raw log, so this leaves the app rather than rebuilding
 * that page here.
 *
 * @param {{ item: object }} ctx Row-action context from CnIndexPage.
 */
export function openFlowRunLogHandler({ item }) {
	const uuid = item?.uuid || item?.id
	if (!uuid) {
		// eslint-disable-next-line no-console
		console.warn('[integriq] openFlowRunLogHandler: no run uuid on row')
		return
	}
	window.location.assign(
		generateUrl(`/apps/openregister/flow-runs/${encodeURIComponent(uuid)}`),
	)
}
