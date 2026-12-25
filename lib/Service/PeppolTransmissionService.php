<?php

/**
 * Integriq Peppol Transmission Service.
 *
 * Core of the peppol-access-point-connector: resolves the configured Peppol
 * source + provider binding, serves the participant/SMP lookup, and drives
 * the `peppol_transmission` queue -> submit -> status lifecycle for outbound
 * UBL documents. Inbound AP callbacks (delivery status + inbound-document
 * notifications) are also processed here so PeppolController stays a thin
 * HTTP/signature-verification shell.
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
 * @spec openspec/specs/peppol-access-point-connector/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use OCA\Integriq\Exception\PeppolProviderException;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Peppol\LogPeppolAccessPointProvider;
use OCA\Integriq\Service\Peppol\PeppolAccessPointProviderInterface;
use OCA\Integriq\Service\Peppol\RestPeppolAccessPointProvider;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use OCA\OpenRegister\Service\FileService as ORFileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Drives Peppol participant lookup and the outbound transmission lifecycle.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ElseExpression)
 *
 * @spec openspec/specs/peppol-access-point-connector/spec.md
 */
class PeppolTransmissionService implements PeppolTransmissionServiceInterface {

	/**
	 * OpenRegister register slug holding Peppol sources and transmissions.
	 *
	 * @var string
	 */
	// Frozen on the old id: this is the OpenRegister REGISTER SLUG, not the app id.
	// OpenRegister matches registers by slug; renaming it orphans every stored object.
	public const REGISTER = 'integriq';

	/**
	 * OR schema slug for a Peppol source.
	 *
	 * @var string
	 */
	public const SCHEMA_SOURCE = 'source';

	/**
	 * OR schema slug for a peppol_transmission record.
	 *
	 * @var string
	 */
	public const SCHEMA_TRANSMISSION = 'peppol_transmission';

	/**
	 * OR schema slug for an inbound document fetched from the Access Point.
	 *
	 * @var string
	 */
	public const SCHEMA_INBOUND_DOCUMENT = 'peppol_inbound_document';

	/**
	 * Inbound document status: the UBL is stored and announced.
	 *
	 * @var string
	 */
	public const INBOUND_STORED = 'stored';

	/**
	 * Inbound document status: the fetch or the store failed; a redelivered notification retries it.
	 *
	 * @var string
	 */
	public const INBOUND_FETCH_FAILED = 'fetch-failed';

	/**
	 * `source.type` value identifying a Peppol Access Point source.
	 *
	 * @var string
	 */
	public const SOURCE_TYPE = 'peppol';

	/**
	 * CloudEvent type consumed to trigger an outbound transmission.
	 *
	 * @var string
	 */
	public const EVENT_TYPE_OUTBOUND_REQUESTED = 'nl.conduction.peppol.outbound.requested';

	/**
	 * CloudEvent type emitted on every transmission status change.
	 *
	 * @var string
	 */
	public const EVENT_TYPE_DELIVERY_STATUS = 'nl.conduction.peppol.delivery.status';

	/**
	 * CloudEvent type emitted when an inbound AP document notification is republished.
	 *
	 * @var string
	 */
	public const EVENT_TYPE_INBOUND_RECEIVED = 'nl.conduction.peppol.inbound.received';

	/**
	 * Maximum submission attempts before a transmission is dead-lettered (status=failed, terminal).
	 *
	 * @var integer
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Terminal/in-flight statuses for which a redelivered outbound.requested is a no-op (idempotency).
	 *
	 * @var string[]
	 */
	private const NO_RETRANSMIT_STATUSES = ['sent', 'delivered'];

	/**
	 * Prefix of a `payloadFileUri` that names a Nextcloud file by its file id (`nextcloud-file:<id>`).
	 *
	 * @var string
	 */
	public const PAYLOAD_FILE_ID_PREFIX = 'nextcloud-file:';

