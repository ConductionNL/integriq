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
 * - `contractLinks`: the contracts whose target an object is, so a mapping reads
 *   an outside id (a Jira key) on the contract rather than on the object
 * - `contractExternalId` / `contractObjectId`: the outside id of an object in one
 *   synchronization and the object of an outside id, in either direction
 * - `uuidFor`, `getFiles`, `getFileContents`: Integriq's stable connector ids
 *   and its file reads
 * - `lookup` / `lookupAll`: the administered lookup allowlist
 *
 * The pure functions `convertFormat`, `textChunks`, `splitQuantity`, `sortBy`
 * and `dedupeConsecutive` (MappingTransformRuntime) are contributed here too:
 * they are integriq's sync helpers and need no service, so they are registered
 * even when the service-backed runtime cannot be built.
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

		foreach (self::transformFunctions() as $function) {
			$event->registerFunction($function);
		}

		$services = $this->services();
		if ($services === null) {
			return;
		}

		foreach (self::serviceFunctions(services: $services) as $function) {
			$event->registerFunction($function);
		}

	}//end handle()

	/**
	 * The runtimes behind the service-backed functions, or null when the container cannot build them.
	 *
	 * @return array{runtime: MappingRuntime, list: MappingListRuntime, contracts: MappingContractRuntime}|null The runtimes.
	 */
	private function services(): ?array {
		try {
			$factory = new MappingRuntimeFactory(container: $this->container);
			$lookup  = $factory->lookup();
			return ['runtime' => $factory->create(lookup: $lookup), 'list' => new MappingListRuntime(lookup: $lookup), 'contracts' => $factory->contracts()];
		} catch (Throwable $e) {
			// OpenRegister then answers "unknown function" inside the mapping, which names the gap.
			$this->logger?->warning(
				message: '[MappingFunctionRegistrationListener] Mapping functions not contributed: '.$e->getMessage(),
				context: ['exception' => $e]
			);
			return null;
		}
	}//end services()

	/**
	 * The service-backed functions, each bound to its runtime.
	 *
	 * @param array{runtime: MappingRuntime, list: MappingListRuntime, contracts: MappingContractRuntime} $services The runtimes.
	 *
	 * @return list<TwigFunction> The functions.
	 */
	private static function serviceFunctions(array $services): array {
		$functions = [];
		foreach (self::RUNTIME_FUNCTIONS as $name) {
			$functions[] = new TwigFunction(name: $name, callable: [$services['runtime'], $name]);
		}

		$functions[] = new TwigFunction(name: 'lookupAll', callable: [$services['list'], 'lookupAll']);
		foreach (MappingContractRuntime::FUNCTIONS as $name) {
			$functions[] = new TwigFunction(name: $name, callable: [$services['contracts'], $name]);
		}

		return $functions;
	}//end serviceFunctions()

	/**
	 * The pure transformation functions, bound to one MappingTransformRuntime.
	 *
	 * @return list<TwigFunction> The functions.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-split-text-and-quantities-req-fss-003
	 */
	public static function transformFunctions(): array {
		$runtime   = new MappingTransformRuntime();
		$functions = [];
		foreach (MappingTransformRuntime::FUNCTIONS as $name) {
			$functions[] = new TwigFunction(name: $name, callable: [$runtime, $name]);
		}

		return $functions;
	}//end transformFunctions()
}//end class
