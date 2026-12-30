<?php

/**
 * The mapping runtime is built from the app container, and the lookup is optional.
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
use OCA\Integriq\Service\MappingLookupInterface;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Twig\MappingRuntime;
use OCA\Integriq\Twig\MappingRuntimeFactory;
use OCA\OpenRegister\Service\FileService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

#[CoversClass(\OCA\Integriq\Twig\MappingRuntimeFactory::class)]
class MappingRuntimeFactoryTest extends TestCase {

	/**
	 * A container serving mocks of the runtime's services, minus the ids named.
	 *
	 * @param string[] $without The service ids the container cannot serve.
	 * @param bool     $withLookup Whether the container also serves the lookup.
	 *
	 * @return ContainerInterface The container.
	 */
	private function container(array $without=[], bool $withLookup=false): ContainerInterface {
		$services = [
			MappingServiceInterface::class                 => $this->createMock(MappingServiceInterface::class),
			CallServiceInterface::class                    => $this->createMock(CallServiceInterface::class),
			FileService::class                             => $this->createMock(FileService::class),
			ObjectService::class                           => $this->createMock(ObjectService::class),
			SynchronizationContractServiceInterface::class => $this->createMock(SynchronizationContractServiceInterface::class),
		];
		if ($withLookup === true) {
			$services[MappingLookupInterface::class] = $this->createMock(MappingLookupInterface::class);
		}

		foreach ($without as $id) {
			unset($services[$id]);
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

		return $container;
	}//end container()

	/**
	 * The runtime is built with the container's services, with or without a lookup.
	 *
	 * @return void
	 */
	public function testCreateBuildsTheRuntime(): void {
		$factory = new MappingRuntimeFactory(container: $this->container(withLookup: true));

		$lookup = $factory->lookup();
		$this->assertInstanceOf(MappingLookupInterface::class, $lookup);
		$this->assertInstanceOf(MappingRuntime::class, $factory->create(lookup: $lookup));
		$this->assertInstanceOf(MappingRuntime::class, $factory->create(lookup: null));
	}//end testCreateBuildsTheRuntime()

	/**
	 * A service the container cannot serve surfaces as the container's exception.
	 *
	 * @return void
	 */
	public function testCreateThrowsWhenAServiceIsMissing(): void {
		$factory = new MappingRuntimeFactory(container: $this->container(without: [MappingServiceInterface::class]));

		$this->expectException(RuntimeException::class);
		$factory->create(lookup: null);
	}//end testCreateThrowsWhenAServiceIsMissing()

	/**
	 * An unavailable lookup is null, so every lookup is refused.
	 *
	 * @return void
	 */
	public function testLookupIsNullWhenTheContainerCannotServeIt(): void {
		$factory = new MappingRuntimeFactory(container: $this->container());

		$this->assertNull($factory->lookup());
	}//end testLookupIsNullWhenTheContainerCannotServeIt()
}//end class