	/**
	 * An absolute path inside a user's Nextcloud Files (`/<userId>/files/...`).
	 *
	 * Both the reference and the node it resolves to must match, so a
	 * reference cannot reach app data or another storage root.
	 *
	 * @var string
	 */
	private const USER_FILES_PATH = '#^/[^/]+/files/.+#';

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService OR object service for source/transmission persistence.
	 * @param LogPeppolAccessPointProvider $logProvider The sandbox provider binding.
	 * @param RestPeppolAccessPointProvider $restProvider The generic REST provider binding.
	 * @param CloudEventEmitterInterface $eventService Emits delivery-status / inbound-received CloudEvents.
	 * @param IL10N $l The localization service (default status detail text).
	 * @param LoggerInterface $logger Logger for non-fatal diagnostics.
	 * @param IRootFolder $rootFolder Reads the UBL document `payloadFileUri` names in Nextcloud Files.
	 * @param ORFileService $fileService Stores an inbound UBL as a file on its inbound document object.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly LogPeppolAccessPointProvider $logProvider,
		private readonly RestPeppolAccessPointProvider $restProvider,
		private readonly CloudEventEmitterInterface $eventService,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly IRootFolder $rootFolder,
		private readonly ORFileService $fileService,
	) {

	}//end __construct()

	/**
	 * Validate a Peppol participant identifier's `scheme:identifier` shape.
	 *
	 * @param string $peppolId The candidate identifier.
	 *
	 * @return boolean True when the shape is valid (a numeric ISO/IEC 6523 scheme, a colon, a non-empty identifier).
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#scenario-a-malformed-participant-id-is-rejected-with-400
	 */
	public function isValidPeppolId(string $peppolId): bool {
		return (preg_match('/^[0-9]{4}:\S+$/', $peppolId) === 1);
	}//end isValidPeppolId()

	/**
	 * Resolve a Peppol participant's SMP/directory entry via the configured provider.
	 *
	 * @param string $peppolId The participant identifier (assumed already shape-validated).
	 *
	 * @return array{exists: bool, supportedDocTypes: string[]} The lookup result.
	 *
	 * @throws PeppolProviderException When no Peppol source is configured, or the Access Point errors.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-peppol-participant-smp-lookup-endpoint-req-001
	 */
	public function lookupParticipant(string $peppolId): array {
		$source = $this->resolveActiveSource();
		$configuration = ($source->getObject()['configuration'] ?? []);
		$provider = $this->resolveProvider(configuration: $configuration);

		return $provider->lookupParticipant(sourceConfiguration: $configuration, peppolId: $peppolId);
	}//end lookupParticipant()

	/**
	 * Handle a consumed `nl.conduction.peppol.outbound.requested` event: create/reuse the
	 * `peppol_transmission` record and drive it through the submit -> status lifecycle.
	 *
	 * Idempotent per `objectUri`+`documentType`: a redelivered event for an
	 * already `sent`/`delivered` transmission is a no-op, and a redelivered
	 * event for a `failed` transmission that has exhausted its retry budget
	 * stays dead-lettered without a further AP call.
	 *
	 * @param array $eventData The CloudEvent `data` payload: `{sourceApp, objectType, objectUri,
	 *                         recipientPeppolId, documentType, payloadFileUri}`.
	 *
	 * @return ObjectEntity|null The resulting transmission, or null when the payload is unusable.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-event-driven-outbound-transmission-with-status-lifecycle-req-003
	 */
	public function handleOutboundRequested(array $eventData): ?ObjectEntity {
		$objectUri = (string)($eventData['objectUri'] ?? '');
		$recipientPeppolId = (string)($eventData['recipientPeppolId'] ?? '');
		$documentType = (string)($eventData['documentType'] ?? '');

		if ($objectUri === '' || $recipientPeppolId === '' || $documentType === '') {
			$this->logger->warning(
				'[PeppolTransmissionService] outbound.requested event is missing required fields; ignored',
				['eventData' => $eventData]
			);
			return null;
		}

		$sourceApp = (string)($eventData['sourceApp'] ?? '');
		$payloadFileUri = (string)($eventData['payloadFileUri'] ?? '');

		$existing = $this->findTransmission(objectUri: $objectUri, documentType: $documentType);
		if ($existing !== null) {
			$existingData = $existing->getObject();
			$status = (string)($existingData['status'] ?? '');

			if (in_array($status, self::NO_RETRANSMIT_STATUSES, true) === true) {
				// Already transmitted (or in a terminal successful state): idempotent no-op.
				return $existing;
			}

			$attempts = (array)($existingData['attempts'] ?? []);
			if ($status === 'failed' && count($attempts) >= self::MAX_ATTEMPTS) {
				// Retry budget exhausted: stays dead-lettered, no further AP call.
				return $existing;
			}

			$transmission = $existing;
		} else {
			$transmission = $this->objectService->saveObject(
				object: [
					'objectUri' => $objectUri,
					'sourceApp' => $sourceApp,
					'recipientPeppolId' => $recipientPeppolId,
					'documentType' => $documentType,
					'payloadFileUri' => $payloadFileUri,
					'transmissionId' => null,
					'status' => 'queued',
					'detail' => $this->l->t('Transmission queued'),
					'attempts' => [],
				],
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_TRANSMISSION),
				_rbac: false
			);
		}//end if

		return $this->attemptSubmission(transmission: $transmission, payloadFileUri: $payloadFileUri);
	}//end handleOutboundRequested()

	/**
	 * Attempt one AP submission for a `queued`/retryable `failed` transmission.
	 *
	 * The access point receives the UBL document itself, read from the file
	 * `payloadFileUri` names (REQ-008). A reference that cannot be read fails
	 * this attempt like any other submission error, so the transmission is
	 * `failed` with a reason naming the reference and the retry budget and
	 * dead-letter path apply.
	 *
	 * @param ObjectEntity $transmission The transmission to submit.
	 * @param string $payloadFileUri Reference to the UBL document in Nextcloud Files.
	 *
	 * @return ObjectEntity The updated transmission.
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-the-access-point-receives-the-ubl-document-itself-req-008
	 */
	private function attemptSubmission(ObjectEntity $transmission, string $payloadFileUri): ObjectEntity {
		$data = $transmission->getObject();
		$attempts = (array)($data['attempts'] ?? []);
		$objectUri = ($data['objectUri'] ?? null);

		try {
			$source = $this->resolveActiveSource();
			$configuration = ($source->getObject()['configuration'] ?? []);
			$provider = $this->resolveProvider(configuration: $configuration);

			$transmissionId = $provider->submitDocument(
				sourceConfiguration: $configuration,
				recipientPeppolId: (string)$data['recipientPeppolId'],
				documentType: (string)$data['documentType'],
				payload: $this->readPayload(payloadFileUri: $payloadFileUri)
			);

			$attempts[] = ['at' => (new DateTime())->format('c'), 'error' => null];
			$data['attempts'] = $attempts;
			$data['transmissionId'] = $transmissionId;
			$data['status'] = 'sent';
			$data['detail'] = null;

			$saved = $this->objectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_TRANSMISSION, uuid: $transmission->getUuid()),
				_rbac: false
			);

			$this->emitDeliveryStatus(transmission: $saved);
			return $saved;
		} catch (Throwable $exception) {
			$attempts[] = ['at' => (new DateTime())->format('c'), 'error' => $exception->getMessage()];
			$data['attempts'] = $attempts;
			$data['status'] = 'failed';
			$data['detail'] = $exception->getMessage();

			$saved = $this->objectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_TRANSMISSION, uuid: $transmission->getUuid()),
				_rbac: false
			);

			$this->logger->warning(
				'[PeppolTransmissionService] transmission submission failed',
				[
					'objectUri' => $objectUri,
					'attempts' => count($attempts),
					'exception' => $exception->getMessage(),
				]
			);

			$this->emitDeliveryStatus(transmission: $saved);
			return $saved;
		}//end try

	}//end attemptSubmission()

	/**
	 * Read the UBL document a `payloadFileUri` names in Nextcloud Files.
	 *
	 * Two forms are accepted: `nextcloud-file:<id>`, a file id, and an
	 * absolute path in a user's files, `/<userId>/files/...`. Only a file
	 * inside a user's `files/` tree is read.
	 *
	 * @param string $payloadFileUri The reference from the outbound request.
	 *
	 * @return string The document's content.
	 *
	 * @throws PeppolProviderException When the reference does not name a readable, non-empty file.
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-the-access-point-receives-the-ubl-document-itself-req-008
	 */
	private function readPayload(string $payloadFileUri): string {
		$content = null;
		try {
			$node = $this->resolvePayloadNode(payloadFileUri: $payloadFileUri);
			if ($node instanceof File && preg_match(self::USER_FILES_PATH, $node->getPath()) === 1) {
				$content = $node->getContent();
			}
		} catch (Throwable $exception) {
			$this->logger->warning(
				'[PeppolTransmissionService] could not read the UBL payload',
				['payloadFileUri' => $payloadFileUri, 'exception' => $exception->getMessage()]
			);
		}

		if (is_string($content) === false || $content === '') {
			throw new PeppolProviderException(message: 'payload not readable: ' . $payloadFileUri);
		}

		return $content;
	}//end readPayload()

	/**
	 * Resolve a `payloadFileUri` to the Nextcloud node it names.
	 *
	 * @param string $payloadFileUri The reference from the outbound request.
	 *
	 * @return Node|null The node, or null when the reference has neither accepted form.
	 *
	 * @throws \OCP\Files\NotFoundException When a path names nothing.
	 */
	private function resolvePayloadNode(string $payloadFileUri): ?Node {
		if (str_starts_with($payloadFileUri, self::PAYLOAD_FILE_ID_PREFIX) === true) {
			$fileId = substr($payloadFileUri, strlen(self::PAYLOAD_FILE_ID_PREFIX));
			if (ctype_digit($fileId) === false) {
				return null;
			}

			return $this->rootFolder->getFirstNodeById(id: (int)$fileId);
		}

		if (preg_match(self::USER_FILES_PATH, $payloadFileUri) === 1) {
			return $this->rootFolder->get(path: $payloadFileUri);
		}

		return null;
	}//end resolvePayloadNode()

	/**
	 * Apply a verified AP delivery callback (`delivered`/`rejected`) to its transmission.
	 *
	 * A callback for an unknown `transmissionId` is recorded (logged) and MUST NOT 500 —
	 * it returns null rather than throwing.
	 *
	 * @param string $transmissionId The AP-assigned transmission id from the callback.
	 * @param string $status The reported status (`delivered`|`rejected`).
	 * @param string|null $detail An optional reason/detail message.
	 *
	 * @return ObjectEntity|null The updated transmission, or null when the transmissionId is unknown.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-inbound-receive-webhook-that-republishes-ap-callbacks-as-events-req-005
	 */
	public function handleDeliveryCallback(string $transmissionId, string $status, ?string $detail): ?ObjectEntity {
		if (in_array($status, ['delivered', 'rejected'], true) === false) {
			$this->logger->warning(
				'[PeppolTransmissionService] inbound delivery callback carried an unsupported status; ignored',
				['transmissionId' => $transmissionId, 'status' => $status]
			);
			return null;
		}

		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_TRANSMISSION,
					'transmissionId' => $transmissionId,
				],
				'limit' => 1,
			],
			_rbac: false,
			_multitenancy: false
		);
		$results = ($matches['results'] ?? $matches);

		if (empty($results) === true) {
			$this->logger->warning(
				'[PeppolTransmissionService] inbound delivery callback for unknown transmissionId; recorded, no state change',
				['transmissionId' => $transmissionId, 'status' => $status]
			);
			return null;
		}

		if ($detail === null || $detail === '') {
			// REQ-004: a rejection MUST carry a non-empty detail even when the
			// AP callback did not supply a reason; "delivered" gets the same
			// default-text treatment for consistency.
			if ($status === 'rejected') {
				$detail = $this->l->t('Transmission rejected');
			} else {
				$detail = $this->l->t('Transmission delivered');
			}
		}

		$transmission = $results[0];
		$data = $transmission->getObject();
		$data['status'] = $status;
		$data['detail'] = $detail;

		$saved = $this->objectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_TRANSMISSION, uuid: $transmission->getUuid()),
			_rbac: false
		);

		$this->emitDeliveryStatus(transmission: $saved);
		return $saved;
	}//end handleDeliveryCallback()

	/**
	 * Fetch, store and announce a verified inbound-document AP notification.
	 *
	 * The Access Point's reference is reachable only with the Access Point's
	 * credential, which only integriq holds. So the document is fetched,
	 * stored as a file on a `peppol_inbound_document` object, and the
	 * CloudEvent names that object and its file, which the receiving app can
	 * read (REQ-009). A fetch or store that fails leaves the object
	 * `fetch-failed` and emits nothing; the webhook's answer does not change,
	 * and a redelivered notification for the same reference retries it. A
	 * redelivery of a document already stored is a no-op.
	 *
	 * @param string $senderPeppolId The sender participant identifier.
	 * @param string $documentType The UBL document type slug.
	 * @param string $payloadReference The Access Point's reference to the inbound document.
	 *
	 * @return array<ObjectEntity> The created CloudEvent messages; empty when nothing was announced.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#scenario-an-inbound-document-is-republished-as-a-cloudevent
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-an-inbound-document-is-stored-where-the-receiving-app-can-read-it-req-009
	 */
	public function handleInboundDocument(string $senderPeppolId, string $documentType, string $payloadReference): array {
		$record = $this->findInboundDocument(accessPointReference: $payloadReference);
		if ($record !== null && (string)($record->getObject()['status'] ?? '') === self::INBOUND_STORED) {
			return [];
		}

		$record = $this->openInboundRecord(
			record: $record,
			received: ['senderPeppolId' => $senderPeppolId, 'documentType' => $documentType, 'accessPointReference' => $payloadReference]
		);

		try {
			$file = $this->storeInboundFile(record: $record, reference: $payloadReference);
		} catch (Throwable $exception) {
			$this->failInbound(record: $record, exception: $exception);
			return [];
		}

		$data = array_merge(
			$record->getObject(),
			['status' => self::INBOUND_STORED, 'detail' => null, 'fileId' => $file->getId(), 'fileName' => $file->getName()]
		);
		$record = $this->saveInboundDocument(data: $data, uuid: $record->getUuid());

		return $this->announceInbound(record: $record, file: $file);

	}//end handleInboundDocument()

	/**
	 * Save the inbound document record before its file is fetched.
	 *
	 * A new record starts as fetch-failed, so a fetch that dies half way leaves it ready for a retry.
	 * An existing record keeps its fields and takes the sender and document type of this delivery.
	 *
	 * @param ObjectEntity|null    $record   The record of an earlier delivery, or null.
	 * @param array<string, mixed> $received The sender, document type and Access Point reference of this delivery.
	 *
	 * @return ObjectEntity The saved record.
	 */
	private function openInboundRecord(?ObjectEntity $record, array $received): ObjectEntity {
		if ($record !== null) {
			$data = array_merge(
				$record->getObject(),
				['senderPeppolId' => $received['senderPeppolId'], 'documentType' => $received['documentType']]
			);
			return $this->saveInboundDocument(data: $data, uuid: $record->getUuid());
		}

		$data = array_merge(
			$received,
			[
				'receivedAt' => (new DateTime())->format('c'),
				'status' => self::INBOUND_FETCH_FAILED,
				'detail' => null,
				'fileId' => null,
				'fileName' => null,
			]
		);
		return $this->saveInboundDocument(data: $data, uuid: null);

	}//end openInboundRecord()

	/**
	 * Log a failed fetch and leave the inbound document record fetch-failed for a retry.
	 *
	 * @param ObjectEntity $record    The inbound document record.
	 * @param Throwable    $exception Why the fetch or the store failed.
	 *
	 * @return void
	 */
	private function failInbound(ObjectEntity $record, Throwable $exception): void {
		$this->logger->warning(
			'[PeppolTransmissionService] inbound document could not be fetched or stored; left fetch-failed for a retry',
			['accessPointReference' => $record->getObject()['accessPointReference'] ?? null, 'exception' => $exception->getMessage()]
		);
		$data = array_merge($record->getObject(), ['status' => self::INBOUND_FETCH_FAILED, 'detail' => $exception->getMessage()]);
		$this->saveInboundDocument(data: $data, uuid: $record->getUuid());

	}//end failInbound()

	/**
	 * Republish a stored inbound document as a CloudEvent.
	 *
	 * @param ObjectEntity $record The stored inbound document record.
	 * @param File         $file   The stored UBL file.
	 *
	 * @return array<ObjectEntity> The created CloudEvent messages.
	 */
	private function announceInbound(ObjectEntity $record, File $file): array {
		$object = $record->getObject();
		return $this->eventService->emitCloudEvent(
			type: self::EVENT_TYPE_INBOUND_RECEIVED,
			source: '/peppol/inbound',
			subject: $object['senderPeppolId'],
			data: [
				'senderPeppolId' => $object['senderPeppolId'],
				'documentType' => $object['documentType'],
				'payloadReference' => self::REGISTER . '/' . self::SCHEMA_INBOUND_DOCUMENT . '/' . $record->getUuid(),
				'payloadFileId' => $file->getId(),
				'payloadFileName' => $file->getName(),
			]
		);

	}//end announceInbound()

	/**
	 * Fetch the inbound UBL from the Access Point and store it as a file on the record.
	 *
	 * @param ObjectEntity $record The inbound document record.
	 * @param string $reference The Access Point's reference.
	 *
	 * @return File The stored file.
	 *
	 * @throws PeppolProviderException When no Peppol source is configured or the Access Point fails.
	 * @throws Throwable When the file cannot be stored.
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-an-inbound-document-is-stored-where-the-receiving-app-can-read-it-req-009
	 */
	private function storeInboundFile(ObjectEntity $record, string $reference): File {
		$configuration = $this->inboundSourceConfiguration();

		$document = $this->resolveProvider(configuration: $configuration)->fetchInboundDocument(
			sourceConfiguration: $configuration,
			reference: $reference
		);

		return $this->fileService->addFile(
			target: new FileTarget(object: $record),
			upload: new FileUpload(fileName: 'peppol-inbound-' . $record->getUuid() . '.xml', content: $document, share: false)
		);
	}//end storeInboundFile()

	/**
	 * The active Peppol source's configuration, read as the engine.
	 *
	 * The webhook runs as the Peppol connection's account, which cannot read
	 * the admin-only `source` schema. The configuration is integriq's own and
	 * is only used to reach the Access Point; nothing of it is answered to
	 * the caller.
	 *
	 * @return array The source's `configuration` object.
	 *
	 * @throws PeppolProviderException When no active Peppol source is configured.
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-an-inbound-document-is-stored-where-the-receiving-app-can-read-it-req-009
	 */
	private function inboundSourceConfiguration(): array {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_SOURCE,
					'type' => self::SOURCE_TYPE,
					'isEnabled' => true,
				],
				'limit' => 1,
			],
			_rbac: false
		);
		$results = ($matches['results'] ?? $matches);
		if (empty($results) === true) {
			throw new PeppolProviderException(message: 'No active Peppol source is configured; the inbound document cannot be fetched.');
		}

		$configuration = ($results[0]->getObject()['configuration'] ?? []);
		if (is_array($configuration) === false) {
			return [];
		}

		return $configuration;
	}//end inboundSourceConfiguration()

	/**
	 * The inbound document record for an Access Point reference, when one exists.
	 *
	 * Read in system context, like the write, so a redelivery always finds it.
	 *
	 * @param string $accessPointReference The Access Point's reference.
	 *
	 * @return ObjectEntity|null The record, or null when this reference is new.
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-an-inbound-document-is-stored-where-the-receiving-app-can-read-it-req-009
	 */
	private function findInboundDocument(string $accessPointReference): ?ObjectEntity {
		if ($accessPointReference === '') {
			return null;
		}

		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_INBOUND_DOCUMENT,
					'accessPointReference' => $accessPointReference,
				],
				'limit' => 1,
			],
			_rbac: false
		);
		$results = ($matches['results'] ?? $matches);

		if (empty($results) === true) {
			return null;
		}

		return $results[0];
	}//end findInboundDocument()

	/**
	 * Create or update an inbound document record.
	 *
	 * Written in system context, as integriq's own CloudEvents are: the
	 * schema grants no account create or update, so only integriq writes it.
	 *
	 * @param array<string, mixed> $data The record.
	 * @param string|null $uuid The record to update, or null to create one.
	 *
	 * @return ObjectEntity The saved record.
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-an-inbound-document-is-stored-where-the-receiving-app-can-read-it-req-009
	 */
	private function saveInboundDocument(array $data, ?string $uuid): ObjectEntity {
		return $this->objectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_INBOUND_DOCUMENT, uuid: $uuid),
			_rbac: false
		);
	}//end saveInboundDocument()

	/**
	 * Resolve the single active Peppol source (`type=peppol`, `isEnabled=true`).
	 *
	 * @return ObjectEntity The resolved source.
	 *
	 * @throws PeppolProviderException When no active Peppol source is configured.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-access-point-provider-abstraction-with-log-and-generic-rest-bindings-req-002
	 */
	public function resolveActiveSource(): ObjectEntity {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_SOURCE,
					'type' => self::SOURCE_TYPE,
					'isEnabled' => true,
				],
				'limit' => 1,
			],
			_rbac: false,
			_multitenancy: false
		);
		$results = ($matches['results'] ?? $matches);

		if (empty($results) === true) {
			throw new PeppolProviderException(
				message: 'No active Peppol source is configured (register "openconnector", schema "source", '
					. 'type "peppol", isEnabled=true). Configure one before using the Peppol connector.'
			);
		}

		return $results[0];
	}//end resolveActiveSource()

	/**
	 * Select the provider binding named by `configuration.provider` (default `log`).
	 *
	 * @param array $configuration The Peppol source's `configuration` object.
	 *
	 * @return PeppolAccessPointProviderInterface The resolved provider binding.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-access-point-provider-abstraction-with-log-and-generic-rest-bindings-req-002
	 */
	public function resolveProvider(array $configuration): PeppolAccessPointProviderInterface {
		$provider = ($configuration['provider'] ?? 'log');
		if ($provider === 'rest') {
			return $this->restProvider;
		}

		return $this->logProvider;
	}//end resolveProvider()

	/**
	 * Find an existing transmission for the given `objectUri`+`documentType` (idempotency key).
	 *
	 * @param string $objectUri The source object URI.
	 * @param string $documentType The UBL document type slug.
	 *
	 * @return ObjectEntity|null The existing transmission, or null when none exists yet.
	 */
	private function findTransmission(string $objectUri, string $documentType): ?ObjectEntity {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_TRANSMISSION,
					'objectUri' => $objectUri,
					'documentType' => $documentType,
				],
				'limit' => 1,
			],
			_rbac: false,
			_multitenancy: false
		);
		$results = ($matches['results'] ?? $matches);

		if (empty($results) === true) {
			return null;
		}

		return $results[0];
	}//end findTransmission()

	/**
	 * Emit `nl.conduction.peppol.delivery.status` for a transmission's current state.
	 *
	 * @param ObjectEntity $transmission The transmission whose state just changed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-delivery-status-cloudevents-on-every-state-change-req-004
	 */
	private function emitDeliveryStatus(ObjectEntity $transmission): void {
		$data = $transmission->getObject();

		$this->eventService->emitCloudEvent(
			type: self::EVENT_TYPE_DELIVERY_STATUS,
			source: '/peppol/transmissions/' . $transmission->getUuid(),
			subject: $transmission->getUuid(),
			data: [
				'objectUri' => ($data['objectUri'] ?? null),
				'transmissionId' => ($data['transmissionId'] ?? null),
				'status' => ($data['status'] ?? null),
				'timestamp' => (new DateTime())->format('c'),
				'detail' => ($data['detail'] ?? null),
			]
		);

	}//end emitDeliveryStatus()
}//end class
