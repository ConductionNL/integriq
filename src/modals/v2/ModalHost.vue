<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  ModalHost — single mount point for integriq's row-action modals.

  Mounted once near the App.vue root, ModalHost subscribes to the shared
  src/handlers/modalBus.js events and renders the corresponding modal
  with the payload carried on the event. Keeping a single host (rather
  than per-page mounts) means:

    1. The modals live outside the manifest-rendered router-view tree, so
       a page swap mid-test cannot unmount the modal from under the user.
       RunActionModal depends on this: a synchronization run can outlive
       several seconds of navigation, and its result must survive to be read.
    2. Each handler stays a plain function with no Vue-instance context —
       it just calls `modalBus.emit('open-foo', { item })` and the host
       picks it up.

  Adding a new modal here is three lines: import the SFC, register an
  event name in modalBus, and add a `<MyModal ... />` render block plus
  the matching `data()` slot.
-->
<template>
	<div class="cn-modal-host" data-testid="cn-modal-host">
		<TestMappingModal
			:open="testMapping.open"
			:mapping="testMapping.mapping"
			@close="closeTestMapping" />
		<TestServiceFetchModal
			:open="testServiceFetch.open"
			:fetch="testServiceFetch.fetch"
			@close="closeTestServiceFetch" />
		<TestSourceModal
			:open="testSource.open"
			:source="testSource.source"
			@close="closeTestSource" />
		<AddEndpointRuleModal
			:open="addEndpointRule.open"
			:endpoint="addEndpointRule.endpoint"
			@close="closeAddEndpointRule" />
		<RunActionModal
			:open="runAction.open"
			:target="runAction.target"
			:mode="runAction.mode"
			:item="runAction.item"
			@close="closeRunAction" />
		<DirectoryRunModal
			:open="directoryRun.open"
			:source="directoryRun.source"
			:mode="directoryRun.mode"
			@close="closeDirectoryRun" />
		<SubscriptionSigningModal
			:open="subscriptionSigning.open"
			:subscription="subscriptionSigning.subscription"
			@close="closeSubscriptionSigning" />
		<CatalogItemDetailDialog
			:open="catalogItemDetail.open"
			:item="catalogItemDetail.item"
			@close="closeCatalogItemDetail" />
		<ImportPreviewDialog
			:open="configurationImport.open"
			@close="closeConfigurationImport" />
		<SharePointPublicationSetupDialog
			:open="sharePointPublicationSetup.open"
			@close="closeSharePointPublicationSetup" />
		<ExportConfigurationDialog
			:open="configurationExport.open"
			@close="closeConfigurationExport" />
		<PromotePreviewModal :open="promotion.open" @close="closePromotion" />
		<RegistryLookupDialog
			:open="registryLookup.open"
			@close="closeRegistryLookup" />
		<BankConnectDialog
			:open="bankConnect.open"
			:connectionId="bankConnect.connectionId"
			@close="closeBankConnect" />
		<GatewayCatalogueDialog
			:open="gatewayCatalogue.open"
			@close="closeGatewayCatalogue" />
		<OpenApiImportDialog
			:open="openApiImport.open"
			:initialDocument="openApiImport.initialDocument"
			:initialPrefix="openApiImport.initialPrefix"
			@close="closeOpenApiImport" />
		<RegistrationTargetTestModal
			:open="registrationTest.open"
			:target="registrationTest.target"
			@close="closeRegistrationTest" />
		<LinkSourceDialog
			:open="linkSource.open"
			:app="linkSource.app"
			@linked="onSourceLinked"
			@close="closeLinkSource" />
		<SourceResidencyDialog
			:open="sourceResidency.open"
			:source="sourceResidency.source"
			@saved="onSourceResidencySaved"
			@close="closeSourceResidency" />
	</div>
</template>

