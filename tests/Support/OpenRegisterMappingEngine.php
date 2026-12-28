<?php

/**
 * OpenRegister's real mapping engine, for Integriq's unit tests.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Support;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingLookup;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Twig\MappingContractRuntime;
use OCA\Integriq\Twig\MappingListRuntime;
use OCA\Integriq\Twig\MappingRuntime;
use OCA\Integriq\Twig\MappingFunctionRegistrationListener;
use OCA\OpenRegister\Db\MappingMapperInterface;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\MappingService as OrMappingService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCA\OpenRegister\Service\RegisterMappingFunctionsEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Twig\TwigFunction;

/**
 * Builds Integriq's MappingService on OpenRegister's real engine.
 *
 * Integriq evaluates no mapping itself (flow-parity task 1.5): its service
 * resolves the mapping and hands it to OpenRegister's MappingService. A test
 * of a shipped connector set must therefore run that engine, not a stub of it,
 * or it proves nothing about what the set renders.
 *
 * The engine's classes are loaded from an OpenRegister checkout:
 * `INTEGRIQ_OPENREGISTER_SRC`, else `../openregister` next to this app (the
 * apps directory of a server, or a workspace). Where OpenRegister is installed
 * its own autoloader already serves them. Without either the test is skipped,
 * naming the variable.
 *
 * Integriq's own Twig functions reach the engine as in production: through
 * RegisterMappingFunctionsEvent, with the same names the registration
 * listener contributes, bound to the services the test passes in.
 */
final class OpenRegisterMappingEngine {

	/**
	 * The OpenRegister classes the engine needs, served from the checkout.
	 *
	 * Every class whose name starts with `Mapping` in OpenRegister's `Service`
	 * and `Twig` namespaces is the engine, so a class the engine gains there
	 * is served without a change here. The interfaces below live elsewhere.
	 * Everything else under `OCA\OpenRegister\` stays with the test stubs.
	 *
	 * @var string
	 */
	public const ENGINE_CLASS_PATTERN = '/^(Service|Twig)\\\\Mapping[A-Za-z0-9]*$/';

	/**
	 * The engine's interfaces outside the `Mapping*` pattern.
	 *
	 * @var array<int, string>
	 */
	public const ENGINE_INTERFACES = [
		'Db\\MappingMapperInterface',
		'Kernel\\Contracts\\Core\\TwigFunctionsInstallerInterface',
		'Kernel\\Contracts\\Integrations\\MappingRunnerInterface',
	];

