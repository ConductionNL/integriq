<?php

/**
 * Integriq Peppol Inbound Store.
 *
 * Reads and writes the `peppol_inbound_document` records of the inbound
 * Peppol flow, and reads the active Peppol source's configuration, so
 * PeppolTransmissionService only drives the inbound steps.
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
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Persists the records of inbound Peppol documents, in system context.
 *
 * @SuppressWarnings(PHPMD.StaticAccess)
 *
 * @spec openspec/specs/peppol-access-point-connector/spec.md
 */
class PeppolInboundStore {

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService OR object service for the inbound records and the source.
	 * @param LoggerInterface $logger        Logger for a failed fetch.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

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
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#scenario-an-inbound-document-is-republished-as-a-cloudevent
	 */
	public function open(?ObjectEntity $record, array $received): ObjectEntity {
		if ($record !== null) {
			$data = array_merge(
				$record->getObject(),
				['senderPeppolId' => $received['senderPeppolId'], 'documentType' => $received['documentType']]
			);
			return $this->save(data: $data, uuid: $record->getUuid());
		}

		$data = array_merge(
			$received,
			[
				'receivedAt' => (new DateTime())->format('c'),
				'status' => PeppolTransmissionService::INBOUND_FETCH_FAILED,
				'detail' => null,
				'fileId' => null,
				'fileName' => null,
			]
		);
		return $this->save(data: $data, uuid: null);

	}//end open()

	/**
	 * Log a failed fetch and leave the inbound document record fetch-failed for a retry.
	 *
	 * @param ObjectEntity $record    The inbound document record.
	 * @param Throwable    $exception Why the fetch or the store failed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#scenario-an-inbound-document-is-republished-as-a-cloudevent
	 */
	public function fail(ObjectEntity $record, Throwable $exception): void {
		$this->logger->warning(
			'[PeppolTransmissionService] inbound document could not be fetched or stored; left fetch-failed for a retry',
			['accessPointReference' => $record->getObject()['accessPointReference'] ?? null, 'exception' => $exception->getMessage()]
		);
		$data = array_merge(
			$record->getObject(),
			['status' => PeppolTransmissionService::INBOUND_FETCH_FAILED, 'detail' => $exception->getMessage()]
		);
		$this->save(data: $data, uuid: $record->getUuid());

	}//end fail()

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
	public function sourceConfiguration(): array {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => PeppolTransmissionService::REGISTER,
					'schema' => PeppolTransmissionService::SCHEMA_SOURCE,
					'type' => PeppolTransmissionService::SOURCE_TYPE,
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
	}//end sourceConfiguration()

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
	public function find(string $accessPointReference): ?ObjectEntity {
		if ($accessPointReference === '') {
			return null;
		}

		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => PeppolTransmissionService::REGISTER,
					'schema' => PeppolTransmissionService::SCHEMA_INBOUND_DOCUMENT,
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
	}//end find()

	/**
	 * Create or update an inbound document record.
	 *
	 * Written in system context, as integriq's own CloudEvents are: the
	 * schema grants no account create or update, so only integriq writes it.
	 *
	 * @param array<string, mixed> $data The record.
	 * @param string|null          $uuid The record to update, or null to create one.
	 *
	 * @return ObjectEntity The saved record.
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-an-inbound-document-is-stored-where-the-receiving-app-can-read-it-req-009
	 */
	public function save(array $data, ?string $uuid): ObjectEntity {
		return $this->objectService->saveObject(
			object: $data,
			options: RegisterSave::options(
				register: PeppolTransmissionService::REGISTER,
				schema: PeppolTransmissionService::SCHEMA_INBOUND_DOCUMENT,
				uuid: $uuid
			),
			_rbac: false
		);
	}//end save()
}//end class
