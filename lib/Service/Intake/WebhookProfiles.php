<?php

/**
 * Integriq Webhook Profiles.
 *
 * The signed public webhooks that run on the consumer model, one profile each.
 * Before this change each of them read its trust from an admin-only `source`
 * with RBAC on. Without a session that read returned nothing, so every
 * correctly signed delivery was answered 401 "invalid signature" (proven live
 * on 2026-10-04, see the change's proposal).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Intake;

/**
 * The profile of every webhook on the consumer model.
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) a catalogue: one named factory per webhook, plus the lookups.
 */
final class WebhookProfiles implements WebhookProfilesInterface {

	/**
	 * Every fixed profile, keyed by authorization type.
	 *
	 * @return array<string, WebhookProfile>
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public static function all(): array {
		$profiles = self::fixed();
		foreach (self::INTAKE_CHANNELS as $channelId) {
			$profiles[] = self::intakeChannel(channelId: $channelId);
		}

		$keyed = [];
		foreach ($profiles as $profile) {
			$keyed[$profile->authorizationType] = $profile;
		}

		return $keyed;
	}//end all()

	/**
	 * The profiles of the fixed (non-intake-channel) webhooks.
	 *
	 * @return list<WebhookProfile>
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	private static function fixed(): array {
		return [
			self::peppol(),
			self::notifyNl(),
			self::smsStatus(),
			self::rod(),
			self::oso(),
			self::uwlrEduV(),
			self::verzuimloket(),
			self::iwmoIjw(),
			self::stufZkn(),
			self::githubIssues(),
		];
	}//end fixed()

	/**
	 * The profile of an authorization type, or null when none runs on it.
	 *
	 * @param string $authorizationType The consumer `authorizationType`, any case.
	 *
	 * @return WebhookProfile|null
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public static function byAuthorizationType(string $authorizationType): ?WebhookProfile {
		$type = strtolower($authorizationType);
		if (str_starts_with($type, self::INTAKE_CHANNEL_PREFIX) === true && strlen($type) > strlen(self::INTAKE_CHANNEL_PREFIX)) {
			return self::intakeChannel(channelId: substr($type, strlen(self::INTAKE_CHANNEL_PREFIX)));
		}

		if (str_starts_with($type, self::CLOUDEVENTS_SOURCE_PREFIX) === true && strlen($type) > strlen(self::CLOUDEVENTS_SOURCE_PREFIX)) {
			return self::cloudEventsSource(sourceId: substr($type, strlen(self::CLOUDEVENTS_SOURCE_PREFIX)));
		}

		return (self::all()[$type] ?? null);

	}//end byAuthorizationType()

	/**
	 * The profile of an alert channel, or null when none uses it.
	 *
	 * @param string $channel The channel.
	 *
	 * @return WebhookProfile|null
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public static function byChannel(string $channel): ?WebhookProfile {
		foreach (self::all() as $profile) {
			if ($profile->channel === $channel) {
				return $profile;
			}
		}

		return null;

	}//end byChannel()

	/**
	 * Every fixed profile, keyed by authorization type, for injected callers.
	 *
	 * @return array<string, WebhookProfile>
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public function profiles(): array {
		return self::all();

	}//end profiles()

	/**
	 * The profile of an authorization type, for injected callers.
	 *
	 * @param string $authorizationType The consumer `authorizationType`, any case.
	 *
	 * @return WebhookProfile|null
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public function forAuthorizationType(string $authorizationType): ?WebhookProfile {
		return self::byAuthorizationType(authorizationType: $authorizationType);

	}//end forAuthorizationType()

	/**
	 * The profile of an alert channel, for injected callers.
	 *
	 * @param string $channel The channel.
	 *
	 * @return WebhookProfile|null
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public function forChannel(string $channel): ?WebhookProfile {
		return self::byChannel(channel: $channel);

	}//end forChannel()

	/**
	 * GitHub issue events of the issue-tracker sync.
	 *
	 * GitHub signs the raw body with `X-Hub-Signature-256: sha256=<hex>` (the `github` scheme). The
	 * account reads, creates and updates the cases the sync keeps; the case schema is dossiq's `case`.
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public static function githubIssues(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::GITHUB_ISSUES,
			channel: 'githubissues',
			label: 'GitHub issues',
			schema: 'case',
			requiredActions: ['read', 'create', 'update'],
			defaultHeader: 'X-Hub-Signature-256',
			defaultScheme: 'github'
		);

	}//end githubIssues()

	/**
	 * Peppol access point callbacks.
	 *
	 * Writes on `peppol_transmission` are admin-only; the account holds create and update through
	 * the `peppol-intake` group it joins when it is chosen (INTEGRIQ-FIXES batch 7 part 10, #2145).
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-peppol-inbound-on-the-consumer-model/specs/peppol-access-point-connector/spec.md#requirement-the-inbound-webhook-acts-as-the-peppol-connections-account-req-020
	 */
	public static function peppol(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::PEPPOL,
			channel: 'peppol',
			label: 'Peppol',
			schema: 'peppol_transmission',
			legacySourceType: 'peppol',
			intakeGroup: IntakeGroups::PEPPOL_INTAKE
		);

	}//end peppol()

	/**
	 * NotifyNL delivery status callbacks.
	 *
	 * Writes on `sms_message` are admin-only; the account holds create and update through the
	 * `sms-intake` group it joins when it is chosen (INTEGRIQ-FIXES batch 7 part 12, #2145).
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-notifynl-inbound-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-the-status-callback-acts-as-the-notifynl-connections-account-req-020
	 */
	public static function notifyNl(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::NOTIFYNL,
			channel: 'notifynl',
			label: 'NotifyNL',
			schema: 'sms_message',
			legacySourceType: 'sms',
			intakeGroup: IntakeGroups::SMS_INTAKE
		);

	}//end notifyNl()

	/**
	 * CM.com, MessageBird and Twilio delivery receipts.
	 *
	 * The account finds the SMS source the route token names and updates the
	 * message the receipt reports on, so it needs read and update on
	 * `sms_message`. Read is open to every signed-in account; update comes from
	 * the `sms-intake` group the account joins when it is chosen (INTEGRIQ-FIXES
	 * batch 7 part 12, #2145). The SMS sources are read as the engine.
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public static function smsStatus(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::SMS_STATUS,
			channel: 'smsstatus',
			label: 'SMS delivery receipts',
			schema: 'sms_message',
			requiredActions: ['read', 'update'],
			intakeGroup: IntakeGroups::SMS_INTAKE
		);

	}//end smsStatus()

	/**
	 * ROD retour berichten.
	 *
	 * The account needs no right on `rod_message` (writes are admin-only): the audit rows are integriq's own
	 * and are written with `_rbac: false` (INTEGRIQ-FIXES batch 7 part 5, #2145).
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-rod-retour-on-the-consumer-model/specs/rod-adapter/spec.md#requirement-the-retour-acts-as-the-rod-connections-account-req-020
	 */
	public static function rod(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::ROD,
			channel: 'rod',
			label: 'ROD',
			schema: 'rod_message',
			requiredActions: [],
			legacySourceType: 'rod'
		);

	}//end rod()

	/**
	 * OSO overstapdossiers and retours.
	 *
	 * The account needs no right on `oso_message` (writes are admin-only): the audit rows are integriq's own
	 * and are written with `_rbac: false` (INTEGRIQ-FIXES batch 7 part 5, #2145).
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-oso-inbound-on-the-consumer-model/specs/oso-adapter/spec.md#requirement-the-import-and-the-retour-act-as-the-oso-connections-account-req-020
	 */
	public static function oso(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::OSO,
			channel: 'oso',
			label: 'OSO',
			schema: 'oso_message',
			requiredActions: [],
			legacySourceType: 'oso'
		);

	}//end oso()

	/**
	 * UWLR and Edu-V retours.
	 *
	 * The account needs no right on `uwlr_eduv_message` (writes are admin-only): the audit rows are integriq's own
	 * and are written with `_rbac: false` (INTEGRIQ-FIXES batch 7 part 5, #2145).
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-uwlr-eduv-retour-on-the-consumer-model/specs/uwlr-eduv-adapter/spec.md#requirement-the-retour-acts-as-the-uwlr-and-edu-v-connections-account-req-020
	 */
	public static function uwlrEduV(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::UWLR_EDUV,
			channel: 'uwlreduv',
			label: 'UWLR/Edu-V',
			schema: 'uwlr_eduv_message',
			requiredActions: [],
			legacySourceType: 'uwlr-eduv'
		);

	}//end uwlrEduV()

	/**
	 * Verzuimloket retours.
	 *
	 * The account needs no right on `verzuim_message` (writes are admin-only): the audit rows are integriq's own
	 * and are written with `_rbac: false` (INTEGRIQ-FIXES batch 7 part 5, #2145).
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-verzuimloket-retour-on-the-consumer-model/specs/verzuimloket-adapter/spec.md#requirement-the-retour-acts-as-the-verzuimloket-connections-account-req-020
	 */
	public static function verzuimloket(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::VERZUIMLOKET,
			channel: 'verzuimloket',
			label: 'Verzuimloket',
			schema: 'verzuim_message',
			requiredActions: [],
			legacySourceType: 'verzuimloket'
		);

	}//end verzuimloket()

	/**
	 * iWMO and iJW retourberichten.
	 *
	 * The account needs no right on `iwmo_ijw_message` (writes are admin-only): the audit rows are integriq's own
	 * and are written with `_rbac: false` (INTEGRIQ-FIXES batch 7 part 5, #2145).
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-iwmo-ijw-retour-on-the-consumer-model/specs/iwmo-ijw-adapter/spec.md#requirement-the-retour-acts-as-the-iwmo-and-ijw-connections-account-req-020
	 */
	public static function iwmoIjw(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::IWMO_IJW,
			channel: 'iwmoijw',
			label: 'iWMO/iJW',
			schema: 'iwmo_ijw_message',
			requiredActions: [],
			legacySourceType: 'iwmo-ijw'
		);

	}//end iwmoIjw()

	/**
	 * StUF-ZKN kennisgevingen.
	 *
	 * The account needs no right on `stuf_message` (admin-only): the audit rows are integriq's
	 * own and are written with `_rbac: false`. The zaak and document upserts still run as the
	 * account; one OpenRegister refuses is recorded as a `failed` row and answered with a Fo03
	 * by `StufZknSyncService::receiveInbound()`. A missing connection or account answers 503.
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-stuf-zkn-inbound-on-the-consumer-model/specs/stuf-zkn-bridge/spec.md#requirement-the-inbound-endpoint-acts-as-the-stuf-zkn-connections-account-req-020
	 */
	public static function stufZkn(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::STUF_ZKN,
			channel: 'stufzkn',
			label: 'StUF-ZKN',
			schema: 'stuf_message',
			requiredActions: [],
			legacySourceType: 'stuf-zkn'
		);

	}//end stufZkn()

	/**
	 * One intake channel, or the verdicts channel.
	 *
	 * @param string $channelId The channel id, as in the route and in `source.configuration.channelId`.
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-10-07-intake-channels-on-the-consumer-model/specs/intake-channels/spec.md#requirement-a-channel-acts-as-its-connections-account-req-ic-020
	 * @spec openspec/changes/archive/2026-10-07-intake-message-and-verdict-access-rules/specs/intake-access/spec.md#requirement-intake-messages-and-verdicts-are-open-to-the-intake-account-the-handlers-and-administrators-only-req-iac-002
	 */
	public static function intakeChannel(string $channelId): WebhookProfile {
		$schema = 'intake_message';
		$label = 'Intake channel ' . $channelId;
		$intakeGroup = IntakeGroups::INTAKE_CHANNELS_INTAKE;
		$handlerGroup = IntakeGroups::INTAKE_CHANNELS_HANDLERS;
		if ($channelId === 'verdicts') {
			$schema = 'verdict';
			$label = 'Verdicts';
			$intakeGroup = IntakeGroups::VERDICTS_INTAKE;
			$handlerGroup = IntakeGroups::VERDICTS_HANDLERS;
		}

		return new WebhookProfile(
			authorizationType: self::INTAKE_CHANNEL_PREFIX . $channelId,
			channel: 'intake' . (string)preg_replace('/[^a-z]/', '', strtolower($channelId)),
			label: $label,
			schema: $schema,
			legacySourceType: 'intake-channel',
			legacyChannelId: $channelId,
			intakeGroup: $intakeGroup,
			handlerGroup: $handlerGroup
		);

	}//end intakeChannel()

	/**
	 * The CloudEvents receiver of one source. Each source has its own
	 * connection, so a credential for one source never admits another.
	 *
	 * @param string $sourceId The source id from the receiver URL.
	 *
	 * @return WebhookProfile
	 *
	 * @spec openspec/changes/archive/2026-11-20-cloudevents-receiver/specs/events-cloudevents/spec.md#requirement-outside-systems-shall-send-cloudevents-to-a-receiver-that-checks-and-routes-them-req-017
	 */
	public static function cloudEventsSource(string $sourceId): WebhookProfile {
		return new WebhookProfile(
			authorizationType: self::CLOUDEVENTS_SOURCE_PREFIX . $sourceId,
			channel: 'cloudevents',
			label: 'CloudEvents source ' . $sourceId,
			schema: 'event',
			requiredActions: ['create']
		);

	}//end cloudEventsSource()
}//end class
