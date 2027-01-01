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
use OCA\Integriq\Service\SynchronizationLookupInterface;
use OCA\OpenRegister\Db\ObjectEntity;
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

	/**
	 * The contract runtime reads a contract stored under the synchronization's uuid when a template names its slug.
	 *
	 * @return void
	 */
	public function testContractsResolveASlugThroughTheSynchronizationLookup(): void {
		$synchronization = $this->createMock(ObjectEntity::class);
		$synchronization->method('getUuid')->willReturn('uuid-github');
		$lookup = $this->createMock(SynchronizationLookupInterface::class);
		$lookup->method('getSynchronization')->willReturnCallback(
			static function (null|string|int $id = null) use ($synchronization): ObjectEntity {
				if ($id !== 'github-issues') {
					throw new RuntimeException('no synchronization '.(string)$id);
				}

				return $synchronization;
			}
		);
		$contract = $this->createMock(ObjectEntity::class);
		$contract->method('jsonSerialize')->willReturn(['synchronizationId' => 'uuid-github', 'originId' => 'github:o/r#7', 'targetId' => 'case-7']);
		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findAllObjects')->willReturnCallback(
			static fn (array $filters = []): array => ($filters['synchronizationId'] ?? '') === 'uuid-github' && ($filters['originId'] ?? '') === 'github:o/r#7' ? [$contract] : []
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): mixed => [SynchronizationContractServiceInterface::class => $contracts, SynchronizationLookupInterface::class => $lookup][$id] ?? throw new RuntimeException('not served: '.$id)
		);

		$runtime = (new MappingRuntimeFactory(container: $container))->contracts();

		$this->assertSame('case-7', $runtime->contractObjectId(externalId: 'github:o/r#7', synchronizationId: 'github-issues'));
		$this->assertSame('', $runtime->contractObjectId(externalId: 'github:o/r#7', synchronizationId: 'unknown-sync'));
	}//end testContractsResolveASlugThroughTheSynchronizationLookup()
}//end class