	/**
	 * Whether the class loader was registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Integriq's MappingService on OpenRegister's engine.
	 *
	 * @param TestCase                            $test                           The running test (for mocks).
	 * @param CallService|null                    $callService                    Behind `callSource`.
	 * @param FileService|null                    $fileService                    Behind `getFiles` / `getFileContents`.
	 * @param ObjectService|null                  $objectService                  Integriq's object service.
	 * @param OrObjectService|null                $orObjectService                The mapping lookup.
	 * @param SynchronizationContractService|null $synchronizationContractService Behind the contract id lookups.
	 * @param MappingLookup|null                  $lookup                         Behind `lookup` / `lookupAll`; null refuses them.
	 * @param array<string, string>               $accounts                       Behind `resolveUser`: id, email or display name => account id.
	 * @param array<string, string>               $emails                         Behind `userEmail`: account id => e-mail address.
	 *
	 * @return MappingService The service.
	 */
	public static function mappingService(
		TestCase $test,
		?CallService $callService = null,
		?FileService $fileService = null,
		?ObjectService $objectService = null,
		?OrObjectService $orObjectService = null,
		?SynchronizationContractService $synchronizationContractService = null,
		?MappingLookup $lookup = null,
		array $accounts = [],
		array $emails = [],
	): MappingService {
		self::requireEngine();

		$callService                    ??= \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, CallService::class)->disableOriginalConstructor()->getMock();
		$fileService                    ??= \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, FileService::class)->disableOriginalConstructor()->getMock();
		$objectService                  ??= \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, ObjectService::class)->disableOriginalConstructor()->getMock();
		$orObjectService                ??= \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, OrObjectService::class)->disableOriginalConstructor()->getMock();
		$synchronizationContractService ??= \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, SynchronizationContractService::class)->disableOriginalConstructor()->getMock();

		$service    = null;
		$dispatcher = self::dispatcher(
			contribute: static function (RegisterMappingFunctionsEvent $event) use (&$service, $callService, $fileService, $objectService, $synchronizationContractService, $lookup, $accounts, $emails): void {
				$runtime = new MappingRuntime(
					mappingService: $service,
					callService: $callService,
					fileService: $fileService,
					objectService: $objectService,
					synchronizationContractService: $synchronizationContractService,
					lookup: $lookup,
				);
				foreach (MappingFunctionRegistrationListener::RUNTIME_FUNCTIONS as $name) {
					$event->registerFunction(new TwigFunction(name: $name, callable: [$runtime, $name]));
				}

				$event->registerFunction(
					new TwigFunction(name: 'lookupAll', callable: [new MappingListRuntime(lookup: $lookup), 'lookupAll'])
				);
				$contracts = new MappingContractRuntime(contracts: $synchronizationContractService);
				foreach (MappingContractRuntime::FUNCTIONS as $name) {
					$event->registerFunction(new TwigFunction(name: $name, callable: [$contracts, $name]));
				}
				foreach (MappingFunctionRegistrationListener::transformFunctions() as $function) {
					$event->registerFunction($function);
				}

				$event->registerFunction(self::resolveUser(accounts: $accounts));
				$event->registerFunction(self::userEmail(emails: $emails));
			}
		);

		$engine = new OrMappingService(
			mappingMapper: \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, MappingMapperInterface::class)->getMock(),
			cacheFactory: self::noCache($test),
			logger: new NullLogger(),
			events: $dispatcher,
		);

		$service = new MappingService(orObjectService: $orObjectService, engine: $engine);

		return $service;
	}//end mappingService()

	/**
	 * OpenRegister's `userEmail`, over a fixed address list instead of the user manager.
	 *
	 * @param array<string, string> $emails Account id => e-mail address.
	 *
	 * @return TwigFunction The function.
	 */
	private static function userEmail(array $emails): TwigFunction {
		return new TwigFunction(
			name: 'userEmail',
			callable: static fn (mixed $id): ?string => ($emails[(string) $id] ?? null)
		);
	}//end userEmail()

	/**
	 * OpenRegister's `resolveUser`, over a fixed account list instead of the user manager.
	 *
	 * @param array<string, string> $accounts Id, email or display name => account id.
	 *
	 * @return TwigFunction The function.
	 */
	private static function resolveUser(array $accounts): TwigFunction {
		return new TwigFunction(
			name: 'resolveUser',
			callable: static fn (mixed $value, mixed $fallback=null): mixed => ($accounts[(string) $value] ?? $fallback)
		);
	}//end resolveUser()

	/**
	 * Load the engine from the OpenRegister checkout, or skip the test.
	 *
	 * @return void
	 */
	public static function requireEngine(): void {
		$source = self::source();
		if (self::$registered === false && $source !== null) {
			spl_autoload_register(
				static function (string $class) use ($source): void {
					$prefix = 'OCA\\OpenRegister\\';
					if (str_starts_with($class, $prefix) === false) {
						return;
					}

					$relative = substr($class, strlen($prefix));
					if (self::servesFromCheckout(relative: $relative) === false) {
						return;
					}

					$file = $source.'/lib/'.str_replace('\\', '/', $relative).'.php';
					if (is_file($file) === true) {
						require_once $file;
					}
				},
				true,
				true
			);
			self::$registered = true;
		}

		if (class_exists(OrMappingService::class) === false) {
			Assert::markTestSkipped(
				'OpenRegister\'s mapping engine is needed: set INTEGRIQ_OPENREGISTER_SRC to an OpenRegister checkout.'
			);
		}
	}//end requireEngine()

	/**
	 * Whether a class under `OCA\OpenRegister\` is served from the checkout.
	 *
	 * @param string $relative The class name without the `OCA\OpenRegister\` prefix.
	 *
	 * @return bool True for an engine class.
	 */
	public static function servesFromCheckout(string $relative): bool {
		if (in_array($relative, self::ENGINE_INTERFACES, true) === true) {
			return true;
		}

		return preg_match(self::ENGINE_CLASS_PATTERN, $relative) === 1;
	}//end servesFromCheckout()

	/**
	 * The OpenRegister checkout, or null when none is found.
	 *
	 * @return string|null The checkout root.
	 */
	public static function source(): ?string {
		$candidates = [getenv('INTEGRIQ_OPENREGISTER_SRC'), dirname(__DIR__, 3).'/openregister'];
		foreach ($candidates as $candidate) {
			if (is_string($candidate) === true && is_file($candidate.'/lib/Service/MappingService.php') === true) {
				return $candidate;
			}
		}

		return null;
	}//end source()

	/**
	 * A dispatcher that answers RegisterMappingFunctionsEvent and nothing else.
	 *
	 * @param callable $contribute Registers the functions on the event.
	 *
	 * @return IEventDispatcher The dispatcher.
	 */
	private static function dispatcher(callable $contribute): IEventDispatcher {
		return new class($contribute) implements IEventDispatcher {
			/**
			 * The contributing callback.
			 *
			 * @var callable
			 */
			private $contribute;

			/**
			 * Set up with the contributing callback.
			 *
			 * @param callable $contribute Registers the functions on the event.
			 */
			public function __construct(callable $contribute) {
				$this->contribute = $contribute;
			}

			/** @inheritDoc */
			public function addListener(string $eventName, callable $listener, int $priority = 0): void {
			}

			/** @inheritDoc */
			public function removeListener(string $eventName, callable $listener): void {
			}

			/** @inheritDoc */
			public function addServiceListener(string $eventName, string $className, int $priority = 0): void {
			}

			/** @inheritDoc */
			public function hasListeners(string $eventName): bool {
				return $eventName === RegisterMappingFunctionsEvent::class;
			}

			/** @inheritDoc */
			public function dispatch(string $eventName, Event $event): void {
				$this->dispatchTyped($event);
			}

			/** @inheritDoc */
			public function dispatchTyped(Event $event): void {
				if ($event instanceof RegisterMappingFunctionsEvent) {
					($this->contribute)($event);
				}
			}
		};
	}//end dispatcher()

	/**
	 * A cache factory without a cache, so every run evaluates afresh.
	 *
	 * @param TestCase $test The running test (for mocks).
	 *
	 * @return ICacheFactory The factory.
	 */
	private static function noCache(TestCase $test): ICacheFactory {
		$cache   = \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, ICache::class)->getMock();
		$factory = \OCA\Integriq\Tests\Helpers\MockAccess::builder($test, ICacheFactory::class)->getMock();
		$factory->method('createDistributed')->willReturn($cache);
		$factory->method('createLocal')->willReturn($cache);

		return $factory;
	}//end noCache()
}//end class
