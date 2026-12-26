<?php

/**
 * Integriq SMS Dispatch Service.
 *
 * Core of the notifynl-sms-channel: resolves the configured SMS source +
 * provider binding, validates the recipient to E.164, drives an outbound send
 * through the resolved {@see \OCA\Integriq\Service\Sms\SmsProviderInterface}
 * binding, and persists the `sms_message` lifecycle record
 * (queued -> sent -> delivered|failed) — updated either by polling
 * ({@see pollStatus()}) or by a verified inbound provider callback
 * ({@see handleStatusCallback()}). Mirrors PeppolTransmissionService /
 * BankfeedSyncService: NotifyNlController stays a thin HTTP/auth shell.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/notifynl-sms-channel/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use OCA\Integriq\Exception\SmsProviderException;
use OCA\Integriq\Outbound\OutboundSendGateInterface;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Security\ActiveSourceLookup;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\Integriq\Service\Sms\DeliveryResult;
use OCA\Integriq\Service\Sms\LogSmsProvider;
use OCA\Integriq\Service\Sms\PhoneNumberValidator;
use OCA\Integriq\Service\Sms\RestNotifyNlProvider;
use OCA\Integriq\Service\Sms\SmsProviderInterface;
use OCA\Integriq\Service\Sms\SmsProviderRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Drives SMS send, delivery-status polling, and inbound callback handling.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.StaticAccess)           -- PhoneNumberValidator is a deliberately pure,
 * dependency-free static helper (REQ-005); injecting it as a service would add DI ceremony
 * around a function with no state or side effects.
 *
 * @spec openspec/specs/notifynl-sms-channel/spec.md
 */
class SmsDispatchService implements SmsDispatchServiceInterface {

	/**
	 * OpenRegister register slug holding SMS sources and messages.
	 *
	 * @var string
	 */
	public const REGISTER = 'integriq';

	/**
	 * OR schema slug for an SMS source.
	 *
	 * @var string
	 */
	public const SCHEMA_SOURCE = 'source';

	/**
	 * OR schema slug for an `sms_message` record.
	 *
	 * @var string
	 */
	public const SCHEMA_MESSAGE = 'sms_message';


	/**
	 * CloudEvent type emitted on every message status change.
	 *
	 * @var string
	 */
	public const EVENT_TYPE_DELIVERY_STATUS = 'nl.conduction.sms.delivery.status';

	/**
	 * How many messages with one provider message id a status callback looks through for its source's.
	 *
	 * @var int
	 */
	private const CALLBACK_MATCH_LIMIT = 20;


	/**
	 * Every SMS binding by provider id.
	 *
	 * @var SmsProviderRegistry
	 */
	private readonly SmsProviderRegistry $providers;

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService OR object service for source/message persistence.
	 * @param LogSmsProvider $logProvider The sandbox provider binding.
	 * @param RestNotifyNlProvider $notifyNlProvider The NotifyNL REST provider binding.
	 * @param CloudEventEmitterInterface $eventService Emits delivery-status CloudEvents.
	 * @param IL10N $l The localization service.
	 * @param LoggerInterface $logger Logger for non-fatal diagnostics.
	 * @param RawSourceResolver $rawSourceResolver Re-resolves the located source raw (ocon#242).
	 * @param OutboundSendGateInterface $gate Asks the opt-out list, adds the unsubscribe text, keeps the log row.
	 * @param SmsProviderRegistry|null $providers Every SMS binding by provider id; log and NotifyNL only when not given.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly LogSmsProvider $logProvider,
		private readonly RestNotifyNlProvider $notifyNlProvider,
		private readonly CloudEventEmitterInterface $eventService,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly RawSourceResolver $rawSourceResolver,
		private readonly OutboundSendGateInterface $gate,
		?SmsProviderRegistry $providers = null,
	) {
		$this->providers = ($providers ?? new SmsProviderRegistry(logProvider: $logProvider, notifyNl: $notifyNlProvider));

	}//end __construct()

