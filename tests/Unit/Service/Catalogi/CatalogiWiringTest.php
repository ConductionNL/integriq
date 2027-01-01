<?php

/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Catalogi;

use OCA\Integriq\Service\Catalogi\CatalogiGate;
use OCA\Integriq\Service\Catalogi\CatalogiOpenRegisterAccess;
use OCA\Integriq\Service\Catalogi\CatalogiTokenService;
use OCA\Integriq\Service\Catalogi\CatalogiWiring;
use OCA\Integriq\Service\Catalogi\InformatieobjecttypeEndpointHandler;
use OCA\Integriq\Service\Catalogi\InformationCategoryStarterSet;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The Catalogi facade's services are built from OpenRegister access and the token service.
 *
 * @spec openspec/specs/zgw-catalogi-facade/spec.md#requirement-integriq-serves-catalogussen-and-informatieobjecttypen-read-only-req-zcs-001
 */
#[CoversClass(CatalogiWiring::class)]
#[UsesClass(CatalogiGate::class)]
#[UsesClass(InformatieobjecttypeEndpointHandler::class)]
#[UsesClass(InformationCategoryStarterSet::class)]
final class CatalogiWiringTest extends TestCase {

	/**
	 * The factories registered, by service id.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = [];

	/**
	 * The ids a factory asked the container for, in order.
	 *
	 * @var list<string>
	 */
	private array $asked = [];

	/**
	 * Register the wiring and capture its factories.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$context = $this->createStub(type: IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(
			function (string $name, callable $factory): void {
				$this->factories[$name] = $factory;
			}
		);
		CatalogiWiring::register(context: $context);
	}//end setUp()

	/**
	 * A container that answers the Catalogi dependencies and records what is asked.
	 *
	 * @return ContainerInterface
	 */
	private function container(): ContainerInterface {
		$services  = [
			CatalogiOpenRegisterAccess::class => $this->createStub(type: CatalogiOpenRegisterAccess::class),
			CatalogiTokenService::class       => $this->createStub(type: CatalogiTokenService::class),
			CatalogiGate::class               => $this->createStub(type: CatalogiGate::class),
		];
		$container = $this->createStub(type: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($services): object {
				$this->asked[] = $id;
				return $services[$id];
			}
		);
		return $container;
	}//end container()

	/**
	 * Exactly the gate, the informatieobjecttype handler and the starter set are registered.
	 *
	 * @return void
	 */
	public function testItRegistersTheThreeCatalogiServices(): void {
		self::assertSame(
			expected: [CatalogiGate::class, InformatieobjecttypeEndpointHandler::class, InformationCategoryStarterSet::class],
			actual: array_keys($this->factories)
		);
	}//end testItRegistersTheThreeCatalogiServices()

	/**
	 * The gate reads the binding from OpenRegister access and checks tokens with the token service.
	 *
	 * @return void
	 */
	public function testTheGateIsBuiltFromAccessAndTokens(): void {
		$gate = ($this->factories[CatalogiGate::class])($this->container());

		self::assertInstanceOf(expected: CatalogiGate::class, actual: $gate);
		self::assertSame(expected: [CatalogiOpenRegisterAccess::class, CatalogiTokenService::class], actual: $this->asked);
	}//end testTheGateIsBuiltFromAccessAndTokens()

	/**
	 * The informatieobjecttype handler shares the registered gate and reads types through access.
	 *
	 * @return void
	 */
	public function testTheHandlerUsesTheRegisteredGate(): void {
		$handler = ($this->factories[InformatieobjecttypeEndpointHandler::class])($this->container());

		self::assertInstanceOf(expected: InformatieobjecttypeEndpointHandler::class, actual: $handler);
		self::assertSame(expected: [CatalogiGate::class, CatalogiOpenRegisterAccess::class], actual: $this->asked);
	}//end testTheHandlerUsesTheRegisteredGate()

	/**
	 * The starter set reads and writes only through OpenRegister access, never the gate.
	 *
	 * @return void
	 */
	public function testTheStarterSetGoesThroughAccessOnly(): void {
		$starter = ($this->factories[InformationCategoryStarterSet::class])($this->container());

		self::assertInstanceOf(expected: InformationCategoryStarterSet::class, actual: $starter);
		self::assertSame(expected: [CatalogiOpenRegisterAccess::class], actual: array_values(array_unique($this->asked)));
	}//end testTheStarterSetGoesThroughAccessOnly()
}//end class
