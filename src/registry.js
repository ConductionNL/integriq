// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Custom-component + custom-handler registry for integriq's
// manifest-driven app shell.
//
// Post chain-C cutover + post chain-E custom-Import drop: the page-
// component registry is empty (all 23 manifest pages use a standard
// nc-vue type — CnIndexPage / CnDetailPage / CnLogsPage /
// CnDashboardPage / CnSettingsPage — and resolve their CRUD against
// OR's `/api/objects/integriq/{schema}/*` routes). Bulk import is
// now per-schema via CnIndexPage's built-in CnMassImportDialog action
// (Actions → Import on each index page) — the chain-A custom Import
// page was deleted because its backend `POST /api/import` endpoint had
// already been removed in chain-C, leaving the Vue page broken anyway.
//
// What lives here today:
//   1. Row-action handlers — small function entries called by
//      CnIndexPage when the user clicks a row Actions item whose
//      manifest `handler:` field matches one of the names below.
//      See src/handlers/actionHandlers.js for the implementations.
//   2. (future) Custom **widgets** for the genuinely-custom interactive
//      surfaces: MappingEditorWidget (drag-drop transformation),
//      RuleConditionsWidget (visual condition builder), CronBuilderWidget
//      (job-interval editor), EventSubscriptionsManagerWidget,
//      SourceTesterWidget (connection-test result panel), JobRunnerWidget
//      (run-job modal poll). These will register as v2 widget slots on
//      standard-type pages, NOT as entire custom pages.
//
// Resolution order at runtime:
//   1. Built-in page types          (CnIndexPage, CnDetailPage, …) — WIN for 23 pages
//   2. Built-in widget types        (version-info, register-mapping, …)
//   3. customComponents (this file) — escape hatch for handlers + future widgets

import { lazyComponent } from '@conduction/nextcloud-vue'
import {
	addEndpointRuleHandler,
	bringApiBehindIntegriqHandler,
	manageSigningHandler,
	openBankConnectHandler,
	openConfigurationExportHandler,
	openConfigurationImportHandler,
	openFlowRunHandler,
	openFlowRunLogHandler,
	openGatewayCatalogueHandler,
	openLinkSourceHandler,
	openOpenApiImportHandler,
	openPromotionHandler,
	openRegistryLookupHandler,
	previewDirectorySyncHandler,
	refreshPaymentHandler,
	registerSourceWebhookHandler,
	releaseHeldMessageHandler,
	rerunFailedRunHandler,
	runDirectorySyncHandler,
	runFlowHandler,
	runJobHandler,
	runSynchronizationHandler,
	setSourceResidencyHandler,
	testJobHandler,
	testMappingModalHandler,
	testRegistrationTargetHandler,
	testServiceFetchHandler,
	testSourceHandler,
	testSynchronizationHandler,
	viewLogsHandler,
	withdrawHeldMessageHandler,
} from './handlers/actionHandlers.js'
import {
	moveIntakeRuleDownHandler,
	moveIntakeRuleUpHandler,
	toggleIntakeRuleHandler,
} from './handlers/intakeRuleHandlers.js'

