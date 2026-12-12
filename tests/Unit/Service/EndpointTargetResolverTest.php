<?php

/**
 * Unit tests for EndpointTargetResolver.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointTargetResolver;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The edges of resolving an endpoint's `register/schema` target.
 */
#[CoversClass(EndpointTargetResolver::class)]
final class EndpointTargetResolverTest extends TestCase {

	/**
	 * Schema ids the schema mapper was asked for.
	 *
	 * @var list<mixed>
	 */
	private array $schemaLookups = [];

	/**
	 * A resolver over register `zaken` (id 3) holding schemas 9 (unreadable) and 5 (`zaak`).
	 *
	 * @return EndpointTargetResolver
	 */
	private function resolver(): EndpointTargetResolver {
		$register = new class {
			/**
			 * The id.
			 *
			 * @return int
			 */
			public function getId(): int {
				return 3;
			}

			/**
			 * The register's schemas.
			 *
			 * @return array
			 */
			public function getSchemas(): array {
				return [9, '5'];
			}
		};
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($register);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturnCallback(
			function (...$args) {
				$id = ($args['id'] ?? $args[0]);
				$this->schemaLookups[] = $id;
				if ((int)$id === 9) {
					throw new RuntimeException('schema 9 is unreadable');
				}

				return new class {
					/**
					 * The id.
					 *
					 * @return int
					 */
					public function getId(): int {
						return 5;
					}

					/**
					 * The slug.
					 *
					 * @return string
					 */
					public function getSlug(): string {
						return 'zaak';
					}
				};
			}
		);

		return new EndpointTargetResolver($registerMapper, $schemaMapper);
	}//end resolver()

	/**
	 * A target missing its register or its schema is refused without a lookup.
	 *
	 * @return void
	 */
	public function testATargetWithoutASchemaIsRefused(): void {
		$this->expectException(DoesNotExistException::class);
		$this->expectExceptionMessage('Endpoint target "zaken/" does not name a register and a schema.');

		$this->resolver()->resolve('zaken/');
	}//end testATargetWithoutASchemaIsRefused()

	/**
	 * A schema the register lists by id resolves without reading any schema.
	 *
	 * @return void
	 */
	public function testASchemaNamedByItsIdResolvesWithoutALookup(): void {
		$this->assertSame([3, 5], $this->resolver()->resolve('zaken/5'));
		$this->assertSame([9], $this->schemaLookups, 'only the schema listed before it was read');
	}//end testASchemaNamedByItsIdResolvesWithoutALookup()

	/**
	 * A schema that cannot be read is skipped, and the search goes on.
	 *
	 * @return void
	 */
	public function testAnUnreadableSchemaIsSkipped(): void {
		$this->assertSame([3, 5], $this->resolver()->resolve('zaken/ZAAK'));
		$this->assertSame([9, '5'], $this->schemaLookups);
	}//end testAnUnreadableSchemaIsSkipped()
}//end class
