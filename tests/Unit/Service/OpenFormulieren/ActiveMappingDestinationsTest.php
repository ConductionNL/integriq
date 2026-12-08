<?php

/**
 * Tests for ActiveMappingDestinations.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenFormulieren
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/open-formulieren-submits-into-its-case/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-account-must-hold-create-on-each-active-mappings-destination-schema
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenFormulieren;

use OCA\Integriq\Service\OpenFormulieren\ActiveMappingDestinations;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The destination schemas the Open Formulieren account must create in.
 */
#[CoversClass(ActiveMappingDestinations::class)]
class ActiveMappingDestinationsTest extends TestCase {

	/**
	 * A mapping object.
	 *
	 * @param array<string, mixed> $data The mapping data.
	 *
	 * @return ObjectEntity
	 */
	private static function mapping(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);

		return $entity;
	}//end mapping()

	/**
	 * Enabled mappings only, each destination once, the default for a blank one,
	 * read unscoped and filtered on the enabled mappings.
	 *
	 * @return void
	 */
	public function testTheEnabledMappingsDestinationsOnce(): void {
		$calls = [];
		$objects = $this->getMockBuilder(className: ObjectService::class)->disableOriginalConstructor()->onlyMethods(methods: ['findAll'])->getMock();
		$objects->method('findAll')->willReturnCallback(callback:
			static function (array $config = [], bool $_rbac = true, bool $_multitenancy = true) use (&$calls): array {
				$calls[] = ['config' => $config, 'rbac' => $_rbac, 'multitenancy' => $_multitenancy];
				return [
					'results' => [
						self::mapping(data: ['isEnabled' => true, 'destinationSchema' => 'permit']),
						self::mapping(data: ['isEnabled' => true, 'destinationSchema' => ' permit ']),
						self::mapping(data: ['isEnabled' => true]),
						self::mapping(data: ['isEnabled' => true, 'destinationSchema' => '']),
						self::mapping(data: ['isEnabled' => false, 'destinationSchema' => 'archive']),
						'not an object',
					],
				];
			}
		);

		$schemas = (new ActiveMappingDestinations(objectService: $objects))->schemas();

		$this->assertSame(expected: ['permit', 'case'], actual: $schemas);
		$this->assertSame(expected: false, actual: $calls[0]['rbac']);
		$this->assertSame(expected: false, actual: $calls[0]['multitenancy']);
		$this->assertSame(
			expected: ['register' => 'integriq', 'schema' => 'openformulieren_form_mapping', 'isEnabled' => true],
			actual: $calls[0]['config']['filters']
		);
	}//end testTheEnabledMappingsDestinationsOnce()

	/**
	 * No enabled mapping, nothing to check.
	 *
	 * @return void
	 */
	public function testNoEnabledMappingNoSchema(): void {
		$objects = $this->getMockBuilder(className: ObjectService::class)->disableOriginalConstructor()->onlyMethods(methods: ['findAll'])->getMock();
		$objects->method('findAll')->willReturn(value: []);

		$this->assertSame(expected: [], actual: (new ActiveMappingDestinations(objectService: $objects))->schemas());
	}//end testNoEnabledMappingNoSchema()
}//end class
