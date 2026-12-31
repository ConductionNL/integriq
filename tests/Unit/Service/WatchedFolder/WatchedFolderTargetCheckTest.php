<?php

/**
 * Unit tests for WatchedFolderTargetCheck.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\WatchedFolder
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-opencatalogi-is-not-installed
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\WatchedFolder;

use OCA\Integriq\Service\WatchedFolder\WatchedFolderTargetCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * A target resolves only when its register and its schema are both found.
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-opencatalogi-is-not-installed
 */
#[CoversClass(WatchedFolderTargetCheck::class)]
class WatchedFolderTargetCheckTest extends TestCase {

	/**
	 * A mapper double that finds only the given ids and throws for any other.
	 *
	 * @param list<string> $known The ids it finds.
	 *
	 * @return object
	 */
	private static function mapper(array $known): object {
		return new class($known) {
			/**
			 * Constructor.
			 *
			 * @param list<string> $known The ids it finds.
			 */
			public function __construct(private readonly array $known) {
			}

			/**
			 * Find by id, as OpenRegister's mappers do, throwing when absent.
			 *
			 * @param string     $id            The id or slug.
			 * @param array|null $_extend       Unused.
			 * @param bool       $_rbac         Unused.
			 * @param bool       $_multitenancy Unused.
			 *
			 * @return object
			 */
			public function find(string $id, ?array $_extend=null, bool $_rbac=true, bool $_multitenancy=true): object {
				if (in_array($id, $this->known, true) === false) {
					throw new RuntimeException('Not found: '.$id);
				}

				return (object) ['id' => $id];
			}
		};

	}//end mapper()

	/**
	 * The check over a container holding the two mappers.
	 *
	 * @param list<string> $registers The registers that exist.
	 * @param list<string> $schemas   The schemas that exist.
	 *
	 * @return WatchedFolderTargetCheck
	 */
	private static function check(array $registers, array $schemas): WatchedFolderTargetCheck {
		$mappers = [
			WatchedFolderTargetCheck::REGISTER_MAPPER => self::mapper(known: $registers),
			WatchedFolderTargetCheck::SCHEMA_MAPPER => self::mapper(known: $schemas),
		];
		$container = new class($mappers) implements ContainerInterface {
			/**
			 * Constructor.
			 *
			 * @param array<string, object> $services The services by id.
			 */
			public function __construct(private readonly array $services) {
			}

			/**
			 * The service, or a failure for an unknown one.
			 *
			 * @param string $id The service id.
			 *
			 * @return mixed
			 */
			public function get(string $id): mixed {
				if (isset($this->services[$id]) === false) {
					throw new RuntimeException('No service '.$id);
				}

				return $this->services[$id];
			}

			/**
			 * Whether the service exists.
			 *
			 * @param string $id The service id.
			 *
			 * @return bool
			 */
			public function has(string $id): bool {
				return isset($this->services[$id]);
			}
		};

		return new WatchedFolderTargetCheck(container: $container);

	}//end check()

	/**
	 * An existing register and schema resolve; a missing schema, a missing register or no OpenRegister do not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-opencatalogi-is-not-installed
	 */
	public function testATargetResolvesOnlyWhenItsRegisterAndSchemaExist(): void {
		$check = self::check(registers: ['integriq', 'opencatalogi'], schemas: ['document']);

		$this->assertTrue($check->resolves(target: ['register' => 'integriq', 'schema' => 'document']));
		$this->assertFalse($check->resolves(target: ['register' => 'opencatalogi', 'schema' => 'publication']), 'the schema does not exist');
		$this->assertFalse($check->resolves(target: ['register' => 'woo', 'schema' => 'document']), 'the register does not exist');

		$noOpenRegister = new WatchedFolderTargetCheck(container: $this->createStub(ContainerInterface::class));
		$this->assertFalse($noOpenRegister->resolves(target: ['register' => 'integriq', 'schema' => 'document']), 'a mapper that cannot be had does not resolve');

	}//end testATargetResolvesOnlyWhenItsRegisterAndSchemaExist()

}//end class
