<?php

/**
 * The mapping functions that need Integriq's own services are contributed to
 * OpenRegister's mapping engine, and only on its registration event.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig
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
 * @spec openspec/specs/authentication-twig/spec.md#requirement-twig-mapping-runtime-encoding-mapping-execution-file-lookup-slug-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Twig\MappingFunctionRegistrationListener;
use OCA\Integriq\Twig\MappingContractRuntime;
use OCA\Integriq\Twig\MappingListRuntime;
use OCA\Integriq\Twig\MappingRuntime;
use OCA\Integriq\Twig\MappingTransformRuntime;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\RegisterMappingFunctionsEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

#[CoversClass(\OCA\Integriq\Twig\MappingFunctionRegistrationListener::class)]
class MappingFunctionRegistrationListenerTest extends TestCase {

	/**
	 * A listener over a container that serves mocks of the runtime's services.
	 *
	 * @param bool $broken When true the container cannot build the mapping service.
	 *
	 * @return MappingFunctionRegistrationListener The listener.
	 */
	private function listener(bool $broken=false): MappingFunctionRegistrationListener {
		$services = [
			MappingServiceInterface::class                 => $this->createMock(MappingServiceInterface::class),
			CallServiceInterface::class                    => $this->createMock(CallServiceInterface::class),
			FileService::class                             => $this->createMock(FileService::class),
			ObjectService::class                           => $this->createMock(ObjectService::class),
			SynchronizationContractServiceInterface::class => $this->createMock(SynchronizationContractServiceInterface::class),
		];
		if ($broken === true) {
			unset($services[MappingServiceInterface::class]);
		}

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services): mixed {
				if (isset($services[$id]) === false) {
					throw new RuntimeException('not served: '.$id);
				}

				return $services[$id];
			}
		);

		return new MappingFunctionRegistrationListener(container: $container);
	}//end listener()

	/**
	 * Every function is registered by name, bound to a runtime instance and not to a runtime class.
	 *
	 * @return void
	 */
	public function testTheFunctionsAreBoundToRuntimeInstances(): void {
		$event = new RegisterMappingFunctionsEvent();

		$this->listener()->handle(event: $event);

		$this->assertSame(
			expected: [...MappingTransformRuntime::FUNCTIONS, ...MappingFunctionRegistrationListener::RUNTIME_FUNCTIONS, 'lookupAll', ...MappingContractRuntime::FUNCTIONS],
			actual: $event->getAllowedNames()
		);
		foreach ($event->getFunctions() as $function) {
			[$target, $method] = $function->getCallable();
			$this->assertIsObject(actual: $target, message: $function->getName().' is bound to a class name');
			$this->assertTrue(condition: method_exists($target, $method), message: $function->getName().' has no method');
		}

		$targets = array_map(static fn (TwigFunction $function): string => get_class($function->getCallable()[0]), $event->getFunctions());
		$contracts = array_splice($targets, -count(MappingContractRuntime::FUNCTIONS));
		$this->assertSame(expected: [MappingContractRuntime::class], actual: array_values(array_unique($contracts)));
		$this->assertSame(expected: MappingListRuntime::class, actual: array_pop($targets));
		$pure = array_splice($targets, 0, count(MappingTransformRuntime::FUNCTIONS));
		$this->assertSame(expected: [MappingTransformRuntime::class], actual: array_values(array_unique($pure)));
		$this->assertSame(expected: [MappingRuntime::class], actual: array_values(array_unique($targets)));
	}//end testTheFunctionsAreBoundToRuntimeInstances()

	/**
	 * A contributed function renders in an environment without Integriq's runtime loader, as OpenRegister's is.
	 *
	 * With the old `[MappingRuntime::class, ...]` callables this render failed with
	 * "Unable to load the runtime".
	 *
	 * @return void
	 */
	public function testAContributedFunctionRendersWithoutIntegriqsRuntimeLoader(): void {
		$event = new RegisterMappingFunctionsEvent();
		$this->listener()->handle(event: $event);

		$twig = new Environment(new ArrayLoader(['t' => "{{ uuidFor('course-marketplace:go1:course:1') }}"]));
		foreach ($event->getFunctions() as $function) {
			$twig->addFunction($function);
		}

		$expected = $this->listenerRuntimeUuid(name: 'course-marketplace:go1:course:1');
		$this->assertSame(expected: $expected, actual: $twig->render('t'));
	}//end testAContributedFunctionRendersWithoutIntegriqsRuntimeLoader()

	/**
	 * When the runtime cannot be built only the pure functions are contributed, so a mapping calling a
	 * service-backed one names the unknown function.
	 *
	 * @return void
	 */
	public function testOnlyThePureFunctionsAreContributedWhenTheRuntimeCannotBeBuilt(): void {
		$event = new RegisterMappingFunctionsEvent();

		$this->listener(broken: true)->handle(event: $event);

		$this->assertSame(expected: MappingTransformRuntime::FUNCTIONS, actual: $event->getAllowedNames());
	}//end testOnlyThePureFunctionsAreContributedWhenTheRuntimeCannotBeBuilt()

	/**
	 * The uuid MappingRuntime itself gives for a name.
	 *
	 * @param string $name The name.
	 *
	 * @return string The uuid.
	 */
	private function listenerRuntimeUuid(string $name): string {
		$runtime = new MappingRuntime(
			mappingService: $this->createMock(MappingServiceInterface::class),
			callService: $this->createMock(CallServiceInterface::class),
			fileService: $this->createMock(FileService::class),
			objectService: $this->createMock(ObjectService::class),
			synchronizationContractService: $this->createMock(SynchronizationContractServiceInterface::class),
		);

		return $runtime->uuidFor(name: $name);
	}//end listenerRuntimeUuid()

	/**
	 * Any other event is ignored, even one that could take a function.
	 *
	 * @return void
	 */
	public function testAnyOtherEventIsIgnored(): void {
		$other = new class extends Event {
			/**
			 * Functions offered to this look-alike.
			 *
			 * @var TwigFunction[]
			 */
			public array $received = [];

			/**
			 * Record a function.
			 *
			 * @param TwigFunction $function The function.
			 *
			 * @return void
			 */
			public function registerFunction(TwigFunction $function): void {
				$this->received[] = $function;
			}//end registerFunction()
		};

		$this->listener()->handle(event: $other);

		$this->assertSame(expected: [], actual: $other->received);
	}//end testAnyOtherEventIsIgnored()
}//end class
