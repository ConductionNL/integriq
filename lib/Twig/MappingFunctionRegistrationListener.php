<?php

/**
 * Contributes Integriq's mapping functions to OpenRegister's engine.
 *
 * Mapping evaluation is OpenRegister's, and every pure transformation function
 * moved there with it. These cannot move, because they need services or
 * behaviour only Integriq has:
 *
 * - `callSource`: CallService, the governed outbound HTTP client
 * - `getTargetIdByOriginId` / `getOriginIdByTargetId`: the synchronisation
 *   contract store, which maps an id in a source system to its counterpart here
 * - `uuidFor`, `getFiles`, `getFileContents`: Integriq's stable connector ids
 *   and its file reads
 * - `lookup` / `lookupAll`: the administered lookup allowlist
 *
 * Importing those into OpenRegister would invert the dependency: OpenRegister is
 * the foundation app and must load on an instance where Integriq is absent.
 * So the engine stays there and these are contributed, exactly as
 * Integriq already contributes flow nodes through RegisterFlowNodesEvent.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Listener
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
use OCA\Integriq\Service\MappingLookup;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Service\FileService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Twig\TwigFunction;

/**
 * Registers the mapping functions that need Integriq's own services.
 *
 * OpenRegister's engine has no runtime loader for Integriq's runtimes, so a
 * `[MappingRuntime::class, 'x']` callable fails there ("Unable to load the
 * runtime"). Each function is therefore bound to a runtime instance built here.
 *
 * @template-implements IEventListener<Event>
 */
class MappingFunctionRegistrationListener implements IEventListener {

	/**
	 * The functions served by MappingRuntime, in registration order.
	 *
	 * @var array<int, string>
	 */
	public const RUNTIME_FUNCTIONS = [
		'callSource',
		'uuidFor',
		'getFileContents',
		'getFiles',
		'getTargetIdByOriginId',
		'getOriginIdByTargetId',
		'lookup',
	];

	/**
	 * Set up with the container the runtimes' services come from.
	 *
	 * @param ContainerInterface   $container The app container.
	 * @param LoggerInterface|null $logger    Where a runtime that cannot be built is reported.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?LoggerInterface $logger = null,
	) {

	}//end __construct()

	/**
	 * Contribute Integriq's mapping functions to OpenRegister's engine.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/authentication-twig/spec.md#requirement-twig-mapping-runtime-encoding-mapping-execution-file-lookup-slug-req-005
	 */
	public function handle(Event $event): void {
		if (($event instanceof \OCA\OpenRegister\Service\RegisterMappingFunctionsEvent) === false) {
			return;
		}

		try {
			$lookup  = $this->lookup();
			$runtime = new MappingRuntime(
				mappingService: $this->container->get(MappingServiceInterface::class),
				callService: $this->container->get(CallServiceInterface::class),
				fileService: $this->container->get(FileService::class),
				objectService: $this->container->get(ObjectService::class),
				synchronizationContractService: $this->container->get(SynchronizationContractServiceInterface::class),
				lookup: $lookup,
			);
		} catch (Throwable $e) {
			// OpenRegister then answers "unknown function" inside the mapping, which names the gap.
			$this->logger?->warning(
				message: '[MappingFunctionRegistrationListener] Mapping functions not contributed: '.$e->getMessage(),
				context: ['exception' => $e]
			);
			return;
		}

		foreach (self::RUNTIME_FUNCTIONS as $name) {
			$event->registerFunction(new TwigFunction(name: $name, callable: [$runtime, $name]));
		}

		$event->registerFunction(
			new TwigFunction(name: 'lookupAll', callable: [new MappingListRuntime(lookup: $lookup), 'lookupAll'])
		);

	}//end handle()

	/**
	 * The allowlisted register lookup, or null so every lookup is refused.
	 *
	 * @return MappingLookup|null The lookup.
	 */
	private function lookup(): ?MappingLookup {
		try {
			return $this->container->get(MappingLookup::class);
		} catch (Throwable $e) {
			return null;
		}

	}//end lookup()
}//end class
