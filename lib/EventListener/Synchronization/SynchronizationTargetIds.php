<?php

/**
 * Resolves a synchronization target named by register and schema slugs to their ids.
 *
 * @category Service
 * @package  OCA\Integriq\EventListener\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener\Synchronization;

use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The "register/schema" ids of a target, for the delete guard's pair set.
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
 */
class SynchronizationTargetIds {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's register and schema mappers.
	 * @param LoggerInterface    $logger    The logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The "register/schema" ids of a target named by id or slug.
	 *
	 * @param string $target The target, "register/schema".
	 *
	 * @return string|null The ids; an empty string when the register or schema does not exist; null when unresolved.
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
	 */
	public function idsOf(string $target): ?string {
		[$register, $schema] = explode('/', $target);
		$registerId = $this->idOf(mapper: 'OCA\\OpenRegister\\Db\\RegisterMapper', reference: $register);
		$schemaId = $this->idOf(mapper: 'OCA\\OpenRegister\\Db\\SchemaMapper', reference: $schema);
		if (in_array(null, [$registerId, $schemaId], true) === true) {
			return null;
		}

		if (in_array('', [$registerId, $schemaId], true) === true) {
			return '';
		}

		return "$registerId/$schemaId";
	}//end idsOf()

	/**
	 * The id of a register or schema named by id or slug.
	 *
	 * @param string $mapper    The OpenRegister mapper class.
	 * @param string $reference The id or slug.
	 *
	 * @return string|null The id; an empty string when the register or schema does not exist; null when it could not be resolved.
	 */
	private function idOf(string $mapper, string $reference): ?string {
		if (ctype_digit($reference) === true) {
			return $reference;
		}

		try {
			// Unscoped: the pair set classifies objects for every user alike.
			$entity = $this->container->get($mapper)->find($reference, _rbac: false, _multitenancy: false);
			return (string)$entity->getId();
		} catch (DoesNotExistException $e) {
			// A target in a register this instance does not have: nothing to guard there.
			return '';
		} catch (Throwable $e) {
			$this->logger->info('integriq could not resolve the synchronization target ' . $reference . ': ' . $e->getMessage());
			return null;
		}
	}//end idOf()
}//end class
