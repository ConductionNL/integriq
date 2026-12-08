<?php

/**
 * A float or bool id is never looked up as a truncated int key.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/tasks.md
 * @spec openspec/specs/configuration-export-import/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers;

use OCA\Integriq\Service\ConfigurationHandlers\SynchronizationHandler;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * PHP turns a float or bool array key into an int, so 2.5 used to be
 * answered with the slug of id 2. Such values now pass through unchanged.
 */
class SynchronizationHandlerLookupKeyTest extends TestCase {

	/**
	 * Call one private lookup of the handler.
	 *
	 * @param string $method The method.
	 * @param array  $args   Its arguments.
	 *
	 * @return mixed
	 */
	private function call(string $method, array $args): mixed {
		$handler = new SynchronizationHandler(
			orObjectService: $this->createMock(originalClassName: OrObjectService::class),
			sensitiveFieldRegistry: $this->createMock(originalClassName: SensitiveFieldRegistry::class)
		);
		$reflection = new ReflectionMethod($handler, $method);

		return $reflection->invokeArgs($handler, $args);
	}//end call()

	/**
	 * Export: an int id still becomes its slug; 2.5 and true pass through.
	 *
	 * @return void
	 */
	public function testAFloatOrBoolIdIsNotExportedAsAnotherEntrysSlug(): void {
		$idToSlug = [1 => 'first-mapping', 2 => 'second-mapping'];

		$this->assertSame(
			expected: ['second-mapping', 2.5, true],
			actual: $this->call(method: 'exportIdList', args: [[2, 2.5, true], $idToSlug])
		);
	}//end testAFloatOrBoolIdIsNotExportedAsAnotherEntrysSlug()

	/**
	 * Import: a string slug still becomes its id; 8.9 and true pass through.
	 *
	 * @return void
	 */
	public function testAFloatOrBoolSlugIsNotImportedAsAnotherEntrysId(): void {
		$slugToId = ['a-slug' => 4, '8' => 80, '1' => 10];

		$this->assertSame(
			expected: [4, 8.9, true],
			actual: $this->call(method: 'importSlugList', args: [['a-slug', 8.9, true], $slugToId])
		);
		$this->assertSame(
			expected: ['sourceTargetMapping' => 8.9, 'targetSourceMapping' => 4],
			actual: $this->call(
				method: 'importMappingSlugs',
				args: [['sourceTargetMapping' => 8.9, 'targetSourceMapping' => 'a-slug'], $slugToId]
			)
		);
	}//end testAFloatOrBoolSlugIsNotImportedAsAnotherEntrysId()
}//end class
