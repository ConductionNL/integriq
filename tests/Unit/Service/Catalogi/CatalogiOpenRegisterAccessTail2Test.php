<?php

/**
 * Tail unit tests for CatalogiOpenRegisterAccess.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Catalogi
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Catalogi;

use JsonSerializable;
use OCA\Integriq\Service\Catalogi\CatalogiBinding;
use OCA\Integriq\Service\Catalogi\CatalogiOpenRegisterAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unreadable rows, entity rows, and a label that is neither string nor map.
 */
#[CoversClass(CatalogiOpenRegisterAccess::class)]
#[UsesClass(CatalogiBinding::class)]
class CatalogiOpenRegisterAccessTail2Test extends TestCase {

	/**
	 * An access whose container answers the given service for every name.
	 *
	 * @param object $service The service double.
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return CatalogiOpenRegisterAccess
	 */
	private function access(object $service, ?LoggerInterface $logger = null): CatalogiOpenRegisterAccess {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($service);

		return new CatalogiOpenRegisterAccess(
			container: $container,
			logger: ($logger ?? $this->createMock(LoggerInterface::class))
		);

	}//end access()

	/**
	 * A binding to read types through.
	 *
	 * @return CatalogiBinding
	 */
	private static function binding(): CatalogiBinding {
		return new CatalogiBinding(
			uuid: 'b-1',
			catalog: [],
			register: 'catalogi',
			schema: 'informatieobjecttype',
			fieldMap: [],
			clients: []
		);

	}//end binding()

	/**
	 * A findAll that throws yields no rows and a warning naming the schema.
	 *
	 * @return void
	 */
	public function testUnreadableRowsYieldNoneAndWarn(): void {
		$service = new class {
			public function findAll(array $config, bool $rbac = true, bool $multi = true): array {
				throw new RuntimeException('database down');
			}
		};
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Integriq catalogi: informatieobjecttype could not be read (RuntimeException).'
		);

		$this->assertSame([], $this->access(service: $service, logger: $logger)->types(self::binding()));

	}//end testUnreadableRowsYieldNoneAndWarn()

	/**
	 * Entity rows are serialised; non-array rows are dropped.
	 *
	 * @return void
	 */
	public function testEntityRowsAreSerialised(): void {
		$entity = new class implements JsonSerializable {
			public function jsonSerialize(): array {
				return ['name' => 'Besluit'];
			}
		};
		$service = new class($entity) {
			public function __construct(private readonly object $entity) {
			}
			public function findAll(array $config, bool $rbac = true, bool $multi = true): array {
				return [$this->entity, 'not-a-row', ['name' => 'Advies']];
			}
		};

		$this->assertSame(
			[['name' => 'Besluit'], ['name' => 'Advies']],
			$this->access(service: $service)->types(self::binding())
		);

	}//end testEntityRowsAreSerialised()

	/**
	 * A concept whose label is neither string nor map is skipped.
	 *
	 * @return void
	 */
	public function testScalarLabelIsSkipped(): void {
		$service = new class {
			public function scheme(string $uri): ?array {
				return ['uri' => $uri];
			}
			public function conceptsOf(string $uri): array {
				return [
					'https://example.org/c/1' => ['prefLabel' => 42],
					'https://example.org/c/2' => ['prefLabel' => 'Wetten'],
				];
			}
		};

		$this->assertSame(
			[['uri' => 'https://example.org/c/2', 'label' => 'Wetten']],
			$this->access(service: $service)->wooCategories()
		);

	}//end testScalarLabelIsSkipped()
}//end class
