<?php

/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

// Resource block intentionally omitted: chain-C deleted every
// index/show/create/update/destroy from the per-schema controllers. CRUD now
// lives at OR's `/api/objects/integriq/{schema}/*`. Re-adding a
// `resources` entry here without restoring the controller methods produces
// auto-routes that 500 on hit — `composer check:routes` enforces this.
// Every unversioned API route is also served under /api/v1/; see ApiPathAliases.
return \OCA\Integriq\Middleware\Support\ApiPathAliases::withVersionedAliases([
	'routes' => [
		// SPA shell entry (root) — UiController serves the Vue app for all section paths.
		// The Dashboard data routes (/api/dashboard/{callstats,jobstats,syncstats}) were
		// deleted in the chain-C OR-cutover: dashboard data now comes from declarative
		// manifest widgets resolved by CnStatsBlockWidget against OR's aggregate endpoint.
		// See openspec/changes/archive/2026-06-14-openconnector-services-direct-or-usage/proposal.md § 2a.

		// Metrics and health
		// First-time setup wizard (ADR-042) - the standard CnSetupWizard contract.
		// access-oauth-and-token-validation (REQ-TOKV-003): the client credentials token endpoint, the key set, and the admin acts behind them.
		['name' => 'oAuthToken#token',           'url' => '/api/oauth/token',                'verb' => 'POST'],
		['name' => 'oAuthToken#jwks',            'url' => '/.well-known/jwks.json',          'verb' => 'GET'],
		// access-oauth-and-token-validation (REQ-TOKV-004): RFC 9728 metadata of a token-protected endpoint.
		['name' => 'wellKnown#protectedResource', 'url' => '/.well-known/oauth-protected-resource/{_path}', 'verb' => 'GET', 'requirements' => ['_path' => '.+']],
		['name' => 'oAuthToken#createIssuerKey', 'url' => '/api/oauth/issuer-key',           'verb' => 'POST'],
		['name' => 'oAuthToken#clientSecret',    'url' => '/api/consumers/{id}/client-secret', 'verb' => 'POST'],
		['name' => 'setup#status',    'url' => '/api/setup/status',            'verb' => 'GET'],
		['name' => 'setup#runAction', 'url' => '/api/setup/action/{actionId}', 'verb' => 'POST', 'requirements' => ['actionId' => '[a-z0-9\\-]+']],
		['name' => 'setup#saveConfig', 'url' => '/api/setup/config',           'verb' => 'POST'],
		['name' => 'metrics#index', 'url' => '/api/metrics', 'verb' => 'GET'],
		['name' => 'health#index', 'url' => '/api/health', 'verb' => 'GET'],
		// The OpenAPI document, public (spec api-contract).
		['name' => 'openApi#show', 'url' => '/api/openapi.json', 'verb' => 'GET'],

		// DSO / Omgevingsloket STAM koppelvlak.
		//
		// Re-enabled once `DSOSignatureVerifierService` implemented real
		// PKIoverheid certificate-chain (RSA) / HMAC shared-secret signature
		// verification — see
		// openspec/changes/archive/2026-07-15-dso-stam-pkioverheid-signature-verification. Every
		// request now MUST carry an `X-DSO-Signature` header that
		// cryptographically verifies before the payload is parsed; the
		// previous string-presence-only placeholder has been removed.
		// The target is `receiveRequest`, not the former `receiveVerzoek`: the
		// method was renamed under the English-code rule and the route name was
		// left pointing at the old one, so the router matched, the reflector
		// found no such method, and every STAM push died as a 500. The URL is
		// unchanged — `verzoeken` there is the DSO/STAM wire path, not code.
		['name' => 'dSO#receiveRequest', 'url' => '/api/dso/stam/verzoeken', 'verb' => 'POST'],

		// dso-connector-adapter: authenticated NC-session read/outbound
		// surface completing the STAM koppelvlak above. There is no case
		// handoff: the case system (dossiq) makes the one case from the
		// mapped dso_verzoek (retire-dso-case-handoff).
		['name' => 'dSO#listVerzoeken', 'url' => '/api/dso/verzoeken', 'verb' => 'GET'],
		['name' => 'dSO#status', 'url' => '/api/dso/verzoeken/{id}', 'verb' => 'GET'],
		['name' => 'dSO#postOutbound', 'url' => '/api/dso/verzoeken/{id}/status', 'verb' => 'POST'],

		// Peppol Access Point connector (openspec/changes/archive/2026-07-12-peppol-access-point-connector).
		// Participant/SMP lookup is an authenticated NC-session call (production
		// binding for shillinq's PeppolTransmissionAdapterInterface::lookupParticipant).
		// Outbound transmission is event-driven (PeppolOutboundConsumer), not a route.
		['name' => 'peppol#participants', 'url' => '/api/peppol/participants/{peppolId}', 'verb' => 'GET', 'requirements' => ['peppolId' => '.+']],
		// Inbound AP delivery callbacks / document notifications — gated by webhook
		// signature (HMAC), not an NC session; see PeppolController::inbound().
		['name' => 'peppol#inbound', 'url' => '/api/peppol/inbound', 'verb' => 'POST'],

		// Directory and group synchronisation
		// (openspec/changes/archive/2026-10-07-directory-and-group-sync). The admin surface below is
		// session- and CSRF-protected; the SCIM endpoints that follow are not,
		// because an identity system carries its own credential rather than a
		// Nextcloud session — the credential check is the auth body of every SCIM
		// route and runs before any account is read.
		['name' => 'directorySync#connections', 'url' => '/api/directory/connections', 'verb' => 'GET'],
		['name' => 'directorySync#run', 'url' => '/api/directory/connections/{id}/run', 'verb' => 'POST'],
		['name' => 'directorySync#runs', 'url' => '/api/directory/runs', 'verb' => 'GET'],

		// Mail intake (openspec/changes/archive/2026-09-28-mail-intake-creates-cases). Importing a
		// saved message and polling a mailbox both write `message` objects that
		// other apps act on, so both sit behind the ADR-023 action matrix
		// (`mail.import`, `mail.poll`), admin-only until an operator broadens it.
		['name' => 'mailIntake#importOptions', 'url' => '/api/mail-intake/import/options', 'verb' => 'GET'],
		['name' => 'mailIntake#import', 'url' => '/api/mail-intake/import', 'verb' => 'POST'],
		['name' => 'mailIntake#poll', 'url' => '/api/mail-intake/sources/{id}/poll', 'verb' => 'POST'],
		// The Outlook add-in (messaging-intake-routing-rules task 6, REQ-IRE-004): the manifest an
		// administrator deploys, the public task pane it points at (the pane signs in through login
		// flow v2 and posts to mailIntake#import), and the mailbox source the pane imports under.
		['name' => 'outlookAddin#manifest', 'url' => '/outlook/manifest.xml', 'verb' => 'GET'],
		['name' => 'outlookAddin#pane', 'url' => '/outlook/pane', 'verb' => 'GET'],
		['name' => 'outlookAddin#getSource', 'url' => '/api/admin/outlook-intake-source', 'verb' => 'GET'],
		['name' => 'outlookAddin#setSource', 'url' => '/api/admin/outlook-intake-source', 'verb' => 'PUT'],
		// The Word and Excel add-in (office-document-intake-pane, REQ-ODI-001): its manifest
		// (admin), the public task pane, and the call the signed-in pane sends the open
		// document with, as an `office-document` intake message the routing rules route.
		['name' => 'officeAddin#manifest', 'url' => '/office/manifest.xml', 'verb' => 'GET'],
		['name' => 'officeAddin#pane', 'url' => '/office/pane', 'verb' => 'GET'],
		['name' => 'officeIntake#send', 'url' => '/api/office-intake/document', 'verb' => 'POST'],

		// Intake channels beyond mail (openspec/changes/archive/2026-12-05-intake-channels-beyond-mail).
		// The inbound leg is public and gated by a webhook signature verified over
		// the raw bytes before the body is read, like peppol#inbound and
		// notifyNl#inbound. The rule save, the reply and the assign are session calls behind
		// the ADR-023 action matrix (`intake.rules`, `intake.reply`, `intake.assign`), because a
		// rule decides what opens a case, a reply leaves the building and an assign
		// puts a citizen's message on a case.
		['name' => 'intakeChannels#inbound', 'url' => '/api/intake/channels/{channel}/inbound', 'verb' => 'POST', 'requirements' => ['channel' => '[a-z0-9\\-]+']],
		['name' => 'intakeChannels#channels', 'url' => '/api/intake/channels', 'verb' => 'GET'],
		// CloudEvents from outside systems (openspec/changes/archive/2026-11-20-cloudevents-receiver).
		// One receiver URL per source, public and gated by that source's webhook
		// signature or credential over the raw bytes before the body is read.
		['name' => 'cloudEventReceiver#receive', 'url' => '/api/cloudevents/sources/{source}', 'verb' => 'POST', 'requirements' => ['source' => '[A-Za-z0-9\\-]+']],
		// Inbound call events from a phone system. #[PublicPage]: a PBX posts
		// here with no Nextcloud session, authenticated by the source's own
		// binding, and every refusal is the same undifferentiated 401.
		['name' => 'cti#events', 'url' => '/api/cti/{sourceId}/events', 'verb' => 'POST', 'requirements' => ['sourceId' => '[A-Za-z0-9\\-]+']],
		// What digital post bindings this instance has, so the source form's
		// provider picker is built from the registry rather than from a list
		// written beside it and left to go stale.
		['name' => 'digitalPostProviders#providers', 'url' => '/api/digital-post/providers', 'verb' => 'GET'],
		// The SMS bindings this instance has, for the provider picker of a source
		// of type sms (messaging-sms-providers-and-notifynl-mail, REQ-SMSP-003).
		['name' => 'smsProviders#providers', 'url' => '/api/sms/providers', 'verb' => 'GET'],
		// A CM.com, MessageBird or Twilio delivery callback (REQ-SMSP-004). Public:
		// the per-source token in the URL and, where the vendor signs, its
		// signature are the check; see SmsStatusController::status().
		['name' => 'smsStatus#status', 'url' => '/api/sms/{provider}/status/{token}', 'verb' => 'POST', 'requirements' => ['provider' => '[a-z]+', 'token' => '[A-Za-z0-9]+']],
		// Test a draft rule against a sample and route held messages again
		// (openspec/changes/messaging-intake-routing-rules D2, D3), behind `intake.rules`.
		['name' => 'intakeChannels#testRule', 'url' => '/api/intake/routing-rules/test', 'verb' => 'POST'],
		// What the signed-in user may do from the inbox, so the Assign and Reply
		// row actions show only to a handler with the right (REQ-IC-021).
		['name' => 'intakeChannels#rights', 'url' => '/api/intake/messages/rights', 'verb' => 'GET'],
		['name' => 'intakeChannels#routeAgainMany', 'url' => '/api/intake/messages/route', 'verb' => 'POST'],
		['name' => 'intakeChannels#routeAgain', 'url' => '/api/intake/messages/{id}/route', 'verb' => 'POST'],
		['name' => 'intakeChannels#saveRule', 'url' => '/api/intake/routing-rules', 'verb' => 'POST'],
		['name' => 'intakeChannels#saveRule', 'url' => '/api/intake/routing-rules/{id}', 'verb' => 'PUT', 'postfix' => 'update'],
		['name' => 'intakeChannels#reply', 'url' => '/api/intake/messages/{id}/reply', 'verb' => 'POST'],
		['name' => 'intakeChannels#assign', 'url' => '/api/intake/messages/{id}/assign', 'verb' => 'POST'],

		// The outbound communication log (openspec/changes/archive/2026-11-26-outbound-communication-log).
		// Listing the log is the declarative page over `outbound_message`; these are
		// the acts on it. Reading a stored body sits behind its own action
		// (`outbound.read-body`), distinct from seeing that a message was sent,
		// because the text of a letter is a different question from the fact of it.
		['name' => 'outboundLog#body', 'url' => '/api/outbound/messages/{id}/body', 'verb' => 'GET'],
		['name' => 'outboundLog#retry', 'url' => '/api/outbound/messages/{id}/retry', 'verb' => 'POST'],
		['name' => 'outboundLog#retry', 'url' => '/api/outbound/messages/retry', 'verb' => 'POST', 'postfix' => 'bulk'],
		['name' => 'outboundLog#forward', 'url' => '/api/outbound/messages/{id}/forward', 'verb' => 'POST'],
		['name' => 'outboundLog#lastContact', 'url' => '/api/outbound/last-contact', 'verb' => 'GET'],
		// One-off and suppressed recipients: the send screen's preview of who receives a message.
		['name' => 'outboundRecipients#preview', 'url' => '/api/outbound/recipients/preview', 'verb' => 'POST'],

		// Sender identity and deliverability
		// (openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability). An
		// identity is the face on an account Nextcloud Mail owns (D12), so these
		// routes read and check identities, take a message back inside its hold
		// window, and let a recipient stop a case's updates. The unsubscribe leg
		// is public and needs no account: the person following it usually has
		// neither, and asking them to make one is asking them to keep receiving
		// the mail instead.
		['name' => 'senderIdentity#index', 'url' => '/api/outbound/identities', 'verb' => 'GET'],
		['name' => 'senderIdentity#checkAlignment', 'url' => '/api/outbound/identities/{id}/alignment', 'verb' => 'POST'],
		['name' => 'senderIdentity#withdraw', 'url' => '/api/outbound/messages/{id}/withdraw', 'verb' => 'POST'],
		['name' => 'senderIdentity#release', 'url' => '/api/outbound/messages/{id}/release', 'verb' => 'POST'],
		['name' => 'senderIdentity#unsubscribe', 'url' => '/unsubscribe/{token}', 'verb' => 'GET', 'requirements' => ['token' => '[A-Za-z0-9\\-_\\.]+']],
		// opt-out-before-send: GET only shows the page, POST writes (also the
		// RFC 8058 one-click), and an SMS carries a short id resolved here.
		['name' => 'senderIdentity#unsubscribeConfirm', 'url' => '/unsubscribe/{token}', 'verb' => 'POST', 'requirements' => ['token' => '[A-Za-z0-9\\-_\\.]+']],
		['name' => 'senderIdentity#shortLink', 'url' => '/u/{shortToken}', 'verb' => 'GET', 'requirements' => ['shortToken' => '[A-Za-z0-9]{10}']],
		// The opt-out list, read from integriq's own table. Administrators only.
		['name' => 'senderIdentity#optOuts', 'url' => '/api/outbound/opt-outs', 'verb' => 'GET'],
		// The opt-out decision log. Administrators only.
		['name' => 'senderIdentity#optOutLog', 'url' => '/api/outbound/opt-out-log', 'verb' => 'GET'],

		// The outbound call log, its replay and the verdicts
		// (openspec/changes/archive/2026-09-28-outbound-call-delivery-and-replay). Reading a call
		// means reading the request and the response it carried, so it sits
		// behind its own action (`call-log.read`) rather than the listing's.
		// Replaying and hand-firing share one action (`call-log.replay`),
		// because they are the same act to the receiver. The verdict leg is
		// public and signature-gated like every other inbound endpoint here.
		['name' => 'callLog#show', 'url' => '/api/calls/{id}', 'verb' => 'GET'],
		['name' => 'callLog#preview', 'url' => '/api/calls/{id}/preview', 'verb' => 'GET'],
		['name' => 'callLog#replay', 'url' => '/api/calls/{id}/replay', 'verb' => 'POST'],
		['name' => 'callLog#replay', 'url' => '/api/calls/replay', 'verb' => 'POST', 'postfix' => 'bulk'],
		['name' => 'callLog#fire', 'url' => '/api/calls/fire', 'verb' => 'POST'],
		['name' => 'verdict#inbound', 'url' => '/api/verdicts/inbound', 'verb' => 'POST'],
		['name' => 'verdict#index', 'url' => '/api/verdicts', 'verb' => 'GET'],

		// A source's 24-hour performance and certificate expiry. Administrators only.
		['name' => 'connectionMonitor#show', 'url' => '/api/connection-monitor', 'verb' => 'GET'],
		// The registration targets an app may use, by slug, title and kind only (form-submission-registration-targets).
		['name' => 'registrationTarget#index', 'url' => '/api/registration-targets', 'verb' => 'GET'],
		// The administrator's dry run of one target: maps a sample hand-over and stops before the first write.
		['name' => 'registrationTarget#test', 'url' => '/api/registration-targets/{slug}/test', 'verb' => 'POST'],
		// Where a record was synchronized from, answered after a read check under OpenRegister's rights.
		['name' => 'recordProvenance#show', 'url' => '/api/provenance', 'verb' => 'GET'],
		// The outside records a core object is linked to, answered after a read check under OpenRegister's rights.
		['name' => 'contractLinks#show', 'url' => '/api/contracts/links/{uuid}', 'verb' => 'GET'],

		// SCIM 2.0 provisioning. `Users` and `Groups` only: a deactivation
		// disables the Nextcloud account and never deletes it, so DELETE on a
		// user is a deprovision, not a removal.
		['name' => 'scim#listUsers', 'url' => '/api/scim/v2/Users', 'verb' => 'GET'],
		['name' => 'scim#createUser', 'url' => '/api/scim/v2/Users', 'verb' => 'POST'],
		['name' => 'scim#getUser', 'url' => '/api/scim/v2/Users/{id}', 'verb' => 'GET'],
		['name' => 'scim#updateUser', 'url' => '/api/scim/v2/Users/{id}', 'verb' => 'PUT'],
		['name' => 'scim#updateUser', 'url' => '/api/scim/v2/Users/{id}', 'verb' => 'PATCH', 'postfix' => 'patch'],
		['name' => 'scim#deleteUser', 'url' => '/api/scim/v2/Users/{id}', 'verb' => 'DELETE'],
		['name' => 'scim#listGroups', 'url' => '/api/scim/v2/Groups', 'verb' => 'GET'],
		['name' => 'scim#updateGroup', 'url' => '/api/scim/v2/Groups/{id}', 'verb' => 'PATCH'],
		['name' => 'scim#updateGroup', 'url' => '/api/scim/v2/Groups/{id}', 'verb' => 'PUT', 'postfix' => 'put'],
		['name' => 'scim#serviceProviderConfig', 'url' => '/api/scim/v2/ServiceProviderConfig', 'verb' => 'GET'],
		['name' => 'scim#resourceTypes', 'url' => '/api/scim/v2/ResourceTypes', 'verb' => 'GET'],
		['name' => 'scim#schemas', 'url' => '/api/scim/v2/Schemas', 'verb' => 'GET'],

		// Live payment providers connector (openspec/changes/archive/2026-07-13-live-payment-providers).
		// Payment creation is an authenticated NC-session call (production binding
		// for shillinq's MolliePaymentAdapterInterface::createPayment, a follow-up
		// change — not built here). The webhook is gated by webhook signature
		// (HMAC), not an NC session; see PaymentsController::webhook() — it never
		// trusts a status claimed in the body and always re-fetches the
		// authoritative status from the provider.
		['name' => 'payments#create', 'url' => '/api/payments', 'verb' => 'POST'],
		['name' => 'payments#webhook', 'url' => '/api/payments/webhook', 'verb' => 'POST'],
		// Payments review (openspec/changes/archive/2026-11-24-messaging-payments-review).
		['name' => 'payments#providers', 'url' => '/api/payments/providers', 'verb' => 'GET'],
		['name' => 'payments#check', 'url' => '/api/payments/providers/check', 'verb' => 'POST'],
		['name' => 'payments#refresh', 'url' => '/api/payments/{id}/refresh', 'verb' => 'POST'],
		// The point-of-sale terminals of a payment source (REQ-LPP-009), for an
		// administrator registering a device; gated by the payments.create action.
		['name' => 'payments#terminals', 'url' => '/api/payments/sources/{slug}/terminals', 'verb' => 'GET'],
		// The log provider's sandbox checkout: opening it settles a log-provider
		// payment as paid and returns the payer (openspec/changes/archive/2026-11-29-payment-sandbox-checkout).
		['name' => 'sandboxCheckout#pay', 'url' => '/sandbox/checkout/{id}', 'verb' => 'GET'],

		// NotifyNL SMS channel connector (openspec/changes/archive/2026-07-13-notifynl-sms-channel).
		// send/status are authenticated NC-session calls (production binding for
		// sibling apps' own local send adapters, e.g. procest) — mirrors
		// peppol#participants. Inbound delivery-status callbacks are gated by
		// webhook signature (HMAC), not an NC session; see NotifyNlController::inbound().
		['name' => 'notifyNl#send', 'url' => '/api/notifynl/messages', 'verb' => 'POST'],
		['name' => 'notifyNl#status', 'url' => '/api/notifynl/messages/{id}', 'verb' => 'GET'],
		['name' => 'notifyNl#inbound', 'url' => '/api/notifynl/inbound', 'verb' => 'POST'],
		// Issue-tracker sync (openspec/changes/issue-tracker-sync): GitHub issue events, gated by the
		// github-issues-webhook consumer's signature (X-Hub-Signature-256), not an NC session.
		['name' => 'issueTrackerWebhook#github', 'url' => '/api/issue-tracker/github/webhook', 'verb' => 'POST'],
		// Jira Cloud webhook deliveries for the Jira and Tempo sync (openspec/changes/jira-tempo-sync, REQ-JTS-008):
		// public, gated by the HMAC signature under the broker-held secret, not an NC session.
		['name' => 'jiraWebhook#receive', 'url' => '/api/jira-tempo-sync/webhook', 'verb' => 'POST'],
		// Tempo Cloud webhook subscriptions (REQ-JTS-016): GET is Tempo's one-time challenge, POST a delivery
		// gated by the HMAC over body + Tempo-Timestamp under the broker-held shared secret.
		['name' => 'tempoWebhook#verify', 'url' => '/api/jira-tempo-sync/tempo-webhook', 'verb' => 'GET'],
		['name' => 'tempoWebhook#receive', 'url' => '/api/jira-tempo-sync/tempo-webhook', 'verb' => 'POST'],
		// Its admin screen (REQ-ITS-009): the configuration and the journal of the last run.
		['name' => 'issueTrackerSettings#show', 'url' => '/api/issue-tracker/settings', 'verb' => 'GET'],
		['name' => 'issueTrackerSettings#update', 'url' => '/api/issue-tracker/settings', 'verb' => 'PUT'],
		// Publish a reviewed case as a new issue (case-publish-to-github, REQ-ITS-010), admin only.
		['name' => 'issueTrackerPublish#publish', 'url' => '/api/issue-tracker/publish', 'verb' => 'POST'],
		// The connection test of a GitHub App connection (openspec/changes/archive/2026-12-20-github-app-connection, REQ-GHA-002). Admin only.
		['name' => 'gitHubAppConnection#test', 'url' => '/api/github-app/connections/test', 'verb' => 'POST'],
		// Disconnect the GitHub App (openspec/changes/github-app-manifest-flow, REQ-GHA-010). Admin only.
		['name' => 'gitHubAppConnection#disconnect', 'url' => '/api/github-app/connection', 'verb' => 'DELETE'],
		// One-click GitHub App creation (openspec/changes/github-app-manifest-flow, REQ-GHA-005..007). Admin only;
		// the two callbacks are where GitHub sends the browser, so they are integriq routes, never the instance root.
		['name' => 'gitHubAppManifest#show', 'url' => '/api/github-app/connection', 'verb' => 'GET'],
		['name' => 'gitHubAppManifest#start', 'url' => '/api/github-app/manifest', 'verb' => 'POST'],
		['name' => 'gitHubAppManifest#callback', 'url' => '/api/github-app/manifest/callback', 'verb' => 'GET'],
		['name' => 'gitHubAppManifest#installed', 'url' => '/api/github-app/manifest/installed', 'verb' => 'GET'],
		['name' => 'gitHubAppManifest#manual', 'url' => '/api/github-app/connections/manual', 'verb' => 'POST'],
		// A NotifyNL e-mail (REQ-SMSP-005), behind the notifynl.email action.
		['name' => 'notifyNl#sendEmail', 'url' => '/api/notifynl/emails', 'verb' => 'POST'],

		// KISS (Klantinteractie Servicesysteem) KCC bridge (openspec/changes/archive/2026-07-14-kiss-kcc-bridge).
		// Push is an authenticated NC-session call (production binding for sibling
		// apps' own local adapters, e.g. procest's ContactMomentService) — mirrors
		// notifyNl#send. The PULL side (KissPullJob) is cron-driven, not a route.
		//
		// The target is `createCustomerContact`, not the former
		// `createKlantcontact`: the method was renamed under the English-code
		// rule and the route name was left behind, so the route resolved to no
		// method and every push died as a 500. The URL keeps `klantcontacten`
		// — that is the KISS wire path, not code.
		['name' => 'kiss#createCustomerContact', 'url' => '/api/kiss/klantcontacten', 'verb' => 'POST'],

		// iWMO/iJW (StUF iStandaarden Wmo 3.0 / Jeugdwet 3.0) bridge
		// (openspec/changes/archive/2026-07-14-iwmo-ijw-adapter). Push is an authenticated NC-session
		// call (production binding for sibling apps' own social-domain case
		// modules) — mirrors kiss#createCustomerContact. The inbound retour
		// receiver is gated by webhook signature (HMAC), not an NC session; see
		// IwmoIjwController::inbound().
		//
		// The target is `createMessage`, not the former `createBericht`: the
		// method was renamed under the English-code rule and the route name was
		// left behind, so the route resolved to no method and every push died as
		// a 500. The URL keeps `berichten` — that is the iWMO/iJW wire path.
		['name' => 'iwmoIjw#createMessage', 'url' => '/api/iwmo-ijw/berichten', 'verb' => 'POST'],
		['name' => 'iwmoIjw#inbound', 'url' => '/api/iwmo-ijw/retour', 'verb' => 'POST'],

		// DUO ROD (Register Onderwijsdeelnemers) adapter
		// (openspec/changes/archive/2026-09-29-integriq-adapter-rod). Push is an authenticated
		// NC-session call (learniq's own `bron-rod` DataExchangeJob) — mirrors
		// iwmoIjw#createMessage. The inbound acknowledgement/retour receiver is
		// gated by webhook signature (HMAC), not an NC session; see
		// RodController::retour().
		['name' => 'rod#berichten', 'url' => '/api/rod/berichten', 'verb' => 'POST'],
		['name' => 'rod#retour', 'url' => '/api/rod/retour', 'verb' => 'POST'],
		// DUO Verzuimloket (VSV-M2M) adapter (openspec/changes/
		// integriq-adapter-verzuimloket). Push is an authenticated NC-session
		// call (learniq's own `leerplicht` DataExchangeJob) — mirrors
		// iwmoIjw#createMessage. The inbound acknowledgement/retour receiver is
		// gated by webhook signature (HMAC), not an NC session; see
		// VerzuimloketController::retour().
		['name' => 'verzuimloket#berichten', 'url' => '/api/verzuimloket/berichten', 'verb' => 'POST'],
		['name' => 'verzuimloket#retour', 'url' => '/api/verzuimloket/retour', 'verb' => 'POST'],
		// OSO (Overstapservice Onderwijs, Kennisnet) adapter (openspec/changes/
		// integriq-adapter-oso). Export is an authenticated NC-session call
		// (learniq's own `oso` DataExchangeJob, already parent-review-gated on
		// learniq's side) — mirrors iwmoIjw#createMessage. The inbound import
		// receiver (Kennisnet delivering an overstapdossier) and the export
		// acknowledgement/retour receiver are both gated by webhook signature
		// (HMAC), not an NC session; see OsoController.
		['name' => 'oso#export', 'url' => '/api/oso/export', 'verb' => 'POST'],
		['name' => 'oso#import', 'url' => '/api/oso/import', 'verb' => 'POST'],
		['name' => 'oso#retour', 'url' => '/api/oso/retour', 'verb' => 'POST'],
		// UWLR / Edu-V / Basispoort / Entree-content adapter (openspec/changes/
		// integriq-adapter-uwlr-eduv). Each of the four sends is an
		// authenticated NC-session call (learniq's own `uwlr`/`edu-v`/
		// `basispoort`/`entree-content` DataExchangeJobs) — mirrors
		// iwmoIjw#createMessage. The shared acknowledgement/retour receiver is
		// gated by webhook signature (HMAC), not an NC session; see
		// UwlrEduVController::retour().
		['name' => 'uwlrEduV#uwlr', 'url' => '/api/uwlr-eduv/uwlr', 'verb' => 'POST'],
		['name' => 'uwlrEduV#eduV', 'url' => '/api/uwlr-eduv/edu-v', 'verb' => 'POST'],
		['name' => 'uwlrEduV#basispoort', 'url' => '/api/uwlr-eduv/basispoort', 'verb' => 'POST'],
		['name' => 'uwlrEduV#entreeContent', 'url' => '/api/uwlr-eduv/entree-content', 'verb' => 'POST'],
		['name' => 'uwlrEduV#retour', 'url' => '/api/uwlr-eduv/retour', 'verb' => 'POST'],
		// Exchange jobs another app owns (learniq-exchange-jobs-native): the
		// read model an app queries for its own jobs, and the two correction
		// actions on a rejection. Each method checks its ADR-023 action
		// (exchange.read / exchange.resubmit / exchange.waive).
		['name' => 'exchange#jobs', 'url' => '/api/exchange/jobs', 'verb' => 'GET'],
		['name' => 'exchange#job', 'url' => '/api/exchange/jobs/{id}', 'verb' => 'GET'],
		['name' => 'exchange#rejections', 'url' => '/api/exchange/rejections', 'verb' => 'GET'],
		['name' => 'exchange#targets', 'url' => '/api/exchange/targets', 'verb' => 'GET'],
		['name' => 'exchange#resubmit', 'url' => '/api/exchange/rejections/{id}/resubmit', 'verb' => 'POST'],
		['name' => 'exchange#waive', 'url' => '/api/exchange/rejections/{id}/waive', 'verb' => 'POST'],

		// StUF-ZKN (StUF-ZKN 3.10, VNG/EGEM) bridge (openspec/changes/
		// stuf-zkn-bridge) — the legacy Dutch municipal SOAP/XML message
		// standard, letting a municipality adopt procest without ripping out
		// its StUF estate first. The inbound SOAP endpoint is gated by webhook
		// signature (HMAC), not an NC session, and always replies with a
		// Bv03/Fo03 StUF body — see StufZknController::inbound(). The outbound
		// push endpoint is an authenticated NC-session call (production
		// binding for sibling apps' own zaak modules) — mirrors
		// iwmoIjw#createMessage.
		['name' => 'stufZkn#inbound', 'url' => '/api/stuf-zkn/inbound', 'verb' => 'POST'],
		['name' => 'stufZkn#outbound', 'url' => '/api/stuf-zkn/kennisgevingen', 'verb' => 'POST'],
		// The asynchronous Bv01/Fo01 a case system sends after processing a ZDS
		// kennisgeving (stuf-zds-case-client); WS-Security of the source is its auth.
		['name' => 'stufZdsConfirmation#receive', 'url' => '/api/stuf-zkn/confirmations', 'verb' => 'POST'],
		// StUF provider requests a case system sends (decision 199: dossiq's provider
		// side moved here). The owning app answers through typed events; WS-Security
		// of the named source is the auth.
		['name' => 'stufProvider#cases', 'url' => '/api/stuf-zkn/provider/{sourceId}/cases', 'verb' => 'POST'],
		['name' => 'stufProvider#persons', 'url' => '/api/stuf-zkn/provider/{sourceId}/persons', 'verb' => 'POST'],

		// FSC (Federatieve Service Connectiviteit) connectivity — the standard
		// that replaced NLX in 2025 (openspec/changes/archive/2026-07-15-fsc-connectivity). Both
		// routes are authenticated NC-session calls (production binding for
		// sibling apps reaching another organisation's published service via
		// the directory + provider seam) — there is no inbound leg (see
		// design.md "Architecture Overview"), so unlike the connectors above
		// there is no signed webhook receiver here.
		['name' => 'fsc#listServices', 'url' => '/api/fsc/services', 'verb' => 'GET'],
		['name' => 'fsc#call', 'url' => '/api/fsc/call', 'verb' => 'POST'],

		// ZGW version-translation shim (openspec/changes/archive/2026-07-15-zgw-version-translation)
		// — translates the fleet's current ZGW shape ("1.0", the shape
		// procest/OpenRegister emit today) to/from VNG's incremental ZGW
		// v1.6 stability line for sibling apps / municipalities on a
		// different ZGW version. Authenticated NC-session call, mirrors
		// fsc#call. See ZgwVersionTranslateController::translate().
		['name' => 'zgwVersionTranslate#translate', 'url' => '/api/zgw-translate', 'verb' => 'POST'],

		// Open Formulieren intake bridge (openspec/changes/archive/2026-07-14-open-formulieren-intake).
		// Inbound submissions are gated by webhook signature (HMAC), not an NC
		// session; see OpenFormulierenController::inbound(). The submit creates
		// its case in the request, so nothing is staged to read or hand off
		// (open-formulieren-submits-into-its-case task 1.4).
		['name' => 'openFormulieren#inbound', 'url' => '/api/open-formulieren/submissions', 'verb' => 'POST'],

		// LTI 1.3 / LTI Advantage adapter (openspec/changes/archive/2026-07-13-lti-13-platform).
		// Dedicated controller (DSOController precedent), not the generic
		// Endpoint pipeline — every route here is called by an external
		// Platform/Tool, never by an NC session; authentication is the
		// protocol itself (signed id_token / RFC 7523 client assertion /
		// previously-issued access token), enforced inside LtiController.
		// Both verbs are the OIDC third-party login initiation. A route name
		// carries no verb, so without a 'postfix' this entry and the POST below
		// register as one name and only the last one survives.
		['name' => 'lti#login', 'url' => '/api/lti/{deployment}/login', 'verb' => 'GET', 'postfix' => 'Get'],
		['name' => 'lti#login', 'url' => '/api/lti/{deployment}/login', 'verb' => 'POST'],
		['name' => 'lti#launch', 'url' => '/api/lti/{deployment}/launch', 'verb' => 'POST'],
		['name' => 'lti#token', 'url' => '/api/lti/token', 'verb' => 'POST'],
		['name' => 'lti#agsScore', 'url' => '/api/lti/{deployment}/ags/lineitems/{lineItemId}/scores', 'verb' => 'POST', 'requirements' => ['lineItemId' => '.+']],
		['name' => 'lti#agsLineItem', 'url' => '/api/lti/{deployment}/ags/lineitems/{lineItemId}', 'verb' => 'GET', 'requirements' => ['lineItemId' => '.+']],
		['name' => 'lti#nrpsMembership', 'url' => '/api/lti/{deployment}/nrps/membership', 'verb' => 'GET'],
		['name' => 'lti#jwks', 'url' => '/.well-known/lti/{registrationType}/{registrationUuid}/jwks.json', 'verb' => 'GET'],
		// Platform authorization endpoint (connectors-lti-platform-launch REQ-LTIL-002): the tool
		// redirects the learner's browser here after the login initiation, by GET or form POST.
		['name' => 'ltiPlatform#authorize', 'url' => '/api/lti/platform/authorize', 'verb' => 'GET'],
		['name' => 'ltiPlatform#authorize', 'url' => '/api/lti/platform/authorize', 'verb' => 'POST', 'postfix' => 'Post'],
		// AGS outbound, Tool role (REQ-LTI-008) — admin-gated, CSRF-protected.
		// Every route above is the PLATFORM role (inbound). Without this one the
		// Tool-role half of REQ-LTI-008 had no caller at all: LtiAgsService::
		// publishScore() was implemented and spec'd done but structurally
		// unreachable (integriq#1192).
		['name' => 'lti#agsPublishScore', 'url' => '/api/lti/{deployment}/ags/publish-score', 'verb' => 'POST'],
		// Tenant-wide key management (Beheer > Authenticatie) — admin-gated, CSRF-protected.
		['name' => 'lti#generateKey', 'url' => '/api/lti/{registrationType}/{registrationUuid}/keys/generate', 'verb' => 'POST'],
		['name' => 'lti#rotateKey', 'url' => '/api/lti/{registrationType}/{registrationUuid}/keys/rotate', 'verb' => 'POST'],
		// Registration trust gate (openspec/changes/archive/2026-07-15-lti-tool-provider-role, REQ-LTI-011) —
		// admin-gated, CSRF-protected. No route for LtiIdentityLinkService/
		// resolveResourceMapping() — both are consumed cross-app via PHP service
		// injection (see LtiController::approve()/suspend() precedent + design.md).
		['name' => 'lti#approve', 'url' => '/api/lti/{registrationType}/{registrationUuid}/approve', 'verb' => 'POST'],
		['name' => 'lti#suspend', 'url' => '/api/lti/{registrationType}/{registrationUuid}/suspend', 'verb' => 'POST'],
		// Platform details for a tool's administrator (connectors-lti-platform-launch
		// REQ-LTIL-004): admin-only, on its own controller.
		['name' => 'ltiPlatformDetails#show', 'url' => '/api/lti/tools/{id}/platform-details', 'verb' => 'GET'],

		// EUDI wallet credential issuance — OpenID4VCI pre-authorized code flow
		// (openspec/changes/archive/2026-07-13-eudi-wallet-credential-issuance). Dedicated controller
		// (DSOController/LtiController precedent), not the generic Endpoint
		// pipeline. Per design.md D-ROUTE these four wallet-facing routes are
		// registered ONLY because their verification is real and tested
		// (EudiCredentialOfferService::exchangeToken()/issueCredential()'s atomic
		// consume-on-read + proof-of-possession checks) — never ahead of it, per
		// the DSOController removed-route precedent this design cites.
		['name' => 'eudiWallet#issuerMetadata', 'url' => '/.well-known/openid-credential-issuer', 'verb' => 'GET'],
		['name' => 'eudiWallet#resolveOffer', 'url' => '/api/eudi/credential-offers/{id}', 'verb' => 'GET'],
		['name' => 'eudiWallet#token', 'url' => '/api/eudi/token', 'verb' => 'POST'],
		['name' => 'eudiWallet#credential', 'url' => '/api/eudi/credential', 'verb' => 'POST'],
		['name' => 'eudiWallet#statusList', 'url' => '/api/eudi/status-lists/{id}', 'verb' => 'GET'],
		// App-facing offer creation + revocation — consumer-gated (REQ-CON-001 +
		// authorization-jwt REQ-001), not an NC session, hence #[PublicPage] too.
		['name' => 'eudiWallet#createOffer', 'url' => '/api/eudi/credential-offers', 'verb' => 'POST'],
		['name' => 'eudiWallet#revoke', 'url' => '/api/eudi/credential-offers/{id}/revoke', 'verb' => 'POST'],
		// Tenant-wide issuer key management (Beheer > Authenticatie) — admin-gated, CSRF-protected.
		['name' => 'eudiIssuerKeyAdmin#status', 'url' => '/api/admin/eudi/keys', 'verb' => 'GET'],
		['name' => 'eudiIssuerKeyAdmin#generateKey', 'url' => '/api/admin/eudi/keys/generate', 'verb' => 'POST'],
		['name' => 'eudiIssuerKeyAdmin#rotateKey', 'url' => '/api/admin/eudi/keys/rotate', 'verb' => 'POST'],

		// PSD2 AIS bank-feed connector (openspec/changes/archive/2026-07-12-psd2-ais-bank-feed-connector).
		// Redirect-based SCA consent flow: connect returns the bank SCA URL, the bank
		// redirects the operator back to callback (GET — no NC request token possible
		// on an external redirect; the in-body pending-requisition validation + action
		// RBAC are the auth body; see Psd2Controller). The scheduled transaction sync
		// is cron-driven (BankfeedSyncJob), not a route.
		['name' => 'psd2#connect', 'url' => '/api/psd2/connect', 'verb' => 'POST'],
		['name' => 'psd2#callback', 'url' => '/api/psd2/callback', 'verb' => 'GET'],
		['name' => 'psd2#discoverAccounts', 'url' => '/api/psd2/connections/{connectionId}/accounts', 'verb' => 'POST'],

		// Corporate card-feed connector (openspec/changes/archive/2026-07-14-corporate-card-feed).
		// enroll discovers a card program's cards and records a cardfeed_account
		// (admin action RBAC — grants access to real card data). The scheduled
		// transaction sync is cron-driven (CardfeedSyncJob), not a route.
		['name' => 'cardfeed#enroll', 'url' => '/api/cardfeed/sources/{sourceSlug}/enroll', 'verb' => 'POST'],

		// Vendor document generation (openspec/changes/archive/2026-09-28-document-generation-vendor-adapter).
		// The operator's half only: read the vendor's own template list for a
		// source, and activate a source that can actually render. Filinq asks
		// for a render through the typed DocumentRenderRequestedEvent, not
		// through a route, so there is no render endpoint here.
		['name' => 'documentGeneration#templates', 'url' => '/api/document-generation/sources/{sourceId}/templates', 'verb' => 'GET'],
		['name' => 'documentGeneration#activate', 'url' => '/api/document-generation/sources/{sourceId}/activate', 'verb' => 'POST'],

		// ZGW Notificaties API subscriber/publisher (openspec/changes/archive/2026-07-15-notificaties-api-subscriber).
		// Abonnement CRUD is authenticated NC-session (action RBAC), dedicated
		// controller — NOT the generic OR object CRUD a CnIndexPage would drive,
		// because create/update/delete must also register/update/delete the
		// abonnement against the remote Notificaties API (design.md File
		// Structure). The callback is gated by consumer-apiKey auth, not an NC
		// session (design.md Decision 1/2) — mirrors PeppolController#inbound.
		['name' => 'notificatiesSubscriber#index', 'url' => '/api/notificaties/abonnementen', 'verb' => 'GET'],
		['name' => 'notificatiesSubscriber#create', 'url' => '/api/notificaties/abonnementen', 'verb' => 'POST'],
		['name' => 'notificatiesSubscriber#update', 'url' => '/api/notificaties/abonnementen/{id}', 'verb' => 'PUT'],
		['name' => 'notificatiesSubscriber#destroy', 'url' => '/api/notificaties/abonnementen/{id}', 'verb' => 'DELETE'],
		['name' => 'notificatiesSubscriber#callback', 'url' => '/api/notificaties/callback/{abonnementId}', 'verb' => 'POST'],

		// The government identity broker's exchange endpoint. A consuming app's
		// SERVER redeems the one-time code it received through the browser
		// redirect, proving who it is with a per-consumer shared secret. No NC
		// session is involved, same shape as the notificaties callback above.
		// Every refusal is one undifferentiated 401
		// (openspec/specs/digid-eherkenning-auth-adapter/spec.md).
		['name' => 'idpBroker#exchange', 'url' => '/api/idp/envelope/exchange', 'verb' => 'POST'],
		// Each organisation's SP / RP, published for its identity provider (portal-idp-broker-config D3).
		['name' => 'idpMetadata#metadata', 'url' => '/api/idp/metadata/{organisation}/{provider}', 'verb' => 'GET'],
		['name' => 'idpMetadata#jwks', 'url' => '/api/idp/jwks/{organisation}/{provider}', 'verb' => 'GET'],
		// Beheer > Authenticatie: the registrations with their readiness, and the Test action (admin only).
		['name' => 'idpRegistration#index', 'url' => '/api/idp/registrations', 'verb' => 'GET'],
		['name' => 'idpRegistration#test', 'url' => '/api/idp/registrations/{id}/test', 'verb' => 'POST'],
		// The browser half of the same login. The start checks the consumer and
		// its registered return address before anything leaves integriq; the
		// callback sends the browser back only to the address kept in the
		// signed state (openspec/changes/archive/2026-09-29-identity-broker-browser-login).
		[
			'name' => 'idpBroker#start', 'url' => '/api/idp/{provider}/start', 'verb' => 'GET',
			'requirements' => ['provider' => 'digid|eherkenning|eidas|yivi'],
		],
		[
			'name' => 'idpBroker#callback', 'url' => '/api/idp/{provider}/callback', 'verb' => 'GET',
			'requirements' => ['provider' => 'digid|eherkenning|eidas|yivi'],
		],
		[
			'name' => 'idpBroker#callback', 'url' => '/api/idp/{provider}/callback', 'verb' => 'POST',
			'requirements' => ['provider' => 'digid|eherkenning|eidas|yivi'], 'postfix' => 'post',
		],

		// Source endpoints
		['name' => 'sources#test', 'url' => '/api/sources/test/{id}', 'verb' => 'POST'],
		['name' => 'sources#logs', 'url' => '/api/sources/logs', 'verb' => 'GET'],
		['name' => 'runSummary#show', 'url' => '/api/sources/{id}/run-summary', 'verb' => 'GET'],
		// connectors-endpoint-workspace-adapters: the sessions or devices the workspace
		// manager behind a source reports, each with the Nextcloud user it maps to. Admin only.
		['name' => 'endpointWorkspace#index', 'url' => '/api/sources/{id}/workspace-entries', 'verb' => 'GET'],
		// sources#statistics route removed — controller method was deleted by the
		// chain-C agent's overreach. Dashboard stats now come from declarative
		// manifest widgets resolving against OR's aggregate endpoint.

		// Circuit breaker manual trip/reset (admin-only, CSRF intact — REQ-009).
		['name' => 'sources#tripCircuitBreaker', 'url' => '/api/sources/{id}/circuit-breaker/trip', 'verb' => 'POST'],
		['name' => 'sources#resetCircuitBreaker', 'url' => '/api/sources/{id}/circuit-breaker/reset', 'verb' => 'POST'],
		// Register, keep or remove the webhook a source declares (source-webhook-registration, REQ-SWH-001).
		['name' => 'sourceWebhook#ensure', 'url' => '/api/sources/{id}/webhook', 'verb' => 'POST'],
		// Create and connect a provider app from a source's registration (provider-app-registration, REQ-PAR-001).
		['name' => 'appRegistration#start', 'url' => '/api/sources/{id}/app-registration/start', 'verb' => 'POST'],
		['name' => 'appRegistration#callback', 'url' => '/api/sources/{id}/app-registration/callback', 'verb' => 'GET'],
		// sources-sftp-adapter: show the host key an SFTP source's server presents, and pin it once confirmed.
		['name' => 'sourceHostKey#show', 'url' => '/api/sources/{id}/host-key', 'verb' => 'GET'],
		['name' => 'sourceHostKey#pin', 'url' => '/api/sources/{id}/host-key', 'verb' => 'POST'],
		// Investigation window: store call bodies for a bounded time (outbound-call-log-investigation-window).
		['name' => 'bodyCapture#open', 'url' => '/api/sources/{id}/body-capture', 'verb' => 'POST'],
		['name' => 'bodyCapture#close', 'url' => '/api/sources/{id}/body-capture', 'verb' => 'DELETE'],
		// access-consumer-credentials: list (no hashes), generate (the key is in this one
		// response only) and revoke one credential. Admin only; there is no read route for a key.
		['name' => 'consumerCredentials#index', 'url' => '/api/consumers/{id}/credentials', 'verb' => 'GET'],
		['name' => 'consumerCredentials#create', 'url' => '/api/consumers/{id}/credentials', 'verb' => 'POST'],
		['name' => 'consumerCredentials#destroy', 'url' => '/api/consumers/{id}/credentials/{credentialId}', 'verb' => 'DELETE'],
		// Database sources (sources-database-adapter): schema discovery and a test run of a declared read statement, admin only.
		['name' => 'databaseSource#schema', 'url' => '/api/sources/{id}/database/schema', 'verb' => 'GET'],
		[
			'name' => 'databaseSource#testStatement',
			'url' => '/api/sources/{id}/database/statements/{name}/test',
			'verb' => 'POST',
			'requirements' => ['name' => '[A-Za-z0-9][A-Za-z0-9_.-]{0,99}'],
		],

		// dashboard-http-datasource: governed, read-only "resolve one value
		// from a configured source" façade for dashboard/widget hosts
		// (openspec/changes/archive/2026-07-23-dashboard-http-datasource). Authenticated NC
		// session; honours the source's own read-authorization (403
		// otherwise); egress is always the stored source, never the caller.
		['name' => 'datasource#resolve', 'url' => '/api/datasource/{sourceId}/resolve', 'verb' => 'POST'],

		// Job endpoints
		['name' => 'jobs#schedulePreview', 'url' => '/api/jobs/schedule-preview', 'verb' => 'POST'],
		// Declared data feeds (gateway-declared-data-feeds): re-read every enabled app's feeds.json on request. Admin only.
		['name' => 'feeds#sync', 'url' => '/api/feeds/sync', 'verb' => 'POST'],
		['name' => 'jobs#run', 'url' => '/api/jobs/run/{id}', 'verb' => 'POST'],
		['name' => 'jobs#test', 'url' => '/api/jobs/test/{id}', 'verb' => 'POST'],
		['name' => 'jobs#logs', 'url' => '/api/jobs/logs', 'verb' => 'GET'],
		// jobs#statistics route removed — controller method was deleted by the
		// chain-C agent's overreach. Stats now come from manifest widgets.

		// Endpoint endpoints
		// endpoints#test route removed — controller method was deleted by agent.
		['name' => 'endpoints#logs', 'url' => '/api/endpoints/logs', 'verb' => 'GET'],
		// gateway-response-cache-and-problem-errors D3: clear one endpoint's response cache (action endpoint.cache.clear).
		['name' => 'endpointResponseCache#clear', 'url' => '/api/endpoints/{id}/cache/clear', 'verb' => 'POST'],
		// endpoints#statistics route removed — controller method was deleted by agent.

		// Synchronization endpoints
		['name' => 'synchronizations#run', 'url' => '/api/synchronizations/{id}/run', 'verb' => 'POST'],
		['name' => 'synchronizations#test', 'url' => '/api/synchronizations/{id}/test', 'verb' => 'POST'],
		['name' => 'synchronizations#resetCursor', 'url' => '/api/synchronizations/{id}/reset-cursor', 'verb' => 'POST'],
		['name' => 'sourceDestroyed#destroyed', 'url' => '/api/synchronizations/{id}/destroyed', 'verb' => 'POST'],
		['name' => 'synchronizations#logs', 'url' => '/api/synchronizations/logs', 'verb' => 'GET'],
		['name' => 'synchronizations#statistics', 'url' => '/api/synchronizations/statistics', 'verb' => 'GET'],
		['name' => 'synchronizations#contracts', 'url' => '/api/synchronizations/contracts/{id}', 'verb' => 'GET'],

		// Tables bridge discovery endpoints (nextcloud-table source/target editor support)
		['name' => 'tablesBridge#status', 'url' => '/api/synchronizations/tables-bridge/status', 'verb' => 'GET'],
		['name' => 'tablesBridge#tables', 'url' => '/api/synchronizations/tables-bridge/tables', 'verb' => 'GET'],
		['name' => 'tablesBridge#columns', 'url' => '/api/synchronizations/tables-bridge/tables/{tableId}/columns', 'verb' => 'GET'],

		// Forms bridge discovery endpoints (nextcloud-form source editor support)
		['name' => 'formsBridge#status', 'url' => '/api/synchronizations/forms-bridge/status', 'verb' => 'GET'],
		['name' => 'formsBridge#forms', 'url' => '/api/synchronizations/forms-bridge/forms', 'verb' => 'GET'],
		['name' => 'formsBridge#questions', 'url' => '/api/synchronizations/forms-bridge/forms/{formId}/questions', 'verb' => 'GET'],

		// Mapping endpoints
		['name' => 'mappings#test', 'url' => '/api/mappings/test', 'verb' => 'POST'],
		// Regression suites (automation-integration-regression-tests): run every
		// test case of a mapping or synchronization and record one run.
		['name' => 'regressionSuite#run', 'url' => '/api/regression-suites/{subjectType}/{subjectId}/run', 'verb' => 'POST'],
		['name' => 'mappings#saveObject', 'url' => '/api/mappings/objects', 'verb' => 'POST'],
		['name' => 'mappings#getObjects', 'url' => '/api/mappings/objects', 'verb' => 'GET'],

		// Running endpoints - allow any path after /api/endpoints/
        // endpoints#preflightedCors was restored with the DSO/CORS runtime fix.
		['name' => 'endpoints#preflightedCors', 'url' => '/api/endpoint/{_path}', 'verb' => 'OPTIONS', 'requirements' => ['_path' => '.+']],
		['name' => 'endpoints#handlePath', 'postfix' => 'read', 'url' => '/api/endpoint/{_path}', 'verb' => 'GET', 'requirements' => ['_path' => '.+']],
		['name' => 'endpoints#handlePath', 'postfix' => 'update', 'url' => '/api/endpoint/{_path}', 'verb' => 'PUT', 'requirements' => ['_path' => '.+']],
		['name' => 'endpoints#handlePath', 'postfix' => 'partialupdate', 'url' => '/api/endpoint/{_path}', 'verb' => 'PATCH', 'requirements' => ['_path' => '.+']],
		['name' => 'endpoints#handlePath', 'postfix' => 'create', 'url' => '/api/endpoint/{_path}', 'verb' => 'POST', 'requirements' => ['_path' => '.+']],
		['name' => 'endpoints#handlePath', 'postfix' => 'destroy', 'url' => '/api/endpoint/{_path}', 'verb' => 'DELETE', 'requirements' => ['_path' => '.+']],

		// Import & Export
		// Import/Export routes deleted in chain-C OR-cutover. OR provides:
		//   POST /api/registers/{id}/import
		//   POST /api/configurations/{id}/import
		//   POST /api/objects/{register}/{schema}/  (single-object create)
		//   GET  /api/registers/{id}/export
		//   GET  /api/objects/{register}/{schema}/export
		//   GET  /api/objects/{register}/{schema}/{id}  (single-object read)
		// Slug-translation per ADR-015 is now a thin SlugTranslatorService decorator.
		// See openspec/changes/archive/2026-06-14-openconnector-services-direct-or-usage/proposal.md § 2a.

		// Event messages
		['name' => 'events#messages', 'url' => '/api/events/{id}/messages', 'verb' => 'GET'],

		// Subscription management
		['name' => 'eventBrokers#index', 'url' => '/api/events/brokers', 'verb' => 'GET'],
		['name' => 'events#subscriptions', 'url' => '/api/events/subscriptions', 'verb' => 'GET'],
		['name' => 'events#subscriptionMessages', 'url' => '/api/events/subscriptions/{subscriptionId}/messages', 'verb' => 'GET'],
		['name' => 'events#subscribe', 'url' => '/api/events/subscriptions', 'verb' => 'POST'],
		['name' => 'events#updateSubscription', 'url' => '/api/events/subscriptions/{subscriptionId}', 'verb' => 'PUT'],
		['name' => 'events#unsubscribe', 'url' => '/api/events/subscriptions/{subscriptionId}', 'verb' => 'DELETE'],

		// Pull-based delivery
		['name' => 'events#pull', 'url' => '/api/events/subscriptions/{subscriptionId}/pull', 'verb' => 'GET'],

		// Webhook signing secret lifecycle (admin-only, CSRF intact)
		['name' => 'events#generateSigningSecret', 'url' => '/api/events/subscriptions/{subscriptionId}/signing-secret', 'verb' => 'POST'],
		['name' => 'events#rotateSigningSecret', 'url' => '/api/events/subscriptions/{subscriptionId}/signing-secret/rotate', 'verb' => 'POST'],

		// Dead-letter queue inspection and replay (admin-only, CSRF intact)
		['name' => 'events#deadLetterIndex', 'url' => '/api/events/dead-letter', 'verb' => 'GET'],
		['name' => 'events#bulkReplay', 'url' => '/api/events/dead-letter/replay', 'verb' => 'POST'],
		['name' => 'events#bulkDiscard', 'url' => '/api/events/dead-letter/discard', 'verb' => 'POST'],
		['name' => 'events#deadLetterShow', 'url' => '/api/events/dead-letter/{id}', 'verb' => 'GET'],
		['name' => 'events#replay', 'url' => '/api/events/dead-letter/{id}/replay', 'verb' => 'POST'],
		['name' => 'events#discard', 'url' => '/api/events/dead-letter/{id}/discard', 'verb' => 'POST'],

		// Sync-item dead-letter queue inspection and replay (admin-only, CSRF
		// intact — REQ-DLR-007..011). Bulk (static) routes registered BEFORE
		// the {id} wildcard, mirroring the events# ordering above.
		['name' => 'syncDeadLetter#index', 'url' => '/api/sync-dead-letter', 'verb' => 'GET'],
		['name' => 'syncDeadLetter#bulkReplay', 'url' => '/api/sync-dead-letter/replay', 'verb' => 'POST'],
		['name' => 'syncDeadLetter#bulkDiscard', 'url' => '/api/sync-dead-letter/discard', 'verb' => 'POST'],
		['name' => 'syncDeadLetter#show', 'url' => '/api/sync-dead-letter/{id}', 'verb' => 'GET'],
		['name' => 'syncDeadLetter#replay', 'url' => '/api/sync-dead-letter/{id}/replay', 'verb' => 'POST'],
		['name' => 'syncDeadLetter#discard', 'url' => '/api/sync-dead-letter/{id}/discard', 'verb' => 'POST'],

		// Logs endpoints (LogsController — synchronization_log schema).
		// Static routes MUST precede the {id} wildcard, the same convention the
		// execution-traces block below states explicitly. They did not: with
		// `logs#show` registered first, `GET /api/logs/statistics` and
		// `GET /api/logs/export` were matched as `show(id: 'statistics')` and
		// `show(id: 'export')` and answered `404 {"error":"Log not found"}`.
		// Both endpoints were unreachable in every deployment.
		['name' => 'logs#index', 'url' => '/api/logs', 'verb' => 'GET'],
		['name' => 'logs#statistics', 'url' => '/api/logs/statistics', 'verb' => 'GET'],
		['name' => 'logs#export', 'url' => '/api/logs/export', 'verb' => 'GET'],
		['name' => 'logs#show', 'url' => '/api/logs/{id}', 'verb' => 'GET'],
		['name' => 'logs#destroy', 'url' => '/api/logs/{id}', 'verb' => 'DELETE'],

		// Execution traces endpoints (ExecutionTracesController — execution_trace
		// schema; execution-trace-observability). Static routes registered
		// before the {id} wildcard.
		['name' => 'executionTraces#index', 'url' => '/api/execution-traces', 'verb' => 'GET'],
		['name' => 'executionTraces#show', 'url' => '/api/execution-traces/{id}', 'verb' => 'GET'],
		['name' => 'executionTraces#replay', 'url' => '/api/execution-traces/{id}/replay', 'verb' => 'POST'],
		// Save one step of a trace as a regression test case (automation-integration-regression-tests).
		['name' => 'regressionSuite#record', 'url' => '/api/execution-traces/{id}/test-case', 'verb' => 'POST'],

		// Logs sub-endpoints on SynchronizationsController
		['name' => 'synchronizations#logsStatistics', 'url' => '/api/synchronizations/logs/statistics', 'verb' => 'GET'],
		['name' => 'synchronizations#logsExport', 'url' => '/api/synchronizations/logs/export', 'verb' => 'GET'],
		['name' => 'synchronizations#deleteLog', 'url' => '/api/synchronizations/logs/{id}', 'verb' => 'DELETE'],

		// Synchronization Contracts endpoints
		['name' => 'synchronizationContracts#statistics', 'url' => '/api/synchronization-contracts/statistics', 'verb' => 'GET'],
		['name' => 'synchronizationContracts#performance', 'url' => '/api/synchronization-contracts/performance', 'verb' => 'GET'],
		['name' => 'synchronizationContracts#export', 'url' => '/api/synchronization-contracts/export', 'verb' => 'GET'],
		['name' => 'synchronizationContracts#activate', 'url' => '/api/synchronization-contracts/{id}/activate', 'verb' => 'POST'],
		['name' => 'synchronizationContracts#deactivate', 'url' => '/api/synchronization-contracts/{id}/deactivate', 'verb' => 'POST'],
		['name' => 'synchronizationContracts#execute', 'url' => '/api/synchronization-contracts/{id}/execute', 'verb' => 'POST'],

		// PDOK Locatieserver proxy endpoints (auth: #[NoAdminRequired])
		['name' => 'pdok#suggestAction', 'url' => '/api/pdok/suggest', 'verb' => 'GET'],
		['name' => 'pdok#lookupAction', 'url' => '/api/pdok/lookup/{id}', 'verb' => 'GET'],
		// Same action with the id as a query parameter (`/lookup?id=`), the form shared PDOK callers already use (#1197).
		['name' => 'pdok#lookupAction', 'url' => '/api/pdok/lookup', 'verb' => 'GET', 'postfix' => 'query'],
		['name' => 'pdok#freeAction', 'url' => '/api/pdok/free', 'verb' => 'GET'],
		['name' => 'pdok#reverseAction', 'url' => '/api/pdok/reverse', 'verb' => 'GET'],

		// HITL approval workflow (openspec/changes/archive/2026-07-15-hitl-approval-rule-action).
		// Auth: #[NoAdminRequired] with in-body two-layer authorization
		// (ADR-023 action matrix + per-request approverGroup membership,
		// see ApprovalsController). Standard NC CSRF protection applies to
		// approve/reject — no #[NoCSRFRequired] (design.md API Design).
		['name' => 'approvals#index', 'url' => '/api/approvals', 'verb' => 'GET'],
		['name' => 'approvals#show', 'url' => '/api/approvals/{id}', 'verb' => 'GET'],
		['name' => 'approvals#approve', 'url' => '/api/approvals/{id}/approve', 'verb' => 'POST'],
		['name' => 'approvals#reject', 'url' => '/api/approvals/{id}/reject', 'verb' => 'POST'],

		// Flow orchestration (openspec/changes/archive/2026-07-15-visual-flow-orchestration). Standard
		// `flow` CRUD goes through OR's generic /api/objects/integriq/flow/*
		// routes (ADR-022) — this is the one bespoke, non-CRUD action.
		['name' => 'flows#run', 'url' => '/api/flows/{id}/run', 'verb' => 'POST'],
		// API Products gateway (openspec/changes/archive/2026-07-15-api-product-gateway). api_product/
		// api_product_subscription CRUD goes through OR's generic object API
		// (design.md API Design); these are the bespoke, non-CRUD actions.
		// Auth: subscribe/analytics are admin-only (default Controller posture, no
		// #[NoAdminRequired] — matches ConsumersController's posture); approve/reject
		// use the same #[NoAdminRequired] + in-body approverGroup authorization as
		// the HITL approvals routes above.
		['name' => 'productSubscriptions#subscribe', 'url' => '/api/products/{productId}/subscriptions', 'verb' => 'POST'],
		['name' => 'productSubscriptions#analytics', 'url' => '/api/products/{productId}/analytics', 'verb' => 'GET'],
		// forms-service-fetch-for-apps (REQ-SF-003): the service fetches an app may call, for a form designer.
		['name' => 'serviceFetch#index', 'url' => '/api/service-fetches', 'verb' => 'GET'],
		// An administrator's test run of one fetch (forms-service-fetch-for-apps, REQ-SF-001).
		['name' => 'serviceFetch#test', 'url' => '/api/service-fetches/{slug}/test', 'verb' => 'POST'],
		['name' => 'productSubscriptions#approve', 'url' => '/api/products/subscriptions/{subscriptionId}/approve', 'verb' => 'POST'],
		['name' => 'productSubscriptions#reject', 'url' => '/api/products/subscriptions/{subscriptionId}/reject', 'verb' => 'POST'],
		// API design rules (gateway-api-design-rules-check): check a product, waive a finding. Admin only.
		['name' => 'apiDesignCheck#check', 'url' => '/api/products/{productId}/design-check', 'verb' => 'POST'],
		['name' => 'apiDesignCheck#waive', 'url' => '/api/products/design-findings/{findingId}/waive', 'verb' => 'POST'],
		// Developer portal (access-developer-portal-and-subscriptions D1-D3): members of
		// the developer group browse public products, create applications they own and
		// request access through the product's approval. The group check and the
		// ownership check run in PortalController; the settings pair is admin only.
		['name' => 'portal#products', 'url' => '/api/portal/products', 'verb' => 'GET'],
		['name' => 'portal#applications', 'url' => '/api/portal/applications', 'verb' => 'GET'],
		['name' => 'portal#createApplication', 'url' => '/api/portal/applications', 'verb' => 'POST'],
		['name' => 'portal#requestAccess', 'url' => '/api/portal/applications/{consumerId}/subscriptions', 'verb' => 'POST'],
		// A developer's own application keys (access-developer-portal-and-subscriptions D4): the developer group and the ownership are checked in the body.
		['name' => 'portalKeys#index', 'url' => '/api/portal/applications/{consumerId}/keys', 'verb' => 'GET'],
		['name' => 'portalKeys#create', 'url' => '/api/portal/applications/{consumerId}/keys', 'verb' => 'POST'],
		['name' => 'portalKeys#destroy', 'url' => '/api/portal/applications/{consumerId}/keys/{credentialId}', 'verb' => 'DELETE'],
		['name' => 'portal#getSettings', 'url' => '/api/admin/developer-portal', 'verb' => 'GET'],
		['name' => 'portal#setSettings', 'url' => '/api/admin/developer-portal', 'verb' => 'PUT'],
		['name' => 'productChannels#asyncapi', 'url' => '/api/products/{productSlug}/asyncapi.json', 'verb' => 'GET'],
		// OpenAPI import and publish (openspec/changes/archive/2026-11-25-gateway-openapi-import-and-publish).
		// /api/openapi.json stays the app's own API contract; the gateway's published
		// document has its own path. Import is admin-only (#[AuthorizedAdminSetting]);
		// both documents are public routes, a private product's checked in the controller.
		['name' => 'openApiImport#preview', 'url' => '/api/openapi/import/preview', 'verb' => 'POST'],
		['name' => 'openApiImport#import', 'url' => '/api/openapi/import', 'verb' => 'POST'],
		['name' => 'gatewayOpenApi#gateway', 'url' => '/api/gateway/openapi.json', 'verb' => 'GET'],
		['name' => 'gatewayOpenApi#product', 'url' => '/api/products/{id}/openapi.json', 'verb' => 'GET'],
		['name' => 'productChannels#pull', 'url' => '/api/products/{productSlug}/channels/{channel}/events', 'verb' => 'GET'],
		['name' => 'productChannels#subscribe', 'url' => '/api/products/{productSlug}/channels/{channel}/subscriptions', 'verb' => 'POST'],
		['name' => 'productChannels#unsubscribe', 'url' => '/api/products/{productSlug}/channels/{channel}/subscriptions/{id}', 'verb' => 'DELETE'],

		// Catalog endpoints (connector-catalog-ui). Listing/search/filter goes
		// through OR's generic /api/objects/integriq/catalog_item (ADR-022);
		// these two are the bespoke, non-CRUD actions.
		// See openspec/changes/archive/2026-07-14-connector-catalog-ui/contract.md
		['name' => 'catalog#status', 'url' => '/api/catalog/items/{id}/status', 'verb' => 'GET'],
		['name' => 'catalog#instantiate', 'url' => '/api/catalog/items/{id}/instantiate', 'verb' => 'POST'],

		// connectors-sharepoint-publication-intake REQ-SPPI-001: the Graph lookups behind
		// the SharePoint to publication setup dialog (sites, libraries, folders).
		['name' => 'sharePointSetup#lookup', 'url' => '/api/sharepoint/lookup', 'verb' => 'GET'],
		// The setup's save: one source, mapping, rule and synchronization from the sharepoint-publications set.
		['name' => 'sharePointSetup#intake', 'url' => '/api/sharepoint/publication-intake', 'verb' => 'POST'],

		// registry-backed-field-source: openregister resolves a property that
		// declares `x-openregister-property-source` through these routes, and the
		// administration screen resyncs a list-shaped provider through the last
		// one. A suggestion is never an answer, so suggest and resolve are two
		// routes rather than one with a flag.
		['name' => 'propertySource#index', 'url' => '/api/property-sources', 'verb' => 'GET'],
		['name' => 'propertySource#suggest', 'url' => '/api/property-sources/{provider}/suggest', 'verb' => 'GET', 'requirements' => ['provider' => '[a-z0-9\\-]+']],
		['name' => 'propertySource#resolve', 'url' => '/api/property-sources/{provider}/resolve', 'verb' => 'GET', 'requirements' => ['provider' => '[a-z0-9\\-]+']],
		['name' => 'propertySource#resync', 'url' => '/api/property-sources/{provider}/resync', 'verb' => 'POST', 'requirements' => ['provider' => '[a-z0-9\\-]+']],

		// records-owned-by-an-external-source: one read answers ownership for a
		// consuming app, so nobody has to open a contract, a synchronisation and a
		// source to render "the registry owns this". The delete is refused here
		// when a source owns the record, and the override is a written statement.
		['name' => 'ownership#show', 'url' => '/api/ownership/{id}', 'verb' => 'GET'],
		['name' => 'ownership#destroy', 'url' => '/api/ownership/{id}', 'verb' => 'DELETE'],
		['name' => 'ownership#validatePolicy', 'url' => '/api/ownership/validate-policy', 'verb' => 'POST'],

		// migration-source-adapters: integriq reads an incumbent system or a
		// delivered file and reports what a migration would bring. It writes
		// nothing: OpenRegister's import engine owns the writing half.
		['name' => 'migrationSources#index', 'url' => '/api/migration-sources', 'verb' => 'GET'],
		['name' => 'migrationSources#preview', 'url' => '/api/migration-sources/preview', 'verb' => 'POST'],
		['name' => 'migrationSources#validateMapping', 'url' => '/api/migration-sources/column-mapping/validate', 'verb' => 'POST'],
		// integriq-adapter-rostering-imports: named-incumbent (ParnasSys, ESIS,
		// Magister, Somtoday) column-mapping presets for the same read-only
		// engine, so an operator picks a preset instead of authoring one.
		['name' => 'migrationSources#presets', 'url' => '/api/migration-sources/column-mapping/presets', 'verb' => 'GET'],

		// statutory-gateways-and-frameworks: which laws this instance reaches,
		// how far it claims to meet each one, where every endpoint sits, and
		// which bridge a call behind a firewall travels over.
		// gateway-graphql-and-streaming-protocols REQ-GQLP-002: a web server or broker asks
		// whether a WebSocket, gRPC or MQTT client may connect. GET for nginx auth_request,
		// which repeats the client's method without a body; POST for a broker plugin.
		['name' => 'gatewayAuthorize#authorize', 'url' => '/api/gateway/authorize', 'verb' => 'GET', 'postfix' => 'get'],
		['name' => 'gatewayAuthorize#authorize', 'url' => '/api/gateway/authorize', 'verb' => 'POST'],
		['name' => 'gateways#index', 'url' => '/api/gateways', 'verb' => 'GET'],
		['name' => 'gateways#overview', 'url' => '/api/gateways/overview', 'verb' => 'GET'],
		['name' => 'gateways#exportOverview', 'url' => '/api/gateways/overview/export', 'verb' => 'GET'],
		['name' => 'gateways#testBinding', 'url' => '/api/gateways/registry-binding/test', 'verb' => 'POST'],
		['name' => 'gateways#bridges', 'url' => '/api/gateways/bridges', 'verb' => 'GET'],
		['name' => 'gateways#revokeBridge', 'url' => '/api/gateways/bridges/{id}/revoke', 'verb' => 'POST'],

		// Connection registry (connection-registry D9): link a source to a
		// declared connection and probe it at once. Listing goes through OR's
		// generic /api/objects/integriq/app_connection (ADR-022).
		['name' => 'connections#link', 'url' => '/api/connections/{id}/link', 'verb' => 'POST'],
		// Check all on an app's settings page: probe that app's linked connections now (connections-check-all-for-an-app).
		['name' => 'connections#probe', 'url' => '/api/connections/probe', 'verb' => 'POST'],

		// Data residency (connections-declare-data-residency): every outbound
		// destination with where it sits, EU-only mode, and an administrator's
		// residency on a source. Admin only, checked in each method.
		['name' => 'egressDestination#index', 'url' => '/api/egress/destinations', 'verb' => 'GET'],
		['name' => 'egressDestination#setEuOnly', 'url' => '/api/egress/eu-only', 'verb' => 'PUT'],
		['name' => 'egressDestination#setSourceResidency', 'url' => '/api/sources/{id}/residency', 'verb' => 'PUT'],

		// Configuration import/export UI endpoints (connector-catalog-ui) — a
		// thin, routed wrapper over the existing, already-tested
		// ConfigurationService::exportConfiguration()/importConfiguration().
		// See openspec/changes/archive/2026-07-14-connector-catalog-ui/contract.md
		['name' => 'configuration#export', 'url' => '/api/configurations/{id}/export', 'verb' => 'POST'],
		// Register connector export — routed trigger for ConfigurationService::exportRegister().
		['name' => 'configuration#exportRegister', 'url' => '/api/registers/{id}/export', 'verb' => 'GET'],
		['name' => 'configuration#previewImport', 'url' => '/api/configurations/import/preview', 'verb' => 'POST'],
		['name' => 'configuration#import', 'url' => '/api/configurations/import', 'verb' => 'POST'],

		// Environments & Promotion (environments-and-promotion). Environment
		// CRUD (environment.manage) plus promotion preview/confirm
		// (environment.promote) — dispatched to the target's own, unmodified
		// /api/configurations/import/preview + /api/configurations/import
		// endpoints via CallService::call() against the environment's sourceRef.
		// See openspec/specs/environments-and-promotion/spec.md
		['name' => 'environment#index', 'url' => '/api/environments', 'verb' => 'GET'],
		['name' => 'environment#create', 'url' => '/api/environments', 'verb' => 'POST'],
		['name' => 'promotion#preview', 'url' => '/api/promotions/preview', 'verb' => 'POST'],
		['name' => 'promotion#confirm', 'url' => '/api/promotions', 'verb' => 'POST'],

		// Settings endpoints
		// - GET /api/settings/stats — replaced by manifest dashboard widgets resolving against OR's aggregate endpoint
		// - GET /api/settings + PUT /api/settings — integriq's log retention (platform-admin-defaults).
		//   OpenRegister's /api/settings/retention reads and writes OpenRegister's own retention,
		//   not the `integriq` / `retention` key, so it cannot stand in for these.
		// - POST /api/settings/rebase — queues RetentionRebaseJob over the log objects.
		// All three are admin-only (AuthorizedAdminSetting).
		['name' => 'settings#index', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'settings#update', 'url' => '/api/settings', 'verb' => 'PUT'],
		['name' => 'settings#rebase', 'url' => '/api/settings/rebase', 'verb' => 'POST'],

		// ADR-023 action-authorization matrix (admin-only via #[AuthorizedAdminSetting])
		// The environment allowlist: what an expression may read out of the
		// process, and who said so. Administrator only, enforced by the
		// #[AuthorizedAdminSetting] attribute AND again in each method body —
		// this list is a code-execution-adjacent surface, so the guard must not
		// live only in an attribute a hand-written route could miss.
		// The VNG Objecten and Objecttypen APIs. Every route is #[PublicPage]
		// and CSRF-free ON PURPOSE: the consumers are other suppliers' systems
		// presenting "Authorization: Token <key>" with no Nextcloud session,
		// which the requirement states outright. ObjectenTokenService is the
		// guard and it runs FIRST on every method — a route here without that
		// call is an unauthenticated read of a register.
		['name' => 'objectenApi#objecttypes',       'url' => '/api/v2/objecttypes', 'verb' => 'GET'],
		['name' => 'objectenApi#objecttype',        'url' => '/api/v2/objecttypes/{uuid}', 'verb' => 'GET', 'requirements' => ['uuid' => '[^/]+']],
		['name' => 'objectenApi#objecttypeVersion', 'url' => '/api/v2/objecttypes/{uuid}/versions/{version}', 'verb' => 'GET', 'requirements' => ['uuid' => '[^/]+', 'version' => '[^/]+']],
		['name' => 'objectenApi#objects',           'url' => '/api/v2/objects', 'verb' => 'GET'],
		['name' => 'objectenApi#search',            'url' => '/api/v2/objects/search', 'verb' => 'POST'],
		['name' => 'objectenApi#createObject',      'url' => '/api/v2/objects', 'verb' => 'POST'],
		['name' => 'objectenApi#object',            'url' => '/api/v2/objects/{uuid}', 'verb' => 'GET', 'requirements' => ['uuid' => '[^/]+']],
		['name' => 'objectenApi#replaceObject',     'url' => '/api/v2/objects/{uuid}', 'verb' => 'PUT', 'requirements' => ['uuid' => '[^/]+']],
		['name' => 'objectenApi#updateObject',      'url' => '/api/v2/objects/{uuid}', 'verb' => 'PATCH', 'requirements' => ['uuid' => '[^/]+']],
		['name' => 'objectenApi#deleteObject',      'url' => '/api/v2/objects/{uuid}', 'verb' => 'DELETE', 'requirements' => ['uuid' => '[^/]+']],
		// zgw-catalogi-served: the VNG Catalogi API 1.3 read half (catalogussen,
		// informatieobjecttypen). #[PublicPage] and CSRF-free like the Objecten
		// routes: CatalogiGate checks the binding, the ZGW JWT and the
		// catalogi.lezen scope before any document type is read. Writes answer 405.
		['name' => 'catalogiApi#catalogussen',          'url' => '/catalogi/api/v1/catalogussen', 'verb' => 'GET'],
		['name' => 'catalogiApi#catalogus',             'url' => '/catalogi/api/v1/catalogussen/{uuid}', 'verb' => 'GET', 'requirements' => ['uuid' => '[^/]+']],
		['name' => 'catalogiApi#informatieobjecttypen', 'url' => '/catalogi/api/v1/informatieobjecttypen', 'verb' => 'GET'],
		['name' => 'catalogiApi#informatieobjecttype',  'url' => '/catalogi/api/v1/informatieobjecttypen/{uuid}', 'verb' => 'GET', 'requirements' => ['uuid' => '[^/]+']],
		['name' => 'catalogiApi#write', 'url' => '/catalogi/api/v1/{resource}', 'verb' => 'POST', 'postfix' => 'create', 'requirements' => ['resource' => 'catalogussen|informatieobjecttypen']],
		['name' => 'catalogiApi#write', 'url' => '/catalogi/api/v1/{resource}/{uuid}', 'verb' => 'PUT', 'postfix' => 'replace', 'requirements' => ['resource' => 'catalogussen|informatieobjecttypen', 'uuid' => '[^/]+']],
		['name' => 'catalogiApi#write', 'url' => '/catalogi/api/v1/{resource}/{uuid}', 'verb' => 'PATCH', 'postfix' => 'update', 'requirements' => ['resource' => 'catalogussen|informatieobjecttypen', 'uuid' => '[^/]+']],
		['name' => 'catalogiApi#write', 'url' => '/catalogi/api/v1/{resource}/{uuid}', 'verb' => 'DELETE', 'postfix' => 'delete', 'requirements' => ['resource' => 'catalogussen|informatieobjecttypen', 'uuid' => '[^/]+']],
		// Change klantcontacten-served: the VNG Klantinteracties klantcontacten read half, from the
		// apps that hold contact moments (CustomerContactsQueryEvent). A signed-in account only.
		['name' => 'customerInteractionsApi#customerContacts', 'url' => '/klantinteracties/api/v1/klantcontacten', 'verb' => 'GET'],
		[
			'name'         => 'customerInteractionsApi#customerContact',
			'url'          => '/klantinteracties/api/v1/klantcontacten/{uuid}',
			'verb'         => 'GET',
			'requirements' => ['uuid' => '[^/]+'],
		],
		// The Woo starter set, administrator only (AuthorizedAdminSetting and a check in the method).
		['name' => 'catalogiAdmin#wooStarterSet', 'url' => '/api/catalogi/woo-starter-set', 'verb' => 'POST'],
		['name' => 'expressionSource#index',  'url' => '/api/admin/expression-sources', 'verb' => 'GET'],
		['name' => 'expressionSource#add',    'url' => '/api/admin/expression-sources/env', 'verb' => 'POST'],
		['name' => 'expressionSource#remove', 'url' => '/api/admin/expression-sources/env/{key}', 'verb' => 'DELETE', 'requirements' => ['key' => '[^/]+']],
		// The lookup allowlist (mapping-formats-and-lookups): admin only.
		['name' => 'mappingLookup#index',  'url' => '/api/admin/mapping-lookups', 'verb' => 'GET'],
		['name' => 'mappingLookup#add',    'url' => '/api/admin/mapping-lookups', 'verb' => 'POST'],
		['name' => 'mappingLookup#remove', 'url' => '/api/admin/mapping-lookups/{register}/{schema}', 'verb' => 'DELETE', 'requirements' => ['register' => '[^/]+', 'schema' => '[^/]+']],
		['name' => 'actionMatrix#getMatrix', 'url' => '/api/admin/action-matrix', 'verb' => 'GET'],
		['name' => 'actionMatrix#setMatrix', 'url' => '/api/admin/action-matrix', 'verb' => 'PUT'],

		// DSO STAM PKIoverheid signing configuration (admin-only via #[AuthorizedAdminSetting])
		['name' => 'dsoPkiSettings#getConfig', 'url' => '/api/admin/dso-pki-config', 'verb' => 'GET'],
		['name' => 'dsoPkiSettings#setConfig', 'url' => '/api/admin/dso-pki-config', 'verb' => 'PUT'],
		// Open Formulieren connection (openformulieren-intake-through-an-integriq-connection), admin-only via #[AuthorizedAdminSetting].
		['name' => 'openFormulierenSettings#getConfig', 'url' => '/api/admin/open-formulieren-connection', 'verb' => 'GET'],
		['name' => 'openFormulierenSettings#setConfig', 'url' => '/api/admin/open-formulieren-connection', 'verb' => 'PUT'],
		// public-webhooks-on-the-consumer-model: one consumer and account per signed public webhook.
		['name' => 'webhookConnectionsSettings#getConfig', 'url' => '/api/admin/webhook-connections', 'verb' => 'GET'],
		['name' => 'webhookConnectionsSettings#setConfig', 'url' => '/api/admin/webhook-connections/{authorizationType}', 'verb' => 'PUT'],
		['name' => 'digitalPostAccountSettings#getConfig', 'url' => '/api/admin/digital-post-account', 'verb' => 'GET'],
		['name' => 'digitalPostAccountSettings#setConfig', 'url' => '/api/admin/digital-post-account', 'verb' => 'PUT'],
		// berichtenbox-client: one MijnOverheid Berichtenbox source per organisation, certificate stored encrypted. Admin-only via #[AuthorizedAdminSetting].
		['name' => 'berichtenboxSettings#getConfig', 'url' => '/api/admin/berichtenbox/{slug}', 'verb' => 'GET'],
		['name' => 'berichtenboxSettings#setConfig', 'url' => '/api/admin/berichtenbox/{slug}', 'verb' => 'PUT'],
		['name' => 'connectionAlertSettings#getConfig', 'url' => '/api/admin/connection-alert-group', 'verb' => 'GET'],
		['name' => 'connectionAlertSettings#setConfig', 'url' => '/api/admin/connection-alert-group', 'verb' => 'PUT'],
		// Field names an administrator adds to the personal data masked in logged bodies (call-log-personal-data-masking REQ-PDM-001). Admin-only via #[AuthorizedAdminSetting].
		['name' => 'personalDataSettings#getConfig', 'url' => '/api/admin/personal-data-fields', 'verb' => 'GET'],
		['name' => 'personalDataSettings#setConfig', 'url' => '/api/admin/personal-data-fields', 'verb' => 'PUT'],
		// OpenTelemetry trace export settings (observability-opentelemetry-export REQ-OTEL-005).
		['name' => 'otelSettings#getConfig', 'url' => '/api/admin/otel', 'verb' => 'GET'],
		['name' => 'otelSettings#setConfig', 'url' => '/api/admin/otel', 'verb' => 'PUT'],
		// Error sink settings (observability-opentelemetry-export-errors-and-app-spans REQ-OTEL-008).
		['name' => 'errorSinkSettings#getConfig', 'url' => '/api/admin/errorsink', 'verb' => 'GET'],
		['name' => 'errorSinkSettings#setConfig', 'url' => '/api/admin/errorsink', 'verb' => 'PUT'],
		// DSO activities that no dso_activity_mapping row maps (admin-only via #[AuthorizedAdminSetting])
		['name' => 'dsoActivityMapping#unmapped', 'url' => '/api/admin/dso-activities/unmapped', 'verb' => 'GET'],
		// Every DSO activity row with its last arrival, then the unmapped ones (admin only)
		['name' => 'dsoActivityMapping#overview', 'url' => '/api/admin/dso-activities', 'verb' => 'GET'],
		// Packaged ZGW consumer sets (zgw-connectors-for-dossiq): list, and install against a register/schema.
		['name' => 'zgwSets#index',   'url' => '/api/zgw-sets', 'verb' => 'GET'],
		['name' => 'zgwSets#install', 'url' => '/api/zgw-sets/{slug}/install', 'verb' => 'POST', 'requirements' => ['slug' => 'zgw-[a-z]+']],

		// Generic per-user preferences (used by shared nextcloud-vue widgets, e.g. CnSupportDialog) —
		// served by OpenRegister's AppHost GenericPreferencesController (ADR-040). The engine generic is
		// bound under the standard `OCA\Integriq\Controller\GenericPreferencesController` service key
		// in lib/AppInfo/Application.php (appName=integriq, so the `pref_` user-value namespace stays
		// scoped to this app). The route name MUST resolve to that key: NC's App::main only prepends the
		// `OCA\<App>\Controller\` namespace when the built controller name does NOT already contain
		// `\Controller\`, so a namespaced route name like `AppHost\Controller\GenericPreferences` is looked
		// up verbatim, fails the container lookup, and NC then reads its second path segment ("Controller")
		// as an app id — throwing HintException "App controller is not enabled" (HTTP 503) on every call.
		// A plain `genericPreferences` name builds `GenericPreferencesController`, gets the standard
		// namespace prefix, and resolves the service. URLs + JSON contract unchanged.
		['name' => 'genericPreferences#getPreference', 'url' => '/api/preferences/{key}', 'verb' => 'GET'],
		['name' => 'genericPreferences#setPreference', 'url' => '/api/preferences/{key}', 'verb' => 'PUT'],

		// UI page routes for SPA deep links
		// The 'postfix' goes on THIS entry, not on the catch-all further down.
		// Both name the same controller action, so one of the two had to be
		// renamed, and the catch-all is the one that already answers to
		// 'integriq.ui.dashboard': info.xml navigation and
		// Flow\SynchronizationLogActions both resolve that name, and the latter
		// passes ['path' => ''], which only the catch-all takes as a path
		// segment rather than as a query string.
		['name' => 'ui#dashboard', 'url' => '/', 'verb' => 'GET', 'postfix' => 'Index'],
		['name' => 'ui#sources', 'url' => '/sources', 'verb' => 'GET'],
		['name' => 'ui#sourcesLogs', 'url' => '/sources/logs', 'verb' => 'GET'],
		['name' => 'ui#endpoints', 'url' => '/endpoints', 'verb' => 'GET'],
		['name' => 'ui#endpointsLogs', 'url' => '/endpoints/logs', 'verb' => 'GET'],
		['name' => 'ui#endpointsId', 'url' => '/endpoints/{id}', 'verb' => 'GET'],
		['name' => 'ui#consumers', 'url' => '/consumers', 'verb' => 'GET'],
		['name' => 'ui#consumersId', 'url' => '/consumers/{id}', 'verb' => 'GET'],
		['name' => 'ui#webhooks', 'url' => '/webhooks', 'verb' => 'GET'],
		['name' => 'ui#jobs', 'url' => '/jobs', 'verb' => 'GET'],
		['name' => 'ui#jobsLogs', 'url' => '/jobs/logs', 'verb' => 'GET'],
		['name' => 'ui#mappings', 'url' => '/mappings', 'verb' => 'GET'],
		['name' => 'ui#mappingsId', 'url' => '/mappings/{id}', 'verb' => 'GET'],
		['name' => 'ui#rules', 'url' => '/rules', 'verb' => 'GET'],
		['name' => 'ui#rulesId', 'url' => '/rules/{id}', 'verb' => 'GET'],
		['name' => 'ui#synchronizations', 'url' => '/synchronizations', 'verb' => 'GET'],
		['name' => 'ui#synchronizationsContracts', 'url' => '/synchronizations/contracts', 'verb' => 'GET'],
		['name' => 'ui#synchronizationsLogs', 'url' => '/synchronizations/logs', 'verb' => 'GET'],
		['name' => 'ui#cloudEvents', 'url' => '/cloud-events', 'verb' => 'GET'],
		['name' => 'ui#cloudEventsEvents', 'url' => '/cloud-events/events', 'verb' => 'GET'],
		['name' => 'ui#cloudEventsEventsId', 'url' => '/cloud-events/events/{id}', 'verb' => 'GET'],
		['name' => 'ui#cloudEventsLogs', 'url' => '/cloud-events/logs', 'verb' => 'GET'],
		['name' => 'ui#approvals', 'url' => '/approvals', 'verb' => 'GET'],
		['name' => 'ui#approvalsId', 'url' => '/approvals/{id}', 'verb' => 'GET'],
		['name' => 'ui#products', 'url' => '/products', 'verb' => 'GET'],
		['name' => 'ui#productsId', 'url' => '/products/{id}', 'verb' => 'GET'],
		['name' => 'ui#catalog', 'url' => '/catalog', 'verb' => 'GET'],
		// SPA catch-all — serves the Vue app for any frontend route (history mode routing)
		// Catch-all SPA route: serve the Vue app for any sub-path that no specific ui#* route handles.
		// Replaces the deleted dashboard#page catch-all in the chain-C cutover.
		// MUST exclude /api/* so deleted API routes return 404, not the SPA shell.
		// Regex is `.*` (not `.+`) so the empty-path case (`/apps/integriq/`) also
		// resolves to the Dashboard — the duplicate `ui#dashboard` controller#method name
		// with the line-112 `/` route triggers NC's last-wins binding, which means the
		// catch-all is the one that actually serves `/` at runtime.
		['name' => 'ui#dashboard', 'url' => '/{path}', 'verb' => 'GET', 'requirements' => ['path' => '(?!api(/|$)).*'], 'defaults' => ['path' => '']],
	],
]);
