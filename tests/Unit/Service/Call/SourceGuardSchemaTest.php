<?php

/**
 * Tests for SourceGuardSchema and the setup check that reads it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\SourceGuardSchema;
use OCA\Integriq\SetupCheck\SourceReadOnlySchemaCheck;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Which guard properties the stored source schema lacks, with synthetic mappers.
 */
class SourceGuardSchemaTest extends TestCase {

	/**
	 * A container whose integriq register holds one other schema and a `source` schema with these properties.
	 *
	 * @param array<string, mixed>|null $properties The source schema's properties; null for no source schema.
	 *
	 * @return ContainerInterface
	 */
	private function container(?array $properties): ContainerInterface {
		$schemas = ['other' => $this->schema(slug: 'mapping', properties: [])];
		if ($properties !== null) {
			$schemas['src'] = $this->schema(slug: 'source', properties: $properties);
		}

		$registerMapper = new class (array_keys($schemas)) {
			public function __construct(private array $ids) {
			}

			public function find(string|int $id, bool $_rbac = true, bool $_multitenancy = true): object {
				$ids = $this->ids;
				return new class ($ids) {
					public function __construct(private array $ids) {
					}

					public function getSchemas(): array {
						return $this->ids;
					}
				};
			}
		};
		$schemaMapper = new class ($schemas) {
			public function __construct(private array $schemas) {
			}

			public function find(string|int $id, bool $_rbac = true, bool $_multitenancy = true): object {
				return $this->schemas[$id];
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => str_ends_with($id, 'RegisterMapper') ? $registerMapper : $schemaMapper
		);

		return $container;
	}//end container()

	/**
	 * A schema stand-in.
	 *
	 * @param string               $slug       Its slug.
	 * @param array<string, mixed> $properties Its properties.
	 *
	 * @return object
	 */
	private function schema(string $slug, array $properties): object {
		return new class ($slug, $properties) {
			public function __construct(private string $slug, private array $properties) {
			}

			public function getSlug(): string {
				return $this->slug;
			}

			public function getProperties(): array {
				return $this->properties;
			}
		};
	}//end schema()

	/**
	 * A ready schema lacks nothing; a lagging one lacks what it does not declare.
	 *
	 * @return void
	 */
	public function testItNamesTheMissingProperties(): void {
		$ready = new SourceGuardSchema(container: $this->container(properties: ['readOnly' => [], 'readOnlyAllow' => [], 'name' => []]));
		$lagging = new SourceGuardSchema(container: $this->container(properties: ['readOnly' => [], 'name' => []]));

		$this->assertSame(expected: [], actual: $ready->missingProperties());
		$this->assertSame(expected: ['readOnlyAllow'], actual: $lagging->missingProperties());
	}//end testItNamesTheMissingProperties()

	/**
	 * No source schema, or OpenRegister unavailable, is unknown (null).
	 *
	 * @return void
	 */
	public function testUnreadableIsUnknown(): void {
		$broken = $this->createMock(ContainerInterface::class);
		$broken->method('get')->willThrowException(new RuntimeException('no openregister'));

		$this->assertNull(actual: (new SourceGuardSchema(container: $this->container(properties: null)))->missingProperties());
		$this->assertNull(actual: (new SourceGuardSchema(container: $broken))->missingProperties());
	}//end testUnreadableIsUnknown()

	/**
	 * The setup check reports success, an error naming the missing property, or a warning when unknown.
	 *
	 * @return void
	 */
	public function testTheSetupCheckTellsTheAdministrator(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		$ready   = (new SourceReadOnlySchemaCheck(schema: new SourceGuardSchema(container: $this->container(properties: ['readOnly' => [], 'readOnlyAllow' => []])), l10n: $l10n))->run();
		$lagging = (new SourceReadOnlySchemaCheck(schema: new SourceGuardSchema(container: $this->container(properties: ['readOnly' => []])), l10n: $l10n))->run();
		$unknown = (new SourceReadOnlySchemaCheck(schema: new SourceGuardSchema(container: $this->container(properties: null)), l10n: $l10n))->run();

		$this->assertSame(expected: 'success', actual: $ready->getSeverity());
		$this->assertSame(expected: 'error', actual: $lagging->getSeverity());
		$this->assertStringContainsString(needle: 'readOnlyAllow', haystack: (string)$lagging->getDescription());
		$this->assertSame(expected: 'warning', actual: $unknown->getSeverity());
	}//end testTheSetupCheckTellsTheAdministrator()
}//end class