	/**
	 * Validate and send one SMS message: validates the recipient to E.164, dispatches
	 * through the configured provider, and persists the resulting `sms_message` record.
	 *
	 * @param string $to The raw recipient phone number (normalised to E.164 before dispatch).
	 * @param string $body Free-text body (audit context — template providers ignore it for the wire
	 *                     call).
	 * @param array $options Provider-specific send options (e.g. `templateId`, `personalisation`), plus
	 *                       `category` (default `service`) and `caseRef` for the opt-out decision, and
	 *                       `sourceSlug` to name the SMS source that sends (default: the first enabled one).
	 * @param string|null $sourceApp Slug of the producing app (e.g. `procest`), stored for audit.
	 * @param string|null $objectUri Optional reference to the producing app's own object.
	 *
	 * @return ObjectEntity The created `sms_message` record.
	 *
	 * @throws SmsProviderException When the recipient is not a valid phone number, no active SMS source is
	 *                              configured, the named source is not an enabled SMS source (error code
	 *                              `unknown-source`), the opt-out list refuses the send (error code `opted-out`,
	 *                              `no-consent` or `authority-unavailable`), or the provider rejects/cannot
	 *                              reach the request.
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
	 */
	public function sendMessage(
		string $to,
		string $body,
		array $options = [],
		?string $sourceApp = null,
		?string $objectUri = null,
	): ObjectEntity {
		$sourceSlug = self::requestedSource(options: $options);
		unset($options['sourceSlug']);

		$source = $this->resolveSource(sourceSlug: $sourceSlug);
		$configuration = self::configurationOf(source: $source);
		$send = $this->gatedSend(
			send: [
				'address' => $this->normaliseRecipient(to: $to, configuration: $configuration),
				'body' => $body,
				'options' => $options,
				'sourceApp' => $sourceApp,
				'objectUri' => $objectUri,
			]
		);

		return $this->deliver(
			send: $send,
			context: ['configuration' => $configuration, 'sourceSlug' => (string)($source->getObject()['slug'] ?? ($sourceSlug ?? ''))]
		);
	}//end sendMessage()

	/**
	 * Hand a gated send to the source's provider: log row, queued record, attempt, settled log row.
	 *
	 * @param array<string,mixed> $send    The gated send: address, body, options, gateOptions and decision.
	 * @param array<string,mixed> $context The source's configuration and the sourceSlug.
	 *
	 * @return ObjectEntity The message after the send attempt.
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
	 */
	private function deliver(array $send, array $context): ObjectEntity {
		$configuration = $context['configuration'];
		$provider = $this->resolveProvider(configuration: $configuration);
		$record = ['sourceApp' => ($send['sourceApp'] ?? ''), 'provider' => $provider->getProviderId(), 'sourceSlug' => $context['sourceSlug']];
		$opened = $this->openSend(send: $send, record: $record);

		$sent = $this->attemptSend(
			message: $opened['message'],
			provider: $provider,
			configuration: $configuration,
			send: ['to' => $send['address'], 'body' => $send['body'], 'options' => $send['options']]
		);
		$this->settleLogRow(sent: $sent, logRow: $opened['logRow'], address: $send['address']);

		return $sent;
	}//end deliver()

	/**
	 * Ask the opt-out list, then compose the body and options the provider gets.
	 *
	 * @param array<string,mixed> $send The E.164 address, the caller's body and options (without sourceSlug),
	 *                                  the calling app and the object uri.
	 *
	 * @return array<string,mixed> The same send with the composed body and options, the gate options
	 *                             (caseRef, sourceApp, correlationId) and the gate decision.
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
	 */
	private function gatedSend(array $send): array {
		$options = $send['options'];
		$gateOptions = self::gateOptionsOf(send: $send);
		$decision = $this->askOptOutList(
			address: $send['address'],
			category: (string)($options['category'] ?? 'service'),
			gateOptions: $gateOptions
		);

		$composed = $this->gate->compose(body: $send['body'], decision: $decision, channel: 'sms', caseRef: $gateOptions['caseRef']);
		$options = self::withUnsubscribeText(options: $options, decision: $decision);
		unset($options['category'], $options['caseRef']);

		return array_merge($send, ['body' => $composed['body'], 'options' => $options, 'gateOptions' => $gateOptions, 'decision' => $decision]);
	}//end gatedSend()

