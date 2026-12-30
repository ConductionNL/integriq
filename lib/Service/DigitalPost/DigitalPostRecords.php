<?php

/**
 * Reads the configuration of a digital post source and stores tracked messages.
 *
 * @category Service
 * @package  OCA\Integriq\Service\DigitalPost
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\DigitalPost;

use OCA\Integriq\Service\ConnectionStore;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the configuration of a digital post source and stores tracked messages.
 *
 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-a-send-is-a-typed-command-with-a-tracked-message-req-dpa-002
 */
class DigitalPostRecords {

	/**
	 * Constructor.
	 *
	 * @param ConnectionStore $connectionStore Source lookup by slug.
	 * @param OrObjectService $objectService   OpenRegister's object-service facade.
	 * @param LoggerInterface $logger          Logs a message that could not be stored.
	 */
	public function __construct(
		private readonly ConnectionStore $connectionStore,
		private readonly OrObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The configuration of one digital post source.
	 *
	 * @param string $sourceId The source slug.
	 *
	 * @return array<string,mixed>|null The configuration, or null when there is no such source.
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-a-send-is-a-typed-command-with-a-tracked-message-req-dpa-002
	 */
	public function sourceConfig(string $sourceId): ?array {
		if ($sourceId === '') {
			return null;
		}

		$source = $this->connectionStore->findSourceBySlug(slug: $sourceId);
		if ($source instanceof ObjectEntity === false) {
			return null;
		}

		// Unrendered, so the encrypted transport certificate is still there.
		$data = $this->connectionStore->readSourceRaw(source: $source)->getObject();
		$config = ($data['configuration'] ?? []);
		if (is_string($config) === true) {
			$config = json_decode($config, true);
		}

		if (is_array($config) === true) {
			return $config;
		}

		return [];
	}//end sourceConfig()

	/**
	 * Store a tracked message.
	 *
	 * @param array<string,mixed> $message The message.
	 * @param string|null $uuid Its id, or null to create one.
	 *
	 * @return string|null The message id, or null when it could not be stored.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave::options() is the shared, pure save-options builder.
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-a-send-is-a-typed-command-with-a-tracked-message-req-dpa-002
	 */
	public function persist(array $message, ?string $uuid): ?string {
		try {
			$saved = $this->objectService->saveObject(
				object: $message,
				options: RegisterSave::options(register: DigitalPostService::REGISTER, schema: DigitalPostService::SCHEMA, uuid: $uuid)
			);
		} catch (Throwable $e) {
			$this->logger->warning('digital-post.persist.failed', ['error' => $e->getMessage()]);

			return null;
		}

		$savedUuid = (string)$saved->getUuid();
		if ($savedUuid === '') {
			return $uuid;
		}

		return $savedUuid;
	}//end persist()
}//end class
