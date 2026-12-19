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
	/**
	 * A target named by slug reaches the register's own schema with that slug.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-a-target-named-by-slug-reaches-the-registers-own-schema
	 *
	 * @return void
	 */
	public function testATargetNamedBySlugReachesTheRegistersOwnSchema(): void {
		$this->assertSame([3, 5], $this->resolver()->resolve('zaken/zaak'));
	}//end testATargetNamedBySlugReachesTheRegistersOwnSchema()

	/**
	 * A schema slug the register does not hold is not found, even when the schema exists elsewhere.
	 *
	 * The register lists schemas 9 and 5; schema 77 carries the slug `vote` in another register.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-a-schema-outside-the-register-does-not-resolve
	 *
	 * @return void
	 */
	public function testASchemaOutsideTheRegisterDoesNotResolve(): void {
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
				return [5];
			}
		};
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($register);

		$asked = [];
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturnCallback(
			function (...$args) use (&$asked) {
				$id = (int)($args['id'] ?? $args[0]);
				$asked[] = $id;
				$slug = ($id === 77) ? 'vote' : 'meeting';

				return new class($id, $slug) {
					/**
					 * Constructor.
					 *
					 * @param int    $id   The id.
					 * @param string $slug The slug.
					 */
					public function __construct(private int $id, private string $slug) {
					}

					/**
					 * The id.
					 *
					 * @return int
					 */
					public function getId(): int {
						return $this->id;
					}

					/**
					 * The slug.
					 *
					 * @return string
					 */
					public function getSlug(): string {
						return $this->slug;
					}
				};
			}
		);

		try {
			(new EndpointTargetResolver($registerMapper, $schemaMapper))->resolve('decidiq/vote');
			$this->fail('A schema the register does not hold must not resolve.');
		} catch (DoesNotExistException $e) {
			$this->assertSame('Endpoint target schema "vote" does not exist in register "decidiq".', $e->getMessage());
		}

		$this->assertSame([5], $asked, 'only the register\'s own schemas are read');
	}//end testASchemaOutsideTheRegisterDoesNotResolve()

	/**
	 * A target of two ids is used as it is, with no register or schema lookup.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-a-target-of-two-ids-is-unchanged
	 *
	 * @return void
	 */
	public function testATargetOfTwoIdsIsUsedWithoutALookup(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');

		$this->assertSame([20, 111], (new EndpointTargetResolver($registerMapper, $schemaMapper))->resolve('20/111'));
	}//end testATargetOfTwoIdsIsUsedWithoutALookup()
}//end class