	/**
	 * The options the opt-out gate records for a send: the case reference, the calling app and the object uri.
	 *
	 * @param array<string,mixed> $send The send: options, sourceApp and objectUri.
	 *
	 * @return array{caseRef:string,sourceApp:mixed,correlationId:mixed} The gate options.
	 */
	private static function gateOptionsOf(array $send): array {
		return [
			'caseRef' => (string)($send['options']['caseRef'] ?? ''),
			'sourceApp' => ($send['sourceApp'] ?? 'integriq'),
			'correlationId' => ($send['objectUri'] ?? ''),
		];
	}//end gateOptionsOf()

	/**
	 * Open the outbound log row and save the queued `sms_message` record.
	 *
	 * @param array<string,mixed>  $send   The gated send: address, body, options, gateOptions and decision.
	 * @param array<string,string> $record The message's sourceApp, provider and sourceSlug.
	 *
	 * @return array{logRow:string|null,message:ObjectEntity} The log row's uuid and the queued message.
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 */
	private function openSend(array $send, array $record): array {
		$gateOptions = $send['gateOptions'];
		$logRow = $this->gate->open(
			channel: 'sms',
			subjectRef: $gateOptions['correlationId'],
			send: ['subject' => '', 'body' => $send['body'], 'address' => $send['address'], 'decision' => $send['decision']],
			options: $gateOptions
		);
		$message = $this->queueMessage(record: self::queuedRecord(send: $send, record: $record));

		return ['logRow' => $logRow, 'message' => $message];
	}//end openSend()

	/**
	 * The queued `sms_message` record for a gated send.
	 *
	 * @param array<string,mixed>  $send   The gated send: address, options and gateOptions.
	 * @param array<string,string> $record The message's sourceApp, provider and sourceSlug.
	 *
	 * @return array<string,mixed> The record to save.
	 */
	private static function queuedRecord(array $send, array $record): array {
		return array_merge(
			$record,
			[
				'objectUri' => $send['gateOptions']['correlationId'],
				'recipientMsisdn' => $send['address'],
				'templateId' => (string)($send['options']['templateId'] ?? ''),
			]
		);
	}//end queuedRecord()

	/**
	 * Ask the opt-out list whether the send may go out, recording and refusing it when not.
	 *
	 * @param string $address The E.164 recipient.
	 * @param string $category The message category (`service` by default).
	 * @param array $gateOptions The caseRef, sourceApp and correlationId the gate records.
	 *
	 * @return array The gate's decision to send.
	 *
	 * @throws SmsProviderException With the gate's code (`opted-out`, `no-consent` or
	 *                              `authority-unavailable`) when the send is refused.
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 */
	private function askOptOutList(string $address, string $category, array $gateOptions): array {
		$decision = $this->gate->check(
			channel: 'sms',
			category: $category,
			address: $address,
			options: $gateOptions
		);
		if ($decision['send'] !== true) {
			$this->gate->recordRefusal(channel: 'sms', subjectRef: (string)$gateOptions['correlationId'], decision: $decision, options: $gateOptions);
			throw new SmsProviderException(message: (string)$decision['reason'], errorCode: (string)$decision['code']);
		}

		return $decision;
	}//end askOptOutList()

	/**
	 * The recipient in E.164 form, using the source's default calling code.
	 *
	 * @param string $to The recipient as the caller gave it.
	 * @param array $configuration The sending source's `configuration` object.
	 *
	 * @return string The E.164 recipient.
	 *
	 * @throws SmsProviderException When the number cannot be normalised to E.164.
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md
	 */
	private function normaliseRecipient(string $to, array $configuration): string {
		$callingCode = (string)($configuration['defaultCallingCode'] ?? PhoneNumberValidator::DEFAULT_CALLING_CODE);
		$e164 = PhoneNumberValidator::toE164(rawNumber: $to, callingCode: $callingCode);
		if ($e164 === null) {
			throw new SmsProviderException(
				message: $this->l->t('Invalid phone number') . ': "' . $to . '" could not be normalised to E.164.'
			);
		}

		return $e164;
	}//end normaliseRecipient()