// Every component below loads on first render (nextcloud-vue's
// `lazyComponent`), not with the main bundle: a page, panel or editor
// modal is fetched when the manifest first mounts it. Imported eagerly,
// these components and the library parts only they use put ~2.2 MB on
// integriq-main.js (8.5 -> 6.3 MB), parsed on every page before the
// shell can draw (ADR-124 speed budget). The wrapper forwards every
// attribute, listener, slot and template ref to the loaded component,
// and nextcloud-vue reads the loaded definition through
// `resolveLazyComponent`, so the renderer treats an entry as the
// component itself. Handlers stay static imports: they are plain
// functions, not components. tests/vitest/registryLazy.spec.js keeps
// this file free of eager .vue imports.
const AutomationDeprecationNotice = lazyComponent(
	() => import('./components/AutomationDeprecationNotice.vue'),
	'AutomationDeprecationNotice',
)
const BodyCaptureWindow = lazyComponent(
	() => import('./components/BodyCaptureWindow.vue'),
	'BodyCaptureWindow',
)
const CallLogActions = lazyComponent(
	() => import('./components/callLog/CallLogActions.vue'),
	'CallLogActions',
)
const CallLogDetail = lazyComponent(
	() => import('./components/callLog/CallLogDetail.vue'),
	'CallLogDetail',
)
const CallLogRowActions = lazyComponent(
	() => import('./components/callLog/CallLogRowActions.vue'),
	'CallLogRowActions',
)
const CatalogItemCard = lazyComponent(
	() => import('./components/CatalogItemCard.vue'),
	'CatalogItemCard',
)
const CircuitBreakerBadge = lazyComponent(
	() => import('./components/CircuitBreakerBadge.vue'),
	'CircuitBreakerBadge',
)
const CloudEventReceiverUrl = lazyComponent(
	() => import('./components/CloudEventReceiverUrl.vue'),
	'CloudEventReceiverUrl',
)
const ConsumerCredentialsPanel = lazyComponent(
	() => import('./components/ConsumerCredentialsPanel.vue'),
	'ConsumerCredentialsPanel',
)
const DatabaseSourcePanel = lazyComponent(
	() => import('./components/DatabaseSourcePanel.vue'),
	'DatabaseSourcePanel',
)
const DocumentGenerationSourcePanel = lazyComponent(
	() => import('./components/DocumentGenerationSourcePanel.vue'),
	'DocumentGenerationSourcePanel',
)
const IntakeMessageActions = lazyComponent(
	() => import('./components/intake/IntakeMessageActions.vue'),
	'IntakeMessageActions',
)
const IntakeMessageRowActions = lazyComponent(
	() => import('./components/intake/IntakeMessageRowActions.vue'),
	'IntakeMessageRowActions',
)
const MailImportAction = lazyComponent(
	() => import('./components/intake/MailImportAction.vue'),
	'MailImportAction',
)
const LtiPlatformDetails = lazyComponent(
	() => import('./components/LtiPlatformDetails.vue'),
	'LtiPlatformDetails',
)
const MigrationTestRunPanel = lazyComponent(
	() => import('./components/MigrationTestRunPanel.vue'),
	'MigrationTestRunPanel',
)
const SourceAppRegistrationPanel = lazyComponent(
	() => import('./components/SourceAppRegistrationPanel.vue'),
	'SourceAppRegistrationPanel',
)
const SourceHostKeyPanel = lazyComponent(
	() => import('./components/SourceHostKeyPanel.vue'),
	'SourceHostKeyPanel',
)
const ApiProductAnalyticsWidget = lazyComponent(
	() => import('./views/ApiProducts/ApiProductAnalyticsWidget.vue'),
	'ApiProductAnalyticsWidget',
)
const ApiProductChannelsWidget = lazyComponent(
	() => import('./views/ApiProducts/ApiProductChannelsWidget.vue'),
	'ApiProductChannelsWidget',
)
const ApiProductEndpointsWidget = lazyComponent(
	() => import('./views/ApiProducts/ApiProductEndpointsWidget.vue'),
	'ApiProductEndpointsWidget',
)
const ApiProductSubscriptionsWidget = lazyComponent(
	() => import('./views/ApiProducts/ApiProductSubscriptionsWidget.vue'),
	'ApiProductSubscriptionsWidget',
)
const ApiProductTiersWidget = lazyComponent(
	() => import('./views/ApiProducts/ApiProductTiersWidget.vue'),
	'ApiProductTiersWidget',
)
const SourceRunSummaryWidget = lazyComponent(
	() => import('./components/SourceRunSummaryWidget.vue'),
	'SourceRunSummaryWidget',
)
const SubscriptionActionFields = lazyComponent(
	() => import('./modals/EventSubscription/SubscriptionActionFields.vue'),
	'SubscriptionActionFields',
)
const ColumnMappingEditorModal = lazyComponent(
	() => import('./modals/Migration/ColumnMappingEditorModal.vue'),
	'ColumnMappingEditorModal',
)
const ConsumerEditorModal = lazyComponent(
	() => import('./modals/v2/ConsumerEditorModal.vue'),
	'ConsumerEditorModal',
)
const EndpointFormFields = lazyComponent(
	() => import('./modals/v2/EndpointFormFields.vue'),
	'EndpointFormFields',
)
const IntakeRuleEditorModal = lazyComponent(
	() => import('./modals/v2/IntakeRuleEditorModal.vue'),
	'IntakeRuleEditorModal',
)
const JobFormFields = lazyComponent(
	() => import('./modals/v2/JobFormFields.vue'),
	'JobFormFields',
)
const MappingEditorModal = lazyComponent(
	() => import('./modals/v2/MappingEditorModal.vue'),
	'MappingEditorModal',
)
const RuleEditorModal = lazyComponent(
	() => import('./modals/v2/RuleEditorModal.vue'),
	'RuleEditorModal',
)
const SourceFormFields = lazyComponent(
	() => import('./modals/v2/SourceFormFields.vue'),
	'SourceFormFields',
)
const SourceFormDialog = lazyComponent(
	() => import('./modals/v2/SourceFormDialog.vue'),
	'SourceFormDialog',
)
const SynchronizationEditorModal = lazyComponent(
	() => import('./modals/v2/SynchronizationEditorModal.vue'),
	'SynchronizationEditorModal',
)
const ApiDesignFindingsPanel = lazyComponent(
	() => import('./components/ApiDesignFindingsPanel.vue'),
	'ApiDesignFindingsPanel',
)
const ProductChangeNotices = lazyComponent(
	() => import('./views/ApiProducts/ProductChangeNotices.vue'),
	'ProductChangeNotices',
)
const ApprovalChangeSet = lazyComponent(
	() => import('./components/Approvals/ApprovalChangeSet.vue'),
	'ApprovalChangeSet',
)
const DeveloperPortalApplicationsWidget = lazyComponent(
	() => import('./views/DeveloperPortal/DeveloperPortalApplicationsWidget.vue'),
	'DeveloperPortalApplicationsWidget',
)
const EgressDestinationsPage = lazyComponent(
	() => import('./views/EgressDestinations/EgressDestinationsPage.vue'),
	'EgressDestinationsPage',
)
const EventDeliveriesPage = lazyComponent(
	() => import('./views/EventDelivery/EventDeliveriesPage.vue'),
	'EventDeliveriesPage',
)
const TraceDetailPage = lazyComponent(
	() => import('./views/ExecutionTrace/TraceDetailPage.vue'),
	'TraceDetailPage',
)
const NotificatiesAbonnementenPage = lazyComponent(
	() => import('./views/NotificatiesAbonnement/NotificatiesAbonnementenPage.vue'),
	'NotificatiesAbonnementenPage',
)
const DeadLettersPage = lazyComponent(
	() => import('./views/Operations/DeadLettersPage.vue'),
	'DeadLettersPage',
)
const RuleDetailPage = lazyComponent(
	() => import('./views/Rule/RuleDetailPage.vue'),
	'RuleDetailPage',
)
const SyncDeadLetterPage = lazyComponent(
	() => import('./views/Synchronization/SyncDeadLetterPage.vue'),
	'SyncDeadLetterPage',
)
const SynchronizationDetailPage = lazyComponent(
	() => import('./views/Synchronization/SynchronizationDetailPage.vue'),
	'SynchronizationDetailPage',
)
const MappingDetailPage = lazyComponent(
	() => import('./views/wrappers/MappingDetailPage.vue'),
	'MappingDetailPage',
)