<script>
import { generateUrl } from '@nextcloud/router'
import BankConnectDialog from '../../dialogs/BankConnectDialog.vue'
import CatalogItemDetailDialog from '../../dialogs/CatalogItemDetailDialog.vue'
import ExportConfigurationDialog from '../../dialogs/ExportConfigurationDialog.vue'
import GatewayCatalogueDialog from '../../dialogs/GatewayCatalogueDialog.vue'
import ImportPreviewDialog from '../../dialogs/ImportPreviewDialog.vue'
import LinkSourceDialog from '../../dialogs/LinkSourceDialog.vue'
import OpenApiImportDialog from '../../dialogs/OpenApiImportDialog.vue'
import RegistryLookupDialog from '../../dialogs/RegistryLookupDialog.vue'
import SharePointPublicationSetupDialog from '../../dialogs/SharePointPublicationSetupDialog.vue'
import SourceResidencyDialog from '../../dialogs/SourceResidencyDialog.vue'
import DirectoryRunModal from '../Directory/DirectoryRunModal.vue'
import PromotePreviewModal from '../PromotePreviewModal.vue'
import RegistrationTargetTestModal from '../Registration/RegistrationTargetTestModal.vue'
import SubscriptionSigningModal from '../Subscription/SubscriptionSigningModal.vue'
import AddEndpointRuleModal from './AddEndpointRuleModal.vue'
import RunActionModal from './RunActionModal.vue'
import TestMappingModal from './TestMappingModal.vue'
import TestServiceFetchModal from './TestServiceFetchModal.vue'
import TestSourceModal from './TestSourceModal.vue'
import {
	bankReturnTarget,
	consentReturn,
	returnUrl,
} from '../../dialogs/bankConnect.js'
import {
	EVENT_OPEN_ADD_ENDPOINT_RULE,
	EVENT_OPEN_BANK_CONNECT,
	EVENT_OPEN_CATALOG_ITEM_DETAIL,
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
	EVENT_OPEN_SHAREPOINT_PUBLICATION_SETUP,
	EVENT_OPEN_SOURCE_RESIDENCY,
	EVENT_OPEN_SUBSCRIPTION_SIGNING,
	EVENT_OPEN_TEST_MAPPING,
	EVENT_OPEN_TEST_SERVICE_FETCH,
	EVENT_OPEN_TEST_SOURCE,
	EVENT_SOURCE_RESIDENCY_SAVED,
	modalBus,
} from '../../handlers/modalBus.js'