	/**
	 * The send options with the opt-out decision's unsubscribe text in `personalisation`.
	 *
	 * A NotifyNL template renders it as ((unsubscribe)); the composed body carries
	 * it for a provider that sends the body as is. Without an unsubscribe text the
	 * options come back unchanged.
	 *
	 * @param array $options The provider-specific send options.
	 * @param array $decision The opt-out gate's decision.
	 *
	 * @return array The options.
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 */
	private static function withUnsubscribeText(array $options, array $decision): array {
		$smsText = (string)($decision['unsubscribe']['smsText'] ?? '');
		if ($smsText === '') {
			return $options;
		}

		$personalisation = ($options['personalisation'] ?? []);
		if (is_array($personalisation) === false) {
			$personalisation = [];
		}

		$personalisation['unsubscribe'] = $smsText;
		$options['personalisation'] = $personalisation;

		return $options;
	}//end withUnsubscribeText()

	/**
	 * Save a new `sms_message` record in the queued state.
	 *
	 * @param array $record The message's sourceApp, objectUri, recipientMsisdn, templateId, provider
	 *                      and sourceSlug.
	 *
	 * @return ObjectEntity The saved message.
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md
	 */
	private function queueMessage(array $record): ObjectEntity {
		return $this->objectService->saveObject(
			object: array_merge(
				$record,
				[
					'providerMessageId' => null,
					'status' => 'queued',
					'detail' => $this->l->t('Message queued'),
					'attempts' => [],
				]
			),
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE),
			_rbac: false
		);
	}//end queueMessage()

	/**
	 * Record on the outbound log row whether the provider took the message or the send failed.
	 *
	 * @param ObjectEntity $sent The message after the send attempt.
	 * @param string|null $logRow The outbound log row's uuid.
	 * @param string $address The E.164 recipient.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 */
	private function settleLogRow(ObjectEntity $sent, ?string $logRow, string $address): void {
		$sentData = $sent->getObject();
		if ((string)($sentData['status'] ?? '') === 'failed') {
			$this->gate->failed(uuid: $logRow, address: $address, step: OutboundSendGateInterface::STEP_SEND, reason: (string)($sentData['detail'] ?? ''));
			return;
		}

		$this->gate->handedOver(uuid: $logRow, address: $address, reference: (string)($sentData['providerMessageId'] ?? ''));
	}//end settleLogRow()

	/**
	 * Attempt one provider send for a `queued` `sms_message` and persist the outcome.
	 *
	 * @param ObjectEntity $message The message to send.
	 * @param SmsProviderInterface $provider The resolved provider binding.
	 * @param array $configuration The sending source's `configuration` object.
	 * @param array{to: string, body: string, options: array} $send The E.164 recipient, the body and the
	 *                                                              provider-specific send options.
	 *
	 * @return ObjectEntity The updated message.
	 */
	private function attemptSend(
		ObjectEntity $message,
		SmsProviderInterface $provider,
		array $configuration,
		array $send,
	): ObjectEntity {
		$data = $message->getObject();
		$attempts = (array)($data['attempts'] ?? []);

		try {
			$result = $provider->send(
				sourceConfiguration: $configuration,
				to: $send['to'],
				body: $send['body'],
				options: $send['options']
			);

			// An empty string, not null: the sms_message schema types `error` as a
			// string and OpenRegister refuses null, which made every send 500.
			$attempts[] = ['at' => (new DateTime())->format('c'), 'error' => ''];
			$data['attempts'] = $attempts;
			$data['providerMessageId'] = $result->providerMessageId;
			$data['status'] = $result->status;
			$data['detail'] = $result->detail;

			$saved = $this->objectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE, uuid: $message->getUuid()),
				_rbac: false
			);

			$this->emitDeliveryStatus(message: $saved);
			return $saved;
		} catch (Throwable $exception) {
			$attempts[] = ['at' => (new DateTime())->format('c'), 'error' => $exception->getMessage()];
			$data['attempts'] = $attempts;
			$data['status'] = 'failed';
			$data['detail'] = $exception->getMessage();

			$saved = $this->objectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE, uuid: $message->getUuid()),
				_rbac: false
			);

			$this->logger->warning(
				'[SmsDispatchService] send failed',
				['objectUri' => ($data['objectUri'] ?? null), 'exception' => $exception->getMessage()]
			);

			$this->emitDeliveryStatus(message: $saved);
			return $saved;
		}//end try

	}//end attemptSend()

	/**
	 * Poll the provider for a message's current delivery status and persist any change.
	 *
	 * @param string $uuid The `sms_message` uuid.
	 *
	 * @return ObjectEntity The (possibly updated) message.
	 *
	 * @throws SmsProviderException When the message is unknown or has no `providerMessageId` yet.
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md
	 */
	public function pollStatus(string $uuid): ObjectEntity {
		$message = $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA_MESSAGE),
			_rbac: false
		);
		if ($message instanceof ObjectEntity === false) {
			throw new SmsProviderException(message: 'No sms_message found for uuid "' . $uuid . '".');
		}

		$data = $message->getObject();
		$providerMessageId = (string)($data['providerMessageId'] ?? '');
		if ($providerMessageId === '') {
			throw new SmsProviderException(
				message: 'sms_message "' . $uuid . '" has no providerMessageId yet — the send has not completed.'
			);
		}

		$messageSource = (string)($data['sourceSlug'] ?? '');
		if ($messageSource === '') {
			$messageSource = null;
		}

		$configuration = self::configurationOf(source: $this->resolveSource(sourceSlug: $messageSource));

		$provider = $this->resolveProvider(configuration: $configuration);

		$result = $provider->fetchStatus(sourceConfiguration: $configuration, providerMessageId: $providerMessageId);

		if ($result->status === ($data['status'] ?? null)) {
			return $message;
		}

		// The poll runs for any caller the status endpoint's action gate let through: write as the engine.
		return $this->applyEngineStatus(message: $message, result: $result);
	}//end pollStatus()

	/**
	 * Apply a verified provider delivery callback to its `sms_message` record.
	 *
	 * A callback for an unknown `providerMessageId` is recorded (logged) and MUST NOT
	 * throw — it returns null rather than surfacing an error to the (already-verified) caller.
	 *
	 * @param string $providerMessageId The provider-assigned message id from the callback.
	 * @param string $status The reported normalised status ({@see DeliveryResult::STATUSES}).
	 * @param string|null $detail An optional reason/detail message.
	 * @param array{slug: string, provider: string}|null $source The source the callback came through, when
	 *                                                           known: only a message that source sent is updated.
	 *
	 * @return ObjectEntity|null The updated message, or null when the providerMessageId is unknown.
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-vendor-delivery-status-reaches-the-stored-message-req-smsp-004
	 */
	public function handleStatusCallback(string $providerMessageId, string $status, ?string $detail, ?array $source = null): ?ObjectEntity {
		if (in_array($status, DeliveryResult::STATUSES, true) === false) {
			$this->logger->warning(
				'[SmsDispatchService] inbound status callback carried an unsupported status; ignored',
				['providerMessageId' => $providerMessageId, 'status' => $status]
			);
			return null;
		}

		$message = $this->findMessageByProviderMessageId(providerMessageId: $providerMessageId, source: $source);
		if ($message === null) {
			$this->logger->warning(
				'[SmsDispatchService] inbound status callback for unknown providerMessageId; recorded, no state change',
				['providerMessageId' => $providerMessageId, 'status' => $status]
			);
			return null;
		}

		$result = new DeliveryResult(providerMessageId: $providerMessageId, status: $status, detail: $detail);

		return $this->applyStatus(message: $message, result: $result);
	}//end handleStatusCallback()

	/**
	 * Persist a resolved {@see DeliveryResult} onto a message as the caller and emit the delivery-status CloudEvent.
	 *
	 * A delivery callback writes as its connection's account with RBAC on (REQ-SMSP-006): that
	 * account holds update through the `sms-intake` group.
	 *
	 * @param ObjectEntity   $message The message to update.
	 * @param DeliveryResult $result  The resolved status.
	 *
	 * @return ObjectEntity The updated message.
	 */
	private function applyStatus(ObjectEntity $message, DeliveryResult $result): ObjectEntity {
		$saved = $this->objectService->saveObject(
			object: $this->statusData(message: $message, result: $result),
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE, uuid: $message->getUuid()),
			_rbac: true
		);

		$this->emitDeliveryStatus(message: $saved);
		return $saved;
	}//end applyStatus()

	/**
	 * Persist a resolved {@see DeliveryResult} onto a message as the engine (RBAC off) and emit the
	 * delivery-status CloudEvent. The status poll writes this way.
	 *
	 * @param ObjectEntity   $message The message to update.
	 * @param DeliveryResult $result  The resolved status.
	 *
	 * @return ObjectEntity The updated message.
	 */
	private function applyEngineStatus(ObjectEntity $message, DeliveryResult $result): ObjectEntity {
		$saved = $this->objectService->saveObject(
			object: $this->statusData(message: $message, result: $result),
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE, uuid: $message->getUuid()),
			_rbac: false
		);

		$this->emitDeliveryStatus(message: $saved);
		return $saved;
	}//end applyEngineStatus()

	/**
	 * The message's data with the resolved status and detail written onto it.
	 *
	 * @param ObjectEntity   $message The message to update.
	 * @param DeliveryResult $result  The resolved status.
	 *
	 * @return array The data to save.
	 */
	private function statusData(ObjectEntity $message, DeliveryResult $result): array {
		$data = $message->getObject();
		$data['status'] = $result->status;
		$data['detail'] = $result->detail;
		return $data;
	}//end statusData()

	/**
	 * Select the provider binding named by `configuration.provider` (default `log`).
	 *
	 * A value no binding answers to resolves to a binding that refuses every
	 * call naming that value, so the message is stored `failed` instead of
	 * reported sent through the log binding.
	 *
	 * @param array $configuration The SMS source's `configuration` object.
	 *
	 * @return SmsProviderInterface The resolved provider binding.
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-an-unknown-sms-provider-value-is-refused-req-smsp-002
	 */
	public function resolveProvider(array $configuration): SmsProviderInterface {
		$provider = ($configuration['provider'] ?? null);
		if (is_scalar($provider) === true) {
			$provider = (string)$provider;
		}

		if (is_string($provider) === false) {
			$provider = null;
		}

		return $this->providers->resolve(providerId: $provider);
	}//end resolveProvider()

	/**
	 * Resolve the single active SMS source (`type=sms`, `isEnabled=true`).
	 *
	 * @return ObjectEntity The resolved source.
	 *
	 * @throws SmsProviderException When no active SMS source is configured.
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md#requirement-send-endpoint-consumable-by-sibling-apps-req-006
	 */
	public function resolveActiveSource(): ObjectEntity {
		$lookup = new ActiveSourceLookup(objectService: $this->objectService, rawSourceResolver: $this->rawSourceResolver);
		$source = $lookup->first(sourceType: self::SOURCE_TYPE);
		if ($source === null) {
			throw new SmsProviderException(
				message: 'No active SMS source is configured (register "openconnector", schema "source", '
					. 'type "sms", isEnabled=true). Configure one before using the SMS channel.'
			);
		}

		return $source;
	}//end resolveActiveSource()

	/**
	 * The SMS source a send or a status read goes through.
	 *
	 * With a slug, that source, refused unless it is an enabled source of type
	 * `sms`; without one, the first enabled SMS source.
	 *
	 * @param string|null $sourceSlug The source the caller named, or null.
	 *
	 * @return ObjectEntity The source, raw.
	 *
	 * @throws SmsProviderException With code `unknown-source` when the slug names no enabled SMS source,
	 *                              or when no SMS source is configured at all.
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
	 */
	public function resolveSource(?string $sourceSlug): ObjectEntity {
		if ($sourceSlug === null) {
			return $this->resolveActiveSource();
		}

		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => RawSourceResolver::REGISTER,
					'schema' => RawSourceResolver::SCHEMA,
					'slug' => $sourceSlug,
				],
				'limit' => 1,
			],
			_rbac: false
		);
		$results = ($matches['results'] ?? $matches);
		$source = null;
		if (is_array($results) === true && ($results[0] ?? null) instanceof ObjectEntity) {
			$source = $results[0];
		}

		if (self::isEnabledSmsSource(source: $source, sourceSlug: $sourceSlug) === false) {
			throw new SmsProviderException(
				message: $this->l->t('"%s" is not an enabled SMS source.', [$sourceSlug]),
				errorCode: self::ERROR_UNKNOWN_SOURCE
			);
		}

		return $this->rawSourceResolver->resolveRaw(source: $source);
	}//end resolveSource()

	/**
	 * Whether a located source is the named, enabled SMS source.
	 *
	 * @param ObjectEntity|null $source     The located source.
	 * @param string            $sourceSlug The slug the caller named.
	 *
	 * @return bool
	 */
	private static function isEnabledSmsSource(?ObjectEntity $source, string $sourceSlug): bool {
		if ($source === null) {
			return false;
		}

		$data = $source->getObject();
		return ($data['slug'] ?? null) === $sourceSlug
			&& ($data['type'] ?? null) === self::SOURCE_TYPE
			&& ($data['isEnabled'] ?? false) === true;

	}//end isEnabledSmsSource()

	/**
	 * The source a send names in its options, or null.
	 *
	 * @param array $options The send options.
	 *
	 * @return string|null The trimmed slug, or null when none or a blank one is given.
	 */
	private static function requestedSource(array $options): ?string {
		$sourceSlug = ($options['sourceSlug'] ?? null);
		if (is_string($sourceSlug) === false || trim($sourceSlug) === '') {
			return null;
		}

		return trim($sourceSlug);

	}//end requestedSource()

	/**
	 * A source's configuration object, or an empty one.
	 *
	 * @param ObjectEntity $source The source.
	 *
	 * @return array The configuration.
	 */
	private static function configurationOf(ObjectEntity $source): array {
		$configuration = ($source->getObject()['configuration'] ?? []);
		if (is_array($configuration) === false) {
			return [];
		}

		return $configuration;

	}//end configurationOf()

	/**
	 * Find an `sms_message` by its provider-assigned message id.
	 *
	 * @param string     $providerMessageId The provider message id.
	 * @param array|null $source            The source the callback came through, if known: of several matches, the one sent through it.
	 *
	 * @return ObjectEntity|null The matching message, or null when none exists.
	 */
	private function findMessageByProviderMessageId(string $providerMessageId, ?array $source = null): ?ObjectEntity {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_MESSAGE,
					'providerMessageId' => $providerMessageId,
				],
				'limit' => self::CALLBACK_MATCH_LIMIT,
			]
		);
		$results = ($matches['results'] ?? $matches);
		if (is_array($results) === false || empty($results) === true) {
			return null;
		}

		if ($source === null) {
			return $results[0];
		}

		foreach ($results as $message) {
			if ($message instanceof ObjectEntity && self::sentThrough(message: $message, source: $source) === true) {
				return $message;
			}
		}

		return null;
	}//end findMessageByProviderMessageId()

	/**
	 * Whether a message was sent through a source.
	 *
	 * A message stores the slug of the source that sent it. One stored without
	 * a slug matches a source of the same provider.
	 *
	 * @param ObjectEntity                          $message The message.
	 * @param array{slug: string, provider: string} $source  The source's slug and provider.
	 *
	 * @return bool True when that source sent the message.
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-vendor-delivery-status-reaches-the-stored-message-req-smsp-004
	 */
	private static function sentThrough(ObjectEntity $message, array $source): bool {
		$data = $message->getObject();
		$slug = (string)($data['sourceSlug'] ?? '');
		if ($slug !== '') {
			return $source['slug'] !== '' && hash_equals($slug, $source['slug']) === true;
		}

		return $source['provider'] !== '' && (string)($data['provider'] ?? '') === $source['provider'];
	}//end sentThrough()

	/**
	 * Emit `nl.conduction.sms.delivery.status` for a message's current state.
	 *
	 * @param ObjectEntity $message The message whose state just changed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md
	 */
	private function emitDeliveryStatus(ObjectEntity $message): void {
		$data = $message->getObject();

		$this->eventService->emitCloudEvent(
			type: self::EVENT_TYPE_DELIVERY_STATUS,
			source: '/sms/messages/' . $message->getUuid(),
			subject: $message->getUuid(),
			data: [
				'objectUri' => ($data['objectUri'] ?? null),
				'providerMessageId' => ($data['providerMessageId'] ?? null),
				'status' => ($data['status'] ?? null),
				'timestamp' => (new DateTime())->format('c'),
				'detail' => ($data['detail'] ?? null),
			]
		);

	}//end emitDeliveryStatus()
}//end class