export default {
	// Row-action handlers — referenced by manifest `config.actions[].handler` strings.
	// Modal-opening row-action handlers — emit on the shared modal bus,
	// the App.vue-mounted ModalHost picks up and renders the modal.
	testSourceHandler,
	// Flow runs page: open a run on its canvas, or its full log in OpenRegister.
	openFlowRunHandler,
	openFlowRunLogHandler,
	// The four run/test actions all open RunActionModal (REQ-SHELLUI-004), which
	// owns the POST so the run can be gated behind the force flags the endpoints
	// accept and the returned run log can be rendered rather than discarded.
	runJobHandler,
	testJobHandler,
	runSynchronizationHandler,
	testSynchronizationHandler,
	// The Flows table's "Force run" row action: nextcloud-vue's `flows` source
	// names this handler by registry string and hides the action in an app
	// that registers nothing under it. Opens RunActionModal on the
	// `openregister-flow/run` descriptor.
	runFlowHandler,
	// Run again on a failed run: one POST, no dialog (connection-run-monitoring
	// REQ-CRUN-003). Shown only on failed rows through the action's visibleWhen.
	rerunFailedRunHandler,
	// Refresh a payment's status from its provider (messaging-payments-review
	// D2): one POST, no dialog, the webhook's own re-derive on the server.
	refreshPaymentHandler,
	// Register the webhook a source declares (source-webhook-registration
	// REQ-SWH-001): one POST, no dialog, the ensure step's own lifecycle.
	registerSourceWebhookHandler,
	// Release or withdraw a message a send check held for review: one POST each,
	// gated on the send right server-side (REQ-OSI-010).
	releaseHeldMessageHandler,
	withdrawHeldMessageHandler,
	testMappingModalHandler,
	// Beheer > Service fetches: "Testen" opens TestServiceFetchModal (REQ-SF-001).
	testServiceFetchHandler,
	addEndpointRuleHandler,
	// Directory connections are Sources, so their run and preview actions sit on
	// the Sources index. Both open DirectoryRunModal, which owns the POST so a
	// guarded removal can be shown and confirmed rather than silently dropped.
	runDirectorySyncHandler,
	previewDirectorySyncHandler,
	// Webhook signing-secret manager (opens SubscriptionSigningModal via
	// the modal bus). See openconnector-webhook-signing.
	manageSigningHandler,
	// Registration target dry run (form-submission-registration-targets D6):
	// opens RegistrationTargetTestModal, which owns the POST.
	testRegistrationTargetHandler,
	// Query-aware navigation handler for "View logs" row actions on
	// parent index pages (#837). Pushes `?<queryParam>=<rowId>` onto the
	// destination *Logs route. Will be retired once nc-vue#330 lands a
	// declarative `queryParam` field on the built-in `navigate` handler.
	viewLogsHandler,
	// Catalog page header actions (connector-catalog-ui): open the
	// configuration import-preview / export dialogs via the modal bus.
	openConfigurationImportHandler,
	openConfigurationExportHandler,
	// Environments page header action (environments-and-promotion): open the
	// promote-configuration flow via the modal bus.
	openPromotionHandler,
	openRegistryLookupHandler,
	openBankConnectHandler,
	// Sources page header action (statutory-gateways-and-frameworks): the
	// gateway catalogue and where data goes.
	openGatewayCatalogueHandler,
	// Sources page header action (gateway-openapi-import-and-publish): import
	// a vendor's OpenAPI document as a source and endpoints.
	openOpenApiImportHandler,
	// API inventory row action (gateway-federated-api-discovery REQ-FEDG-003):
	// open that import with the description a discovered API's gateway exported.
	bringApiBehindIntegriqHandler,
	// Intake routing page row actions (messaging-intake-routing-rules REQ-IRE-001):
	// reorder and enable/disable a rule, each written through saveRule() so
	// its validation runs on every write.
	moveIntakeRuleUpHandler,
	moveIntakeRuleDownHandler,
	toggleIntakeRuleHandler,
	// App connections page header action (connection-registry D9): open the
	// link-a-source dialog via the modal bus.
	openLinkSourceHandler,
	// Sources page row action (connections-declare-data-residency): set where a
	// source processes the data, through the modal bus.
	setSourceResidencyHandler,

	// Card component for the Catalog index page (connector-catalog-ui):
	// referenced by `pages[].config.cardComponent: "CatalogItemCard"`.
	// Clicking a card opens CatalogItemDetailDialog through the modal bus.
	CatalogItemCard,

	// The four legacy automation index pages (Jobs, Rules, Mappings,
	// Synchronizations) wire `below-header` to this notice — CnIndexPage
	// renders that slot between the page header and the actions bar, which
	// is where a page-level statement belongs; it is deliberately not an
	// error state. flow-native-synchronization task 3.2. The three bespoke
	// detail pages import the same component directly rather than through
	// this map, because they own their own template.
	AutomationDeprecationNotice,

	// SourceDetail body widget for a document generation source: lists the
	// vendor's templates and activates the source (documentGeneration#templates
	// and #activate). Renders nothing for any other kind of source.
	// document-generation-vendor-adapter REQ-DGV-004.
	DocumentGenerationSourcePanel,

	// SourceDetail body widget: the host key an SFTP source's server presents,
	// and pinning it once the administrator checked it with the partner
	// (GET/POST /api/sources/{id}/host-key). Renders nothing for any other
	// kind of source. sources-sftp-adapter REQ-SFTP-001.
	SourceHostKeyPanel,
	// SourceDetail body widget: registers the source's provider app (GitHub is
	// the first template) through POST /api/sources/{id}/app-registration/start,
	// and shows whether the callback connected it. Renders nothing for a source
	// whose template declares no app registration.
	SourceAppRegistrationPanel,
	// ConsumerDetail body widget: the consumer's API keys (generated, shown
	// once with a copy button, last used, revoked) and its pinned client
	// certificates, over /api/consumers/{id}/credentials (administrator only).
	// access-consumer-credentials REQ-CRED-002 to REQ-CRED-004.
	ConsumerCredentialsPanel,
	// SourceDetail body widget for a database source: its declared statements,
	// a test run of a read statement (first page and duration) and the tables
	// and columns (databaseSource#testStatement and #schema). Renders nothing
	// for any other kind of source. sources-database-adapter REQ-DBSF-001.
	DatabaseSourcePanel,

	// SourceDetail body widget: the source's pulls per day and its latest
	// runs, with Run again on a failed one. Reads runSummary#show.
	// connection-run-monitoring REQ-CRUN-002 and REQ-CRUN-003.
	SourceRunSummaryWidget,

	// API product detail widget: request count, error rate and latency, split
	// per consumer and per endpoint, from GET /api/products/{id}/analytics.
	// The first of the ApiProductDetail panels that the declared detail page
	// mounts (integriq#6271). api-product-gateway REQ-APG-007.
	ApiProductAnalyticsWidget,
	// API product detail widget: the endpoints the product bundles, with
	// Remove and a picker that adds existing endpoints. REQ-APG-002.
	ApiProductEndpointsWidget,
	// API product detail widget: the product's event channels with their
	// AsyncAPI link, edit and remove, and a form that adds one. REQ-AAPI-001.
	ApiProductChannelsWidget,
	// API product detail widget: the product's subscriptions with Approve and
	// Reject on pending ones, through the approval gate. REQ-APG-004.
	ApiProductSubscriptionsWidget,
	// API product detail widget: the product's subscription tiers, with
	// Remove and a form that adds a tier. REQ-APG-002.
	ApiProductTiersWidget,

	// LtiToolDetail body widget: the six values a tool's administrator enters
	// at the vendor, each with a copy action. Reads ltiPlatformDetails#show.
	// connectors-lti-platform-launch REQ-LTIL-004.
	LtiPlatformDetails,

	// SourceDetail and EndpointDetail body widget: the CloudEvents receiver URL
	// of the source (or its pattern on an endpoint), with a copy action.
	// cloudevents-receiver task 1.4, REQ-017.
	CloudEventReceiverUrl,

	// The outbound call log (SourceLogs) acts on its calls: a per-row replay
	// through `slots["row-actions"]`, and bulk replay plus firing by hand
	// through `actionsComponent`. The API behind them is CallLogController.
	// outbound-call-delivery-and-replay REQ-OCD-002 and REQ-OCD-003.
	CallLogRowActions,
	// Source logs row detail: says when a record has no body because no
	// investigation window was open (outbound-call-log-investigation-window-page-and-allowlist).
	CallLogDetail,
	CallLogActions,

	// The intake inbox (IntakeMessages) routes a held or failed message again:
	// per row through `slots["row-actions"]`, a selection through
	// `actionsComponent`. messaging-intake-routing-rules REQ-IRE-003.
	IntakeMessageRowActions,
	IntakeMessageActions,
	// The mail inbox (MailMessages) imports a saved .eml or .msg file, offered
	// only to a holder of the mail import right. The intake inbox shows the
	// same action inside IntakeMessageActions. mail-intake REQ-MAIL-002.
	MailImportAction,

	// The Intake routing page wires `form-dialog` to IntakeRuleEditorModal,
	// which owns its submit: it saves through saveRule() so validateRule()
	// refuses a channel without an adapter and a mapping onto a field the case
	// type lacks, and reads the list again through the slot's `refresh`.
	// messaging-intake-routing-rules REQ-IRE-001 and REQ-IRE-002.
	IntakeRuleEditorModal,

	// Slot-override components — referenced by manifest `pages[].slots`
	// keys. The Jobs page wires `form-fields` to JobFormFields so the
	// CnFormDialog inner content renders a Synchronization picker when
	// `jobClass === OCA\Integriq\Service\Job\SynchronizationAction`
	// (per #847). Open follow-up upstream: CnFormDialog has no native
	// per-field `condition`/`visibleWhen` prop — tracked as a ncv issue.
	JobFormFields,

	// The Sources page wires `form-fields` to SourceFormFields: the guided
	// source form (headers, login, query parameters, advanced settings), all
	// written into `configuration`, with the brokered-credential
	// (credentialRef) picker as one of its login methods (integriq#102).
	SourceFormFields,

	// The Source DETAIL page has only a `form-dialog` slot; this wraps the
	// same CnFormDialog + SourceFormFields so its Edit button opens the
	// guided form instead of the full schema form.
	SourceFormDialog,

	// The Endpoints page wires `form-fields` to EndpointFormFields for the
	// fields the schema-driven form cannot express: Register + Schema
	// pickers composing the polymorphic `targetId`, `endpointArray` as a
	// comma-separated list, method/targetType selects (the schema declares both
	// as plain strings, no enum), and a configurations multiselect.
	EndpointFormFields,

	// The Webhooks (event_subscription) page wires `form-fields` to
	// SubscriptionActionFields so the CnFormDialog offers a delivery-action
	// kind picker (Webhook/Synchronization/Job) and an optional custom
	// retry-policy block — neither is a declarative schema widget. See
	// nextcloud-event-hub REQ-008/REQ-009.
	SubscriptionActionFields,

	// The Consumers page wires `form-dialog` to ConsumerEditorModal. Unlike the
	// three below, NOT for width — this one has to own the submit PAYLOAD, which
	// a `form-fields` slot cannot reach (initFormData and buildSubmitPayload both
	// live in CnFormDialog, above the slot). `domains`/`ips` are bare
	// `type: array`, so they resolve to the `tags` widget, and initFormData seeds
	// every tags field to `[]` on create — which ConsumerScopeService::isAllowed()
	// reads as "an allowlist admitting nobody" (it gates on is_array), so every
	// consumer created through the generic dialog would have 403'd all inbound
	// traffic. It also restores authorizationConfiguration, rateLimit and quota:
	// all three are `type: object`, which fieldsFromSchema drops.
	ConsumerEditorModal,

	// The Mappings page wires `form-dialog` — not `form-fields` — to
	// MappingEditorModal, restoring the wide three-column create/edit surface
	// (input JSON | general + transform tabs | live output) the pre-manifest
	// modal had. It has to replace the whole dialog rather than its content:
	// CnIndexPage does not forward `size` to CnFormDialog, so a `form-fields`
	// override can never be wider than NcDialog's `normal`.
	MappingEditorModal,

	// The Synchronizations page wires `form-dialog` to SynchronizationEditorModal
	// for the same reason, restoring the source | transform | target modal the
	// pre-manifest app had. It is a second host for the components
	// SynchronizationDetailPage already uses (SyncConfigWidget,
	// SyncMappingPicker, SyncReferenceList, RuleConditionGroup) — the shared
	// draft/option/conditions logic lives in views/Synchronization/syncDraft.js.
	SynchronizationEditorModal,

	// RuleEditorModal was written for the Rules page's `form-dialog` slot (that
	// page went with the old-pages removal; AddEndpointRuleModal now opens it
	// for "New rule"), for the same reason:
	// it hosts RuleConditionGroup, whose leaf rows lay out field + operator +
	// value and whose operator select alone carries `min-width: 220px`, so the
	// dialog has to be wider than NcDialog's `normal`. It carries
	// conditions, order and the error response, which are all unreachable
	// through the schema-driven form (enum-less
	// `action`/`timing`/`type` strings, a `type: object` conditions property
	// that fieldsFromSchema drops, and a nested `configuration.error.*` path).
	// Per-type parameters beyond `error` stay on RuleDetailPage, which already
	// hosts all 18 views/Rule/actionForms/ components; the shared option lists
	// and conditions round-trip live in views/Rule/ruleDraft.js.
	RuleEditorModal,

	// Custom-page components — referenced by manifest `pages[].component`
	// when `pages[].type === 'custom'`. The 3 bespoke editors below
	// (Mapping #832, Rule #833, Synchronization #834) wrap CnDetailPage
	// with surfaces too rich for schema-driven detail pages — see each
	// component's JSDoc for the per-section rationale.
	MappingDetailPage,
	RuleDetailPage,
	SynchronizationDetailPage,

	// Flow index + detail (custom pages): render the shared CnFlowIndexPage /
	// Dead-letter operations view (custom page): a filtered event_message
	// surface backed by the admin-only /api/events/dead-letter endpoints with
	// per-row + bulk Replay/Discard. See openconnector-dead-letter-replay.
	EventDeliveriesPage,

	// HITL Pending Approvals (custom pages): a filtered approval_request
	// surface backed by the two-layer-authorized /api/approvals endpoints
	// with per-row navigation and approve/reject verbs. Not expressible as a
	// generic CnIndexPage. See hitl-approval-rule-action.
	ApprovalChangeSet,

	// Developer portal widget: the developer's own applications, their
	// subscriptions and keys, read from the developer-group-checked
	// /api/portal routes because a developer holds no register rights. The
	// DeveloperPortal index page mounts it through `afterList`. See
	// access-developer-portal-and-subscriptions.
	DeveloperPortalApplicationsWidget,

	// API product detail body sections that take the product id as a prop
	// (`@objectId` in the manifest): the API design findings with the check
	// and waive actions (gateway-api-design-rules-check), and the product's
	// change notices. ApiProductDetail is a declared detail page since
	// integriq#6271.
	ApiDesignFindingsPanel,
	ProductChangeNotices,

	// Sync-item dead-letter operations view (custom page): a filtered
	// sync_item_dead_letter surface backed by the admin-only
	// /api/sync-dead-letter endpoints with per-row + bulk Replay/Discard.
	// See retry-and-circuit-breaker-policies (REQ-DLR-007..012).
	SyncDeadLetterPage,

	// Merged dead-letter operations surface (custom page): the ONE navigation
	// entry under Operations. Owns the queue switch and delegates to the two
	// components above — the queues stay separate underneath because they are
	// different schemas behind different admin-only endpoints.
	DeadLettersPage,

	// Outbound destinations (connections-declare-data-residency, custom page):
	// every place integriq sends data, the verdict and the EU-only switch.
	EgressDestinationsPage,

	// Migrations index over column_mapping: the form-dialog slot checks a
	// mapping before every save, and the below-header slot picks a migration
	// source and runs the read-only test.
	ColumnMappingEditorModal,
	MigrationTestRunPanel,

	// Source detail circuit-breaker badge (declarative body section on
	// SourceDetail via config.bodyWidgets): shows breaker state + failure
	// count + cooldown countdown with a Reset action. See
	// retry-and-circuit-breaker-policies (REQ-009).
	CircuitBreakerBadge,
	// Source detail investigation window (body section): open a window,
	// see until when bodies are stored, stop early (REQ-OCD-011).
	BodyCaptureWindow,

	// ZGW Notificaties API Abonnementen (custom page): abonnement CRUD
	// backed by the dedicated NotificatiesSubscriberController endpoints
	// (create/update/delete also register/update/delete against the remote
	// Notificaties API and provision/cascade-delete a companion consumer) —
	// not the generic OR object CRUD a CnIndexPage drives. See
	// notificaties-api-subscriber REQ-008.
	NotificatiesAbonnementenPage,

	// Execution trace detail (custom page): step-timeline + dry-run/forced
	// Replay over one execution_trace, backed by the
	// ExecutionTracesController REST surface. The list itself uses the
	// generic `type: logs` CnLogsPage (Traces manifest page) — mirrors the
	// SourceLogs/EndpointLogs/CloudEventLogs precedent — so only the detail
	// view needs a bespoke component. See execution-trace-observability.
	TraceDetailPage,
}

