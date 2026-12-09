<?php

/**
 * Unit tests for ListenerSchemaResolver.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ListenerSchemaResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Register-then-schema matching, by slug or by resolved id.
 */
#[CoversClass(ListenerSchemaResolver::class)]
class ListenerSchemaResolverTest extends TestCase {

	/**
	 * An entity with the given register and schema.
	 *
	 * @param mixed $register The register value.
	 * @param mixed $schema   The schema value.
	 *
	 * @return object
	 */
	private static function entity(mixed $register, mixed $schema): object {
		return new class ($register, $schema) {
			public function __construct(private mixed $register, private mixed $schema) {
			}

			public function getRegister(): mixed {
				return $this->register;
			}

			public function getSchema(): mixed {
				if ($this->schema instanceof \Throwable) {
					throw $this->schema;
				}

				return $this->schema;
			}
		};
	}//end entity()

	/**
	 * A mapper double whose find answers a slug-carrying entity, or the given value.
	 *
	 * @param mixed $found What find returns.
	 *
	 * @return object
	 */
	private static function mapper(mixed $found): object {
		return new class ($found) {
			public function __construct(private mixed $found) {
			}

			public function find(string $id, bool $_rbac = true, bool $_multitenancy = true): mixed {
				return $this->found;
			}
		};
	}//end mapper()

	/**
	 * A slug carrier.
	 *
	 * @param string $slug The slug.
	 *
	 * @return object
	 */
	private static function slugged(string $slug): object {
		return new class ($slug) {
			public function __construct(private string $slug) {
			}

			public function getSlug(): string {
				return $this->slug;
			}
		};
	}//end slugged()

	/**
	 * The resolver over a container answering the given mappers.
	 *
	 * @param array<string,object> $mappers Mapper by FQCN.
	 * @param LoggerInterface|null $logger  The logger.
	 *
	 * @return ListenerSchemaResolver
	 */
	private function resolver(array $mappers, ?LoggerInterface $logger = null): ListenerSchemaResolver {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($mappers): object {
				if (isset($mappers[$id]) === false) {
					throw new RuntimeException('no ' . $id);
				}

				return $mappers[$id];
			}
		);

		return new ListenerSchemaResolver(container: $container, logger: ($logger ?? $this->createMock(LoggerInterface::class)));
	}//end resolver()

	/**
	 * An empty expected slug never matches.
	 *
	 * @return void
	 */
	public function testAnEmptySlugNeverMatches(): void {
		$this->assertFalse($this->resolver([])->matchesSchema(entity: self::entity('integriq', 'event'), expectedSlug: ''));
	}//end testAnEmptySlugNeverMatches()

	/**
	 * A slug-carrying entity in integriq's register matches without a lookup.
	 *
	 * @return void
	 */
	public function testSlugsMatchDirectly(): void {
		$resolver = $this->resolver([]);
		$this->assertTrue($resolver->matchesSchema(entity: self::entity('INTEGRIQ', 'Event'), expectedSlug: 'event'));
		$this->assertFalse($resolver->matchesSchema(entity: self::entity('other', 'event'), expectedSlug: 'event'));
		$this->assertFalse($resolver->isOwnRegister(entity: null));
	}//end testSlugsMatchDirectly()

	/**
	 * Ids are resolved through the mappers to slugs.
	 *
	 * @return void
	 */
	public function testIdsAreResolvedToSlugs(): void {
		$resolver = $this->resolver(
			[
				'OCA\\OpenRegister\\Db\\RegisterMapper' => self::mapper(self::slugged('integriq')),
				'OCA\\OpenRegister\\Db\\SchemaMapper' => self::mapper(self::slugged('event')),
			]
		);

		$this->assertTrue($resolver->matchesSchema(entity: self::entity(7, 12), expectedSlug: 'event'));
		$this->assertFalse($resolver->matchesSchema(entity: self::entity(7, 12), expectedSlug: 'invoice'));
	}//end testIdsAreResolvedToSlugs()

	/**
	 * A missing, throwing or non-scalar schema accessor does not match.
	 *
	 * @return void
	 */
	public function testAnUnreadableSchemaDoesNotMatch(): void {
		$resolver = $this->resolver([]);
		$this->assertFalse($resolver->matchesSchema(entity: self::entity('integriq', ''), expectedSlug: 'event'));
		$this->assertFalse($resolver->matchesSchema(entity: self::entity('integriq', new RuntimeException('unknown property')), expectedSlug: 'event'));
		$this->assertFalse($resolver->matchesSchema(entity: self::entity('integriq', ['event']), expectedSlug: 'event'));
	}//end testAnUnreadableSchemaDoesNotMatch()

	/**
	 * A mapper that finds nothing object-shaped, or cannot be resolved, answers no slug; the latter is logged.
	 *
	 * @return void
	 */
	public function testAnUnresolvableIdIsNotOwnAndIsLogged(): void {
		$this->assertFalse(
			$this->resolver(['OCA\\OpenRegister\\Db\\RegisterMapper' => self::mapper(null)])->isOwnRegister(entity: self::entity(7, 1))
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not resolve an OpenRegister slug'),
			['service' => 'OCA\\OpenRegister\\Db\\RegisterMapper', 'id' => '7', 'exception' => 'no OCA\\OpenRegister\\Db\\RegisterMapper']
		);
		$this->assertFalse($this->resolver([], $logger)->isOwnRegister(entity: self::entity(7, 1)));
	}//end testAnUnresolvableIdIsNotOwnAndIsLogged()
}//end class
