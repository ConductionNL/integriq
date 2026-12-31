<?php

/**
 * Builds the MappingRuntime that backs Integriq's mapping functions.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Factory
 * @package  OCA\Integriq\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Twig;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\MappingLookupInterface;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Service\SynchronizationLookupInterface;
use OCA\OpenRegister\Service\FileService;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Resolves the services a MappingRuntime needs from the app container.
 */
class MappingRuntimeFactory {

	/**
	 * Set up with the container the runtime's services come from.
	 *
	 * @param ContainerInterface $container The app container.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {

	}//end __construct()

	/**
	 * The allowlisted register lookup, or null so every lookup is refused.
	 *
	 * @return MappingLookupInterface|null The lookup.
	 */
	public function lookup(): ?MappingLookupInterface {
		try {
			return $this->container->get(MappingLookupInterface::class);
		} catch (Throwable $e) {
			return null;
		}

	}//end lookup()

	/**
	 * Build the runtime that serves the mapping functions.
	 *
	 * @param MappingLookupInterface|null $lookup The allowlisted lookup, or null to refuse every lookup.
	 *
	 * @return MappingRuntime The runtime.
	 *
	 * @throws Throwable When a service the runtime needs cannot be resolved.
	 */
	public function create(?MappingLookupInterface $lookup): MappingRuntime {
		return new MappingRuntime(
			mappingService: $this->container->get(MappingServiceInterface::class),
			callService: $this->container->get(CallServiceInterface::class),
			fileService: $this->container->get(FileService::class),
			objectService: $this->container->get(ObjectService::class),
			synchronizationContractService: $this->container->get(SynchronizationContractServiceInterface::class),
			lookup: $lookup,
		);

	}//end create()

	/**
	 * Build the runtime that serves `contractLinks()`.
	 *
	 * @return MappingContractRuntime The runtime.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-a-synced-jira-issues-ids-live-on-its-contract-not-on-its-case
	 */
	public function contracts(): MappingContractRuntime {
		return new MappingContractRuntime(
			contracts: $this->container->get(SynchronizationContractServiceInterface::class),
			synchronization: fn (string $reference): string => $this->synchronizationUuid(reference: $reference)
		);
	}//end contracts()

	/**
	 * The uuid of the synchronization a slug or id names, '' when it names none.
	 *
	 * Read through the container when a template first asks, so building the
	 * mapping runtimes never builds the synchronization engine.
	 *
	 * @param string $reference The synchronization's slug or uuid.
	 *
	 * @return string The uuid, '' when nothing resolves.
	 */
	private function synchronizationUuid(string $reference): string {
		try {
			return (string)$this->container->get(SynchronizationLookupInterface::class)->getSynchronization(id: $reference)->getUuid();
		} catch (Throwable) {
			return '';
		}
	}//end synchronizationUuid()
}//end class