// V2 component registry (ADR-036). Under @conduction/nextcloud-vue@2, CnAppRoot
// resolves a `type:"custom"` page's `component` string against the `registry`
// prop, matching on `kind: 'page'` (CnPageRenderer.resolveCustomComponent with
// requireKind='page'); the legacy `customComponents` string map above is
// deprecated for v2 manifests and no longer drives page rendering — passing it
// alone left CnAppRoot with zero resolvable pages and the shell rendered blank.
//
// Every entry below corresponds 1:1 to a manifest `type:"custom"` page's
// `component` key (10 pages: NotificatiesAbonnementen,
// MappingDetail, RuleDetail, SynchronizationDetail, EventDeliveries, Approvals,
// SyncDeadLetters, FlowDetail, ApprovalDetail, TraceDetail). The `page` kind
// requires no metadata beyond `component`.
//
// The remaining registry-resolved surfaces — row-action HANDLERS (functions),
// the Catalog card (`config.cardComponent`), the CnFormDialog `form-fields`
// slot components, and the CircuitBreakerBadge body section — continue to
// resolve through the legacy `customComponents` default export above:
// CnPageRenderer resolves slot/card/section components and create-overrides by
// name with no `kind` constraint (requireKind=null), so its legacy fallback
// still applies to them. Only `type:"custom"` PAGES need the kind-tagged
// registry, so only they are listed here, plus the widgets an index page
// mounts through `afterList`, which resolves types in this registry alone.
export const registry = {
	NotificatiesAbonnementenPage: {
		kind: 'page',
		component: NotificatiesAbonnementenPage,
	},
	MappingDetailPage: { kind: 'page', component: MappingDetailPage },
	RuleDetailPage: { kind: 'page', component: RuleDetailPage },
	SynchronizationDetailPage: {
		kind: 'page',
		component: SynchronizationDetailPage,
	},
	EventDeliveriesPage: { kind: 'page', component: EventDeliveriesPage },
	// @custom-widget-ratchet exclude replaces the custom page DeveloperPortalPage (integriq#6268), so custom surfaces stay level
	DeveloperPortalApplicationsWidget: {
		kind: 'widget',
		component: DeveloperPortalApplicationsWidget,
		_note: 'A developer holds no register rights, so the applications, their subscriptions, the request-access form and the API keys read the group-checked /api/portal routes; no built-in widget reads those routes or posts the access request.',
	},
	SyncDeadLetterPage: { kind: 'page', component: SyncDeadLetterPage },
	DeadLettersPage: { kind: 'page', component: DeadLettersPage },
	EgressDestinationsPage: { kind: 'page', component: EgressDestinationsPage },
	TraceDetailPage: { kind: 'page', component: TraceDetailPage },
}