export default {
	name: 'ModalHost',

	components: {
		TestMappingModal,
		TestServiceFetchModal,
		TestSourceModal,
		AddEndpointRuleModal,
		RunActionModal,
		DirectoryRunModal,
		SubscriptionSigningModal,
		CatalogItemDetailDialog,
		ImportPreviewDialog,
		BankConnectDialog,
		ExportConfigurationDialog,
		PromotePreviewModal,
		SharePointPublicationSetupDialog,
		LinkSourceDialog,
		RegistryLookupDialog,
		GatewayCatalogueDialog,
		OpenApiImportDialog,
		RegistrationTargetTestModal,
		SourceResidencyDialog,
	},

	data() {
		return {
			testMapping: { open: false, mapping: null },
			testServiceFetch: { open: false, fetch: null },
			testSource: { open: false, source: null },
			addEndpointRule: { open: false, endpoint: null },
			runAction: { open: false, target: '', mode: '', item: null },
			directoryRun: { open: false, source: null, mode: 'run' },
			subscriptionSigning: { open: false, subscription: null },
			catalogItemDetail: { open: false, item: null },
			configurationImport: { open: false },
			configurationExport: { open: false },
			promotion: { open: false },
			sharePointPublicationSetup: { open: false },
			registryLookup: { open: false },
			bankConnect: { open: false, connectionId: '' },
			gatewayCatalogue: { open: false },
			openApiImport: { open: false, initialDocument: '', initialPrefix: '' },
			sourceResidency: { open: false, source: null },
			linkSource: { open: false, app: '' },
			registrationTest: { open: false, target: null },
		}
	},

	watch: {
		/**
		 * `?link=1` on the App connections page opens the link-a-source
		 * dialog, pre-filtered by `?app=` (connection-registry D9). An adopting
		 * app's "Add integration" action links here. `link` is removed from the
		 * URL straight away: the index page reads every unprefixed query key as
		 * a property filter, and no row has a `link` property.
		 */
		'$route.query': {
			/**
			 * @param {object} query The current route query.
			 * @spec openspec/specs/connection-registry/spec.md#scenario-the-link-query-opens-the-dialog-pre-filtered
			 */
			handler(query) {
				if (
					this.$route?.name !== 'AppConnections'
					|| String(query?.link ?? '') !== '1'
				) {
					return
				}
				const app = typeof query.app === 'string' ? query.app : ''
				const rest = { ...query }
				delete rest.link
				this.$router.replace({ query: rest })
				this.openLinkSource({ app })
			},

			immediate: true,
		},
	},

	/** @spec openspec/specs/app-shell-and-logs-ui/spec.md */
	mounted() {
		modalBus.on(EVENT_OPEN_TEST_MAPPING, this.openTestMapping)
		modalBus.on(EVENT_OPEN_TEST_SERVICE_FETCH, this.openTestServiceFetch)
		modalBus.on(EVENT_OPEN_TEST_SOURCE, this.openTestSource)
		modalBus.on(EVENT_OPEN_ADD_ENDPOINT_RULE, this.openAddEndpointRule)
		modalBus.on(EVENT_OPEN_RUN_ACTION, this.openRunAction)
		modalBus.on(EVENT_OPEN_DIRECTORY_RUN, this.openDirectoryRun)
		modalBus.on(EVENT_OPEN_SUBSCRIPTION_SIGNING, this.openSubscriptionSigning)
		modalBus.on(EVENT_OPEN_CATALOG_ITEM_DETAIL, this.openCatalogItemDetail)
		modalBus.on(EVENT_OPEN_CONFIGURATION_IMPORT, this.openConfigurationImport)
		modalBus.on(EVENT_OPEN_CONFIGURATION_EXPORT, this.openConfigurationExport)
		modalBus.on(EVENT_OPEN_PROMOTION, this.openPromotion)
		modalBus.on(
			EVENT_OPEN_SHAREPOINT_PUBLICATION_SETUP,
			this.openSharePointPublicationSetup,
		)
		modalBus.on(EVENT_OPEN_REGISTRY_LOOKUP, this.openRegistryLookup)
		modalBus.on(EVENT_OPEN_BANK_CONNECT, this.openBankConnect)
		this.openBankConnectReturn()
		modalBus.on(EVENT_OPEN_GATEWAY_CATALOGUE, this.openGatewayCatalogue)
		modalBus.on(EVENT_OPEN_OPENAPI_IMPORT, this.openOpenApiImport)
		modalBus.on(EVENT_OPEN_REGISTRATION_TEST, this.openRegistrationTest)
		modalBus.on(EVENT_OPEN_LINK_SOURCE, this.openLinkSource)
		modalBus.on(EVENT_OPEN_SOURCE_RESIDENCY, this.openSourceResidency)
	},

	/** @spec openspec/specs/app-shell-and-logs-ui/spec.md */
	beforeUnmount() {
		modalBus.off(EVENT_OPEN_TEST_MAPPING, this.openTestMapping)
		modalBus.off(EVENT_OPEN_TEST_SERVICE_FETCH, this.openTestServiceFetch)
		modalBus.off(EVENT_OPEN_TEST_SOURCE, this.openTestSource)
		modalBus.off(EVENT_OPEN_ADD_ENDPOINT_RULE, this.openAddEndpointRule)
		modalBus.off(EVENT_OPEN_RUN_ACTION, this.openRunAction)
		modalBus.off(EVENT_OPEN_DIRECTORY_RUN, this.openDirectoryRun)
		modalBus.off(EVENT_OPEN_SUBSCRIPTION_SIGNING, this.openSubscriptionSigning)
		modalBus.off(EVENT_OPEN_CATALOG_ITEM_DETAIL, this.openCatalogItemDetail)
		modalBus.off(EVENT_OPEN_CONFIGURATION_IMPORT, this.openConfigurationImport)
		modalBus.off(EVENT_OPEN_CONFIGURATION_EXPORT, this.openConfigurationExport)
		modalBus.off(EVENT_OPEN_PROMOTION, this.openPromotion)
		modalBus.off(
			EVENT_OPEN_SHAREPOINT_PUBLICATION_SETUP,
			this.openSharePointPublicationSetup,
		)
		modalBus.off(EVENT_OPEN_REGISTRY_LOOKUP, this.openRegistryLookup)
		modalBus.off(EVENT_OPEN_BANK_CONNECT, this.openBankConnect)
		modalBus.off(EVENT_OPEN_GATEWAY_CATALOGUE, this.openGatewayCatalogue)
		modalBus.off(EVENT_OPEN_OPENAPI_IMPORT, this.openOpenApiImport)
		modalBus.off(EVENT_OPEN_REGISTRATION_TEST, this.openRegistrationTest)
		modalBus.off(EVENT_OPEN_LINK_SOURCE, this.openLinkSource)
		modalBus.off(EVENT_OPEN_SOURCE_RESIDENCY, this.openSourceResidency)
	},

	methods: {
		/**
		 * @param payload
		 * @spec openspec/specs/app-shell-and-logs-ui/spec.md
		 */
		openTestMapping(payload) {
			this.testMapping = { open: true, mapping: payload?.mapping ?? null }
		},

		/** @spec openspec/specs/app-shell-and-logs-ui/spec.md */
		closeTestMapping() {
			this.testMapping = { open: false, mapping: null }
		},

		/**
		 * @param {{fetch: object}} payload The row.
		 * @spec openspec/changes/archive/2026-11-24-forms-service-fetch-for-apps/specs/service-fetch/spec.md#requirement-an-administrator-defines-a-service-fetch-with-inputs-and-mapped-outputs-req-sf-001
		 */
		openTestServiceFetch(payload) {
			this.testServiceFetch = { open: true, fetch: payload?.fetch ?? null }
		},

		/** @spec openspec/changes/archive/2026-11-24-forms-service-fetch-for-apps/specs/service-fetch/spec.md#requirement-an-administrator-defines-a-service-fetch-with-inputs-and-mapped-outputs-req-sf-001 */
		closeTestServiceFetch() {
			this.testServiceFetch = { open: false, fetch: null }
		},

		/**
		 * @param payload
		 * @spec openspec/specs/http-call-engine/spec.md
		 */
		openTestSource(payload) {
			this.testSource = { open: true, source: payload?.source ?? null }
		},

		/** @spec openspec/specs/http-call-engine/spec.md */
		closeTestSource() {
			this.testSource = { open: false, source: null }
		},

		/**
		 * @param payload
		 * @spec openspec/specs/app-shell-and-logs-ui/spec.md
		 */
		openAddEndpointRule(payload) {
			this.addEndpointRule = {
				open: true,
				endpoint: payload?.endpoint ?? null,
			}
		},

		/** @spec openspec/specs/app-shell-and-logs-ui/spec.md */
		closeAddEndpointRule() {
			this.addEndpointRule = { open: false, endpoint: null }
		},

		/**
		 * @param payload
		 * @spec openspec/specs/app-shell-and-logs-ui/spec.md#requirement-shared-runtest-modal-for-row-actions-req-shellui-004
		 */
		openRunAction(payload) {
			this.runAction = {
				open: true,
				target: payload?.target ?? '',
				mode: payload?.mode ?? '',
				item: payload?.item ?? null,
			}
		},

		/** @spec openspec/specs/app-shell-and-logs-ui/spec.md#requirement-shared-runtest-modal-for-row-actions-req-shellui-004 */
		closeRunAction() {
			this.runAction = { open: false, target: '', mode: '', item: null }
		},

		/**
		 * Open the directory-run modal for one connection.
		 *
		 * @param {object} payload The modal-bus payload: source and mode.
		 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-a-run-can-be-previewed-and-a-large-removal-is-guarded-req-ds-005
		 */
		openDirectoryRun(payload) {
			this.directoryRun = {
				open: true,
				source: payload?.source ?? null,
				mode: payload?.mode ?? 'run',
			}
		},

		/** @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-a-run-can-be-previewed-and-a-large-removal-is-guarded-req-ds-005 */
		closeDirectoryRun() {
			this.directoryRun = { open: false, source: null, mode: 'run' }
		},

		/**
		 * @param payload
		 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-5
		 */
		openSubscriptionSigning(payload) {
			this.subscriptionSigning = {
				open: true,
				subscription: payload?.subscription ?? null,
			}
		},

		/** @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-5 */
		closeSubscriptionSigning() {
			this.subscriptionSigning = { open: false, subscription: null }
		},

		/**
		 * @param payload
		 * @spec openspec/specs/connector-catalog/spec.md#requirement-catalog-detail-modal-offers-an-authorized-enable-or-instantiate-action-req-002
		 */
		openCatalogItemDetail(payload) {
			this.catalogItemDetail = { open: true, item: payload?.item ?? null }
		},

		/** @spec openspec/specs/connector-catalog/spec.md#requirement-catalog-detail-modal-offers-an-authorized-enable-or-instantiate-action-req-002 */
		closeCatalogItemDetail() {
			this.catalogItemDetail = { open: false, item: null }
		},

		/** @spec openspec/changes/archive/2026-11-24-connectors-sharepoint-publication-intake/specs/document-cms-connectors/spec.md#requirement-an-administrator-sets-up-sharepoint-to-publication-intake-from-the-store-req-sppi-001 */
		openSharePointPublicationSetup() {
			this.sharePointPublicationSetup = { open: true }
		},

		/** @spec openspec/changes/archive/2026-11-24-connectors-sharepoint-publication-intake/specs/document-cms-connectors/spec.md#requirement-an-administrator-sets-up-sharepoint-to-publication-intake-from-the-store-req-sppi-001 */
		closeSharePointPublicationSetup() {
			this.sharePointPublicationSetup = { open: false }
		},

		/** @spec openspec/specs/configuration-export-import/spec.md#requirement-req-007--preview-an-import-before-writing-anything */
		openConfigurationImport() {
			this.configurationImport = { open: true }
		},

		/** @spec openspec/specs/configuration-export-import/spec.md#requirement-req-007--preview-an-import-before-writing-anything */
		closeConfigurationImport() {
			this.configurationImport = { open: false }
		},

		/** @spec openspec/specs/configuration-export-import/spec.md#requirement-req-006--export-a-configuration-from-the-ui */
		openConfigurationExport() {
			this.configurationExport = { open: true }
		},

		/** @spec openspec/specs/configuration-export-import/spec.md#requirement-req-006--export-a-configuration-from-the-ui */
		closeConfigurationExport() {
			this.configurationExport = { open: false }
		},

		/** @spec openspec/specs/environments-and-promotion/spec.md#requirement-diff-preview-merges-the-targets-existing-preview-response-with-a-credential-rebind-classification-req-003 */
		openPromotion() {
			this.promotion = { open: true }
		},

		/** @spec openspec/specs/environments-and-promotion/spec.md#requirement-diff-preview-merges-the-targets-existing-preview-response-with-a-credential-rebind-classification-req-003 */
		closePromotion() {
			this.promotion = { open: false }
		},

		/** @spec openspec/specs/registry-field-source/spec.md#requirement-a-property-source-is-resolved-through-one-provider-contract-req-rfs-001 */
		openRegistryLookup() {
			this.registryLookup = { open: true }
		},

		/** @spec openspec/specs/registry-field-source/spec.md#requirement-a-property-source-is-resolved-through-one-provider-contract-req-rfs-001 */
		closeRegistryLookup() {
			this.registryLookup = { open: false }
		},

		/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002 */
		openBankConnect() {
			this.bankConnect = { open: true, connectionId: '' }
		},

		/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002 */
		closeBankConnect() {
			this.bankConnect = { open: false, connectionId: '' }
		},

		/**
		 * Back from the bank: a consent reference goes to the callback first;
		 * the callback's return with a new connection shows its accounts,
		 * and the return parameters come off the address.
		 *
		 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-callback-finalises-consent-and-stores-only-the-reference
		 */
		openBankConnectReturn() {
			const target = bankReturnTarget(
				window.location.search,
				window.sessionStorage,
				generateUrl('/apps/integriq/api/psd2/callback'),
			)
			if (target !== null) {
				window.location.assign(target)
				return
			}
			const connectionId = consentReturn(window.location.search)
			if (connectionId === null) {
				return
			}
			this.bankConnect = { open: true, connectionId }
			// The router's first navigation would put the parameters back, so
			// drop them through the router once it is ready.
			if (typeof this.$router?.isReady !== 'function') {
				window.history.replaceState(
					window.history.state,
					'',
					returnUrl(window.location.href),
				)
				return
			}
			this.$router.isReady().then(() => {
				const query = { ...(this.$route?.query ?? {}) }
				delete query.connectionId
				delete query.consent
				delete query.ref
				this.$router.replace({ query })
			})
		},

		/** @spec openspec/changes/statutory-gateways-and-frameworks/specs/statutory-gateways/spec.md#requirement-a-gateway-declares-where-its-endpoint-sits-req-sg-008 */
		openGatewayCatalogue() {
			this.gatewayCatalogue = { open: true }
		},

		/** @spec openspec/changes/statutory-gateways-and-frameworks/specs/statutory-gateways/spec.md#requirement-a-gateway-declares-where-its-endpoint-sits-req-sg-008 */
		closeGatewayCatalogue() {
			this.gatewayCatalogue = { open: false }
		},

		/**
		 * @param {object} [payload] `{ initialDocument, initialPrefix }`, given by the API inventory's row action.
		 * @spec openspec/changes/archive/2026-11-30-gateway-federated-api-discovery/specs/federated-api-inventory/spec.md#requirement-a-discovered-api-can-be-brought-behind-integriq-req-fedg-003
		 */
		openOpenApiImport(payload) {
			this.openApiImport = {
				open: true,
				initialDocument: payload?.initialDocument || '',
				initialPrefix: payload?.initialPrefix || '',
			}
		},

		/** @spec openspec/changes/archive/2026-11-25-gateway-openapi-import-and-publish/specs/openapi-import-and-publish/spec.md#requirement-an-openapi-document-is-imported-as-a-source-and-endpoints-req-oapi-001 */
		closeOpenApiImport() {
			this.openApiImport = {
				open: false,
				initialDocument: '',
				initialPrefix: '',
			}
		},

		/**
		 * @param {object} payload `{ target }`, the registration target row.
		 * @spec openspec/specs/submission-registration/spec.md#requirement-an-administrator-defines-a-registration-target-of-one-of-four-kinds-req-sreg-001
		 */
		openRegistrationTest(payload) {
			this.registrationTest = { open: true, target: payload?.target ?? null }
		},

		/** @spec openspec/specs/submission-registration/spec.md#requirement-an-administrator-defines-a-registration-target-of-one-of-four-kinds-req-sreg-001 */
		closeRegistrationTest() {
			this.registrationTest = { open: false, target: null }
		},

		/**
		 * @param {object} payload `{ app }`, the app id to pre-filter by.
		 * @spec openspec/specs/connection-registry/spec.md#scenario-add-integration-opens-the-dialog
		 */
		openLinkSource(payload) {
			this.linkSource = { open: true, app: payload?.app ?? '' }
		},

		/** @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007 */
		closeLinkSource() {
			this.linkSource = { open: false, app: '' }
		},

		/**
		 * @param {object} payload `{ source }`, the source to set residency on.
		 * @spec openspec/specs/data-residency/spec.md#requirement-a-source-records-its-residency-with-a-basis-and-evidence-req-res-001
		 */
		openSourceResidency(payload) {
			this.sourceResidency = { open: true, source: payload?.source ?? null }
		},

		/** @spec openspec/specs/data-residency/spec.md#requirement-a-source-records-its-residency-with-a-basis-and-evidence-req-res-001 */
		closeSourceResidency() {
			this.sourceResidency = { open: false, source: null }
		},

		/**
		 * Tell the page that showed the source that its residency changed.
		 *
		 * @param {object} payload `{ source, residency }`.
		 * @spec openspec/specs/data-residency/spec.md#requirement-a-source-records-its-residency-with-a-basis-and-evidence-req-res-001
		 */
		onSourceResidencySaved(payload) {
			modalBus.emit(EVENT_SOURCE_RESIDENCY_SAVED, payload)
			// The declared destinations page re-reads its endpoint on any
			// query change; a `_`-prefixed key is never sent as a filter.
			if (this.$route?.name === 'EgressDestinations') {
				this.$router.replace({
					query: { ...this.$route.query, _saved: String(Date.now()) },
				})
			}
		},

		/**
		 * Reload the App connections list after a link, so the row shows its
		 * source and probe. The index page re-fetches on any query change, and
		 * a `_`-prefixed key is never read as a filter.
		 *
		 * @spec openspec/specs/connection-registry/spec.md#scenario-linking-a-source-probes-it-straight-away
		 */
		onSourceLinked() {
			if (this.$route?.name !== 'AppConnections') {
				return
			}
			this.$router.replace({
				query: { ...this.$route.query, _linked: String(Date.now()) },
			})
		},
	},
}
</script>

<style scoped>
.cn-modal-host {
	/* Host is invisible; modals teleport to body via NcModal. */
	display: contents;
}
</style>
