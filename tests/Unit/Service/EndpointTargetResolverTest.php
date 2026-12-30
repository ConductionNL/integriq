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
use OCA\OpenRegister\Db\Schema;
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
	 * A register with an id and a list of schema ids, as the register mapper returns it.
	 *
	 * @param int   $id      The register id.
	 * @param array $schemas The register's schema ids.
	 *
	 * @return object
	 */
	private function register(int $id, array $schemas): object {
		return new class($id, $schemas) {
			/**
			 * Constructor.
			 *
			 * @param int   $id      The id.
			 * @param array $schemas The schema ids.
			 */
			public function __construct(private int $id, private array $schemas) {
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
			 * The register's schemas.
			 *
			 * @return array
			 */
			public function getSchemas(): array {
				return $this->schemas;
			}
		};
	}//end register()

	/**
	 * A schema as the schema mapper returns it: an id and a slug.
	 *
	 * @param int    $id   The id.
	 * @param string $slug The slug.
	 *
	 * @return object
	 */
	private function schema(int $id, string $slug): object {
		return new class($id, $slug) extends Schema {
			/**
			 * Constructor.
			 *
			 * @param int    $id   The id.
			 * @param string $slug The slug.
			 */
			public function __construct(private int $schemaId, private string $schemaSlug) {
			}

			/**
			 * The id.
			 *
			 * @return int
			 */
			public function getId(): int {
				return $this->schemaId;
			}

			/**
			 * The slug.
			 *
			 * @return string
			 */
			public function getSlug(): string {
				return $this->schemaSlug;
			}
		};
	}//end schema()

	/**
	 * A resolver over register `zaken` (id 3) holding schemas 9 and 5, whose schema mapper answers a slug lookup as given.
	 *
	 * @param callable|null $slugLookup Answers findBySlugInIds(slug, ids); null means it must not be asked.
	 *
	 * @return EndpointTargetResolver
	 */
	private function resolver(?callable $slugLookup = null): EndpointTargetResolver {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($this->register(id: 3, schemas: [9, '5']));

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');
		if ($slugLookup === null) {
			$schemaMapper->expects($this->never())->method('findBySlugInIds');
		} else {
			$schemaMapper->expects($this->once())->method('findBySlugInIds')->willReturnCallback($slugLookup);
		}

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
	}//end testASchemaNamedByItsIdResolvesWithoutALookup()

	/**
	 * A target named by slug reaches the register's own schema with that slug, in one lookup among the register's schema ids.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-a-target-named-by-slug-reaches-the-registers-own-schema
	 *
	 * @return void
	 */
	public function testATargetNamedBySlugReachesTheRegistersOwnSchema(): void {
		$asked = [];
		$resolver = $this->resolver(
			function (string $slug, array $schemaIds) use (&$asked): object {
				$asked = [$slug, $schemaIds];
				return $this->schema(id: 5, slug: 'zaak');
			}
		);

		$this->assertSame([3, 5], $resolver->resolve('zaken/ZAAK'));
		$this->assertSame(['ZAAK', [9, '5']], $asked, 'the slug is looked up once, among the register\'s own schemas');
	}//end testATargetNamedBySlugReachesTheRegistersOwnSchema()

	/**
	 * A slug lookup that fails answers as a schema the register does not hold.
	 *
	 * @return void
	 */
	public function testAFailingSlugLookupDoesNotResolve(): void {
		$resolver = $this->resolver(
			static function (): object {
				throw new RuntimeException('the schema table is unreadable');
			}
		);

		$this->expectException(DoesNotExistException::class);
		$this->expectExceptionMessage('Endpoint target schema "zaak" does not exist in register "zaken".');

		$resolver->resolve('zaken/zaak');
	}//end testAFailingSlugLookupDoesNotResolve()

	/**
	 * A schema slug the register does not hold is not found, even when the schema exists elsewhere.
	 *
	 * The register lists schema 5; schema 77 carries the slug `vote` in another register, so a lookup among 5 finds nothing.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-a-schema-outside-the-register-does-not-resolve
	 *
	 * @return void
	 */
	public function testASchemaOutsideTheRegisterDoesNotResolve(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($this->register(id: 3, schemas: [5]));

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');
		$schemaMapper->expects($this->once())->method('findBySlugInIds')->with('vote', [5])->willReturn(null);

		try {
			(new EndpointTargetResolver($registerMapper, $schemaMapper))->resolve('decidiq/vote');
			$this->fail('A schema the register does not hold must not resolve.');
		} catch (DoesNotExistException $e) {
			$this->assertSame('Endpoint target schema "vote" does not exist in register "decidiq".', $e->getMessage());
		}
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
		$schemaMapper->expects($this->never())->method('findBySlugInIds');

		$this->assertSame([20, 111], (new EndpointTargetResolver($registerMapper, $schemaMapper))->resolve('20/111'));
	}//end testATargetOfTwoIdsIsUsedWithoutALookup()
}//end class
